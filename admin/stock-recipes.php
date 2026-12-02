<?php

/**
 * Stock Management — Recipes
 *
 * Two-panel UI: left side menu items needing/with recipes, right side the
 * recipe ingredient list with quantity_per_portion and yield_percent.
 * Includes food cost % indicator.
 */
require_once 'admin-init.php';
require_once '../includes/alert.php';
require_once __DIR__ . '/../includes/form-validation.php';
require_once __DIR__ . '/includes/menu-recipe-lib.php';
require_once __DIR__ . '/includes/value-change-log.php'; // recipe amounts: each change old -> new (owner 2026-11-29)

$user = [
    'id' => $_SESSION['admin_user_id'],
    'username' => $_SESSION['admin_username'],
    'role' => $_SESSION['admin_role'],
    'full_name' => $_SESSION['admin_full_name']
];
$message = '';
$error = '';
$current_page = basename($_SERVER['PHP_SELF']);
$currency_symbol = getSetting('currency_symbol');

if (!ensureStockTablesExist()) {
    $error = 'Stock tables not yet created. Please run admin/migrations/015_stock_management.php first.';
}

if (!function_exists('rh_recipe_validate_lines')) {
    /**
     * save_recipe's line checks, moved here unchanged (SHEET_VIEW_PLAN S8) so the grid save uses the very same ones:
     * ingredient exists and is not archived, quantity/yield numeric and in range, no ingredient twice, a drink measure
     * worked out into the stock unit here (never taken from the screen). Blank lines and lines marked for deletion are
     * skipped. Returns [[ingredient_id, qty, yield, [entry_measure, entry_qty, entry_ml]], ...].
     * @throws RuntimeException naming the problem
     */
    function rh_recipe_validate_lines(PDO $pdo, array $ingIds, array $qtys, array $yields, $delim, array $measures, bool $drink): array
    {
        // Validate every kept line up front: ingredient exists, quantity/yield numeric and in range,
        // and the same ingredient is not repeated.
        $lines = [];
        $seenIng = [];
        $dmList = $drink ? rh_drink_measures_list() : [];
        $ingNameStmt = $pdo->prepare("SELECT name, unit, is_archived" . ($drink ? rh_drink_ing_cols('') : '') . " FROM stock_ingredients WHERE id = ?");
        $count = count($ingIds);
        for ($k = 0; $k < $count; $k++) {
            if (!empty($delim[$k])) continue;
            $iid = (int)($ingIds[$k] ?? 0);
            $qRaw = trim((string)($qtys[$k] ?? ''));
            if ($qRaw === '' || ($qRaw !== '' && is_numeric($qRaw) && (float)$qRaw == 0.0 && $iid <= 0)) continue; // blank line
            if ($iid <= 0) throw new RuntimeException('Choose an ingredient for every recipe line that has a quantity.');
            if (!is_numeric($qRaw) || (float)$qRaw <= 0 || (float)$qRaw > 99999999) {
                throw new RuntimeException('Each ingredient quantity must be a number greater than zero.');
            }
            $yRaw = trim((string)($yields[$k] ?? '100'));
            if ($yRaw === '') $yRaw = '100';
            if (!is_numeric($yRaw) || (float)$yRaw <= 0 || (float)$yRaw > 100) {
                throw new RuntimeException('Yield percent must be above 0 and at most 100.');
            }
            $ingNameStmt->execute([$iid]);
            $ingRow = $ingNameStmt->fetch(PDO::FETCH_ASSOC);
            if (!$ingRow) throw new RuntimeException('A selected ingredient no longer exists.');
            $ingName = (string)$ingRow['name'];
            if ((int)$ingRow['is_archived'] === 1) {
                // An archived item must not move stock: a recipe line would deduct it on every sale.
                throw new RuntimeException('"' . $ingName . '" is archived, so it cannot be used in a recipe. Remove that line or choose another ingredient (or restore the item on the Ingredients page first).');
            }
            if (isset($seenIng[$iid])) {
                throw new RuntimeException('"' . $ingName . '" appears more than once in this recipe. Combine the quantities into one line.');
            }
            $seenIng[$iid] = true;
            $qty = (float)$qRaw;
            $entry = [null, null, null];
            $mRaw = trim((string)($measures[$k] ?? ''));
            if ($mRaw !== '') {
                // Typed as a drink measure: the stock figure is worked out here, never taken from the screen.
                if (!$drink) {
                    throw new RuntimeException($ingName . ': drink measures are not set up yet. Type the amount in ' . $ingRow['unit'] . '.');
                }
                try {
                    $conv = rh_drink_measure_to_stock((float)$qRaw, $mRaw, $ingRow, $dmList);
                } catch (RuntimeException $ce) {
                    throw new RuntimeException($ingName . ': ' . $ce->getMessage());
                }
                $qty = $conv['qty'];
                $entry = [$conv['name'], round((float)$qRaw, 4), $conv['ml'] !== null ? round((float)$conv['ml'], 4) : null];
            }
            $lines[] = [$iid, $qty, (float)$yRaw, $entry];
        }
        return $lines;
    }

    /**
     * save_recipe's write, moved here unchanged (SHEET_VIEW_PLAN S8): find or create the dish's recipe, replace all its
     * lines, remove the recipe when no line is left. The caller holds the 'stock_recipe' lock and the transaction.
     * Every amount that really changed is logged here, in the same transaction, for both the dish form and the grid
     * (rh_recipe_amount_log). Returns the number of lines saved (0 = the recipe was removed).
     * @throws RuntimeException when the change log cannot be written (the caller rolls the whole save back)
     */
    function rh_recipe_write(PDO $pdo, int $itemId, string $type, int $portions, array $lines, $userId, bool $drink): int
    {
        // Find or create recipe (one recipe per menu item + type)
        $rs = $pdo->prepare("SELECT id FROM stock_recipes WHERE menu_item_id = ? AND menu_type = ?");
        $rs->execute([$itemId, $type]);
        $recipeId = (int)($rs->fetchColumn() ?: 0);
        $oldAmounts = $recipeId > 0 ? rh_recipe_amount_lines($pdo, $recipeId) : [];
        if ($recipeId === 0) {
            $ins = $pdo->prepare("INSERT INTO stock_recipes (menu_item_id, menu_type, portions_per_recipe, created_by) VALUES (?, ?, ?, ?)");
            $ins->execute([$itemId, $type, $portions, $userId]);
            $recipeId = (int)$pdo->lastInsertId();
        } else {
            $upd = $pdo->prepare("UPDATE stock_recipes SET portions_per_recipe = ?, updated_at = NOW() WHERE id = ?");
            $upd->execute([$portions, $recipeId]);
        }

        // Wipe all ingredients then re-insert (simple & atomic)
        $pdo->prepare("DELETE FROM stock_recipe_ingredients WHERE recipe_id = ?")->execute([$recipeId]);

        $insIng = $drink
            ? $pdo->prepare("INSERT INTO stock_recipe_ingredients (recipe_id, ingredient_id, quantity_per_portion, yield_percent, entry_measure, entry_qty, entry_ml) VALUES (?, ?, ?, ?, ?, ?, ?)")
            : $pdo->prepare("INSERT INTO stock_recipe_ingredients (recipe_id, ingredient_id, quantity_per_portion, yield_percent) VALUES (?, ?, ?, ?)");
        $saved = 0;
        foreach ($lines as $ln) {
            $insIng->execute($drink ? [$recipeId, $ln[0], $ln[1], $ln[2], $ln[3][0], $ln[3][1], $ln[3][2]] : [$recipeId, $ln[0], $ln[1], $ln[2]]);
            $saved++;
        }

        if ($saved === 0) {
            // Empty recipe → delete it altogether
            $pdo->prepare("DELETE FROM stock_recipes WHERE id = ?")->execute([$recipeId]);
        }

        $newAmounts = [];
        foreach ($lines as $ln) { $newAmounts[] = [(int)$ln[0], (float)$ln[1]]; }
        rh_recipe_amount_log($pdo, $itemId, $oldAmounts, $newAmounts);
        return $saved;
    }

    /** A recipe's saved lines in their saved order, as rh_recipe_amount_log takes them: [[ingredient_id, qty per portion], ...]. */
    function rh_recipe_amount_lines(PDO $pdo, int $recipeId): array
    {
        $oa = $pdo->prepare("SELECT ingredient_id, quantity_per_portion FROM stock_recipe_ingredients WHERE recipe_id = ? ORDER BY id");
        $oa->execute([$recipeId]);
        $out = [];
        foreach ($oa->fetchAll(PDO::FETCH_ASSOC) as $r) { $out[] = [(int)$r['ingredient_id'], (float)$r['quantity_per_portion']]; }
        return $out;
    }

    /**
     * Value change log for recipe amounts (owner 2026-11-29): one "value_change" row per recipe line whose amount per
     * portion really changed (compared at 6 decimals, as saved). Item = the dish, field = "Amount of <ingredient>",
     * kind number, each amount followed by the ingredient's stock unit ("0.25 kg -> 0.3 kg"). A line added reads
     * "none -> 0.25 kg", a line removed "0.25 kg -> removed" (also when the whole recipe is deleted). An old recipe that
     * holds the same ingredient on more than one line logs each line ("Amount of Flour (line 2)"), paired in saved order.
     * Runs inside the caller's transaction; a failed log write throws, so the recipe and its log are saved together or
     * not at all. $old / $new: [[ingredient_id, quantity per portion], ...] in line order.
     * @throws RuntimeException
     */
    function rh_recipe_amount_log(PDO $pdo, int $itemId, array $old, array $new): void
    {
        $fmt = static fn(float $q): string => number_format(round($q, 6), 6, '.', '');
        $byIng = [];
        foreach (['o' => $old, 'n' => $new] as $side => $list) {
            foreach ($list as $ln) { $byIng[(int)$ln[0]][$side][] = $fmt((float)$ln[1]); }
        }
        $ids = [];
        foreach ($byIng as $iid => $sides) {
            $o = $sides['o'] ?? [];
            $n = $sides['n'] ?? [];
            $cnt = max(count($o), count($n));
            for ($i = 0; $i < $cnt; $i++) {
                if (($o[$i] ?? null) !== ($n[$i] ?? null)) $ids[] = [$iid, $cnt > 1 ? $i + 1 : 0, $o[$i] ?? null, $n[$i] ?? null];
            }
        }
        if (!$ids) return;
        $ingIds = array_values(array_unique(array_map(static fn($x) => $x[0], $ids)));
        $ph = implode(',', array_fill(0, count($ingIds), '?'));
        $ns = $pdo->prepare("SELECT id, name, unit FROM stock_ingredients WHERE id IN ($ph)");
        $ns->execute($ingIds);
        $names = [];
        $units = [];
        foreach ($ns->fetchAll(PDO::FETCH_ASSOC) as $r) { $names[(int)$r['id']] = (string)$r['name']; $units[(int)$r['id']] = trim((string)($r['unit'] ?? '')); }
        $ds = $pdo->prepare("SELECT item_name FROM menu_items WHERE id = ?");
        $ds->execute([$itemId]);
        $dish = (string)($ds->fetchColumn() ?: '');
        $changes = [];
        foreach ($ids as [$iid, $lineNo, $o, $n]) {
            $changes[] = ['page' => 'stock-recipes.php', 'item' => $dish, 'id' => $itemId,
                'field' => 'Amount of ' . ($names[$iid] ?? 'item #' . $iid) . ($lineNo > 0 ? ' (line ' . $lineNo . ')' : ''), 'kind' => 'number',
                'old' => $o ?? 'none', 'new' => $n ?? 'removed', 'unit' => $units[$iid] ?? ''];
        }
        usort($changes, static fn($a, $b) => strcmp($a['field'], $b['field']));
        $logged = rh_value_log_record($pdo, $changes);
        if ($logged['failed'] > 0) {
            throw new RuntimeException('Nothing was saved: the recipe change log could not be written. Please try again.');
        }
    }

    /** A stored yield as the recipe form shows and posts it: 0 / blank (old rows) count as 100 %, as every deduction does. */
    function rh_recipe_grid_yield($v): float
    {
        return ($v === null || (float)$v <= 0) ? 100.0 : (float)$v;
    }

    /**
     * Grid save (SHEET_VIEW_PLAN S8): quantity per portion ('q') and yield % ('y') changed on recipe lines of any number of
     * dishes, all or none. $changes = [{id: stock_recipe_ingredients.id, key: 'q'|'y', old, new}]. Each touched dish is
     * rebuilt exactly as its recipe form would post it (every line, untouched ones as saved, a line typed as a drink
     * measure posted in that measure again) and goes through save_recipe's own checks and write
     * (rh_recipe_validate_lines + rh_recipe_write), under the same lock, in ONE transaction. Stale check: every "old"
     * must still be the saved figure (6 decimals for quantity, 2 for yield). Changes only future sales.
     * Returns ['ok' => bool, 'saved' => dishes saved, 'lines' => lines changed, 'errors' => [text]].
     */
    function rh_recipe_grid_save(PDO $pdo, array $changes, array $user): array
    {
        $refuse = static fn(array $errors): array => ['ok' => false, 'saved' => 0, 'lines' => 0, 'errors' => $errors];
        if (!$changes) return $refuse(['There were no changes to save.']);
        if (count($changes) > 3000) return $refuse(['Too many changes in one save. Save them in smaller groups.']);
        $want = [];
        foreach ($changes as $c) {
            if (!is_array($c) || !isset($c['id'], $c['key']) || !is_numeric($c['id']) || (int)$c['id'] <= 0 || !in_array($c['key'], ['q', 'y'], true)
                || (isset($c['old']) && !is_scalar($c['old'])) || (isset($c['new']) && !is_scalar($c['new']))) {
                return $refuse(['The changes were not sent correctly. Reload the page and try again.']);
            }
            $lid = (int)$c['id'];
            if (isset($want[$lid][$c['key']])) return $refuse(['The same recipe line was sent twice. Reload the page and try again.']);
            $want[$lid][$c['key']] = ['old' => isset($c['old']) ? trim((string)$c['old']) : '', 'new' => isset($c['new']) ? trim((string)$c['new']) : ''];
        }
        $drink = rh_stock_drink_ready($pdo);
        $dmList = $drink ? rh_drink_measures_list() : [];
        $userId = $user['id'] ?? 0;

        return rh_with_create_lock($pdo, 'stock_recipe', static function () use ($pdo, $want, $drink, $dmList, $userId, $refuse): array {
            $pdo->beginTransaction();
            try {
                $ids = array_keys($want);
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $own = $pdo->prepare("SELECT id, recipe_id FROM stock_recipe_ingredients WHERE id IN ($ph) FOR UPDATE");
                $own->execute($ids);
                $recipeOf = [];
                foreach ($own->fetchAll(PDO::FETCH_ASSOC) as $r) { $recipeOf[(int)$r['id']] = (int)$r['recipe_id']; }
                $gone = array_diff($ids, array_keys($recipeOf));
                if ($gone) {
                    $pdo->rollBack();
                    return $refuse([count($gone) . ' changed recipe ' . (count($gone) === 1 ? 'line was' : 'lines were') . ' removed or replaced since the page was opened. Nothing was saved. Reload the page and type the changes again.']);
                }
                $recSel = $pdo->prepare("SELECT sr.id, sr.menu_item_id, sr.menu_type, sr.portions_per_recipe, mi.item_name FROM stock_recipes sr LEFT JOIN menu_items mi ON mi.id = sr.menu_item_id WHERE sr.id = ? FOR UPDATE");
                $lockLines = $pdo->prepare("SELECT id FROM stock_recipe_ingredients WHERE recipe_id = ? FOR UPDATE");
                $lineSel = $pdo->prepare("SELECT sri.*, i.name AS ingredient_name, i.unit, i.cost_per_unit" . ($drink ? rh_drink_ing_cols('i') : '') . "
                    FROM stock_recipe_ingredients sri INNER JOIN stock_ingredients i ON i.id = sri.ingredient_id WHERE sri.recipe_id = ? ORDER BY i.name");
                $errors = [];
                $plan = [];
                $changedLines = 0;
                foreach (array_unique(array_values($recipeOf)) as $rid) {
                    $recSel->execute([$rid]);
                    $rec = $recSel->fetch(PDO::FETCH_ASSOC);
                    $dish = $rec && $rec['item_name'] !== null ? (string)$rec['item_name'] : 'Recipe #' . $rid;
                    try {
                        if (!$rec || $rec['item_name'] === null) throw new RuntimeException('the menu item no longer exists.');
                        $type = rh_menu_item_slug($pdo, (int)$rec['menu_item_id']);
                        if ($type !== (string)$rec['menu_type']) throw new RuntimeException('the dish has moved to another menu category since this recipe was saved. Open it in List view.');
                        $lockLines->execute([$rid]);
                        $lineSel->execute([$rid]);
                        $all = $lineSel->fetchAll(PDO::FETCH_ASSOC);
                        $ingIds = []; $qtys = []; $yields = []; $measures = [];
                        foreach ($all as $ln) {
                            $lid = (int)$ln['id'];
                            $ing = $ln + ['name' => (string)$ln['ingredient_name']];
                            $entry = $drink ? rh_drink_line_entry($ln, $ing, $dmList) : null;
                            $savedQ = number_format((float)$ln['quantity_per_portion'], 6, '.', '');
                            $savedY = number_format(rh_recipe_grid_yield($ln['yield_percent']), 2, '.', '');
                            $q = $entry !== null ? (string)$entry['qty'] : $savedQ;
                            $m = $entry !== null ? (string)$entry['measure'] : '';
                            $y = $savedY;
                            foreach ($want[$lid] ?? [] as $key => $ch) {
                                $label = '"' . (string)$ln['ingredient_name'] . '"';
                                $saved = $key === 'q' ? $savedQ : $savedY;
                                $dec = $key === 'q' ? 6 : 2;
                                if (!is_numeric(str_replace(',', '', $ch['old'])) || number_format((float)str_replace(',', '', $ch['old']), $dec, '.', '') !== $saved) {
                                    throw new RuntimeException($label . ' was changed by someone else since the page was opened (now ' . rtrim(rtrim($saved, '0'), '.') . '). Reload the page.');
                                }
                                if ($ch['new'] === '') {
                                    throw new RuntimeException($label . ': type ' . ($key === 'q' ? 'a quantity above 0' : 'a yield above 0 and at most 100') . '. To take an ingredient out of the recipe, use List view.');
                                }
                                if ($key === 'q') {
                                    if ($entry !== null) throw new RuntimeException($label . ' is typed as a drink measure (' . $entry['measure'] . '). Change it in List view.');
                                    $q = $ch['new'];
                                } else {
                                    $y = $ch['new'];
                                }
                                $changedLines++;
                            }
                            $ingIds[] = (string)$ln['ingredient_id']; $qtys[] = $q; $yields[] = $y; $measures[] = $m;
                        }
                        $lines = rh_recipe_validate_lines($pdo, $ingIds, $qtys, $yields, [], $measures, $drink);
                        if (count($lines) !== count($all)) throw new RuntimeException('a line would be dropped. Open it in List view.');
                        $plan[] = [(int)$rec['menu_item_id'], $type, max(1, (int)$rec['portions_per_recipe']), $lines];
                    } catch (PDOException $e) {
                        throw $e;
                    } catch (RuntimeException $e) {
                        $errors[] = $dish . ': ' . $e->getMessage();
                    }
                }
                if ($errors) {
                    $pdo->rollBack();
                    return $refuse($errors);
                }
                foreach ($plan as [$itemId, $type, $portions, $lines]) {
                    rh_recipe_write($pdo, $itemId, $type, $portions, $lines, $userId, $drink);
                }
                $pdo->commit();
                return ['ok' => true, 'saved' => count($plan), 'lines' => $changedLines, 'errors' => []];
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        });
    }
}

/* Grid save (SHEET_VIEW_PLAN S8, owner FEATURE 2026-11-26): recipe line amounts changed in the grid, JSON in and out.
 * Same page permission, same checks and write as Save recipe, all or none. */
if (!$error && $_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'grid_save') {
    $gsOut = ['ok' => false, 'saved' => 0, 'lines' => 0, 'errors' => []];
    if (!validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        $gsOut['errors'][] = 'Security token invalid. Please reload the page.';
        http_response_code(403);
    } else {
        $gsRows = json_decode((string)($_POST['rows_json'] ?? ''), true);
        if (!is_array($gsRows) || ($gsRows && array_keys($gsRows) !== range(0, count($gsRows) - 1))) {
            $gsOut['errors'][] = 'The changes were not sent correctly. Reload the page and try again.';
        } else {
            try {
                $gsOut = rh_recipe_grid_save($pdo, $gsRows, $user);
                if ($gsOut['ok']) {
                    $_SESSION['stock_msg'] = $gsOut['saved'] . ' ' . ($gsOut['saved'] === 1 ? 'recipe' : 'recipes') . ' saved from the grid.';
                    rh_clear_stock_dashboard_cache();
                }
            } catch (Throwable $e) {
                error_log('stock-recipes grid save: ' . $e->getMessage());
                $gsOut = ['ok' => false, 'saved' => 0, 'lines' => 0, 'errors' => [$e instanceof RuntimeException && !($e instanceof PDOException)
                    ? $e->getMessage() : 'The changes could not be saved. Nothing was saved. Reload the page and try again.']];
            }
        }
    }
    if (empty($gsOut['ok']) && http_response_code() < 400) {
        http_response_code(409); // refused: nothing saved
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($gsOut, JSON_UNESCAPED_UNICODE);
    exit;
}

// AJAX endpoint: get a recipe by menu item
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_recipe') {
    header('Content-Type: application/json');
    $itemId = (int)($_GET['menu_item_id'] ?? 0);
    $typeRaw = trim($_GET['menu_type'] ?? '');
    try {
        // Validate slug against menu_categories
        $type = rh_menu_item_slug($pdo, $itemId); // the item's own category slug (what the till sells it under)

        // Menu item details from unified table
        $stmt = $pdo->prepare("SELECT mi.id, mi.item_name AS name, mi.price FROM menu_items mi WHERE mi.id = ?");
        $stmt->execute([$itemId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            echo json_encode(['ok' => false, 'error' => 'Menu item not found']);
            exit;
        }

        // Recipe?
        $rs = $pdo->prepare("SELECT id, portions_per_recipe FROM stock_recipes WHERE menu_item_id = ? AND menu_type = ?");
        $rs->execute([$itemId, $type]);
        $recipe = $rs->fetch(PDO::FETCH_ASSOC);
        $recipeId = $recipe['id'] ?? null;

        $ingredients = [];
        if ($recipeId) {
            $drink = rh_stock_drink_ready($pdo);
            $stm = $pdo->prepare("
                SELECT sri.*, i.name AS ingredient_name, i.name, i.unit, i.cost_per_unit" . ($drink ? rh_drink_ing_cols('i') : '') . "
                FROM stock_recipe_ingredients sri
                INNER JOIN stock_ingredients i ON i.id = sri.ingredient_id
                WHERE sri.recipe_id = ?
                ORDER BY i.name
            ");
            $stm->execute([$recipeId]);
            $ingredients = $stm->fetchAll(PDO::FETCH_ASSOC);
            if ($drink) {
                // A line typed as a drink measure ("2 shots") is shown that way again while it still gives the saved figure.
                $dmList = rh_drink_measures_list();
                foreach ($ingredients as &$ln) {
                    $ln['entry_match'] = rh_drink_line_entry($ln, $ln, $dmList);
                }
                unset($ln);
            }
        }
        echo json_encode([
            'ok' => true,
            'item' => $item,
            'recipe_id' => $recipeId ? (int)$recipeId : null,
            'portions_per_recipe' => $recipe ? (int)$recipe['portions_per_recipe'] : 1,
            'ingredients' => $ingredients
        ]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if (!$error && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!validateCsrfToken($token)) {
        $error = 'Security token invalid.';
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'save_recipe') {
                $itemId = (int)($_POST['menu_item_id'] ?? 0);
                $typeRaw = trim($_POST['menu_type'] ?? 'food');
                $type = rh_menu_item_slug($pdo, $itemId);
                $portions = max(1, (int)($_POST['portions_per_recipe'] ?? 1));
                $ingIds   = $_POST['ingredient_id'] ?? [];
                $qtys     = $_POST['quantity_per_portion'] ?? [];
                $yields   = $_POST['yield_percent'] ?? [];
                $delim    = $_POST['delete_ingredient'] ?? [];
                $measures = $_POST['entry_measure'] ?? []; // drink measure each line was typed in ('' = the stock unit)

                if ($itemId <= 0) throw new RuntimeException('Menu item required.');
                if (!is_array($ingIds) || !is_array($qtys) || !is_array($yields) || !is_array($measures)) {
                    throw new RuntimeException('Recipe lines are malformed.');
                }
                if ($portions > 10000) throw new RuntimeException('Portions per recipe is too large.');
                $miChk = $pdo->prepare("SELECT COUNT(*) FROM menu_items WHERE id = ?");
                $miChk->execute([$itemId]);
                if ((int)$miChk->fetchColumn() === 0) throw new RuntimeException('Menu item not found.');

                // Validate every kept line up front (rh_recipe_validate_lines, shared with the grid save).
                $drink = rh_stock_drink_ready($pdo);
                $lines = rh_recipe_validate_lines($pdo, $ingIds, $qtys, $yields, $delim, $measures, $drink);

                rh_with_create_lock($pdo, 'stock_recipe', function () use ($pdo, $itemId, $type, $portions, $lines, $user, $drink, &$message) {
                    $pdo->beginTransaction();
                    $saved = rh_recipe_write($pdo, $itemId, $type, $portions, $lines, $user['id'], $drink);
                    if ($saved === 0) {
                        $message = 'Recipe removed (no ingredients).';
                    } else {
                        $message = "Recipe saved with {$saved} ingredient(s).";
                    }
                    $pdo->commit();
                });
            } elseif ($action === 'delete_recipe') {
                $itemId = (int)($_POST['menu_item_id'] ?? 0);
                $typeRaw3 = trim($_POST['menu_type'] ?? '');
                if ($typeRaw3 === '' || $itemId <= 0) {
                    throw new RuntimeException('Invalid recipe delete request.');
                }
                // Use the raw type directly — no fallback. A recipe only exists for its actual type,
                // so falling back to 'food' would silently delete the wrong recipe.
                // The removed amounts are logged ("0.25 kg -> removed") in the same transaction: deleted and logged
                // together, or neither (a failed log write throws and the catch below rolls the delete back).
                rh_with_create_lock($pdo, 'stock_recipe', function () use ($pdo, $itemId, $typeRaw3) {
                    $pdo->beginTransaction();
                    $rs = $pdo->prepare("SELECT id FROM stock_recipes WHERE menu_item_id = ? AND menu_type = ? ORDER BY id");
                    $rs->execute([$itemId, $typeRaw3]);
                    $oldLines = [];
                    foreach ($rs->fetchAll(PDO::FETCH_COLUMN) as $rid) {
                        $oldLines = array_merge($oldLines, rh_recipe_amount_lines($pdo, (int)$rid));
                    }
                    $pdo->prepare("DELETE FROM stock_recipes WHERE menu_item_id = ? AND menu_type = ?")->execute([$itemId, $typeRaw3]);
                    rh_recipe_amount_log($pdo, $itemId, $oldLines, []);
                    $pdo->commit();
                });
                $message = 'Recipe deleted.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
        }
    }
    if ($message) {
        $_SESSION['stock_msg'] = $message;
        if (function_exists('deleteCache')) rh_clear_stock_dashboard_cache();
    }
    if ($error)   $_SESSION['stock_err'] = $error;
    header('Location: stock-recipes.php');
    exit;
}

if (!empty($_SESSION['stock_msg'])) {
    $message = $_SESSION['stock_msg'];
    unset($_SESSION['stock_msg']);
}
if (!empty($_SESSION['stock_err'])) {
    $error   = $_SESSION['stock_err'];
    unset($_SESSION['stock_err']);
}

// Build menu list with recipe + cost calculation
$menuItems = [];
$ingredients = [];
if (!$error || strpos($error, 'not yet') === false) {
    try {
        $menuItems = $pdo->query("
            SELECT mc.slug AS menu_type, mi.id, mi.item_name AS name, mi.price,
                   sr.id AS recipe_id, sr.portions_per_recipe,
                   COALESCE(SUM(sri.quantity_per_portion / " . rh_stock_yield_sql('sri.yield_percent') . " * i.cost_per_unit), 0) AS recipe_cost
            FROM menu_items mi
            JOIN menu_categories mc ON mc.id = mi.category_id
            LEFT JOIN stock_recipes sr ON sr.menu_item_id = mi.id AND sr.menu_type = mc.slug
            LEFT JOIN stock_recipe_ingredients sri ON sri.recipe_id = sr.id
            LEFT JOIN stock_ingredients i ON i.id = sri.ingredient_id
            WHERE mc.is_active = 1
            GROUP BY mc.slug, mi.id, mi.item_name, mi.price, sr.id, sr.portions_per_recipe
            ORDER BY mc.sort_order ASC, mi.item_name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        $ingredients = $pdo->query("SELECT id, name, category, unit, cost_per_unit, current_quantity" . rh_drink_ing_cols('') . " FROM stock_ingredients WHERE is_archived = 0 ORDER BY category, name")->fetchAll(PDO::FETCH_ASSOC);
        // Recipes saved before archived items were refused: listed only (nothing is changed), so staff can fix them.
        $archivedInRecipes = $pdo->query("
            SELECT COALESCE(mi.item_name, CONCAT('menu item #', sr.menu_item_id)) AS dish, i.name AS ingredient
            FROM stock_recipe_ingredients sri
            INNER JOIN stock_recipes sr ON sr.id = sri.recipe_id
            INNER JOIN stock_ingredients i ON i.id = sri.ingredient_id
            LEFT JOIN menu_items mi ON mi.id = sr.menu_item_id
            WHERE i.is_archived = 1
            ORDER BY dish, ingredient
            LIMIT 11
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $error = 'Failed to load: ' . $e->getMessage();
    }
}

$csrf_token = generateCsrfToken();

/* Recipes sheet view (SHEET_VIEW_PLAN S8, owner FEATURE 2026-11-26): one grid row per recipe line of every dish listed on
 * the left, for js/stock-recipes-grid.js. Only quantity per portion and yield % can be changed; the grid posts them to
 * grid_save above (Save recipe's own checks and write, all or none). Costs are shown only. */
$rgGridData = null;
if (!$error && $menuItems) {
    try {
        $rgDrink = rh_stock_drink_ready($pdo);
        $rgDm = $rgDrink ? rh_drink_measures_list() : [];
        $rgSaleCost = [];
        foreach ($menuItems as $m) {
            if ($m['recipe_id']) $rgSaleCost[(int)$m['recipe_id']] = round((float)$m['recipe_cost'], 4);
        }
        $rgStmt = $pdo->query("
            SELECT sri.id, sri.recipe_id, sri.ingredient_id, sri.quantity_per_portion, sri.yield_percent" . ($rgDrink ? ", sri.entry_measure, sri.entry_qty" : '') . ",
                   i.name AS ingredient_name, i.name, i.unit, i.cost_per_unit, i.is_archived" . ($rgDrink ? rh_drink_ing_cols('i') : '') . ",
                   mi.item_name AS dish, mi.price, mc.slug AS menu_type
            FROM stock_recipe_ingredients sri
            INNER JOIN stock_recipes sr ON sr.id = sri.recipe_id
            INNER JOIN menu_items mi ON mi.id = sr.menu_item_id
            INNER JOIN menu_categories mc ON mc.id = mi.category_id AND mc.slug = sr.menu_type
            INNER JOIN stock_ingredients i ON i.id = sri.ingredient_id
            WHERE mc.is_active = 1
            ORDER BY mc.sort_order ASC, mi.item_name ASC, i.name ASC
        ");
        $rgRows = [];
        foreach ($rgStmt->fetchAll(PDO::FETCH_ASSOC) as $ln) {
            $entry = $rgDrink ? rh_drink_line_entry($ln, $ln, $rgDm) : null;
            $rgRows[] = [
                'id' => (int)$ln['id'],
                'recipe' => (int)$ln['recipe_id'],
                'dish' => (string)$ln['dish'],
                'type' => ucfirst((string)$ln['menu_type']),
                'ingredient' => (string)$ln['ingredient_name'] . ((int)$ln['is_archived'] === 1 ? ' (archived)' : ''),
                'unit' => (string)$ln['unit'],
                'q' => number_format((float)$ln['quantity_per_portion'], 6, '.', ''),
                'measure' => $entry !== null ? rh_stock_qty_fmt((float)$entry['qty'], 0, '') . ' ' . rh_drink_plural((string)$entry['measure'], (float)$entry['qty']) : '',
                'y' => number_format(rh_recipe_grid_yield($ln['yield_percent']), 2, '.', ''),
                'cpu' => number_format((float)$ln['cost_per_unit'], 4, '.', ''),
                'price' => number_format((float)$ln['price'], 2, '.', ''),
                'sale_cost' => number_format($rgSaleCost[(int)$ln['recipe_id']] ?? 0, 4, '.', ''),
            ];
        }
        if ($rgRows) {
            $rgGridData = ['rows' => $rgRows, 'currency' => (string)$currency_symbol, 'csrf' => $csrf_token,
                'readOnly' => function_exists('rh_view_only_reason') && rh_view_only_reason() !== ''];
        }
    } catch (Throwable $e) {
        error_log('stock-recipes grid data: ' . $e->getMessage());
        $rgGridData = null; // the page works as before without the grid
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Recipes — Stock Management</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@400;500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-styles.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-styles.css'); ?>">
    <link rel="stylesheet" href="css/admin-components.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-components.css'); ?>">
    <link rel="stylesheet" href="css/stock-recipes.css?v=<?php echo @filemtime(__DIR__ . '/css/stock-recipes.css'); ?>">
    <?php if ($rgGridData): ?><link rel="stylesheet" href="css/sheet-grid.css?v=<?php echo @filemtime(__DIR__ . '/css/sheet-grid.css'); ?>"><?php endif; ?>
</head>

<body>
    <?php require_once 'includes/admin-header.php'; ?>

    <div class="content stock-recipes-page">
        <div class="page-header">
            <h2 class="page-title"><i class="fas fa-book-open" style="color:#7E684B;"></i> Recipes</h2>
            <a href="stock-ingredients.php" class="btn-add"><i class="fas fa-carrot"></i> Manage Ingredients</a>
        </div>

        <?php if ($message): showAlert(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), 'success'); // the toast shows HTML; item names are staff-typed
        endif; ?>
        <?php if ($error):   showAlert(htmlspecialchars($error, ENT_QUOTES, 'UTF-8'),   'error');
        endif; ?>
        <?php if (!empty($archivedInRecipes)):
            $airList = [];
            foreach (array_slice($archivedInRecipes, 0, 10) as $air) {
                $airList[] = $air['dish'] . ' (' . $air['ingredient'] . ')';
            } ?>
            <p class="alert alert-warning" role="status" style="font-size:13px;margin:8px 0;"><i class="fas fa-triangle-exclamation"></i>
                These recipes still use an archived ingredient, which is taken off stock each time the dish sells:
                <?php echo htmlspecialchars(implode(', ', $airList) . (count($archivedInRecipes) > 10 ? ', and more' : '')); ?>.
                Open each recipe and remove or replace that ingredient.</p>
        <?php endif; ?>

        <?php if ($rgGridData): ?>
        <div class="rg-viewbar" id="rgViewBar" hidden><span class="rg-grid-note" id="rgGridNote" role="status" hidden></span></div>
        <div class="rg-grid-host" id="rgGridHost" hidden></div>
        <script type="application/json" id="rgGridData"><?php echo json_encode($rgGridData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?></script>
        <?php endif; ?>
        <div class="recipe-layout">
            <div class="menu-list">
                <input type="text" id="menu-search" placeholder="Search menu items..." oninput="filterMenu()">
                <div class="filter-row">
                    <button type="button" class="active" data-filter="all" onclick="setFilter(this,'all')">All</button>
                    <button type="button" data-filter="food" onclick="setFilter(this,'food')">Food</button>
                    <button type="button" data-filter="drink" onclick="setFilter(this,'drink')">Drinks</button>
                    <button type="button" data-filter="missing" onclick="setFilter(this,'missing')" title="Items without a recipe">No&nbsp;recipe</button>
                </div>
                <div id="menu-items">
                    <?php foreach ($menuItems as $m):
                        $price = (float)$m['price'];
                        $cost = (float)$m['recipe_cost'];
                        $costPct = $price > 0 ? ($cost / $price) * 100 : 0;
                        $costClass = $costPct == 0 ? 'badge-no-recipe' : ($costPct < 30 ? 'badge-cost-good' : ($costPct <= 40 ? 'badge-cost-warn' : 'badge-cost-bad'));
                    ?>
                        <div class="menu-item"
                            data-name="<?php echo htmlspecialchars(strtolower($m['name'])); ?>"
                            data-type="<?php echo $m['menu_type']; ?>"
                            data-has-recipe="<?php echo $m['recipe_id'] ? '1' : '0'; ?>"
                            data-menu-id="<?php echo (int)$m['id']; ?>"
                            data-menu-type="<?php echo $m['menu_type']; ?>"
                            role="button"
                            tabindex="0"
                            aria-label="Load recipe for <?php echo htmlspecialchars($m['name']); ?>">
                            <div class="name"><?php echo htmlspecialchars($m['name']); ?></div>
                            <div class="meta">
                                <span><?php echo ucfirst($m['menu_type']); ?> · <?php echo $currency_symbol . ' ' . number_format($price, 2); ?></span>
                                <?php if ($m['recipe_id']): ?>
                                    <span class="badge <?php echo $costClass; ?>" title="Food cost %"><?php echo number_format($costPct, 1); ?>%</span>
                                <?php else: ?>
                                    <span class="badge badge-no-recipe">No recipe</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php if (empty($menuItems)): ?>
                        <div style="text-align:center; color:#6c757d; padding:20px;">No menu items found. Add some via Menu Management first.</div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="recipe-editor empty" id="recipeEditor">
                <i class="fas fa-arrow-left" style="font-size:32px; opacity:0.3; margin-bottom:12px;"></i>
                <p>Select a menu item from the left to view or edit its recipe.</p>
            </div>
        </div>
    </div>

    <template id="recipeTemplate">
        <h3 id="re_name"></h3>
        <div class="recipe-meta">
            <span id="re_type"></span> · Sale price: <strong id="re_price"></strong>
        </div>

        <div class="food-cost-help">
            <b><i class="fas fa-info-circle"></i> Understanding food cost %</b><br>
            Food cost % = total ingredient cost ÷ menu sale price. Lower is better — every percentage point lower is gross profit you keep.
            <div class="legend">
                <span><span class="swatch" style="background:#28a745;"></span> &lt; 30% — Healthy</span>
                <span><span class="swatch" style="background:#ffc107;"></span> 30 – 40% — Acceptable</span>
                <span><span class="swatch" style="background:#dc3545;"></span> &gt; 40% — Re-price or rework</span>
            </div>
            <small style="color:#5b6b7c;">Industry targets: food 28–35 %, drinks 18–25 %. Margin = sale price − ingredient cost (before labour & overheads).</small>
        </div>

        <form method="POST" id="recipeForm">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
            <input type="hidden" name="action" value="save_recipe">
            <input type="hidden" name="menu_item_id" id="re_item_id">
            <input type="hidden" name="menu_type" id="re_menu_type">

            <div style="margin-bottom:14px; display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <label style="font-size:12px; font-weight:600;" title="For reference only: how many portions one batch of this recipe makes. Stock is NOT divided by this number - each portion sold takes the quantities below, so enter them for ONE portion.">
                    Recipe yields
                    <input type="number" name="portions_per_recipe" id="re_portions" value="1" min="1" max="200"
                        style="width:70px; padding:6px; border:1px solid #d6d8db; border-radius:6px; margin:0 4px;">
                    portion(s)
                </label>
                <small style="color:#6c757d;">Quantities below are <em>per portion sold</em>. Stock auto-deducts when the kitchen marks the dish Ready or Served on the KDS (or it is bumped), when drinks are handed over at payment, and immediately when an item is charged to a room.</small>
            </div>

            <div class="ing-header">
                <div class="col">Ingredient
                    <i class="fas fa-circle-question help"
                        title="Pick from the catalog. Categories are grouped. Use ‘+ Add new ingredient’ if missing."></i>
                </div>
                <div class="col">Qty / portion
                    <i class="fas fa-circle-question help"
                        title="How much of the ingredient (in its base unit) goes into ONE portion. e.g. 0.05 kg = 50 g. For a drink you can pick a measure under the box (shot, glass, ml) and type how many: it is worked out into the stock unit when you save."></i>
                </div>
                <div class="col">Yield %
                    <i class="fas fa-circle-question help"
                        title="How much of the raw item ends up on the plate after peeling, trimming or cooking. Type the amount on the plate in Qty; stock takes off the raw amount (qty ÷ yield). Example: 250 g of chips at 80 % takes 313 g of raw potato. 100 % = nothing thrown away."></i>
                </div>
                <div class="col">Line cost
                    <i class="fas fa-circle-question help"
                        title="Computed = (qty ÷ yield) × current cost-per-unit of the ingredient. Updates live as you type."></i>
                </div>
                <div class="col"></div>
            </div>

            <div id="ingRows"></div>

            <div class="row-actions">
                <button type="button" class="btn-secondary" onclick="addIngRow()"><i class="fas fa-plus"></i> Add ingredient line</button>
                <button type="button" class="btn-link" onclick="document.getElementById('quickIng').classList.toggle('open');">
                    <i class="fas fa-bolt"></i> + Add new ingredient (without leaving page)
                </button>
            </div>

            <div class="quick-ing" id="quickIng">
                <div><label>Name *</label><input id="qi_name" placeholder="e.g. Basmati rice"></div>
                <div><label>Category</label><input id="qi_cat" placeholder="Pantry" value="Pantry"></div>
                <div><label>Unit *</label><input id="qi_unit" placeholder="g, kg, ml, l, pcs" value="g"></div>
                <div><label>Cost / unit (<?php echo htmlspecialchars($currency_symbol); ?>)</label><input id="qi_cost" type="number" step="0.0001" min="0" value="0"></div>
                <div><button type="button" class="btn-primary" onclick="quickAddIngredient()" style="padding:7px 12px;"><i class="fas fa-check"></i></button></div>
                <div id="qi_error" style="color:#c82333;font-size:13px;display:none;"></div>
            </div>

            <div class="cost-summary">
                <div>
                    <div class="label">Total recipe cost</div>
                    <div class="value" id="cs_cost">—</div>
                </div>
                <div>
                    <div class="label">Sale price</div>
                    <div class="value" id="cs_price">—</div>
                </div>
                <div>
                    <div class="label">Food cost %</div>
                    <div class="value" id="cs_pct">—</div>
                </div>
                <div>
                    <div class="label">Gross margin / portion</div>
                    <div class="value" id="cs_margin">—</div>
                </div>
                <div class="target-line" id="cs_target">Set ingredients above to see status.</div>
            </div>

            <div style="margin-top:18px; display:flex; gap:10px; justify-content:space-between; flex-wrap:wrap;">
                <button type="button" class="btn-danger" onclick="deleteRecipe()" title="Permanently remove the recipe. POS orders will then place without auto-deducting stock."><i class="fas fa-trash"></i> Delete recipe</button>
                <div>
                    <button type="submit" class="btn-primary"><i class="fas fa-save"></i> Save recipe</button>
                </div>
            </div>
        </form>

        <form method="POST" id="deleteRecipeForm" style="display:none;">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
            <input type="hidden" name="action" value="delete_recipe">
            <input type="hidden" name="menu_item_id" id="del_item_id">
            <input type="hidden" name="menu_type" id="del_menu_type">
        </form>
    </template>

    <script src="js/stock-drink-measures.js?v=<?php echo @filemtime(__DIR__ . '/js/stock-drink-measures.js'); ?>"></script>
    <script>
        let ingredients = <?php echo json_encode(array_map(fn($i) => [
                                'id' => (int)$i['id'],
                                'name' => $i['name'],
                                'unit' => $i['unit'],
                                'cost' => (float)$i['cost_per_unit'],
                                'category' => $i['category'] ?? 'General',
                                'qty' => (float)($i['current_quantity'] ?? 0),
                                'volume_ml' => $i['volume_ml'] ?? null,
                                'measure_big_name' => $i['measure_big_name'] ?? '',
                                'measure_small_name' => $i['measure_small_name'] ?? '',
                                'measure_per_big' => $i['measure_per_big'] ?? null,
                                'measure_stock_side' => $i['measure_stock_side'] ?? ''
                            ], $ingredients)); ?>;
        // The hotel's drink measures (Stock Items > Drink measures): shot, glass of wine... with their ml.
        let drinkMeasures = <?php echo json_encode(rh_stock_drink_ready($pdo) ? rh_drink_measures_list() : []); ?>;
        // Before migration 089 the server refuses measures, so none are offered (the stock unit only).
        if (window.RHDrink) RHDrink.setReady(<?php echo rh_stock_drink_ready($pdo) ? 'true' : 'false'; ?>);
        const currencySymbol = <?php echo json_encode($currency_symbol); ?>;
        const fmtMoney = n => Number(n || 0).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
        let currentItem = null;
        let currentFilter = 'all';

        function buildOptions(selectedId) {
            // Group by category, then sort
            const groups = {};
            ingredients.forEach(i => {
                (groups[i.category || 'General'] = groups[i.category || 'General'] || []).push(i);
            });
            const cats = Object.keys(groups).sort();
            let html = '<option value="">— Select ingredient —</option>';
            cats.forEach(cat => {
                html += `<optgroup label="${cat}">`;
                groups[cat].sort((a, b) => a.name.localeCompare(b.name)).forEach(i => {
                    const sel = (selectedId && Number(selectedId) === i.id) ? ' selected' : '';
                    const lowFlag = i.qty < 0.01 ? ' ⚠' : '';
                    html += `<option value="${i.id}" data-unit="${i.unit}" data-cost="${i.cost}"${sel}>${i.name} (${i.unit})${lowFlag}</option>`;
                });
                html += '</optgroup>';
            });
            return html;
        }

        function setFilter(btn, mode) {
            currentFilter = mode;
            document.querySelectorAll('.filter-row button').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            filterMenu();
        }

        function filterMenu() {
            const q = (document.getElementById('menu-search').value || '').toLowerCase();
            document.querySelectorAll('.menu-item').forEach(el => {
                const matchText = !q || el.dataset.name.indexOf(q) !== -1;
                const matchType =
                    currentFilter === 'all' ? true :
                    currentFilter === 'food' ? el.dataset.type === 'food' :
                    currentFilter === 'drink' ? el.dataset.type === 'drink' :
                    currentFilter === 'missing' ? el.dataset.hasRecipe === '0' : true;
                el.style.display = (matchText && matchType) ? '' : 'none';
            });
        }

        async function loadRecipe(itemId, type, el) {
            document.querySelectorAll('.menu-item').forEach(e => e.classList.remove('active'));
            if (el) el.classList.add('active');

            const editor = document.getElementById('recipeEditor');
            editor.classList.remove('empty');
            editor.innerHTML = '<p style="text-align:center; color:#6c757d;">Loading...</p>';

            try {
                const res = await fetch(`stock-recipes.php?ajax=get_recipe&menu_item_id=${itemId}&menu_type=${type}`);
                const data = await res.json();
                if (!data.ok) throw new Error(data.error || 'Failed');

                currentItem = {
                    id: itemId,
                    type,
                    item: data.item,
                    ingredients: data.ingredients
                };
                const tpl = document.getElementById('recipeTemplate').content.cloneNode(true);
                editor.innerHTML = '';
                editor.appendChild(tpl);

                document.getElementById('re_name').textContent = data.item.name;
                document.getElementById('re_type').textContent = type.charAt(0).toUpperCase() + type.slice(1);
                document.getElementById('re_price').textContent = currencySymbol + ' ' + fmtMoney(data.item.price);
                document.getElementById('re_item_id').value = itemId;
                document.getElementById('re_menu_type').value = type;
                document.getElementById('del_item_id').value = itemId;
                document.getElementById('del_menu_type').value = type;
                document.getElementById('re_portions').value = data.portions_per_recipe || 1;

                const rows = document.getElementById('ingRows');
                rows.innerHTML = '';
                if (data.ingredients.length) {
                    data.ingredients.forEach(ing => addIngRow(ing));
                } else {
                    addIngRow();
                }
                recalcCost();
            } catch (e) {
                editor.textContent = ''; const errP = document.createElement('p'); errP.style.color = '#c82333'; errP.textContent = 'Error: ' + e.message; editor.appendChild(errP);
            }
        }

        function openMenuRecipeFromItem(item) {
            if (!item) return;
            const itemId = parseInt(item.dataset.menuId || '0', 10);
            const itemType = item.dataset.menuType || 'food';
            if (!itemId) return;
            loadRecipe(itemId, itemType, item);
        }

        function initRecipePage() {
            const list = document.getElementById('menu-items');
            if (!list || list.dataset.bound === '1') return;

            list.addEventListener('click', function(event) {
                const item = event.target.closest('.menu-item');
                if (!item || !list.contains(item)) return;
                openMenuRecipeFromItem(item);
            });

            list.addEventListener('keydown', function(event) {
                if (event.key !== 'Enter' && event.key !== ' ') return;
                const item = event.target.closest('.menu-item');
                if (!item || !list.contains(item)) return;
                event.preventDefault();
                openMenuRecipeFromItem(item);
            });

            list.dataset.bound = '1';
        }

        window.initRecipePage = initRecipePage;
        window.loadRecipe = loadRecipe;
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initRecipePage, {
                once: true
            });
        } else {
            initRecipePage();
        }

        function addIngRow(prefill) {
            const rows = document.getElementById('ingRows');
            const row = document.createElement('div');
            row.className = 'ing-row';
            const ingId = prefill ? prefill.ingredient_id : '';
            row.innerHTML = `
                <div class="ing-pick-wrap">
                    <select name="ingredient_id[]" required onchange="recipeIngChanged(this)">${buildOptions(ingId)}</select>
                </div>
                <div class="qty-cell">
                    <input type="number" name="quantity_per_portion[]" placeholder="e.g. 0.05" step="any" min="0" required oninput="recalcCost()" title="How much per portion: in the stock unit, or in the measure picked below">
                    <select name="entry_measure[]" class="measure-pick" onchange="recipeMeasureChanged(this)" aria-label="Type this amount in" title="Type the amount in the stock unit or in a drink measure (shot, glass, ml). The stock unit figure is worked out when you save." hidden></select>
                    <span class="raw-qty"></span>
                </div>
                <input type="number" name="yield_percent[]" placeholder="100" step="0.1" min="0.1" max="100" value="100" oninput="recalcCost()" title="Part of the raw item left after peeling, trimming or cooking. Potatoes peeled 10 kg to 8 kg = 80. 100 = nothing thrown away.">
                <span class="line-cost" style="font-size:13px; font-weight:600; color:#3f4654;">—</span>
                <button type="button" class="remove" title="Remove this ingredient" onclick="this.closest('.ing-row').remove(); recalcCost();"><i class="fas fa-times"></i></button>
                <input type="hidden" name="delete_ingredient[]" value="0">
            `;
            rows.appendChild(row);
            const em = prefill && prefill.entry_match && prefill.entry_match.measure ? prefill.entry_match : null;
            fillMeasurePick(row, em ? em.measure : '');
            if (prefill) {
                const qtyInput = row.querySelector('input[name="quantity_per_portion[]"]');
                const yldInput = row.querySelector('input[name="yield_percent[]"]');
                // A line typed as "2 shots" opens as 2 + shot again; every other line shows its stock-unit figure.
                qtyInput.value = em && row.querySelector('.measure-pick').value === em.measure ? Number(em.qty) : Number(prefill.quantity_per_portion);
                yldInput.value = Number(prefill.yield_percent);
            }
            recalcCost();
        }

        /* Drink measures (Step U2): same maths as the server (admin/js/stock-drink-measures.js). */
        function rowIng(row) {
            const id = parseInt(row.querySelector('select[name="ingredient_id[]"]').value || '0', 10);
            return ingredients.find(i => i.id === id) || null;
        }

        function fillMeasurePick(row, selected) {
            const pick = row.querySelector('.measure-pick');
            const ing = rowIng(row);
            const opts = ing && window.RHDrink ? RHDrink.options(ing, drinkMeasures) : [];
            pick.innerHTML = '';
            const base = document.createElement('option');
            base.value = '';
            base.textContent = ing ? ing.unit + ' (stock unit)' : 'stock unit';
            pick.appendChild(base);
            opts.forEach(o => {
                const op = document.createElement('option');
                op.value = o.name;
                op.textContent = RHDrink.label(o, ing);
                pick.appendChild(op);
            });
            const hit = opts.find(o => o.name.toLowerCase() === String(selected || '').toLowerCase());
            pick.value = hit ? hit.name : '';
            pick.dataset.prev = pick.value;
            pick.hidden = !opts.length;
        }

        /* Stock units for what is typed in the row (a measure is worked out; else the number as typed). */
        function rowStockQty(row) {
            const qty = parseFloat(row.querySelector('input[name="quantity_per_portion[]"]').value) || 0;
            const m = row.querySelector('.measure-pick').value;
            if (!m) return qty;
            const ing = rowIng(row);
            return ing && window.RHDrink ? (RHDrink.toStock(qty, m, ing, drinkMeasures) || 0) : 0;
        }

        function recipeIngChanged(sel) {
            fillMeasurePick(sel.closest('.ing-row'), '');
            recalcCost();
        }

        /* Changing the measure keeps the same amount: 0.06 bottle = 2 shots (of 30 ml in a 1 L bottle). */
        function recipeMeasureChanged(pick) {
            const row = pick.closest('.ing-row');
            const qtyInput = row.querySelector('input[name="quantity_per_portion[]"]');
            const ing = rowIng(row);
            const was = pick.dataset.prev || '';
            const now = pick.value;
            const v = parseFloat(qtyInput.value);
            if (ing && v > 0 && window.RHDrink) {
                const stock = was ? RHDrink.toStock(v, was, ing, drinkMeasures) : v;
                const one = now ? RHDrink.perOne(ing, drinkMeasures, now) : 1;
                qtyInput.value = stock > 0 && one > 0 ? RHDrink.fmt(stock / one, now ? 4 : 6) : '';
            }
            pick.dataset.prev = now;
            recalcCost();
        }

        async function quickAddIngredient() {
            const name = document.getElementById('qi_name').value.trim();
            const cat = document.getElementById('qi_cat').value.trim() || 'General';
            const unit = document.getElementById('qi_unit').value.trim() || 'g';
            const cost = parseFloat(document.getElementById('qi_cost').value || '0');
            const errEl = document.getElementById('qi_error');
            errEl.style.display = 'none';
            if (!name) {
                errEl.textContent = 'Ingredient name is required.';
                errEl.style.display = '';
                return;
            }
            try {
                const fd = new FormData();
                fd.set('action', 'add_ingredient');
                fd.set('csrf_token', <?php echo json_encode($csrf_token); ?>);
                fd.set('name', name);
                fd.set('category', cat);
                fd.set('unit', unit);
                fd.set('cost_per_unit', String(cost));
                const res = await fetch('api/menu-recipe.php?action=add_ingredient', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                });
                const data = await res.json();
                if (!data.ok) throw new Error(data.error || 'Failed');
                // Add to local catalogue and refresh all open <select>s
                if (!data.reused) {
                    ingredients.push({
                        id: data.id,
                        name,
                        unit,
                        cost,
                        category: cat,
                        qty: 0
                    });
                }
                document.querySelectorAll('#ingRows select').forEach(sel => {
                    const cur = sel.value;
                    sel.innerHTML = buildOptions(cur || data.id);
                });
                document.getElementById('quickIng').classList.remove('open');
                document.getElementById('qi_name').value = '';
                document.getElementById('qi_cost').value = '0';
                recalcCost();
            } catch (e) {
                document.getElementById('qi_error').textContent = 'Could not add ingredient: ' + e.message;
                document.getElementById('qi_error').style.display = '';
            }
        }

        function recalcCost() {
            if (!currentItem) return;
            const rows = document.querySelectorAll('#ingRows .ing-row');
            let total = 0;
            rows.forEach(r => {
                const sel = r.querySelector('select');
                const typed = parseFloat(r.querySelector('input[name="quantity_per_portion[]"]').value) || 0;
                const measure = r.querySelector('.measure-pick') ? r.querySelector('.measure-pick').value : '';
                const qty = rowStockQty(r);
                const yld = Math.max(0.1, parseFloat(r.querySelector('input[name="yield_percent[]"]').value) || 100);
                const opt = sel.selectedOptions[0];
                const cost = opt ? parseFloat(opt.dataset.cost || 0) : 0;
                const unit = opt && opt.dataset.unit ? opt.dataset.unit : '';
                const raw = qty / (yld / 100);
                const lineCost = raw * cost;
                total += lineCost;

                const rawSpan = r.querySelector('.raw-qty');
                if (measure && typed > 0) {
                    // "= 0.06 bottle · MWK 1,800.00" (what one portion takes off stock, and what it costs)
                    rawSpan.textContent = qty > 0 ?
                        `= ${RHDrink.fmt(qty, 6)} ${unit}` + (cost > 0 ? ` · ${currencySymbol} ${fmtMoney(qty * cost)}` : '') + (yld < 100 ? ` (deducts ${raw.toFixed(3)} ${unit} at ${yld}% yield)` : '') :
                        `${measure} cannot be worked out for this item. Pick the stock unit.`;
                } else if (qty > 0) {
                    rawSpan.textContent = (yld < 100) ?
                        `Deducts ${raw.toFixed(3)} ${unit} (${yld}% yield)` :
                        `${qty} ${unit} per portion`;
                } else {
                    rawSpan.textContent = '';
                }
                const lineSpan = r.querySelector('.line-cost');
                lineSpan.textContent = (qty > 0 && opt && opt.value) ? currencySymbol + ' ' + fmtMoney(lineCost) : '—';
            });
            const price = parseFloat(currentItem.item.price) || 0;
            const pct = price > 0 ? (total / price) * 100 : 0;
            const margin = price - total;
            document.getElementById('cs_cost').textContent = currencySymbol + ' ' + fmtMoney(total);
            document.getElementById('cs_price').textContent = currencySymbol + ' ' + fmtMoney(price);
            document.getElementById('cs_pct').textContent = price > 0 ? pct.toFixed(1) + '%' : '—';
            document.getElementById('cs_margin').textContent = currencySymbol + ' ' + fmtMoney(margin);

            const pctEl = document.getElementById('cs_pct');
            const targetEl = document.getElementById('cs_target');
            const isDrink = currentItem.type === 'drink';
            const targetMax = isDrink ? 25 : 35;
            const targetLabel = isDrink ? 'drinks 18–25 %' : 'food 28–35 %';
            if (price <= 0 || total <= 0) {
                pctEl.style.color = '#6c757d';
                targetEl.innerHTML = `Set ingredients and a sale price to see the food-cost target.`;
            } else if (pct < 30) {
                pctEl.style.color = '#155724';
                targetEl.innerHTML = `<span class="ok">✓ Healthy.</span> Target for ${targetLabel}.`;
            } else if (pct <= 40) {
                pctEl.style.color = '#856404';
                targetEl.innerHTML = `<span class="warn">⚠ Acceptable but tight.</span> Target for ${targetLabel}. Consider raising sale price or finding cheaper supply.`;
            } else {
                pctEl.style.color = '#c82333';
                targetEl.innerHTML = `<span class="bad">✗ Too high — losing margin.</span> Target for ${targetLabel}. Re-price the item or rework the recipe.`;
            }
        }

        function deleteRecipe() {
            if (!currentItem) return;
            if (!confirm('Delete the entire recipe for this item?\n\nPOS orders for this item will still process but will NOT auto-deduct stock until you create a new recipe.')) return;
            document.getElementById('deleteRecipeForm').submit();
        }
    </script>
    <?php if ($rgGridData): ?>
    <script src="js/sheet-grid.js?v=<?php echo @filemtime(__DIR__ . '/js/sheet-grid.js'); ?>"></script>
    <script src="js/sheet-review.js?v=<?php echo @filemtime(__DIR__ . '/js/sheet-review.js'); ?>"></script>
    <script src="js/stock-recipes-grid.js?v=<?php echo @filemtime(__DIR__ . '/js/stock-recipes-grid.js'); ?>"></script>
    <?php endif; ?>
    <?php require_once 'includes/admin-footer.php'; ?>

