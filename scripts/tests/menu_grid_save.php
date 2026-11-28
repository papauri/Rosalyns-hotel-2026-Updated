<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
/**
 * Menu Management Sheet view (SHEET_VIEW_PLAN S3): the grid's 'grid_save' action.
 * Usage (project root, Liwonde only): php scripts/tests/menu_grid_save.php
 * Every run goes through page_harness.php (one never-committing transaction, rolled back); nothing is left behind.
 *
 *  1. Three drinks saved at once: website rows, till copies, one System Logs value_change row per real price change
 *     (old -> new, 2 decimals), the reply's new hashes; untouched description / tags kept byte for byte.
 *  2. Row 2 changed by someone else after the grid was loaded: nothing saved (rows 1 and 3, till copies, no log row),
 *     row 2 named; with a logged price change the message says who and when.
 *  3. An invalid price (and a 0 price on a priced item, a duplicate name) on one row: nothing saved, the row named.
 *  4. 8500 vs 8500.00 and an unchanged switch are not changes: nothing written, no log row.
 *  5. Bad posts refused: unreadable rows, an unknown column, a wrong CSRF token.
 *  6. A view-only person is refused by the server (and the pure allowlist says no).
 *  7. The Edit form's 'update' still saves; the page renders the grid hosts and scripts.
 *  8. Nothing left behind.
 */
$root = dirname(__DIR__, 2);
chdir($root);
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once $root . '/config/database.php';
require_once $root . '/includes/licence-guard.php';
require_once $root . '/includes/view-only.php';

$liveGuard = $root . '/.claude/LIVE_TARGETS';
if (is_file($liveGuard) && defined('DB_NAME') && stripos((string)file_get_contents($liveGuard), (string)DB_NAME) !== false) {
    exit("Refused: " . DB_NAME . " is listed in .claude/LIVE_TARGETS.\n");
}

$pass = 0; $fail = 0;
function ok(string $l): void { global $pass; $pass++; echo "PASS $l\n"; }
function bad(string $l, string $d = ''): void { global $fail; $fail++; echo "FAIL $l" . ($d !== '' ? ": $d" : '') . "\n"; }
function check(bool $c, string $l, string $d = ''): bool { $c ? ok($l) : bad($l, $d); return $c; }

$harness = __DIR__ . '/page_harness.php';
$cfgFile = sys_get_temp_dir() . '/menu_grid_save_' . getmypid() . '.b64';
$dumpFile = sys_get_temp_dir() . '/menu_grid_save_' . getmypid() . '.html';
register_shutdown_function(function () use ($cfgFile, $dumpFile) {
    foreach ([$cfgFile, $dumpFile] as $f) { if (is_file($f)) { @unlink($f); } }
});
$run = static function (array $cfg) use ($harness, $cfgFile): array {
    file_put_contents($cfgFile, base64_encode(json_encode($cfg))); // "@file": too long for the Windows command line otherwise
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harness) . ' admin/menu-management.php ' . escapeshellarg('@' . $cfgFile) . ' 2>&1';
    $out = (string)shell_exec($cmd);
    if (trim($out) === '') { usleep(500000); $out = (string)shell_exec($cmd); }
    $res = ['error' => 'no result', 'raw' => substr($out, -900), 'rolled_back' => false];
    if (preg_match('/@@RESULT@@(.*)$/m', $out, $m)) { $x = json_decode($m[1], true); if (is_array($x)) { $res = $x + ['raw' => substr($out, -900)]; } }
    if (!empty($res['leak']) || !empty($res['marker_lost'])) { echo "HARNESS LEAK: stopping.\n"; exit(2); }
    return $res;
};
$clean = static fn(array $r): bool => !empty($r['rolled_back']) && empty($r['leak']) && empty($r['marker_lost']);
$v = static fn(array $r, int $i, string $k = 'q') => (($r['verify'][$i] ?? [])[0] ?? [])[$k] ?? null;
$msg = static fn(array $r): string => (string)($r['json']['message'] ?? '');
$saved = static fn(array $r): bool => $clean($r) && ($r['json']['success'] ?? false) === true;
$refused = static fn(array $r): bool => $clean($r) && ($r['json']['success'] ?? true) === false;
$q = static fn(string $s): string => "'" . str_replace("'", "''", $s) . "'";
/** SQL computing rh_stale_hash() of one row (md5 of PHP serialize() of the string values, NULL kept). */
$hashSql = static function (string $table, array $cols, string $idExpr): string {
    $parts = ["'a:" . count($cols) . ":{'"];
    foreach ($cols as $i => $c) {
        $x = "CONVERT(`$c` USING utf8mb4)";
        $parts[] = "'i:$i;'";
        $parts[] = "IF(`$c` IS NULL, 'N;', CONCAT('s:', LENGTH($x), ':\"', $x, '\";'))";
    }
    $parts[] = "'}'";
    return "SELECT MD5(CONCAT(" . implode(', ', $parts) . ")) FROM `$table` WHERE id = $idExpr";
};

