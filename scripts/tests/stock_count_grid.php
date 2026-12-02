<?php
/**
 * Stock count sheet view (SHEET_VIEW_PLAN S2). Usage: php scripts/tests/stock_count_grid.php
 *
 * Through the REAL page in scripts/tests/page_harness.php (one outer transaction, rolled back; nothing is left behind):
 *   - an opening count saved through the 50-line packer (lines_json, as the grid's values reach it): the changed unit
 *     cost is saved and logged old -> new once (System Logs); a cost typed back as the same value (50 = 50.0000) is not
 *   - a regular count logs no unit cost
 *   - the page prints the grid data, editable on a draft and read-only (grey) on an approved count
 * Static: the grid file types into the list's inputs and never posts; the cost log is written before the commit.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
chdir(dirname(__DIR__, 2));
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once __DIR__ . '/../../config/database.php';

$pass = 0; $fail = 0;
function ok(string $l): void { global $pass; $pass++; echo "PASS $l\n"; }
function bad(string $l, string $d = ''): void { global $fail; $fail++; echo "FAIL $l" . ($d !== '' ? ": $d" : '') . "\n"; }
function check(bool $c, string $l, string $d = ''): bool { $c ? ok($l) : bad($l, $d); return $c; }
function near($a, float $b, float $eps = 0.00006): bool { return $a !== null && abs((float)$a - $b) < $eps; }

$harness = __DIR__ . '/page_harness.php';
$run = strtoupper(bin2hex(random_bytes(3)));
$verify = [
    "SELECT i.name AS nm, scl.actual_quantity AS a, scl.cost_per_unit AS c FROM stock_count_lines scl INNER JOIN stock_counts sc ON sc.id = scl.count_id INNER JOIN stock_ingredients i ON i.id = scl.ingredient_id WHERE sc.reference LIKE '20991231-GC{$run}%' ORDER BY scl.id",
    "SELECT action, details FROM admin_activity_log WHERE details LIKE '%ZZT GC $run %' ORDER BY id",
];
$scenario = function (string $name, array $grep = []) use ($harness, $run, $verify): array {
    $cfg = base64_encode(json_encode(['post' => ['run' => $run, 'scenario' => $name], 'verify' => $verify, 'grep' => $grep]));
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harness) . ' scripts/tests/stock_count_grid_child.php ' . escapeshellarg($cfg) . ' 2>&1');
    $res = ['error' => 'no result', 'raw' => substr((string)$out, -900), 'rolled_back' => false];
    if (preg_match('/@@RESULT@@(.*)$/m', (string)$out, $mm)) { $x = json_decode($mm[1], true); if (is_array($x)) { $res = $x; } }
    return $res;
};
$safe = function (array $r, string $label): void {
    check(!empty($r['rolled_back']) && empty($r['leak']) && empty($r['marker_lost']), "$label: ran and rolled back", json_encode($r['raw'] ?? $r));
};

$r = $scenario('opening_cost');
$safe($r, 'Opening count save');
$L = $r['verify'][0] ?? [];
$G = $r['verify'][1] ?? [];
check(count($L) === 2 && near($L[0]['a'] ?? null, 5) && near($L[1]['a'] ?? null, 3), 'Opening: both readings saved through lines_json', json_encode($L));
check(near($L[0]['c'] ?? null, 123.4567) && near($L[1]['c'] ?? null, 50), 'Opening: the changed unit cost is saved to 4 decimals, the other kept', json_encode($L));
check(count($G) === 1, 'Opening: exactly one cost change logged (50 -> 50.0000 is no change)', json_encode($G));
$d = (string)($G[0]['details'] ?? '');
check(strpos($d, 'ZZT GC ' . $run . ' A') !== false && strpos($d, '100') !== false && strpos($d, '123.4567') !== false && stripos($d, 'unit cost') !== false,
    'Opening: the log names the item, the field and old -> new', $d);

$r = $scenario('regular_cost');
$safe($r, 'Regular count save');
$L = $r['verify'][0] ?? [];
check(count($L) === 2 && near($L[0]['a'] ?? null, 5) && near($L[0]['c'] ?? null, 100), 'Regular: reading saved, cost unchanged', json_encode($L));
check(count($r['verify'][1] ?? []) === 0, 'Regular: no unit cost log', json_encode($r['verify'][1] ?? null));

$needles = ['id="scGridData"', '"readOnly":false', 'id="scViewBar"', 'js/stock-count-grid.js', '"opening":false'];
$r = $scenario('render_draft', $needles);
$safe($r, 'Draft page');
foreach ($needles as $n) {
    check(!empty($r['found'][$n]), "Draft page prints $n", json_encode($r['found'] ?? null));
}
$r = $scenario('render_approved', ['id="scGridData"', '"readOnly":true']);
$safe($r, 'Approved page');
check(!empty($r['found']['id="scGridData"']) && !empty($r['found']['"readOnly":true']), 'Approved count: the grid data is read-only', json_encode($r['found'] ?? null));

// Static: the grid never posts; the cost log sits inside the save's transaction.
$js = (string)file_get_contents('admin/js/stock-count-grid.js');
check(strpos($js, 'fetch(') === false && strpos($js, 'XMLHttpRequest') === false && strpos($js, '.submit(') === false, 'Grid file never posts by itself');
check(strpos($js, "['input', 'change']") !== false && strpos($js, 'applyStockLineFilters') !== false, 'Grid writes into the list inputs with the same events as typing');
$pg = (string)file_get_contents('admin/stock-count.php');
$fn = substr($pg, (int)strpos($pg, 'function scSaveCountLines'), 30000);
$pLog = strpos($fn, 'rh_value_log_record(');
$pCommit = strpos($fn, '$pdo->commit()');
check($pLog !== false && $pCommit !== false && $pLog < $pCommit && strpos($fn, 'beginTransaction') < $pLog, 'Cost log is written inside the save transaction, before the commit');
// A database error is never shown raw (PDOException is a RuntimeException): logged, plain message (LATER 2026-11-30).
$sub = substr($pg, (int)strpos($pg, "if (\$action === 'submit_count')"), 1200);
check(strpos($sub, 'catch (PDOException') !== false && strpos($sub, 'catch (PDOException') < strpos($sub, 'catch (RuntimeException'), 'Submit: a database error during the save is not turned into a shown message');
check(strpos($pg, '$e instanceof RuntimeException && !($e instanceof PDOException)') !== false && strpos($pg, "error_log('stock-count: ' . get_class(\$e)") !== false, 'Page errors: a database error is logged and the person sees a plain message');
check(strpos($pg, "'measure_big_name' => (string)\$glm['big'], 'measure_small_name' => (string)\$glm['small']") !== false && strpos($js, 'oneOf(') === false, 'Grid data carries the singular measure names; the grid no longer guesses them from the plural');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
