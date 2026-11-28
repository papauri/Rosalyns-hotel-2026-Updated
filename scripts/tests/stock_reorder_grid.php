<?php
/**
 * Reorder sheet view (SHEET_VIEW_PLAN S5). Usage: php scripts/tests/stock_reorder_grid.php
 *
 * Proves an amount changed in the grid reaches the draft PO lines, end to end, with nothing left behind:
 *   1. the REAL stock-reorder.php renders a ZZT supplier with three items (suggestion 20 each), rolled back
 *   2. the REAL admin/js/stock-reorder-grid.js (scripts/tests/stock_reorder_grid_js.mjs) is told A -> 7.5, B -> 0 and
 *      C typed back as 20.000, and the supplier's "Create draft PO" submit is fired: what the form would post is read
 *   3. exactly that is posted to the REAL purchase-orders.php create_from_reorder, rolled back: one draft PO with
 *      A 7.5 and C 20; B (0) left off
 * Static: the grid never posts by itself and only rewrites the form of the supplier whose button was pressed.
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
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rh_reorder_grid_' . $run;
$dump = $tmp . '.html';
$chg = $tmp . '.json';

$harnessRun = function (array $post, array $extra = []) use ($harness): array {
    $cfg = base64_encode(json_encode(['post' => $post] + $extra));
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harness) . ' scripts/tests/stock_reorder_grid_child.php ' . escapeshellarg($cfg) . ' 2>&1');
    $res = ['error' => 'no result', 'raw' => substr((string)$out, -900), 'rolled_back' => false];
    if (preg_match('/@@RESULT@@(.*)$/m', (string)$out, $mm)) { $x = json_decode($mm[1], true); if (is_array($x)) { $res = $x; } }
    return $res;
};
$safe = function (array $r, string $label): void {
    check(!empty($r['rolled_back']) && empty($r['leak']) && empty($r['marker_lost']), "$label: ran and rolled back", json_encode($r['raw'] ?? $r));
};

// 1. The page
$r = $harnessRun(['scenario' => 'view', 'run' => $run], ['dump_html' => $dump, 'grep' => ['id="roGridData"', 'js/stock-reorder-grid.js', 'id="roGroups"']]);
$safe($r, 'Reorder page');
foreach (['id="roGridData"', 'js/stock-reorder-grid.js', 'id="roGroups"'] as $n) { check(!empty($r['found'][$n]), "Reorder page prints $n"); }
$html = is_file($dump) ? (string)file_get_contents($dump) : '';
$data = null;
if (preg_match('#<script type="application/json" id="roGridData">(.*?)</script>#s', $html, $mm)) { $data = json_decode($mm[1], true); }
$mine = [];
$sid = 0;
foreach ((array)($data['rows'] ?? []) as $row) {
    if (strpos((string)$row['name'], 'ZZT GR ' . $run . ' ') === 0) {
        $mine[substr((string)$row['name'], -1)] = $row;
        $sid = (int)$row['sid'];
    }
}
check(count($mine) === 3 && $sid > 0 && empty($mine['A']['locked']) && (string)($mine['A']['q'] ?? '') === '20', 'Grid data: the three items with their supplier and the suggestion 20', json_encode($mine));
check(strpos($html, 'data-ro-supplier="' . $sid . '"') !== false, 'The supplier\'s Create draft PO form is marked for the grid');

// 2. The grid file: A -> 7.5, B -> 0, C typed back as 20.000 (no change)
$chunks = [];
if (count($mine) === 3) {
    file_put_contents($chg, json_encode([
        ['id' => $mine['A']['id'], 'key' => 'q', 'old' => 20, 'new' => 7.5],
        ['id' => $mine['B']['id'], 'key' => 'q', 'old' => 20, 'new' => 0],
        ['id' => $mine['C']['id'], 'key' => 'q', 'old' => 20, 'new' => '20.000'],
    ]));
    $js = json_decode((string)shell_exec('node ' . escapeshellarg(__DIR__ . '/stock_reorder_grid_js.mjs') . ' ' . escapeshellarg($dump) . ' ' . escapeshellarg($chg) . ' ' . $sid . ' 2>&1'), true);
    check(is_array($js) && empty($js['blocked']) && !empty($js['rewritten']) && ($js['names'][0] ?? '') === 'lines_json[]', 'Grid file: Create draft PO goes ahead with the supplier\'s lines written again', json_encode($js));
    $rows = [];
    foreach ((array)($js['chunks'] ?? []) as $c) { foreach ((array)json_decode((string)$c, true) as $x) { $rows[(int)$x['id']] = $x; } }
    check(count($rows) === 3, 'Grid file: exactly this supplier\'s three lines are posted', json_encode($rows));
    check(($rows[$mine['A']['id']]['q'] ?? null) === '7.5' && ($rows[$mine['B']['id']]['q'] ?? null) === '0' && ($rows[$mine['C']['id']]['q'] ?? null) === '20',
        'Grid file: A 7.5, B 0 (left off), C kept at 20', json_encode($rows));
    // The same lines with this run's ids swapped for placeholders (the next run builds its own items).
    $swap = [];
    foreach ($mine as $t => $row) { $swap['"id":' . (int)$row['id'] . ','] = '"id":"@' . $t . '",'; }
    foreach ((array)($js['chunks'] ?? []) as $c) { $chunks[] = strtr((string)$c, $swap); }
}

// 3. The order those lines make
$vPo = "SELECT p.status AS st, i.name AS nm, l.ordered_qty AS q FROM stock_purchase_orders p INNER JOIN stock_purchase_order_items l ON l.purchase_order_id = p.id INNER JOIN stock_ingredients i ON i.id = l.ingredient_id WHERE p.supplier_id IN (SELECT id FROM stock_suppliers WHERE name = 'ZZT GR SUP $run') ORDER BY i.name";
$r = $harnessRun(['scenario' => 'post', 'run' => $run, 'chunks' => json_encode($chunks)], ['verify' => [$vPo]]);
$safe($r, 'Create draft PO');
$L = $r['verify'][0] ?? [];
$by = [];
foreach ((array)$L as $l) { $by[substr((string)$l['nm'], -1)] = $l; }
check(count($by) === 2 && isset($by['A'], $by['C']) && !isset($by['B']), 'Draft PO: A and C on the order, B (0) left off', json_encode($L));
check(isset($by['A']) && abs((float)$by['A']['q'] - 7.5) < 0.0005 && abs((float)($by['C']['q'] ?? 0) - 20) < 0.0005 && ($by['A']['st'] ?? '') === 'draft',
    'Draft PO: the grid amount 7.5 reached the order line; C kept the suggestion 20', json_encode($L));

// Static
$src = (string)file_get_contents('admin/js/stock-reorder-grid.js');
check(strpos($src, 'fetch(') === false && strpos($src, 'XMLHttpRequest') === false && strpos($src, '.submit(') === false, 'Grid file never posts by itself');
check(strpos($src, "hasAttribute('data-ro-supplier')") !== false && strpos($src, 'Number(r.sid) !== sid') !== false, 'Grid file only rewrites the pressed supplier\'s own lines');

@unlink($dump);
@unlink($chg);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
