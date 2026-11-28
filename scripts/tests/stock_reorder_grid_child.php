<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
/**
 * In-process scenarios for scripts/tests/stock_reorder_grid.php (Sheet view S5). Run by page_harness.php: ONE outer
 * transaction that can never commit, rolled back at the end. One ZZT supplier with three items under their reorder
 * point (suggestion 20 each), then the REAL page runs:
 *   view: GET admin/stock-reorder.php (the parent keeps the HTML through cfg.dump_html)
 *   post: POST admin/purchase-orders.php create_from_reorder with the lines_json chunks the grid wrote
 *         (POST chunks = JSON list of strings; "@A" / "@B" / "@C" stand for the item ids of this run)
 */
$sc = (string)($_POST['scenario'] ?? '');
$run = (string)($_POST['run'] ?? 'X');
$csrfTok = (string)($_POST['csrf_token'] ?? '');
require_once $root . '/admin/includes/procurement-schema.php';

$pdo->prepare("INSERT INTO stock_suppliers (name, phone, is_active) VALUES (?, '', 1)")->execute(['ZZT GR SUP ' . $run]);
$sup = (int)$pdo->lastInsertId();
$ids = [];
foreach (['A', 'B', 'C'] as $t) {
    $pdo->prepare("INSERT INTO stock_ingredients (name, category, unit, current_quantity, cost_per_unit, preferred_supplier_id, reorder_point, par_level) VALUES (?, 'ZZT GR', 'kg', 0, 5, ?, 10, 20)")
        ->execute(['ZZT GR ' . $run . ' ' . $t, $sup]);
    $ids['@' . $t] = (int)$pdo->lastInsertId();
}

chdir($root . '/admin');
if ($sc === 'view') {
    $_POST = []; $_GET = []; $_REQUEST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require $root . '/admin/stock-reorder.php';
} elseif ($sc === 'post') {
    $chunks = json_decode((string)($_POST['chunks'] ?? '[]'), true);
    $lines = [];
    foreach ((array)$chunks as $c) { $lines[] = strtr((string)$c, array_map(static fn($v) => (string)$v, array_combine(array_map(static fn($k) => '"' . $k . '"', array_keys($ids)), $ids))); }
    $_POST = ['csrf_token' => $csrfTok, 'action' => 'create_from_reorder', 'supplier_id' => (string)$sup, 'lines_json' => $lines];
    $_GET = [];
    $_REQUEST = $_POST;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    require $root . '/admin/purchase-orders.php';
} else {
    echo "unknown scenario\n";
}
