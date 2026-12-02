<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); } // never runnable over the web
/**
 * Licence client (owner 2026-11-07). Usage (from the repo root): php scripts/tests/licence_client.php
 *  1. unconfigured: no key / no tenant = licensing off, status 'unconfigured', no database touched, no banner, guard does nothing.
 *  2. status rules with a throw-away P-256 key pair: first run (no token) = active; token edited / record deleted = grace;
 *     older issued_at, other domain, other tenant, other key all rejected; the date schedule steps grace -> read_only -> suspended.
 *  3. checking: a local stub server plays the licence panel; only a verified answer is stored (and never an older, other-domain,
 *     other-tenant or badly signed one); errors are recorded without secrets; nothing throws; http to a remote host refused.
 *  4. the guard decisions per status for representative scripts (read-only allowlist, suspended lock, guest site never blocked).
 *  5. every file that starts a staff session calls the guard; the public API files do not.
 * Writes the four licence_* rows of site_settings while it runs (the web server of this site is unlicensed, so it never reads
 * them) and puts the previous values back / deletes them at the end. Does not touch any other row.
 */
$root = dirname(__DIR__, 2);
chdir($root);
$pass = 0; $fail = 0;
function ok(string $l): void { global $pass; $pass++; }
function bad(string $l, string $d = ''): void { global $fail; $fail++; echo "FAIL $l" . ($d !== '' ? ": $d" : '') . "\n"; }
function check(bool $c, string $l, string $d = ''): bool { $c ? ok($l) : bad($l, $d); return $c; }
function eq($want, $got, string $l): bool { return check($want === $got, $l, 'expected ' . var_export($want, true) . ' got ' . var_export($got, true)); }

// ---- a throw-away key pair; the constant is defined BEFORE the licence files load (the real one is empty) ----
function t_keypair(): array
{
    $opts = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    $cfg = null;
    $k = @openssl_pkey_new($opts);
    if ($k === false) { // Windows PHP without openssl.cnf
        $cfg = tempnam(sys_get_temp_dir(), 'ossl');
        file_put_contents($cfg, "[req]\ndefault_bits = 2048\ndistinguished_name = req_dn\n[req_dn]\n");
        $opts['config'] = $cfg;
        $k = @openssl_pkey_new($opts);
    }
    if ($k === false) { echo "FAIL cannot generate a P-256 key here\n"; exit(1); }
    @openssl_pkey_export($k, $priv, null, $cfg ? ['config' => $cfg] : null);
    if ($cfg) { @unlink($cfg); }
    return ['private' => $k, 'public' => openssl_pkey_get_details($k)['key']];
}
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
$KP = t_keypair();
$OTHER = t_keypair();
define('RH_LICENCE_PUBLIC_KEY', $KP['public']);

require_once $root . '/config/database.php';
require_once $root . '/admin/includes/permissions.php';
require_once $root . '/includes/licence-guard.php';
$pdo = $GLOBALS['pdo'];

$TENANT = 'lw-test';
$DOMAIN = 'test-hotel.example';
$NOW = time();
$DAY = 86400;
$day = static function (int $offset) { return date('Y-m-d', time() + $offset * 86400); };
function mk_token(array $over, $privKey): array
{
    global $TENANT, $DOMAIN, $NOW, $DAY, $day;
    $p = array_merge([
        'v' => 1, 'tenant' => $TENANT, 'domain' => $DOMAIN, 'status' => 'active', 'override' => false,
        'paid_until' => $day(30), 'grace_days' => 14, 'readonly_days' => 14,
        'issued_at' => $NOW - 60, 'valid_until' => $NOW + 35 * $DAY,
    ], $over);
    $json = json_encode($p, JSON_UNESCAPED_SLASHES);
    openssl_sign($json, $sig, $privKey, OPENSSL_ALGO_SHA256);
    return ['payload' => b64u($json), 'sig' => b64u($sig)];
}
$ev = static function ($tok, int $lastIssued = 0) use ($KP, $TENANT, $DOMAIN, $NOW) {
    return rh_licence_evaluate(['token' => is_array($tok) ? json_encode($tok) : (string)$tok, 'last_issued_at' => $lastIssued], $KP['public'], $TENANT, $DOMAIN, $NOW);
};

// ================= 1. unconfigured =================
check(!rh_licence_is_enabled('', 'x'), 'no key: licensing off');
check(!rh_licence_is_enabled('KEY', ''), 'no tenant: licensing off');
check(!rh_licence_is_enabled('KEY', '  '), 'blank tenant: licensing off');
check(rh_licence_is_enabled('KEY', 'x'), 'key + tenant: licensing on');
$child = static function (string $code) use ($root): string {
    $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code);
    return trim((string)shell_exec($cmd));
};
$out = $child("putenv('LICENCE_TENANT=abc'); \$_ENV['LICENCE_TENANT']='abc'; require '" . $root . "/includes/licence-guard.php'; \$GLOBALS['pdo']=null; echo rh_licence_status()['status'], '|', var_export(rh_licence_enabled(), true), '|'; ob_start(); rh_licence_render_banner(); echo strlen(ob_get_clean()); rh_licence_guard_request(); echo '|guard-returned';");
eq('active|true|0|guard-returned', $out, 'real build (panel key committed) with a tenant set but no token yet: active, no banner, guard returns (an outage never locks a new install)');
// The real build on a host WITHOUT LICENCE_TENANT (Rosalyn's): licensing stays off whatever the key.
$out = $child("putenv('LICENCE_TENANT='); \$_ENV['LICENCE_TENANT']=''; \$_SERVER['LICENCE_TENANT']=''; require '" . $root . "/includes/licence-guard.php'; \$GLOBALS['pdo']=null; echo rh_licence_status()['status'], '|', var_export(rh_licence_enabled(), true), '|'; ob_start(); rh_licence_render_banner(); echo strlen(ob_get_clean()); rh_licence_guard_request(); echo '|guard-returned';");
eq('unconfigured|false|0|guard-returned', $out, 'real build without LICENCE_TENANT (no licence settings): unconfigured, no banner, guard returns');

