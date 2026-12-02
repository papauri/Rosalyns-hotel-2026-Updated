<?php
/**
 * Receive sheet view (SHEET_VIEW_PLAN S9). Usage: php scripts/tests/stock_receiving_grid.php
 *
 * Proves a delivery typed in the grid is received by the EXISTING receive, with nothing left behind:
 *   1. the REAL purchase-orders.php renders the two ZZT order lines in #rcGridData next to its receive inputs (rolled back)
 *   2. the REAL admin/js/po-receive-grid.js (scripts/tests/stock_receiving_grid_js.mjs) is told: A 1 crate at 126,000 a
 *      crate (order 120,000), B 12 kg (2 over, with a note) expiring 2031-01-01. "Receive stock" shows the review list
 *      first (both quantities and A's new price), then the form sends lines_json made by the page's own rcPackLines;
 *      the same values typed straight into the inputs send the identical lines_json
 *   3. List view at 768px+ also shows the review list; a phone keeps the old question; a bad expiry stops in the grid
 *   4. that lines_json posted to the REAL receive: batches, costs, over-delivery note, order status, and ONE value
 *      change log row for A's price (5,000.0000 -> 5,250.0000 a bottle), all inside the rolled-back transaction
 *   5. the same delivery with no over-delivery note is refused: nothing received, no log row
 *   6. a partial delivery at the order price: received, no log row
 * Every page run is one rolled-back transaction; at the end no ZZT item, order, batch or log row is left.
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
$tag = 'ZZT RG ' . $run . ' ';
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rh_receive_grid_' . $run;
$dump = $tmp . '.html';
$case = $tmp . '.json';
$logMax = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM admin_activity_log')->fetchColumn();

$harnessRun = function (array $post, array $extra = []) use ($harness): array {
    $cfg = base64_encode(json_encode(['post' => $post] + $extra));
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harness) . ' scripts/tests/stock_receiving_grid_child.php ' . escapeshellarg($cfg) . ' 2>&1');
    $res = ['error' => 'no result', 'raw' => substr((string)$out, -900), 'rolled_back' => false];
    if (preg_match('/@@RESULT@@(.*)$/m', (string)$out, $mm)) { $x = json_decode($mm[1], true); if (is_array($x)) { $res = $x; } }
    return $res;
};
$safe = function (array $r, string $label): void {
    check(!empty($r['rolled_back']) && empty($r['leak']) && empty($r['marker_lost']), "$label: ran and rolled back", json_encode($r['raw'] ?? $r));
};
$js = function (array $c) use ($dump, $case): ?array {
    file_put_contents($case, json_encode($c));
    $o = json_decode((string)shell_exec('node ' . escapeshellarg(__DIR__ . '/stock_receiving_grid_js.mjs') . ' ' . escapeshellarg($dump) . ' ' . escapeshellarg($case) . ' 2>&1'), true);
    return is_array($o) ? $o : null;
};
$vBatch = "SELECT RIGHT(i.name, 1) AS t, ROUND(b.quantity_received, 6) AS q, ROUND(b.cost_per_unit, 4) AS cost, b.expiry_date AS exp, ROUND(i.current_quantity, 6) AS on_hand FROM stock_batches b INNER JOIN stock_ingredients i ON i.id = b.ingredient_id WHERE i.name LIKE '$tag%' ORDER BY i.name, b.id";
$vLine = "SELECT RIGHT(description, 1) AS t, ROUND(received_qty, 6) AS rq, ROUND(COALESCE(over_received_qty, 0), 6) AS oq, COALESCE(over_note, '') AS note FROM stock_purchase_order_items WHERE description LIKE '$tag%' ORDER BY description";
$vPo = "SELECT status FROM stock_purchase_orders WHERE reference = 'ZZTRG$run'";
$vLog = "SELECT details FROM admin_activity_log WHERE id > $logMax AND action = 'value_change' AND details LIKE '%ZZT RG $run%'";
$byT = static function ($rows): array { $o = []; foreach ((array)$rows as $r) { $o[$r['t']][] = $r; } return $o; };

// 1. The page
$r = $harnessRun(['scenario' => 'view', 'run' => $run], ['dump_html' => $dump, 'grep' => ['id="rcGridData"', 'js/po-receive-grid.js', 'id="rcReceiveBtn"', 'id="receiveForm"', 'class="po-receive-wrap"']]);
$safe($r, 'Order page');
foreach (['id="rcGridData"', 'js/po-receive-grid.js', 'id="rcReceiveBtn"', 'id="receiveForm"', 'class="po-receive-wrap"'] as $n) { check(!empty($r['found'][$n]), "Order page prints $n"); }
$html = is_file($dump) ? (string)file_get_contents($dump) : '';
$data = null;
if (preg_match('#<script type="application/json" id="rcGridData">(.*?)</script>#s', $html, $mm)) { $data = json_decode($mm[1], true); }
$L = [];
foreach ((array)($data['rows'] ?? []) as $row) {
    if (strpos((string)$row['name'], $tag) === 0) { $L[substr(explode(' (', (string)$row['name'])[0], -1)] = $row; }
}
check(count($L) === 2 && (float)($L['A']['pack'] ?? 0) === 24.0 && ($L['A']['unit_cost'] ?? '') === '5000.0000' && abs((float)($L['A']['out'] ?? 0) - 48) < 0.0005
    && (float)($L['B']['pack'] ?? -1) === 0.0 && ($L['B']['unit_cost'] ?? '') === '7.5000' && abs((float)($L['B']['out'] ?? 0) - 10) < 0.0005,
    'Grid data: A 48 bottles (2 crates of 24) at 5,000.0000; B 10 kg at 7.5000', json_encode($L));

$gridPost = null;
if (count($L) === 2) {
    $a = (string)$L['A']['id']; $b = (string)$L['B']['id'];
    $swap = [$a => '@A', $b => '@B'];
    $direct = [$a => ['q' => '1', 'c' => '126000'], $b => ['q' => '12', 'n' => 'Supplier sent extra', 'e' => '2031-01-01']];
    $changes = [
        ['id' => (int)$a, 'key' => 'q', 'old' => 2, 'new' => 1],
        ['id' => (int)$a, 'key' => 'c', 'old' => 120000, 'new' => '126000.0000'],
        ['id' => (int)$b, 'key' => 'q', 'old' => 10, 'new' => 12],
        ['id' => (int)$b, 'key' => 'n', 'old' => '', 'new' => 'Supplier sent extra'],
        ['id' => (int)$b, 'key' => 'e', 'old' => '', 'new' => '2031-01-01'],
    ];

    // 2. The grid file
    $o = $js(['changes' => $changes, 'direct' => $direct, 'mode' => 'grid']);
    $rows = (array)($o['rows'] ?? []);
    check(($rows[$a]['q'] ?? null) === 2 && ($rows[$a]['q_in'] ?? '') === 'crates' && ($rows[$a]['c'] ?? null) === 120000 && ($rows[$a]['c_in'] ?? '') === 'per crate'
        && ($rows[$b]['q'] ?? null) === 10 && ($rows[$b]['c'] ?? null) === 7.5, 'Grid file: starts from the page\'s inputs (A 2 crates at 120,000 a crate, B 10 kg at 7.50)', json_encode($rows));
    $rv = (array)($o['review'] ?? []);
    $fields = array_map(static fn($c) => [substr(explode(' (', (string)$c['item'])[0], -1), (string)$c['field'], (string)$c['old'], (string)$c['new'], !empty($c['price'])], $rv);
    check(!empty($o['blockedFirst']) && $fields === [
            ['A', 'Receive now (crates)', '2', '1', false],
            ['A', 'Price per crate on invoice', '120000', '126000', true],
            ['B', 'Receive now (kg), more than outstanding', '10', '12', false],
        ], 'Grid file: Receive stock opens the review list first: both quantities and A\'s new price (B\'s unchanged price not listed)', json_encode([$o['blockedFirst'] ?? null, $fields]));
    check(!empty($o['sent']), 'Grid file: the review list\'s Save sends the form', json_encode($o));
    $notes = array_map(static fn($c) => (string)($c['note'] ?? ''), $rv);
    check($notes === ['', '', 'Expiry 2031-01-01; Over-delivery note: Supplier sent extra'],
        'Grid file: the review list also shows the expiry date and the over-delivery note (LATER 16)', json_encode($notes));
    $gridPost = (array)($o['gridPost'] ?? []);
    check($gridPost !== [] && $gridPost === (array)($o['directPost'] ?? null), 'Grid file: the form sends the same lines_json as the same values typed in List view', json_encode([$gridPost, $o['directPost'] ?? null]));
    $ld = (array)($o['listDom'] ?? []);
    check(($ld[$a]['q'] ?? '') === '1' && ($ld[$a]['c'] ?? '') === '126000' && ($ld[$b]['e'] ?? '') === '2031-01-01' && ($ld[$b]['n'] ?? '') === 'Supplier sent extra',
        'Grid file: switching to List view puts the grid\'s values into the inputs', json_encode($ld));
    $bk = (array)($o['back'] ?? []);
    check(($bk[$a]['q'] ?? null) === 1 && ($bk[$a]['c'] ?? null) === 126000 && ($bk[$b]['n'] ?? '') === 'Supplier sent extra',
        'Grid file: back to Grid view, the inputs come back unchanged', json_encode($bk));
    foreach ($gridPost as $k => $row) { $gridPost[$k]['id'] = $swap[(string)$row['id']] ?? $row['id']; }

    // 3. Other paths
    $o = $js(['changes' => [], 'direct' => $direct, 'mode' => 'list']);
    check(!empty($o['blockedFirst']) && count((array)($o['review'] ?? [])) === 3 && !empty($o['sent']), 'List view (768px+): the same review list before the form is sent', json_encode($o));
    $o = $js(['changes' => $changes, 'direct' => $direct, 'mode' => 'grid', 'wanted' => false]);
    check(empty($o['blockedFirst']) && empty($o['review']), 'Phone: no review list, the page\'s own question as before', json_encode([$o['blockedFirst'] ?? null, $o['review'] ?? null]));
    $badExp = $changes;
    $badExp[4]['new'] = '31/12/2031';
    $o = $js(['changes' => $badExp, 'direct' => [], 'mode' => 'grid']);
    check(!empty($o['blockedFirst']) && empty($o['review']) && empty($o['sent']) && strpos((string)($o['note'] ?? ''), 'YYYY-MM-DD') !== false,
        'Grid file: a bad expiry date stops in the grid with a message, nothing sent', json_encode($o));

    // LATER 14: the review lists a price change exactly when the save logs one (PHP's rounding, odd pack sizes).
    // 2.001 a crate of 12: PHP round(2.001 / 12, 4) = 0.1668 (plain JS rounding gave 0.1667).
    $odd = [['id' => (int)$a, 'key' => 'q', 'old' => 2, 'new' => 1], ['id' => (int)$a, 'key' => 'c', 'old' => 120000, 'new' => '2.001']];
    foreach (['0.1668' => false, '0.1667' => true] as $uc => $listed) {
        $phpSays = number_format(round(2.001 / 12, 4), 4, '.', '') !== $uc;
        $o = $js(['changes' => $odd, 'direct' => [], 'mode' => 'grid', 'patch' => [$a => ['unit_cost' => (string)$uc, 'pack' => 12]]]);
        $priced = array_values(array_filter((array)($o['review'] ?? []), static fn($c) => !empty($c['price'])));
        check($phpSays === $listed && (count($priced) === 1) === $listed,
            "Price check matches the save: 2.001 a crate of 12 vs order $uc a unit " . ($listed ? 'is listed' : 'is not listed'), json_encode([$phpSays, $priced]));
    }

    // LATER 13/15: an input the browser refuses shows List view for now (never stored), with the browser's message; nothing sent.
    $o = $js(['changes' => $changes, 'direct' => [], 'mode' => 'grid', 'invalid' => true]);
    check(empty($o['sent']) && ($o['shown'] ?? null) === ['list'] && (int)($o['reported'] ?? 0) === 1,
        'An invalid input: List view shown for now (not stored), the browser\'s message, nothing sent', json_encode([$o['sent'] ?? null, $o['shown'] ?? null, $o['reported'] ?? null]));
}

// 4. The grid's lines_json posted to the real receive
if ($gridPost) {
    $r = $harnessRun(['scenario' => 'post', 'run' => $run, 'lines' => json_encode($gridPost)], ['verify' => [$vBatch, $vLine, $vPo, $vLog], 'session_keys' => ['stock_msg', 'stock_err']]);
    $safe($r, 'Receive from the grid');
    check(empty($r['session']['stock_err']) && stripos((string)($r['session']['stock_msg'] ?? ''), 'received') !== false, 'Receive from the grid: saved, no error', json_encode($r['session'] ?? null));
    $B = $byT($r['verify'][0] ?? []);
    check(count($B['A'] ?? []) === 1 && abs((float)$B['A'][0]['q'] - 24) < 0.0005 && abs((float)$B['A'][0]['cost'] - 5250) < 0.0001
        && count($B['B'] ?? []) === 1 && abs((float)$B['B'][0]['q'] - 12) < 0.0005 && abs((float)$B['B'][0]['cost'] - 7.5) < 0.0001 && (string)$B['B'][0]['exp'] === '2031-01-01',
        'Receive from the grid: A 24 bottles at 5,250 (126,000 a crate), B 12 kg at 7.50 expiring 2031-01-01', json_encode($B));
    $Ln = $byT($r['verify'][1] ?? []);
    check(abs((float)($Ln['A'][0]['rq'] ?? 0) - 24) < 0.0005 && abs((float)($Ln['B'][0]['rq'] ?? 0) - 12) < 0.0005 && abs((float)($Ln['B'][0]['oq'] ?? 0) - 2) < 0.0005
        && strpos((string)($Ln['B'][0]['note'] ?? ''), 'Supplier sent extra') !== false, 'Receive from the grid: lines received, B flagged 2 over with the note', json_encode($Ln));
    check((string)($r['verify'][2][0]['status'] ?? '') === 'partial', 'Receive from the grid: order is partly received (A has 1 crate to come)', json_encode($r['verify'][2] ?? null));
    $Lg = (array)($r['verify'][3] ?? []);
    check(count($Lg) === 1 && strpos((string)$Lg[0]['details'], '5000') !== false && strpos((string)$Lg[0]['details'], '5250') !== false,
        'Receive from the grid: one value change log row for A\'s invoice price (5,000 -> 5,250 a bottle), none for B', json_encode($Lg));
}

// 5. Over-delivery without a note: all or none
$noNote = [['id' => '@A', 'q' => '1', 'qi' => 'pack', 'c' => '126000', 'ci' => 'pack', 'e' => '', 'n' => ''], ['id' => '@B', 'q' => '12', 'qi' => 'unit', 'c' => '7.5', 'ci' => 'unit', 'e' => '', 'n' => '']];
$r = $harnessRun(['scenario' => 'post', 'run' => $run, 'lines' => json_encode($noNote)], ['verify' => [$vBatch, $vLine, $vLog], 'session_keys' => ['stock_msg', 'stock_err']]);
$safe($r, 'Over-delivery without a note');
check(stripos((string)($r['session']['stock_err'] ?? ''), 'over-delivery note') !== false && empty($r['session']['stock_msg']), 'Over-delivery without a note: refused', json_encode($r['session'] ?? null));
$Ln = $byT($r['verify'][1] ?? []);
check(count((array)($r['verify'][0] ?? [])) === 0 && (float)($Ln['A'][0]['rq'] ?? -1) === 0.0 && count((array)($r['verify'][2] ?? [])) === 0,
    'Over-delivery without a note: nothing received (not even A), no log row', json_encode($r['verify'] ?? null));

// 6. Part of the order at the order price
$part = [['id' => '@A', 'q' => '1', 'qi' => 'pack', 'c' => '120000', 'ci' => 'pack', 'e' => '', 'n' => ''], ['id' => '@B', 'q' => '4', 'qi' => 'unit', 'c' => '7.5', 'ci' => 'unit', 'e' => '', 'n' => '']];
$r = $harnessRun(['scenario' => 'post', 'run' => $run, 'lines' => json_encode($part)], ['verify' => [$vLine, $vPo, $vLog], 'session_keys' => ['stock_msg', 'stock_err']]);
$safe($r, 'Partial delivery');
$Ln = $byT($r['verify'][0] ?? []);
check(empty($r['session']['stock_err']) && abs((float)($Ln['A'][0]['rq'] ?? 0) - 24) < 0.0005 && abs((float)($Ln['B'][0]['rq'] ?? 0) - 4) < 0.0005
    && (string)($r['verify'][1][0]['status'] ?? '') === 'partial', 'Partial delivery: A 24 bottles and B 4 kg received, order partly received', json_encode([$r['session'] ?? null, $r['verify'] ?? null]));
check(count((array)($r['verify'][2] ?? [])) === 0, 'Partial delivery: prices as ordered, so no log row', json_encode($r['verify'][2] ?? null));

// Static
$src = (string)file_get_contents('admin/js/po-receive-grid.js');
check(strpos($src, 'fetch(') === false && strpos($src, 'XMLHttpRequest') === false && strpos($src, '.submit(') === false, 'Grid file never posts by itself (only the form\'s own Receive)');
check(strpos($src, 'rowIndex') === false && strpos($src, '[k]') === false, 'Grid file keys lines by id, not by row position');

// Nothing left behind (a second look from this connection)
$left = (int)$pdo->query("SELECT COUNT(*) FROM stock_ingredients WHERE name LIKE '$tag%'")->fetchColumn()
    + (int)$pdo->query("SELECT COUNT(*) FROM stock_purchase_orders WHERE reference = 'ZZTRG$run'")->fetchColumn()
    + (int)$pdo->query("SELECT COUNT(*) FROM stock_purchase_order_items WHERE description LIKE '$tag%'")->fetchColumn();
check($left === 0, 'Rollback: no test items, orders or lines left', (string)$left);
$logs = $pdo->prepare('SELECT COUNT(*) FROM admin_activity_log WHERE id > ? AND (details LIKE ? OR details LIKE ?)');
$logs->execute([$logMax, '%ZZT RG ' . $run . '%', '%ZZTRG' . $run . '%']);
check((int)$logs->fetchColumn() === 0, 'Rollback: no log rows left');

@unlink($dump);
@unlink($case);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