$admin = $pdo->query("SELECT id, username, full_name FROM admin_users WHERE is_active = 1 AND role = 'admin' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$admin) { exit("No active admin user to sign in as.\n"); }
$adminId = (int)$admin['id'];
$voBefore = (int)$pdo->query("SELECT COUNT(*) FROM user_permissions WHERE permission_key = 'view_only' AND is_granted = 1")->fetchColumn();
$adminWho = trim((string)$admin['full_name']) !== '' ? trim((string)$admin['full_name']) : (string)$admin['username'];

$hr = strtoupper(bin2hex(random_bytes(3)));
$cat = "ZZ Grid $hr";
$slug = 'zz-grid-' . strtolower($hr);
$nA = "ZZ Grid $hr A"; $nB = "ZZ Grid $hr B"; $nC = "ZZ Grid $hr C";
$descA = "Line one\n  two  spaces\tand a tab"; // must survive untouched (the grid never sends it)
$cols = ['item_name', 'description', 'price', 'category', 'is_available', 'station', 'show_pos', 'show_room_service', 'tags'];

// Seed (inside every rolled-back run): drinks A 1000, B 1100, C 1200 in one category, each with its till copy.
$seed = [
    "INSERT INTO menu_categories (name, slug, business_context, default_station, sort_order, shows_on_pos, shows_on_room_service, display_order, is_active) VALUES (" . $q($cat) . ", '$slug', 'food_service', 'bar', 999, 1, 1, 999, 1)",
    "INSERT INTO drink_menu (item_name, description, price, category, station, is_available, show_pos, show_room_service, display_order, tags) VALUES "
        . "(" . $q($nA) . ", " . $q($descA) . ", 1000, " . $q($cat) . ", 'bar', 1, 1, 1, 1, 'cold,  fizzy'), "
        . "(" . $q($nB) . ", NULL, 1100, " . $q($cat) . ", 'bar', 1, 1, 1, 2, NULL), "
        . "(" . $q($nC) . ", '', 1200, " . $q($cat) . ", 'bar', 1, 1, 1, 3, '')",
    "INSERT INTO menu_items (category_id, item_name, price, category, station, is_available, show_pos, show_room_service) SELECT c.id, d.item_name, d.price, d.category, 'bar', 1, 1, 1 FROM drink_menu d JOIN menu_categories c ON c.slug = '$slug' WHERE d.category = " . $q($cat),
];
$idA = "(SELECT id FROM drink_menu WHERE item_name = " . $q($nA) . ")";
$idB = "(SELECT id FROM drink_menu WHERE item_name = " . $q($nB) . ")";
$idC = "(SELECT id FROM drink_menu WHERE item_name = " . $q($nC) . ")";
$vars = [
    'a' => "SELECT id FROM drink_menu WHERE item_name = " . $q($nA),
    'b' => "SELECT id FROM drink_menu WHERE item_name = " . $q($nB),
    'c' => "SELECT id FROM drink_menu WHERE item_name = " . $q($nC),
    'ha' => $hashSql('drink_menu', $cols, $idA),
    'hb' => $hashSql('drink_menu', $cols, $idB),
    'hc' => $hashSql('drink_menu', $cols, $idC),
];
/** One grid_save post; rows use {a}/{b}/{c} ids and {ha}/{hb}/{hc} hashes (or literal hashes). */
$grid = static function (array $rows, array $extraSetup = [], array $verify = [], array $extraPost = [], array $extraCfg = []) use ($run, $seed, $vars): array {
    $json = json_encode($rows);
    $json = preg_replace('/"\{([abc])\}"/', '{$1}', $json); // ids as numbers once the harness fills them in
    return $run($extraCfg + ['post' => $extraPost + ['action' => 'grid_save', 'menu_type' => 'drinks', 'rows' => $json], 'ajax' => true,
        'setup' => array_merge($seed, $extraSetup), 'vars' => $vars, 'verify' => $verify]);
};
$web = static fn(string $n): string => "SELECT d.price AS price, d.is_available AS avail, d.show_room_service AS rs, d.description AS descr, d.tags AS tags, d.item_name AS name, "
    . "(SELECT COUNT(*) FROM menu_items mi WHERE mi.item_name = d.item_name AND mi.category = d.category) AS till_n, "
    . "(SELECT mi.price FROM menu_items mi WHERE mi.item_name = d.item_name AND mi.category = d.category LIMIT 1) AS till_price, "
    . "(SELECT mi.is_available FROM menu_items mi WHERE mi.item_name = d.item_name AND mi.category = d.category LIMIT 1) AS till_avail, "
    . "(SELECT mi.show_room_service FROM menu_items mi WHERE mi.item_name = d.item_name AND mi.category = d.category LIMIT 1) AS till_rs "
    . "FROM drink_menu d WHERE d.id = (SELECT id FROM drink_menu WHERE item_name = '" . str_replace("'", "''", $n) . "' LIMIT 1)";
$logCount = "SELECT COUNT(*) AS q FROM admin_activity_log WHERE action = 'value_change' AND details LIKE " . $q("%item=ZZ Grid $hr %");
$logRows = "SELECT user_id AS u, details AS d FROM admin_activity_log WHERE action = 'value_change' AND details LIKE " . $q("%item=ZZ Grid $hr %") . " ORDER BY id";

// Fresh-seed hashes (the hash holds no id, so it is the same in every run that seeds the same rows).
$r = $run(['post' => ['action' => 'none'], 'ajax' => true, 'setup' => $seed, 'vars' => $vars,
    'verify' => ["SELECT (" . $vars['ha'] . ") AS a, (" . $vars['hb'] . ") AS b, (" . $vars['hc'] . ") AS c"]]);
$h0a = (string)$v($r, 0, 'a'); $h0b = (string)$v($r, 0, 'b'); $h0c = (string)$v($r, 0, 'c');
check($clean($r) && strlen($h0a) === 32 && strlen($h0b) === 32 && strlen($h0c) === 32, 'seed hashes read', json_encode($r['verify'] ?? $r));
require_once $root . '/includes/stale-edit.php';
$phpHashA = rh_stale_hash(['item_name' => $nA, 'description' => $descA, 'price' => '1000.00', 'category' => $cat, 'is_available' => '1', 'station' => 'bar',
    'show_pos' => '1', 'show_room_service' => '1', 'tags' => 'cold,  fizzy'], $cols);
check($phpHashA === $h0a, 'SQL hash = the PHP raw-row hash (the one the page renders)', "$phpHashA vs $h0a");

/* ---- 1. Three rows at once ---- */
$rows3 = [
    ['id' => '{a}', 'hash' => '{ha}', 'set' => ['price' => '1500.00']],
    ['id' => '{b}', 'hash' => '{hb}', 'set' => ['price' => '1250.50', 'is_available' => false]],
    ['id' => '{c}', 'hash' => '{hc}', 'set' => ['name' => "ZZ Grid $hr C2", 'show_room_service' => false]],
];
$after = ["SELECT (" . $vars['ha'] . ") AS a, (" . $vars['hb'] . ") AS b, (SELECT (" . $hashSql('drink_menu', $cols, "(SELECT id FROM drink_menu WHERE item_name = " . $q("ZZ Grid $hr C2") . ")") . ")) AS c"];
$r = $grid($rows3, [], [$web($nA), $web($nB), $web("ZZ Grid $hr C2"), $logRows, $after[0], "SELECT COUNT(*) AS q FROM menu_items WHERE item_name = " . $q($nC)]);
$j = $r['json'] ?? [];
check($saved($r) && (int)($j['saved'] ?? -1) === 3 && $msg($r) === 'Saved 3 items.', '3 rows: saved in one go', json_encode($j ?: ($r['raw'] ?? $r)));
check((string)$v($r, 0, 'price') === '1500.00' && (float)$v($r, 0, 'till_price') === 1500.0 && (int)$v($r, 0, 'till_n') === 1, '3 rows: A price 1500.00 on the website row and its till copy', json_encode($r['verify'][0] ?? ''));
check((string)$v($r, 1, 'price') === '1250.50' && (float)$v($r, 1, 'till_price') === 1250.5 && (int)$v($r, 1, 'avail') === 0 && (int)$v($r, 1, 'till_avail') === 0, '3 rows: B price 1250.50 and not available, website and till', json_encode($r['verify'][1] ?? ''));
check((string)$v($r, 2, 'name') === "ZZ Grid $hr C2" && (int)$v($r, 2, 'rs') === 0 && (int)$v($r, 2, 'till_rs') === 0 && (int)$v($r, 2, 'till_n') === 1 && (int)$v($r, 5) === 0,
    '3 rows: C renamed and off room service; its till copy follows (renamed, not duplicated)', json_encode([$r['verify'][2] ?? '', $r['verify'][5] ?? '']));
check($v($r, 0, 'descr') === $descA && $v($r, 0, 'tags') === 'cold,  fizzy' && $v($r, 1, 'descr') === null && $v($r, 1, 'tags') === null && $v($r, 2, 'descr') === '',
    '3 rows: untouched description and tags kept byte for byte (multi-line, double spaces, NULL, empty)', json_encode([$r['verify'][0] ?? '', $r['verify'][1] ?? '']));
$logs = $r['verify'][3] ?? [];
$wantA = "page=menu-management.php; id={A}; item=$nA; field=Price (drinks); kind=money; old=1000.00; new=1500.00";
$wantB = "page=menu-management.php; id={B}; item=$nB; field=Price (drinks); kind=money; old=1100.00; new=1250.50";
$gotD = array_map(static fn($x) => preg_replace('/^page=menu-management\.php; id=\d+;/', 'page=menu-management.php; id=#;', (string)$x['d']), $logs);
check(count($logs) === 2 && in_array(str_replace('{A}', '#', $wantA), $gotD, true) && in_array(str_replace('{B}', '#', $wantB), $gotD, true),
    '3 rows: one value_change row per real price change, old -> new in 2 decimals (none for C)', json_encode($logs));
check(count($logs) === 2 && (int)$logs[0]['u'] === $adminId && (int)$logs[1]['u'] === $adminId, '3 rows: the log rows carry who saved', json_encode($logs));
$hh = (array)($j['hashes'] ?? []);
check(count($hh) === 3 && in_array((string)$v($r, 4, 'a'), $hh, true) && in_array((string)$v($r, 4, 'b'), $hh, true) && in_array((string)$v($r, 4, 'c'), $hh, true),
    '3 rows: the reply carries each row\'s new hash', json_encode([$hh, $r['verify'][4] ?? '']));

/* ---- 2. Row 2 changed by someone else after the grid was loaded ---- */
$other = ["UPDATE drink_menu SET price = 1111 WHERE item_name = " . $q($nB), "UPDATE menu_items SET price = 1111 WHERE item_name = " . $q($nB)];
$rowsLit = [
    ['id' => '{a}', 'hash' => $h0a, 'set' => ['price' => '1500']],
    ['id' => '{b}', 'hash' => $h0b, 'set' => ['price' => '1300']],
    ['id' => '{c}', 'hash' => $h0c, 'set' => ['price' => '1700']],
];
$untouched = [$web($nA), $web($nB), $web($nC), $logCount];
$r = $grid($rowsLit, $other, $untouched);
check($refused($r) && strpos($msg($r), 'Nothing was saved. ') === 0 && strpos($msg($r), "$nB was changed by someone else since the grid was loaded: reload to see it.") !== false,
    'stale row 2: refused, row 2 named in plain words', $msg($r) ?: ($r['raw'] ?? ''));
check(strpos($msg($r), "$nA") === false && strpos($msg($r), "$nC") === false, 'stale row 2: only the bad row is named', $msg($r));
check((string)$v($r, 0, 'price') === '1000.00' && (float)$v($r, 0, 'till_price') === 1000.0 && (string)$v($r, 1, 'price') === '1111.00' && (float)$v($r, 1, 'till_price') === 1111.0
    && (string)$v($r, 2, 'price') === '1200.00' && (float)$v($r, 2, 'till_price') === 1200.0 && (int)$v($r, 3) === 0,
    'stale row 2: nothing saved (rows 1 and 3 and their till copies unchanged, row 2 keeps the other change, no log row)', json_encode($r['verify'] ?? ''));
// With the other person's price change in the log (same minute as the row's update): who and when.
$otherLogged = array_merge($other, [
    "INSERT INTO admin_activity_log (user_id, username, action, details, ip_address, created_at) SELECT $adminId, " . $q((string)$admin['username']) . ", 'value_change', CONCAT('page=menu-management.php; id=', d.id, '; item=$nB; field=Price (drinks); kind=money; old=1100.00; new=1111.00'), '127.0.0.1', d.updated_at FROM drink_menu d WHERE d.item_name = " . $q($nB),
]);
$r = $grid($rowsLit, $otherLogged, [$web($nA), "SELECT DATE_FORMAT(updated_at, '%H:%i') AS t FROM drink_menu WHERE item_name = " . $q($nB)]);
check($refused($r) && strpos($msg($r), "$nB was changed by $adminWho at " . (string)$v($r, 1, 't') . ': reload to see it.') !== false && (string)$v($r, 0, 'price') === '1000.00',
    'stale row 2 with a logged change: "changed by <name> at <time>", nothing saved', $msg($r) ?: ($r['raw'] ?? ''));
// A row deleted meanwhile.
$r = $run(['post' => ['action' => 'grid_save', 'menu_type' => 'drinks', 'rows' => preg_replace('/"\{([abc])\}"/', '{$1}', json_encode($rowsLit))], 'ajax' => true,
    'setup' => array_merge($seed, ["SET @zz_grid_b = (SELECT id FROM drink_menu WHERE item_name = " . $q($nB) . ")", "DELETE FROM drink_menu WHERE item_name = " . $q($nB)]),
    'vars' => ['b' => 'SELECT @zz_grid_b'] + $vars, 'verify' => [$web($nA)]]);
check($refused($r) && strpos($msg($r), 'is no longer on the menu') !== false && (string)$v($r, 0, 'price') === '1000.00', 'a row deleted meanwhile: refused, nothing saved', $msg($r) ?: ($r['raw'] ?? ''));

/* ---- 3. Invalid values on one row ---- */
foreach ([['abc', 'a price that is not a number'], ['-5', 'a negative price'], ['0', 'a 0 price on a priced item']] as [$bad, $what]) {
    $rowsBad = [
        ['id' => '{a}', 'hash' => '{ha}', 'set' => ['price' => '1500']],
        ['id' => '{b}', 'hash' => '{hb}', 'set' => ['price' => $bad]],
        ['id' => '{c}', 'hash' => '{hc}', 'set' => ['price' => '1700']],
    ];
    $r = $grid($rowsBad, [], $untouched);
    check($refused($r) && strpos($msg($r), "Nothing was saved. $nB: ") === 0 && (string)$v($r, 0, 'price') === '1000.00' && (float)$v($r, 0, 'till_price') === 1000.0
        && (string)$v($r, 1, 'price') === '1100.00' && (string)$v($r, 2, 'price') === '1200.00' && (int)$v($r, 3) === 0,
        "invalid: $what on row 2 -> nothing saved, row 2 named", $msg($r) . ' ' . json_encode($r['verify'] ?? ''));
}
$r = $grid([['id' => '{a}', 'hash' => '{ha}', 'set' => ['price' => '1500']], ['id' => '{c}', 'hash' => '{hc}', 'set' => ['name' => $nB]]], [], $untouched);
check($refused($r) && strpos($msg($r), "$nC: ") !== false && strpos($msg($r), 'already exists') !== false && (string)$v($r, 0, 'price') === '1000.00' && (int)$v($r, 3) === 0,
    'invalid: a name already in the category -> nothing saved', $msg($r));
$r = $grid([['id' => '{a}', 'hash' => '{ha}', 'set' => ['station' => 'garage']]], [], [$web($nA)]);
check($refused($r) && strpos($msg($r), "$nA: pick a station") !== false, 'invalid: an unknown station is refused (no silent move to the bar)', $msg($r) ?: ($r['raw'] ?? ''));
$r = $grid([['id' => '{a}', 'hash' => '{ha}', 'set' => ['name' => '   ']]], [], [$web($nA)]);
check($refused($r) && (string)$v($r, 0, 'name') === $nA, 'invalid: a blank name is refused', $msg($r));

/* ---- 4. Not a change ---- */
$r = $grid([['id' => '{a}', 'hash' => '{ha}', 'set' => ['price' => '1000']], ['id' => '{b}', 'hash' => '{hb}', 'set' => ['price' => 1100, 'is_available' => true]]], [],
    [$logCount, "SELECT (" . $vars['ha'] . ") AS a"]);
check($saved($r) && (int)($r['json']['saved'] ?? -1) === 0 && $msg($r) === 'Nothing had changed.' && (int)$v($r, 0) === 0 && (string)$v($r, 1, 'a') === $h0a,
    '1000 vs 1000.00 and an unchanged switch: nothing written, no log row, same hash', json_encode([$r['json'] ?? $r['raw'] ?? null, $r['verify'] ?? null]));

/* ---- 5. Bad posts ---- */
foreach ([['not json', 'unreadable rows'], ['[]', 'an empty list'], [json_encode([['id' => 1, 'hash' => 'x', 'set' => ['description' => 'x']]]), 'a column the grid does not edit'],
    [json_encode([['id' => 1, 'hash' => 'x', 'set' => ['price' => ['1']]]]), 'a non-scalar value'], [json_encode([['id' => 1, 'hash' => 'x', 'set' => ['price' => '1']], ['id' => 1, 'hash' => 'x', 'set' => ['price' => '2']]]), 'the same row twice']] as [$body, $what]) {
    $r = $run(['post' => ['action' => 'grid_save', 'menu_type' => 'drinks', 'rows' => $body], 'ajax' => true, 'setup' => $seed, 'vars' => $vars, 'verify' => [$logCount]]);
    check($refused($r) && (int)$v($r, 0) === 0, "bad post refused: $what", $msg($r) ?: ($r['raw'] ?? ''));
}
$r = $grid($rows3, [], [$web($nA)], ['csrf_token' => 'wrong']);
check($refused($r) && (string)$v($r, 0, 'price') === '1000.00', 'a wrong CSRF token is refused, nothing saved', $msg($r) ?: ($r['raw'] ?? ''));
$r = $grid([['id' => '{a}', 'hash' => 'not-a-hash', 'set' => ['price' => '1500']]], [], [$web($nA)]);
check($refused($r) && strpos($msg($r), 'reload it') !== false && (string)$v($r, 0, 'price') === '1000.00', 'a row without a proper hash is refused (reload)', $msg($r));

/* ---- 6. View only ---- */
check(rh_view_only_allowed('admin', 'menu-management.php', 'POST', [], ['action' => 'grid_save']) === false, 'view only: the allowlist refuses grid_save');
check(rh_view_only_allowed('admin', 'menu-management.php', 'POST', [], ['action' => 'grid_save'], true) === false, 'view only (free trial): the allowlist refuses grid_save');
// The refusal itself runs for every admin request (admin-init.php -> rh_licence_guard_request() -> rh_view_only_guard()); it
// is off in the CLI (rh_view_only_reason() returns '' there), so the harness cannot sign in as a view-only person.
$initSrc = (string)file_get_contents($root . '/admin/admin-init.php');
$guardSrc = (string)file_get_contents($root . '/includes/licence-guard.php');
check(strpos($initSrc, 'rh_licence_guard_request();') !== false && preg_match('/function rh_licence_guard_request\(\): void\s*\{[^}]*rh_view_only_guard\(\);/s', $guardSrc) === 1,
    'view only: every admin request goes through the view-only guard (menu-management.php loads admin-init.php)');
check(strpos((string)file_get_contents($root . '/admin/menu-management.php'), "require_once 'admin-init.php'") !== false || strpos((string)file_get_contents($root . '/admin/menu-management.php'), "admin-init.php'") !== false,
    'view only: menu-management.php loads admin-init.php');

/* ---- 7. The Edit form still saves; the page renders the grid ---- */
$r = $run(['post' => ['action' => 'update', 'menu_type' => 'drinks', 'id' => '{a}', 'name' => $nA, 'category' => $cat, 'price' => '1450', 'station' => 'bar',
    'is_available' => '1', 'show_pos' => '1', 'show_room_service' => '1', 'description' => 'Plain', 'tags' => 'cold', '_row_hash' => '{ha}'], 'ajax' => true, 'setup' => $seed, 'vars' => $vars, 'verify' => [$web($nA)]]);
check($saved($r) && (string)$v($r, 0, 'price') === '1450.00' && (float)$v($r, 0, 'till_price') === 1450.0 && $v($r, 0, 'descr') === 'Plain' && strlen((string)($r['json']['row_hash'] ?? '')) === 32,
    "the Edit form's update still saves (website, till copy, new hash)", json_encode([$r['json'] ?? $r['raw'] ?? null, $r['verify'] ?? null]));
if (is_file($dumpFile)) { @unlink($dumpFile); }
$r = $run(['method' => 'GET', 'dump_html' => $dumpFile, 'post' => [], 'get' => ['tab' => 'drinks'], 'setup' => $seed, 'vars' => $vars]);
$html = is_file($dumpFile) ? (string)file_get_contents($dumpFile) : '';
check($clean($r) && strpos($html, 'id="mmGridFood"') !== false && strpos($html, 'id="mmGridDrinks"') !== false && strpos($html, 'id="mmViewBar"') !== false,
    'page: the grid hosts and the view switch bar are rendered', substr($html, 0, 200));
check(strpos($html, 'js/sheet-grid.js') !== false && strpos($html, 'js/sheet-review.js') !== false && strpos($html, 'css/sheet-grid.css') !== false && strpos($html, 'js/edit-presence.js') !== false,
    'page: the grid, review and presence scripts are loaded');
check(strpos($html, 'const MM_VIEW_ONLY = false;') !== false && strpos($html, "'rh-menu-view-' + tab") !== false, 'page: not view only for an admin; one view switch key per tab');
check(strpos($html, 'id="drink-row-') !== false && preg_match('/data-item="[^"]*' . preg_quote(htmlspecialchars(json_encode($nA), ENT_QUOTES), '/') . '/', $html) === 1, 'page: the list rows (the grid reads them) are still rendered');

/* ---- 8. Nothing left behind ---- */
$left = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM drink_menu WHERE item_name LIKE " . $q("ZZ Grid $hr%") . ") + (SELECT COUNT(*) FROM menu_items WHERE item_name LIKE " . $q("ZZ Grid $hr%") . ")"
    . " + (SELECT COUNT(*) FROM menu_categories WHERE slug = '$slug') + (SELECT COUNT(*) FROM admin_activity_log WHERE details LIKE " . $q("%ZZ Grid $hr%") . ")"
    . " + (SELECT COUNT(*) FROM user_permissions WHERE permission_key = 'view_only' AND is_granted = 1) - $voBefore")->fetchColumn();
check($left === 0, 'nothing left behind (menu rows, till copies, category, log rows, view-only grant)', (string)$left);

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
