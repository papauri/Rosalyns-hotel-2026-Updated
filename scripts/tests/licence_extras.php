<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); } // never runnable over the web
/**
 * Report a problem, licence terms, What's new and banners from the licence panel (owner 2026-12-03). Pure: no database,
 * no network, no email. Contract: msp-control-panel/.claude/SPEC_2026-12-03_report-terms-whatsnew.md.
 * Usage (from the repo root): php scripts/tests/licence_extras.php
 *  1. the four answer fields: valid ones read, anything missing / wrong type / too long / with control characters dropped;
 *  2. who sees Report a problem and the terms prompt (never anyone but administrators; never a lock);
 *  3. terms_accepted in the check-in: sent until the answer shows that version accepted, small, kept when deploy is trimmed;
 *  4. the report: required fields, byte limits, control characters, the 16384-byte body, the reply, the per-person limit;
 *  5. the files: wired where the spec says, everything from the panel escaped.
 */
$root = dirname(__DIR__, 2);
chdir($root);
date_default_timezone_set('Africa/Blantyre');
$pass = 0; $fail = 0;
function check(bool $c, string $l, string $d = ''): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL $l" . ($d !== '' ? ": $d" : '') . "\n"; } }
function eq($want, $got, string $l): void { check($want === $got, $l, 'expected ' . var_export($want, true) . ' got ' . var_export($got, true)); }

require $root . '/includes/licence.php'; // loads includes/licence-extras.php

// ---- 1. reading the answer
eq(['enabled' => true, 'who' => 'all'], rh_lx_report_problem(['report_problem' => ['enabled' => true, 'who' => 'all']]), 'report_problem read');
eq(null, rh_lx_report_problem([]), 'report_problem missing: hidden');
eq(null, rh_lx_report_problem(null), 'no answer: hidden');
eq(null, rh_lx_report_problem(['report_problem' => ['enabled' => 1, 'who' => 'all']]), 'enabled must be a bool');
eq(null, rh_lx_report_problem(['report_problem' => ['enabled' => true, 'who' => 'everyone']]), 'unknown who: hidden');

