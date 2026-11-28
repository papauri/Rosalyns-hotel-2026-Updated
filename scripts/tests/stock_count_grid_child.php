<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
/**
 * In-process scenarios for scripts/tests/stock_count_grid.php (Sheet view S2). Run by page_harness.php: ONE outer
 * transaction that can never commit, rolled back at the end. Builds ZZT items, a count and its lines, then posts to
 * (or renders) the REAL admin/stock-count.php as a browser would. POST fields: run, scenario.
 */
$run = (string)($_POST['run'] ?? 'X');
$scn = (string)($_POST['scenario'] ?? '');
$csrfTok = (string)($_POST['csrf_token'] ?? '');
$me = (int)($_SESSION['admin_user_id'] ?? 0);
$P = 'ZZT GC ' . $run . ' ';
$R = '20991231-GC' . $run;

$mkIng = function (string $tag, float $qty, float $cost) use ($pdo, $P): int {
    $pdo->prepare("INSERT INTO stock_ingredients (name, category, unit, current_quantity, cost_per_unit) VALUES (?, 'ZZT GC', 'kg', ?, ?)")
        ->execute([$P . $tag, $qty, $cost]);
    return (int)$pdo->lastInsertId();
};
$mkCount = function (string $tag, string $status, int $opening) use ($pdo, $R, $me): int {
    $appr = $status === 'approved';
    $pdo->prepare("INSERT INTO stock_counts (reference, count_date, scope, status, counted_by, is_opening, created_at, snapshot_at, approved_by, approved_at)
        VALUES (?, CURDATE(), 'full', ?, ?, ?, NOW() - INTERVAL 20 MINUTE, NOW() - INTERVAL 20 MINUTE, ?, " . ($appr ? 'NOW() - INTERVAL 10 MINUTE' : 'NULL') . ")")
        ->execute([$R . $tag, $status, $me, $opening, $appr ? $me : null]);
    return (int)$pdo->lastInsertId();
};
$mkLine = function (int $cid, int $ing, float $sys, ?float $act, float $cost) use ($pdo): int {
    $var = $act === null ? 0 : round($act - $sys, 6);
    $pdo->prepare("INSERT INTO stock_count_lines (count_id, ingredient_id, system_quantity, actual_quantity, variance, cost_per_unit, variance_cost, reason_code, counted_at)
        VALUES (?,?,?,?,?,?,?,''," . ($act === null ? 'NULL' : 'NOW() - INTERVAL 15 MINUTE') . ")")
        ->execute([$cid, $ing, $sys, $act ?? 0, $var, $cost, round($var * $cost, 4)]);
    return (int)$pdo->lastInsertId();
};

$post = ['csrf_token' => $csrfTok];
$get = [];
switch ($scn) {
    case 'opening_cost': // opening count: one cost changed, one typed back as the same value (50 = 50.0000)
    case 'regular_cost': // a regular count posts no cost field: nothing is logged
        $opening = $scn === 'opening_cost' ? 1 : 0;
        if ($opening) { // rolled back with everything else: a real open opening count must not block this one
            $pdo->exec("UPDATE stock_counts SET status = 'rejected' WHERE is_opening = 1 AND status IN ('draft', 'submitted')");
        }
        $a = $mkIng('A', 0, 100);
        $b = $mkIng('B', 0, 50);
        $cid = $mkCount('A', 'draft', $opening);
        $la = $mkLine($cid, $a, 0, null, 100);
        $lb = $mkLine($cid, $b, 0, null, 50);
        $rows = [
            ['id' => $la, 'actual' => '5.000000', 'touched' => '1', 'reason' => '', 'notes' => ''],
            ['id' => $lb, 'actual' => '3.000000', 'touched' => '1', 'reason' => '', 'notes' => ''],
        ];
        if ($opening) {
            $rows[0]['cost'] = '123.4567';
            $rows[1]['cost'] = '50';
        }
        $post += ['action' => 'save_lines', 'count_id' => (string)$cid, 'lines_json' => [json_encode($rows)]];
        break;

    case 'render_draft':
    case 'render_approved':
        $a = $mkIng('A', 4, 100);
        $cid = $mkCount('A', $scn === 'render_draft' ? 'draft' : 'approved', 0);
        $mkLine($cid, $a, 4, $scn === 'render_draft' ? null : 4, 100);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $post = [];
        $get = ['id' => (string)$cid];
        break;

    default:
        echo "unknown scenario\n";
        exit;
}

$_POST = $post;
$_GET = $get;
$_REQUEST = $_POST + $_GET;
chdir($root . '/admin');
require $root . '/admin/stock-count.php';
