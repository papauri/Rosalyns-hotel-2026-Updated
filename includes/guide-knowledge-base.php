<?php

/**
 * includes/guide-knowledge-base.php
 *
 * Turns the staff guides (docs/guides/*.html, plus the static part of the PHP guides and the
 * curated faq.html) into one searchable knowledge base. Nothing is maintained by hand: every
 * guide heading, sub-heading, "Problems and fixes" row and FAQ question becomes an entry, so
 * the search stays in step with the guides as they are edited.
 *
 * Used by:
 *   - docs/guides/assets/kb-index.php  (JSON index for the guide pages' search box and FAQ page)
 *   - admin/api/global-search.php      ("Help & guides" results in the admin Ctrl+K search)
 *
 * Entry types:
 *   section  a guide section (h2) or sub-section (h3); h3 entries carry `heading` for landing
 *   problem  one row of a "Problems and fixes" table: what you see / why / what to do
 *   faq      one curated question from faq.html
 *
 * The parsed index is cached in cache/ keyed on the guide files' sizes and modified times.
 */

declare(strict_types=1);

const RH_KB_VERSION = 4;

/** Guide files that make up the knowledge base, in reading order. */
function rh_kb_guide_files(): array
{
    $dir = rh_kb_dir();
    $files = [];
    foreach (scandir($dir) ?: [] as $name) {
        if (preg_match('/^\d\d-[\w.-]+\.(html|php)$/', $name) && is_file($dir . '/' . $name)) {
            $files[] = $name;
        }
    }
    sort($files, SORT_NATURAL);
    if (is_file($dir . '/faq.html')) {
        $files[] = 'faq.html';
    }
    return $files;
}

function rh_kb_dir(): string
{
    return dirname(__DIR__) . '/docs/guides';
}

