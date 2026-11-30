<?php
/**
 * Stock > Fix crate prices, grid view save path (owner FEATURE 2026-11-30; admin/js/stock-cost-fix-grid.js).
 * Usage: php scripts/tests/stock_cost_fix_grid.php   (TEST PLATFORM ONLY: prints SKIP and exits 0 unless site_is_test_platform = 1)
 *
 * The grid fills the list's boxes; Preview and Confirm post exactly what the page posts (grid_json, then apply_json plus the
 * ticked batches), so this test drives the page's own steps: rh_scf_lines_from_json -> rh_scf_preview ->
 * rh_scf_apply_payload -> rh_scf_attach_divide -> rh_scf_apply.
 *
 * Covers: many rows saved in one go (every item, its batches and its pack name); one bad row (a crate size of 1, or an item
 * whose price changed after the preview, listed LAST) means nothing is saved; the batch gives exactly the same rows (DECIMAL
 * strings) and the same log lines as saving the items one at a time; one log row per item with old -> new (no double
 * log). Everything runs inside one transaction that is rolled back (rh_scf_apply uses a SAVEPOINT then); the finally block
 * also deletes anything carrying the run tag, and the test checks nothing is left. No existing item is touched.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

chdir(dirname(__DIR__, 2));
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/form-validation.php';
require_once __DIR__ . '/../../admin/includes/stock-cost-fix-lib.php';

$pass = 0; $fail = 0;
function ok(string $l): void { global $pass; $pass++; echo "PASS $l\n"; }
function bad(string $l, string $d = ''): void { global $fail; $fail++; echo "FAIL $l" . ($d !== '' ? ": $d" : '') . "\n"; }
function check(bool $c, string $l, string $d = ''): bool { $c ? ok($l) : bad($l, $d); return $c; }
function same4($a, float $b): bool { return abs((float)$a - $b) < 0.00005; }
function col(PDO $pdo, string $sql, array $p = []) { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchColumn(); }

if ((string)getSetting('site_is_test_platform') !== '1') {
    echo "SKIP: this test writes (and then rolls back) rows; it runs only on the test platform (Liwonde).\n";
    exit(0);
}

$adminId = (int)col($pdo, "SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1");
$run = 'ZZT-SCG-' . strtoupper(bin2hex(random_bytes(3)));
$cat = $run;

try {
    $pdo->beginTransaction();
    $mkIng = function (string $name, string $unit, float $qty, float $cost) use ($pdo, $cat): int {
        $pdo->prepare("INSERT INTO stock_ingredients (name, category, unit, current_quantity, cost_per_unit, par_level, reorder_point, min_quantity)
                       VALUES (?, ?, ?, ?, ?, 48, 12, 6)")->execute([$name, $cat, $unit, $qty, $cost]);
        return (int)$pdo->lastInsertId();
    };
    $mkBatch = function (int $ing, string $no, float $left, float $cost) use ($pdo): int {
        $pdo->prepare("INSERT INTO stock_batches (ingredient_id, batch_number, quantity_received, quantity_remaining, cost_per_unit, received_date, status)
                       VALUES (?, ?, ?, ?, ?, CURDATE(), 'active')")->execute([$ing, $no, $left, $left, $cost]);
        return (int)$pdo->lastInsertId();
    };
    $G = [];
    $G[1] = $mkIng('Grid lager ' . $run, 'bottle', 48, 24000);
    $mkBatch($G[1], $run . '-1A', 24, 24000);
    $mkBatch($G[1], $run . '-1B', 24, 24000);
    $G[2] = $mkIng('Grid soda ' . $run, 'can', 24, 9600);
    $mkBatch($G[2], $run . '-2A', 24, 9600);
    $G[3] = $mkIng('Grid wine ' . $run, 'bottle', 12, 7200.5);
    $G[4] = $mkIng('Grid stout ' . $run, 'bottle', 30, 30000);
    $mkBatch($G[4], $run . '-4A', 30, 30000);
    // What the grid typed into the boxes: id => [crate size, pack name].
    $typed = [$G[1] => ['24', ''], $G[2] => ['24', 'case'], $G[3] => ['6', 'box'], $G[4] => ['12', '']];
    $pdo->exec('SAVEPOINT scg_fixtures');

    // The page: the boxes -> grid_json (Preview) -> apply_json + default ticks (Confirm). $stale(lines) runs between the two.
    $gridJson = function (array $t): string {
        $out = [];
        foreach ($t as $id => [$n, $pack]) {
            $out[] = ['id' => $id, 'n' => $n, 'pack' => $pack, 'src' => 'typed'];
        }
        return (string)json_encode($out);
    };
    $save = function (array $t, ?callable $between = null) use ($pdo, $gridJson, $adminId): array {
        [$lines, $err] = rh_scf_lines_from_json($gridJson($t), false);
        if ($err) {
            return ['stage' => 'boxes', 'ok' => false, 'errors' => $err];
        }
        $pv = rh_scf_preview($pdo, $lines);
        if ($pv['errors'] || !$pv['rows']) {
            return ['stage' => 'preview', 'ok' => false, 'errors' => $pv['errors']];
        }
        $divide = [];
        foreach ($pv['rows'] as $r) {
            foreach ($r['batches'] as $b) {
                if ($b['default']) {
                    $divide[] = $r['id'] . ':' . $b['id'];
                }
            }
        }
        if ($between) {
            $between();
        }
        [$al, $e1] = rh_scf_lines_from_json((string)json_encode(rh_scf_apply_payload($pv['rows'])), true);
        [$al, $e2] = rh_scf_attach_divide($al, $divide);
        if ($e1 || $e2) {
            return ['stage' => 'confirm', 'ok' => false, 'errors' => array_merge($e1, $e2)];
        }
        $r = rh_scf_apply($pdo, $al, $adminId, 'scg-test');
        $r['stage'] = 'apply';
        $r['preview'] = $pv;
        $r['lines'] = $al; // what Confirm posted (a second press re-posts exactly this)
        return $r;
    };
    // Everything the save can touch for these fixtures, as the database holds it (DECIMAL strings, no float maths).
    $snap = function () use ($pdo, $cat, $run): array {
        $s = $pdo->prepare('SELECT id, cost_per_unit, pack_name, pack_size, current_quantity FROM stock_ingredients WHERE category = ? ORDER BY id');
        $s->execute([$cat]);
        $items = $s->fetchAll(PDO::FETCH_ASSOC);
        $s = $pdo->prepare('SELECT id, ingredient_id, cost_per_unit, quantity_remaining FROM stock_batches WHERE batch_number LIKE ? ORDER BY id');
        $s->execute([$run . '-%']);
        $batches = $s->fetchAll(PDO::FETCH_ASSOC);
        $s = $pdo->prepare("SELECT details FROM admin_activity_log WHERE action = 'stock_cost_correction' AND details LIKE ? ORDER BY details");
        $s->execute(['%' . $run . '%']);
        return ['items' => $items, 'batches' => $batches, 'log' => $s->fetchAll(PDO::FETCH_COLUMN)];
    };
    $before = $snap();
    $logFor = function (int $id) use ($pdo, $run): array {
        $s = $pdo->prepare("SELECT details FROM admin_activity_log WHERE action = 'stock_cost_correction' AND details LIKE ? AND details LIKE ?");
        $s->execute(['%' . $run . '%', '%item #' . $id . '.%']);
        return $s->fetchAll(PDO::FETCH_COLUMN);
    };

    // ---- one bad row (listed last): nothing saved ----
    $badN = $typed;
    $badN[$G[4]] = ['1', '']; // a crate of 1, typed last
    $r = $save($badN);
    check(!$r['ok'] && in_array($r['stage'], ['boxes', 'preview'], true) && strpos(implode(' ', $r['errors']), 'Grid stout ' . $run) !== false && $snap() === $before,
        'A crate size of 1 in the last row: no Confirm (the item is named), nothing saved', $r['stage'] . ' ' . json_encode($r['errors']));
    $r = $save($typed, function () use ($pdo, $G) {
        // Someone changed the last item's price after the preview was shown.
        $pdo->prepare('UPDATE stock_ingredients SET cost_per_unit = 31000 WHERE id = ?')->execute([$G[4]]);
    });
    $after = $snap();
    $restored = $before;
    $restored['items'][3]['cost_per_unit'] = '31000.0000'; // only the other person's change (G4 is the 4th fixture by id)
    check(!$r['ok'] && $r['stage'] === 'apply' && strpos(implode(' ', $r['errors']), 'Grid stout ' . $run) !== false,
        'The last item\'s price changed after the preview: the whole save refused and that item named', implode(' | ', $r['errors']));
    check((int)$after['items'][3]['id'] === $G[4] && $after === $restored, 'Nothing saved: the first three items, every batch and the log unchanged (all or none)', json_encode($after));
    $pdo->exec('ROLLBACK TO SAVEPOINT scg_fixtures');
    check($snap() === $before, 'Back to the fixtures');

    // ---- many rows in one go ----
    $r = $save($typed);
    check($r['ok'] && count($r['rows']) === 4, 'Four rows saved in one Confirm', implode(' | ', $r['errors'] ?? []));
    $batch = $snap();
    $byId = array_column($batch['items'], null, 'id');
    check(same4($byId[$G[1]]['cost_per_unit'], 1000) && same4($byId[$G[2]]['cost_per_unit'], 400) && same4($byId[$G[3]]['cost_per_unit'], round(7200.5 / 6, 4))
        && same4($byId[$G[4]]['cost_per_unit'], 2500), 'Prices of one: 24,000/24, 9,600/24, 7,200.50/6 (4 dp), 30,000/12', json_encode(array_column($batch['items'], 'cost_per_unit')));
    check($byId[$G[1]]['pack_name'] === 'crate' && $byId[$G[2]]['pack_name'] === 'case' && $byId[$G[3]]['pack_name'] === 'box'
        && (int)$byId[$G[1]]['pack_size'] === 24 && (int)$byId[$G[3]]['pack_size'] === 6, 'Pack names (blank = crate) and crate sizes saved on the items');
    $bc = array_column($batch['batches'], 'cost_per_unit');
    check(count($bc) === 4 && same4($bc[0], 1000) && same4($bc[1], 1000) && same4($bc[2], 400) && same4($bc[3], 2500), 'Every batch holding stock divided', json_encode($bc));
    $qtyKept = true;
    foreach ($batch['items'] as $i => $it) {
        $qtyKept = $qtyKept && $it['current_quantity'] === $before['items'][$i]['current_quantity'];
    }
    check($qtyKept, 'Quantities unchanged');
    $logsOk = true;
    $why = '';
    foreach ($r['rows'] as $row) {
        $l = $logFor((int)$row['id']);
        $want = rh_scf_fmt($row['old_cost']) . ' → ' . rh_scf_fmt($row['new_cost']);
        if (count($l) !== 1 || strpos($l[0], $want) === false || strpos($l[0], $row['name']) !== 0) {
            $logsOk = false;
            $why = json_encode($l);
        }
    }
    check($logsOk && count($batch['log']) === 4, 'One log row per item, old -> new price of one, no double log', $why);
    $r2 = rh_scf_apply($pdo, $r['lines'], $adminId, 'scg-test');
    check(!$r2['ok'] && $snap() === $batch, 'The same Confirm posted twice is refused (the prices already changed): nothing more saved, no second log row');

    // ---- the same result one item at a time ----
    $pdo->exec('ROLLBACK TO SAVEPOINT scg_fixtures');
    check($snap() === $before, 'Back to the fixtures for the one-at-a-time run');
    $allOk = true;
    foreach ($typed as $id => $t) {
        $one = $save([$id => $t]);
        $allOk = $allOk && $one['ok'];
    }
    $single = $snap();
    check($allOk, 'Each item saved on its own');
    check($single['items'] === $batch['items'] && $single['batches'] === $batch['batches'], 'Items and batches: identical to the batch save (DECIMAL strings)',
        json_encode(array_column($single['items'], 'cost_per_unit')) . ' vs ' . json_encode(array_column($batch['items'], 'cost_per_unit')));
    check($single['log'] === $batch['log'], 'Log lines: identical to the batch save');
} catch (Throwable $e) {
    bad('Unexpected error', $e->getMessage() . ' @' . $e->getLine());
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // Belt and braces: only rows carrying this run's tag.
    $pdo->prepare("DELETE FROM admin_activity_log WHERE action = 'stock_cost_correction' AND details LIKE ?")->execute(['%' . $run . '%']);
    $pdo->prepare('DELETE FROM stock_batches WHERE batch_number LIKE ?')->execute([$run . '-%']);
    $pdo->prepare('DELETE FROM stock_ingredients WHERE category = ?')->execute([$cat]);
}
$left = (int)col($pdo, 'SELECT COUNT(*) FROM stock_ingredients WHERE category = ?', [$cat])
      + (int)col($pdo, 'SELECT COUNT(*) FROM stock_batches WHERE batch_number LIKE ?', [$run . '-%'])
      + (int)col($pdo, "SELECT COUNT(*) FROM admin_activity_log WHERE action = 'stock_cost_correction' AND details LIKE ?", ['%' . $run . '%']);
check($left === 0, 'Rolled back: no fixture, batch or log row left');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
