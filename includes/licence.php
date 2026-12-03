<?php

/**
 * Licence client - the PMS side of the owner's licence panel (msp-control-panel).
 *
 * Licensing is ON only when BOTH the code constant RH_LICENCE_PUBLIC_KEY (includes/licence-public-key.php) is
 * non-empty AND LICENCE_TENANT is set in the host's .env. Otherwise rh_licence_status() answers 'unconfigured' and
 * nothing anywhere changes (this is how a hotel that is not on a licence runs: no query, no banner, no restriction).
 *
 * Config (env only, never a setting): LICENCE_URL (the panel's api/licence.php), LICENCE_TENANT, LICENCE_KEY,
 * optional LICENCE_CONTACT (the name/phone shown to staff in the banner).
 * The one exception is the licence key: an administrator can save a replacement on the Licence page (setting
 * licence_key_override, encrypted). It wins over LICENCE_KEY and is saved only after the panel accepts it
 * (rh_licence_set_key); URL and tenant can never be changed from the portal.
 *
 * Storage (site_settings, read fresh from the database, never through the file cache):
 *   licence_token            JSON {payload, sig} - the last answer that VERIFIED (signature, tenant, domain, not older)
 *   licence_last_issued_at   highest issued_at ever accepted (anti-replay)
 *   licence_last_check_at    unix time of the last attempt (success or failure)
 *   licence_last_error       plain reason of the last failure, '' after a success (never the key, never the body)
 *   licence_backup_requested_at / licence_backup_seen_at   the panel's latest backup request (signed) / the one acted on
 *   licence_maintenance      JSON of the panel's maintenance window, '' when none (includes/licence-maintenance.php)
 *   licence_deploy_*         Update from Remote (panel Deployments, 2026-11-23): see "Update from Remote" below
 *
 * Backups (owner 2026-11-09): the panel may ask for a backup (signed backup_requested_at in its answer). The site runs
 * its OWN backup engine (includes/db-backup.php) after the reply has been sent, at most once per 6 hours, and reports
 * when its last backup finished / failed and when a copy was last downloaded, in its next check-in. No hotel data is
 * ever sent to the panel: only those dates, the file size and an error code.
 *
 * Status rules (rh_licence_evaluate):
 *   - no token has ever been stored  -> 'active' (a panel outage never locks a new install)
 *   - a token was stored but is now missing or fails re-verification (edited, wrong domain/tenant) -> 'grace'
 *   - otherwise lv_evaluate() from includes/licence-verify.php (server status, stricter date schedule, override)
 *
 * Free trial (panel BILLING.md Part 3, 2026-11-09): a verified answer may carry trial (bool) and trial_until (Y-m-d). They are
 * kept only from a verified payload, and only trial === true with a valid trial_until counts (older answers without them =
 * not a trial). The status itself never changes for a trial (the panel sets paid_until = trial_until and the after-trial
 * grace / read-only days); only the staff wording does (includes/licence-guard.php).
 *
 * Modules (owner 2026-11-10): the licence is the ceiling. For a signed-in staff member a module the verified licence does
 * not list is off, whatever the local Modules switch says, administrators included (rh_licence_module_allowed, used by
 * moduleEnabled() in config/database.php and the admin page / API gates). No verified licence, or one that lists no
 * modules (none stated, or an empty list) = nothing is limited. finance is always on. The guest website and command-line
 * jobs are never limited.
 *
 * Staff (owner 2026-11-10): the panel can add, deactivate, reactivate, change the role or permissions of staff, and send
 * invitations, carried in its signed answer. includes/licence-staff.php runs them after the reply and reports back.
 *
 * Enforcement lives in includes/licence-guard.php. Nothing here throws to the caller.
 */

require_once __DIR__ . '/licence-verify.php';
require_once __DIR__ . '/licence-public-key.php';
require_once __DIR__ . '/secret-salt.php';
require_once __DIR__ . '/licence-maintenance.php'; // maintenance windows from the panel (2026-11-23)
require_once __DIR__ . '/licence-extras.php'; // Report a problem, licence terms, What's new and banners (2026-12-03)