/** Lower-case, unify spellings staff use interchangeably, and reduce to words. */
function rh_kb_normalize(string $s): string
{
    $s = mb_strtolower(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
    $s = strtr($s, ['’' => "'", '‘' => "'"]);
    // "check a guest in" -> "checkin a guest", so it matches "check-in"
    $s = preg_replace('/\bcheck((?:\s+(?:a|an|the|your|this|that|guests?|members?|him|her|them|someone|people))+)\s+(in|out)\b/u', 'check$2$1', $s) ?? $s;
    $s = preg_replace('/\b(check)[\s-]?(in|out)s?\b/u', '$1$2', $s) ?? $s; // one word: "in" is filler, "checkin" is not
    $s = preg_replace('/\b(log|sign)[\s-]?(in|on)\b/u', 'signin', $s) ?? $s;
    $s = preg_replace('/\b(log|sign)[\s-]?(out|off)\b/u', 'signout', $s) ?? $s;
    $s = preg_replace('/\b(e-?mail)s?\b/u', 'email', $s) ?? $s;
    $s = preg_replace('/\bset-?up\b/u', 'set up', $s) ?? $s;
    $s = preg_replace('/\bwalk[\s-]in(s?)\b/u', 'walkin$1', $s) ?? $s;
    $s = preg_replace('/\bno[\s-]shows?\b/u', 'noshow', $s) ?? $s;
    $s = preg_replace('/\bz[\s-]?reports?\b/u', 'zreport', $s) ?? $s;
    $s = preg_replace('/\benquir(y|ies)\b/u', 'inquir$1', $s) ?? $s;   // enquiry = inquiry (the admin says "Inquiries")
    $s = preg_replace('/\bfavou?rites?\b/u', 'favorite', $s) ?? $s;   // favourite = favorite
    $s = preg_replace('/\bstock[\s-]?takes?\b|\bstocktaking\b/u', 'stock count', $s) ?? $s;
    $s = preg_replace('/\btime[\s-]?zones?\b/u', 'timezone', $s) ?? $s;
    $s = preg_replace('/\bwork(?:s|ed|ing)? out\b/u', ' ', $s) ?? $s;   // "how do I work out what to reorder"
    $s = preg_replace('/\band\b/u', ' ', $s) ?? $s;                   // "Orders & Tabs" = "orders and tabs"
    $s = preg_replace("/[^\p{L}\p{N}]+/u", ' ', $s) ?? $s;
    return ' ' . trim(preg_replace('/\s+/u', ' ', $s) ?? $s) . ' ';
}

/** Words staff use for the same thing. Any word in a group also finds the others. */
function rh_kb_synonym_groups(): array
{
    return [
        ['signin', 'login', 'logon'], ['signout', 'logout'], ['password', 'pwd', 'passcode'],
        ['pos', 'till', 'cashier', 'register'], ['folio', 'bill', 'charges'], ['vat', 'tax'],
        ['booking', 'reservation', 'reservations', 'bookings', 'rsvp', 'rsvps'], ['guest', 'customer', 'client', 'visitor'],
        ['housekeeping', 'cleaning', 'clean', 'dirty', 'housekeeper', 'cleaner', 'turnover'],
        ['maintenance', 'repair', 'broken', 'fault', 'faulty'],
        ['printer', 'printers', 'printing', 'print', 'thermal', 'docket', 'dockets', 'reprint', 'reprints'],
        ['add printer', 'set up printer', 'setup printer', 'choose printer', 'default printer', 'print dialog', 'print window', 'silent print', 'silent printing', 'kiosk printing', 'cloud printer'], // Printers section (01 POS till): #printers
        ['kds', 'kitchen', 'chef', 'cook'],['bds', 'bar', 'drinks', 'bartender'], ['cds', 'coffee', 'barista'],
        ['staff', 'user', 'users', 'employee', 'employees', 'worker'],
        ['permission', 'permissions', 'access', 'rights', 'allow', 'privilege'],
        ['module', 'modules', 'feature', 'features'],
        ['refund', 'reimburse', 'reimbursement', 'repay'],
        ['quotation', 'quote', 'estimate', 'proforma'],
        ['deal', 'promo', 'promotion', 'coupon', 'offer'],
        ['ingredient', 'stock', 'inventory'], ['supplier', 'vendor'],
        ['assistant', 'chatbot', 'bot', 'copilot'], ['digest', 'roundup', 'newsletter'], ['alert', 'alerts', 'nudge', 'nudges'], // the staff Assistant
        ['approve', 'approver', 'approvers', 'approval', 'approved', 'authorise', 'authorize', 'signoff'],
        ['theft', 'steal', 'stealing', 'stole', 'stolen', 'thief', 'pilferage', 'pilfer', 'shrinkage', 'shortage', 'shortages', 'variance', 'loss', 'losses'],
        ['wastage', 'waste', 'spoil', 'spoilage', 'spoiled', 'expired'],
        ['licence', 'license', 'licences', 'licenses', 'licensing', 'subscription', 'subscriptions'],
        ['overdue', 'arrears', 'late payment'], ['read only', 'readonly', 'read-only'],
        ['locked', 'suspended', 'suspend', 'suspension'],
        ['orphan', 'orphans', 'gap', 'gaps'], // "orphan nights" = short gaps between stays (Bookings Decisions)
        ['sure', 'confidence', 'likelihood', 'likely'], // Decisions cards: "How sure" (old name: Likelihood)
        ['takings', 'revenue', 'sales', 'income', 'earnings'],
        ['price', 'rate', 'tariff', 'cost', 'pricing'],
        ['cancel', 'cancellation', 'cancelled'], ['delete', 'remove', 'erase'],
        ['edit', 'change', 'modify', 'update', 'amend'],
        ['print', 'printer', 'reprint'], ['offline', 'internet', 'connection', 'network', 'wifi'],
        ['email', 'mail'], ['backup', 'backups', 'restore'], ['member', 'membership', 'members'],
        ['conference', 'meeting', 'boardroom'], ['event', 'events', 'function', 'wedding', 'party'],
        ['checkin', 'arrival', 'arrive', 'arriving', 'arrivals'], ['checkout', 'departure', 'depart', 'leaving', 'departures'],
        ['photo', 'image', 'picture', 'gallery', 'media', 'video'], ['website', 'site', 'web'],
        ['invoice', 'invoices'], ['receipt', 'receipts'], ['payment', 'pay', 'paid', 'deposit'],
        ['bulk', 'select all', 'selected', 'many at once'], ['settle', 'settlement', 'close the bill', 'take payment'],
        ['discount', 'reduction'], ['debt', 'owe', 'owes', 'owed', 'owing', 'outstanding', 'balance'],
        ['report', 'reports', 'summary', 'analytics'], ['role', 'roles', 'position', 'job'],
        ['create', 'make', 'new', 'add'], ['ticket', 'tickets', 'order', 'orders'],
        ['86', 'unavailable'], ['offline', 'online'], ['assign', 'allocate'],
        ['join', 'joined', 'merge', 'combine', 'adjoining', 'connecting'],
        ['joined', 'combination', 'combinations', 'combined', 'pair', 'pairs', 'pairing', 'family', 'linked'],
        ['dish', 'dishes', 'meal', 'item', 'items', 'product', 'products'],
        ['reorder', 'restock', 'replenish', 'buy', 'buying', 'purchase', 'purchasing'],
        ['available', 'availability', 'vacant', 'free', 'empty'],
        ['register', 'enrol', 'enroll', 'signup'],
        ['favorite', 'favorites', 'pin', 'star', 'starred', 'bookmark'],
        ['overpay', 'overpaid', 'overpayment', 'overpaying'], ['lifecycle', 'timeline'], ['expire', 'expires', 'expiry', 'expiring', 'expiration'],
        ['chat', 'chats', 'message', 'messages', 'messaging', 'conversation', 'inbox', 'reply', 'replies', 'note', 'notes'],
        ['overview', 'desk', 'frontdesk'], // sidebar group "Overview" = the Front Desk group when bookings and housekeeping are off
        ['settings', 'setting', 'configure', 'configuration', 'setup', 'business'], // "Business Settings" = Hotel Settings when bookings are off
        ['station', 'stations'], // "Till Stations" section of Module Settings (KDS, BDS, CDS, Room Service)
        ['ask', 'asks'], // 4-letter words are not stemmed: "asks" must also find the guides' "they ask for your password"
    ];
}

/** Everyday phrases rewritten to the words the guides use (query side only). */
function rh_kb_expand_phrases(string $q): string
{
    $map = [
        '/\b(sold out|out of stock|run out|ran out|finished)\b/i' => ' unavailable 86 ',
        '/\bmoney back\b/i' => ' refund ',
        '/^\s*overview\s*\??$/i' => ' menu headings business type front desk sidebar ', // a bare "Overview" is the sidebar name (Module Settings note), not the Stock Overview
        '/\b(stock|ingredients?|inventory)\s+(is |are |has |have )?(going )?(missing|gone|disappear\w*)\b|\b(missing|disappearing)\s+(stock|ingredients?|inventory)\b/i' => ' theft shrinkage ',
        '/\b(no internet|internet (is )?(down|off|gone|dropped|not working)|connection (lost|down|dropped)|wi-?fi (is )?down)\b/i' => ' offline ',
        '/\bwalk[\s-]?ins?\b/i' => ' walkin create booking ',
        '/\b(sign(ed)? me out|kicked out|logged out)\b/i' => ' signed out ',
        '/\b(room number|physical room)\b/i' => ' assign room ',
        '/\b(not working|doesn\'?t work|won\'?t work|broken|error)\b/i' => ' problem ',
        '/\b(expir\w+|best before|use by)\b/i' => ' batch batches tracker ',
        '/\b(totals?|figures?|numbers?)\b.{0,25}\b(match|agree|add up|differ\w*|wrong)\b|\bmismatch\b/i' => ' drift report ',
        '/\bwho (did|changed|deleted|edited|made|created|approved)\b|\baudit\b|\bactivity (log|history)\b/i' => ' system logs ',
        '/\bstaff activity\b|\buser activity\b|\bwho did what\b|\baudit trail\b|\bactivity log\b|\bwhat did\b.{1,30}\bdo\b/i' => ' system logs staff activity who did what ',
        '/\bcompany (pays|account)\b|\bpay(s|ing)? later\b|\bon account\b|\blpo\b|\border number\b/i' => ' company accounts who pays put bookings on a company account company statement ', // company pays later (Who pays panel, Company Accounts)
        '/\b(add|take off|remove|shorten|extend)\b.{0,20}\bnights?\b|\bnights?\b.{0,20}\b(add|take off|remove)\b/i' => ' add or take off nights extend stay in-house ', // nights stepper on the Bookings list (07)
        '/\bemails? (sent|log|history)\b|\bwho was emailed\b|\bwas (the )?guest emailed\b/i' => ' emails sent system logs ', // Emails sent log (19, 99)
        '/\bhow many (people|visitors)\b|\b(website|site) (traffic|visits|visitors)\b|\bvisited the (website|site)\b/i' => ' visitor analytics ',
        '/\bjoin(ing)?\s+(the\s+)?gym\b|\bgym\s+sign[\s-]?up\b/i' => ' enrol member gym ',
        '/\b(home screen|install (the )?app|add to home)\b/i' => ' install admin app ',
        '/\bblock\w*\s+(a\s+)?(room|dates?)\b|\b(close dates|stop selling|stop sales)\b/i' => ' blocked dates individual rooms ',
        '/\b(clear|wipe|empty|erase|reset|delete all|remove all)\b.{0,20}\bstock\b|\bstock\b.{0,20}\b(clear|wipe|empty|erase|reset|start again|start over)\b|\bundo (a |the )?clear\b/i' => ' clear stock data start again undo backup ', // Clear Stock Data page (08 Stock guide, 99 Backups)
        '/\bwrong time|time is wrong|time ?zone\b/i' => ' time zone ',
        '/\b(ai|chat ?gpt|chat ?bot)\b/i' => ' assistant ',
        '/\b(lost|turned away|missed) (demand|bookings?|guests?)\b/i' => ' assistant searches found no room demand rate suggestions ',
        '/\b(food|meal|order)\b.{0,30}\b(kept|keep|eaten|already started)\b|\b(kept|keep|eaten)\b.{0,20}\b(food|meal)\b/i' => ' room service started stays on the bill ',
    ];
    foreach ($map as $re => $add) {
        if (preg_match($re, $q)) {
            $q .= $add;
        }
    }
    return $q;
}

/**
 * Words of a search query with filler removed and a light stem applied.
 * Each term: ['stem' => stem, 'alts' => [synonym stems and a spelling correction]].
 */
function rh_kb_query_terms(string $q, ?array $vocab = null, array &$corrected = []): array
{
    static $stop = ['a', 'an', 'the', 'to', 'do', 'i', 'how', 'what', 'is', 'are', 'can', 'my', 'of', 'for', 'in', 'on',
        'and', 'or', 'does', 'why', 'when', 'where', 'it', 'me', 'you', 'with', 'be', 'we', 'our', 'this', 'that', 'at',
        'from', 'there', 'should', 'need', 'want', 'which', 'who', 'please', 'help', 'get', 'go', 'find', 'see', 'its', 'am', 'was', 'has', 'have', 'did',
        // words that say what kind of answer is wanted (see $want in rh_kb_search), not what it is about
        'cannot', 'cant', 't', 'not', 'dont', 'doesnt', 'isnt', 'wont', 'missing', 'hidden', 'appear', 'appears', 'show', 'shows', 'showing', 'locate', 'where', 'page', 'screen', 'down'];
    static $syn = null;
    if ($syn === null) {
        $syn = [];
        foreach (rh_kb_synonym_groups() as $group) {
            foreach ($group as $w) {
                foreach ($group as $other) {
                    if ($other !== $w) {
                        $syn[$w][] = rh_kb_stem($other);
                    }
                }
            }
        }
    }
    $split = static function (string $s): array {
        return array_values(array_unique(array_filter(explode(' ', trim(rh_kb_normalize($s))), 'strlen')));
    };
    $words = $split($q);
    // Words added by rh_kb_expand_phrases() only raise a result; they are never required.
    $extra = array_diff($split(rh_kb_expand_phrases($q)), $words);
    $kept = array_values(array_filter($words, static function ($w) use ($stop) {
        return !in_array($w, $stop, true);
    }));
    if (!$kept) {
        // Only filler: drop just the question openers, so "how do I see who did what" still asks for who/did/what.
        $kept = array_values(array_filter($words, static function ($w) {
            return !in_array($w, ['how', 'do', 'i', 'can', 'does', 'is', 'are', 'a', 'an', 'the', 'to', 'my', 'we', 'our', 'you', 'it'], true);
        })) ?: $words;
    }
    $optional = array_flip(array_diff($extra, $stop));
    $terms = [];
    foreach (array_map('strval', array_merge($kept, array_keys($optional))) as $w) { // "86" must stay a string
        $stem = rh_kb_stem($w);
        $alts = $syn[$w] ?? ($syn[$stem] ?? []);
        if ($vocab !== null && mb_strlen($w) >= 4 && !preg_match('/\d/', $w)) {
            foreach (rh_kb_correct($stem, $vocab) as $fix) {
                $alts[] = $fix;
                $corrected[$w][] = $fix;
                foreach ($syn[$fix] ?? [] as $s) {
                    $alts[] = $s;
                }
            }
        }
        $alts = array_values(array_unique(array_diff($alts, [$stem])));
        $terms[] = ['stem' => $stem, 'alts' => $alts, 'optional' => isset($optional[$w])];
    }
    return array_slice($terms, 0, 12);
}

/**
 * Closest words in the knowledge base for a misspelt word ("recieve" -> "receive").
 * Empty when the word is already known (some indexed word starts with it) or nothing is close.
 * Every candidate at the best distance is returned (at most 3), and the ranking decides.
 */
function rh_kb_correct(string $stem, array $vocab): array
{
    $len = strlen($stem);
    foreach ($vocab as $v) {
        if (strncmp($v, $stem, $len) === 0) {
            return [];
        }
    }
    $max = $len >= 7 ? 2 : 1;
    $best = [];
    $bestD = $max + 1;
    foreach ($vocab as $v) {
        if (abs(strlen($v) - $len) > $max) {
            continue;
        }
        $d = rh_kb_distance($stem, $v);
        if ($d < $bestD) {
            $bestD = $d;
            $best = [$v];
        } elseif ($d === $bestD) {
            $best[] = $v;
        }
    }
    return array_slice($best, 0, 3);
}

/** Edit distance where swapping two neighbouring letters ("ie" / "ei") counts as one mistake. */
function rh_kb_distance(string $a, string $b): int
{
    $la = strlen($a);
    $lb = strlen($b);
    $d = [];
    for ($i = 0; $i <= $la; $i++) {
        $d[$i][0] = $i;
    }
    for ($j = 0; $j <= $lb; $j++) {
        $d[0][$j] = $j;
    }
    for ($i = 1; $i <= $la; $i++) {
        for ($j = 1; $j <= $lb; $j++) {
            $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
            $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
            if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
            }
        }
    }
    return $d[$la][$lb];
}

