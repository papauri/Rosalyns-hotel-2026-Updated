<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); } // never runnable over the web
/**
 * Stock Items grid save (SHEET_VIEW_PLAN S4, Bundle B1): admin/stock-ingredients.php action grid_save.
 * Several rows through the SAME checks and write as one Edit form save, ONE transaction, all or none, every refused row
 * named, each row's own _row_hash. Fields the grid does not show (yield, notes, pack, lead time) keep their values;
 * quantity and cost never change.
 * Every page run goes through scripts/tests/page_harness.php (one outer transaction that never commits, rolled back);
 * the test seeds its own ZZGS items inside each run. Refuses a LIVE database.
 * Usage (repo root): php scripts/tests/stock_ingredients_grid_save.php
 */
$root = dirname(__DIR__, 2);
chdir($root);
require_once $root . '/config/database.php';
$liveGuard = $root . '/.claude/LIVE_TARGETS';
if (!defined('DB_NAME') || (string)DB_NAME === '') {
    exit("Refused: no database name.\n");
}
if (is_file($liveGuard) && stripos((string)file_get_contents($liveGuard), (string)DB_NAME) !== false) {
    exit("Refused: " . DB_NAME . " is listed in .claude/LIVE_TARGETS.\n");
}
$harness = $root . '/scripts/tests/page_harness.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "[PASS] $name\n"; } else { $fail++; echo "[FAIL] $name" . ($detail !== '' ? ": " . substr($detail, 0, 900) : '') . "\n"; }
}
function gs_run(array $cfg): array {
    global $harness;
    $tmp = tempnam(sys_get_temp_dir(), 'gs');
    file_put_contents($tmp, base64_encode(json_encode($cfg)));
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harness) . ' ' . escapeshellarg('admin/stock-ingredients.php') . ' ' . escapeshellarg('@' . $tmp) . ' 2>&1';
    $out = shell_exec($cmd);
    if (trim((string)$out) === '') { usleep(500000); $out = shell_exec($cmd); }
    @unlink($tmp);
    $res = ['error' => 'no result', 'raw' => substr((string)$out, -800), 'rolled_back' => false];
    if (preg_match('/@@RESULT@@(.*)$/m', (string)$out, $m)) { $r = json_decode($m[1], true); if (is_array($r)) { $res = $r + ['raw' => substr((string)$out, -800)]; } }
    if (!empty($res['leak']) || !empty($res['marker_lost'])) {
        echo "HARNESS LEAK: stopping.\n";
        exit(2);
    }
    return $res;
}
function gs_clean(array $r): bool { return !empty($r['rolled_back']) && empty($r['leak']) && empty($r['marker_lost']); }
function gs_q(string $v): string { return "'" . str_replace("'", "''", $v) . "'"; }
/** SQL that computes rh_stale_hash() of one row (md5 of PHP serialize() of the string values, NULL kept). */
function gs_hash_sql(array $cols, string $idExpr): string {
    $parts = ["'a:" . count($cols) . ":{'"];
    foreach ($cols as $i => $c) {
        $v = "CONVERT(`$c` USING utf8mb4)";
        $parts[] = "'i:$i;'";
        $parts[] = "IF(`$c` IS NULL, 'N;', CONCAT('s:', LENGTH($v), ':\"', $v, '\";'))";
    }
    $parts[] = "'}'";
    return "SELECT MD5(CONCAT(" . implode(', ', $parts) . ")) FROM stock_ingredients WHERE id = $idExpr";
}

// The page's stale columns (rh_stock_item_stale_cols), checked against the page source below.
$cols = ['name', 'category', 'unit', 'min_quantity', 'yield_percent', 'notes', 'reorder_point', 'par_level', 'lead_time_days',
    'preferred_supplier_id', 'pack_name', 'pack_size', 'pieces_per_unit'];
if (rh_stock_measure_ready($pdo)) { array_push($cols, 'measure_big_name', 'measure_small_name', 'measure_per_big', 'measure_stock_side'); }
if (rh_stock_drink_ready($pdo)) { $cols[] = 'volume_ml'; }