if (!function_exists('rh_licence_env')) {

    /** An .env value (config/database.php exposes every KEY=value through $_ENV and getenv()). */
    function rh_licence_env(string $key): string
    {
        $v = $_ENV[$key] ?? getenv($key);
        return is_string($v) ? trim($v) : '';
    }

    function rh_licence_public_key(): string
    {
        return defined('RH_LICENCE_PUBLIC_KEY') ? trim((string)RH_LICENCE_PUBLIC_KEY) : '';
    }

    /** Pure form of the on/off rule (the tests pass their own key). */
    function rh_licence_is_enabled(string $publicKey, string $tenant): bool
    {
        return trim($publicKey) !== '' && trim($tenant) !== '';
    }

    function rh_licence_enabled(): bool
    {
        // Short-circuit on the constant first: with no key nothing else (env, database) is touched.
        $key = rh_licence_public_key();
        return $key !== '' && rh_licence_is_enabled($key, rh_licence_env('LICENCE_TENANT'));
    }

    /**
     * @param bool $withKey false skips reading the key (the per-request status never needs it, so no extra query)
     * @return array{url:string,tenant:string,key:string,contact:string}
     */
    function rh_licence_config(bool $withKey = true): array
    {
        return [
            'url'     => rh_licence_env('LICENCE_URL'),
            'tenant'  => rh_licence_env('LICENCE_TENANT'),
            'key'     => $withKey ? rh_licence_key_info()['key'] : '',
            'contact' => rh_licence_env('LICENCE_CONTACT'),
        ];
    }

    // ------------------------------------------------------------------ the licence key (portal override)

    /** Setting that holds a licence key saved from the Licence page (encrypted). LICENCE_URL and LICENCE_TENANT can never be set this way. */
    function rh_licence_key_setting(): string
    {
        return 'licence_key_override';
    }

    function rh_licence_key_crypto_key(?string $salt = null): string
    {
        return hash('sha256', 'licence-key|' . ($salt ?? rhSecretSalt()), true);
    }

    /** Stored as "lk1:" + base64(iv . ciphertext), same scheme as the WhatsApp token (APP_ENCRYPTION_SALT, old default readable). */
    function rh_licence_key_encrypt(string $plain): string
    {
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', rh_licence_key_crypto_key(), OPENSSL_RAW_DATA, $iv);
        return 'lk1:' . base64_encode($iv . (string)$cipher);
    }

    /** @return string the plain key, or '' when it cannot be read */
    function rh_licence_key_decrypt(string $stored): string
    {
        if (strpos($stored, 'lk1:') !== 0) {
            return '';
        }
        $raw = base64_decode(substr($stored, 4), true);
        if ($raw === false || strlen($raw) <= 16) {
            return '';
        }
        return rhDecryptWithSalts(substr($raw, 16), substr($raw, 0, 16), 'rh_licence_key_crypto_key');
    }

    /** The saved override read fresh from the database (never cached). '' when none or unreadable. */
    function rh_licence_key_override(): string
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!($pdo instanceof PDO)) {
            return '';
        }
        try {
            $st = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = ?');
            $st->execute([rh_licence_key_setting()]);
            $v = $st->fetchColumn();
            return is_string($v) && $v !== '' ? rh_licence_key_decrypt($v) : '';
        } catch (Throwable $e) {
            error_log('licence key read: ' . $e->getMessage());
            return '';
        }
    }

    /** Last four characters only, for the Licence page. Short keys show nothing. */
    function rh_licence_key_hint(string $key): string
    {
        return strlen($key) >= 8 ? '…' . substr($key, -4) : '';
    }

    /**
     * The key check-ins use: the one saved on the Licence page if present, else LICENCE_KEY from .env.
     * @return array{key:string,source:string,hint:string} source is saved|server|none
     */
    function rh_licence_key_info(): array
    {
        $saved = rh_licence_key_override();
        if ($saved !== '') {
            return ['key' => $saved, 'source' => 'saved', 'hint' => rh_licence_key_hint($saved)];
        }
        $env = rh_licence_env('LICENCE_KEY');
        return ['key' => $env, 'source' => $env !== '' ? 'server' : 'none', 'hint' => rh_licence_key_hint($env)];
    }

    /** Write or (with null) delete the saved key. Clears any cached copy. */
    function rh_licence_key_override_write(PDO $pdo, ?string $plain): bool
    {
        $key = rh_licence_key_setting();
        try {
            if ($plain === null) {
                $pdo->prepare('DELETE FROM site_settings WHERE setting_key = ?')->execute([$key]);
            } else {
                $pdo->prepare('INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?)
                               ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP')
                    ->execute([$key, rh_licence_key_encrypt($plain)]);
            }
            if (isset($GLOBALS['_SITE_SETTINGS'][$key])) {
                unset($GLOBALS['_SITE_SETTINGS'][$key]);
            }
            if (function_exists('deleteCache')) {
                deleteCache("setting_{$key}");
            }
            return true;
        } catch (Throwable $e) {
            error_log('licence key write: ' . $e->getMessage());
            return false;
        }
    }

    /** This site's domain: the host of the site_url setting, normalised exactly as the panel does. */
    function rh_licence_site_domain(): string
    {
        return lv_normalise_domain((string)(function_exists('getSetting') ? getSetting('site_url') : ''));
    }

    // ------------------------------------------------------------------ storage

    /** @return string[] the four setting keys, in the order token, issued, check, error */
    function rh_licence_keys(string $prefix = 'licence_'): array
    {
        return [$prefix . 'token', $prefix . 'last_issued_at', $prefix . 'last_check_at', $prefix . 'last_error'];
    }

    /** Fresh read (one query, no cache). @return array{token:string,last_issued_at:int,last_check_at:int,last_error:string} */
    function rh_licence_store_read(?PDO $pdo, string $prefix = 'licence_'): array
    {
        $out = ['token' => '', 'last_issued_at' => 0, 'last_check_at' => 0, 'last_error' => ''];
        if (!($pdo instanceof PDO)) {
            return $out;
        }
        try {
            $keys = rh_licence_keys($prefix);
            $st = $pdo->prepare('SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN (?, ?, ?, ?)');
            $st->execute($keys);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $v = (string)$row['setting_value'];
                switch ($row['setting_key']) {
                    case $keys[0]: $out['token'] = $v; break;
                    case $keys[1]: $out['last_issued_at'] = max(0, (int)$v); break;
                    case $keys[2]: $out['last_check_at'] = max(0, (int)$v); break;
                    case $keys[3]: $out['last_error'] = $v; break;
                }
            }
        } catch (Throwable $e) {
            error_log('licence store read: ' . $e->getMessage());
        }
        return $out;
    }

    /** One setting write ($name is token|last_issued_at|last_check_at|last_error). Clears any cached copy. */
    function rh_licence_store_write(PDO $pdo, string $name, string $value, string $prefix = 'licence_'): bool
    {
        if (!in_array($name, ['token', 'last_issued_at', 'last_check_at', 'last_error', 'backup_requested_at', 'backup_seen_at', 'maintenance'], true)
            && !in_array($name, ['deploy_requested', 'deploy_seen_id', 'deploy_seen_at', 'deploy_done_id', 'deploy_ok', 'deploy_msg'], true)
            && !in_array($name, ['terms_accepted_version', 'terms_accepted_by', 'terms_accepted_at'], true)) {
            return false;
        }
        $key = $prefix . $name;
        try {
            $st = $pdo->prepare('INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?)
                                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP');
            $st->execute([$key, $value]);
            if (isset($GLOBALS['_SITE_SETTINGS'][$key])) {
                unset($GLOBALS['_SITE_SETTINGS'][$key]);
            }
            if (function_exists('deleteCache')) {
                deleteCache("setting_{$key}");
            }
            return true;
        } catch (Throwable $e) {
            error_log('licence store write: ' . $e->getMessage());
            return false;
        }
    }

    // ------------------------------------------------------------------ pure status

    /**
     * The status for a stored record. Pure: no database, no clock, no constants (the tests drive it).
     *
     * @param array $stored ['token' => string, 'last_issued_at' => int]
     * @return array{status:string,reason:string,message:string,source:string,issued_at:?int,payload:?array,business_type:?string,modules:?array}
     */
    function rh_licence_evaluate(array $stored, string $publicKey, string $tenant, string $domain, int $now): array
    {
        $token = (string)($stored['token'] ?? '');
        $last = max(0, (int)($stored['last_issued_at'] ?? 0));
        $base = ['source' => 'fallback', 'issued_at' => null, 'payload' => null, 'business_type' => null, 'modules' => null,
            'trial' => false, 'trial_until' => null];

        if ($token === '') {
            if ($last > 0) {
                // A licence was received once and the record has since gone: deleting it must not unlock anything.
                return ['status' => 'grace', 'reason' => 'token_missing',
                    'message' => 'The licence record is missing, so the licence could not be verified. Press "Check now".'] + $base;
            }
            return ['status' => 'active', 'reason' => 'no_token',
                'message' => 'No licence answer has been received yet, so the system runs normally until the first check succeeds.'] + $base;
        }

        $r = lv_evaluate($token, $publicKey, $tenant, $domain, $last, $now, 'grace');
        if (($r['reason'] ?? '') !== 'ok') {
            return ['status' => 'grace', 'reason' => (string)$r['reason'],
                'message' => 'The licence could not be verified (' . rh_licence_reason_words((string)$r['reason']) . '). Press "Check now"; if it stays this way contact the system provider.'] + $base;
        }
        return [
            'status' => (string)$r['status'], 'reason' => 'ok', 'message' => '', 'source' => (string)$r['source'],
            'issued_at' => $r['issued_at'], 'payload' => $r['payload'],
            'business_type' => $r['business_type'], 'modules' => $r['modules'],
        ] + rh_licence_trial(is_array($r['payload']) ? $r['payload'] : null);
    }

    /**
     * The free-trial fields of a VERIFIED payload. Pure. Only trial === true with a valid trial_until is a trial; an older
     * answer without the fields (or anything malformed) is not.
     *
     * @return array{trial:bool,trial_until:?string}
     */
    function rh_licence_trial(?array $payload): array
    {
        $until = is_array($payload) && isset($payload['trial_until']) && is_string($payload['trial_until']) && lv_valid_date($payload['trial_until'])
            ? $payload['trial_until'] : null;
        return ['trial' => is_array($payload) && ($payload['trial'] ?? null) === true && $until !== null, 'trial_until' => $until];
    }

    /** Module keys the licence controls (the panel's list). Other switches (restaurant_page, events, billing...) never are. */
    function rh_licence_module_keys(): array
    {
        return ['bookings', 'housekeeping', 'pos', 'stock', 'conference', 'gym', 'finance', 'website_cms',
            'station_kds', 'station_bds', 'station_cds', 'station_room_service', 'ai_assistant'];
    }

    /** Pure: may a module be used under this licensed list? null or an empty list = nothing is limited (a slip on the panel
     * must never switch a whole hotel off). finance always. */
    function rh_licence_module_in(?array $licensed, string $key): bool
    {
        if ($licensed === null || $licensed === [] || $key === 'finance' || !in_array($key, rh_licence_module_keys(), true)) {
            return true;
        }
        return in_array($key, $licensed, true);
    }

    /** The verified licence's answer for a module (fails open: no licence, no answer or any fault = allowed). */
    function rh_licence_module_allowed(string $key): bool
    {
        try {
            if (!in_array($key, rh_licence_module_keys(), true) || !rh_licence_enabled()) {
                return true;
            }
            $st = rh_licence_status();
            return rh_licence_module_in(is_array($st['modules'] ?? null) ? $st['modules'] : null, $key);
        } catch (Throwable $e) {
            return true;
        }
    }

    /** A lock name for this database only (two hotels on one MySQL server must not skip each other's checks). */
    function rh_licence_lock_name(PDO $pdo, string $base): string
    {
        try {
            $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        } catch (Throwable $e) {
            $db = '';
        }
        return $base . '_' . substr(sha1($db), 0, 16);
    }

    /** Staff changes from the panel and the staff report (includes/licence-staff.php). Only where nobody waits, and only
     * straight after a check-in that succeeded (so a change the owner cancelled meanwhile never runs from an older answer). */
    function rh_licence_staff_after_check(): void
    {
        try {
            require_once __DIR__ . '/licence-staff.php';
            rh_licence_staff_run();
        } catch (Throwable $e) {
            error_log('licence staff after check: ' . $e->getMessage());
        }
    }

    function rh_licence_reason_words(string $reason): string
    {
        $map = [
            'malformed' => 'the stored licence is damaged', 'bad_signature' => 'the stored licence was changed or is not genuine',
            'bad_public_key' => 'this build has no usable licence key', 'bad_payload' => 'the stored licence is incomplete',
            'tenant_mismatch' => 'it belongs to a different account', 'domain_mismatch' => 'it belongs to a different website address',
            'replayed' => 'it is older than one already received', 'error' => 'an internal error', 'token_missing' => 'the record is missing',
        ];
        return $map[$reason] ?? 'unknown reason';
    }

    /**
     * Verify an answer from the panel and say whether it may be stored. Pure.
     *
     * @return array{ok:bool,reason:string,payload:?array}
     */
    function rh_licence_accept(array $answer, string $publicKey, string $tenant, string $domain, int $lastIssuedAt, int $now): array
    {
        return lv_check_token($answer, $publicKey, $tenant, $domain, $lastIssuedAt, $now);
    }

    /** The dates a status screen needs, from a verified payload. @return array<string,string> (all Y-m-d) */
    function rh_licence_dates(array $payload): array
    {
        $paid = (string)($payload['paid_until'] ?? '');
        if (!lv_valid_date($paid)) {
            return [];
        }
        $graceEnd = lv_add_days($paid, (int)($payload['grace_days'] ?? 0));
        $roEnd = lv_add_days($graceEnd, (int)($payload['readonly_days'] ?? 0));
        return [
            'paid_until' => $paid,
            'grace_end' => $graceEnd,                        // last day of full use after the due date
            'read_only_from' => lv_add_days($graceEnd, 1),   // first day staff can only view / check out / take payments
            'read_only_end' => $roEnd,
            'suspended_from' => lv_add_days($roEnd, 1),      // first day the admin is locked
        ];
    }

    // ------------------------------------------------------------------ status for this request

    /**
     * The licence status for THIS request (cached for the request). Keys: status, reason, message, source, issued_at,
     * payload, business_type, modules, trial, trial_until, dates, configured, last_check_at, last_error, last_issued_at, contact.
     * 'unconfigured' means licensing is off. A failure of our own (no database, exception) answers 'active':
     * a fault here must never lock a hotel.
     */
    function rh_licence_status(bool $refresh = false): array
    {
        static $cache = null;
        if ($cache !== null && !$refresh) {
            return $cache;
        }
        if (!rh_licence_enabled()) {
            return $cache = ['status' => 'unconfigured', 'reason' => 'unconfigured', 'message' => '', 'source' => 'none', 'issued_at' => null,
                'payload' => null, 'business_type' => null, 'modules' => null, 'trial' => false, 'trial_until' => null, 'dates' => [], 'configured' => false,
                'last_check_at' => 0, 'last_error' => '', 'last_issued_at' => 0, 'contact' => ''];
        }
        $cfg = rh_licence_config(false);
        $res = ['status' => 'active', 'reason' => 'error', 'message' => '', 'source' => 'fallback', 'issued_at' => null,
            'payload' => null, 'business_type' => null, 'modules' => null, 'trial' => false, 'trial_until' => null];
        $stored = ['token' => '', 'last_issued_at' => 0, 'last_check_at' => 0, 'last_error' => ''];
        try {
            $pdo = $GLOBALS['pdo'] ?? null;
            if ($pdo instanceof PDO) {
                $stored = rh_licence_store_read($pdo);
                $res = rh_licence_evaluate($stored, rh_licence_public_key(), $cfg['tenant'], rh_licence_site_domain(), time());
            } else {
                $res['reason'] = 'no_db';
            }
        } catch (Throwable $e) {
            error_log('licence status: ' . $e->getMessage());
        }
        $res['dates'] = is_array($res['payload']) ? rh_licence_dates($res['payload']) : [];
        $res['configured'] = true;
        $res['last_check_at'] = $stored['last_check_at'];
        $res['last_error'] = $stored['last_error'];
        $res['last_issued_at'] = $stored['last_issued_at'];
        $res['contact'] = $cfg['contact'];
        return $cache = $res;
    }

    // ------------------------------------------------------------------ talking to the panel

    /**
     * POST JSON to the panel. https only (plain http only to this machine, for local testing); TLS verified; short timeout.
     *
     * @return array{code:int,body:string,error:string}
     */
    function rh_licence_http_post(string $url, string $json, int $timeout = 6): array
    {
        $out = ['code' => 0, 'body' => '', 'error' => ''];
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
        if ($host === '' || ($scheme !== 'https' && !($scheme === 'http' && $local))) {
            $out['error'] = 'LICENCE_URL must be an https address';
            return $out;
        }
        $timeout = max(1, min(15, $timeout));
        if (function_exists('curl_init')) {
            $buf = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min($timeout, 4),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_WRITEFUNCTION => static function ($c, $data) use (&$buf) {
                    $buf .= $data;
                    return strlen($buf) > 65536 ? 0 : strlen($data); // an answer is ~600 bytes: refuse anything big
                },
            ]);
            // Hosts (and Windows PHP) without curl.cainfo cannot verify any certificate: fall back to the bundled
            // CA list, as the Facebook helpers do. Verification stays ON either way.
            $ca = (string)ini_get('curl.cainfo');
            if ($ca === '' || !is_file($ca)) {
                $localCa = dirname(__DIR__) . '/config/cacert.pem';
                if (is_file($localCa)) {
                    curl_setopt($ch, CURLOPT_CAINFO, $localCa);
                }
            }
            $ok = curl_exec($ch);
            $out['code'] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($ok === false) {
                $out['error'] = 'connection failed (' . curl_errno($ch) . ')';
            }
            curl_close($ch);
            $out['body'] = $buf;
            return $out;
        }
        $ctx = stream_context_create([
            'http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nAccept: application/json\r\n", 'content' => $json,
                'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = @file_get_contents($url, false, $ctx, 0, 65537);
        if ($body === false) {
            $out['error'] = 'connection failed';
            return $out;
        }
        if (!empty($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
            $out['code'] = (int)$m[1];
        }
        $out['body'] = strlen($body) > 65536 ? '' : $body;
        return $out;
    }

    /**
     * Ask the panel now, verify the answer, store it only if it verifies. Never throws.
     * Writes licence_last_check_at at the START of the attempt (so a failing panel is not hammered) and licence_last_error.
     *
     * @param bool $onlyIfDue re-check the schedule under the lock (used by the lazy daily check)
     * @return array{ok:bool,status:string,error:string,ran:bool}
     */
    function rh_licence_check_now(bool $onlyIfDue = false, int $timeout = 6, int $minGap = 0): array
    {
        $res = ['ok' => false, 'status' => 'unconfigured', 'error' => '', 'ran' => false];
        $pdo = $GLOBALS['pdo'] ?? null;
        $locked = false;
        try {
            if (!rh_licence_enabled()) {
                $res['error'] = 'Licensing is not switched on for this site.';
                return $res;
            }
            if (!($pdo instanceof PDO)) {
                $res['error'] = 'No database connection.';
                return $res;
            }
            // One check at a time (several staff tabs, an outage): the panel limits answers per hour.
            try {
                $locked = (int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote(rh_licence_lock_name($pdo, 'rh_licence_check')) . ', 0)')->fetchColumn() === 1;
            } catch (Throwable $e) {
                $locked = false;
            }
            if (!$locked) {
                $res['error'] = 'Another check is already running.';
                $res['status'] = rh_licence_status()['status'];
                return $res;
            }
            $now = time();
            $stored = rh_licence_store_read($pdo);
            if ($onlyIfDue && !rh_licence_check_due($stored, $now)) {
                $res['status'] = rh_licence_status()['status'];
                return $res;
            }
            // $minGap (maintenance-window checks): re-checked under the lock, so requests that all saw "due" at once
            // make one call to the panel, not one each (the panel limits answers per hour).
            if ($minGap > 0 && $now - (int)($stored['last_check_at'] ?? 0) < $minGap) {
                $res['status'] = rh_licence_status()['status'];
                return $res;
            }
            $res['ran'] = true;
            rh_licence_store_write($pdo, 'last_check_at', (string)$now);

            $cfg = rh_licence_config();
            $domain = rh_licence_site_domain();
            $fail = static function (string $why) use ($pdo, &$res): array {
                rh_licence_store_write($pdo, 'last_error', mb_substr($why, 0, 240));
                $res['error'] = $why;
                $res['status'] = rh_licence_status(true)['status'];
                return $res;
            };
            $a = rh_licence_ask_panel($cfg, $domain, $stored['last_issued_at'], $now, $timeout);
            if (!$a['ok']) {
                return $fail($a['error']);
            }
            if (!rh_licence_store_accepted($pdo, $a['answer'], $a['payload'], $stored['last_issued_at'])) {
                return $fail('The licence answer could not be saved.');
            }
            $res['ok'] = true;
            $res['status'] = rh_licence_status(true)['status'];
            return $res;
        } catch (Throwable $e) {
            error_log('licence check: ' . $e->getMessage());
            $res['error'] = 'The check failed unexpectedly.';
            return $res;
        } finally {
            if ($locked && $pdo instanceof PDO) {
                try { $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote(rh_licence_lock_name($pdo, 'rh_licence_check')) . ')')->fetchColumn(); } catch (Throwable $e) { /* released at disconnect */ }
            }
        }
    }

    /**
     * One real check-in with the key in $cfg['key']: send it, verify the signed answer (signature, tenant, domain, anti-replay).
     * Stores nothing. Error texts never contain the key.
     *
     * @return array{ok:bool,error:string,answer:?array,payload:?array}
     */
    function rh_licence_ask_panel(array $cfg, string $domain, int $lastIssuedAt, int $now, int $timeout = 6): array
    {
        $out = ['ok' => false, 'error' => '', 'answer' => null, 'payload' => null];
        if ($cfg['url'] === '' || $cfg['key'] === '') {
            $out['error'] = $cfg['url'] === '' ? 'LICENCE_URL is not set in this site\'s .env.' : 'There is no licence key yet. Save one on the Licence page or set LICENCE_KEY in this site\'s .env.';
            return $out;
        }
        if ($domain === '') {
            $out['error'] = 'The site address (site_url setting) is empty, so the licence cannot be matched to this site.';
            return $out;
        }
        $req = ['tenant' => $cfg['tenant'], 'domain' => $domain, 'key' => $cfg['key'],
            'version' => 'pms-' . date('Ymd', (int)@filemtime(__FILE__))];
        $backup = rh_licence_backup_report($GLOBALS['pdo'] ?? null);
        if ($backup) {
            $req['backup'] = $backup;
        }
        // The last staff change run here (includes/licence-staff.php): the panel then sends only newer ones.
        try {
            $pdoDone = $GLOBALS['pdo'] ?? null;
            if ($pdoDone instanceof PDO) {
                $sf = rh_licence_settings_fresh($pdoDone, ['licence_staff_done_id', 'licence_staff_error']);
                $req['staff_done_id'] = max(0, (int)$sf['licence_staff_done_id']);
                $req['staff_error'] = mb_substr($sf['licence_staff_error'], 0, 240); // why the staff step last stopped ('' = fine)
            }
        } catch (Throwable $e) { /* the panel then sends what it has not seen confirmed */ }
        // The maintenance window held here (0 = none), so the panel can show it arrived.
        $held = rh_maint_read($GLOBALS['pdo'] ?? null, true);
        $req['maintenance_seen'] = $held !== null ? $held['id'] : 0;
        // Licence terms accepted here (includes/licence-extras.php): sent until the last verified answer shows that version
        // accepted. Small and before deploy, so the 4096-byte fit below still only trims deploy.
        try {
            $pdoTerms = $GLOBALS['pdo'] ?? null;
            if ($pdoTerms instanceof PDO) {
                $tl = rh_lx_terms_local($pdoTerms);
                $prev = rh_licence_status();
                $ta = rh_lx_terms_to_send(rh_lx_terms(is_array($prev['payload'] ?? null) ? $prev['payload'] : null), $tl['version'], $tl['by'], $tl['at']);
                if ($ta !== null) {
                    $req['terms_accepted'] = $ta;
                }
            }
        } catch (Throwable $e) { /* it goes with the next check-in */ }
        // Who made this check-in (owner 2026-12-04): the signed-in staff member of a web request (a page visit or Check now);
        // none on the command line or for the panel's nudge. Before deploy: the 4096-byte fit trims deploy first, then this.
        $who = rh_licence_checkin_user(isset($_SESSION) && is_array($_SESSION) ? $_SESSION : [], PHP_SAPI);
        if ($who !== null) {
            $req['user'] = $who;
        }
        // Update from Remote (scripts/deploy-check.php): the request picked up / finished here, its result and the commit
        // checked out now (read from .git, no command run).
        try {
            $pdoDep = $GLOBALS['pdo'] ?? null;
            if ($pdoDep instanceof PDO) {
                $req['deploy'] = rh_licence_deploy_block(rh_licence_settings_fresh($pdoDep, rh_licence_deploy_keys()), rh_licence_git_head(dirname(__DIR__) . '/.git'));
            }
        } catch (Throwable $e) { /* it goes with the next check-in */ }
        $body = rh_licence_request_json($req);
        $http = rh_licence_http_post($cfg['url'], (string)$body, $timeout);
        if ($http['error'] !== '') {
            $out['error'] = 'Could not reach the licence service: ' . $http['error'] . '.';
            return $out;
        }
        $answer = json_decode($http['body'], true);
        if ($http['code'] !== 200 || !is_array($answer)) {
            $code = (is_array($answer) && isset($answer['error']) && is_string($answer['error']) && preg_match('/^[a-z_]{1,30}$/', $answer['error']))
                ? ' (' . $answer['error'] . ')' : '';
            $out['error'] = 'The licence service answered HTTP ' . $http['code'] . $code . '.';
            return $out;
        }
        $v = rh_licence_accept($answer, rh_licence_public_key(), $cfg['tenant'], $domain, $lastIssuedAt, $now);
        if (!$v['ok']) {
            $out['error'] = 'The licence service answer was not accepted (' . rh_licence_reason_words((string)$v['reason']) . ').';
            return $out;
        }
        return ['ok' => true, 'error' => '', 'answer' => $answer, 'payload' => (array)$v['payload']];
    }

    /** Store a VERIFIED answer: token first, then the anti-replay number (a crash between them leaves a token that still verifies), then clear the error. */
    function rh_licence_store_accepted(PDO $pdo, array $answer, array $payload, int $lastIssuedAt): bool
    {
        $tokenJson = json_encode(['payload' => $answer['payload'], 'sig' => $answer['sig']], JSON_UNESCAPED_SLASHES);
        if (!rh_licence_store_write($pdo, 'token', (string)$tokenJson)) {
            return false;
        }
        rh_licence_store_write($pdo, 'last_issued_at', (string)max($lastIssuedAt, (int)$payload['issued_at']));
        rh_licence_store_write($pdo, 'last_error', '');
        $ask = $payload['backup_requested_at'] ?? 0;
        if (is_int($ask) && $ask > 0) {
            rh_licence_store_write($pdo, 'backup_requested_at', (string)$ask); // acted on after the reply (rh_licence_backup_if_requested)
        }
        // Maintenance window (includes/licence-maintenance.php): null or anything unusable clears it. An answer without the
        // field (an older panel, or a fault there) leaves what is held: it ends on this site's own clock anyway.
        if (array_key_exists('maintenance', $payload)) {
            rh_licence_store_write($pdo, 'maintenance', rh_maint_store_value($payload['maintenance']));
            rh_maint_read($pdo, true);
        }
        // Update from Remote: a record of the panel's request ('' = none). scripts/deploy-check.php --want decides from the
        // re-verified token itself (rh_licence_status), never from this row. An answer without the field leaves it as it is.
        if (array_key_exists('deploy_requested', $payload)) {
            $dr = rh_licence_deploy_request($payload['deploy_requested']);
            rh_licence_store_write($pdo, 'deploy_requested', $dr !== null ? (string)json_encode($dr) : '');
        }
        return true;
    }

    // ------------------------------------------------------------------ Update from Remote (panel Deployments, 2026-11-23)
    //
    // The panel may ask this site to pull its own branch: deploy_requested {id, at} inside the SIGNED answer. No cPanel
    // credentials anywhere: the account's cron runs scripts/deploy-check.php --want, `git pull --ff-only origin main` (its
    // output and an "exit=N" line in storage/deploy-last.json; cPanel's uapi cannot run from cron on this host, CageFS)
    // and scripts/deploy-check.php --report. Settings: licence_deploy_requested (record only), licence_deploy_seen_id /
    // licence_deploy_seen_at (picked up), licence_deploy_done_id / licence_deploy_ok ('1'|'0') / licence_deploy_msg (result).
    // Everything below is pure apart from rh_licence_git_head (reads files only).

    if (!defined('RH_LICENCE_DEPLOY_ANSWER_FRESH')) {
        define('RH_LICENCE_DEPLOY_ANSWER_FRESH', 7200);   // act only on an answer issued in the last 2 hours
        define('RH_LICENCE_DEPLOY_LAPSE', 86400);         // and on a request made in the last 24 hours (the panel's own lapse)
        define('RH_LICENCE_DEPLOY_NO_RESULT', 900);       // picked up 15 minutes ago and no result file: recorded as failed
        define('RH_LICENCE_DEPLOY_MSG_MAX', 500);
        define('RH_LICENCE_REQUEST_MAX', 4096);           // the panel refuses a larger check-in body
    }

    /** The settings the deploy step keeps (seen/done ids, pick-up time, result). */
    function rh_licence_deploy_keys(): array
    {
        return ['licence_deploy_seen_id', 'licence_deploy_seen_at', 'licence_deploy_done_id', 'licence_deploy_ok', 'licence_deploy_msg'];
    }

    /** The panel's request as {id, at} (whole numbers > 0), or null (null, missing or malformed). */
    function rh_licence_deploy_request($v): ?array
    {
        if (!is_array($v) || !is_int($v['id'] ?? null) || !is_int($v['at'] ?? null) || $v['id'] <= 0 || $v['at'] <= 0) {
            return null;
        }
        return ['id' => $v['id'], 'at' => $v['at']];
    }

    /**
     * The request id to pick up now from a VERIFIED payload, 0 = nothing to do. Only when the answer is under 2 hours old,
     * the request under 24 hours old, and its id newer than the one picked up and the one finished here. Never while an
     * earlier pick-up is still running (picked up, no result yet, under RH_LICENCE_DEPLOY_NO_RESULT): a second pull at
     * the same time would let the first one's result be recorded against the newer request.
     */
    function rh_licence_deploy_want(?array $payload, int $seenId, int $doneId, int $now, int $seenAt = 0): int
    {
        if ($payload === null) {
            return 0;
        }
        if ($seenId > $doneId && $now - $seenAt < RH_LICENCE_DEPLOY_NO_RESULT) {
            return 0; // one in flight: the next cron run after its result (or after it is marked as left no result)
        }
        $r = rh_licence_deploy_request($payload['deploy_requested'] ?? null);
        $issued = $payload['issued_at'] ?? 0;
        if ($r === null || !is_int($issued) || $issued <= 0 || $now - $issued >= RH_LICENCE_DEPLOY_ANSWER_FRESH
            || $now - $r['at'] >= RH_LICENCE_DEPLOY_LAPSE || $r['id'] <= $seenId || $r['id'] <= $doneId) {
            return 0;
        }
        return $r['id'];
    }

    /**
     * What --report records: 'result' (a result file written after the pick-up), 'no_result' (picked up 15+ minutes ago and
     * no usable file) or 'none'. An empty file, or one without its end (git's `exit=N` line or the uapi JSON's closing
     * brace: rh_licence_deploy_file_complete), may still be being written by a pull that outlasts one cron run: it waits
     * (owner 2026-11-24: the cron may run every minute). After 15 minutes whatever is there is read.
     * $fileMtime null = no file.
     */
    function rh_licence_deploy_report_decide(int $seenId, int $doneId, int $seenAt, ?int $fileMtime, int $fileSize, int $now, bool $fileComplete = true): string
    {
        if ($seenId <= $doneId) {
            return 'none';
        }
        if ($seenAt <= 0) {
            return 'no_result'; // no pick-up time: no file can be matched to it
        }
        $late = $now - $seenAt >= RH_LICENCE_DEPLOY_NO_RESULT;
        if ($fileMtime !== null && $fileMtime >= $seenAt && (($fileSize > 0 && $fileComplete) || $late)) {
            return 'result';
        }
        return $late ? 'no_result' : 'none';
    }

    /** True when a result file's end is there: a last line `exit=N` (git) or a closing `}` (uapi JSON). Pass its tail. */
    function rh_licence_deploy_file_complete(string $tail): bool
    {
        $tail = rtrim($tail);
        return $tail !== '' && (preg_match('/(?:^|\n)exit=\d+$/', $tail) === 1 || substr($tail, -1) === '}');
    }

    /**
     * Text for the panel: credentials in addresses (scheme://user:pass@ or scheme://token@ -> scheme://***@, as git echoes
     * remote URLs) and token-shaped text removed, printable ASCII only (a predictable size in the check-in), at most $max characters.
     */
    function rh_licence_deploy_scrub(string $text, int $max = RH_LICENCE_DEPLOY_MSG_MAX): string
    {
        $text = (string)preg_replace('~\b([a-z][a-z0-9+.\-]*://)[^\s/]+@~i', '$1***@', $text);
        $text = (string)preg_replace('/(github_pat_[A-Za-z0-9_]+|gh[pousr]_[A-Za-z0-9_]{6,}|cpanel\s+[^\s:]+:\S+|Bearer\s+\S+)/i', '[token]', $text);
        $text = (string)preg_replace('/[^\x20-\x7E]+/', ' ', $text);
        return substr(trim((string)preg_replace('/ {2,}/', ' ', $text)), 0, max(0, $max));
    }

    /**
     * The result file the cron line wrote (storage/deploy-last.json), as {ok, msg} (msg scrubbed, at most 500 characters):
     *  - the output of `git pull --ff-only origin main` (stdout and stderr) ending in a line "exit=N" (the cron line since
     *    2026-11-23): see rh_licence_deploy_git_result. Git output without that line = the command did not finish;
     *  - the older uapi JSON, {"result": {"status": 1|0, "errors": [...]}} (or the same without "result"; text around the
     *    JSON is stderr), still read so a result written by the old cron line is recorded too.
     */
    function rh_licence_deploy_uapi_result(string $body): array
    {
        if (trim($body) === '') {
            return ['ok' => false, 'msg' => 'The update command wrote nothing (check the cron line in scripts/deploy-check.php).'];
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $body) ?: []), static fn($l) => $l !== ''));
        if ($lines && preg_match('/^exit=(\d+)$/D', $lines[count($lines) - 1], $m)) {
            return rh_licence_deploy_git_result(array_slice($lines, 0, -1), (int)$m[1]); // checked first: git output may hold "{...}"
        }
        $j = json_decode($body, true);
        if (!is_array($j)) {
            $a = strpos($body, '{');
            $b = strrpos($body, '}');
            $j = ($a !== false && $b !== false && $b > $a) ? json_decode(substr($body, $a, $b - $a + 1), true) : null;
        }
        if (is_array($j) && is_array($j['result'] ?? null) && !array_key_exists('status', $j)) {
            $j = $j['result'];
        }
        if (!is_array($j) || !array_key_exists('status', $j)) {
            if (preg_grep('/^(From |Updating |Already up|Fast-forward|error:|fatal:|hint:)/', $lines)) {
                return ['ok' => false, 'msg' => rh_licence_deploy_scrub('The update command did not finish (no exit code): ' . implode(' ', array_slice($lines, -5)))];
            }
            return ['ok' => false, 'msg' => rh_licence_deploy_scrub('cPanel did not answer in the expected way: ' . substr($body, 0, 300))];
        }
        if ((int)$j['status'] === 1) {
            return ['ok' => true, 'msg' => 'cPanel accepted Update from Remote.'];
        }
        $why = [];
        foreach ((array)($j['errors'] ?? []) as $x) {
            if (is_scalar($x)) {
                $why[] = (string)$x;
            } elseif (is_array($x)) {
                $why[] = implode(' ', array_filter($x, 'is_scalar'));
            }
        }
        $why = trim(implode(' ', $why));
        return ['ok' => false, 'msg' => rh_licence_deploy_scrub('cPanel said no: ' . ($why !== '' ? $why : 'no reason given')
            . ' (it only pulls when the live copy can fast-forward: local changes on the server stop it).')];
    }

    /**
     * `git pull --ff-only` output lines (the "exit=N" line taken off) as {ok, msg}. Exit 0 = done: "Already up to date."
     * or the "Updating a..b" line with "Fast-forward" and the "N files changed" line (found anywhere: 2>&1 mixes stdout
     * and stderr). Any other exit = failed: git's own lines from the first "error:" / "fatal:" on (hint: lines left
     * out), or the last 5 lines when there is none (e.g. the shell's "No such file" for exit 127).
     */
    function rh_licence_deploy_git_result(array $lines, int $exit): array
    {
        $text = implode("\n", $lines);
        if ($exit === 0) {
            if (preg_match('/^Already up[ -]to[ -]date\b/mi', $text)) {
                return ['ok' => true, 'msg' => 'git pull: Already up to date.'];
            }
            $parts = [];
            if (preg_match('/^Updating \S+/m', $text, $u)) {
                $parts[] = $u[0];
            }
            if (preg_match('/^Fast-forward\b/m', $text)) {
                $parts[] = 'Fast-forward';
            }
            if (preg_match('/^\d+ files? changed[^\n]*/m', $text, $c)) {
                $parts[] = $c[0];
            }
            return ['ok' => true, 'msg' => rh_licence_deploy_scrub('git pull: ' . ($parts ? implode(', ', $parts) : 'finished') . '.')];
        }
        $why = array_slice($lines, -5);
        foreach ($lines as $i => $l) {
            if (preg_match('/^(error|fatal):/i', $l)) {
                $why = array_slice($lines, $i);
                break;
            }
        }
        $why = array_filter($why, static fn($l) => strncasecmp($l, 'hint:', 5) !== 0);
        return ['ok' => false, 'msg' => rh_licence_deploy_scrub('git pull failed (exit ' . $exit . '): ' . ($why ? implode(' ', $why) : 'no output'))];
    }

    /**
     * The commit checked out in a git folder, read from the files only (HEAD -> ref -> refs/heads/* or packed-refs; a
     * ".git" file pointing elsewhere is followed once; a ref with ".." is refused). Null when it cannot be read.
     */
    function rh_licence_git_head(string $gitDir): ?string
    {
        if (is_file($gitDir)) {
            $line = trim((string)@file_get_contents($gitDir, false, null, 0, 1024));
            if (strncmp($line, 'gitdir:', 7) !== 0) {
                return null;
            }
            $to = trim(substr($line, 7));
            $gitDir = ($to !== '' && ($to[0] === '/' || preg_match('#^[A-Za-z]:[\\\\/]#', $to))) ? $to : dirname($gitDir) . '/' . $to;
        }
        $head = trim((string)@file_get_contents($gitDir . '/HEAD', false, null, 0, 1024));
        if (preg_match('/^[0-9a-f]{40}$/D', $head)) {
            return $head; // detached
        }
        if (!preg_match('#^ref: (refs/heads/[A-Za-z0-9_][A-Za-z0-9_./-]*)$#D', $head, $m) || strpos($m[1], '..') !== false) {
            return null;
        }
        $ref = $m[1];
        $loose = trim((string)@file_get_contents($gitDir . '/' . $ref, false, null, 0, 128));
        if (preg_match('/^[0-9a-f]{40}$/D', $loose)) {
            return $loose;
        }
        foreach (@file($gitDir . '/packed-refs', FILE_IGNORE_NEW_LINES) ?: [] as $l) {
            if (preg_match('#^([0-9a-f]{40}) (\S+)$#D', $l, $pm) && $pm[2] === $ref) {
                return $pm[1];
            }
        }
        return null;
    }

    /**
     * The check-in's `deploy` object {seen_id, done_id, ok, msg, sha}: ok/msg only once a request has finished here, sha
     * only when the live commit could be read.
     */
    function rh_licence_deploy_block(array $s, ?string $sha): array
    {
        $done = max(0, (int)($s['licence_deploy_done_id'] ?? 0));
        $b = ['seen_id' => max(0, (int)($s['licence_deploy_seen_id'] ?? 0)), 'done_id' => $done];
        if ($done > 0) {
            $b['ok'] = (string)($s['licence_deploy_ok'] ?? '') === '1';
            $b['msg'] = rh_licence_deploy_scrub((string)($s['licence_deploy_msg'] ?? ''));
        }
        if ($sha !== null && preg_match('/^[0-9a-f]{40}$/D', $sha)) {
            $b['sha'] = $sha;
        }
        return $b;
    }

    /**
     * Who made this check-in (owner 2026-12-04): {username, name} of the signed-in staff member of a web request, null on the
     * command line or with nobody signed in. Each value valid UTF-8 (mb_scrub), control characters made spaces, at most 100
     * characters (mb_substr: never a byte cut, so the body always json_encodes). Pure. @return array{username:string,name:string}|null
     */
    function rh_licence_checkin_user(array $session, string $sapi): ?array
    {
        if ($sapi === 'cli' || empty($session['admin_user_id'])) {
            return null;
        }
        $clean = static function ($v): string {
            $s = mb_scrub(is_scalar($v) ? (string)$v : '', 'UTF-8');
            $s = (string)preg_replace('/[\x{0}-\x{1F}\x{7F}-\x{9F}]+/u', ' ', $s);
            return trim(mb_substr(trim($s), 0, 100, 'UTF-8'));
        };
        $username = $clean($session['admin_username'] ?? '');
        return $username === '' ? null : ['username' => $username, 'name' => $clean($session['admin_full_name'] ?? '')];
    }

    /** The check-in body as JSON under the panel's 4096-byte limit: an over-long body loses deploy.msg first (cut, then
     * emptied), then the deploy object, then (only if still too long) who made the check-in (user). */
    function rh_licence_request_json(array $req, int $max = RH_LICENCE_REQUEST_MAX): string
    {
        $body = (string)json_encode($req, JSON_UNESCAPED_SLASHES);
        while (strlen($body) > $max && isset($req['deploy']['msg']) && is_string($req['deploy']['msg']) && $req['deploy']['msg'] !== '') {
            $msg = $req['deploy']['msg'];
            $req['deploy']['msg'] = substr($msg, 0, max(0, strlen($msg) - (strlen($body) - $max) - 1));
            $body = (string)json_encode($req, JSON_UNESCAPED_SLASHES);
        }
        if (strlen($body) > $max && isset($req['deploy'])) {
            unset($req['deploy']);
            $body = (string)json_encode($req, JSON_UNESCAPED_SLASHES);
        }
        if (strlen($body) > $max && isset($req['user'])) {
            unset($req['user']);
            $body = (string)json_encode($req, JSON_UNESCAPED_SLASHES);
        }
        return $body;
    }

    // ------------------------------------------------------------------ backups the panel asks for

    /** Fresh read of site settings (no cache). @return array<string,string> */
    function rh_licence_settings_fresh(PDO $pdo, array $keys): array
    {
        $out = array_fill_keys($keys, '');
        if (!$keys) {
            return $out;
        }
        $st = $pdo->prepare('SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
        $st->execute(array_values($keys));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['setting_key']] = (string)$r['setting_value'];
        }
        return $out;
    }

    /**
     * What this site tells the panel about its own backups: dates (unix), compressed size, an error code. Never a
     * path, a file name, an error text or any hotel data. [] when nothing can be read.
     */
    function rh_licence_backup_report(?PDO $pdo): array
    {
        if (!($pdo instanceof PDO)) {
            return [];
        }
        try {
            $s = rh_licence_settings_fresh($pdo, ['last_backup_at', 'last_backup_size', 'last_backup_error', 'last_backup_error_at',
                'last_backup_downloaded_at', 'licence_backup_seen_at']);
            $t = static function (string $v): int {
                $u = $v !== '' ? strtotime($v) : false;
                return $u === false ? 0 : (int)$u;
            };
            $code = '';
            if (trim($s['last_backup_error']) !== '') {
                if (!function_exists('rh_db_backup_code_from_error')) {
                    require_once __DIR__ . '/db-backup.php';
                }
                $code = rh_db_backup_code_from_error($s['last_backup_error']);
            }
            return ['last_at' => $t($s['last_backup_at']), 'size' => max(0, (int)$s['last_backup_size']), 'error_at' => $t($s['last_backup_error_at']),
                'error_code' => $code, 'offsite_at' => $t($s['last_backup_downloaded_at']), 'requested_seen' => max(0, (int)$s['licence_backup_seen_at'])];
        } catch (Throwable $e) {
            error_log('licence backup report: ' . $e->getMessage());
            return [];
        }
    }

    /** Pure: should a new panel request run a backup now? Not when already acted on, or the last good backup is under 6 hours old. */
    function rh_licence_backup_decide(int $requestedAt, int $seenAt, int $lastBackupAt, int $now): string
    {
        if ($requestedAt <= 0 || $requestedAt <= $seenAt) {
            return 'none';
        }
        return ($lastBackupAt > 0 && $now - $lastBackupAt < 21600) ? 'fresh' : 'run';
    }

    /**
     * After a check-in, in the after-reply hook only: acts on a new backup request from the panel, then checks in again
     * so the panel sees the result straight away. The request is marked as seen first, so a failing backup is not
     * retried until the panel asks again; the backup engine's own lock stops two at once.
     */
    function rh_licence_backup_if_requested(): void
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!($pdo instanceof PDO) || !rh_licence_enabled()) {
            return;
        }
        try {
            $s = rh_licence_settings_fresh($pdo, ['licence_backup_requested_at', 'licence_backup_seen_at', 'last_backup_at']);
            $req = max(0, (int)$s['licence_backup_requested_at']);
            $last = $s['last_backup_at'] !== '' ? (int)strtotime($s['last_backup_at']) : 0;
            $what = rh_licence_backup_decide($req, max(0, (int)$s['licence_backup_seen_at']), $last, time());
            if ($what === 'none') {
                return;
            }
            rh_licence_store_write($pdo, 'backup_seen_at', (string)$req);
            if ($what === 'run') {
                if (!function_exists('rh_db_backup_run')) {
                    require_once __DIR__ . '/db-backup.php';
                }
                @set_time_limit(900);
                // a laptop copy of the code never stamps the live database as backed up (same rule as the Backups page)
                rh_db_backup_run($pdo, dirname(__DIR__), ['stamp' => PHP_OS_FAMILY !== 'Windows']);
            }
            rh_licence_check_now(false, 6); // reports the result now (the panel shows it at once)
        } catch (Throwable $e) {
            error_log('licence backup request: ' . $e->getMessage());
        }
    }

    /** Characters allowed in a licence key (also what the stored copy can round-trip). */
    function rh_licence_key_valid(string $key): bool
    {
        return strlen($key) >= 8 && strlen($key) <= 200 && preg_match('/^[\x21-\x7E]+$/', $key) === 1;
    }

    /**
     * Test a new licence key with a real check-in and save it ONLY if the panel accepts it (verified signed answer for THIS
     * tenant and domain). On any failure nothing is written: not the key, not the stored status, not the error record.
     * Needs licensing switched on; LICENCE_URL and LICENCE_TENANT are always the .env ones.
     *
     * @return array{ok:bool,error:string,status:string}
     */
    function rh_licence_set_key(string $newKey, int $timeout = 6): array
    {
        $res = ['ok' => false, 'error' => '', 'status' => ''];
        $pdo = $GLOBALS['pdo'] ?? null;
        $locked = false;
        try {
            if (!rh_licence_enabled()) {
                $res['error'] = 'Licensing is not switched on for this site.';
                return $res;
            }
            $newKey = trim($newKey);
            if (!rh_licence_key_valid($newKey)) {
                $res['error'] = 'That does not look like a licence key (8 to 200 letters, numbers or symbols, no spaces).';
                return $res;
            }
            if (!($pdo instanceof PDO)) {
                $res['error'] = 'No database connection.';
                return $res;
            }
            try {
                $locked = (int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote(rh_licence_lock_name($pdo, 'rh_licence_check')) . ', 0)')->fetchColumn() === 1;
            } catch (Throwable $e) {
                $locked = false;
            }
            if (!$locked) {
                $res['error'] = 'Another check is already running. Try again in a moment.';
                return $res;
            }
            $now = time();
            $stored = rh_licence_store_read($pdo);
            $cfg = rh_licence_config(false);
            $cfg['key'] = $newKey;
            $a = rh_licence_ask_panel($cfg, rh_licence_site_domain(), $stored['last_issued_at'], $now, $timeout);
            if (!$a['ok']) {
                $res['error'] = $a['error'];
                return $res;
            }
            if (!rh_licence_key_override_write($pdo, $newKey)) {
                $res['error'] = 'The key was accepted but could not be saved. The old key is still in use.';
                return $res;
            }
            rh_licence_store_accepted($pdo, $a['answer'], $a['payload'], $stored['last_issued_at']);
            rh_licence_store_write($pdo, 'last_check_at', (string)$now);
            $res['ok'] = true;
            $res['status'] = rh_licence_status(true)['status'];
            return $res;
        } catch (Throwable $e) {
            error_log('licence set key: ' . $e->getMessage());
            $res['error'] = 'The key could not be tested. Nothing was changed.';
            return $res;
        } finally {
            if ($locked && $pdo instanceof PDO) {
                try { $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote(rh_licence_lock_name($pdo, 'rh_licence_check')) . ')')->fetchColumn(); } catch (Throwable $e) { /* released at disconnect */ }
            }
        }
    }

    /** Drop the key saved on the Licence page so check-ins use LICENCE_KEY from .env again. Changes no status. */
    function rh_licence_clear_key_override(): bool
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        return rh_licence_enabled() && $pdo instanceof PDO && rh_licence_key_override_write($pdo, null);
    }

    /** Minutes between automatic checks: LICENCE_CHECK_MINUTES in .env, default 60 (an hourly safety net; the panel also nudges the site straight after any change). 5 to 1440. */
    function rh_licence_check_interval_seconds(): int
    {
        $m = rh_licence_env('LICENCE_CHECK_MINUTES');
        $m = ctype_digit($m) ? (int)$m : 60;
        return max(5, min(1440, $m)) * 60;
    }

    /** Due every interval (default hourly), and again after 30 minutes when the last attempt failed. Pure apart from the interval setting. */
    function rh_licence_check_due(array $stored, int $now): bool
    {
        $last = (int)($stored['last_check_at'] ?? 0);
        if ($last <= 0 || $now - $last >= rh_licence_check_interval_seconds()) {
            return true;
        }
        return ((string)($stored['last_error'] ?? '')) !== '' && $now - $last >= 1800;
    }

    /**
     * Lazy daily check: from an admin page load, AFTER the response has been sent (the page never waits on the panel).
     * Registers one shutdown hook per request; does nothing when licensing is off.
     * $everySeconds > 0 checks sooner than the usual schedule: during a maintenance window (every 5 minutes), so End now on
     * the panel lands even when its nudge came within a minute of the last check and was ignored.
     */
    function rh_licence_maybe_check_after_response(int $everySeconds = 0): void
    {
        static $registered = false;
        if ($registered || PHP_SAPI === 'cli' || !rh_licence_enabled()) {
            return;
        }
        try {
            $pdo = $GLOBALS['pdo'] ?? null;
            $stored = rh_licence_store_read($pdo instanceof PDO ? $pdo : null);
            $soon = $everySeconds > 0 && time() - (int)$stored['last_check_at'] >= $everySeconds;
            if (!$soon && !rh_licence_check_due($stored, time())) {
                return;
            }
            $registered = true;
            register_shutdown_function(static function () use ($soon, $everySeconds): void {
                try {
                    @ignore_user_abort(true);
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        @session_write_close();
                    }
                    $detached = false;
                    if (function_exists('fastcgi_finish_request')) {
                        @fastcgi_finish_request();
                        $detached = true;
                    } elseif (function_exists('litespeed_finish_request')) {
                        @litespeed_finish_request();
                        $detached = true;
                    } else {
                        while (ob_get_level() > 0) {
                            @ob_end_flush();
                        }
                        @flush();
                    }
                    // Not truly detached (some hosts): keep the wait short so the visitor is not held for long.
                    $chk = rh_licence_check_now(!$soon, $detached ? 6 : 3, $soon ? $everySeconds : 0); // $soon: a maintenance window, checked off the usual schedule
                    if ($detached && !empty($chk['ok'])) {
                        rh_licence_staff_after_check(); // staff changes from the panel, then the staff report
                    }
                    if ($detached) {
                        rh_licence_backup_if_requested(); // a backup only where the visitor is truly not waiting
                    }
                } catch (Throwable $e) {
                    error_log('licence lazy check: ' . $e->getMessage());
                }
            });
        } catch (Throwable $e) {
            error_log('licence lazy check setup: ' . $e->getMessage());
        }
    }

    /**
     * The panel's nudge (api/licence-ping.php): "something changed, check now". It carries no data and no authority —
     * the site still fetches and verifies the signed answer itself — so the worst a stranger can do is cause an extra
     * check, and that is limited to one a minute. The check runs after the reply is sent.
     * @return bool true when a check was scheduled
     */
    function rh_licence_nudge(int $now = 0): bool
    {
        static $registered = false;
        if ($registered || !rh_licence_enabled()) {
            return false;
        }
        try {
            $now = $now > 0 ? $now : time();
            $pdo = $GLOBALS['pdo'] ?? null;
            $stored = rh_licence_store_read($pdo instanceof PDO ? $pdo : null);
            if ($now - (int)($stored['last_check_at'] ?? 0) < 60) {
                return false;
            }
            $registered = true;
            register_shutdown_function(static function (): void {
                try {
                    @ignore_user_abort(true);
                    if (function_exists('fastcgi_finish_request')) {
                        @fastcgi_finish_request();
                    } elseif (function_exists('litespeed_finish_request')) {
                        @litespeed_finish_request();
                    } else {
                        while (ob_get_level() > 0) {
                            @ob_end_flush();
                        }
                        @flush();
                    }
                    $chk = rh_licence_check_now(false, 6);
                    if (!empty($chk['ok'])) {
                        rh_licence_staff_after_check();
                    }
                    rh_licence_backup_if_requested();
                } catch (Throwable $e) {
                    error_log('licence nudge: ' . $e->getMessage());
                }
            });
            return true;
        } catch (Throwable $e) {
            error_log('licence nudge setup: ' . $e->getMessage());
            return false;
        }
    }
}
