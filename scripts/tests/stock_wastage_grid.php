<?php
/**
 * Wastage sheet view (SHEET_VIEW_PLAN S7). Usage: php scripts/tests/stock_wastage_grid.php
 *
 * Proves several wastage lines typed in the grid are saved by the EXISTING save, all at once, with nothing left behind:
 *   1. the REAL stock-wastage.php renders four ZZT items in #wsGridData (rolled back)
 *   2. the REAL admin/js/stock-wastage-grid.js (scripts/tests/stock_wastage_grid_js.mjs) is told A 5, B 2.500 (Burnt),
 *      C 4 and D typed back to blank; Save wastage shows the review list first, then the form posts exactly A, B, C
 *   3. those fields are posted to the REAL stock-wastage.php: three wastage rows, stock and FIFO batches moved
 *   4. the same three lines saved one by one (three posts) leave the same batches, stock and costs
 *   5. a bad third line (more than in stock) saves nothing: no wastage row, no stock or batch moved
 * Every page run is one rolled-back transaction; at the end no ZZT item, batch, wastage row or log row is left.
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

$harness = __DIR__ . '/page_harness.php';
$run = strtoupper(bin2hex(random_bytes(3)));
$tag = 'ZZT WG ' . $run . ' ';
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rh_wastage_grid_' . $run;
$dump = $tmp . '.html';
$chg = $tmp . '.json';
$logMax = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM admin_activity_log')->fetchColumn();

$harnessRun = function (array $post, array $extra = []) use ($harness): array {
    $cfg = base64_encode(json_encode(['post' => $post] + $extra));
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harness) . ' scripts/tests/stock_wastage_grid_child.php ' . escapeshellarg($cfg) . ' 2>&1');
    $res = ['error' => 'no result', 'raw' => substr((string)$out, -900), 'rolled_back' => false];
    if (preg_match('/@@RESULT@@(.*)$/m', (string)$out, $mm)) { $x = json_decode($mm[1], true); if (is_array($x)) { $res = $x; } }
    return $res;
};
$safe = function (array $r, string $label): void {
    check(!empty($r['rolled_back']) && empty($r['leak']) && empty($r['marker_lost']), "$label: ran and rolled back", json_encode($r['raw'] ?? $r));
};
$vBatches = "SELECT RIGHT(i.name, 1) AS t, ROUND(i.current_quantity, 6) AS on_hand, b.batch_number AS bn, ROUND(b.quantity_remaining, 6) AS rem FROM stock_batches b INNER JOIN stock_ingredients i ON i.id = b.ingredient_id WHERE i.name LIKE '$tag%' ORDER BY i.name, b.id";
$vWaste = "SELECT RIGHT(i.name, 1) AS t, ROUND(w.quantity, 6) AS q, w.reason AS reason, ROUND(w.wastage_cost, 4) AS cost FROM stock_wastage w INNER JOIN stock_ingredients i ON i.id = w.ingredient_id WHERE i.name LIKE '$tag%' ORDER BY i.name";
$vStock = "SELECT RIGHT(name, 1) AS t, ROUND(current_quantity, 6) AS on_hand FROM stock_ingredients WHERE name LIKE '$tag%' ORDER BY name";
// Batches without their run-specific numbers: item, place in FIFO order, what is left.
$shape = static function ($rows): array {
    $out = []; $n = [];
    foreach ((array)$rows as $r) { $t = (string)$r['t']; $n[$t] = ($n[$t] ?? 0) + 1; $out[$t . $n[$t]] = [(float)$r['on_hand'], (float)$r['rem']]; }
    return $out;
};

// 1. The page
$r = $harnessRun(['scenario' => 'view', 'run' => $run], ['dump_html' => $dump, 'grep' => ['id="wsGridData"', 'js/stock-wastage-grid.js', 'id="wastageSaveBtn"', 'id="wastageForm"']]);
$safe($r, 'Wastage page');
foreach (['id="wsGridData"', 'js/stock-wastage-grid.js', 'id="wastageSaveBtn"', 'id="wastageForm"'] as $n) { check(!empty($r['found'][$n]), "Wastage page prints $n"); }
$html = is_file($dump) ? (string)file_get_contents($dump) : '';
$data = null;
if (preg_match('#<script type="application/json" id="wsGridData">(.*?)</script>#s', $html, $mm)) { $data = json_decode($mm[1], true); }
$mine = [];
foreach ((array)($data['rows'] ?? []) as $row) {
    if (strpos((string)$row['name'], $tag) === 0) { $mine[substr((string)$row['name'], -1)] = $row; }
}
check(count($mine) === 4 && abs((float)($mine['A']['on_hand'] ?? 0) - 10) < 0.0005 && in_array('Burnt', (array)($data['reasons'] ?? []), true),
    'Grid data: the four items with 10 in stock and the page\'s reasons', json_encode($mine));

// 2. The grid file
$lines = null;
if (count($mine) === 4) {
    file_put_contents($chg, json_encode([
        ['id' => $mine['A']['id'], 'key' => 'q', 'old' => null, 'new' => 5],
        ['id' => $mine['B']['id'], 'key' => 'q', 'old' => null, 'new' => '2.500'],
        ['id' => $mine['B']['id'], 'key' => 'reason', 'old' => 'Spoiled', 'new' => 'Burnt'],
        ['id' => $mine['C']['id'], 'key' => 'q', 'old' => null, 'new' => 4.0],
        ['id' => $mine['D']['id'], 'key' => 'q', 'old' => null, 'new' => null],
    ]));
    // Half-cent estimate cases (LATER 20): the browser must round them as PHP's round() does.
    $halfCases = [['q' => '1.005', 'cpu' => 1], ['q' => '0.5', 'cpu' => 2.01], ['q' => '1.115', 'cpu' => 1], ['q' => '3', 'cpu' => 0.335],
        ['q' => '0.125', 'cpu' => 0.1], ['q' => '2.675', 'cpu' => 1], ['q' => '1.5', 'cpu' => 0.03], ['q' => '0.001', 'cpu' => 5]];
    $halfFile = $tmp . '_half.json';
    file_put_contents($halfFile, json_encode($halfCases));
    $js = json_decode((string)shell_exec('node ' . escapeshellarg(__DIR__ . '/stock_wastage_grid_js.mjs') . ' ' . escapeshellarg($dump) . ' ' . escapeshellarg($chg) . ' ' . escapeshellarg($halfFile) . ' 2>&1'), true);
    @unlink($halfFile);
    $wantPer = [];
    $wantCents = 0;
    foreach ($halfCases as $hc) { $e = round((float)$hc['q'] * (float)$hc['cpu'], 2); $wantPer[] = number_format($e, 2, '.', ''); $wantCents += (int)round($e * 100); }
    $gotPer = array_map(static fn($v) => number_format((float)$v, 2, '.', ''), (array)($js['half']['per'] ?? []));
    check($gotPer === $wantPer && number_format((float)($js['half']['total'] ?? -1), 2, '.', '') === number_format($wantCents / 100, 2, '.', ''),
        'Estimate: half cents rounded as PHP rounds them (1.005 -> 1.01, 2.675 -> 2.68), total = the lines as shown', json_encode([$gotPer, $wantPer, $js['half']['total'] ?? null]));
    check(($js['lines'] ?? null) === ['Wastage date: 2026-11-28'], 'Review list shows the wastage date (LATER 16)', json_encode($js['lines'] ?? null));
    $ic = (array)($js['invalidCase'] ?? []);
    check(($ic['reviewOpened'] ?? true) === false && ($ic['shown'] ?? null) === ['list'] && (int)($ic['reported'] ?? 0) === 1,
        'A row the browser refuses: no review list, List view shown for now, the browser\'s message (LATER 13)', json_encode($ic));
    $dc = (array)($js['dupCase'] ?? []);
    check(($dc['shown'] ?? null) === ['list'] && strpos((string)($dc['note'] ?? ''), 'same item is on two lines') !== false,
        'The same item twice: List view for now through show(), not stored as the device\'s choice (LATER 15)', json_encode($dc));
    check(is_array($js) && !empty($js['blockedFirst']) && count((array)($js['review'] ?? [])) === 3, 'Grid file: Save wastage opens the review list with the three lines first', json_encode($js));
    check(!empty($js['sent']), 'Grid file: the review list\'s Save sends the form', json_encode($js));
    $swap = [];
    foreach ($mine as $t => $row) { $swap[(string)$row['id']] = '@' . $t; }
    $p = (array)($js['post'] ?? []);
    $got = [];
    foreach ((array)($p['ingredient_id'] ?? []) as $k => $id) { $got[] = [$swap[(string)$id] ?? $id, $p['quantity'][$k] ?? null, $p['reason'][$k] ?? null]; }
    check($got === [['@A', '5', 'Spoiled'], ['@B', '2.5', 'Burnt'], ['@C', '4', 'Spoiled']], 'Grid file: the form posts A 5, B 2.5 (Burnt), C 4; D (blank) left off', json_encode($got));
    $lr = (array)($js['listRows'] ?? []);
    check(($lr['quantity'] ?? null) === ['5', '2.5', '4'], 'Grid file: switching to List view writes the same three lines into the typed rows', json_encode($lr));
    $back = (array)($js['back'] ?? []);
    check(count($back) === 3 && (float)($back[$mine['B']['id']]['q'] ?? 0) === 2.5 && ($back[$mine['B']['id']]['reason'] ?? '') === 'Burnt',
        'Grid file: back to Grid view, the typed rows come back as the same amounts and reasons', json_encode($back));
    $lines = ['ingredient_id' => array_column($got, 0), 'quantity' => array_column($got, 1), 'reason' => array_column($got, 2)];

    // Estimated cost in the review list (owner 2026-11-29): amount x the item's current cost per unit (5), 2 decimals.
    $cur = (string)($data['currency'] ?? '');
    check($cur !== '' && $cur === (string)getSetting('currency_symbol') && (float)($mine['A']['cpu'] ?? -1) === 5.0,
        'Grid data: carries each item\'s current cost per unit and the hotel currency', json_encode([$cur, $mine['A']['cpu'] ?? null]));
    $wantEst = ['ws-review-est:Estimated cost ' . $cur . ' 25.00', 'ws-review-est:Estimated cost ' . $cur . ' 12.50', 'ws-review-est:Estimated cost ' . $cur . ' 20.00'];
    check(($js['estimates'] ?? null) === $wantEst, 'Review list: each line shows its estimated cost (A 5 x 5 = 25.00, B 2.5 x 5 = 12.50, C 4 x 5 = 20.00)', json_encode($js['estimates'] ?? null));
    $tot = (array)($js['totals'] ?? []);
    check(($tot[0] ?? '') === 'ws-review-total:Estimated total ' . $cur . ' 57.50' && strpos((string)($tot[1] ?? ''), 'ws-review-why:Estimated from each item') === 0
        && strpos((string)($tot[1] ?? ''), 'stock batches used') !== false, 'Review list: total 57.50 at the bottom, labelled an estimate (the saved cost comes from the batches)', json_encode($tot));
    check(($js['swapped']['reviews'] ?? 0) === 2 && ($js['swapped']['added'] ?? -1) === 0,
        'Review list: estimates are matched to each line by item; lines in another order get none (nothing misplaced)', json_encode($js['swapped'] ?? null));
    check(($js['pure'] ?? null) ===['per' => [0.33, 0.01, 0], 'total' => 0.34],
        'Estimate: each line rounded to 2 decimals, total = the lines as shown; a missing cost counts 0', json_encode($js['pure'] ?? null));
}

// 3. All three lines in one save (what the grid sends)
$bulk = null;
if ($lines) {
    $r = $harnessRun(['scenario' => 'post', 'run' => $run, 'lines' => json_encode($lines)], ['verify' => [$vWaste, $vBatches, $vStock], 'session_keys' => ['stock_msg', 'stock_err']]);
    $safe($r, 'Save three lines');
    $W = (array)($r['verify'][0] ?? []);
    check(empty($r['session']['stock_err']) && count($W) === 3, 'Save three lines: three wastage rows, no error', json_encode([$r['session'] ?? null, $W]));
    $byT = [];
    foreach ($W as $w) { $byT[$w['t']] = $w; }
    check(isset($byT['A'], $byT['B'], $byT['C']) && abs((float)$byT['A']['q'] - 5) < 0.0005 && abs((float)$byT['B']['q'] - 2.5) < 0.0005 && $byT['B']['reason'] === 'Burnt',
        'Save three lines: amounts and reasons as typed in the grid', json_encode($W));
    // FIFO: A 5 = 4 at 4 + 1 at 6 = 22; B 2.5 at 4 = 10; C 4 at 4 = 16
    check(abs((float)($byT['A']['cost'] ?? 0) - 22) < 0.01 && abs((float)($byT['B']['cost'] ?? 0) - 10) < 0.01 && abs((float)($byT['C']['cost'] ?? 0) - 16) < 0.01,
        'Save three lines: costed first-expiring batch first (A 22, B 10, C 16)', json_encode($W));
    $bulk = $shape($r['verify'][1] ?? []);
    check(($bulk['A1'] ?? null) === [5.0, 0.0] && ($bulk['A2'] ?? null) === [5.0, 5.0] && ($bulk['B1'] ?? null) === [7.5, 1.5] && ($bulk['C1'] ?? null) === [6.0, 0.0],
        'Save three lines: stock and batches moved (A 5 left: 0 + 5; B 7.5: 1.5 + 6; C 6: 0 + 6)', json_encode($bulk));
    $S = [];
    foreach ((array)($r['verify'][2] ?? []) as $s) { $S[$s['t']] = (float)$s['on_hand']; }
    check(($S['D'] ?? null) === 10.0, 'Save three lines: D (left blank) not touched', json_encode($S));
    $bulkCost = $byT;
}

// 4. The same lines one by one
if ($lines && $bulk !== null) {
    $one = [];
    $costs = [];
    foreach ([0, 1, 2] as $k) {
        $single = ['ingredient_id' => [$lines['ingredient_id'][$k]], 'quantity' => [$lines['quantity'][$k]], 'reason' => [$lines['reason'][$k]]];
        $r = $harnessRun(['scenario' => 'post', 'run' => $run, 'lines' => json_encode($single)], ['verify' => [$vWaste, $vBatches], 'session_keys' => ['stock_err']]);
        $safe($r, 'Save line ' . ($k + 1) . ' alone');
        $t = substr($lines['ingredient_id'][$k], 1);
        foreach ($shape($r['verify'][1] ?? []) as $key => $v) { if ($key[0] === $t) { $one[$key] = $v; } }
        foreach ((array)($r['verify'][0] ?? []) as $w) { $costs[$w['t']] = round((float)$w['cost'], 4); }
    }
    $bulkOwn = array_filter($bulk, static fn($k) => in_array($k[0], ['A', 'B', 'C'], true), ARRAY_FILTER_USE_KEY);
    ksort($one); ksort($bulkOwn);
    check($one === $bulkOwn, 'One by one: the same FIFO batches and stock as the one save', json_encode([$one, $bulkOwn]));
    check($costs === ['A' => round((float)$bulkCost['A']['cost'], 4), 'B' => round((float)$bulkCost['B']['cost'], 4), 'C' => round((float)$bulkCost['C']['cost'], 4)],
        'One by one: the same wastage cost per line', json_encode($costs));
}

// 5. A bad third line: nothing saved
$r = $harnessRun(['scenario' => 'post', 'run' => $run, 'lines' => json_encode(['ingredient_id' => ['@A', '@B', '@C'], 'quantity' => ['5', '2.5', '11'], 'reason' => ['Spoiled', 'Burnt', 'Spoiled']])],
    ['verify' => [$vWaste, $vBatches], 'session_keys' => ['stock_msg', 'stock_err']]);
$safe($r, 'Bad third line');
check(stripos((string)($r['session']['stock_err'] ?? ''), 'exceeds') !== false && empty($r['session']['stock_msg']), 'Bad third line: refused (more than in stock)', json_encode($r['session'] ?? null));
check(count((array)($r['verify'][0] ?? [])) === 0, 'Bad third line: no wastage row saved, not even the two good lines', json_encode($r['verify'][0] ?? null));
$un = $shape($r['verify'][1] ?? []);
check(($un['A1'] ?? null) === [10.0, 4.0] && ($un['A2'] ?? null) === [10.0, 6.0] && ($un['B1'] ?? null) === [10.0, 4.0], 'Bad third line: no stock or batch moved', json_encode($un));

// Static
$src = (string)file_get_contents('admin/js/stock-wastage-grid.js');
check(strpos($src, 'fetch(') === false && strpos($src, 'XMLHttpRequest') === false && strpos($src, '.submit(') === false, 'Grid file never posts by itself (only the form\'s own Save)');
$page = (string)file_get_contents('admin/stock-wastage.php');
check(substr_count($page, '$pdo->beginTransaction()') === 1, 'The save still has its one transaction');

// Nothing left behind (a second look from this connection)
$left = (int)$pdo->query("SELECT COUNT(*) FROM stock_ingredients WHERE name LIKE 'ZZT WG $run %'")->fetchColumn()
    + (int)$pdo->query("SELECT COUNT(*) FROM stock_batches WHERE batch_number LIKE 'ZZT-WG-$run-%'")->fetchColumn();
check($left === 0, 'Rollback: no test items or batches left', (string)$left);
$logs = $pdo->prepare('SELECT COUNT(*) FROM admin_activity_log WHERE id > ? AND details LIKE ?');
$logs->execute([$logMax, '%ZZT WG ' . $run . '%']);
check((int)$logs->fetchColumn() === 0, 'Rollback: no log rows left');

@unlink($dump);
@unlink($chg);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
