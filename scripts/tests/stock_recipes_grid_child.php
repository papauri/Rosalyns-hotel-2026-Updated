<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
/**
 * In-process scenarios for scripts/tests/stock_recipes_grid.php (Sheet view S8). Run by page_harness.php: ONE outer
 * transaction that can never commit, rolled back at the end. Each run builds the same fixture inside it:
 *   menu category "ZZT RCG {run}" (active), ingredients A (kg at 10), B (kg at 4), C (l at 2)
 *   Dish1: A 0.25 kg at 100 %, B 0.1 kg at 80 %      (cost of one sale 2.50 + 0.50 = 3.00)
 *   Dish2: A 0.05 kg at 100 %, C 0.5 l at 100 %      (cost of one sale 0.50 + 1.00 = 1.50)
 * Then the REAL admin/stock-recipes.php runs:
 *   view: GET (the parent keeps the HTML through cfg.dump_html)
 *   grid: POST action=grid_save, rows_json from "rows" (JSON list; id "@1A" = Dish1's line for A, "@2C" = Dish2's for C)
 *   form: POST action=save_recipe for dish "dish" (1|2) with the form's own arrays from "form" (ingredient "@A".."@C")
 *   delete: POST action=delete_recipe for dish "dish" (1|2)
 * dup=1: Dish1 also holds A 0.15 kg at 100 % on a third line (an old recipe with the same ingredient twice).
 */
if ((string)($_POST['logfail'] ?? '') === '1') {
    // Test only: the value change log cannot write. Defined before the page loads, so its require of
    // admin/includes/value-change-log.php keeps these (that file only defines its functions when they are missing).
    if (function_exists('rh_value_log_record')) {
        echo "logfail: the real value log was already loaded\n";
    } else {
        function rh_value_log_details(): ?string { return null; }
        function rh_value_log_parse(string $d): ?array { return null; }
        function rh_value_log_sentence(string $d): string { return ''; }
        function rh_value_log_record($pdo, array $changes, array $who = [], ?callable $sink = null): array
        {
            return ['written' => 0, 'same' => 0, 'failed' => count($changes)];
        }
    }
}
$sc = (string)($_POST['scenario'] ?? '');
$run = (string)($_POST['run'] ?? 'X');
$csrfTok = (string)($_POST['csrf_token_override'] ?? ($_POST['csrf_token'] ?? ''));
$tag = 'ZZT RCG ' . $run . ' ';
$slug = 'zzt-rcg-' . strtolower($run);

$pdo->prepare("INSERT INTO menu_categories (name, slug, is_active, sort_order) VALUES (?, ?, 1, 999)")->execute([$tag . 'Menu', $slug]);
$cat = (int)$pdo->lastInsertId();
$ing = [];
foreach (['A' => ['kg', 10], 'B' => ['kg', 4], 'C' => ['l', 2]] as $t => [$unit, $cost]) {
    $pdo->prepare("INSERT INTO stock_ingredients (name, category, unit, current_quantity, cost_per_unit) VALUES (?, 'ZZT RCG', ?, 0, ?)")
        ->execute([$tag . $t, $unit, $cost]);
    $ing[$t] = (int)$pdo->lastInsertId();
}
$uid = (int)$_SESSION['admin_user_id'];
$dish = [];
$ids = [];
foreach ([1 => [5000, ['A' => [0.25, 100], 'B' => [0.1, 80]]], 2 => [3000, ['A' => [0.05, 100], 'C' => [0.5, 100]]]] as $n => [$price, $lines]) {
    $pdo->prepare("INSERT INTO menu_items (category_id, item_name, price, is_available) VALUES (?, ?, ?, 1)")->execute([$cat, $tag . 'Dish' . $n, $price]);
    $dish[$n] = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO stock_recipes (menu_item_id, menu_type, portions_per_recipe, created_by) VALUES (?, ?, 1, ?)")->execute([$dish[$n], $slug, $uid]);
    $rid = (int)$pdo->lastInsertId();
    foreach ($lines as $t => [$q, $y]) {
        $pdo->prepare("INSERT INTO stock_recipe_ingredients (recipe_id, ingredient_id, quantity_per_portion, yield_percent) VALUES (?, ?, ?, ?)")->execute([$rid, $ing[$t], $q, $y]);
        $ids['@' . $n . $t] = (int)$pdo->lastInsertId();
    }
    if ($n === 1 && (string)($_POST['dup'] ?? '') === '1') {
        // An old recipe with the same ingredient twice: Dish1 also holds A 0.15 kg at 100 % on a later line.
        $pdo->prepare("INSERT INTO stock_recipe_ingredients (recipe_id, ingredient_id, quantity_per_portion, yield_percent) VALUES (?, ?, 0.15, 100)")->execute([$rid, $ing['A']]);
    }
}

chdir($root . '/admin');
if ($sc === 'view') {
    $_POST = []; $_REQUEST = [];
    $_GET = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require $root . '/admin/stock-recipes.php';
} elseif ($sc === 'grid') {
    $rows = json_decode((string)($_POST['rows'] ?? '[]'), true);
    foreach ((array)$rows as $k => $r) {
        if (is_array($r) && isset($r['id'], $ids[(string)$r['id']])) { $rows[$k]['id'] = $ids[(string)$r['id']]; }
    }
    $_POST = ['csrf_token' => $csrfTok, 'action' => 'grid_save', 'rows_json' => json_encode($rows)];
    $_GET = [];
    $_REQUEST = $_POST;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    require $root . '/admin/stock-recipes.php';
} elseif ($sc === 'form') {
    $f = json_decode((string)($_POST['form'] ?? '{}'), true);
    $n = (int)($_POST['dish'] ?? 1);
    $ingIds = array_map(static fn($x) => (string)($ing[substr((string)$x, 1)] ?? $x), (array)($f['ingredient_id'] ?? []));
    $_POST = ['csrf_token' => $csrfTok, 'action' => 'save_recipe', 'menu_item_id' => (string)$dish[$n], 'menu_type' => $slug, 'portions_per_recipe' => '1',
        'ingredient_id' => $ingIds, 'quantity_per_portion' => (array)($f['quantity_per_portion'] ?? []), 'yield_percent' => (array)($f['yield_percent'] ?? []),
        'entry_measure' => array_fill(0, count($ingIds), '')];
    $_GET = [];
    $_REQUEST = $_POST;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    require $root . '/admin/stock-recipes.php';
} elseif ($sc === 'delete') {
    $n = (int)($_POST['dish'] ?? 1);
    $_POST = ['csrf_token' => $csrfTok, 'action' => 'delete_recipe', 'menu_item_id' => (string)$dish[$n], 'menu_type' => $slug];
    $_GET = [];
    $_REQUEST = $_POST;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    require $root . '/admin/stock-recipes.php';
} else {
    echo "unknown scenario\n";
}