function rh_kb_stem(string $w): string
{
    if (mb_strlen($w) <= 4) {
        return $w;
    }
    $s = preg_replace('/(ies)$/u', 'y', $w) ?? $w;
    if ($s === $w) {
        // "batches" -> "batch", "taxes" -> "tax", but "recipes" -> "recipe" (not "recip")
        $s = preg_replace('/((?:ss|x|z|ch|sh)es|ing|ed|(?<!s)s)$/u', '', $w) ?? $w;
        if ($s !== $w && preg_match('/(ss|x|z|ch|sh)es$/u', $w)) {
            $s = substr($w, 0, -2);
        }
    }
    return mb_strlen($s) >= 3 ? $s : $w;
}

/** Number of word-start matches of a stem in a normalized haystack (capped). */
function rh_kb_hits(string $hay, string $stem): int
{
    if ($stem === '') {
        return 0;
    }
    // Short words match whole words only ("tab" must not find "table", "vat" not "private").
    return min(5, substr_count($hay, ' ' . $stem . (mb_strlen($stem) <= 3 ? ' ' : '')));
}

// ---------------------------------------------------------------------------------------------
// Building the index
// ---------------------------------------------------------------------------------------------

/** The whole knowledge base: ['v' => signature, 'guides' => [...], 'entries' => [...]]. */
function rh_kb_index(): array
{
    static $memo = null;
    if ($memo !== null) {
        return $memo;
    }
    $dir = rh_kb_dir();
    $files = rh_kb_guide_files();
    require_once __DIR__ . '/guide-system-knowledge.php';
    $sigParts = [RH_KB_VERSION, (int)@filemtime(__FILE__)]; // a parser change rebuilds the cache too
    foreach ($files as $f) {
        $sigParts[] = $f . ':' . (int)@filesize($dir . '/' . $f) . ':' . (int)@filemtime($dir . '/' . $f);
    }
    foreach (rh_kb_sys_sources() as $f) { // the menu, permissions and modules the system knowledge reads
        $sigParts[] = basename($f) . ':' . (int)@filesize($f) . ':' . (int)@filemtime($f);
    }
    $sig = substr(md5(implode('|', $sigParts)), 0, 12);

    $cacheDir = dirname(__DIR__) . '/cache';
    $cacheFile = $cacheDir . '/guide-kb-index.json';
    if (is_file($cacheFile)) {
        $cached = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($cached) && ($cached['v'] ?? '') === $sig) {
            return $memo = $cached;
        }
    }

    $guides = [];
    $entries = [];
    foreach ($files as $file) {
        $parsed = rh_kb_parse_file($dir . '/' . $file, $file);
        if ($parsed === null) {
            continue;
        }
        $guides[] = $parsed['guide'];
        foreach ($parsed['entries'] as $e) {
            $e['id'] = count($entries);
            $entries[] = $e;
        }
    }
    try {
        foreach (rh_kb_sys_entries() as $e) {
            $e['id'] = count($entries);
            $entries[] = $e;
        }
        $guides[] = ['file' => 'system-map.php', 'title' => 'System map', 'intro' => 'Every menu page, permission, role and module, read from the system itself.', 'who' => 'Everyone'];
    } catch (Throwable $e) {
        error_log('guide kb: system knowledge unavailable: ' . $e->getMessage());
    }

    // Every indexed word of 4+ letters, for spelling correction.
    $vocab = [];
    foreach ($entries as $e) {
        foreach (explode(' ', rh_kb_normalize($e['title'] . ' ' . $e['text'])) as $w) {
            if (strlen($w) >= 4 && !ctype_digit($w)) {
                $vocab[rh_kb_stem($w)] = true;
            }
        }
    }
    $memo = ['v' => $sig, 'guides' => $guides, 'entries' => $entries, 'vocab' => array_keys($vocab)];

    if (is_dir($cacheDir) && is_writable($cacheDir)) {
        $tmp = $cacheFile . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($memo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false) {
            @rename($tmp, $cacheFile);
        }
    }
    return $memo;
}

