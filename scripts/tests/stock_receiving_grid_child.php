<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
/**
 * In-process scenarios for scripts/tests/stock_receiving_grid.php (Sheet view S9). Run by page_harness.php: ONE outer
 * transaction that can never commit, rolled back at the end. Each run builds the same fixture inside it:
 *   A "ZZT RG {run} A": bought in crates of 24 bottles; the order line is 2 crates at 120,000 a crate (5,000 a bottle)
 *   B "ZZT RG {run} B": kg; the order line is 10 kg at 7.50
 * on one sent purchase order "ZZTRG{run}". Then the REAL page runs:
 *   view: GET admin/purchase-orders.php?id=<order> (the parent keeps the HTML through cfg.dump_html)
 *   post: POST the receive with lines_json (JSON list; "id" "@A" / "@B" stand for this run's line ids)
 */
$sc = (string)($_POST['scenario'] ?? '');
$run = (string)($_POST['run'] ?? 'X');
$csrfTok = (string)($_POST['csrf_token'] ?? '');
require_once $root . '/admin/includes/procurement-schema.php';

$mkIng = static function (string $name, string $unit, ?string $packName, ?float $packSize) use ($pdo): int {
    $pdo->prepare("INSERT INTO stock_ingredients (name, category, unit, current_quantity, cost_per_unit, pack_name, pack_size) VALUES (?, 'ZZT RG', ?, 0, 0, ?, ?)")
        ->execute([$name, $unit, $packName, $packSize]);
    return (int)$pdo->lastInsertId();
};
$a = $mkIng('ZZT RG ' . $run . ' A', 'bottle', 'crate', 24.0);
$b = $mkIng('ZZT RG ' . $run . ' B', 'kg', null, null);
$pdo->prepare("INSERT INTO stock_purchase_orders (reference, status, order_date, created_by) VALUES (?, 'sent', CURDATE(), ?)")
    ->execute(['ZZTRG' . $run, (int)$_SESSION['admin_user_id']]);
$po = (int)$pdo->lastInsertId();
$addLine = static function (int $ing, string $desc, string $unit, string $orderIn, float $qty, float $price, string $priceIn) use ($pdo, $po): int {
    $fig = rh_po_line_figures($pdo, $ing, $orderIn, $qty, $price, $priceIn);
    $isPack = $fig['order_in'] === 'pack';
    $pdo->prepare("INSERT INTO stock_purchase_order_items (purchase_order_id, ingredient_id, description, unit, ordered_qty, unit_cost, line_total, order_in, pack_size_snapshot, pack_name_snapshot) VALUES (?,?,?,?,?,?,?,?,?,?)")
        ->execute([$po, $ing, $desc, $unit, $fig['ordered_qty'], $fig['unit_cost'], $fig['line_total'], $fig['order_in'], $isPack ? $fig['pack_size'] : null, $isPack ? $fig['pack_name'] : null]);
    return (int)$pdo->lastInsertId();
};
$ids = [
    '@A' => $addLine($a, 'ZZT RG ' . $run . ' A', 'bottle', 'pack', 2, 120000, 'pack'),
    '@B' => $addLine($b, 'ZZT RG ' . $run . ' B', 'kg', 'unit', 10, 7.5, 'unit'),
];

chdir($root . '/admin');
if ($sc === 'view') {
    $_POST = []; $_REQUEST = [];
    $_GET = ['id' => (string)$po];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require $root . '/admin/purchase-orders.php';
} elseif ($sc === 'post') {
    $rows = json_decode((string)($_POST['lines'] ?? '[]'), true);
    foreach ((array)$rows as $k => $r) {
        if (isset($r['id'], $ids[(string)$r['id']])) { $rows[$k]['id'] = $ids[(string)$r['id']]; }
    }
    $_POST = ['csrf_token' => $csrfTok, 'action' => 'receive', 'po_id' => (string)$po, 'lines_json' => [json_encode($rows)]];
    $_GET = [];
    $_REQUEST = $_POST;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    require $root . '/admin/purchase-orders.php';
} else {
    echo "unknown scenario\n";
}
