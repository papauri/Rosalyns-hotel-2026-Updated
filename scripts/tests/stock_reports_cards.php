<?php
/**
 * Stock Reports: Net quantity change and Quantity used cards in plain words, small units on Adjustments and Projected vs
 * actual, the grid hooks (owner FEATURE 2026-11-30; admin/includes/stock-reports-cards.php).
 * Usage: php scripts/tests/stock_reports_cards.php
 *
 * 1. Wording (no database): "Added 40 bottles, removed 52 bottles: 12 bottles fewer", kg stays kg, the smaller measure
 *    only when every item in a unit shares it.
 * 2. Same figures as before (READ ONLY): for several date ranges the new per-unit net equals the old card's query
 *    (copied below as it was), formatted the old way it gives the same text; added - removed = net; the movements
 *    counted equal the Adjustment entries card. The Usage card's per-unit sums equal the old ones from the page's own query.
 * 3. The page (scripts/tests/page_harness.php, one transaction that is rolled back; fixture rows dated 2001 so nothing
 *    real is in the range): the card lines, Show all, the Δ Qty words with the exact signed figure on hover, the grid scope.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

chdir(dirname(__DIR__, 2));
$root = getcwd();
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once $root . '/config/database.php';
require_once $root . '/admin/includes/stock-reports-cards.php';

$pass = 0; $fail = 0;
function ok(string $l): void { global $pass; $pass++; echo "PASS $l\n"; }
function bad(string $l, string $d = ''): void { global $fail; $fail++; echo "FAIL $l" . ($d !== '' ? ": $d" : '') . "\n"; }
function check(bool $c, string $l, string $d = ''): bool { $c ? ok($l) : bad($l, $d); return $c; }

/* ---------------------------------------------------------------- 1. wording */
$shot = ['measure_big_name' => 'bottle', 'measure_small_name' => 'shot', 'measure_per_big' => '25.0000', 'measure_stock_side' => 'big'];
$glass = ['measure_big_name' => 'bottle', 'measure_small_name' => 'glass', 'measure_per_big' => '5.0000', 'measure_stock_side' => 'big'];
$l = stock_reports_net_line('bottle', ['added' => 40.0, 'removed' => 52.0, 'net' => -12.0, 'measure' => null]);
check($l === ['lead' => 'Added 40 bottles, removed 52 bottles:', 'net' => '12 bottles fewer'], 'Bottles: "Added 40 bottles, removed 52 bottles: 12 bottles fewer"', json_encode($l));
$l = stock_reports_net_line('kg', ['added' => 2.5, 'removed' => 1.0, 'net' => 1.5, 'measure' => null]);
check($l === ['lead' => 'Added 2.5 kg, removed 1 kg:', 'net' => '1.5 kg more'], 'kg stays kg: "Added 2.5 kg, removed 1 kg: 1.5 kg more"', json_encode($l));
$l = stock_reports_net_line('L', ['added' => 0.0, 'removed' => 3.25, 'net' => -3.25, 'measure' => null]);
check($l === ['lead' => 'Nothing added, removed 3.25 L:', 'net' => '3.25 L less'], 'Only removals: "Nothing added, removed 3.25 L: 3.25 L less"', json_encode($l));
$l = stock_reports_net_line('bottle', ['added' => 5.0, 'removed' => 5.0, 'net' => 0.0, 'measure' => null]);
check($l['net'] === 'no change overall', 'In and out the same: "no change overall"', json_encode($l));
check(stock_reports_card_amount(1.0, 'bottle', null) === '1 bottle' && stock_reports_card_amount(1234.5, 'crate', null) === '1,234.5 crates'
    && stock_reports_card_amount(3.0, 'pcs', null) === '3 pcs' && stock_reports_card_amount(2.0, 'box', null) === '2 boxes',
    'Plural only for word units (1 bottle, 1,234.5 crates, 3 pcs, 2 boxes)');