/** The data-module requirement on an element ("a" or "a|b" = any of), or '' when untagged. */
function rh_kb_mod_attr(?DOMNode $n): string
{
    if (!($n instanceof DOMElement)) {
        return '';
    }
    $v = strtolower(trim($n->getAttribute('data-module')));
    return preg_match('/^[a-z_:|]+$/', $v) ? $v : '';
}

function rh_kb_text(?DOMNode $n): string
{
    if ($n === null) {
        return '';
    }
    return trim(preg_replace('/\s+/u', ' ', $n->textContent) ?? '');
}

/** Parse one guide file into its guide record and entries. Null when unreadable. */
function rh_kb_parse_file(string $path, string $file): ?array
{
    $html = @file_get_contents($path);
    if ($html === false || $html === '') {
        return null;
    }
    // PHP guides: index only their static HTML (their PHP output depends on live settings).
    $html = preg_replace('/<\?(php|=).*?(\?>|$)/s', ' ', $html) ?? $html;

    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $xp = new DOMXPath($doc);

    $h1 = $xp->query('//h1')->item(0);
    $title = rh_kb_text($h1);
    if ($title === '') {
        $title = preg_replace('/\s+[—-]\s+.*$/u', '', rh_kb_text($xp->query('//title')->item(0))) ?? $file;
    }
    $intro = '';
    for ($n = $h1 ? $h1->nextSibling : null; $n; $n = $n->nextSibling) {
        if ($n instanceof DOMElement && $n->tagName === 'p') {
            $intro = rh_kb_text($n);
            break;
        }
    }
    $who = '';
    foreach ($xp->query('//div[contains(@class,"facts")]//dt') as $dt) {
        if (stripos(rh_kb_text($dt), 'who uses') === 0 && $dt->nextSibling) {
            $dd = $dt->nextSibling;
            while ($dd && !($dd instanceof DOMElement)) {
                $dd = $dd->nextSibling;
            }
            $who = rh_kb_text($dd);
        }
    }

    $guide = ['file' => $file, 'title' => $title, 'intro' => mb_substr($intro, 0, 300), 'who' => $who];
    $entries = [];

    if ($file === 'faq.html') {
        foreach ($xp->query('//details[@id]') as $d) {
            /** @var DOMElement $d */
            $summary = $xp->query('./summary', $d)->item(0);
            $q = rh_kb_text($summary);
            if ($summary) {
                $d->removeChild($summary);
            }
            $groupEl = $xp->query('preceding::h2[1]', $d)->item(0);
            $fmods = array_values(array_filter([rh_kb_mod_attr($groupEl), rh_kb_mod_attr($d)]));
            $entries[] = [
                'type' => 'faq', 'file' => $file, 'guide' => $title, 'anchor' => $d->getAttribute('id'),
                'title' => $q, 'group' => rh_kb_text($groupEl), 'text' => rh_kb_text($d),
            ] + ($fmods ? ['mods' => $fmods] : []);
        }
        return ['guide' => $guide, 'entries' => $entries];
    }

    $wrap = $xp->query('//div[contains(concat(" ",normalize-space(@class)," ")," wrap ")]')->item(0)
        ?: $xp->query('//body')->item(0);
    if (!$wrap) {
        return ['guide' => $guide, 'entries' => $entries];
    }

    // The guide itself, so a search for its subject finds the guide's front page.
    // Its facts box (who uses it, where to find it, permission, module) says which pages it covers.
    $facts = rh_kb_text($xp->query('//div[contains(@class,"facts")]')->item(0));
    $entries[] = ['type' => 'section', 'file' => $file, 'guide' => $title, 'anchor' => '', 'title' => $title,
        'text' => trim($intro . ' ' . ($facts !== '' ? $facts : $who))];

    $h2 = null;          // current section entry
    $h3 = null;          // current sub-section entry
    $flush = static function (?array &$e) use (&$entries) {
        if ($e !== null) {
            $bullets = $e['bullets'] ?? [];
            unset($e['bullets']);
            $e['text'] = trim(preg_replace('/\s+/u', ' ', $e['text']) ?? '');
            if ($e['text'] !== '' || ($e['steps'] ?? [])) {
                $entries[] = $e;
            }
            if (mb_strlen($e['text']) > 4000) {
                foreach ($bullets as $b) {
                    // 'bullet': for the search only. 'in': titles of the entries (same file and anchor) whose text
                    // already holds this text, so a section read shows it once (rh_kb_holds)
                    $entries[] = ['type' => 'section', 'file' => $e['file'], 'guide' => $e['guide'], 'anchor' => $e['anchor'],
                        'parent' => $e['parent'] ?? $e['title'], 'heading' => $b['lead'], 'title' => $b['lead'], 'text' => $b['text'],
                        'bullet' => true, 'in' => array_merge([$e['title']], $e['in'] ?? [])]
                        + ($b['mods'] ? ['mods' => $b['mods']] : []);
                }
            }
        }
        $e = null;
    };

    foreach ($wrap->childNodes as $n) {
        if (!($n instanceof DOMElement)) {
            continue;
        }
        $tag = strtolower($n->tagName);
        if ($tag === 'h2') {
            $flush($h3);
            $flush($h2);
            $id = $n->getAttribute('id');
            if ($id === '' || $id === 'related') {
                continue;
            }
            $h2 = ['type' => 'section', 'file' => $file, 'guide' => $title, 'anchor' => $id, 'title' => rh_kb_text($n), 'text' => ''];
            if (rh_kb_mod_attr($n) !== '') {
                $h2['mods'] = [rh_kb_mod_attr($n)];
            }
            continue;
        }
        if ($h2 === null || in_array($tag, ['nav', 'footer', 'script', 'style'], true)) {
            continue;
        }
        if ($tag === 'h3') {
            $flush($h3);
            $h3 = ['type' => 'section', 'file' => $file, 'guide' => $title, 'anchor' => $h2['anchor'],
                'parent' => $h2['title'], 'heading' => rh_kb_text($n), 'title' => rh_kb_text($n), 'text' => ''];
            if ($h2['mods'] ?? []) {
                $h3['mods'] = $h2['mods'];
            }
            if (rh_kb_mod_attr($n) !== '') {
                $h3['mods'][] = rh_kb_mod_attr($n); // its text stays out of the parent section's entry
            } else {
                $h2['text'] .= ' ' . $h3['title'] . '.';
                $h3['in'] = [$h2['title']]; // its text is also in the parent section's entry
            }
            continue;
        }

        // "Problems and fixes" tables: one entry per row.
        if ($tag === 'table' && $h2['anchor'] === 'problems') {
            foreach ($xp->query('.//tbody/tr', $n) as $tr) {
                $cells = $xp->query('./td', $tr);
                if ($cells->length < 2) {
                    continue;
                }
                // Several messages in one cell are quoted: "A." / "B." or "A." or "B." -> A. / B.
                $see = rh_kb_text($cells->item(0));
                $see = preg_replace('/["“”]\s*(\/|or)\s*["“”]/u', ' $1 ', $see) ?? $see;
                $why = $cells->length >= 3 ? rh_kb_text($cells->item(1)) : '';
                $fix = rh_kb_text($cells->item($cells->length - 1));
                $rowMod = rh_kb_mod_attr($tr);
                $rowMods = array_merge($h2['mods'] ?? [], $rowMod !== '' ? [$rowMod] : []);
                $entries[] = ['type' => 'problem', 'file' => $file, 'guide' => $title, 'anchor' => 'problems',
                    'title' => preg_replace('/^[\s"“”]+|[\s"“”]+$/u', '', $see) ?? $see, 'why' => $why, 'fix' => $fix, 'text' => $why . ' ' . $fix]
                    + ($rowMods ? ['mods' => $rowMods] : []);
                if ($rowMod === '') {
                    $h2['text'] .= ' ' . $see . '.';
                }
            }
            continue;
        }

        $target = $h3 !== null ? 'h3' : 'h2';
        $text = rh_kb_text($n);
        $ctxMods = $h3 !== null ? ($h3['mods'] ?? []) : ($h2['mods'] ?? []);
        if ($tag === 'table' && $xp->query('.//tr[@data-module]', $n)->length) {
            // Rows tagged for a module become their own entries, so they vanish with the module.
            $kept = [];
            foreach ($xp->query('.//tr', $n) as $tr) {
                if (rh_kb_mod_attr($tr) === '') {
                    $kept[] = rh_kb_text($tr);
                    continue;
                }
                $cell = $xp->query('./td|./th', $tr)->item(0);
                $entries[] = ['type' => 'section', 'file' => $file, 'guide' => $title, 'anchor' => $h2['anchor'],
                    'parent' => $h2['title'], 'title' => rh_kb_text($cell), 'text' => rh_kb_text($tr),
                    'mods' => array_merge($ctxMods, [rh_kb_mod_attr($tr)])];
            }
            $text = implode(' ', $kept);
        }
        if ($tag === 'ul') {
            // Bullets that start with a bold label (long sections only, see $flush): each becomes its own entry,
            // so a long list is searched point by point, not as one big block.
            foreach ($xp->query('./li', $n) as $li) {
                $lead = $xp->query('./strong|./b', $li)->item(0);
                $leadText = trim(rh_kb_text($lead), " \t.:;");
                $liText = rh_kb_text($li);
                if ($lead && mb_strlen($leadText) >= 3 && mb_strlen($leadText) <= 80 && mb_strlen($liText) >= 120
                    && stripos($liText, rh_kb_text($lead)) === 0) {
                    $liMod = rh_kb_mod_attr($li);
                    $bullet = ['lead' => $leadText, 'text' => $liText, 'mods' => array_merge($ctxMods, $liMod !== '' ? [$liMod] : [])];
                    if ($h3 !== null) {
                        $h3['bullets'][] = $bullet;
                    } else {
                        $h2['bullets'][] = $bullet;
                    }
                }
            }
        }
        $h3Own = $h3 !== null && ($h3['mods'] ?? []) !== ($h2['mods'] ?? []); // tagged sub-section: stays out of its parent's text
        if ($target === 'h3') {
            $h3['text'] .= ' ' . $text;
            if (!$h3Own) {
                $h2['text'] .= ' ' . $text;
            }
            if ($tag === 'ol' && empty($h3['steps'])) {
                $h3['steps'] = rh_kb_list_items($xp, $n);
            }
        } else {
            $h2['text'] .= ' ' . $text;
            if ($tag === 'ol' && empty($h2['steps'])) {
                $h2['steps'] = rh_kb_list_items($xp, $n);
            }
        }
    }
    $flush($h3);
    $flush($h2);

    // A long section is split into parts of about 4000 characters (at a sentence end), each its own entry
    // with the same title and link, so nothing past the first part drops out of the search.
    $split = [];
    foreach ($entries as $e) {
        $text = (string)$e['text'];
        $part = 0;
        while (mb_strlen($text) > 4000) {
            $cut = mb_strrpos(mb_substr($text, 0, 4000), '. ');
            $cut = ($cut !== false && $cut > 2000) ? $cut + 1 : 4000;
            $piece = $e;
            $piece['text'] = trim(mb_substr($text, 0, $cut));
            $piece['part'] = $part;
            if ($part > 0) {
                unset($piece['steps']); // the steps stay on the first part
            }
            $split[] = $piece;
            $text = trim(mb_substr($text, $cut));
            $part++;
        }
        $e['text'] = $text;
        if ($part > 0) {
            unset($e['steps']);
            $e['part'] = $part;
        }
        $split[] = $e;
    }
    $entries = $split;

    return ['guide' => $guide, 'entries' => $entries];
}

