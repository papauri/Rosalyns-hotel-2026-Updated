<?php

/**
 * Report a problem, licence terms and What's new / banners from the licence panel (owner 2026-12-03).
 * Contract: msp-control-panel/.claude/SPEC_2026-12-03_report-terms-whatsnew.md sections 1, 2, 3 and 6.
 *
 * The panel's SIGNED licence answer may carry (each optional; missing or invalid = the feature stays quiet):
 *   report_problem {enabled, who: all|managers}            -> "Report a problem" link (admin/report-problem.php)
 *   terms null | {version, title, published, accepted, text} -> administrators are asked to accept (never a lock)
 *   whats_new null | {version, title, body, released}       -> "What's new" card, once per browser per version
 *   notices [] | up to 3 {id, message, link, until}          -> closable strips at the top of staff pages
 * Read from the stored, re-verified answer (rh_licence_status()['payload']); nothing from the panel is ever shown as HTML.
 *
 * Settings (site_settings, written only through rh_licence_store_write): licence_terms_accepted_version / _by / _at.
 * While the version held here is not shown as accepted by the panel, every check-in carries
 * "terms_accepted": {version, by, at} (rh_licence_ask_panel).
 *
 * Problem reports are posted by this server to <panel>/api/report.php next to LICENCE_URL, with the licence key; the
 * browser never calls the panel. Everything above the "page parts" line is pure (the tests drive it).
 */

