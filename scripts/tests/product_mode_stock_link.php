<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
/**
 * Products screen (Menu Management for presets without a restaurant): a product keeps its stock link when it is
 * renamed and/or moved to another category (owner PATCH 2026-12-02).
 * Usage (project root, Liwonde only): php scripts/tests/product_mode_stock_link.php   (every write rolled back by page_harness.php)
 *
 *  1. Rename + move in one save: the link moves to the new category's slug, still points at the SAME stock item (renamed,
 *     its quantity untouched), and no second stock item is made.
 *  2. Move only: the link follows, one stock item.
 *  3. Rename only: the link stays, the stock item is renamed, no new stock item.
 *  4. On an open order: the move is refused, nothing changes.
 *  5. A link already on the new category (left by a move before this fix): kept as the only one there (never two).
 */
$root = dirname(__DIR__, 2);
chdir($root);
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once $root . '/config/database.php';

$liveGuard = $root . '/.claude/LIVE_TARGETS';
if (is_file($liveGuard) && defined('DB_NAME') && stripos((string)file_get_contents($liveGuard), (string)DB_NAME) !== false) {
    exit("Refused: " . DB_NAME . " is listed in .claude/LIVE_TARGETS.\n");
}

$pass = 0; $fail = 0;
function ok(string $l): void { global $pass; $pass++; echo "PASS $l\n"; }
function bad(string $l, string $d = ''): void { global $fail; $fail++; echo "FAIL $l" . ($d !== '' ? ": $d" : '') . "\n"; }
function check(bool $c, string $l, string $d = ''): bool { $c ? ok($l) : bad($l, $d); return $c; }

$harness = __DIR__ . '/page_harness.php';
$run = static function (array $cfg) use ($harness): array {
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harness) . ' admin/menu-management.php ' . escapeshellarg(base64_encode(json_encode($cfg))) . ' 2>&1');
    $res = ['error' => 'no result', 'raw' => substr($out, -700), 'rolled_back' => false];
    if (preg_match('/@@RESULT@@(.*)$/m', $out, $m)) { $x = json_decode($m[1], true); if (is_array($x)) { $res = $x; } }
    return $res;
};
$clean = static fn(array $r): bool => !empty($r['rolled_back']) && empty($r['leak']) && empty($r['marker_lost']);
$v = static fn(array $r, int $i, string $k = 'q') => ($r['verify'][$i][0] ?? [])[$k] ?? null;