// ================= 2. status rules =================
$tok = mk_token([], $KP['private']);
$r = $ev($tok);
eq('active', $r['status'], 'valid token, paid: active');
$r = rh_licence_evaluate(['token' => '', 'last_issued_at' => 0], $KP['public'], $TENANT, $DOMAIN, $NOW);
eq('active', $r['status'], 'first run, no token ever stored: active (an outage never locks a new install)');
eq('no_token', $r['reason'], 'first run reason');
$r = rh_licence_evaluate(['token' => '', 'last_issued_at' => $NOW - 100], $KP['public'], $TENANT, $DOMAIN, $NOW);
eq('grace', $r['status'], 'token record deleted after one was accepted: grace, not active');
// tampered stored token (payload edited, signature kept)
$bad = $tok; $pl = json_decode(base64_decode(strtr($bad['payload'], '-_', '+/')), true); $pl['paid_until'] = $day(3000);
$bad['payload'] = b64u(json_encode($pl, JSON_UNESCAPED_SLASHES));
$r = $ev($bad);
eq('grace', $r['status'], 'tampered stored token: grace');
eq('bad_signature', $r['reason'], 'tampered reason');
check(strpos($r['message'], 'could not be verified') !== false, 'tampered message says it could not be verified');
$r = $ev('{not json');
eq('grace', $r['status'], 'damaged stored token: grace');
// replay / mismatch / other key through the accept step (what check_now uses before storing)
$acc = static function (array $t, int $last = 0, ?string $pub = null, ?string $tenant = null, ?string $dom = null) use ($KP, $TENANT, $DOMAIN, $NOW) {
    return rh_licence_accept($t, $pub ?? $KP['public'], $tenant ?? $TENANT, $dom ?? $DOMAIN, $last, $NOW);
};
check($acc($tok)['ok'], 'accept: genuine answer');
check($acc($tok, $NOW - 60)['ok'], 'accept: same issued_at again is fine');
eq('replayed', $acc($tok, $NOW)['reason'], 'accept: older issued_at than the stored one is rejected');
eq('domain_mismatch', $acc($tok, 0, null, null, 'other-hotel.example')['reason'], 'accept: other domain rejected');
check($acc($tok, 0, null, null, 'https://www.TEST-HOTEL.example/some/page')['ok'], 'accept: site_url form is normalised like the panel (scheme, www, case, path)');
eq('tenant_mismatch', $acc($tok, 0, null, 'someone-else')['reason'], 'accept: other tenant rejected');
eq('bad_signature', $acc($tok, 0, $OTHER['public'])['reason'], 'accept: signed by another key rejected');
eq('malformed', $acc(['payload' => 'x'])['reason'], 'accept: malformed rejected');
// stored token that is older than the highest accepted: not usable (anti-replay)
eq('grace', $ev($tok, $NOW)['status'], 'stored token older than last accepted issued_at: grace');
// the date schedule
eq('grace', $ev(mk_token(['paid_until' => $day(-3)], $KP['private']))['status'], 'paid_until 3 days ago: grace');
eq('read_only', $ev(mk_token(['paid_until' => $day(-20)], $KP['private']))['status'], 'paid_until 20 days ago: read_only');
eq('suspended', $ev(mk_token(['paid_until' => $day(-40)], $KP['private']))['status'], 'paid_until 40 days ago: suspended');
eq('read_only', $ev(mk_token(['status' => 'read_only'], $KP['private']))['status'], 'server says read_only while dates are fine: read_only');
eq('suspended', $ev(mk_token(['status' => 'suspended', 'override' => true], $KP['private']))['status'], 'owner forced suspended: suspended');
eq('active', $ev(mk_token(['status' => 'active', 'override' => true, 'paid_until' => $day(-90)], $KP['private']))['status'], 'owner forced active: active');
// old token (valid_until passed): the schedule alone keeps stepping down
$old = mk_token(['paid_until' => $day(-3), 'issued_at' => $NOW - 40 * $DAY, 'valid_until' => $NOW - 5 * $DAY], $KP['private']);
eq('grace', $ev($old)['status'], 'expired token, 3 days overdue by the schedule: grace');
// dates
$dts = rh_licence_dates(json_decode(base64_decode(strtr(mk_token(['paid_until' => '2026-06-30'], $KP['private'])['payload'], '-_', '+/')), true));
eq(['paid_until' => '2026-06-30', 'grace_end' => '2026-07-14', 'read_only_from' => '2026-07-15', 'read_only_end' => '2026-07-28', 'suspended_from' => '2026-07-29'], $dts, 'dates worked out from paid_until + grace + read-only days');
// free trial (panel BILLING.md Part 3): kept only from a verified payload; old answers without the fields = not a trial
eq(['trial' => false, 'trial_until' => null], rh_licence_trial(null), 'trial: no payload = not a trial');
$r = $ev(mk_token([], $KP['private']));
check($r['trial'] === false && $r['trial_until'] === null, 'trial: an older answer without trial fields is not a trial');
$r = $ev(mk_token(['trial' => true, 'trial_until' => $day(5), 'paid_until' => $day(5)], $KP['private']));
check($r['status'] === 'active' && $r['trial'] === true && $r['trial_until'] === $day(5), 'trial: kept from a verified answer');
eq(false, $ev(mk_token(['trial' => 'true', 'trial_until' => $day(5)], $KP['private']))['trial'], 'trial: only boolean true counts');
eq(false, $ev(mk_token(['trial' => true, 'trial_until' => '2026-02-30'], $KP['private']))['trial'], 'trial: an invalid end date is not a trial');
eq(false, $ev(mk_token(['trial' => false, 'trial_until' => $day(5)], $KP['private']))['trial'], 'trial: false (converted) is not a trial');
$tt = mk_token(['trial' => true, 'trial_until' => $day(5)], $KP['private']);
$pl = json_decode(base64_decode(strtr($tt['payload'], '-_', '+/')), true); $pl['trial_until'] = $day(500);
$tt['payload'] = b64u(json_encode($pl, JSON_UNESCAPED_SLASHES));
check($ev($tt)['trial'] === false && $ev($tt)['status'] === 'grace', 'trial: an edited trial date fails the signature (not a trial, grace)');
// trial wording (pure): the banner in the last 7 days, "Your free trial has ended" instead of "Payment overdue" after it
$tw = static function (array $st): string { return rh_licence_banner_text($st + ['reason' => 'ok', 'source' => 'server', 'dates' => [], 'contact' => '']); };
eq('Free trial: 5 days left — contact ProManaged IT to continue.', $tw(['status' => 'active', 'trial' => true, 'trial_until' => $day(5), 'contact' => 'ProManaged IT']), 'trial banner: days left and who to contact');
eq('Free trial: 1 day left — contact ' . rh_system_support_words() . ' to continue.', $tw(['status' => 'active', 'trial' => true, 'trial_until' => $day(1)]), 'trial banner: 1 day, no contact set');
eq('Free trial: 7 days left — contact ' . rh_system_support_words() . ' to continue.', $tw(['status' => 'active', 'trial' => true, 'trial_until' => $day(7)]), 'trial banner: shown from 7 days before the end');
eq('Free trial: last day — contact ' . rh_system_support_words() . ' to continue.', $tw(['status' => 'active', 'trial' => true, 'trial_until' => $day(0)]), 'trial banner: the last day');
eq('', $tw(['status' => 'active', 'trial' => true, 'trial_until' => $day(8)]), 'trial banner: nothing 8 days before the end');
eq('', $tw(['status' => 'active', 'trial' => false, 'trial_until' => $day(3)]), 'no trial: active has no banner');
$ro = $tw(['status' => 'read_only', 'trial' => true, 'trial_until' => $day(-1), 'dates' => ['suspended_from' => $day(3)]]);
check(strpos($ro, 'Your free trial has ended — the system is read-only.') === 0 && strpos($ro, 'Payment overdue') === false && strpos($ro, 'check guests out') !== false, 'trial ended, read-only: trial wording', $ro);
$gr = $tw(['status' => 'grace', 'trial' => true, 'trial_until' => $day(-1), 'dates' => ['read_only_from' => $day(2)]]);
check(strpos($gr, 'Your free trial has ended — the system will become read-only on') === 0, 'trial ended, grace: trial wording', $gr);
check(strpos($tw(['status' => 'read_only', 'trial' => false]), 'Payment overdue — the system is read-only.') === 0, 'not a trial: the payment-overdue wording is unchanged');
eq('Your system is paused because your free trial has ended. Your data is safe. Please contact ProManaged to switch it back on.',
    rh_licence_refusal_message(['status' => 'suspended', 'contact' => 'ProManaged', 'trial' => true, 'trial_until' => $day(-5)]), 'trial ended, suspended: refusal says the trial ended');
check(strpos(rh_licence_refusal_message(['status' => 'read_only', 'trial' => true, 'trial_until' => $day(-1)]), 'Not saved: the system is in view-only mode because your free trial has ended.') === 0, 'trial ended, read-only: refusal says the trial ended');
$lockedTrial = $child("require '" . $root . "/includes/licence-guard.php'; rh_licence_render_locked_page(['status' => 'suspended', 'trial' => true, 'trial_until' => '2026-01-01', 'contact' => 'ProManaged']);");
check(strpos($lockedTrial, 'Your free trial has ended, so the staff system is paused for now.') !== false && strpos($lockedTrial, 'overdue') === false
    && strpos($lockedTrial, 'once your subscription is set up and paid') !== false, 'trial ended: the paused page says the trial ended', substr($lockedTrial, 0, 300));
$lockedPaid = $child("require '" . $root . "/includes/licence-guard.php'; rh_licence_render_locked_page(['status' => 'suspended', 'contact' => 'ProManaged']);");
check(strpos($lockedPaid, 'The subscription payment is overdue, so the staff system is paused for now.') !== false && strpos($lockedPaid, 'once the payment is recorded') !== false, 'not a trial: the paused page wording is unchanged');
// lazy-check schedule
check(rh_licence_check_due(['last_check_at' => 0, 'last_error' => ''], $NOW), 'check due: never checked');
check(!rh_licence_check_due(['last_check_at' => $NOW - 1800, 'last_error' => ''], $NOW), 'check not due: half an hour ago (hourly by default)');
check(rh_licence_check_due(['last_check_at' => $NOW - 3700, 'last_error' => ''], $NOW), 'check due: over an hour ago (hourly by default)');
check(rh_licence_check_interval_seconds() === 3600, 'default check interval is one hour');
check(rh_licence_check_due(['last_check_at' => $NOW - 90000, 'last_error' => ''], $NOW), 'check due: over a day ago');
check(rh_licence_check_due(['last_check_at' => $NOW - 2000, 'last_error' => 'x'], $NOW), 'check due: failed, retry after 30 minutes');
check(!rh_licence_check_due(['last_check_at' => $NOW - 600, 'last_error' => 'x'], $NOW), 'check not due: failed 10 minutes ago');

