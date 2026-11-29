<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
/**
 * In-process scenarios for scripts/tests/stock_wastage_grid.php (Sheet view S7). Run by page_harness.php: ONE outer
 * transaction that can never commit, rolled back at the end. Four ZZT items (10 in stock each, cost 5); A, B and C have
 * two batches each (4 expiring first at cost 4, then 6 at cost 6), D has none. Then the REAL page runs:
 *   view: GET admin/stock-wastage.php (the parent keeps the HTML through cfg.dump_html)
 *   post: POST admin/stock-wastage.php with the fields in POST lines (JSON {ingredient_id:[], quantity:[], reason:[]};
 *         "@A".."@D" stand for this run's item ids)
 */
$sc = (string)($_POST['scenario'] ?? '');
$run = (string)($_POST['run'] ?? 'X');
$csrfTok = (string)($_POST['csrf_token'] ?? '');

$ids = [];
$seq = 0;
foreach (['A', 'B', 'C', 'D'] as $t) {
    $pdo->prepare("INSERT INTO stock_ingredients (name, category, unit, current_quantity, cost_per_unit, reorder_point) VALUES (?, 'ZZT WG', 'kg', 10, 5, 0)")
        ->execute(['ZZT WG ' . $run . ' ' . $t]);
    $ids['@' . $t] = (int)$pdo->lastInsertId();
    if ($t === 'D') continue;
    foreach ([[4, 4, '+5 days'], [6, 6, '+30 days']] as $b) {
        $pdo->prepare("INSERT INTO stock_batches (ingredient_id, batch_number, quantity_received, quantity_remaining, cost_per_unit, received_date, expiry_date, status)
                       VALUES (?, ?, ?, ?, ?, ?, ?, 'active')")
            ->execute([$ids['@' . $t], 'ZZT-WG-' . $run . '-' . $t . (++$seq), $b[0], $b[0], $b[1], date('Y-m-d', strtotime('-10 days')), date('Y-m-d', strtotime($b[2]))]);
    }
}

chdir($root . '/admin');
if ($sc === 'view') {
    $_POST = []; $_GET = []; $_REQUEST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require $root . '/admin/stock-wastage.php';
} elseif ($sc === 'post') {
    $in = json_decode((string)($_POST['lines'] ?? '{}'), true);
    $map = static fn($v) => isset($ids[(string)$v]) ? (string)$ids[(string)$v] : (string)$v;
    $_POST = ['csrf_token' => $csrfTok, 'recorded_date' => date('Y-m-d'),
        'ingredient_id' => array_map($map, (array)($in['ingredient_id'] ?? [])),
        'quantity' => array_map('strval', (array)($in['quantity'] ?? [])),
        'reason' => array_map('strval', (array)($in['reason'] ?? []))];
    $_GET = [];
    $_REQUEST = $_POST;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    require $root . '/admin/stock-wastage.php';
} else {
    echo "unknown scenario\n";
}
