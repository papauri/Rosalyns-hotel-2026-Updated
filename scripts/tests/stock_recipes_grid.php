<?php
/**
 * Recipes sheet view (SHEET_VIEW_PLAN S8). Usage: php scripts/tests/stock_recipes_grid.php
 *
 * Proves recipe amounts changed in the grid go through Save recipe's own checks and write, all or none:
 *   1. the REAL stock-recipes.php prints the two ZZT dishes' lines in #rgGridData with the cost of one sale (rolled back)
 *   2. the REAL admin/js/stock-recipes-grid.js (scripts/tests/stock_recipes_grid_js.mjs): review list with each change and
 *      each dish's cost of one sale before -> after; its Save posts action=grid_save with exactly the changed lines
 *   3. grid_save with lines of both dishes: both saved, untouched lines kept as they were
 *   4. the same values saved through the dish form (save_recipe), one dish at a time, give the same recipe lines
 *   4b. both saves log each amount that really changed ("Amount of <ingredient>", old -> new; added "none -> x", removed
 *       "x -> removed"), nothing when unchanged; 4c. a log that cannot be written leaves nothing saved (grid and form)
 *   5. refused, nothing saved: a bad yield on one dish (the other dish's good change is not saved either), a stale old
 *      value, a blank value, an unknown line, the same line twice, a bad security token
 * Every page run is one rolled-back transaction; at the end no ZZT item, dish, recipe or log row is left.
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
$tag = 'ZZT RCG ' . $run . ' ';
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rh_recipes_grid_' . $run;
$dump = $tmp . '.html';
$chg = $tmp . '.json';
$logMax = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM admin_activity_log')->fetchColumn();

$harnessRun = function (array $post, array $extra = []) use ($harness): array {
    $cfg = base64_encode(json_encode(['post' => $post] + $extra));
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harness) . ' scripts/tests/stock_recipes_grid_child.php ' . escapeshellarg($cfg) . ' 2>&1');
    $res = ['error' => 'no result', 'raw' => substr((string)$out, -900), 'rolled_back' => false];
    if (preg_match('/@@RESULT@@(.*)$/m', (string)$out, $mm)) { $x = json_decode($mm[1], true); if (is_array($x)) { $res = $x; } }
    return $res;
};
$safe = function (array $r, string $label): void {
    check(!empty($r['rolled_back']) && empty($r['leak']) && empty($r['marker_lost']), "$label: ran and rolled back", json_encode($r['raw'] ?? $r));
};
// Recipe lines as saved: "1A" => [qty, yield] (dish number + ingredient letter).
$vLines = "SELECT CONCAT(RIGHT(mi.item_name, 1), RIGHT(i.name, 1)) AS k, ROUND(sri.quantity_per_portion, 6) AS q, ROUND(sri.yield_percent, 2) AS y, sr.portions_per_recipe AS p
    FROM stock_recipe_ingredients sri INNER JOIN stock_recipes sr ON sr.id = sri.recipe_id INNER JOIN menu_items mi ON mi.id = sr.menu_item_id
    INNER JOIN stock_ingredients i ON i.id = sri.ingredient_id WHERE mi.item_name LIKE '$tag%' ORDER BY k";
$shape = static function ($rows): array {
    $out = [];
    foreach ((array)$rows as $r) { $out[(string)$r['k']] = [(float)$r['q'], (float)$r['y'], (int)$r['p']]; }
    return $out;
};
$start = ['1A' => [0.25, 100.0, 1], '1B' => [0.1, 80.0, 1], '2A' => [0.05, 100.0, 1], '2C' => [0.5, 100.0, 1]];
// Recipe amount log rows written inside the page's run (seen before the rollback), without the dish id.
$vLog = "SELECT details FROM admin_activity_log WHERE action = 'value_change' AND details LIKE '%$tag%' ORDER BY id";
$logShape = static function ($rows): array {
    return array_map(static fn($r) => (string)preg_replace('/; id=\d+;/', ';', (string)$r['details']), (array)$rows);
};
// Amounts carry the ingredient's stock unit (A, B kg; C l); "none" / "removed" never do.
$logLine = static function (int $n, string $t, string $o, string $nw, string $line = '') use ($tag): string {
    $u = static fn(string $v): string => is_numeric($v) ? $v . ' ' . ($t === 'C' ? 'l' : 'kg') : $v;
    return "page=stock-recipes.php; item={$tag}Dish$n; field=Amount of $tag$t$line; kind=number; old={$u($o)}; new={$u($nw)}";
};
$grid = function (array $rows, array $extraPost = []) use ($harnessRun, $run, $vLines, $shape, $vLog, $logShape): array {
    $r = $harnessRun(['scenario' => 'grid', 'run' => $run, 'rows' => json_encode($rows)] + $extraPost, ['verify' => [$vLines, $vLog], 'session_keys' => ['stock_msg', 'stock_err']]);
    return [$r, (array)($r['json'] ?? []), $shape($r['verify'][0] ?? []), $logShape($r['verify'][1] ?? [])];
};

// 1. The page
$r = $harnessRun(['scenario' => 'view', 'run' => $run], ['dump_html' => $dump, 'grep' => ['id="rgGridData"', 'js/stock-recipes-grid.js', 'id="rgGridHost"', 'id="rgViewBar"', 'css/sheet-grid.css']]);
$safe($r, 'Recipes page');
foreach (['id="rgGridData"', 'js/stock-recipes-grid.js', 'id="rgGridHost"', 'id="rgViewBar"', 'css/sheet-grid.css'] as $n) { check(!empty($r['found'][$n]), "Recipes page prints $n"); }
$html = is_file($dump) ? (string)file_get_contents($dump) : '';
$data = null;
if (preg_match('#<script type="application/json" id="rgGridData">(.*?)</script>#s', $html, $mm)) { $data = json_decode($mm[1], true); }
$mine = [];
foreach ((array)($data['rows'] ?? []) as $row) {
    if (strpos((string)$row['dish'], $tag) === 0) { $mine[substr((string)$row['dish'], -1) . substr((string)$row['ingredient'], -1)] = $row; }
}
ksort($mine);
check(array_keys($mine) === ['1A', '1B', '2A', '2C'], 'Grid data: the four recipe lines of the two dishes', json_encode(array_keys($mine)));
check(($mine['1A']['q'] ?? '') === '0.250000' && ($mine['1B']['y'] ?? '') === '80.00' && ($mine['2C']['cpu'] ?? '') === '2.0000' && ($mine['1A']['measure'] ?? 'x') === '',
    'Grid data: quantity to 6 decimals, yield to 2, cost per unit to 4, no drink measure', json_encode($mine['1A'] ?? null));
check(abs((float)($mine['1B']['sale_cost'] ?? 0) - 3.0) < 0.00005 && abs((float)($mine['2A']['sale_cost'] ?? 0) - 1.5) < 0.00005,
    'Grid data: cost of one sale as the dish list shows it (Dish1 3.00, Dish2 1.50)', json_encode([$mine['1B']['sale_cost'] ?? null, $mine['2A']['sale_cost'] ?? null]));
check(is_string($data['csrf'] ?? null) && ($data['csrf'] ?? '') !== '' && ($data['readOnly'] ?? null) === false, 'Grid data: carries the page token and is editable for this user');
$lid = array_map(static fn($row) => (int)$row['id'], $mine);

// 2. The grid file
if (count($lid) === 4) {
    file_put_contents($chg, json_encode([
        'changes' => [
            ['id' => $lid['1A'], 'key' => 'q', 'old' => 0.25, 'new' => '0.3'],
            ['id' => $lid['2C'], 'key' => 'y', 'old' => 100, 'new' => 90],
            ['id' => $lid['1B'], 'key' => 'y', 'old' => 80, 'new' => '80.000'], // typed back to the same value
            ['id' => $lid['2A'], 'key' => 'dish', 'old' => 'x', 'new' => 'y'],  // not an amount: never sent
        ],
        'resp' => ['ok' => true, 'saved' => 2, 'lines' => 2, 'errors' => []],
        'cells' => ['q' => '0.5', 'y' => '80', '_cpu' => 4],
    ]));
    $js = json_decode((string)shell_exec('node ' . escapeshellarg(__DIR__ . '/stock_recipes_grid_js.mjs') . ' ' . escapeshellarg($dump) . ' ' . escapeshellarg($chg) . ' 2>&1'), true);
    $rows = (array)($js['rows'] ?? []);
    check(is_array($js) && !empty($js['gridOn']) && (float)($rows[$lid['1A']]['q'] ?? 0) === 0.25 && ($rows[$lid['1A']]['readOnly'] ?? null) === false,
        'Grid file: Grid view shows the lines, amounts editable', json_encode($js));
    check(($js['lineCost'] ?? null) === '2.50', 'Grid file: line cost worked out as qty / yield x cost (0.5 / 80% x 4 = 2.50)', json_encode($js['lineCost'] ?? null));
    $rv = (array)($js['review'] ?? []);
    $byField = [];
    foreach ($rv as $e) { $byField[(string)$e['item'] . '|' . (string)$e['field']] = $e; }
    $q1 = $byField[$tag . 'Dish1: ' . $tag . 'A|Qty per portion (kg)'] ?? null;
    $y2 = $byField[$tag . 'Dish2: ' . $tag . 'C|Yield %'] ?? null;
    $c1 = $byField[$tag . 'Dish1|Cost of one sale (worked out)'] ?? null;
    $c2 = $byField[$tag . 'Dish2|Cost of one sale (worked out)'] ?? null;
    check(count($rv) === 4 && $q1 && $q1['old'] === '0.25' && $q1['new'] === '0.3' && $y2 && $y2['old'] === '100' && $y2['new'] === '90',
        'Grid file: review list shows the two real changes (the value typed back and the name cell are left off)', json_encode($rv));
    check($c1 && $c1['old'] === '3.00' && $c1['new'] === '3.50' && $c1['kind'] === 'money' && $c2 && $c2['old'] === '1.50' && $c2['new'] === '1.61',
        'Grid file: review list shows each dish\'s cost of one sale before and after (3.00 -> 3.50, 1.50 -> 1.61)', json_encode([$c1, $c2]));
    $sent = (array)($js['sent'] ?? []);
    usort($sent, static fn($a, $b) => $a['id'] <=> $b['id']);
    $wantSent = [['id' => $lid['1A'], 'key' => 'q', 'old' => '0.25', 'new' => '0.3'], ['id' => $lid['2C'], 'key' => 'y', 'old' => '100', 'new' => '90']];
    usort($wantSent, static fn($a, $b) => $a['id'] <=> $b['id']);
    check(($js['action'] ?? '') === 'grid_save' && ($js['csrf'] ?? '') === ($data['csrf'] ?? '-') && $sent === $wantSent,
        'Grid file: the review list\'s Save posts grid_save with exactly the two changes and the page token', json_encode([$js['action'] ?? null, $sent]));
    check(!empty($js['reloaded']) && ($js['result'] ?? null) === true, 'Grid file: after a good save the page reloads', json_encode([$js['reloaded'] ?? null, $js['result'] ?? null]));
    check(($js['noop']['result'] ?? null) === true && empty($js['noop']['reviewed']) && (int)($js['noop']['posts'] ?? 0) === 1,
        'Grid file: changes typed back to the saved values send nothing', json_encode($js['noop'] ?? null));

    // A refusal is shown and the grid keeps the changes (the save promise is not resolved, no reload).
    file_put_contents($chg, json_encode(['changes' => [['id' => $lid['1A'], 'key' => 'q', 'old' => 0.25, 'new' => '0.3']],
        'resp' => ['ok' => false, 'saved' => 0, 'lines' => 0, 'errors' => ['Dish1: something.']]]));
    $js = json_decode((string)shell_exec('node ' . escapeshellarg(__DIR__ . '/stock_recipes_grid_js.mjs') . ' ' . escapeshellarg($dump) . ' ' . escapeshellarg($chg) . ' 2>&1'), true);
    check(is_array($js) && empty($js['reloaded']) && strpos((string)($js['result'] ?? ''), 'threw: nothing was saved') === 0 && strpos((string)($js['note'] ?? ''), 'Not saved: Dish1: something.') === 0,
        'Grid file: a refusal is shown, nothing reloads', json_encode($js));
}

// 3. Both dishes in one grid save
[$r, $j, $after, $logs] = $grid([['id' => '@1A', 'key' => 'q', 'old' => '0.25', 'new' => '0.3'], ['id' => '@2C', 'key' => 'y', 'old' => '100', 'new' => '90']]);
$safe($r, 'Grid save two dishes');
check(($j['ok'] ?? null) === true && ($j['saved'] ?? 0) === 2 && ($j['lines'] ?? 0) === 2 && ($r['session']['stock_msg'] ?? '') === '2 recipes saved from the grid.',
    'Grid save two dishes: ok, two recipes, two lines', json_encode([$j, $r['session'] ?? null]));
$gridResult = ['1A' => [0.3, 100.0, 1], '1B' => [0.1, 80.0, 1], '2A' => [0.05, 100.0, 1], '2C' => [0.5, 90.0, 1]];
check($after === $gridResult, 'Grid save two dishes: the two changes saved, the untouched lines kept as they were', json_encode($after));
$gridLog = [$logLine(1, 'A', '0.25', '0.3')];
check($logs === $gridLog, 'Grid save logs the changed amount old -> new (one row: the yield change and untouched lines are not amounts that changed)', json_encode($logs));

// 4. The same values through the dish form, one dish at a time
$form = function (int $n, array $f, array $extraPost = []) use ($harnessRun, $run, $vLines, $shape, $vLog, $logShape): array {
    $r = $harnessRun(['scenario' => 'form', 'run' => $run, 'dish' => (string)$n, 'form' => json_encode($f)] + $extraPost, ['verify' => [$vLines, $vLog], 'session_keys' => ['stock_msg', 'stock_err']]);
    return [$r, $shape($r['verify'][0] ?? []), $logShape($r['verify'][1] ?? [])];
};
[$r1, $f1, $l1] = $form(1, ['ingredient_id' => ['@A', '@B'], 'quantity_per_portion' => ['0.3', '0.1'], 'yield_percent' => ['100', '80']]);
$safe($r1, 'Dish form Dish1');
[$r2, $f2, $l2] = $form(2, ['ingredient_id' => ['@A', '@C'], 'quantity_per_portion' => ['0.05', '0.5'], 'yield_percent' => ['100', '90']]);
$safe($r2, 'Dish form Dish2');
check(($r1['session']['stock_msg'] ?? '') === 'Recipe saved with 2 ingredient(s).' && empty($r1['session']['stock_err']), 'Dish form: saved as before', json_encode($r1['session'] ?? null));
$same = ['1A' => $f1['1A'] ?? null, '1B' => $f1['1B'] ?? null, '2A' => $f2['2A'] ?? null, '2C' => $f2['2C'] ?? null];
check($same === $gridResult, 'Dish form: the same recipe lines as the grid save', json_encode([$same, $gridResult]));
check($l1 === $gridLog && $l2 === [], 'Dish form logs exactly what the grid logs (Dish1 0.25 -> 0.3; Dish2 changed only a yield: nothing)', json_encode([$l1, $l2]));

// 4b. Amount log: unchanged, lines added and removed, recipe removed, sentence as Staff activity shows it
[$r, $f, $l] = $form(1, ['ingredient_id' => ['@A', '@B'], 'quantity_per_portion' => ['0.250000', '0.1'], 'yield_percent' => ['100', '80']]);
$safe($r, 'Unchanged form save');
check($f === $start && $l === [] && empty($r['session']['stock_err']), 'Unchanged save (0.250000 = 0.25): saved, nothing logged', json_encode([$l, $r['session'] ?? null]));
[$r, $f, $l] = $form(1, ['ingredient_id' => ['@A', '@C'], 'quantity_per_portion' => ['0.25', '0.2'], 'yield_percent' => ['100', '100']]);
$safe($r, 'Line added and removed');
check(($f['1C'] ?? null) === [0.2, 100.0, 1] && !isset($f['1B']) && $l === [$logLine(1, 'B', '0.1', 'removed'), $logLine(1, 'C', 'none', '0.2')],
    'Line added and removed: B logged 0.1 -> removed, C logged none -> 0.2, A unchanged not logged', json_encode([$f, $l]));
require_once __DIR__ . '/../../admin/includes/value-change-log.php';
$sent = array_map(static fn($d) => rh_value_log_sentence(str_replace('; item=', '; id=1; item=', $d)), $l);
check($sent === ["Changed {$tag}Dish1 Amount of {$tag}B from 0.1 kg to removed", "Changed {$tag}Dish1 Amount of {$tag}C from none to 0.2 l"],
    'Staff activity reads them plainly, with the unit ("from 0.1 kg to removed", "from none to 0.2 l")', json_encode($sent));
$sent = array_map(static fn($d) => rh_value_log_sentence(str_replace('; item=', '; id=1; item=', $d)), [$logLine(1, 'A', '0.25', '0.3')]);
check($sent === ["Changed {$tag}Dish1 Amount of {$tag}A from 0.25 kg to 0.3 kg"], 'A changed amount reads "from 0.25 kg to 0.3 kg"', json_encode($sent));

// 4b-2. Recipe deleted: every removed amount is logged; the lines go with it
$del = function (int $n, array $extraPost = []) use ($harnessRun, $run, $vLines, $shape, $vLog, $logShape): array {
    $r = $harnessRun(['scenario' => 'delete', 'run' => $run, 'dish' => (string)$n] + $extraPost, ['verify' => [$vLines, $vLog], 'session_keys' => ['stock_msg', 'stock_err']]);
    return [$r, $shape($r['verify'][0] ?? []), $logShape($r['verify'][1] ?? [])];
};
[$r, $f, $l] = $del(1);
$safe($r, 'Recipe deleted');
check(!isset($f['1A']) && !isset($f['1B']) && isset($f['2A']) && ($r['session']['stock_msg'] ?? '') === 'Recipe deleted.'
    && $l === [$logLine(1, 'A', '0.25', 'removed'), $logLine(1, 'B', '0.1', 'removed')], 'Delete recipe: lines gone, each amount logged "x kg -> removed"', json_encode([$f, $l, $r['session'] ?? null]));
[$r, $f, $l] = $del(1, ['logfail' => '1']);
$safe($r, 'Recipe delete, log fails');
check($f === $start && $l === [] && strpos((string)($r['session']['stock_err'] ?? ''), 'change log could not be written') !== false && empty($r['session']['stock_msg']),
    'Delete recipe, log fails: error shown, nothing deleted', json_encode([$f, $r['session'] ?? null]));

// 4b-3. An old recipe with the same ingredient twice (A 0.25 and A 0.15): both lines are logged
[$r, $f, $l] = $form(1, ['ingredient_id' => ['@A', '@B'], 'quantity_per_portion' => ['0.3', '0.1'], 'yield_percent' => ['100', '80']], ['dup' => '1']);
$safe($r, 'Same ingredient twice');
check(($f['1A'] ?? null) === [0.3, 100.0, 1] && $l === [$logLine(1, 'A', '0.25', '0.3', ' (line 1)'), $logLine(1, 'A', '0.15', 'removed', ' (line 2)')],
    'Same ingredient twice: line 1 0.25 kg -> 0.3 kg and line 2 0.15 kg -> removed, both logged', json_encode([$f, $l]));
[$r, $f, $l] = $del(1, ['dup' => '1']);
$safe($r, 'Same ingredient twice, deleted');
check($l === [$logLine(1, 'A', '0.25', 'removed', ' (line 1)'), $logLine(1, 'A', '0.15', 'removed', ' (line 2)'), $logLine(1, 'B', '0.1', 'removed')],
    'Same ingredient twice, recipe deleted: all three lines logged', json_encode($l));
[$r, $f, $l] = $form(2, ['ingredient_id' => [], 'quantity_per_portion' => [], 'yield_percent' => []]);
$safe($r, 'Recipe removed');
check(!isset($f['2A']) && !isset($f['2C']) && $l === [$logLine(2, 'A', '0.05', 'removed'), $logLine(2, 'C', '0.5', 'removed')]
    && ($r['session']['stock_msg'] ?? '') === 'Recipe removed (no ingredients).', 'Every line taken out: recipe removed, each amount logged -> removed', json_encode([$f, $l]));

// 4c. The log cannot be written: nothing is saved (grid and form)
[$r, $j, $after, $logs] = $grid([['id' => '@1A', 'key' => 'q', 'old' => '0.25', 'new' => '0.3']], ['logfail' => '1']);
$safe($r, 'Grid save, log fails');
check(($j['ok'] ?? null) === false && strpos(implode(' ', (array)($j['errors'] ?? [])), 'change log could not be written') !== false && $after === $start && $logs === []
    && strpos((string)($r['raw'] ?? ''), 'already loaded') === false, 'Grid save, log fails: refused, nothing saved', json_encode([$j, $after, $logs]));
[$r, $f, $l] = $form(1, ['ingredient_id' => ['@A', '@B'], 'quantity_per_portion' => ['0.3', '0.1'], 'yield_percent' => ['100', '80']], ['logfail' => '1']);
$safe($r, 'Dish form, log fails');
check($f === $start && $l === [] && strpos((string)($r['session']['stock_err'] ?? ''), 'change log could not be written') !== false && empty($r['session']['stock_msg']),
    'Dish form, log fails: error shown, nothing saved', json_encode([$f, $r['session'] ?? null]));

// 5. Refused: nothing saved
[$r, $j, $after] = $grid([['id' => '@1A', 'key' => 'q', 'old' => '0.25', 'new' => '0.3'], ['id' => '@2C', 'key' => 'y', 'old' => '100', 'new' => '150']]);
$safe($r, 'Bad yield');
check(($j['ok'] ?? null) === false && strpos(implode(' ', (array)($j['errors'] ?? [])), $tag . 'Dish2: Yield percent must be above 0 and at most 100.') !== false,
    'Bad yield: refused, naming the dish and Save recipe\'s own message', json_encode($j));
check($after === $start && empty($r['session']['stock_msg']), 'Bad yield: nothing saved, not even Dish1\'s good change', json_encode($after));

[$r, $j, $after] = $grid([['id' => '@1A', 'key' => 'q', 'old' => '0.2', 'new' => '0.3']]);
$safe($r, 'Stale value');
check(($j['ok'] ?? null) === false && strpos(implode(' ', (array)($j['errors'] ?? [])), 'changed by someone else') !== false && $after === $start,
    'Stale value: refused (saved 0.25, the page had 0.2), nothing saved', json_encode([$j, $after]));

[$r, $j, $after] = $grid([['id' => '@1A', 'key' => 'q', 'old' => '0.250000', 'new' => '']]);
$safe($r, 'Blank value');
check(($j['ok'] ?? null) === false && strpos(implode(' ', (array)($j['errors'] ?? [])), 'use List view') !== false && $after === $start,
    'Blank value: refused (taking a line out is List view), nothing saved', json_encode([$j, $after]));

[$r, $j, $after] = $grid([['id' => '@1A', 'key' => 'q', 'old' => '0.25', 'new' => '0'], ['id' => '@1B', 'key' => 'q', 'old' => '0.1', 'new' => 'abc']]);
$safe($r, 'Zero / not a number');
check(($j['ok'] ?? null) === false && $after === $start, 'Zero or not a number: refused by Save recipe\'s own check, nothing saved', json_encode([$j, $after]));

[$r, $j, $after] = $grid([['id' => '@1A', 'key' => 'q', 'old' => '0.25', 'new' => '0.3'], ['id' => 2147483000, 'key' => 'q', 'old' => '1', 'new' => '2']]);
$safe($r, 'Unknown line');
check(($j['ok'] ?? null) === false && strpos(implode(' ', (array)($j['errors'] ?? [])), 'removed or replaced') !== false && $after === $start,
    'Unknown line: refused, nothing saved', json_encode([$j, $after]));

[$r, $j, $after] = $grid([['id' => '@1A', 'key' => 'q', 'old' => '0.25', 'new' => '0.3'], ['id' => '@1A', 'key' => 'q', 'old' => '0.25', 'new' => '0.4']]);
$safe($r, 'Same line twice');
check(($j['ok'] ?? null) === false && $after === $start, 'Same line twice: refused, nothing saved', json_encode([$j, $after]));

[$r, $j, $after] = $grid([['id' => '@1A', 'key' => 'portions', 'old' => '1', 'new' => '2']]);
$safe($r, 'Other field');
check(($j['ok'] ?? null) === false && $after === $start, 'A field other than amount or yield: refused, nothing saved', json_encode([$j, $after]));

[$r, $j, $after] = $grid([['id' => '@1A', 'key' => 'q', 'old' => '0.25', 'new' => '0.3']], ['csrf_token_override' => 'bad-token']);
$safe($r, 'Bad token');
check(($j['ok'] ?? null) === false && strpos(implode(' ', (array)($j['errors'] ?? [])), 'Security token') !== false && $after === $start,
    'Bad security token: refused, nothing saved', json_encode([$j, $after]));

// Static
$src = (string)file_get_contents('admin/js/stock-recipes-grid.js');
check(substr_count($src, "fd.append('action', 'grid_save')") === 1 && strpos($src, 'RhSheetReview.open') !== false && strpos($src, '.submit(') === false,
    'Grid file posts only grid_save, and only from the review list');
$page = str_replace("\r\n", "\n", (string)file_get_contents('admin/stock-recipes.php')); // a CRLF checkout reads the same
check(substr_count($page, 'rh_recipe_validate_lines($pdo,') === 2 && substr_count($page, 'rh_recipe_write($pdo,') === 2,
    'Dish form and grid save use the same line checks and write');
check(strpos($page, "catch (PDOException \$e) {\n                        throw \$e;") !== false, 'Grid save rethrows a database error before the per-dish catch');

// Nothing left behind (a second look from this connection)
$left = (int)$pdo->query("SELECT COUNT(*) FROM stock_ingredients WHERE name LIKE 'ZZT RCG $run %'")->fetchColumn()
    + (int)$pdo->query("SELECT COUNT(*) FROM menu_items WHERE item_name LIKE 'ZZT RCG $run %'")->fetchColumn()
    + (int)$pdo->query("SELECT COUNT(*) FROM menu_categories WHERE name LIKE 'ZZT RCG $run %'")->fetchColumn();
check($left === 0, 'Rollback: no test items, dishes or menu category left', (string)$left);
$logs = $pdo->prepare('SELECT COUNT(*) FROM admin_activity_log WHERE id > ? AND (details LIKE ? OR details LIKE ?)');
$logs->execute([$logMax, '%ZZT RCG ' . $run . '%', '%stock-recipes.php%']);
check((int)$logs->fetchColumn() === 0, 'Rollback: no log rows left');

@unlink($dump);
@unlink($chg);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