// ================= 3. checking against a stub panel =================
$keys = rh_licence_keys('licence_');
$keys[] = rh_licence_key_setting(); // the portal-saved key row is restored / removed too
$keys[] = 'licence_backup_requested_at'; // backup request rows (2026-11-09): restored / removed too
$keys[] = 'licence_backup_seen_at';
$keys[] = 'licence_deploy_requested'; // Update from Remote record (2026-11-23): restored / removed too
$saved = [];
foreach ($keys as $k) {
    $s = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = ?'); $s->execute([$k]);
    $v = $s->fetchColumn(); $saved[$k] = ($v === false) ? null : (string)$v;
}
// Start clean even on a site that already holds a real licence answer (Liwonde): the rows saved above are put back
// exactly as they were by $cleanup below, so the real token survives the test.
foreach ($keys as $k) {
    $pdo->prepare('DELETE FROM site_settings WHERE setting_key = ?')->execute([$k]);
    if (function_exists('deleteCache')) { deleteCache('setting_' . $k); }
}
$stubDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rh_licence_stub_' . bin2hex(random_bytes(4));
mkdir($stubDir);
file_put_contents($stubDir . '/router.php', '<?php $d=getenv("STUB_DIR"); file_put_contents($d."/last.json", json_encode(["body"=>file_get_contents("php://input"),"ctype"=>$_SERVER["CONTENT_TYPE"]??"","method"=>$_SERVER["REQUEST_METHOD"]])); $c=(int)@file_get_contents($d."/code.txt"); http_response_code($c?:200); header("Content-Type: application/json"); echo (string)@file_get_contents($d."/answer.json");');
$port = random_int(18200, 18899);
putenv('STUB_DIR=' . $stubDir);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $stubDir . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $stubDir . '/out.txt', 'w'], 2 => ['file', $stubDir . '/err.txt', 'w']], $pipes, $stubDir);
$up = false;
for ($i = 0; $i < 60 && !$up; $i++) { $c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2); if ($c) { fclose($c); $up = true; } else { usleep(100000); } }
$cleanup = function () use ($pdo, $keys, $saved, $proc, $stubDir): void {
    foreach ($keys as $k) {
        if ($saved[$k] === null) { $pdo->prepare('DELETE FROM site_settings WHERE setting_key = ?')->execute([$k]); }
        else { $pdo->prepare('UPDATE site_settings SET setting_value = ? WHERE setting_key = ?')->execute([$saved[$k], $k]); }
        if (function_exists('deleteCache')) { deleteCache('setting_' . $k); }
    }
    if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
    foreach (glob($stubDir . '/*') ?: [] as $f) { @unlink($f); }
    @rmdir($stubDir);
};
register_shutdown_function($cleanup);
check($up, 'stub panel started on 127.0.0.1:' . $port);