$src = (string)file_get_contents($root . '/admin/stock-ingredients.php');
ok('page: grid fields are name, category, supplier, reorder point, par level only',
    strpos($src, "return ['name', 'category', 'preferred_supplier_id', 'reorder_point', 'par_level'];") !== false);
ok('page: update and grid_save share rh_stock_item_read_input + rh_stock_item_write',
    substr_count($src, 'rh_stock_item_read_input($pdo, ') === 2 && substr_count($src, 'rh_stock_item_write($pdo, ') === 2);

$hx = strtoupper(bin2hex(random_bytes(3)));
$nA = "ZZGS $hx Alpha"; $nB = "ZZGS $hx Bravo"; $nC = "ZZGS $hx Charlie";
$seed = [
    "INSERT INTO stock_ingredients (name, category, unit, current_quantity, cost_per_unit, min_quantity, reorder_point, par_level, yield_percent, notes, lead_time_days, pack_name, pack_size)
        VALUES (" . gs_q($nA) . ", 'ZZGS', 'bottle', 10, 300.1250, 1, 2, 5, 90, 'keep me', 3, 'crate', 24)",
    "INSERT INTO stock_ingredients (name, category, unit, current_quantity, cost_per_unit, min_quantity, reorder_point, par_level)
        VALUES (" . gs_q($nB) . ", 'ZZGS', 'kg', 4, 12.5000, 0, 1, 2)",
    "INSERT INTO stock_ingredients (name, category, unit, current_quantity, cost_per_unit, min_quantity, reorder_point, par_level)
        VALUES (" . gs_q($nC) . ", 'ZZGS', 'each', 0, 0, 0, 0, 0)",
];
$idSql = static fn(string $n): string => "(SELECT id FROM stock_ingredients WHERE name = " . gs_q($n) . ")";
$vars = ['a' => "SELECT id FROM stock_ingredients WHERE name = " . gs_q($nA), 'b' => "SELECT id FROM stock_ingredients WHERE name = " . gs_q($nB),
    'c' => "SELECT id FROM stock_ingredients WHERE name = " . gs_q($nC),
    'ha' => gs_hash_sql($cols, $idSql($nA)), 'hb' => gs_hash_sql($cols, $idSql($nB)), 'hc' => gs_hash_sql($cols, $idSql($nC))];