/**
 * True when entry $c's text already holds entry $e's text: a sub-section inside its section, or a bullet inside
 * the section it came from (see 'in' in rh_kb_parse_file). Any part of a split section stands for the whole section
 * (a bullet can run across two parts), so a section shown by one part never shows its bullet again.
 */
function rh_kb_holds(array $c, array $e): bool
{
    return ($c['file'] ?? '') === ($e['file'] ?? '') && ($c['anchor'] ?? '') === ($e['anchor'] ?? '')
        && in_array((string)($c['title'] ?? ''), (array)($e['in'] ?? []), true);
}

function rh_kb_list_items(DOMXPath $xp, DOMElement $ol): array
{
    $out = [];
    foreach ($xp->query('./li', $ol) as $li) {
        $out[] = rh_kb_text($li);
        if (count($out) >= 8) {
            break;
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------
// Which guides this business should see (follows the Business Preset / Modules)
// ---------------------------------------------------------------------------------------------

/**
 * The one source of truth: guide file => what it needs.
 *   'label' what the banner calls it ("This guide is for <label>")
 *   'all'   every one of these must be on
 *   'any'   at least one of these must be on
 * Keys are enabled_modules keys, plus 'flag:events' and 'flag:restaurant' (the site_settings
 * flags events_system_enabled / restaurant_system_enabled). Guides not listed are always shown.
 */
function rh_kb_guide_requirements(): array
{
    return [
        // 'main' = the module the guide is about (a query that names it prefers this guide; see rh_kb_module_words)
        '01-pos-till.html'                => ['label' => 'Point of Sale',                 'all' => ['pos'], 'main' => 'pos'],
        '02-kds-kitchen.html'             => ['label' => 'the Kitchen Display (KDS)',     'all' => ['pos', 'station_kds'], 'main' => 'station_kds'],
        '03-bds-bar.html'                 => ['label' => 'the Bar Display (BDS)',         'all' => ['pos', 'station_bds'], 'main' => 'station_bds'],
        '04-cds-coffee.html'              => ['label' => 'the Coffee Bar Display (CDS)',  'all' => ['pos', 'station_cds'], 'main' => 'station_cds'],
        '05-room-service.html'            => ['label' => 'Room Service',                  'all' => ['pos', 'station_room_service', 'bookings'], 'main' => 'station_room_service'],
        '06-housekeeping.html'            => ['label' => 'Housekeeping',                  'all' => ['housekeeping'], 'main' => 'housekeeping'],
        '07-reception-bookings.html'      => ['label' => 'Bookings & Reservations',       'all' => ['bookings'], 'main' => 'bookings'],
        '08-stock-orders.html'            => ['label' => 'Stock & Inventory',             'all' => ['stock'], 'main' => 'stock'],
        '20-stock-loss-prevention.html'   => ['label' => 'Stock & Inventory',             'all' => ['stock'], 'main' => 'stock'],
        '09-packages-rates.html'          => ['label' => 'Bookings & Reservations',       'all' => ['bookings'], 'main' => 'bookings'],
        '10-conference-events.html'       => ['label' => 'Conference & Events',           'any' => ['conference', 'flag:events'], 'main' => 'conference'],
        '11-social-facebook-sharing.html' => ['label' => 'Website',                      'all' => ['website_cms'], 'main' => 'website_cms'],
        '17-gym-management.html'          => ['label' => 'Gym & Fitness',                 'all' => ['gym'], 'main' => 'gym'],
        '23-import.html'                  => ['label' => 'Data Import',                   'all' => ['stock', 'flag:data_import']],
    ];
}

/**
 * Module state: ['modules' => [key => bool], 'events' => bool, 'restaurant' => bool],
 * read-only, cached per request. Null (= show everything) when it cannot be read.
 */
function rh_kb_module_state(): ?array
{
    static $memo = false;
    if ($memo !== false) {
        return $memo;
    }
    $memo = null;
    try {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!($pdo instanceof PDO)) {
            $pdo = rh_kb_connect(); // guide endpoints do not load the whole app
        }
        if (!($pdo instanceof PDO)) {
            return $memo; // database not reachable: fail open
        }
        $rows = $pdo->query('SELECT module_key, is_enabled FROM enabled_modules')->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!$rows) {
            return $memo;
        }
        $modules = [];
        foreach ($rows as $k => $v) {
            $modules[(string)$k] = (int)$v === 1;
        }
        $flags = [];
        $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ('events_system_enabled', 'restaurant_system_enabled', 'data_import_enabled')");
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
            $flags[(string)$k] = (string)$v === '1';
        }
        $memo = [
            'modules' => $modules,
            'events' => $flags['events_system_enabled'] ?? true,
            'restaurant' => $flags['restaurant_system_enabled'] ?? true,
            'data_import' => $flags['data_import_enabled'] ?? false, // ships OFF: a missing row means off
        ];
    } catch (Throwable $e) {
        error_log('guide kb: module state unavailable: ' . $e->getMessage());
        $memo = null;
    }
    return $memo;
}