$T = ['version' => 2, 'title' => 'Software licence terms', 'published' => '2026-12-03', 'accepted' => false, 'text' => "1. Licence.\n2. Accounts."];
$terms = static function (array $over = []) use ($T) { return ['terms' => array_merge($T, $over)]; };
eq(['version' => 2, 'title' => 'Software licence terms', 'published' => '2026-12-03', 'accepted' => false, 'text' => "1. Licence.\n2. Accounts."], rh_lx_terms($terms()), 'terms read, newlines kept');
eq(null, rh_lx_terms(['terms' => null]), 'nothing published');
eq(null, rh_lx_terms([]), 'terms missing');
eq(null, rh_lx_terms($terms(['version' => 0])), 'version 0 refused');
eq(null, rh_lx_terms($terms(['version' => '2'])), 'version as text refused');
eq(null, rh_lx_terms($terms(['title' => str_repeat('t', 121)])), 'title over 120');
eq(null, rh_lx_terms($terms(['published' => '2026-02-30'])), 'not a real date');
eq(null, rh_lx_terms($terms(['accepted' => 'no'])), 'accepted must be a bool');
eq(null, rh_lx_terms($terms(['text' => ''])), 'not accepted and no text: no prompt nobody can read');
eq(null, rh_lx_terms($terms(['text' => str_repeat('x', 20001)])), 'text over 20000');
check(rh_lx_terms($terms(['text' => str_repeat('x', 20000)])) !== null, 'text of exactly 20000 accepted');
eq(null, rh_lx_terms($terms(['text' => "a\x07b"])), 'a control character in the text');
eq(null, rh_lx_terms($terms(['text' => "a\tb"])), 'a tab is a control character too');
eq('', rh_lx_terms($terms(['accepted' => true, 'text' => '']))['text'], 'accepted: no text needed');
eq("1. Licence.
2. Accounts.", rh_lx_terms($terms(['accepted' => true]))['text'], 'accepted: the full text is kept (contract change 2026-12-03)');
eq('', rh_lx_terms($terms(['accepted' => true, 'text' => "bad"]))['text'], 'accepted with an unusable text: kept, without the text');
check(rh_lx_terms($terms(['accepted' => true]) + []) !== null && rh_lx_terms(['terms' => ['version' => 1, 'title' => 'T', 'published' => '2026-12-03', 'accepted' => true]]) !== null, 'accepted without a text field');

$W = ['version' => '2026.12.1', 'title' => 'Faster till', 'body' => "Line one\nLine two", 'released' => '2026-12-03'];
eq($W, rh_lx_whats_new(['whats_new' => $W]), 'whats_new read');
eq('', rh_lx_whats_new(['whats_new' => array_merge($W, ['released' => ''])])['released'], 'released may be empty');
eq(null, rh_lx_whats_new(['whats_new' => array_merge($W, ['released' => null])]), 'released null refused');
eq(null, rh_lx_whats_new(['whats_new' => array_merge($W, ['version' => '2026 12'])]), 'version with a space');
eq(null, rh_lx_whats_new(['whats_new' => array_merge($W, ['version' => str_repeat('1', 21)])]), 'version over 20');
eq(null, rh_lx_whats_new(['whats_new' => array_merge($W, ['body' => str_repeat('b', 4001)])]), 'body over 4000');
eq(null, rh_lx_whats_new(['whats_new' => array_merge($W, ['title' => "a\nb"])]), 'newline in a title');
eq(null, rh_lx_whats_new(['whats_new' => null]), 'no note');

$today = '2026-12-03';
$N = static function (int $id, array $over = []) { return array_merge(['id' => $id, 'message' => 'Notice ' . $id, 'link' => '', 'until' => null], $over); };
eq(3, count(rh_lx_notices(['notices' => [$N(1), $N(2), $N(3), $N(4)]], $today)), 'at most 3 notices');
eq([], rh_lx_notices(['notices' => []], $today), 'no notices');
eq([], rh_lx_notices([], $today), 'notices missing');
eq([], rh_lx_notices(['notices' => ['a' => $N(1)]], $today), 'an object instead of a list');
eq(1, count(rh_lx_notices(['notices' => [$N(1, ['until' => $today])]], $today)), 'until today: still shown (inclusive)');
eq(0, count(rh_lx_notices(['notices' => [$N(1, ['until' => '2026-12-02'])]], $today)), 'ended yesterday: left out by this site\'s clock');
eq(0, count(rh_lx_notices(['notices' => [$N(1, ['until' => '2026-13-01'])]], $today)), 'a bad until date');
eq(0, count(rh_lx_notices(['notices' => [$N(1, ['link' => 'http://x.example'])]], $today)), 'plain http link refused');
eq(0, count(rh_lx_notices(['notices' => [$N(1, ['link' => 'javascript:alert(1)'])]], $today)), 'javascript link refused');
eq(0, count(rh_lx_notices(['notices' => [$N(1, ['link' => 'https://x.example/a"onmouseover=1'])]], $today)), 'a quote in a link refused');
eq('https://x.example/a?b=1', rh_lx_notices(['notices' => [$N(1, ['link' => 'https://x.example/a?b=1'])]], $today)[0]['link'], 'https link kept');
eq(0, count(rh_lx_notices(['notices' => [$N(1, ['message' => str_repeat('m', 301)])]], $today)), 'message over 300');
eq(0, count(rh_lx_notices(['notices' => [$N(0)]], $today)), 'id 0 refused');
eq(1, count(rh_lx_notices(['notices' => [$N(5), $N(5)]], $today)), 'the same id once');
eq('<b>hi</b>', rh_lx_notices(['notices' => [$N(1, ['message' => '<b>hi</b>'])]], $today)[0]['message'], 'markup kept as text (escaped when shown)');

// ---- 2. who
$on = ['enabled' => true, 'who' => 'all'];
$mgr = ['enabled' => true, 'who' => 'managers'];
eq(true, rh_lx_report_allowed($on, 'receptionist', 50), 'all staff: receptionist');
eq(false, rh_lx_report_allowed($mgr, 'receptionist', 50), 'managers: receptionist not');
eq(false, rh_lx_report_allowed($mgr, 'accountant', 50), 'managers: accountant (50) not');
eq(true, rh_lx_report_allowed($mgr, 'manager', 75), 'managers: manager (75) yes');
eq(true, rh_lx_report_allowed($mgr, 'admin', 0), 'managers: administrator always');
eq(false, rh_lx_report_allowed(['enabled' => false, 'who' => 'all'], 'admin', 100), 'switched off: nobody');
eq(false, rh_lx_report_allowed(null, 'admin', 100), 'no field: nobody');
$t2 = rh_lx_terms($terms());
eq(true, rh_lx_terms_prompt_due($t2, 'admin', 0), 'prompt: administrator, nothing accepted here');
eq(true, rh_lx_terms_prompt_due($t2, 'admin', 1), 'prompt: an older version accepted here');
eq(false, rh_lx_terms_prompt_due($t2, 'admin', 2), 'no prompt once accepted here (waiting for the panel)');
eq(false, rh_lx_terms_prompt_due($t2, 'manager', 0), 'never a manager');
eq(false, rh_lx_terms_prompt_due($t2, 'receptionist', 0), 'never front desk');
eq(false, rh_lx_terms_prompt_due(rh_lx_terms($terms(['accepted' => true])), 'admin', 0), 'no prompt when the panel shows it accepted');
eq(false, rh_lx_terms_prompt_due(null, 'admin', 0), 'no prompt without terms');

// ---- 3. terms_accepted in the check-in
$at = 1_800_000_000;
eq(['version' => 2, 'by' => 'Jane (jane)', 'at' => $at], rh_lx_terms_to_send($t2, 2, 'Jane (jane)', $at), 'sent while the answer shows it not accepted');
eq(['version' => 2, 'by' => 'Jane', 'at' => $at], rh_lx_terms_to_send(null, 2, 'Jane', $at), 'sent when the last answer had no terms');
eq(null, rh_lx_terms_to_send(rh_lx_terms($terms(['accepted' => true])), 2, 'Jane', $at), 'stops once the answer shows that version accepted');
eq(['version' => 1, 'by' => 'Jane', 'at' => $at], rh_lx_terms_to_send(rh_lx_terms($terms(['accepted' => true])), 1, 'Jane', $at), 'an older version held here: still sent (spec: until that version shows accepted)');
eq(null, rh_lx_terms_to_send($t2, 0, 'Jane', $at), 'nothing accepted here: nothing sent');
eq(null, rh_lx_terms_to_send($t2, 2, 'Jane', 0), 'no time: nothing sent');
$long = rh_lx_terms_to_send($t2, 2, str_repeat('é', 100), $at);
check(strlen($long['by']) <= 120 && preg_match('//u', $long['by']) === 1, 'by cut to 120 bytes on a character edge', (string)strlen($long['by']));
$bad = rh_lx_terms_to_send($t2, 2, "Jo\xC3\x28 \x01Smith", $at);
check(preg_match('//u', $bad['by']) === 1 && strpos($bad['by'], "\x01") === false, 'invalid UTF-8 and control characters cleaned', $bad['by']);
$req = ['tenant' => 't1', 'domain' => 'hotel.example', 'key' => 'k', 'version' => 'pms-20261203', 'terms_accepted' => $bad,
    'deploy' => ['seen_id' => 1, 'done_id' => 1, 'ok' => false, 'msg' => str_repeat('m', 6000)]];
$body = rh_licence_request_json($req);
$dec = json_decode($body, true);
check($body !== '' && strlen($body) <= 4096 && is_array($dec) && ($dec['tenant'] ?? '') === 't1' && ($dec['terms_accepted'] ?? null) === $bad, 'a huge deploy is trimmed, terms_accepted kept', (string)strlen($body));
check(strlen((string)json_encode(['terms_accepted' => $long], JSON_UNESCAPED_SLASHES)) < 200 + 600, 'terms_accepted stays small');
check(strlen((string)json_encode(['terms_accepted' => ['version' => 2, 'by' => str_repeat('a', 120), 'at' => $at]], JSON_UNESCAPED_SLASHES)) < 200, 'terms_accepted under 200 bytes for a plain name');

// ---- 3b. who made the check-in (owner 2026-12-04): user = the signed-in staff member of a web request
$sess = ['admin_user_id' => 7, 'admin_username' => 'jane', 'admin_full_name' => 'Jane Banda'];
eq(null, rh_licence_checkin_user($sess, 'cli'), 'command line (cron, licence-check, deploy-check): no user');
eq(null, rh_licence_checkin_user([], 'apache2handler'), 'no session (the panel\'s nudge): no user');
eq(null, rh_licence_checkin_user(['admin_username' => 'jane'], 'fpm-fcgi'), 'nobody signed in: no user');
eq(['username' => 'jane', 'name' => 'Jane Banda'], rh_licence_checkin_user($sess, 'fpm-fcgi'), 'a signed-in staff web request: username and name');
eq(['username' => 'jane', 'name' => ''], rh_licence_checkin_user(['admin_user_id' => 7, 'admin_username' => 'jane'], 'cgi-fcgi'), 'no name: empty name');
eq(null, rh_licence_checkin_user(['admin_user_id' => 7, 'admin_username' => " \x01 "], 'cgi-fcgi'), 'no usable username: no user');
$cu = rh_licence_checkin_user(['admin_user_id' => 7, 'admin_username' => str_repeat('a', 150), 'admin_full_name' => str_repeat('b', 150)], 'cgi-fcgi');
eq([100, 100], [strlen($cu['username']), strlen($cu['name'])], 'each value capped at 100 characters');
$emoji = "\u{1F600}";
$cu = rh_licence_checkin_user(['admin_user_id' => 7, 'admin_username' => str_repeat('é', 150), 'admin_full_name' => str_repeat($emoji, 150)], 'cgi-fcgi');
check(mb_strlen($cu['username'], 'UTF-8') === 100 && mb_strlen($cu['name'], 'UTF-8') === 100 && preg_match('//u', $cu['username'] . $cu['name']) === 1,
    'multibyte names at the cap are cut on a character edge (valid UTF-8)');
$mbBody = rh_licence_request_json(['tenant' => 't1', 'domain' => 'hotel.example', 'key' => 'k', 'version' => 'pms-20261204', 'user' => $cu]);
check($mbBody !== '' && (json_decode($mbBody, true)['user'] ?? null) === $cu, 'a multibyte name at the cap still json_encodes and is sent', (string)strlen($mbBody));
$cu = rh_licence_checkin_user(['admin_user_id' => 7, 'admin_username' => "jo\xC3\x28hn\x01", 'admin_full_name' => "Bad \xFF\xFE byte\n" . str_repeat('é', 99) . "\xC3"], 'cgi-fcgi');
check(preg_match('//u', $cu['username'] . $cu['name']) === 1 && !preg_match('/[\x00-\x1F]/', $cu['username'] . $cu['name']) && mb_strlen($cu['name'], 'UTF-8') <= 100,
    'invalid bytes and control characters cleaned', $cu['username'] . ' | ' . $cu['name']);
$badBody = rh_licence_request_json(['tenant' => 't1', 'domain' => 'hotel.example', 'key' => 'k', 'version' => 'v', 'user' => $cu]);
check($badBody !== '' && (json_decode($badBody, true)['user'] ?? null) === $cu, 'a name with an invalid byte still gives a body that json_encodes, with user');
// The worst case: every other field at its cap (4-byte characters escape to 12 bytes each in the body).
$worstUser = rh_licence_checkin_user(['admin_user_id' => 7, 'admin_username' => str_repeat($emoji, 100), 'admin_full_name' => str_repeat($emoji, 100)], 'cgi-fcgi');
$worst = ['tenant' => str_repeat('t', 64), 'domain' => str_repeat('d', 253), 'key' => str_repeat('k', 200), 'version' => 'pms-20261204',
    'backup' => ['last_at' => 1_800_000_000, 'size' => 999999999999, 'error_at' => 1_800_000_000, 'error_code' => str_repeat('e', 40),
        'offsite_at' => 1_800_000_000, 'requested_seen' => 1_800_000_000],
    'staff_done_id' => 2147483647, 'staff_error' => str_repeat('é', 240), 'maintenance_seen' => 2147483647,
    'terms_accepted' => rh_lx_terms_to_send($t2, 2, str_repeat('é', 100), $at), 'user' => $worstUser,
    'deploy' => ['seen_id' => 2147483647, 'done_id' => 2147483647, 'ok' => false, 'msg' => str_repeat('m', 6000), 'sha' => str_repeat('a', 40)]];
$wb = rh_licence_request_json($worst);
$wd = json_decode($wb, true);
check(strlen($wb) <= 4096 && is_array($wd) && !isset($wd['deploy']) && !isset($wd['user']) && ($wd['tenant'] ?? '') === $worst['tenant'] && ($wd['staff_error'] ?? '') === $worst['staff_error'],
    'worst case: deploy then user dropped, every other field kept, body within 4096', (string)strlen($wb));
check(strlen((string)json_encode(array_diff_key($worst, ['deploy' => 1]), JSON_UNESCAPED_SLASHES)) > 4096
    && strlen((string)json_encode(array_diff_key($worst, ['deploy' => 1, 'user' => 1]), JSON_UNESCAPED_SLASHES)) <= 4096,
    'the worst case fits only once user is dropped (so the case above proves the drop)');
$plain = $worst;
$plain['user'] = rh_licence_checkin_user($sess, 'cgi-fcgi');
$pd = json_decode(rh_licence_request_json($plain), true);
check(($pd['user'] ?? null) === ['username' => 'jane', 'name' => 'Jane Banda'] && ($pd['deploy']['msg'] ?? 'x') !== str_repeat('m', 6000), 'a plain user is kept; deploy.msg is cut first');
$edge = strlen((string)json_encode(array_diff_key($plain, ['deploy' => 1]), JSON_UNESCAPED_SLASHES)); // fits exactly without deploy
$pd = json_decode(rh_licence_request_json($plain, $edge), true);
check(($pd['user'] ?? null) === ['username' => 'jane', 'name' => 'Jane Banda'] && !isset($pd['deploy']), 'deploy is dropped before user');
$pd = json_decode(rh_licence_request_json($plain, $edge - 1), true);
check(!isset($pd['user']) && !isset($pd['deploy']) && ($pd['tenant'] ?? '') === $plain['tenant'], 'one byte less: user dropped too, the rest kept');
$small = json_decode(rh_licence_request_json(['tenant' => 't1', 'domain' => 'h', 'key' => 'k', 'version' => 'v', 'user' => ['username' => 'jane', 'name' => 'Jane'],
    'deploy' => ['seen_id' => 1, 'done_id' => 0]]), true);
check(isset($small['user'], $small['deploy']), 'a body that fits keeps both user and deploy');
$lic = (string)file_get_contents($root . '/includes/licence.php');
check(strpos($lic, "\$who = rh_licence_checkin_user(isset(\$_SESSION) && is_array(\$_SESSION) ? \$_SESSION : [], PHP_SAPI);") !== false
    && strpos($lic, "\$req['user'] = \$who;") < strpos($lic, "\$req['deploy'] = rh_licence_deploy_block("), 'the check-in adds user from the session, before deploy');

// ---- 4. the report
$in = ['subject' => 'Receipt does not print', 'message' => "I pressed Print.\r\nNothing came out.", 'page' => '/admin/pos.php?x=1',
    'browser' => 'Mozilla/5.0', 'user' => ['name' => 'Jane', 'username' => 'jane', 'role' => 'Manager', 'email' => 'jane@example.invalid'],
    'version' => '2026.12.1', 'errors' => ['10:00:00 pos.php: x is undefined']];
$b = rh_lx_report_build($in);
check($b['ok'] && $b['report']['message'] === "I pressed Print.\nNothing came out.", 'report built, CRLF made \\n');
eq(['name' => 'Jane', 'username' => 'jane', 'role' => 'Manager', 'email' => 'jane@example.invalid'], $b['report']['user'], 'user block');
eq(false, rh_lx_report_build(array_merge($in, ['subject' => '   ']))['ok'], 'subject required');
eq(false, rh_lx_report_build(array_merge($in, ['message' => '']))['ok'], 'message required');
eq(false, rh_lx_report_build(array_merge($in, ['subject' => str_repeat('s', 121)]))['ok'], 'subject over 120 refused');
eq(true, rh_lx_report_build(array_merge($in, ['subject' => str_repeat('s', 120)]))['ok'], 'subject of exactly 120');
eq(false, rh_lx_report_build(array_merge($in, ['message' => str_repeat('m', 4001)]))['ok'], 'message over 4000 refused');
eq(false, rh_lx_report_build(array_merge($in, ['message' => str_repeat('é', 2001)]))['ok'], 'message limit counts bytes');
eq('a b', rh_lx_report_build(array_merge($in, ['subject' => "a\tb"]))['report']['subject'], 'tab in the subject made a space');
eq('', rh_lx_report_build(array_merge($in, ['user' => ['email' => 'not an email']]))['report']['user']['email'], 'a bad email left out');
$many = rh_lx_report_build(array_merge($in, ['errors' => array_map(static function ($i) { return 'err ' . $i . str_repeat('e', 400); }, range(1, 15)), 'page' => str_repeat('p', 300), 'browser' => str_repeat('b', 300)]));
check(count($many['report']['errors']) === 10 && strpos($many['report']['errors'][0], 'err 6') === 0, 'the last 10 errors kept');
check(max(array_map('strlen', $many['report']['errors'])) <= 300 && strlen($many['report']['page']) <= 255 && strlen($many['report']['browser']) <= 255, 'errors, page and browser cut to their limits');
// worst case: every field full of characters JSON doubles
$worst = rh_lx_report_build(['subject' => str_repeat('"', 120), 'message' => str_repeat("\"\n", 2000), 'page' => str_repeat('\\', 255), 'browser' => str_repeat('"', 255),
    'user' => ['name' => str_repeat('"', 120), 'username' => str_repeat('"', 60), 'role' => str_repeat('"', 40), 'email' => ''], 'version' => '2026.12.1',
    'errors' => array_fill(0, 10, str_repeat('"', 300))]);
$wb = rh_lx_report_json('tenant', 'hotel.example', str_repeat('k', 64), $worst['report']);
check($wb !== '' && strlen($wb) <= 16384, 'worst-case report body fits 16384 bytes', (string)strlen($wb));
check(json_decode($wb, true)['report']['subject'] === str_repeat('"', 120), 'and decodes to what was typed');
$tight = rh_lx_report_json('tenant', 'hotel.example', 'k', $worst['report'], 13000);
check($tight !== '' && strlen($tight) <= 13000 && count(json_decode($tight, true)['report']['errors']) < 10, 'over the limit: oldest errors dropped first');
eq('', rh_lx_report_json('tenant', 'hotel.example', 'k', $worst['report'], 500), 'cannot fit at all: nothing sent');
eq('https://p.example/api/report.php', rh_lx_panel_url('https://p.example/api/licence.php', 'report.php'), 'report address next to the licence address');
eq('', rh_lx_panel_url('https://p.example/api/other.php', 'report.php'), 'unusual licence address: no report address');
eq(['ok' => true, 'ref' => 42, 'message' => 'Sent. Reference #42.'], rh_lx_report_reply(200, '{"ok":true,"ref":42}', '', 's@x.example'), 'sent');
check(!rh_lx_report_reply(200, '{"ok":true,"ref":"42"}', '', 's@x.example')['ok'], 'a ref that is not a number is not success');
check(strpos(rh_lx_report_reply(403, '{"error":"off"}', '', 's@x.example')['message'], 'switched off') !== false, 'off');
check(strpos(rh_lx_report_reply(500, '', '', 's@x.example')['message'], 'Please email s@x.example instead.') !== false, 'failure names the support email');
check(strpos(rh_lx_report_reply(0, '', 'connection failed', '')['message'], 'could not be sent') !== false, 'no connection');
check(strpos(rh_lx_report_reply(200, '{"ok":true,"ref":1,"message":"<script>"}', '', '')['message'], '<script>') === false, 'nothing from the reply is shown');
$now = 1_800_000_000;
[$ok, $k] = rh_lx_rate_allow([], $now);
check($ok && $k === [$now], 'first report allowed');
[$ok, $k] = rh_lx_rate_allow([$now - 10, $now - 20, $now - 30, $now - 40], $now);
check($ok && count($k) === 5, 'fifth report in the hour allowed');
[$ok, $k] = rh_lx_rate_allow([$now - 10, $now - 20, $now - 30, $now - 40, $now - 50], $now);
check(!$ok && count($k) === 5, 'sixth refused');
[$ok, $k] = rh_lx_rate_allow([$now - 3600, $now - 20, $now - 30, $now - 40, $now - 50], $now);
check($ok, 'one exactly an hour old no longer counts');
eq('/admin/pos.php', rh_lx_from_page('https://hotel.example/admin/pos.php?x=1', 'hotel.example'), 'came from: same site, query string dropped');
eq('', rh_lx_from_page('https://evil.example/admin/pos.php', 'hotel.example'), 'came from: another site ignored');
eq('', rh_lx_from_page('https://hotel.example/admin/report-problem.php', 'hotel.example'), 'came from: the report page itself ignored');

// ---- 5. the files
$src = static function (string $f) use ($root): string { return (string)file_get_contents($root . '/' . $f); };
$lic = $src('includes/licence.php');
check(strpos($lic, "require_once __DIR__ . '/licence-extras.php';") !== false, 'licence.php loads the extras');
check(strpos($lic, "\$req['terms_accepted'] = \$ta;") !== false && strpos($lic, "\$req['terms_accepted']") < strpos($lic, "\$req['deploy'] = "), 'terms_accepted added to the check-in, before deploy');
check(strpos($lic, "['terms_accepted_version', 'terms_accepted_by', 'terms_accepted_at'], true)") !== false, 'the three terms settings are on the write list');
$x = $src('includes/licence-extras.php');
$pageParts = substr($x, (int)strpos($x, 'function rh_lx_render_admin_extras'));
check(substr_count($pageParts, "\$h(\$n['message'])") === 1 && strpos($pageParts, "nl2br(\$h(\$wn['body']))") !== false && strpos($pageParts, "nl2br(\$h(\$terms['text']))") !== false, 'banner, What\'s new and terms text escaped');
check(strpos($pageParts, 'rh_notice_closed_') !== false && strpos($pageParts, 'rh_whatsnew_seen') !== false && strpos($pageParts, 'sessionStorage') !== false, 'closed per browser (notices, What\'s new), Later per session (terms)');
check(strpos($pageParts, "\$role === 'admin'") !== false, 'terms prompt only for administrators');
check(strpos($pageParts, 'name="csrf_token"') !== false && strpos($pageParts, 'action="licence.php"') !== false, 'terms Accept posts to the Licence page with the form token');
$page = $src('admin/licence.php');
$pA = strpos($page, "!== 'admin'"); $pC = strpos($page, 'validateCsrfToken'); $pT = strpos($page, "=== 'accept_terms'");
check($pA !== false && $pC !== false && $pT !== false && $pA < $pC && $pC < $pT, 'Licence page: administrator check, then form token, then accept_terms');
check(strpos($page, "'terms_accepted_version', (string)\$ver)") > strpos($page, "'terms_accepted_at', (string)time())"), 'accept: the version is written last');
check(strpos($page, 'No licence terms published yet.') !== false && strpos($page, "What's new in") !== false, 'Licence page: terms section and What\'s new');
$rp = $src('admin/report-problem.php');
check(strpos($rp, "require_once 'admin-init.php';") !== false && strpos($rp, 'validateCsrfToken') !== false && strpos($rp, 'rh_lx_can_report(') !== false
    && strpos($rp, 'rh_lx_rate_allow(') !== false, 'report page: signed in, form token, role check, own limit');
check(strpos($rp, 'licence.php') === false && strpos($rp, 'fetch(') === false, 'report page: the browser never calls the panel');
check(strpos($src('admin/includes/admin-header.php'), 'rh_lx_render_admin_extras(') !== false && strpos($src('admin/includes/admin-header.php'), "rh_err_buf") !== false, 'header prints the extras and keeps the error buffer');
check(strpos($src('admin/includes/admin-footer.php'), 'report-problem.php') !== false, 'footer links Report a problem');

// ---- 6. Report a problem works in every licence state and for view-only staff (coordinator 2026-12-03); nothing else opens
require $root . '/includes/licence-guard.php';
$P = ['csrf_token' => 'x', 'subject' => 's', 'message' => 'm'];
foreach (['read_only', 'suspended'] as $stt) {
    eq(true, rh_licence_decide($stt, 'admin', 'report-problem.php', 'POST', [], $P)['allow'], "$stt: report POST allowed");
    eq(true, rh_licence_decide($stt, 'admin', 'report-problem.php', 'GET')['allow'], "$stt: report page opens");
    eq(false, rh_licence_decide($stt, 'admin', 'bookings.php', 'POST', [], ['action' => 'create'])['allow'], "$stt: other writes still refused");
}
eq(false, rh_licence_decide('suspended', 'admin', 'dashboard.php', 'GET')['allow'], 'locked: other pages still refused');
eq(true, rh_view_only_allowed('admin', 'report-problem.php', 'POST', [], $P), 'view only: report POST allowed');
eq(true, rh_view_only_allowed('admin', 'report-problem.php', 'POST', [], $P, true), 'view-only trial: report POST allowed');
eq(false, rh_view_only_allowed('admin', 'bookings.php', 'POST', [], ['action' => 'create']), 'view only: other writes still refused');
check(strpos($rp, 'data-vo-allow>Send report') !== false, 'view only: Send report is not greyed out');
check(strpos($rp, "\$_SESSION['rh_report_sent']") !== false && strpos($rp, 'validateCsrfToken') !== false, 'the own limit lives in the session (the guard never blocks it) and CSRF stays');

echo "licence_extras: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