if (!function_exists('rh_lx_text')) {

    if (!defined('RH_LX_MANAGER_LEVEL')) {
        define('RH_LX_MANAGER_LEVEL', 75);      // admin/includes/permissions.php getAllRoles(): manager 75, admin 100
        define('RH_LX_REPORT_BODY_MAX', 16384); // the panel refuses a larger report body
        define('RH_LX_REPORT_PER_HOUR', 5);     // per signed-in person (this site's own limit)
    }

    // ------------------------------------------------------------------ reading the panel's fields (pure)

    /**
     * A plain-text value from the panel, or null when it is not one: a string, trimmed, 1..$max bytes, no control
     * characters ($multiline lets "\n" through). $allowEmpty accepts ''.
     */
    function rh_lx_text($v, int $max, bool $multiline = false, bool $allowEmpty = false): ?string
    {
        if (!is_string($v) || !preg_match('//u', $v)) {
            return null;
        }
        $v = trim($v);
        if ($v === '') {
            return $allowEmpty ? '' : null;
        }
        if (strlen($v) > $max) {
            return null;
        }
        $bad = $multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        return preg_match($bad, $v) ? null : $v;
    }

    /** A real calendar date "YYYY-MM-DD", else null. */
    function rh_lx_date($v): ?string
    {
        return (is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) ? $v : null;
    }

    /** report_problem from the answer: {enabled: bool, who: all|managers}, or null (link hidden). */
    function rh_lx_report_problem(?array $payload): ?array
    {
        $r = $payload['report_problem'] ?? null;
        if (!is_array($r) || !is_bool($r['enabled'] ?? null) || !in_array($r['who'] ?? null, ['all', 'managers'], true)) {
            return null;
        }
        return ['enabled' => $r['enabled'], 'who' => $r['who']];
    }

    /** May this person report a problem? Switched on, and "managers" = manager level and above (administrators included). */
    function rh_lx_report_allowed(?array $rp, string $role, int $roleLevel): bool
    {
        if ($rp === null || $rp['enabled'] !== true) {
            return false;
        }
        return $rp['who'] === 'all' || $role === 'admin' || $roleLevel >= RH_LX_MANAGER_LEVEL;
    }

    /**
     * terms from the answer, or null (nothing published, missing or invalid). Not yet accepted terms must carry their text
     * (nobody can accept what they cannot read). @return array{version:int,title:string,published:string,accepted:bool,text:string}|null
     */
    function rh_lx_terms(?array $payload): ?array
    {
        $t = $payload['terms'] ?? null;
        if (!is_array($t)) {
            return null;
        }
        $ver = $t['version'] ?? null;
        $title = rh_lx_text($t['title'] ?? null, 120);
        $pub = rh_lx_date($t['published'] ?? null);
        $acc = $t['accepted'] ?? null;
        if (!is_int($ver) || $ver < 1 || $title === null || $pub === null || !is_bool($acc)) {
            return null;
        }
        // The panel always sends the text (contract change 2026-12-03). Not accepted needs it (nobody accepts what they cannot
        // read); accepted terms without a usable text still count, shown without it.
        $text = rh_lx_text($t['text'] ?? null, 20000, true);
        if ($text === null) {
            if (!$acc) {
                return null;
            }
            $text = '';
        }
        return ['version' => $ver, 'title' => $title, 'published' => $pub, 'accepted' => $acc, 'text' => $text];
    }

    /** Ask this person to accept now? Administrators only, terms not accepted at the panel and not accepted here either. */
    function rh_lx_terms_prompt_due(?array $terms, string $role, int $localVersion): bool
    {
        return $role === 'admin' && $terms !== null && $terms['accepted'] === false && $localVersion !== $terms['version'];
    }

    /**
     * The check-in's "terms_accepted" block, or null. Sent while the acceptance held here is not shown as accepted by the
     * last verified answer for that same version (spec section 2); stops once it is.
     * @return array{version:int,by:string,at:int}|null
     */
    function rh_lx_terms_to_send(?array $terms, int $localVersion, string $by, int $at): ?array
    {
        if ($localVersion < 1 || $at <= 0) {
            return null;
        }
        if ($terms !== null && $terms['version'] === $localVersion && $terms['accepted'] === true) {
            return null;
        }
        return ['version' => $localVersion, 'by' => rh_lx_clip($by, 120), 'at' => $at];
    }

    /** whats_new from the answer, or null. @return array{version:string,title:string,body:string,released:string}|null */
    function rh_lx_whats_new(?array $payload): ?array
    {
        $w = $payload['whats_new'] ?? null;
        if (!is_array($w)) {
            return null;
        }
        $ver = rh_lx_text($w['version'] ?? null, 20);
        $title = rh_lx_text($w['title'] ?? null, 120);
        $body = rh_lx_text($w['body'] ?? null, 4000, true);
        $rel = $w['released'] ?? null;
        $rel = $rel === '' ? '' : rh_lx_date($rel);
        if ($ver === null || !preg_match('/^[0-9A-Za-z][0-9A-Za-z.\-]*$/D', $ver) || $title === null || $body === null || $rel === null) {
            return null;
        }
        return ['version' => $ver, 'title' => $title, 'body' => $body, 'released' => $rel];
    }

    /**
     * notices from the answer: at most 3 valid ones, in the panel's order. One that ended before $today (this site's own
     * clock; the stored answer can be a day old) is left out. @return list<array{id:int,message:string,link:string,until:?string}>
     */
    function rh_lx_notices(?array $payload, string $today): array
    {
        $list = $payload['notices'] ?? null;
        if (!is_array($list) || $list !== array_values($list)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach (array_slice($list, 0, 3) as $n) {
            if (!is_array($n)) {
                continue;
            }
            $id = $n['id'] ?? null;
            $msg = rh_lx_text($n['message'] ?? null, 300);
            $link = $n['link'] ?? null;
            $link = $link === '' ? '' : ((is_string($link) && strlen($link) <= 255 && preg_match('#^https://[^\s<>"\'\x00-\x1F\x7F]+$#iD', $link)) ? $link : null);
            $untilRaw = $n['until'] ?? null;
            $until = $untilRaw === null ? null : rh_lx_date($untilRaw);
            if (!is_int($id) || $id < 1 || isset($seen[$id]) || $msg === null || $link === null || ($untilRaw !== null && $until === null)) {
                continue;
            }
            if ($until !== null && $until < $today) {
                continue;
            }
            $seen[$id] = true;
            $out[] = ['id' => $id, 'message' => $msg, 'link' => $link, 'until' => $until];
        }
        return $out;
    }

    // ------------------------------------------------------------------ problem reports (pure)

    /** Valid UTF-8, no control characters (newlines kept when $multiline), at most $max BYTES, cut on a character edge. */
    function rh_lx_clip($v, int $max, bool $multiline = false): string
    {
        $s = is_scalar($v) ? (string)$v : '';
        if (!preg_match('//u', $s)) {
            $s = function_exists('mb_convert_encoding') ? (string)mb_convert_encoding($s, 'UTF-8', 'UTF-8') : '';
            if (!preg_match('//u', $s)) {
                $s = (string)preg_replace('/[^\x20-\x7E\n]/', '', $s);
            }
        }
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = $multiline ? (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $s) : (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
        $s = trim($s);
        if (strlen($s) > $max) {
            $s = rtrim(mb_strcut($s, 0, $max, 'UTF-8'));
        }
        return $s;
    }

    /**
     * The "report" block for the panel from the form and what the server knows. Subject and message are what the person
     * typed: refused (with a reason) when empty or too long; everything else is cut to fit.
     * @param array $in subject, message, page, browser, user{name,username,role,email}, version, errors[]
     * @return array{ok:bool,error:string,report:?array}
     */
    function rh_lx_report_build(array $in): array
    {
        $subject = rh_lx_clip($in['subject'] ?? '', 100000);
        $message = rh_lx_clip($in['message'] ?? '', 100000, true);
        if ($subject === '' || $message === '') {
            return ['ok' => false, 'error' => 'Please fill in both the subject and what happened.', 'report' => null];
        }
        if (strlen($subject) > 120) {
            return ['ok' => false, 'error' => 'The subject is too long: keep it under 120 characters.', 'report' => null];
        }
        if (strlen($message) > 4000) {
            return ['ok' => false, 'error' => 'The description is too long: keep it under 4000 characters.', 'report' => null];
        }
        $u = is_array($in['user'] ?? null) ? $in['user'] : [];
        $email = rh_lx_clip($u['email'] ?? '', 120);
        $errors = [];
        foreach (is_array($in['errors'] ?? null) ? array_values($in['errors']) : [] as $e) {
            $e = rh_lx_clip($e, 300);
            if ($e !== '') {
                $errors[] = $e;
            }
        }
        return ['ok' => true, 'error' => '', 'report' => [
            'subject' => $subject,
            'message' => $message,
            'page' => rh_lx_clip($in['page'] ?? '', 255),
            'browser' => rh_lx_clip($in['browser'] ?? '', 255),
            'user' => [
                'name' => rh_lx_clip($u['name'] ?? '', 120),
                'username' => rh_lx_clip($u['username'] ?? '', 60),
                'role' => rh_lx_clip($u['role'] ?? '', 40),
                'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
            ],
            'version' => rh_lx_clip($in['version'] ?? '', 20),
            'errors' => array_slice($errors, -10), // the last 10 (the newest)
        ]];
    }

    /** The request body for api/report.php under the panel's 16384-byte limit (oldest errors dropped first), or '' when it cannot fit. */
    function rh_lx_report_json(string $tenant, string $domain, string $key, array $report, int $max = RH_LX_REPORT_BODY_MAX): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $req = ['tenant' => $tenant, 'domain' => $domain, 'key' => $key, 'report' => $report];
        $body = (string)json_encode($req, $flags);
        while (strlen($body) > $max && !empty($req['report']['errors'])) {
            array_shift($req['report']['errors']);
            $body = (string)json_encode($req, $flags);
        }
        return strlen($body) > $max ? '' : $body;
    }

    /** api/<file> next to the configured licence address, or '' when it is not the usual .../licence.php. */
    function rh_lx_panel_url(string $licenceUrl, string $file): string
    {
        return preg_match('#^(https?://[^?\#]+/)licence\.php$#i', trim($licenceUrl), $m) ? $m[1] . $file : '';
    }

    /**
     * What the panel answered, in words for staff. Nothing in the answer is followed as an instruction.
     * @return array{ok:bool,ref:int,message:string}
     */
    function rh_lx_report_reply(int $code, string $body, string $error, string $supportEmail): array
    {
        $mail = $supportEmail !== '' ? ' Please email ' . $supportEmail . ' instead.' : '';
        $ans = json_decode($body, true);
        if ($error === '' && $code === 200 && is_array($ans) && ($ans['ok'] ?? null) === true && is_int($ans['ref'] ?? null) && $ans['ref'] > 0) {
            return ['ok' => true, 'ref' => $ans['ref'], 'message' => 'Sent. Reference #' . $ans['ref'] . '.'];
        }
        if ($code === 403 && is_array($ans) && ($ans['error'] ?? null) === 'off') {
            return ['ok' => false, 'ref' => 0, 'message' => 'Reporting problems from the system is switched off.' . $mail];
        }
        if ($code === 429) {
            return ['ok' => false, 'ref' => 0, 'message' => 'Too many reports were sent in the last hour, so this one was not sent.' . $mail];
        }
        return ['ok' => false, 'ref' => 0, 'message' => 'The report could not be sent.' . $mail];
    }

    /**
     * This person's own limit: at most $limit reports in $window seconds. Pure: pass the times kept so far.
     * @return array{0:bool,1:list<int>} allowed, the times to keep (with $now added when allowed)
     */
    function rh_lx_rate_allow(array $stamps, int $now, int $limit = RH_LX_REPORT_PER_HOUR, int $window = 3600): array
    {
        $keep = array_values(array_filter($stamps, static function ($t) use ($now, $window) {
            return is_int($t) && $t <= $now && $now - $t < $window;
        }));
        if (count($keep) >= $limit) {
            return [false, $keep];
        }
        $keep[] = $now;
        return [true, $keep];
    }

    /** The page the person came from (path only of a same-site address: a query string can carry guest or booking ids), at most 255 bytes. */
    function rh_lx_from_page(string $referer, string $host): string
    {
        $p = parse_url($referer);
        if (!is_array($p) || (isset($p['host']) && strcasecmp((string)$p['host'], $host) !== 0)) {
            return '';
        }
        $path = (string)($p['path'] ?? '');
        if (basename($path) === 'report-problem.php') {
            return '';
        }
        return rh_lx_clip($path, 255);
    }

    // ------------------------------------------------------------------ page parts (read the licence; never break a page)

    /** The verified licence payload, or null (licensing off, no answer yet, a fault). */
    function rh_lx_payload(): ?array
    {
        try {
            if (!function_exists('rh_licence_enabled') || !rh_licence_enabled()) {
                return null;
            }
            $st = rh_licence_status();
            return is_array($st['payload'] ?? null) ? $st['payload'] : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** The role level from admin/includes/permissions.php (0 when unknown). */
    function rh_lx_role_level(string $role): int
    {
        if (!function_exists('getAllRoles')) {
            return 0;
        }
        $roles = getAllRoles();
        return (int)($roles[$role]['level'] ?? 0);
    }

    /** May the signed-in person use Report a problem now? */
    function rh_lx_can_report(string $role): bool
    {
        try {
            return rh_lx_report_allowed(rh_lx_report_problem(rh_lx_payload()), $role, rh_lx_role_level($role));
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The acceptance held here: version (0 = none), by, at. */
    function rh_lx_terms_local(?PDO $pdo): array
    {
        $out = ['version' => 0, 'by' => '', 'at' => 0];
        if (!($pdo instanceof PDO) || !function_exists('rh_licence_settings_fresh')) {
            return $out;
        }
        try {
            $s = rh_licence_settings_fresh($pdo, ['licence_terms_accepted_version', 'licence_terms_accepted_by', 'licence_terms_accepted_at']);
            $out = ['version' => max(0, (int)$s['licence_terms_accepted_version']), 'by' => (string)$s['licence_terms_accepted_by'],
                'at' => max(0, (int)$s['licence_terms_accepted_at'])];
        } catch (Throwable $e) {
            error_log('licence terms read: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Send one problem report to the panel. Never throws.
     * @return array{ok:bool,ref:int,message:string}
     */
    function rh_lx_report_send(array $report, int $timeout = 8): array
    {
        $sys = function_exists('rh_system_info') ? rh_system_info() : ['support_email' => ''];
        $fail = static function () use ($sys): array {
            return rh_lx_report_reply(0, '', 'not sent', (string)$sys['support_email']);
        };
        try {
            if (!function_exists('rh_licence_enabled') || !rh_licence_enabled()) {
                return $fail();
            }
            $cfg = rh_licence_config();
            $url = rh_lx_panel_url($cfg['url'], 'report.php');
            $domain = rh_licence_site_domain();
            if ($url === '' || $cfg['key'] === '' || $domain === '') {
                return $fail();
            }
            $body = rh_lx_report_json($cfg['tenant'], $domain, $cfg['key'], $report);
            if ($body === '') {
                return $fail();
            }
            $http = rh_licence_http_post($url, $body, $timeout);
            return rh_lx_report_reply((int)$http['code'], (string)$http['body'], (string)$http['error'], (string)$sys['support_email']);
        } catch (Throwable $e) {
            error_log('problem report: ' . get_class($e));
            return $fail();
        }
    }

    /**
     * Banners, the What's new card and (administrators) the terms prompt, inside #rh-admin-page (admin/includes/admin-header.php).
     * Hidden until the small script finds they were not closed in this browser. Prints nothing without a licence answer.
     */
    function rh_lx_render_admin_extras(string $role, string $csrfToken): void
    {
        try {
            $payload = rh_lx_payload();
            if ($payload === null) {
                return;
            }
            $h = static function ($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
            $notices = rh_lx_notices($payload, date('Y-m-d'));
            $wn = rh_lx_whats_new($payload);
            $terms = rh_lx_terms($payload);
            $termsDue = false;
            if ($role === 'admin' && $terms !== null && $terms['accepted'] === false) {
                $termsDue = rh_lx_terms_prompt_due($terms, $role, rh_lx_terms_local($GLOBALS['pdo'] ?? null)['version']);
            }
            if (!$notices && $wn === null && !$termsDue) {
                return;
            }
            echo '<div class="rh-lx" data-rh-lx>';
            foreach ($notices as $n) {
                echo '<div class="content" style="padding-bottom:0;display:none" data-rh-lx-notice="' . (int)$n['id'] . '">'
                    . '<div class="alert alert-warning" role="status" style="display:flex;gap:.6rem;align-items:flex-start">'
                    . '<i class="fas fa-info-circle" aria-hidden="true"></i><span style="flex:1">' . $h($n['message'])
                    . ($n['link'] !== '' ? ' <a href="' . $h($n['link']) . '" target="_blank" rel="noopener noreferrer">More information</a>' : '')
                    . '</span><button type="button" class="btn btn-secondary btn-sm" data-rh-lx-close aria-label="Close this notice">Close</button></div></div>';
            }
            if ($wn !== null) {
                $rel = $wn['released'] !== '' ? date('j F Y', (int)strtotime($wn['released'] . ' 12:00:00')) : '';
                echo '<div class="content" style="padding-bottom:0;display:none" data-rh-lx-whatsnew="' . $h($wn['version']) . '">'
                    . '<section class="rh-panel" aria-label="What\'s new"><div class="rh-panel__head"><h2 class="rh-panel__title">What\'s new in '
                    . $h($wn['version']) . '</h2><div class="rh-panel__actions"><button type="button" class="btn btn-secondary btn-sm" data-rh-lx-close>Close</button></div></div>'
                    . '<div class="rh-panel__body"><p style="margin:0 0 .5rem"><strong>' . $h($wn['title']) . '</strong>'
                    . ($rel !== '' ? ' <small>(' . $h($rel) . ')</small>' : '') . '</p><p style="margin:0">' . nl2br($h($wn['body'])) . '</p></div></section></div>';
            }
            if ($termsDue) {
                $biz = function_exists('getSetting') ? trim((string)getSetting('site_name')) : '';
                $biz = $biz !== '' ? $biz : 'this business';
                $pub = date('j F Y', (int)strtotime($terms['published'] . ' 12:00:00'));
                echo '<div data-rh-lx-terms="' . (int)$terms['version'] . '" role="dialog" aria-modal="true" aria-labelledby="rhLxTermsTitle"'
                    . ' style="display:none;position:fixed;inset:0;z-index:10050;background:rgba(0,0,0,.55);align-items:center;justify-content:center;padding:16px">'
                    . '<div style="background:#fff;color:#2a2723;border-radius:10px;max-width:680px;width:100%;max-height:90vh;display:flex;flex-direction:column;border:1px solid #d7dde6">'
                    . '<div style="padding:16px 20px;border-bottom:1px solid #e5e1da"><h2 id="rhLxTermsTitle" style="margin:0;font-size:1.15rem">' . $h($terms['title'])
                    . '</h2><small>Version ' . (int)$terms['version'] . ', published ' . $h($pub) . '. Please read and accept.</small></div>'
                    . '<div style="padding:16px 20px;overflow:auto;flex:1;line-height:1.55">' . nl2br($h($terms['text'])) . '</div>'
                    . '<form method="POST" action="licence.php" style="padding:14px 20px;border-top:1px solid #e5e1da;display:flex;flex-wrap:wrap;gap:10px;align-items:center">'
                    . '<input type="hidden" name="csrf_token" value="' . $h($csrfToken) . '">'
                    . '<input type="hidden" name="action" value="accept_terms">'
                    . '<input type="hidden" name="terms_version" value="' . (int)$terms['version'] . '">'
                    . '<label style="flex:1 1 100%;display:flex;gap:8px;align-items:center"><input type="checkbox" name="terms_agree" value="1" required> I accept on behalf of ' . $h($biz) . '</label>'
                    . '<button type="submit" class="btn btn-primary">Accept</button>'
                    . '<button type="button" class="btn btn-secondary" data-rh-lx-later>Later</button>'
                    . '<small style="flex:1 1 100%">Nothing stops working while these terms are not accepted. Later asks again in your next session.</small>'
                    . '</form></div></div>';
            }
            // Re-run on every in-place navigation (admin-spa.js re-executes scripts inside #rh-admin-page): it only touches
            // this block, so nothing stacks up.
            echo '<script>(function(){var root=document.querySelectorAll("[data-rh-lx]");root=root[root.length-1];if(!root)return;'
                . 'function ls(k,v){try{if(v===undefined)return localStorage.getItem(k);localStorage.setItem(k,v);}catch(e){return null;}}'
                . 'function ss(k,v){try{if(v===undefined)return sessionStorage.getItem(k);sessionStorage.setItem(k,v);}catch(e){return null;}}'
                . 'root.querySelectorAll("[data-rh-lx-notice]").forEach(function(el){var id=el.getAttribute("data-rh-lx-notice");'
                . 'if(ls("rh_notice_closed_"+id)!=="1"){el.style.display="";}el.querySelector("[data-rh-lx-close]").addEventListener("click",function(){ls("rh_notice_closed_"+id,"1");el.style.display="none";});});'
                . 'var wn=root.querySelector("[data-rh-lx-whatsnew]");if(wn){var v=wn.getAttribute("data-rh-lx-whatsnew");if(ls("rh_whatsnew_seen")!==v){wn.style.display="";}'
                . 'wn.querySelector("[data-rh-lx-close]").addEventListener("click",function(){ls("rh_whatsnew_seen",v);wn.style.display="none";});}'
                . 'var t=root.querySelector("[data-rh-lx-terms]");if(t){var tv=t.getAttribute("data-rh-lx-terms");if(ss("rh_terms_later")!==tv){t.style.display="flex";}'
                . 't.querySelector("[data-rh-lx-later]").addEventListener("click",function(){ss("rh_terms_later",tv);t.style.display="none";});}'
                . '})();</script>';
            echo '</div>';
        } catch (Throwable $e) {
            error_log('licence extras: ' . $e->getMessage());
        }
    }
}