if ($up) {
    $_ENV['LICENCE_TENANT'] = $TENANT; putenv('LICENCE_TENANT=' . $TENANT);
    $_ENV['LICENCE_KEY'] = 'secret-test-key-123'; putenv('LICENCE_KEY=secret-test-key-123');
    $_ENV['LICENCE_URL'] = 'http://127.0.0.1:' . $port . '/api/licence.php'; putenv('LICENCE_URL=' . $_ENV['LICENCE_URL']);
    $GLOBALS['_SITE_SETTINGS']['site_url'] = 'https://www.' . $DOMAIN . '/';
    check(rh_licence_enabled(), 'configured: licensing on');
    eq($DOMAIN, rh_licence_site_domain(), 'site domain = normalised host of site_url');

    $serve = static function (?array $token, int $code = 200, ?string $raw = null) use ($stubDir) {
        file_put_contents($stubDir . '/code.txt', (string)$code);
        file_put_contents($stubDir . '/answer.json', $raw ?? json_encode($token));
        @unlink($stubDir . '/last.json');
    };
    $store = static function () use ($pdo) { return rh_licence_store_read($pdo); };

    // first run with nothing stored
    $s0 = $store();
    eq('', $s0['token'], 'start: no token stored');
    eq('active', rh_licence_status(true)['status'], 'configured, nothing stored yet: active');

    // 3a. the panel is down / refuses: nothing stored, still active, error recorded, key never in it
    $serve(null, 403, '{"error":"denied"}');
    $r = rh_licence_check_now();
    check(!$r['ok'] && strpos($r['error'], 'HTTP 403') !== false && strpos($r['error'], '(denied)') !== false, 'denied: error recorded with code and reason', $r['error']);
    $s = $store();
    eq('', $s['token'], 'denied: nothing stored');
    check($s['last_check_at'] >= $NOW - 5, 'denied: last check time written');
    check(strpos($s['last_error'], 'secret-test-key') === false, 'error text never contains the key');
    eq('active', rh_licence_status(true)['status'], 'denied on first run: still active');
    $last = json_decode((string)file_get_contents($stubDir . '/last.json'), true);
    $req = json_decode((string)($last['body'] ?? ''), true);
    eq('POST', $last['method'] ?? '', 'request is a POST');
    check(stripos((string)($last['ctype'] ?? ''), 'application/json') === 0, 'request sent as application/json');
    eq(['tenant', 'domain', 'key', 'version'], array_slice(array_keys((array)$req), 0, 4), 'request fields');
    // backup report (2026-11-09): only dates, size and an error code - never a path, a file name, an error text or hotel data
    $bk = $req['backup'] ?? null;
    // staff_done_id / staff_error: the staff step's own check-in fields (includes/licence-staff.php, tested in licence_staff.php).
    // maintenance_seen (2026-11-23): the id of the panel's maintenance window this site holds (includes/licence-maintenance.php).
    // deploy (2026-11-23): Update from Remote {seen_id, done_id, ok, msg, sha} (scripts/deploy-check.php, tested in licence_deploy.php).
    // terms_accepted (2026-12-03): {version, by, at} until the panel answers accepted (includes/licence-extras.php, tested in licence_extras.php).
    $dp = $req['deploy'] ?? null;
    check(array_diff(array_keys((array)$req), ['tenant', 'domain', 'key', 'version', 'backup', 'staff_done_id', 'staff_error', 'maintenance_seen', 'deploy', 'terms_accepted']) === []
        && ($dp === null || (is_array($dp) && array_diff(array_keys($dp), ['seen_id', 'done_id', 'ok', 'msg', 'sha']) === []
            && is_int($dp['seen_id'] ?? null) && is_int($dp['done_id'] ?? null) && (!array_key_exists('ok', $dp) || is_bool($dp['ok']))
            && (!array_key_exists('msg', $dp) || (is_string($dp['msg']) && strlen($dp['msg']) <= 500))
            && (!array_key_exists('sha', $dp) || preg_match('/^[0-9a-f]{40}$/D', (string)$dp['sha']) === 1)))
        && strlen((string)($last['body'] ?? '')) <= 4096
        && (!array_key_exists('maintenance_seen', (array)$req) || is_int($req['maintenance_seen']))
        && (!array_key_exists('staff_done_id', (array)$req) || is_int($req['staff_done_id']))
        && (!array_key_exists('staff_error', (array)$req) || (is_string($req['staff_error']) && mb_strlen($req['staff_error']) <= 240))
        && ($bk === null || (array_keys($bk) === ['last_at', 'size', 'error_at', 'error_code', 'offsite_at', 'requested_seen']
            && is_int($bk['last_at']) && is_int($bk['size']) && is_int($bk['error_at']) && is_int($bk['offsite_at']) && is_int($bk['requested_seen'])
            && preg_match('/^[a-z_]{0,30}$/', $bk['error_code']) === 1)),
        'request carries at most the backup report, as numbers and an error code only', json_encode($bk));
    eq([$TENANT, $DOMAIN], [$req['tenant'] ?? '', $req['domain'] ?? ''], 'request tenant and domain');

    // 3b. answers that must NOT be stored
    $good = mk_token(['paid_until' => $day(-3), 'issued_at' => $NOW - 30], $KP['private']);
    foreach ([
        'bad signature (other key)' => mk_token(['issued_at' => $NOW - 30], $OTHER['private']),
        'other domain' => mk_token(['domain' => 'elsewhere.example'], $KP['private']),
        'other tenant' => mk_token(['tenant' => 'someone-else'], $KP['private']),
    ] as $why => $t) {
        $serve($t);
        $r = rh_licence_check_now();
        $s = $store();
        check(!$r['ok'] && $s['token'] === '' && $s['last_issued_at'] === 0 && $s['last_error'] !== '', "not stored: $why", $r['error']);
    }
    $serve(null, 200, 'this is not json');
    $r = rh_licence_check_now();
    check(!$r['ok'] && $store()['token'] === '', 'not stored: garbage answer');

    // 3c. a good answer is stored and used
    $serve($good);
    $r = rh_licence_check_now();
    check($r['ok'] && $r['status'] === 'grace', 'good answer accepted (3 days overdue = grace)', json_encode($r));
    $s = $store();
    check($s['token'] !== '' && $s['last_issued_at'] === $NOW - 30 && $s['last_error'] === '', 'good answer stored, issued_at recorded, error cleared');
    eq('grace', rh_licence_status(true)['status'], 'status now comes from the stored token');
    eq(json_decode($s['token'], true)['payload'], $good['payload'], 'stored token is exactly the verified answer');
    $bkRow = static function () use ($pdo): ?string {
        $q = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'licence_backup_requested_at'");
        $q->execute();
        $v = $q->fetchColumn();
        return $v === false ? null : (string)$v;
    };
    eq(null, $bkRow(), 'an answer without a backup request stores none');

    // 3d. an older answer afterwards (a replay of an older state) is refused; the stored one stays
    $older = mk_token(['paid_until' => $day(30), 'issued_at' => $NOW - 5000], $KP['private']);
    $serve($older);
    $r = rh_licence_check_now();
    $s2 = $store();
    check(!$r['ok'] && $s2['token'] === $s['token'] && $s2['last_issued_at'] === $s['last_issued_at'], 'older issued_at refused, stored token unchanged', $r['error']);
    eq('grace', rh_licence_status(true)['status'], 'status unchanged after a replay attempt');

    // 3e. a newer answer replaces it
    $serve(mk_token(['paid_until' => $day(25), 'issued_at' => $NOW - 10, 'backup_requested_at' => $NOW - 100,
        'deploy_requested' => ['id' => $NOW - 50, 'at' => $NOW - 50]], $KP['private']));
    $r = rh_licence_check_now();
    check($r['ok'] && $r['status'] === 'active' && $store()['last_issued_at'] === $NOW - 10, 'newer answer accepted (paid again): active');
    eq((string)($NOW - 100), $bkRow(), 'the panel\'s signed backup request is remembered (acted on after the reply)');
    $dqRow = static function () use ($pdo): ?string {
        $q = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'licence_deploy_requested'");
        $q->execute();
        $v = $q->fetchColumn();
        return $v === false ? null : (string)$v;
    };
    eq(json_encode(['id' => $NOW - 50, 'at' => $NOW - 50]), $dqRow(), 'the panel\'s signed Update from Remote request is recorded');
    $vst = rh_licence_status(true);
    eq($NOW - 50, rh_licence_deploy_want($vst['reason'] === 'ok' ? $vst['payload'] : null, 0, 0, time()), 'deploy-check --want would pick it up from the re-verified token');

    // 3f. the owner switches the hotel off at the panel: read_only then suspended answers
    $serve(mk_token(['paid_until' => $day(-20), 'issued_at' => $NOW - 5], $KP['private']));
    check(rh_licence_check_now()['status'] === 'read_only', 'panel answer read-only dates: read_only');
    eq(json_encode(['id' => $NOW - 50, 'at' => $NOW - 50]), $dqRow(), 'an answer without deploy_requested (older panel) leaves the record as it is');
    $serve(mk_token(['status' => 'suspended', 'override' => true, 'issued_at' => $NOW - 2], $KP['private']));
    check(rh_licence_check_now()['status'] === 'suspended', 'panel forced suspended: suspended');

    // 3g. the panel unreachable: nothing changes, no throw
    $_ENV['LICENCE_URL'] = 'http://127.0.0.1:1/api/licence.php'; putenv('LICENCE_URL=' . $_ENV['LICENCE_URL']);
    $before = $store();
    $r = rh_licence_check_now();
    $after = $store();
    check(!$r['ok'] && $after['token'] === $before['token'] && $after['last_error'] !== '', 'unreachable: error recorded, stored token kept', $r['error']);
    eq('suspended', rh_licence_status(true)['status'], 'unreachable panel never loosens a suspended status');
    $_ENV['LICENCE_URL'] = 'http://example.com/api/licence.php'; putenv('LICENCE_URL=' . $_ENV['LICENCE_URL']);
    $r = rh_licence_check_now();
    check(!$r['ok'] && strpos($r['error'], 'https') !== false, 'plain http to a remote host is refused', $r['error']);
    $_ENV['LICENCE_URL'] = 'http://127.0.0.1:' . $port . '/api/licence.php'; putenv('LICENCE_URL=' . $_ENV['LICENCE_URL']);

    // 3h. onlyIfDue skips a check that is not due
    $serve(mk_token(['paid_until' => $day(25), 'issued_at' => $NOW - 1], $KP['private']));
    rh_licence_store_write($pdo, 'last_check_at', (string)time());
    rh_licence_store_write($pdo, 'last_error', '');
    $r = rh_licence_check_now(true);
    check(!$r['ran'] && !file_exists($stubDir . '/last.json'), 'lazy check not due: panel not contacted');
    rh_licence_store_write($pdo, 'last_check_at', (string)(time() - 90000));
    $r = rh_licence_check_now(true);
    check($r['ran'] && $r['ok'], 'lazy check due: ran and accepted');

    // 3i. editing the stored record by hand: grace; deleting it: grace (not active)
    $row = $store();
    $t = json_decode($row['token'], true);
    $pl = json_decode(base64_decode(strtr($t['payload'], '-_', '+/')), true); $pl['status'] = 'active'; $pl['paid_until'] = $day(900);
    $t['payload'] = b64u(json_encode($pl, JSON_UNESCAPED_SLASHES));
    rh_licence_store_write($pdo, 'token', json_encode($t));
    eq('grace', rh_licence_status(true)['status'], 'stored token edited in the database: grace');
    rh_licence_store_write($pdo, 'token', '');
    eq('grace', rh_licence_status(true)['status'], 'stored token deleted from the database: grace');
    // domain change: the same stored token no longer matches this site
    rh_licence_store_write($pdo, 'token', $row['token']);
    eq('active', rh_licence_status(true)['status'], 'restored genuine token: active');
    $GLOBALS['_SITE_SETTINGS']['site_url'] = 'https://another-site.example/';
    eq('grace', rh_licence_status(true)['status'], 'site address changed: stored token no longer matches, grace');
    $GLOBALS['_SITE_SETTINGS']['site_url'] = 'https://www.' . $DOMAIN . '/';

    // the lazy check only registers for staff pages, never in CLI
    rh_licence_maybe_check_after_response();
    check(true, 'lazy registration is a no-op in CLI');

    // 3j. banner and words per status (token stored as read_only, grace, suspended)
    $words = static function (array $over) use ($KP, $pdo) {
        rh_licence_store_write($pdo, 'token', json_encode(mk_token($over, $KP['private'])));
        rh_licence_store_write($pdo, 'last_issued_at', '0');
        $st = rh_licence_status(true);
        ob_start(); rh_licence_render_banner(); $html = ob_get_clean();
        return [$st, $html];
    };
    [$st, $html] = $words(['paid_until' => $day(-3)]);
    check($st['status'] === 'grace' && strpos($html, 'Payment overdue') !== false && strpos($html, 'will become read-only on') !== false
        && strpos($html, rh_licence_date_words($st['dates']['read_only_from'])) !== false && strpos($html, 'days left') !== false, 'grace banner: overdue, read-only date, days left', $html);
    check(strpos($html, 'alert-warning') !== false && stripos($html, 'sparkle') === false && stripos($html, 'magic') === false, 'grace banner uses the calm warning style');
    [$st, $html] = $words(['paid_until' => $day(-20)]);
    check($st['status'] === 'read_only' && strpos($html, 'read-only') !== false && strpos($html, 'check guests out') !== false, 'read-only banner says what still works');
    [$st, $html] = $words(['paid_until' => $day(-40)]);
    check($st['status'] === 'suspended' && $html === '', 'suspended: no banner (the page is locked instead)');
    [$st, $html] = $words(['paid_until' => $day(30)]);
    check($st['status'] === 'active' && $html === '', 'active: no banner');
    // free trial through the stored token (panel BILLING.md Part 3)
    [$st, $html] = $words(['paid_until' => $day(4), 'trial' => true, 'trial_until' => $day(4), 'grace_days' => 0, 'readonly_days' => 3]);
    check($st['status'] === 'active' && $st['trial'] === true && strpos($html, 'Free trial: 4 days left') !== false && strpos($html, 'to continue') !== false
        && strpos($html, 'alert-warning') !== false, 'trial, 4 days left: calm trial banner', $html);
    [$st, $html] = $words(['paid_until' => $day(20), 'trial' => true, 'trial_until' => $day(20), 'grace_days' => 0, 'readonly_days' => 3]);
    check($st['status'] === 'active' && $html === '', 'trial, 20 days left: no banner yet');
    [$st, $html] = $words(['paid_until' => $day(-1), 'trial' => true, 'trial_until' => $day(-1), 'grace_days' => 0, 'readonly_days' => 3]);
    check($st['status'] === 'read_only' && strpos($html, 'Your free trial has ended') !== false && strpos($html, 'Payment overdue') === false, 'trial ended: read-only, trial wording', $html);
    [$st, $html] = $words(['paid_until' => $day(-5), 'trial' => true, 'trial_until' => $day(-5), 'grace_days' => 0, 'readonly_days' => 3]);
    check($st['status'] === 'suspended' && $html === '' && strpos(rh_licence_refusal_message($st), 'your free trial has ended') !== false, 'trial ended long ago: suspended, refusal says so');
    [$st, $html] = $words(['paid_until' => $day(-3), 'trial' => false, 'trial_until' => $day(-3)]);
    check($st['status'] === 'grace' && $st['trial'] === false && strpos($html, 'Payment overdue') !== false, 'converted trial (trial false): normal overdue wording', $html);
    // the stub panel answers with a trial: stored and read back with its fields
    rh_licence_store_write($pdo, 'last_issued_at', '0');
    $serve(mk_token(['paid_until' => $day(6), 'trial' => true, 'trial_until' => $day(6), 'grace_days' => 0, 'readonly_days' => 3, 'issued_at' => $NOW - 3], $KP['private']));
    $r = rh_licence_check_now();
    $st = rh_licence_status(true);
    check($r['ok'] && $st['trial'] === true && $st['trial_until'] === $day(6) && $st['status'] === 'active', 'stub panel trial answer: stored, trial fields kept', json_encode([$r, $st['trial'] ?? null]));
    check(strpos(rh_licence_refusal_message(['status' => 'read_only']), 'Not saved') === 0, 'read-only refusal says it was not saved');
check(rh_licence_refusal_message(['status' => 'suspended', 'contact' => 'ProManaged']) === 'Your system is paused because the subscription payment is overdue. Your data is safe. Please contact ProManaged to switch it back on.', 'suspended refusal is the short friendly message');

    // 3k. licence key changed from the portal (owner 2026-11-07)
    $ENVKEY = 'secret-test-key-123'; $NEWKEY = 'portal-key-ABCD-9999'; $OVR = rh_licence_key_setting();
    $ovrRow = static function () use ($pdo, $OVR) { $q = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = ?'); $q->execute([$OVR]); $v = $q->fetchColumn(); return $v === false ? null : (string)$v; };
    $sentKey = static function () use ($stubDir) { $l = json_decode((string)@file_get_contents($stubDir . '/last.json'), true); return (json_decode((string)($l['body'] ?? ''), true)['key'] ?? null); };
    rh_licence_store_write($pdo, 'last_issued_at', '0');
    eq(null, $ovrRow(), 'key: no saved key to start with');
    $ki = rh_licence_key_info();
    check($ki['source'] === 'server' && $ki['key'] === $ENVKEY && $ki['hint'] === '…' . substr($ENVKEY, -4), 'key: with nothing saved the .env key is used; hint is only its last 4');
    eq($ENVKEY, rh_licence_config()['key'], 'key: config key = .env key');
    eq('', rh_licence_config(false)['key'], 'key: status path does not load the key');
    // format refused before anything is sent
    $serve(mk_token(['issued_at' => $NOW - 40], $KP['private']));
    foreach (['', 'short', 'has space in it 123', str_repeat('a', 201)] as $badKey) {
        $r = rh_licence_set_key($badKey);
        check(!$r['ok'] && $ovrRow() === null && !file_exists($stubDir . '/last.json'), 'key: malformed key refused, panel not contacted, nothing saved');
    }
    // refused by the panel: nothing changes
    $before = $store();
    $beforeStatus = rh_licence_status(true)['status'];
    foreach ([
        'panel denies the key (403)' => [null, 403, '{"error":"bad_key"}'],
        'another business key (answer for another tenant)' => [mk_token(['tenant' => 'someone-else', 'issued_at' => $NOW - 39], $KP['private']), 200, null],
        'answer signed by another authority' => [mk_token(['issued_at' => $NOW - 39], $OTHER['private']), 200, null],
        'answer for another domain' => [mk_token(['domain' => 'elsewhere.example', 'issued_at' => $NOW - 39], $KP['private']), 200, null],
        'older answer (replay)' => [mk_token(['issued_at' => $NOW - 5000], $KP['private']), 200, null],
        'garbage answer' => [null, 200, 'not json'],
    ] as $why => $a) {
        if ($why === 'older answer (replay)') { rh_licence_store_write($pdo, 'last_issued_at', (string)($NOW - 100)); $before = $store(); }
        $serve($a[0], $a[1], $a[2]);
        $r = rh_licence_set_key($NEWKEY);
        $afterS = $store();
        check(!$r['ok'] && $r['error'] !== '' && strpos($r['error'], $NEWKEY) === false && $sentKey() === $NEWKEY, "key test refused ($why): reason shown, key not in it, new key was the one tried");
        check($ovrRow() === null && $afterS === $before && rh_licence_status(true)['status'] === $beforeStatus, "key test refused ($why): key not saved, stored token / errors / status untouched");
    }
    rh_licence_store_write($pdo, 'last_issued_at', '0');
    // accepted: saved encrypted
    $serve(mk_token(['paid_until' => $day(30), 'issued_at' => $NOW - 38], $KP['private']));
    $r = rh_licence_set_key("  $NEWKEY  ");
    check($r['ok'] && $r['status'] === 'active' && $sentKey() === $NEWKEY, 'key test accepted: saved, status from the verified answer', json_encode($r));
    $raw = $ovrRow();
    check($raw !== null && strpos($raw, 'lk1:') === 0 && strpos($raw, $NEWKEY) === false && strpos($raw, base64_encode($NEWKEY)) === false, 'key stored encrypted, not plain');
    eq($NEWKEY, rh_licence_key_decrypt($raw), 'stored key decrypts back');
    check(rh_licence_key_decrypt('lk1:' . base64_encode(str_repeat('x', 40))) === '' && rh_licence_key_decrypt('plain') === '', 'junk or plain values never decrypt to a key');
    $ki = rh_licence_key_info();
    check($ki['source'] === 'saved' && $ki['key'] === $NEWKEY && $ki['hint'] === '…9999' && strpos($ki['hint'], 'ABCD') === false, 'saved key wins over .env; hint shows only the last 4');
    eq($NEWKEY, rh_licence_config()['key'], 'check-ins use the saved key');
    $serve(mk_token(['issued_at' => $NOW - 37], $KP['private']));
    $r = rh_licence_check_now();
    check($r['ok'] && $sentKey() === $NEWKEY, 'a normal check sends the saved key, not the .env one');
    check($store()['last_error'] === '' && strpos(json_encode($store()), $NEWKEY) === false, 'nothing stored in the licence rows contains the key');
    // a later failed test leaves the saved key alone
    $serve(null, 403, '{"error":"bad_key"}');
    $r = rh_licence_set_key('another-wrong-key-0000');
    check(!$r['ok'] && rh_licence_key_info()['key'] === $NEWKEY && $ovrRow() === $raw, 'failed test-and-save leaves the saved key exactly as it was');
    // wrong key on a normal check never changes status
    $stBefore = rh_licence_status(true)['status'];
    $r = rh_licence_check_now();
    check(!$r['ok'] && rh_licence_status(true)['status'] === $stBefore, 'a refused check (wrong key) never changes the status');
    // clear: back to the .env key
    eq(true, rh_licence_clear_key_override(), 'clear: saved key removed');
    $ki = rh_licence_key_info();
    check($ovrRow() === null && $ki['source'] === 'server' && $ki['key'] === $ENVKEY, 'clear: the .env key is used again');
    $serve(mk_token(['issued_at' => $NOW - 36], $KP['private']));
    $r = rh_licence_check_now();
    check($r['ok'] && $sentKey() === $ENVKEY, 'after clear, checks send the .env key');
    // an empty key anywhere: no unlock, no lock
    $_ENV['LICENCE_KEY'] = ''; putenv('LICENCE_KEY=');
    $stBefore = rh_licence_status(true)['status'];
    $r = rh_licence_check_now();
    check(!$r['ok'] && rh_licence_key_info()['source'] === 'none' && rh_licence_status(true)['status'] === $stBefore, 'no key at all: check fails with a reason, status unchanged');
    $_ENV['LICENCE_KEY'] = $ENVKEY; putenv('LICENCE_KEY=' . $ENVKEY);
    // licensing off: the portal key cannot be set or cleared
    $_ENV['LICENCE_TENANT'] = ''; putenv('LICENCE_TENANT=');
    @unlink($stubDir . '/last.json');
    $serve(mk_token(['issued_at' => $NOW - 35], $KP['private']));
    $r = rh_licence_set_key($NEWKEY);
    check(!$r['ok'] && $ovrRow() === null && !rh_licence_clear_key_override() && !file_exists($stubDir . '/last.json'), 'licensing off: set / clear refused, panel not contacted, nothing saved');
    $_ENV['LICENCE_TENANT'] = $TENANT; putenv('LICENCE_TENANT=' . $TENANT);
    // the page: admin only, CSRF, hidden field, never echoes or logs the key, URL / tenant never settable
    $pg = (string)file_get_contents($root . '/admin/licence.php');
    $pAdmin = strpos($pg, "!== 'admin'"); $pAct = strpos($pg, "'change_key'"); $pCsrf = strpos($pg, 'validateCsrfToken');
    check($pAdmin !== false && $pCsrf !== false && $pAct !== false && $pAdmin < $pCsrf && $pCsrf < $pAct, 'Licence page: admin check, then CSRF, then the key actions');
    check(strpos($pg, 'type="password" id="licence_key"') !== false && strpos($pg, 'autocomplete="off"') !== false && strpos($pg, 'Test and save') !== false && strpos($pg, 'Use the server file key again') !== false, 'Licence page: password field, autocomplete off, Test and save, use-server-key button');
    check(strpos($pg, "value=\"<?php echo \$h(\$_POST") === false && substr_count($pg, "\$_POST['licence_key']") === 1 && !preg_match('/LICENCE_(URL|TENANT)/', $pg) && strpos($pg, 'if ($st[\'configured\'])') !== false, 'Licence page: key never echoed back or logged, URL / tenant not settable, form only when licensing is on');
    check(strpos($pg, 'The key your provider gave you (also called the API key)') !== false, 'Licence page: helper wording');
$ping = is_file($root . '/api/licence-ping.php') ? (string)file_get_contents($root . '/api/licence-ping.php') : '';
check(strpos($ping, 'rh_licence_nudge();') !== false && strpos($ping, "echo '{\"ok\":true}';") !== false && strpos($ping, 'rh_licence_status') === false, 'ping endpoint only nudges and always answers the same (reveals nothing)');
    check(strpos(rh_licence_refusal_message(['status' => 'suspended']), 'data is safe') !== false, 'locked message says the data is safe');
}

// ================= 4. guard decisions =================
$D = static function (string $status, string $area, string $script, string $method = 'POST', array $get = [], array $post = []): bool {
    return rh_licence_decide($status, $area, $script, $method, $get, $post)['allow'];
};
foreach (['unconfigured', 'active', 'grace'] as $s) {
    check($D($s, 'admin', 'user-management.php', 'POST', [], ['action' => 'delete_user']) && $D($s, 'admin_api', 'toggle-module.php') && $D($s, 'station', 'void-order.php'), "$s: nothing is blocked");
}
$RO = 'read_only';
// allowed in read-only
check($D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'checkout']), 'ro: check a guest out (Bookings)');
check($D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'checkout_settle']), 'ro: settle a checkout');
check($D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'update_status', 'status' => 'checked-out']), 'ro: status change to checked-out');
check(!$D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'update_status', 'status' => 'checked-in']), 'ro: check-in refused');
check(!$D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'update_status', 'status' => 'cancelled']), 'ro: cancelling refused');
check($D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'consolidation_record']) && $D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'update_payment']), 'ro: record a payment on a booking');
check($D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'get_booking_details']) && $D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'checkout_assess']), 'ro: reads sent as POST still work');
check(!$D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'delete_booking']) && !$D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'modify_booking']) && !$D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'extend_stay']), 'ro: delete / modify / extend refused');
check(!$D($RO, 'admin', 'bookings.php', 'POST', [], ['action' => 'get_booking_details', 'booking_action' => 'cancel']), 'ro: a read action cannot smuggle a second, changing one');
check($D($RO, 'admin', 'booking-details.php', 'POST', [], ['booking_action' => 'checkout']), 'ro: Booking details checkout');
check(!$D($RO, 'admin', 'booking-details.php', 'POST', [], ['booking_action' => 'cancel']) && !$D($RO, 'admin', 'booking-details.php', 'POST', [], ['booking_action' => 'noshow']), 'ro: Booking details cancel / no-show refused');
check($D($RO, 'admin', 'booking-details.php', 'POST', [], ['update_payment' => '1', 'payment_status' => 'paid']), 'ro: Booking details record payment (bare field)');
check(!$D($RO, 'admin', 'booking-details.php', 'POST', [], ['add_note' => '1']) && !$D($RO, 'admin', 'booking-details.php', 'POST', [], ['adjust_dates' => '1']) && !$D($RO, 'admin', 'booking-details.php', 'POST', [], ['charge_action' => 'add_charge']), 'ro: notes, date changes, new charges refused');
check(!$D($RO, 'admin', 'booking-details.php', 'POST', [], ['update_payment' => '1', 'booking_action' => 'cancel']), 'ro: payment field cannot smuggle a cancel');
check($D($RO, 'admin', 'payment-add.php') && $D($RO, 'admin', 'ajax-receipt.php') && $D($RO, 'admin', 'document-download.php') && $D($RO, 'admin', 'licence.php') && $D($RO, 'admin', 'change-password.php'), 'ro: payments, receipts, downloads, licence page, own password');
check($D($RO, 'admin', 'pos.php', 'POST', [], ['action' => 'pay_existing']) && $D($RO, 'admin', 'stock-orders.php', 'POST', [], ['action' => 'settle_order']) && $D($RO, 'admin', 'restaurant-tables.php', 'POST', [], ['action' => 'settle_table_order']), 'ro: settle an existing tab / order / table');
check($D($RO, 'admin', 'conference-management.php', 'POST', [], ['action' => 'record_payment']) && $D($RO, 'admin', 'events-inquiries.php', 'POST', [], ['action' => 'record_payment']) && $D($RO, 'admin', 'gym-inquiries.php', 'POST', [], ['action' => 'record_payment']) && !$D($RO, 'admin', 'conference-management.php', 'POST', [], ['action' => 'update_amount']) && !$D($RO, 'admin', 'conference-management.php', 'POST', [], ['action' => 'cancel']), 'ro: record a payment on a conference / event / gym account; amounts and cancels refused');
check(!$D($RO, 'admin', 'pos.php', 'POST', [], []) && !$D($RO, 'admin', 'pos.php', 'POST', [], ['action' => 'add_to_tab']) && !$D($RO, 'admin', 'pos.php', 'POST', [], ['action' => 'park']), 'ro: a NEW sale (till default action) / new tab line refused');
check(!$D($RO, 'admin', 'pos.php', 'POST', [], ['action' => 'refund_order']) && !$D($RO, 'admin', 'pos.php', 'POST', [], ['action' => 'set_float']), 'ro: refunds and opening a float refused');
check($D($RO, 'admin', 'pos.php', 'POST', [], ['action' => 'close_shift']) && $D($RO, 'admin', 'pos-accounting.php', 'POST', [], ['action' => 'close_shift']), 'ro: closing an open shift (cashing up) allowed');
check(!$D($RO, 'admin', 'pos.php', 'GET', ['ajax' => 'toggle_item']) && $D($RO, 'admin', 'pos.php', 'GET', ['ajax' => 'tabs']) && $D($RO, 'admin', 'pos.php', 'GET'), 'ro: the till GET item toggle refused, other till GETs fine');
check($D($RO, 'admin', 'bookings.php', 'GET', ['export' => 'csv']) && $D($RO, 'admin', 'dashboard.php', 'GET') && $D($RO, 'admin', 'bookings.php', 'GET', ['action' => 'checkout']), 'ro: pages and exports open');
check($D($RO, 'admin', 'backup-management.php', 'POST', [], ['action' => 'run_backup']) && !$D($RO, 'admin', 'backup-management.php', 'POST', [], ['action' => 'restore']) && !$D($RO, 'admin', 'backup-management.php', 'POST', [], ['action' => 'delete_backups']), 'ro: backups run; restore and delete refused');
foreach (['create-booking.php', 'edit-booking.php', 'user-management.php', 'booking-settings.php', 'room-management.php', 'menu-management.php', 'stock-ingredients.php', 'data-import.php', 'stock-clear.php', 'invoices.php', 'payment-refund.php', 'cache-management.php', 'api-keys.php'] as $pg) {
    check(!$D($RO, 'admin', $pg, 'POST', [], ['action' => 'save', 'x' => '1']) && !$D($RO, 'admin', $pg, 'POST', [], ['name' => 'x']), "ro: $pg change refused");
}
check($D($RO, 'admin_api', 'presence.php') && $D($RO, 'admin_api', 'global-search.php') && $D($RO, 'admin_api', 'nav-favorites.php'), 'ro: presence / search / favourites bookkeeping');
check(!$D($RO, 'admin_api', 'ai-action.php', 'POST', [], ['action' => 'confirm']) && !$D($RO, 'admin_api', 'toggle-module.php') && !$D($RO, 'admin_api', 'apply-preset.php') && !$D($RO, 'admin_api', 'menu-recipe.php', 'POST', [], ['action' => 'save_recipe']) && !$D($RO, 'admin_api', 'room-pictures.php', 'DELETE'), 'ro: Assistant confirmed actions and admin/api writes refused');
check($D($RO, 'admin_api', 'credit-notes.php', 'GET', ['action' => 'lookup']) && $D($RO, 'admin_api', 'menu-recipe.php', 'GET', ['action' => 'get_recipe']) && $D($RO, 'admin_api', 'review-stats.php', 'GET'), 'ro: admin/api reads work');
check(!$D($RO, 'station', 'kds-action.php', 'POST', [], ['action' => 'bump_ticket']) && !$D($RO, 'station', 'kds-action.php', 'GET', ['action' => 'bump_ticket']), 'ro: kitchen bump refused whatever the method');
check($D($RO, 'station', 'kds-action.php', 'GET', ['action' => 'feed']) && $D($RO, 'station', 'kds-action.php', 'GET') && $D($RO, 'station', 'kds-action.php', 'POST', [], ['action' => 'ack_message']), 'ro: KDS feed and acknowledgements work');
check(!$D($RO, 'station', 'cancel-order.php') && !$D($RO, 'station', 'void-order.php') && !$D($RO, 'station', 'delete-order.php'), 'ro: cancel / void / delete order refused');
check($D($RO, 'station', 'pos-notifications.php', 'POST', [], ['action' => 'poll']) && $D($RO, 'station', 'reports-export.php', 'GET') && $D($RO, 'station', 'pos-tab-detail.php', 'GET'), 'ro: notifications, report export, tab detail');
check($D($RO, 'other', 'booking.php') && $D($RO, 'other', 'submit-review.php') && $D($RO, 'other', 'bookings.php'), 'ro: guest website never gated');
// suspended
$SU = 'suspended';
check(!$D($SU, 'admin', 'dashboard.php', 'GET') && !$D($SU, 'admin', 'bookings.php', 'GET') && !$D($SU, 'admin', 'bookings.php', 'POST', [], ['action' => 'checkout']) && !$D($SU, 'admin', 'pos.php', 'POST', [], ['action' => 'pay_existing']), 'suspended: admin pages locked, even checkout and payments');
check($D($SU, 'admin', 'licence.php', 'GET') && $D($SU, 'admin', 'licence.php', 'POST', [], ['action' => 'check_now']), 'suspended: the Licence page and its Check now stay open');
check($D($SU, 'admin', 'document-download.php', 'GET') && $D($SU, 'admin', 'bookings.php', 'GET', ['export' => 'csv']) && $D($SU, 'admin', 'payments.php', 'GET', ['export' => 'csv']) && $D($SU, 'admin', 'kds-report.php', 'GET', ['format' => 'csv']), 'suspended: data export stays open');
check(!$D($SU, 'admin', 'dashboard.php', 'GET', ['download' => '1']) && !$D($SU, 'admin', 'bookings.php', 'GET', ['export' => 'pdf']) && !$D($SU, 'admin', 'pos.php', 'GET', ['format' => 'csv']) && !$D($SU, 'admin', 'bookings.php', 'GET', ['export' => 'x']) && !$D($SU, 'admin', 'user-management.php', 'GET', ['export' => 'csv']) && !$D($SU, 'admin', 'kds-report.php', 'GET', ['export' => 'csv']), 'suspended: a made-up ?export / ?download / ?format cannot open a page that has no such export');
check($D($SU, 'admin', 'quotations.php', 'GET', ['download' => '12']) && $D($SU, 'admin', 'receipts.php', 'GET', ['export' => 'csv']) && $D($SU, 'admin', 'stock-reports.php', 'GET', ['export' => 'csv']) && $D($SU, 'admin', 'end-of-day-report.php', 'GET', ['export' => 'csv']), 'suspended: the other real exports stay open');
check($D($SU, 'admin', 'backup-management.php', 'GET') && $D($SU, 'admin', 'backup-management.php', 'GET', ['download' => 'x']) && $D($SU, 'admin', 'backup-management.php', 'POST', [], ['action' => 'run_backup']) && !$D($SU, 'admin', 'backup-management.php', 'POST', [], ['action' => 'restore']), 'suspended: backups can be taken and downloaded, not restored');
check(!$D($SU, 'admin', 'bookings.php', 'POST', [], ['export' => 'csv']), 'suspended: a POST cannot pose as an export');
check(!$D($SU, 'admin_api', 'ai-chat.php') && !$D($SU, 'admin_api', 'presence.php') && !$D($SU, 'station', 'kds-action.php', 'GET', ['action' => 'feed']) && !$D($SU, 'station', 'void-order.php'), 'suspended: admin/api and station APIs refused (423)');
check($D($SU, 'admin_api', 'end-of-day-pdf.php', 'GET') && $D($SU, 'station', 'reports-export.php', 'GET'), 'suspended: report exports stay open');
check($D($SU, 'other', 'index.php') && $D($SU, 'other', 'booking.php', 'POST') && $D($SU, 'other', 'contact.php', 'POST'), 'suspended: guest website never gated');
// targets
eq(['admin', 'bookings.php'], rh_licence_request_target('/admin/bookings.php'), 'target: admin page');
eq(['admin', 'bookings.php'], rh_licence_request_target('/hotel/admin/Bookings.php'), 'target: admin page in a sub-folder install');
eq(['admin_api', 'presence.php'], rh_licence_request_target('/admin/api/presence.php'), 'target: admin/api');
eq(['station', 'kds-action.php'], rh_licence_request_target('/api/kds-action.php'), 'target: station api');
eq(['other', 'booking.php'], rh_licence_request_target('/booking.php'), 'target: guest page');
eq(['other', ''], rh_licence_request_target(''), 'target: none');
// reply format
$sv = $_SERVER;
$_POST = []; $_SERVER = ['HTTP_SEC_FETCH_MODE' => 'navigate'];
check(rh_licence_wants_html(), 'browser form post: page / redirect');
$_SERVER = ['HTTP_SEC_FETCH_MODE' => 'cors'];
check(!rh_licence_wants_html(), "a page's own fetch(): JSON");
$_SERVER = ['HTTP_X_RH_ACTIVITY' => '1', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_SEC_FETCH_MODE' => 'cors'];
check(rh_licence_wants_html(), 'admin shell navigation: page / redirect');
$_POST = ['client_uuid' => 'abc'];
$_SERVER = ['HTTP_SEC_FETCH_MODE' => 'navigate'];
check(rh_licence_wants_html(), 'till form post carries client_uuid on every post: still a normal page / redirect');
$_POST = ['client_uuid' => 'abc', 'client_queued_at' => '2026-11-07 10:00:00'];
$_SERVER = ['HTTP_SEC_FETCH_MODE' => 'cors'];
check(!rh_licence_wants_html(), 'offline-queue replay (client_queued_at): never a redirect (JSON status code)');
$_SERVER = [];
check(!rh_licence_wants_html(), 'replay from an old browser without fetch metadata: JSON');
$_POST = []; $_SERVER = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
check(!rh_licence_wants_html(), 'XHR without the shell header: JSON');
$_SERVER = $sv;

// ================= 5. coverage of entry points + registry =================
$missing = [];
$scan = array_merge(glob($root . '/admin/*.php') ?: [], glob($root . '/admin/api/*.php') ?: [], glob($root . '/api/*.php') ?: []);
foreach ($scan as $f) {
    $src = (string)file_get_contents($f);
    $base = str_replace('\\', '/', substr($f, strlen($root) + 1));
    $startsSession = (bool)preg_match('/rh_admin_session_start\(\)\s*;/', $src) && $base !== 'includes/admin-session.php';
    if ($startsSession && strpos($src, 'rh_licence_guard_request') === false && $base !== 'admin/login.php') {
        $missing[] = $base;
    }
}
check($missing === [], 'every file that starts a staff session calls the licence guard (login.php excepted: nobody is signed in yet)', implode(', ', $missing));
foreach (['admin/admin-init.php', 'admin/api/api-init.php'] as $f) {
    check(strpos((string)file_get_contents($root . '/' . $f), 'rh_licence_guard_request();') !== false, "$f calls the guard");
}
$pub = [];
foreach (['api/index.php', 'api/bookings.php', 'api/availability.php', 'api/rooms.php', 'api/reviews.php', 'api/site-settings.php', 'api/cookie-consent.php', 'booking.php', 'index.php', 'submit-review.php'] as $f) {
    if (is_file($root . '/' . $f) && strpos((string)file_get_contents($root . '/' . $f), 'licence') !== false) { $pub[] = $f; }
}
check($pub === [], 'guest website and public API files do not touch the licence code', implode(', ', $pub));
check(isset(getAllPermissions()['licence']) && getPermissionForPage('licence.php') === 'licence', 'permission "licence" registered and mapped to licence.php');
$defaultsHave = false;
foreach (['admin', 'manager', 'receptionist', 'staff'] as $role) {
    if ($role !== 'admin' && in_array('licence', getDefaultPermissionsForRole($role), true)) { $defaultsHave = true; }
}
check(!$defaultsHave, 'no role except administrator gets the licence permission by default');
check(is_file($root . '/admin/licence.php') && strpos((string)file_get_contents($root . '/admin/licence.php'), "!== 'admin'") !== false && strpos((string)file_get_contents($root . '/admin/licence.php'), 'validateCsrfToken') !== false, 'Licence page: role check and CSRF present');
check(trim(rh_licence_public_key()) !== '' && (string)constant('RH_LICENCE_PUBLIC_KEY') === $KP['public'], 'test key in force for this run');
$real = (string)file_get_contents($root . '/includes/licence-public-key.php');
check(strpos($real, "define('RH_LICENCE_PUBLIC_KEY'") !== false
    && $child("require '" . $root . "/includes/licence-public-key.php'; \$k = openssl_pkey_get_public(RH_LICENCE_PUBLIC_KEY); \$d = \$k ? openssl_pkey_get_details(\$k) : []; echo (\$d['ec']['curve_name'] ?? 'none');") === 'prime256v1',
    'public key file defines the panel key as a valid P-256 public key');

// Page load vs script fetch (the installed app's service worker re-fetches page loads as mode "same-origin").
$hdr = static function (array $set): void {
    foreach (['HTTP_SEC_FETCH_MODE', 'HTTP_SEC_FETCH_DEST', 'HTTP_X_REQUESTED_WITH', 'HTTP_X_RH_ACTIVITY', 'HTTP_ACCEPT'] as $k) { unset($_SERVER[$k]); }
    foreach ($set as $k => $v) { $_SERVER[$k] = $v; }
};
$hdr(['HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_FETCH_DEST' => 'document']);
check(rh_licence_is_page_load() && rh_licence_wants_html(), 'plain browser page load = page');
$hdr(['HTTP_SEC_FETCH_MODE' => 'same-origin', 'HTTP_SEC_FETCH_DEST' => 'document']);
check(rh_licence_is_page_load() && rh_licence_wants_html(), 'page load through the installed app (service worker) = page, not JSON');
$hdr(['HTTP_SEC_FETCH_MODE' => 'same-origin', 'HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']);
check(rh_licence_is_page_load() && rh_licence_wants_html(), 'service-worker re-fetch marked as a script but carrying the page Accept = page');
$hdr(['HTTP_SEC_FETCH_MODE' => 'same-origin', 'HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_ACCEPT' => '*/*']);
check(!rh_licence_is_page_load() && !rh_licence_wants_html(), 'a plain fetch (Accept */*) = JSON');
$hdr(['HTTP_SEC_FETCH_MODE' => 'same-origin', 'HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_ACCEPT' => 'application/json']);
check(!rh_licence_is_page_load() && !rh_licence_wants_html(), 'a JSON fetch = JSON');
$hdr(['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'text/html, */*']);
check(!rh_licence_is_page_load(), 'an XHR asking for HTML is still not a page load');
$hdr(['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
check(!rh_licence_is_page_load() && !rh_licence_wants_html(), 'a script fetch = JSON');
$hdr(['HTTP_SEC_FETCH_MODE' => 'same-origin', 'HTTP_SEC_FETCH_DEST' => 'document']);
$_POST['client_queued_at'] = '1';
check(!rh_licence_is_page_load() && !rh_licence_wants_html(), 'offline queue replay = JSON even from a document');
unset($_POST['client_queued_at']);
$hdr([]);

// Backups the panel asks for (2026-11-09): when a request runs a backup
$T = 1800000000;
eq('none', rh_licence_backup_decide(0, 0, 0, $T), 'backup: no request - nothing');
eq('none', rh_licence_backup_decide($T - 50, $T - 50, 0, $T), 'backup: a request already acted on is not run again');
eq('run', rh_licence_backup_decide($T - 50, $T - 900, 0, $T), 'backup: a new request with no backup yet runs one');
eq('run', rh_licence_backup_decide($T - 50, 0, $T - 7 * 3600, $T), 'backup: last backup 7 hours old - runs');
eq('fresh', rh_licence_backup_decide($T - 50, 0, $T - 3600, $T), 'backup: last backup 1 hour old - not run again (at most one per 6 hours)');

// Supplier + version shown in the footer / Licence page (owner 2026-12-03): the panel's signed answer wins, field by field
$si = rh_system_info([]);
eq([RH_SYSTEM_VERSION, RH_VENDOR_NAME, 'support@promanaged-it.com', 'sales@promanaged-it.com', '', false], [$si['version'], $si['name'], $si['support_email'], $si['sales_email'], $si['phone'], $si['from_panel']], 'system info: no panel fields - the built-in values, no phone');
$si = rh_system_info(['system_version' => '2027.01.2', 'system_released' => '2027-01-20', 'vendor' => ['name' => 'ProManaged IT Ltd', 'support_email' => 'help@example.invalid', 'sales_email' => 'not an email', 'website' => 'http://insecure.example', 'phone' => '']]);
eq(['2027.01.2', '2027-01-20', 'ProManaged IT Ltd', 'help@example.invalid', 'sales@promanaged-it.com', RH_VENDOR_WEBSITE, '', true], [$si['version'], $si['released'], $si['name'], $si['support_email'], $si['sales_email'], $si['website'], $si['phone'], $si['from_panel']], 'system info: panel values win; a bad email or a non-https website keeps the built-in one');
$si = rh_system_info(['system_version' => '<b>1</b>', 'system_released' => '2027-02-30', 'vendor' => 'x']);
eq([RH_SYSTEM_VERSION, RH_SYSTEM_RELEASED, false], [$si['version'], $si['released'], $si['from_panel']], 'system info: a malformed version / date / vendor is ignored');
eq('ProManaged IT (support@promanaged-it.com)', rh_system_support_words(rh_system_info([])), 'system info: contact words name the support email');
echo "Licence client: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