$l = stock_reports_net_line('units', ['added' => 1.0, 'removed' => 0.0, 'net' => 1.0, 'measure' => null]);
check(stock_reports_card_amount(1.0, 'units', null) === '1' && stock_reports_card_amount(2.5, '', null) === '2.5'
    && $l === ['lead' => 'Added 1, nothing removed:', 'net' => '1 more'], 'A blank unit shows just the number ("1", never "1 units")', json_encode($l));
$srSrc = (string)file_get_contents(__DIR__ . '/../../admin/stock-reports.php');
check(strpos($srSrc, "is_string(\$_GET['view'] ?? null)") !== false && strpos($srSrc, "is_string(\$_COOKIE['rh_sr_view'] ?? null)") !== false
    && strpos($srSrc, "(string)(\$_GET['view']") === false, '?view[]= (or an array cookie) is ignored, never a PHP warning');
$l = stock_reports_net_line('bottle', ['added' => 2.24, 'removed' => 0.0, 'net' => 2.24, 'measure' => $shot]);
check($l === ['lead' => 'Added 2 bottles + 6 shots (56 shots), nothing removed:', 'net' => '2 bottles + 6 shots (56 shots) more'], 'A bottle of 25 shots: amounts also in shots', json_encode($l));
$m = stock_reports_unit_measures([['unit' => 'bottle'] + $shot, ['unit' => 'bottle'] + $shot, ['unit' => 'kg']]);
check(($m['bottle']['measure_small_name'] ?? '') === 'shot' && $m['kg'] === null, 'Every bottle item has the same measure: shots used; kg has none');
$m = stock_reports_unit_measures([['unit' => 'bottle'] + $shot, ['unit' => 'bottle'] + $glass, ['unit' => ''] + $shot]);
check($m['bottle'] === null && ($m['units']['measure_small_name'] ?? '') === 'shot', 'Bottles of shots and of glasses mixed: plain bottles (blank unit counts as "units")');
$m = stock_reports_unit_measures([['unit' => 'bottle'] + $shot, ['unit' => 'bottle']]);
check($m['bottle'] === null, 'One bottle item without a measure: plain bottles');