$verify = ["SELECT name, category, unit, current_quantity, cost_per_unit, min_quantity, reorder_point, par_level, yield_percent, notes, lead_time_days, pack_name, pack_size, preferred_supplier_id
    FROM stock_ingredients WHERE category IN ('ZZGS', 'ZZGS2') OR name LIKE " . gs_q("ZZGS $hx%") . " ORDER BY id"];
$run = static function (array $rows, array $extraSetup = [], array $extraVars = []) use ($seed, $vars, $verify): array {
    return gs_run(['post' => ['action' => 'grid_save', 'rows_json' => json_encode($rows)], 'setup' => array_merge($seed, $extraSetup),
        'vars' => $vars + $extraVars, 'verify' => $verify, 'session_keys' => ['stock_msg', 'stock_err']]);
};
$byName = static function (array $r): array {
    $o = [];
    foreach ((array)(($r['verify'][0] ?? [])) as $row) { $o[(string)$row['name']] = $row; }
    return $o;
};
$untouchedA = static function (array $a): bool {
    return abs((float)$a['current_quantity'] - 10) < 0.000001 && abs((float)$a['cost_per_unit'] - 300.125) < 0.00001
        && abs((float)$a['yield_percent'] - 90) < 0.001 && $a['notes'] === 'keep me' && (int)$a['lead_time_days'] === 3
        && $a['pack_name'] === 'crate' && abs((float)$a['pack_size'] - 24) < 0.0001 && abs((float)$a['min_quantity'] - 1) < 0.000001;
};

// 1. Three rows saved at once.
$r = $run([
    ['id' => '{a}', '_row_hash' => '{ha}', 'category' => 'ZZGS2', 'par_level' => '6.5'],
    ['id' => '{b}', '_row_hash' => '{hb}', 'reorder_point' => '1.25', 'par_level' => '12'],
    ['id' => '{c}', '_row_hash' => '{hc}', 'name' => "ZZGS $hx Charlie Two", 'preferred_supplier_id' => ''],
]);
$j = (array)($r['json'] ?? []);
$v = $byName($r);
ok('3 rows: saved, rolled back after', gs_clean($r) && !empty($j['ok']) && (int)($j['saved'] ?? 0) === 3, json_encode([$j, $r['raw'] ?? null]));
ok('  row 1 category + par level saved', ($v[$nA]['category'] ?? '') === 'ZZGS2' && abs((float)($v[$nA]['par_level'] ?? 0) - 6.5) < 0.000001, json_encode($v[$nA] ?? null));
ok('  row 1 fields the grid does not show kept (yield, notes, lead time, pack, minimum), quantity and cost unchanged', isset($v[$nA]) && $untouchedA($v[$nA]), json_encode($v[$nA] ?? null));
ok('  row 2 reorder point + par level saved', abs((float)($v[$nB]['reorder_point'] ?? 0) - 1.25) < 0.000001 && abs((float)($v[$nB]['par_level'] ?? 0) - 12) < 0.000001, json_encode($v[$nB] ?? null));
ok('  row 3 renamed', isset($v["ZZGS $hx Charlie Two"]) && !isset($v[$nC]), json_encode(array_keys($v)));
ok('  the page flash says 3 stock items saved', (string)($r['session']['stock_msg'] ?? '') === '3 stock items saved from the grid.', json_encode($r['session'] ?? null));

// 2. Stale: someone changed row 2 after the grid was opened -> nothing saved, row 2 named.
$r0 = gs_run(['post' => ['action' => 'none'], 'setup' => $seed, 'vars' => $vars, 'verify' => [gs_hash_sql($cols, $idSql($nB))]]);
$hB0 = (string)(array_values((array)(($r0['verify'][0] ?? [])[0] ?? []))[0] ?? '');
ok('hash of row 2 read (rolled back)', gs_clean($r0) && strlen($hB0) === 32, json_encode([$r0['verify'] ?? null, $r0['raw'] ?? null]));
$r = $run([
    ['id' => '{a}', '_row_hash' => '{ha}', 'par_level' => '8'],
    ['id' => '{b}', '_row_hash' => $hB0, 'par_level' => '13'],
], ["UPDATE stock_ingredients SET par_level = 9 WHERE name = " . gs_q($nB)]);
$j = (array)($r['json'] ?? []);
$v = $byName($r);
ok('stale row: refused, nothing saved', gs_clean($r) && empty($j['ok']) && (int)($j['saved'] ?? -1) === 0, json_encode([$j, $r['raw'] ?? null]));
ok('  the refused row is named with the stale message', count((array)($j['refused'] ?? [])) === 1 && strpos((string)$j['refused'][0], $nB . ': This stock item was changed by someone else') === 0, json_encode($j));
ok('  row 1 NOT saved either (all or none)', abs((float)($v[$nA]['par_level'] ?? 0) - 5) < 0.000001, json_encode($v[$nA] ?? null));
ok('  row 2 keeps the other person\'s 9', abs((float)($v[$nB]['par_level'] ?? 0) - 9) < 0.000001, json_encode($v[$nB] ?? null));
ok('  no page flash on a refusal', (string)($r['session']['stock_msg'] ?? '') === '', json_encode($r['session'] ?? null));

// 3. Invalid values: every refused row is named, nothing saved.
$r = $run([
    ['id' => '{a}', '_row_hash' => '{ha}', 'par_level' => '7'],
    ['id' => '{b}', '_row_hash' => '{hb}', 'par_level' => '-5'],
    ['id' => '{c}', '_row_hash' => '{hc}', 'preferred_supplier_id' => '999999999'],
]);
$j = (array)($r['json'] ?? []);
$v = $byName($r);
ok('invalid rows: refused, nothing saved', gs_clean($r) && empty($j['ok']) && abs((float)($v[$nA]['par_level'] ?? 0) - 5) < 0.000001, json_encode([$j, $v[$nA] ?? null]));
ok('  both bad rows named with the Edit form\'s reasons', count((array)($j['refused'] ?? [])) === 2
    && strpos((string)$j['refused'][0], $nB . ': Minimum, reorder point and par level must be numbers of 0 or more.') === 0
    && strpos((string)$j['refused'][1], $nC . ': The selected supplier no longer exists.') === 0, json_encode($j));

// 4. A duplicate name (the Edit form's own check) and an archived item.
$r = $run([
    ['id' => '{b}', '_row_hash' => '{hb}', 'name' => $nA],
    ['id' => '{c}', '_row_hash' => '{hc}', 'par_level' => '1'],
], ["UPDATE stock_ingredients SET is_archived = 1 WHERE name = " . gs_q($nC)]);
$j = (array)($r['json'] ?? []);
$v = $byName($r);
ok('duplicate name + archived item: refused, both named', gs_clean($r) && empty($j['ok']) && count((array)($j['refused'] ?? [])) === 2
    && strpos((string)$j['refused'][0], $nB . ': A ingredient called') === 0 && strpos((string)$j['refused'][1], $nC . ': it is archived') === 0, json_encode($j));
ok('  row 2 keeps its name', isset($v[$nB]), json_encode(array_keys($v)));

// 5. Fields the grid cannot change (quantity, cost, unit) are refused before anything is read.
foreach (['current_quantity' => '99', 'cost_per_unit' => '1', 'unit' => 'g'] as $bad => $val) {
    $r = $run([['id' => '{a}', '_row_hash' => '{ha}', $bad => $val]]);
    $j = (array)($r['json'] ?? []);
    $v = $byName($r);
    ok("field $bad refused, nothing saved", gs_clean($r) && empty($j['ok']) && strpos((string)(($j['errors'] ?? [])[0] ?? ''), 'a field the grid cannot change') !== false
        && isset($v[$nA]) && $untouchedA($v[$nA]), json_encode([$j, $v[$nA] ?? null]));
}

// 6. Bad posts: no hash, not a list, a bad token.
$r = $run([['id' => '{a}', 'par_level' => '7']]);
ok('a row without its hash: refused', gs_clean($r) && empty(($r['json'] ?? [])['ok']) && strpos((string)((($r['json'] ?? [])['errors'] ?? [])[0] ?? ''), 'not sent correctly') !== false, json_encode($r['json'] ?? $r['raw'] ?? null));
$r = gs_run(['post' => ['action' => 'grid_save', 'rows_json' => '{"x":1}'], 'setup' => $seed, 'verify' => $verify]);
ok('rows_json that is not a list: refused', gs_clean($r) && empty(($r['json'] ?? [])['ok']) && strpos((string)((($r['json'] ?? [])['errors'] ?? [])[0] ?? ''), 'not sent correctly') !== false, json_encode($r['json'] ?? $r['raw'] ?? null));
$r = gs_run(['post' => ['action' => 'grid_save', 'rows_json' => '[]', 'csrf_token' => 'bad'], 'setup' => $seed]);
ok('a bad security token: refused', gs_clean($r) && strpos((string)((($r['json'] ?? [])['errors'] ?? [])[0] ?? ''), 'Security token invalid') !== false, json_encode($r['json'] ?? $r['raw'] ?? null));

// Nothing left behind.
$left = (int)$pdo->query("SELECT COUNT(*) FROM stock_ingredients WHERE name LIKE " . gs_q("ZZGS $hx%"))->fetchColumn();
ok('no ZZGS stock items left behind', $left === 0, (string)$left);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