$hr = strtoupper(bin2hex(random_bytes(3)));
$x = "ZZ Test PmX $hr";
$y = "ZZ Test PmY $hr";
$xs = 'zz-test-pmx-' . strtolower($hr);
$ys = 'zz-test-pmy-' . strtolower($hr);
$old = "ZZ Test Pm $hr Soap";
$new = "ZZ Test Pm $hr Soap Large";
$staff = (int)$pdo->query("SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();

// Seed (rolled back): restaurant off (Products screen), stock on; categories X and Y; product in X linked to a stock item holding 37.
$base = [
    "INSERT INTO site_settings (setting_key, setting_value) VALUES ('restaurant_system_enabled', '0') ON DUPLICATE KEY UPDATE setting_value = '0'",
    "UPDATE enabled_modules SET is_enabled = 1 WHERE module_key = 'stock'",
    "INSERT INTO menu_categories (name, slug, business_context, default_station, sort_order, shows_on_pos, shows_on_room_service, display_order, is_active) VALUES ('$x', '$xs', 'retail', 'bar', 999, 1, 0, 999, 1), ('$y', '$ys', 'retail', 'bar', 999, 1, 0, 999, 1)",
    "INSERT INTO menu_items (category_id, category, item_name, price, is_available, display_order, station, show_pos, show_room_service) SELECT id, name, '$old', 500, 1, 1, NULL, 1, 0 FROM menu_categories WHERE slug = '$xs'",
    "INSERT INTO stock_ingredients (name, category, unit, current_quantity, min_quantity, cost_per_unit) VALUES ('$old', 'Retail', 'pcs', 37, 0, 0)",
    "INSERT INTO stock_recipes (menu_item_id, menu_type, portions_per_recipe, notes) SELECT id, '$xs', 1, 'Auto: 1 sold = 1 unit of stock' FROM menu_items WHERE item_name = '$old'",
    "INSERT INTO stock_recipe_ingredients (recipe_id, ingredient_id, quantity_per_portion, yield_percent) SELECT sr.id, i.id, 1, 100 FROM stock_recipes sr JOIN menu_items mi ON mi.id = sr.menu_item_id JOIN stock_ingredients i ON i.name = '$old' WHERE mi.item_name = '$old'",
];
$vars = [
    'p' => "SELECT id FROM menu_items WHERE item_name = '$old'",
    'x' => "SELECT id FROM menu_categories WHERE slug = '$xs'",
    'y' => "SELECT id FROM menu_categories WHERE slug = '$ys'",
];
$verify = [
    // 0 links on Y, 1 links on X
    "SELECT COUNT(*) AS q FROM stock_recipes sr JOIN menu_items mi ON mi.id = sr.menu_item_id WHERE mi.price = 500 AND mi.item_name LIKE 'ZZ Test Pm $hr %' AND sr.menu_type = '$ys'",
    "SELECT COUNT(*) AS q FROM stock_recipes sr JOIN menu_items mi ON mi.id = sr.menu_item_id WHERE mi.price = 500 AND mi.item_name LIKE 'ZZ Test Pm $hr %' AND sr.menu_type = '$xs'",
    // 2 stock items made for this test (any name), 3 the linked stock item's name + quantity
    "SELECT COUNT(*) AS q FROM stock_ingredients WHERE name LIKE 'ZZ Test Pm $hr %'",
    "SELECT i.name AS q, i.current_quantity AS n FROM stock_recipes sr JOIN stock_recipe_ingredients sri ON sri.recipe_id = sr.id JOIN stock_ingredients i ON i.id = sri.ingredient_id JOIN menu_items mi ON mi.id = sr.menu_item_id WHERE mi.item_name LIKE 'ZZ Test Pm $hr %' ORDER BY sr.id DESC LIMIT 1",
    // 4 the product's category slug + name
    "SELECT mc.slug AS q, mi.item_name AS n FROM menu_items mi JOIN menu_categories mc ON mc.id = mi.category_id WHERE mi.item_name LIKE 'ZZ Test Pm $hr %'",
];
$save = static fn(string $cat, string $name): array => ['pm_action' => 'item_save', 'id' => '{p}', 'category_id' => $cat, 'item_name' => $name, 'price' => '500', 'barcode' => '', 'description' => '', 'display_order' => '1'];

/* ---- 1. Rename + move ---- */
$r = $run(['post' => $save('{y}', $new), 'ajax' => true, 'setup' => $base, 'vars' => $vars, 'verify' => $verify]);
$j = $r['json'] ?? [];
check($clean($r) && ($j['success'] ?? false) === true && ($j['message'] ?? '') === 'Product updated.', 'Rename + move: saved on the Products screen (rolled back)', json_encode($j ?: ($r['raw'] ?? $r)));
check($v($r, 4) === $ys && $v($r, 4, 'n') === $new, 'Rename + move: the product is in Y under its new name', json_encode($r['verify'][4] ?? ''));
check((int)$v($r, 0) === 1 && (int)$v($r, 1) === 0, 'Rename + move: one stock link, on the new category (none left on the old)', json_encode([$r['verify'][0] ?? '', $r['verify'][1] ?? '']));
check((int)$v($r, 2) === 1, 'Rename + move: no second stock item made', json_encode($r['verify'][2] ?? ''));
check($v($r, 3) === $new && abs((float)$v($r, 3, 'n') - 37) < 0.0001, 'Rename + move: the same stock item, renamed, still holding 37', json_encode($r['verify'][3] ?? ''));

/* ---- 2. Move only ---- */
$r = $run(['post' => $save('{y}', $old), 'ajax' => true, 'setup' => $base, 'vars' => $vars, 'verify' => $verify]);
check($clean($r) && (($r['json'] ?? [])['success'] ?? false) === true, 'Move only: saved (rolled back)', json_encode($r['json'] ?? ($r['raw'] ?? $r)));
check((int)$v($r, 0) === 1 && (int)$v($r, 1) === 0 && (int)$v($r, 2) === 1, 'Move only: the link follows, one stock item', json_encode($r['verify'] ?? ''));
check($v($r, 3) === $old && abs((float)$v($r, 3, 'n') - 37) < 0.0001, 'Move only: the stock item is unchanged (name, 37)', json_encode($r['verify'][3] ?? ''));

/* ---- 3. Rename only ---- */
$r = $run(['post' => $save('{x}', $new), 'ajax' => true, 'setup' => $base, 'vars' => $vars, 'verify' => $verify]);
check($clean($r) && (($r['json'] ?? [])['success'] ?? false) === true, 'Rename only: saved (rolled back)', json_encode($r['json'] ?? ($r['raw'] ?? $r)));
check((int)$v($r, 1) === 1 && (int)$v($r, 0) === 0 && (int)$v($r, 2) === 1, 'Rename only: the link stays on X, one stock item', json_encode($r['verify'] ?? ''));
check($v($r, 3) === $new && abs((float)$v($r, 3, 'n') - 37) < 0.0001, 'Rename only: the stock item is renamed, still 37', json_encode($r['verify'][3] ?? ''));

/* ---- 4. On an open order: refused ---- */
$openSetup = array_merge($base, [
    "INSERT INTO stock_orders (reference, order_type, table_number, status, total_amount, subtotal, created_by) VALUES ('ORD-ZZPM-$hr', 'dine_in', 'Z1', 'placed', 500, 500, $staff)",
    "INSERT INTO stock_order_items (order_id, menu_item_id, menu_type, item_name, unit_price, quantity, line_total, kds_status) SELECT so.id, mi.id, '$xs', mi.item_name, 500, 1, 500, 'pending' FROM stock_orders so JOIN menu_items mi ON mi.item_name = '$old' WHERE so.reference = 'ORD-ZZPM-$hr'",
]);
$r = $run(['post' => $save('{y}', $new), 'ajax' => true, 'setup' => $openSetup, 'vars' => $vars, 'verify' => $verify]);
$j = $r['json'] ?? [];
check($clean($r) && ($j['success'] ?? true) === false && stripos((string)($j['message'] ?? ''), 'open order') !== false, 'Open order: the move is refused with a plain reason', json_encode($j ?: ($r['raw'] ?? $r)));
check($v($r, 4) === $xs && $v($r, 4, 'n') === $old && (int)$v($r, 1) === 1 && (int)$v($r, 0) === 0, 'Open order: product and link unchanged', json_encode($r['verify'] ?? ''));
$r = $run(['post' => $save('{x}', $new), 'ajax' => true, 'setup' => $openSetup, 'vars' => $vars, 'verify' => $verify]);
check($clean($r) && (($r['json'] ?? [])['success'] ?? false) === true && $v($r, 4, 'n') === $new, 'Open order: a rename that stays in the category is still allowed', json_encode([$r['json'] ?? '', $r['verify'][4] ?? '']));

/* ---- 5. A link already on the new category ---- */
$twinSetup = array_merge($base, [
    "INSERT INTO stock_recipes (menu_item_id, menu_type, portions_per_recipe, notes) SELECT id, '$ys', 1, 'Auto: 1 sold = 1 unit of stock' FROM menu_items WHERE item_name = '$old'",
    "INSERT INTO stock_recipe_ingredients (recipe_id, ingredient_id, quantity_per_portion, yield_percent) SELECT sr.id, i.id, 1, 100 FROM stock_recipes sr JOIN stock_ingredients i ON i.name = '$old' WHERE sr.menu_type = '$ys'",
]);
$r = $run(['post' => $save('{y}', $old), 'ajax' => true, 'setup' => $twinSetup, 'vars' => $vars, 'verify' => $verify]);
check($clean($r) && (($r['json'] ?? [])['success'] ?? false) === true, 'Existing link on Y: saved (rolled back)', json_encode($r['json'] ?? ($r['raw'] ?? $r)));
check((int)$v($r, 0) === 1, 'Existing link on Y: still exactly one link there (stock never taken off twice)', json_encode($r['verify'][0] ?? ''));

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