/* ---------------------------------------------------------------- 2. same figures as before (read only) */
$oldNet = static function (PDO $pdo, string $from, string $to): array {
    // The card's query and loop exactly as they were before 2026-11-30.
    $netByUnitStmt = $pdo->prepare("
            SELECT i.unit, COALESCE(SUM(sa.quantity_change), 0) AS net_change
            FROM stock_adjustments sa
            INNER JOIN stock_ingredients i ON i.id = sa.ingredient_id
            WHERE DATE(sa.created_at) BETWEEN ? AND ?
            GROUP BY i.unit
        ");
    $netByUnitStmt->execute([$from, $to]);
    $netByUnit = [];
    foreach ($netByUnitStmt->fetchAll(PDO::FETCH_ASSOC) as $netRow) {
        $netUnit = trim((string)($netRow['unit'] ?? '')) !== '' ? (string)$netRow['unit'] : 'units';
        $netByUnit[$netUnit] = ($netByUnit[$netUnit] ?? 0.0) + (float)$netRow['net_change'];
    }
    return $netByUnit;
};
$today = date('Y-m-d');
$latest = (string)$pdo->query('SELECT COALESCE(DATE(MAX(created_at)), CURDATE()) FROM stock_adjustments')->fetchColumn();
$ranges = [[date('Y-m-d', strtotime('-30 days')), $today], [$latest, $latest], ['2000-01-01', $today], [date('Y-m-d', strtotime($latest . ' -6 days')), $latest]];
$src = (string)file_get_contents($root . '/admin/stock-reports.php');
// Usage card: the page's own Usage query (taken from the page so it cannot drift).
$usageSql = preg_match('/\$tab === \'usage\'\) \{\s*\$st = \$pdo->prepare\("(.*?)"\);/s', $src, $mm) ? strtr($mm[1], ['{$vwSa}' => rh_voided_wastage_sql('sa')]) : '';
check($usageSql !== '', 'The Usage tab query was found in the page');

/** Every range: the new figures against the old card's query and loop. Returns [movements seen, a unit with both in and out, usage rows seen]. */
$compare = static function (string $label) use ($pdo, $ranges, $oldNet, $usageSql): array {
    $sawRows = false; $sawBoth = false; $usageSeen = false;
    foreach ($ranges as [$from, $to]) {
        $old = $oldNet($pdo, $from, $to);
        $new = stock_reports_net_by_unit($pdo, $from, $to);
        $newNet = array_map(static fn(array $u): float => $u['net'], $new);
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM stock_adjustments WHERE DATE(created_at) BETWEEN ? AND ?');
        $cnt->execute([$from, $to]);
        $entries = (int)$cnt->fetchColumn();
        $sumOk = true; $moves = 0;
        foreach ($new as $u) {
            $moves += $u['moves'];
            if (abs(($u['added'] - $u['removed']) - $u['net']) > 0.000001 || $u['added'] < 0 || $u['removed'] < 0) { $sumOk = false; }
            if ($u['added'] > 0.000001 && $u['removed'] > 0.000001) { $sawBoth = true; }
        }
        $sameNums = count($old) === count($newNet) && !array_diff_key($old, $newNet);
        foreach ($old as $k => $v) { if (!isset($newNet[$k]) || abs($newNet[$k] - $v) > 0.0000001) { $sameNums = false; } }
        if ($entries > 0) { $sawRows = true; }
        check($sameNums && stock_reports_by_unit($old, true) === stock_reports_by_unit($newNet, true) && $sumOk && $moves === $entries,
            "$label: Net quantity change $from to $to equals the old card (" . stock_reports_by_unit($old, true) . "), added - removed = net, $entries movement(s) all counted",
            json_encode(['old' => $old, 'new' => $new, 'moves' => $moves]));
        if ($usageSql === '') { continue; }
        $st = $pdo->prepare($usageSql);
        $st->execute([$from, $to]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $usedByUnit = [];
        foreach ($rows as $row) { // the old card's loop
            $usedUnit = trim((string)($row['unit'] ?? '')) !== '' ? (string)$row['unit'] : 'units';
            $usedByUnit[$usedUnit] = ($usedByUnit[$usedUnit] ?? 0.0) + (float)($row['total_used'] ?? 0);
        }
        $newU = stock_reports_used_by_unit(rh_stock_measure_attach($pdo, $rows, 'id'));
        $newUsed = array_map(static fn(array $u): float => $u['used'], $newU);
        $items = array_sum(array_map(static fn(array $u): int => $u['items'], $newU));
        if ($rows) { $usageSeen = true; }
        check(stock_reports_by_unit($usedByUnit) === stock_reports_by_unit($newUsed) && $items === count($rows),
            "$label: Quantity used $from to $to equals the old card (" . stock_reports_by_unit($usedByUnit) . ')', json_encode(['old' => $usedByUnit, 'new' => $newU]));
    }
    return [$sawRows, $sawBoth, $usageSeen];
};

// a) The data as it is (read only).
[$sawRows] = $compare('As it is');
check($sawRows, 'The ranges above held real movements');

// b) Test platform only: the same with sales, wastage and hand changes added on the busiest real day (bottles and kg,
//    both in and out), inside one transaction that is rolled back; then nothing of it is left.
$mixTag = 'ZZT-SRM-' . strtoupper(bin2hex(random_bytes(3)));
if ((string)getSetting('site_is_test_platform') === '1') {
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO stock_ingredients (name, unit, current_quantity, cost_per_unit) VALUES (?, 'bottle', 0, 1000), (?, 'kg', 0, 10)")
            ->execute([$mixTag . ' gin', $mixTag . ' rice']);
        $ins = $pdo->prepare("INSERT INTO stock_adjustments (ingredient_id, quantity_change, cost_at_time, source_type, reason, created_at)
                              SELECT id, ?, cost_per_unit, ?, ?, ? FROM stock_ingredients WHERE name = ?");
        foreach ([['gin', 6, 'stock_in'], ['gin', -2.04, 'pos_order'], ['gin', -1, 'wastage'], ['gin', 0.5, 'void_restore'], ['rice', 3.25, 'manual'], ['rice', -1.125, 'room_service'], ['rice', -0.5, 'variance']] as [$who, $qty, $src2]) {
            $ins->execute([$qty, $src2, $mixTag, $latest . ' 12:00:00', $mixTag . ' ' . $who]);
        }
        [, $sawBoth, $usageSeen] = $compare('With sales and removals added');
        check($sawBoth && $usageSeen, 'That run held units with both increases and decreases, and usage rows');
    } finally {
        $pdo->rollBack();
    }
    $left = $pdo->prepare('SELECT (SELECT COUNT(*) FROM stock_ingredients WHERE name LIKE ?) + (SELECT COUNT(*) FROM stock_adjustments WHERE reason = ?)');
    $left->execute([$mixTag . '%', $mixTag]);
    check((int)$left->fetchColumn() === 0, 'Rolled back: no added item or movement left');
} else {
    echo "SKIP the run with added movements (writes, then rolls back): test platform only\n";
}

/* ---------------------------------------------------------------- 3. the page (rolled back) */
$tag = 'ZZT-SRC-' . strtoupper(bin2hex(random_bytes(3)));
$q = static fn(string $s): string => $pdo->quote($s);
$measured = rh_stock_measure_ready($pdo);
$setup = [
    "INSERT INTO stock_ingredients (name, unit, current_quantity, cost_per_unit" . ($measured ? ', measure_big_name, measure_small_name, measure_per_big, measure_stock_side' : '') . ") VALUES ("
        . $q($tag . ' brandy') . ", 'bottle', 0, 1000" . ($measured ? ", 'bottle', 'shot', 25, 'big'" : '') . ")",
    "INSERT INTO stock_ingredients (name, unit, current_quantity, cost_per_unit) VALUES (" . $q($tag . ' flour') . ", 'kg', 0, 10)",
];
$moves = [['brandy', 40, '2001-01-10 09:00:00'], ['brandy', -52, '2001-01-11 09:00:00'], ['flour', 2.5, '2001-01-10 10:00:00'], ['flour', -1, '2001-01-12 10:00:00']];
for ($k = 1; $k <= 3; $k++) { // three more units so the card has a "Show all"
    $setup[] = "INSERT INTO stock_ingredients (name, unit, current_quantity, cost_per_unit) VALUES (" . $q($tag . " extra $k") . ", 'zzu$k', 0, 1)";
    $moves[] = ["extra $k", 1, '2001-01-13 10:00:00'];
}
foreach ($moves as [$who, $qty, $at]) {
    $setup[] = "INSERT INTO stock_adjustments (ingredient_id, quantity_change, source_type, reason, created_at) SELECT id, $qty, 'manual', " . $q($tag) . ", " . $q($at)
        . " FROM stock_ingredients WHERE name = " . $q($tag . ' ' . $who);
}
$expect = [
    'lines' => 'class="report-analysis__lines"',
    'flour' => 'Added 2.5 kg, removed 1 kg:</span> <strong class="report-analysis__line-net">1.5 kg more</strong>',
    'show all' => '<summary>Show all 5 units</summary>',
    'scope' => 'data-rs-scope="rh.stockReports.sheetView" data-rs-default="grid"',
    'sort' => 'data-sort-value="-52.000000"',
];
if ($measured) {
    $expect['brandy'] = 'Added 40 bottles (1,000 shots), removed 52 bottles (1,300 shots):</span> <strong class="report-analysis__line-net">12 bottles (300 shots) fewer</strong>';
    $expect['delta words'] = 'title="Exact: -52 bottle">&minus;52 bottles (1,300 shots)</span>';
}
$expect['delta plain'] = '+2.500 kg';
$cfg = ['method' => 'GET', 'get' => ['tab' => 'adjustments', 'from' => '2001-01-01', 'to' => '2001-01-31', 'size' => '50'], 'setup' => $setup, 'grep' => array_values($expect)];
$arg = base64_encode(json_encode($cfg));
$out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/tests/page_harness.php') . ' admin/stock-reports.php ' . escapeshellarg($arg) . ' 2>&1');
$h = ['error' => 'no result', 'raw' => substr((string)$out, -800)];
if (preg_match('/@@RESULT@@(.*)$/m', (string)$out, $m)) { $x = json_decode($m[1], true); if (is_array($x)) { $h = $x; } }
check(!empty($h['bytes']) && !empty($h['rolled_back']) && empty($h['leak']) && empty($h['marker_lost']), 'Adjustments tab rendered inside a rolled-back transaction', json_encode(array_diff_key($h, ['found' => 1])));
foreach ($expect as $name => $needle) {
    check(!empty($h['found'][$needle]), "Adjustments page shows: $name", $needle);
}
/* ---------------------------------------------------------------- 4. Grid view loads the whole range (rolled back) */
// 12 more flour movements (19 in all): Table view shows page 1 of 10 rows; Grid view (?view=grid, which the switch
// sends as a cookie) gets every row, so the oldest one (page 2 in Table view) is there and the server pager is not.
$setup2 = $setup;
for ($k = 1; $k <= 12; $k++) {
    $setup2[] = "INSERT INTO stock_adjustments (ingredient_id, quantity_change, source_type, reason, created_at) SELECT id, 0.25, 'manual', " . $q($tag) . ", '2001-01-"
        . sprintf('%02d', 13 + $k) . " 08:00:00' FROM stock_ingredients WHERE name = " . $q($tag . ' flour');
}
$oldest = '2001-01-10 09:00';
$runPage = static function (array $get, array $grep) use ($root, $setup2): array {
    $arg = base64_encode(json_encode(['method' => 'GET', 'get' => $get, 'setup' => $setup2, 'grep' => $grep]));
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/tests/page_harness.php') . ' admin/stock-reports.php ' . escapeshellarg($arg) . ' 2>&1');
    $h = ['error' => 'no result', 'raw' => substr((string)$out, -800)];
    if (preg_match('/@@RESULT@@(.*)$/m', (string)$out, $m)) { $x = json_decode($m[1], true); if (is_array($x)) { $h = $x; } }
    return $h;
};
$base = ['tab' => 'adjustments', 'from' => '2001-01-01', 'to' => '2001-01-31'];
$grep = ['data-sr-full="0" data-sr-more="1"', 'data-sr-full="1" data-sr-more="1"', '<div class="pagination">', $oldest, 'class="sr-grid-cap"'];
$hT = $runPage($base, $grep);
check(!empty($hT['rolled_back']) && empty($hT['leak']) && !empty($hT['found'][$grep[0]]) && !empty($hT['found'][$grep[2]]) && empty($hT['found'][$oldest]),
    'Table view: page 1 only (10 rows), server pager shown, the oldest movement is on page 2', json_encode($hT['found'] ?? $hT));
$hG = $runPage($base + ['view' => 'grid'], $grep);
check(!empty($hG['rolled_back']) && empty($hG['leak']) && !empty($hG['found'][$grep[1]]) && empty($hG['found'][$grep[2]]) && !empty($hG['found'][$oldest]) && empty($hG['found'][$grep[4]]),
    'Grid view: every movement of the range loaded (oldest included), no server pager, no cap note under 2,000', json_encode($hG['found'] ?? $hG));
$hC = $runPage($base + ['view' => 'grid', 'export' => 'csv'], ['2001-01-10 09:00:00', '2001-01-25 08:00:00']);
check(!empty($hC['found']['2001-01-10 09:00:00']) && !empty($hC['found']['2001-01-25 08:00:00']), 'CSV export unchanged: still the whole range', json_encode($hC['found'] ?? $hC));

$left = $pdo->prepare('SELECT (SELECT COUNT(*) FROM stock_ingredients WHERE name LIKE ?) + (SELECT COUNT(*) FROM stock_adjustments WHERE reason = ?)');
$left->execute([$tag . '%', $tag]);
check((int)$left->fetchColumn() === 0, 'Nothing left behind (fixture items and movements rolled back)');

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