/**
 * A small read-only connection from the project's .env (same keys as config/database.php), used
 * only when the app's own connection is not loaded. Returns null on any problem.
 */
function rh_kb_connect(): ?PDO
{
    try {
        $env = [];
        $file = dirname(__DIR__) . '/.env';
        if (is_readable($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $k = trim((string)preg_replace("/^\\xEF\\xBB\\xBF/", '', $k));
                $v = trim($v);
                if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                    $v = substr($v, 1, -1);
                }
                $env[$k] = $v;
            }
        }
        $get = static function (string $k) use ($env): string {
            return (string)($env[$k] ?? (getenv($k) ?: ''));
        };
        if ($get('DB_HOST') === '' || $get('DB_NAME') === '' || $get('DB_USER') === '') {
            return null;
        }
        return new PDO(
            'mysql:host=' . $get('DB_HOST') . ';port=' . ($get('DB_PORT') ?: '3306') . ';dbname=' . $get('DB_NAME') . ';charset=utf8mb4',
            $get('DB_USER'),
            $get('DB_PASS'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    } catch (Throwable $e) {
        error_log('guide kb: database not reachable, showing every guide');
        return null;
    }
}

/** Is one requirement key on? Unknown module keys count as on. */
function rh_kb_key_on(string $key, ?array $state): bool
{
    if ($state === null) {
        return true;
    }
    if ($key === 'flag:events' || $key === 'events') {
        return !empty($state['events']);
    }
    if ($key === 'flag:data_import') {
        return !empty($state['data_import']); // the Data Import switch (site setting data_import_enabled); fails closed
    }
    if ($key === 'flag:restaurant' || $key === 'restaurant' || $key === 'restaurant_page') {
        return !empty($state['restaurant']);
    }
    $m = $state['modules'] ?? [];
    if ($key === 'billing') {
        return ($m['bookings'] ?? true) || ($m['conference'] ?? true) || ($m['gym'] ?? true);
    }
    if ($key === 'advance_booking') {
        return ($m['bookings'] ?? true) || ($m['conference'] ?? true) || ($m['gym'] ?? true);
    }
    return $m[$key] ?? true;
}

/** Is a guide file allowed for this business? Unlisted guides always are. */
function rh_kb_guide_is_allowed(string $file, ?array $state): bool
{
    $file = basename((string)preg_replace('/[?#].*$/', '', $file));
    $req = rh_kb_guide_requirements()[$file] ?? null;
    if ($req === null || $state === null) {
        return true;
    }
    foreach ($req['all'] ?? [] as $k) {
        if (!rh_kb_key_on($k, $state)) {
            return false;
        }
    }
    if (!empty($req['any'])) {
        foreach ($req['any'] as $k) {
            if (rh_kb_key_on($k, $state)) {
                return true;
            }
        }
        return false;
    }
    return true;
}

/**
 * Guide files this business should see (every guide in the knowledge base minus the ones for
 * switched-off modules). $state overrides the live module state (for tests); omit it normally.
 * Fails open: when the state cannot be read, every guide is allowed.
 */
function rh_kb_allowed_guides(?array $state = null): array
{
    $state = $state ?? rh_kb_module_state();
    $files = array_merge(rh_kb_guide_files(), array_keys(rh_kb_guide_requirements()), ['index.html', 'system-map.php', 'owner-handover.html', 'owner-handover.php']);
    return array_values(array_filter(array_unique($files), static function (string $f) use ($state): bool {
        return rh_kb_guide_is_allowed($f, $state);
    }));
}

/** Guides hidden for this business: file => module label (for the "switched off" banner). */
function rh_kb_blocked_guides(?array $state = null): array
{
    $state = $state ?? rh_kb_module_state();
    $out = [];
    foreach (rh_kb_guide_requirements() as $file => $req) {
        if (!rh_kb_guide_is_allowed($file, $state)) {
            $out[$file] = $req['label'];
        }
    }
    return $out;
}

/** A data-module tag: "a" or "a|b" (any of). */
function rh_kb_spec_on(string $spec, ?array $state): bool
{
    foreach (explode('|', $spec) as $k) {
        if ($k !== '' && rh_kb_key_on($k, $state)) {
            return true;
        }
    }
    return false;
}

/**
 * May the signed-in person see the Import menu answer? Only when the Data Import switch is on AND rh_import_can_use()
 * says this person may use it. Per request (the index is shared by everyone, so this is never cached in it).
 * Fails closed: no admin session, no database or any error = not shown.
 */
function rh_kb_import_page_visible(): bool
{
    static $memo = null;
    if ($memo !== null) {
        return $memo;
    }
    $memo = false;
    if (session_status() !== PHP_SESSION_ACTIVE || (int)($_SESSION['admin_user_id'] ?? 0) <= 0) {
        return $memo;
    }
    try {
        if (!function_exists('rh_import_can_use')) {
            require_once dirname(__DIR__) . '/admin/includes/import-schema.php';
        }
        $memo = function_exists('rh_import_can_use')
            && rh_import_can_use((int)$_SESSION['admin_user_id'], $GLOBALS['pdo'] ?? null);
    } catch (Throwable $e) {
        $memo = false;
    }
    return $memo;
}

/** Should a knowledge-base entry be shown? Guide entries follow their guide; menu-page answers follow their module. */
function rh_kb_entry_allowed(array $e, ?array $state): bool
{
    if (($e['type'] ?? '') === 'page' && ($e['page'] ?? '') === 'data-import.php' && !rh_kb_import_page_visible()) {
        return false; // Import: switched off, or this person may not use it (checked before the module state, so it also holds when that is unknown)
    }
    if ($state === null) {
        return true;
    }
    if (!rh_kb_guide_is_allowed((string)($e['file'] ?? ''), $state)) {
        return false;
    }
    foreach ((array)($e['module'] ?? []) as $k) {
        if (!rh_kb_key_on((string)$k, $state)) {
            return false;
        }
    }
    foreach ((array)($e['mods'] ?? []) as $spec) { // data-module tags: each is any-of "a|b"; all tags must hold
        if (!rh_kb_spec_on((string)$spec, $state)) {
            return false;
        }
    }
    return true;
}

// ---------------------------------------------------------------------------------------------
// Searching
// ---------------------------------------------------------------------------------------------

/** Words that name a module, and the module key they mean (a query that names one prefers that module). */
function rh_kb_module_words(): array
{
    return ['gym' => 'gym', 'fitness' => 'gym', 'conference' => 'conference', 'pos' => 'pos', 'till' => 'pos',
        'stock' => 'stock', 'inventory' => 'stock', 'ingredient' => 'stock', 'housekeeping' => 'housekeeping',
        'kds' => 'station_kds', 'kitchen' => 'station_kds', 'bds' => 'station_bds', 'cds' => 'station_cds'];
}

/** Module keys a query names, from its words that are not optional, e.g. "gym reports" -> ['gym']. */
function rh_kb_named_modules(array $terms): array
{
    $alias = [];
    foreach (rh_kb_module_words() as $w => $key) {
        $alias[rh_kb_stem($w)] = $key;
    }
    $out = [];
    foreach ($terms as $t) {
        if (empty($t['optional']) && isset($alias[$t['stem']])) {
            $out[$alias[$t['stem']]] = true;
        }
    }
    return array_keys($out);
}

/**
 * Ranked matches for a query. Every query word must match (title, guide name or text);
 * when nothing matches all words, the closest partial matches are returned with 'partial' => true.
 *
 * @return array{results: array, partial: bool}
 */
function rh_kb_search(string $q, int $limit = 10, ?array $state = null): array
{
    $state = $state ?? rh_kb_module_state();
    $index = rh_kb_index();
    $corrected = [];
    $terms = rh_kb_query_terms($q, $index['vocab'] ?? null, $corrected);
    if (!$terms) {
        return ['results' => [], 'partial' => false, 'corrected' => []];
    }
    $required = count(array_filter($terms, static function ($t) {
        return empty($t['optional']);
    })) ?: 1;
    $phrase = trim(rh_kb_normalize($q));
    $howTo = (bool)preg_match('/^(how|can i|what do i|steps)\b/i', trim($q));
    // What kind of answer the question is after.
    $want = [
        'page' => (bool)preg_match('/\b(where|find|locate|menu|page|screen|open|get to|navigate)\b/i', $q),
        'permission' => (bool)preg_match("/\b(permission|access|allow|allowed|rights|grant|who can|can'?t see|cannot see|missing|not see|hidden|greyed)\b/i", $q)
            && !preg_match('/\b(stock|ingredients?|inventory)\s+(is |are |has |have )?(going )?(missing|gone|disappear\w*)\b|\b(missing|disappearing)\s+(stock|ingredients?|inventory)\b/i', $q), // "stock is missing" is a loss, not a permission
        'role' => (bool)preg_match('/\b(role|roles|what can an?)\b/i', $q),
        'module' => (bool)preg_match('/\b(module|modules|switch(ed)? (on|off)|turn (on|off)|enable|disable|feature)\b/i', $q),
        'hint' => (bool)preg_match('/\b(what (does|is|are)|button|field|tick ?box|toggle|mean|means|for\?)\b/i', $q),
    ];
    // "Who …" / "why …" asks for a person or a reason, but both words are filler to the matching (rh_kb_query_terms),
    // so the entry that answers it in so many words ("who cancelled it", "why it expired") scored like any other that
    // merely mentions the subject. The question word followed by one of the query's own words (in the heading or
    // the text) is found here; it only ever applies to a who / why question. The word paired is the
    // query's subject: of the words it must match, the one the fewest entries hold ("cancelled", not "booking").
    $askRe = null;
    $subject = null; // the query word the who / why is paired with
    $askNot = [];  // file#anchor|title of sections that hold the phrase only through a bullet or sub-section inside them
    $norm = [];    // entry position => [heading, text] normalized (worked out once, reused below)
    $askReq = array_values(array_filter($terms, static fn($t) => empty($t['optional'])));
    if ($askReq && !$want['permission'] && preg_match_all('/\b(who|why)\b/i', $q, $qm)) { // "who can …" asks for a permission (above)
        $df = array_fill(0, count($askReq), 0);
        foreach ($index['entries'] as $i => $e) {
            $norm[$i] = [rh_kb_normalize($e['title'] . ' ' . ($e['parent'] ?? '')), rh_kb_normalize($e['text'])];
            foreach ($askReq as $k => $term) {
                foreach (array_merge([$term['stem']], $term['alts']) as $s) {
                    if (rh_kb_hits($norm[$i][0] . $norm[$i][1], (string)$s) > 0) {
                        $df[$k]++;
                        break;
                    }
                }
            }
        }
        $subject = $askReq[array_search(min($df), $df, true)];
        $askStems = array_map(static fn($s) => preg_quote((string)$s, '/') . (mb_strlen((string)$s) <= 3 ? ' ' : ''), // short words whole, as rh_kb_hits
            array_merge([$subject['stem']], $subject['alts']));
        // "who" names the doer straight before the word ("who cancelled it"; "a guest who is checked in" is not it);
        // "why" may have up to two words between ("why it expired")
        $askQ = array_map(static fn($w) => $w === 'who' ? 'who' : 'why(?: \S+){0,2}', array_unique(array_map('strtolower', $qm[1])));
        $askRe = '/ (?:' . implode('|', $askQ) . ') (?:' . implode('|', array_unique($askStems)) . ')/u';
        // The most exact entry carrying the phrase gets it: not the long section that holds that bullet's text too
        foreach ($index['entries'] as $i => $e) {
            if (!empty($e['in']) && preg_match($askRe, $norm[$i][0] . $norm[$i][1]) && rh_kb_entry_allowed($e, $state)) {
                foreach ((array)$e['in'] as $holder) {
                    $askNot[$e['file'] . '#' . $e['anchor'] . '|' . $holder] = true;
                }
            }
        }
    }
    // A query that names a module (see rh_kb_module_words) prefers that module's guide and module card.
    $named = rh_kb_named_modules($terms);
    $namedAnchor = [];  // module card anchor => key, for the named modules
    $offAnchor = [];    // the same, only for named modules switched off in this business
    foreach ($named as $key) {
        $anchor = function_exists('rh_kb_sys_anchor') ? rh_kb_sys_anchor('module', $key) : '';
        if ($anchor === '') {
            continue;
        }
        $namedAnchor[$anchor] = $key;
        if ($state !== null && !rh_kb_key_on($key, $state)) {
            $offAnchor[$anchor] = $key;
        }
    }
    $mainOf = []; // guide file => the module it is about
    foreach (rh_kb_guide_requirements() as $f => $req) {
        if (isset($req['main'])) {
            $mainOf[$f] = $req['main'];
        }
    }
    $namedSet = array_flip($named);
    $full = [];
    $part = [];
    foreach ($index['entries'] as $i => $e) {
        if (!rh_kb_entry_allowed($e, $state)) {
            continue; // a guide or page for a module this business has switched off
        }
        if ($offAnchor && $e['type'] === 'module' && isset($offAnchor[$e['anchor']])) {
            // The module the question names is switched off: say so first, instead of an unrelated answer.
            $e['text'] = $e['title'] . ' is switched off for this hotel, so its guide and menu items are hidden. '
                . 'Switched on and off in Settings → Modules (administrators).';
            $full[] = [500, $e];
            continue;
        }
        $t = $norm[$i][0] ?? rh_kb_normalize($e['title'] . ' ' . ($e['parent'] ?? ''));
        $g = rh_kb_normalize($e['guide']);
        $x = $norm[$i][1] ?? rh_kb_normalize($e['text']);
        $score = 0;
        $matched = 0;
        $inTitle = 0;
        $askHit = $askRe !== null && !isset($askNot[$e['file'] . '#' . $e['anchor'] . '|' . $e['title']]) && preg_match($askRe, $t . $x);
        $subjectInTitle = false;
        foreach ($terms as $term) {
            $best = 0;
            $titleHit = false;
            $candidates = array_merge([[$term['stem'], 1.0]], array_map(static function ($a) {
                return [$a, 0.7]; // a synonym or spelling fix counts, but less than the word typed
            }, $term['alts']));
            foreach ($candidates as [$stem, $weight]) {
                $th = min(2, rh_kb_hits($t, $stem)); // a word repeated in a long error message is no stronger
                $titleHit = $titleHit || $th > 0;
                $whole = strpos($t, ' ' . $stem . ' ') !== false ? 6 : 0; // "tab" the word, not "table"
                $best = max($best, $weight * ($th * 12 + $whole + min(1, rh_kb_hits($g, $stem)) * 4 + rh_kb_hits($x, $stem) * 2));
            }
            if (!empty($term['optional'])) {
                $score += $best * 0.6; // a word the question implied, not one it said
                continue;
            }
            if ($best > 0) {
                $matched++;
                $score += $best;
            }
            $inTitle += $titleHit ? 1 : 0;
            $subjectInTitle = $subjectInTitle || ($titleHit && $subject !== null && $term['stem'] === $subject['stem']);
        }
        if ($matched === 0) {
            continue;
        }
        if ($askHit) {
            // It answers the who / why asked in so many words: scored as if that phrase were its heading, the same
            // way a heading scores: the subject word in the heading (one hit 12 + whole word 6) when it is not there
            // already, so every word may count as in the heading (+20 below), and the phrase there (+25)
            if (!$subjectInTitle) {
                $score += 18;
                $inTitle++;
            }
            $score += 25;
        }
        if ($inTitle === $required) {
            $score += 20; // every word is in the heading itself
            if ($e['type'] === 'section' && stripos($e['title'], 'how to') === 0) {
                $score += 10; // the step-by-step section beats an error message mentioning the same word
            }
        }
        if (trim($t) === $phrase || trim(rh_kb_normalize($e['title'])) === $phrase) {
            $score += 30; // typed the exact name of a page, permission or section
        }
        if ($e['type'] === 'problem' && $howTo) {
            $score -= 12; // "how do I…" wants the steps, not an error message
        }
        if (mb_strlen($phrase) > 3 && strpos($t, ' ' . $phrase) !== false) {
            $score += 25;
        } elseif (mb_strlen($phrase) > 3 && strpos($x, ' ' . $phrase) !== false) {
            $score += 8;
        }
        if (isset($want[$e['type']])) {
            // Generated system answers lead only when the question asks for them.
            if ($e['type'] === 'hint') {
                $score = $want['hint'] ? $score + 20 : $score * 0.7; // one-line hints lead only for "what does X do"
            } else {
                $score = $want[$e['type']] ? $score + 35 : $score * 0.5 - 10;
            }
        } elseif ($e['type'] === 'faq') {
            $score += 4;
        } elseif ($e['type'] === 'problem' && mb_strlen($q) > 18) {
            $score += 6; // a pasted error message
        } elseif ($e['anchor'] === '') {
            $score -= 4; // whole-guide entry only when nothing more specific
        }
        $ownsNamed = isset($mainOf[$e['file']], $namedSet[$mainOf[$e['file']]])
            || ($e['type'] === 'module' && isset($namedAnchor[$e['anchor']]));
        if ($ownsNamed) {
            $score += 25; // the question names this module: its own guide and module card come first
        }
        if ($matched === $required) {
            $full[] = [$score, $e];
        } else {
            $part[] = [$score * $matched / $required, $e];
        }
    }
    $partial = !$full;
    $pool = $partial ? $part : $full;
    usort($pool, static function ($a, $b) {
        return $b[0] <=> $a[0];
    });
    $out = [];
    $seenParts = [];
    foreach ($pool as [$score, $e]) {
        if (count($out) >= $limit) {
            break;
        }
        if (isset($e['part'])) {
            // Parts of one long section: show the best-scoring part once.
            $k = $e['file'] . '#' . $e['anchor'] . '|' . $e['title'];
            if (isset($seenParts[$k])) {
                continue;
            }
            $seenParts[$k] = true;
        }
        $e['score'] = round($score, 1);
        $e['snippet'] = rh_kb_snippet($e, $terms);
        $e['url'] = rh_kb_entry_url($e, $q);
        $out[] = $e;
    }
    return ['results' => $out, 'partial' => $partial, 'corrected' => $corrected];
}

/** Short plain-text excerpt around the first query word found. */
function rh_kb_snippet(array $e, array $terms): string
{
    if ($e['type'] === 'problem') {
        return trim(($e['fix'] ?? '') !== '' ? 'Fix: ' . $e['fix'] : ($e['why'] ?? ''));
    }
    if ($e['type'] === 'hint') {
        return (string)$e['text'];
    }
    if (in_array($e['type'], ['page', 'permission', 'role', 'module'], true)) {
        // Generated answers: drop the question phrasings they carry for matching, keep the answer.
        $a = preg_replace('/^(Where is .*?\? Where do I find .*?\? |What can an? .*?\? )/u', '', (string)$e['text']) ?? $e['text'];
        return mb_strlen($a) > 260 ? rtrim(mb_substr($a, 0, 258)) . '…' : $a;
    }
    $text = (string)$e['text'];
    $lower = mb_strtolower($text);
    $pos = false;
    foreach ($terms as $term) {
        // "checkin" in the index is "check-in" / "check in" in the guide text.
        $re = preg_replace('/^(check|sign)(in|out)$/', '$1[\s-]?$2', preg_quote($term['stem'], '/'));
        $p = preg_match('/' . $re . '/u', $lower, $m, PREG_OFFSET_CAPTURE) ? mb_strlen(substr($lower, 0, $m[0][1])) : false;
        if ($p !== false && ($pos === false || $p < $pos)) {
            $pos = $p;
        }
    }
    $start = $pos === false ? 0 : max(0, $pos - 60);
    $snip = mb_substr($text, $start, 180);
    return ($start > 0 ? '…' : '') . trim($snip) . (mb_strlen($text) > $start + 180 ? '…' : '');
}

/** Link to an entry, relative to docs/guides/. ?kb= highlights the words on arrival. */
function rh_kb_entry_url(array $e, string $q = ''): string
{
    $params = [];
    if ($q !== '') {
        $params['kb'] = $q;
    }
    if (!empty($e['heading'])) {
        $params['kbh'] = $e['heading'];
    }
    if ($e['type'] === 'problem') {
        $params['kbh'] = $e['title'];
    }
    return $e['file'] . ($params ? (strpos($e['file'], '?') === false ? '?' : '&') . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '')
        . ($e['anchor'] !== '' ? '#' . rawurlencode($e['anchor']) : '');
}
