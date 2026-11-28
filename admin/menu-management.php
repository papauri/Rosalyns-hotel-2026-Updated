<?php
// Include admin initialization (PHP-only, no HTML output)
require_once 'admin-init.php';
/** @var string $csrf_token */
require_once '../includes/alert.php';
require_once __DIR__ . '/../includes/form-validation.php';
require_once __DIR__ . '/includes/menu-recipe-lib.php';
require_once __DIR__ . '/includes/menu-pos-sync.php';
require_once __DIR__ . '/../includes/stale-edit.php';
require_once __DIR__ . '/includes/value-change-log.php'; // grid_save: each price change old -> new (SHEET_VIEW_PLAN rail 3)

$user = [
    'id' => $_SESSION['admin_user_id'],
    'username' => $_SESSION['admin_username'],
    'role' => $_SESSION['admin_role'],
    'full_name' => $_SESSION['admin_full_name']
];
$message = '';
$error = '';
$current_page = basename($_SERVER['PHP_SELF']);
$current_tab = in_array((string)($_GET['tab'] ?? 'food'), ['drinks', 'room-service'], true) ? (string)$_GET['tab'] : 'food';
$isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

// Non-restaurant presets (gym, retail, supermarket…) manage the POS product
// catalog instead of a food/drinks menu — same page slot, different mode.
if (function_exists('isRestaurantEnabled') && !isRestaurantEnabled()) {
    require __DIR__ . '/includes/product-management-mode.php';
    exit;
}

// Facebook sharing
require_once '../includes/facebook-functions.php';
$fb_menu_posting_on = facebookShareVisible('menu');
$fb_share_attrs     = facebookShareButtonAttrs('Feature on Facebook'); // title, or disabled + hint when not connected

/* Every save in this page writes the website menu (food_menu / drink_menu) AND the till's catalogue
 * (menu_items) in one transaction - see includes/menu-pos-sync.php. Stock links (recipes) hang off
 * the till item. */

// Delete selected / Delete all (owner 2026-11-21): the same people as Clear Stock Data, an active administrator
// account holding data_reset (rh_sc_authorize). Everyone else keeps the one-item Delete only.
$canBulkDelete = false;
if ((string)$user['role'] === 'admin') {
    require_once __DIR__ . '/includes/stock-clear-lib.php';
    [$canBulkDelete] = rh_sc_authorize($pdo, (int)$user['id']);
}

/**
 * Delete one website menu row and, when no other row shares it, its till copy and stock list (rh_menu_pos_remove).
 * Own transaction. Returns ['mode' => deleted|archived|blocked|gone, 'name', 'open_lines', 'deals', 'stock_removed'].
 * archived: it has sales history, so it was marked unavailable and hidden instead. blocked: on an open order, nothing changed.
 */
function rh_mm_delete_one(PDO $pdo, string $table, int $itemId): array
{
    $rowStmt = $pdo->prepare("SELECT item_name, category FROM `{$table}` WHERE id = ?");
    $rowStmt->execute([$itemId]);
    $webRow = $rowStmt->fetch(PDO::FETCH_ASSOC);
    if (!$webRow) {
        return ['mode' => 'gone', 'name' => '', 'open_lines' => 0, 'deals' => 0, 'stock_removed' => false];
    }
    $pos = rh_menu_pos_find($pdo, (string)$webRow['item_name'], (string)$webRow['category']);
    // Another website row with the same name + category shares the till row: leave the till row alone.
    $twins = 0;
    foreach (['food_menu', 'drink_menu'] as $t) {
        $tw = $pdo->prepare("SELECT COUNT(*) FROM `{$t}` WHERE LOWER(item_name) = LOWER(?) AND LOWER(category) = LOWER(?)" . ($t === $table ? ' AND id <> ?' : ''));
        $tw->execute($t === $table ? [$webRow['item_name'], $webRow['category'], $itemId] : [$webRow['item_name'], $webRow['category']]);
        $twins += (int)$tw->fetchColumn();
    }

    $pdo->beginTransaction();
    try {
        $res = ['mode' => 'deleted', 'open_lines' => 0, 'deals' => 0];
        if ($pos && $twins === 0) {
            $res = rh_menu_pos_remove($pdo, $pos['id'], $pos['slug']);
        }
        if ($res['mode'] === 'blocked') {
            $pdo->rollBack();
        } elseif ($res['mode'] === 'archived') {
            $pdo->prepare("UPDATE `{$table}` SET is_available = 0 WHERE id = ?")->execute([$itemId]);
            $pdo->commit();
        } else {
            $pdo->prepare("DELETE FROM `{$table}` WHERE id = ?")->execute([$itemId]);
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return [
        'mode' => $res['mode'], 'name' => (string)$webRow['item_name'], 'open_lines' => (int)$res['open_lines'],
        'deals' => (int)$res['deals'], 'stock_removed' => $res['mode'] === 'deleted' && $pos && $twins === 0,
    ];
}

/**
 * Stale-edit check (.claude/CONCURRENCY_PLAN.md task 8): the Edit form's own columns of one website menu row. The same list
 * is hashed at render (the raw SELECT * row) and at save. Not display_order, updated_at or anything on the till copy, so a
 * reorder, a till sale or a till-side change never refuses a Save.
 */
function rh_mm_stale_cols(string $table): array
{
    $cols = ['item_name', 'description', 'price', 'category', 'is_available', 'station', 'show_pos', 'show_room_service'];
    if ($table === 'drink_menu') {
        $cols[] = 'tags';
    }
    return $cols;
}

/** Those columns of one row as they are in the database now ($lock: FOR UPDATE, inside the caller's transaction), or null when gone. */
function rh_mm_stale_row(PDO $pdo, string $table, int $itemId, bool $lock = false): ?array
{
    $table = $table === 'drink_menu' ? 'drink_menu' : 'food_menu';
    $st = $pdo->prepare('SELECT `' . implode('`, `', rh_mm_stale_cols($table)) . "` FROM `{$table}` WHERE id = ?" . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$itemId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $row ?: null;
}

/**
 * The hash a quick switch (availability, room service) hands back to the page: the row's new hash, but only when the page's
 * own hash matched the row just before the switch and the switch is the only change. Otherwise '' and the page keeps its old
 * hash, so a change someone else made in the meantime is never absorbed and the next Save is refused (reload first).
 */
function rh_mm_switch_hash(string $table, ?array $before, ?array $after, string $col, int $newValue, string $posted): string
{
    if (!$before || !$after || $posted === '') {
        return '';
    }
    $cols = rh_mm_stale_cols($table);
    if (!hash_equals(rh_stale_hash($before, $cols), $posted)) {
        return '';
    }
    $expected = $before;
    $expected[$col] = $newValue;
    $afterHash = rh_stale_hash($after, $cols);
    return hash_equals(rh_stale_hash($expected, $cols), $afterHash) ? $afterHash : '';
}

/**
 * Room service on/off for one website menu row and its till copy, in one transaction.
 * $value null = flip. A NULL column counts as on (as the rows show it). Returns ['name', 'show_room_service', 'till'] or null when gone.
 */
function rh_mm_set_room_service(PDO $pdo, string $table, int $itemId, ?int $value = null): ?array
{
    $rowStmt = $pdo->prepare("SELECT item_name, category, show_room_service FROM `{$table}` WHERE id = ?");
    $rowStmt->execute([$itemId]);
    $webRow = $rowStmt->fetch(PDO::FETCH_ASSOC);
    if (!$webRow) {
        return null;
    }
    $isOn = $webRow['show_room_service'] === null || (int)$webRow['show_room_service'] === 1;
    $new = $value === null ? ($isOn ? 0 : 1) : ($value ? 1 : 0);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE `{$table}` SET show_room_service = ? WHERE id = ?")->execute([$new, $itemId]);
        $pos = rh_menu_pos_find($pdo, (string)$webRow['item_name'], (string)$webRow['category']);
        if ($pos) {
            $pdo->prepare("UPDATE menu_items SET show_room_service = ? WHERE id = ?")->execute([$new, $pos['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['name' => (string)$webRow['item_name'], 'show_room_service' => $new, 'till' => $pos !== null];
}

/**
 * Move one website menu row to another category, the way the Edit form's save does it: duplicate name in the target
 * category = skipped, display_order = end of the target category, then the till copy (and its stock link, keyed by the
 * category slug) follow through rh_menu_pos_sync_item with the old name + category. Own transaction.
 * Returns ['mode' => moved|same|duplicate|blocked|gone, 'name', 'reason'].
 */
function rh_mm_move_category(PDO $pdo, string $menuType, int $itemId, string $category): array
{
    $table = $menuType === 'food' ? 'food_menu' : 'drink_menu';
    $curStmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE id = ?");
    $curStmt->execute([$itemId]);
    $cur = $curStmt->fetch(PDO::FETCH_ASSOC);
    if (!$cur) {
        return ['mode' => 'gone', 'name' => '', 'reason' => ''];
    }
    $name = (string)$cur['item_name'];
    if ((string)$cur['category'] === $category) {
        return ['mode' => 'same', 'name' => $name, 'reason' => ''];
    }
    if (rh_find_duplicate($pdo, $table, 'item_name', $name, ['category' => $category], $itemId)) {
        return ['mode' => 'duplicate', 'name' => $name, 'reason' => 'an item with this name is already in "' . $category . '"'];
    }
    $pdo->beginTransaction();
    try {
        $ord = $pdo->prepare("SELECT COALESCE(MAX(display_order), 0) + 1 FROM `{$table}` WHERE category = ?");
        $ord->execute([$category]);
        $displayOrder = (int)$ord->fetchColumn();
        $pdo->prepare("UPDATE `{$table}` SET category = ?, display_order = ? WHERE id = ?")->execute([$category, $displayOrder, $itemId]);
        rh_menu_pos_sync_item($pdo, $menuType, [
            'item_name' => $name, 'description' => (string)($cur['description'] ?? ''), 'price' => $cur['price'],
            'category' => $category, 'station' => $cur['station'] ?? '',
            'is_available' => null, // a move leaves the till's own availability as it is
            'display_order' => $displayOrder,
            'show_pos' => !isset($cur['show_pos']) || (int)$cur['show_pos'] === 1 ? 1 : 0,
            'show_room_service' => !isset($cur['show_room_service']) || (int)$cur['show_room_service'] === 1 ? 1 : 0,
            'tags' => (string)($cur['tags'] ?? ''),
        ], ['item_name' => $name, 'category' => (string)$cur['category']], null);
        $pdo->commit();
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['mode' => 'blocked', 'name' => $name, 'reason' => $e->getMessage()];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['mode' => 'moved', 'name' => $name, 'reason' => ''];
}

/**
 * The Edit form's fields of one menu item, cleaned and checked: the one set of rules for 'add', 'update' and the
 * grid's 'grid_save'. $in has the form's keys (name, category, new_category, description, price, free_item, tags, id,
 * station, is_available, show_pos, show_room_service, barcode; no barcode key = leave the barcode as it is).
 * Throws RuntimeException with the message the person sees. Reads the database only for a "new" category's capitals.
 */
function rh_mm_item_input(PDO $pdo, string $table, string $menu_type, string $action, array $in): array
{
    $name = rh_clean_text($in['name'] ?? '');
    $category = rh_clean_text($in['category'] ?? '');
    if ($category === '__new__') {
        $category = rh_clean_text($in['new_category'] ?? '');
        // A "new" category typed with other capitals than one already on this menu joins that one (no "Drinks" and "drinks").
        if ($category !== '') {
            $sameCat = $pdo->prepare("SELECT category FROM `{$table}` WHERE LOWER(TRIM(category)) = LOWER(?) ORDER BY id ASC LIMIT 1");
            $sameCat->execute([$category]);
            $existingCat = $sameCat->fetchColumn();
            if ($existingCat !== false && trim((string)$existingCat) !== '') {
                $category = (string)$existingCat;
            }
        }
    }
    $description = mb_substr(trim((string)($in['description'] ?? '')), 0, 2000);
    $rawPrice = str_replace(',', '', trim((string)($in['price'] ?? '')));
    $isFree = !empty($in['free_item']);
    $tags = $menu_type === 'drink' ? mb_substr(rh_clean_text($in['tags'] ?? ''), 0, 255) : '';
    $itemId = (int)($in['id'] ?? 0);

    if ($name === '' || mb_strlen($name) > 200) {
        throw new RuntimeException('Item name is required (200 characters maximum).');
    }
    if ($category === '' || mb_strlen($category) > 100) {
        throw new RuntimeException('Pick a category (or type a new one, 100 characters maximum).');
    }
    if ($isFree) {
        $price = '0.00';
    } else {
        if ($rawPrice === '' || !is_numeric($rawPrice) || (float)$rawPrice <= 0 || (float)$rawPrice > 99999999) {
            throw new RuntimeException('Enter the price (more than 0). For a free item, tick "This item is free".');
        }
        $price = number_format((float)$rawPrice, 2, '.', '');
    }
    if ($action === 'update' && $itemId <= 0) {
        throw new RuntimeException('Invalid menu item.');
    }
    $station = in_array($in['station'] ?? '', ['kitchen', 'bar', 'coffee_bar'], true)
        ? $in['station'] : ($menu_type === 'food' ? 'kitchen' : 'bar');
    return [
        'id' => $itemId, 'name' => $name, 'category' => $category, 'description' => $description, 'price' => $price,
        'tags' => $tags, 'station' => $station,
        'is_available' => !empty($in['is_available']) ? 1 : 0,
        'show_pos' => !empty($in['show_pos']) ? 1 : 0,
        'show_room_service' => !empty($in['show_room_service']) ? 1 : 0,
        'barcode' => array_key_exists('barcode', $in) ? rhNormalizeBarcode((string)$in['barcode']) : null,
    ];
}

/**
 * Write one menu item (the 'add' / 'update' save, also used by 'grid_save' for each row) inside the CALLER's open
 * transaction, under the caller's menu lock: stale check (update), duplicate check, website row, the till's copy and
 * its stock link, the recipe ($recipeLines null = leave it, [] = clear it), then the row's new hash read back.
 * Never begins, commits or rolls back: a RuntimeException leaves the rollback to the caller.
 * Returns ['item_id', 'pos' => ['id', 'slug', ...], 'stock_msg', 'row_hash', 'cur' => the row before (update) or null].
 */
function rh_mm_item_write(PDO $pdo, string $action, string $menu_type, string $table, array $f, string $postedHash, ?array $recipeLines, int $userId, bool $stockOn): array
{
    $itemId = (int)$f['id'];
    $name = $f['name'];
    $category = $f['category'];
    $description = $f['description'];
    $price = $f['price'];
    $tags = $f['tags'];
    $station = $f['station'];
    $isAvail = $f['is_available'];
    $showPos = $f['show_pos'];
    $showRs = $f['show_room_service'];
    $barcode = $f['barcode'];

    $cur = null;
    if ($action === 'update') {
        // Refused when the item's form fields changed since this person opened it (or the page sent no hash).
        $stale = rh_stale_verify($pdo, $table, $itemId, rh_mm_stale_cols($table), $postedHash);
        if (!$stale['ok']) {
            throw new RuntimeException(str_replace('This record ', 'This menu item ', $stale['error']));
        }
        $curStmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE id = ? FOR UPDATE");
        $curStmt->execute([$itemId]);
        $cur = $curStmt->fetch(PDO::FETCH_ASSOC);
        if (!$cur) {
            throw new RuntimeException('This item no longer exists. Reload the page.');
        }
    }
    // On edit, only check when the name or category actually changes, so an item that already
    // has a twin (from before this check existed) can still be edited in place.
    $keyChanged = true;
    if ($cur && mb_strtolower(rh_clean_text($cur['item_name'])) === mb_strtolower($name) && (string)$cur['category'] === $category) {
        $keyChanged = false;
    }
    $dup = $keyChanged
        ? rh_find_duplicate($pdo, $table, 'item_name', $name, ['category' => $category], $action === 'update' ? $itemId : null)
        : null;
    if ($dup) {
        throw new RuntimeException('A ' . ($menu_type === 'food' ? 'food' : 'drink') . ' item called "' . $dup['value'] . '" already exists in "' . $category . '". Use a different name or edit the existing one.');
    }

    // New items go to the end of their category; an edit keeps its place unless it changes category.
    if ($cur && (string)$cur['category'] === $category) {
        $displayOrder = (int)$cur['display_order'];
    } else {
        $ord = $pdo->prepare("SELECT COALESCE(MAX(display_order), 0) + 1 FROM `{$table}` WHERE category = ?");
        $ord->execute([$category]);
        $displayOrder = (int)$ord->fetchColumn();
    }

    if ($action === 'add') {
        if ($menu_type === 'food') {
            $pdo->prepare("INSERT INTO food_menu (item_name, description, price, category, is_available, display_order, station, show_pos, show_room_service) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$name, $description, $price, $category, $isAvail, $displayOrder, $station, $showPos, $showRs]);
        } else {
            $pdo->prepare("INSERT INTO drink_menu (item_name, description, price, category, is_available, display_order, tags, station, show_pos, show_room_service) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$name, $description, $price, $category, $isAvail, $displayOrder, $tags, $station, $showPos, $showRs]);
        }
        $itemId = (int)$pdo->lastInsertId();
        $old = null;
    } else {
        if ($menu_type === 'food') {
            $pdo->prepare("UPDATE food_menu SET item_name = ?, description = ?, price = ?, category = ?, is_available = ?, display_order = ?, station = ?, show_pos = ?, show_room_service = ? WHERE id = ?")
                ->execute([$name, $description, $price, $category, $isAvail, $displayOrder, $station, $showPos, $showRs, $itemId]);
        } else {
            $pdo->prepare("UPDATE drink_menu SET item_name = ?, description = ?, price = ?, category = ?, is_available = ?, display_order = ?, tags = ?, station = ?, show_pos = ?, show_room_service = ? WHERE id = ?")
                ->execute([$name, $description, $price, $category, $isAvail, $displayOrder, $tags, $station, $showPos, $showRs, $itemId]);
        }
        $old = ['item_name' => $cur['item_name'], 'category' => $cur['category']];
    }

    // The till's copy of this item (price, station, where it shows, barcode) and its stock link.
    $pos = rh_menu_pos_sync_item($pdo, $menu_type, [
        'item_name' => $name, 'description' => $description, 'price' => $price, 'category' => $category,
        'station' => $station,
        // Edited without touching availability: leave the till's own setting (it may have been switched off there).
        'is_available' => ($cur && (int)$cur['is_available'] === $isAvail) ? null : $isAvail,
        'display_order' => $displayOrder,
        'show_pos' => $showPos, 'show_room_service' => $showRs, 'tags' => $tags,
    ], $old, $barcode);

    $stockMsg = '';
    if ($stockOn && $recipeLines !== null) {
        if ($recipeLines) {
            $saved = rh_menu_recipe_save($pdo, $pos['id'], $pos['slug'], null, null, $recipeLines, $userId);
            $stockMsg = ' Stock list saved (' . $saved['lines_written'] . ' item' . ($saved['lines_written'] === 1 ? '' : 's') . ').';
        } else {
            $removed = rh_menu_recipe_clear($pdo, $pos['id'], $pos['slug']);
            $stockMsg = $removed ? ' Stock list cleared.' : '';
        }
    }
    // The row's new hash, read back before the commit (the row is still locked): the page stores it for the next Save.
    $savedRow = rh_mm_stale_row($pdo, $table, $itemId, true);
    $newHash = $savedRow ? rh_stale_hash($savedRow, rh_mm_stale_cols($table)) : '';
    return ['item_id' => $itemId, 'pos' => $pos, 'stock_msg' => $stockMsg, 'row_hash' => $newHash, 'cur' => $cur];
}

/** The grid's editable columns: the posted key => the website row's column (SHEET_VIEW_PLAN S3). */
function rh_mm_grid_keys(): array
{
    return ['name' => 'item_name', 'category' => 'category', 'price' => 'price', 'is_available' => 'is_available',
        'station' => 'station', 'show_pos' => 'show_pos', 'show_room_service' => 'show_room_service'];
}

/**
 * The grid's posted rows (JSON: [{id, hash, set: {name?, category?, price?, is_available?, station?, show_pos?,
 * show_room_service?}}]) checked for shape only, sorted by id (one lock order). Throws RuntimeException.
 * @return array<int,array{id:int,hash:string,set:array}>
 */
function rh_mm_grid_parse(string $json): array
{
    $rows = json_decode($json, true);
    if (!is_array($rows) || !$rows || array_keys($rows) !== range(0, count($rows) - 1)) {
        throw new RuntimeException('Nothing to save.');
    }
    if (count($rows) > 500) {
        throw new RuntimeException('Too many rows in one save (500 at most). Save in smaller parts.');
    }
    $keys = rh_mm_grid_keys();
    $out = [];
    foreach ($rows as $r) {
        $id = is_array($r) ? ($r['id'] ?? null) : null;
        $id = (is_int($id) || (is_string($id) && ctype_digit($id))) ? (int)$id : 0;
        $hash = is_array($r) && is_string($r['hash'] ?? null) ? $r['hash'] : '';
        $set = is_array($r) && is_array($r['set'] ?? null) ? $r['set'] : null;
        if ($id <= 0 || isset($out[$id]) || !$set) {
            throw new RuntimeException('The changes could not be read. Reload the page and try again.');
        }
        foreach ($set as $k => $v) {
            if (!is_string($k) || !isset($keys[$k]) || !(is_scalar($v) || $v === null)) {
                throw new RuntimeException('The changes could not be read. Reload the page and try again.');
            }
        }
        $out[$id] = ['id' => $id, 'hash' => $hash, 'set' => $set];
    }
    ksort($out);
    return array_values($out);
}

/** A grid on/off value as 1 or 0 (true, 1, "1", "true", "yes" = 1). */
function rh_mm_grid_bool($v): int
{
    if (is_bool($v)) {
        return $v ? 1 : 0;
    }
    return in_array(strtolower(trim((string)$v)), ['1', 'true', 'yes', 'on'], true) ? 1 : 0;
}

/**
 * Why a grid row is refused as stale, in words: who changed it and when when the price log knows (the last logged
 * change of that item on this screen, within a minute of the row's last update), else a plain sentence.
 */
function rh_mm_grid_stale_text(PDO $pdo, string $table, string $menu_type, int $itemId, ?array $row, string $label): string
{
    if (!$row) {
        return $label . ' is no longer on the menu: reload to see the list.';
    }
    try {
        $st = $pdo->prepare(
            "SELECT l.created_at, COALESCE(NULLIF(u.full_name, ''), l.username) AS who
             FROM admin_activity_log l
             JOIN `{$table}` m ON m.id = ?
             LEFT JOIN admin_users u ON u.id = l.user_id
             WHERE l.action = 'value_change' AND l.details LIKE ? AND l.details LIKE ?
               AND ABS(TIMESTAMPDIFF(SECOND, l.created_at, m.updated_at)) <= 60
             ORDER BY l.created_at DESC, l.id DESC LIMIT 1"
        );
        $st->execute([$itemId, 'page=menu-management.php; id=' . $itemId . '; %',
            '%; field=Price (' . ($menu_type === 'food' ? 'food' : 'drinks') . '); kind=money;%']);
        $hit = $st->fetch(PDO::FETCH_ASSOC);
        if ($hit && trim((string)$hit['who']) !== '') {
            return $label . ' was changed by ' . trim((string)$hit['who']) . ' at ' . date('H:i', strtotime((string)$hit['created_at'])) . ': reload to see it.';
        }
    } catch (Throwable $e) {
        // the plain sentence below
    }
    return $label . ' was changed by someone else since the grid was loaded: reload to see it.';
}

/**
 * Apply the grid's rows inside the CALLER's open transaction (under the menu lock), each through the same input rules
 * and rh_mm_item_write() as the Edit form. Untouched columns keep their stored value exactly (the grid only sends what
 * changed). Every refused row is listed in 'problems' (the caller then rolls back all of it); 'log' holds the real
 * price changes for rh_value_log_record(); 'hashes' each row's new hash.
 */
function rh_mm_grid_apply(PDO $pdo, string $menu_type, string $table, array $rows, int $userId, bool $stockOn): array
{
    $cols = rh_mm_stale_cols($table);
    $keys = rh_mm_grid_keys();
    $out = ['problems' => [], 'log' => [], 'hashes' => [], 'saved' => 0];
    $curStmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE id = ? FOR UPDATE");
    foreach ($rows as $r) {
        $id = $r['id'];
        $set = $r['set'];
        $curStmt->execute([$id]);
        $cur = $curStmt->fetch(PDO::FETCH_ASSOC);
        $curStmt->closeCursor();
        $label = $cur ? (string)$cur['item_name'] : ('Item #' . $id);
        if (isset($set['name']) && is_string($set['name']) && rh_clean_text($set['name']) !== '' && !$cur) {
            $label = rh_clean_text($set['name']);
        }
        $stale = rh_stale_verify($pdo, $table, $id, $cols, $r['hash']);
        if (!$stale['ok']) {
            $out['problems'][] = preg_match('/^[a-f0-9]{32}$/', $r['hash'])
                ? rh_mm_grid_stale_text($pdo, $table, $menu_type, $id, $cur ?: null, $label)
                : $label . ': this page was opened before a change to how saving works: reload it and try again.';
            continue;
        }
        // The stored row with the grid's changes on top, through the Edit form's rules.
        $in = [
            'id' => $id, 'name' => $cur['item_name'], 'category' => $cur['category'], 'description' => (string)($cur['description'] ?? ''),
            'price' => (string)$cur['price'], 'tags' => (string)($cur['tags'] ?? ''), 'station' => $cur['station'],
            'is_available' => (int)$cur['is_available'], 'show_pos' => (int)$cur['show_pos'], 'show_room_service' => (int)$cur['show_room_service'],
        ];
        foreach ($set as $k => $v) {
            if (in_array($k, ['is_available', 'show_pos', 'show_room_service'], true)) {
                $in[$k] = rh_mm_grid_bool($v);
            } else {
                $in[$k] = $v === null ? '' : (string)$v;
            }
        }
        // The form quietly falls back to the default station; a grid cell must name a real one (no silent move to the bar).
        if (array_key_exists('station', $set) && !in_array($in['station'], ['kitchen', 'bar', 'coffee_bar'], true)) {
            $out['problems'][] = $label . ': pick a station (Kitchen, Bar or Coffee bar).';
            continue;
        }
        // A free item (stored at 0) stays free; typing 0 on a priced item is refused like the form does.
        $newPrice = str_replace(',', '', trim((string)$in['price']));
        if (abs((float)$cur['price']) < 0.005 && is_numeric($newPrice) && abs((float)$newPrice) < 0.005) {
            $in['free_item'] = 1;
        }
        try {
            $f = rh_mm_item_input($pdo, $table, $menu_type, 'update', $in);
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException) {
                throw $e; // a database error (deadlock, lost connection) ends the whole save; never carry on row by row
            }
            $out['problems'][] = $label . ': ' . $e->getMessage();
            continue;
        }
        // Columns the grid did not send keep their stored value byte for byte (no re-cleaning of old text).
        foreach ($keys as $k => $col) {
            if (!array_key_exists($k, $set)) {
                $f[$k] = in_array($k, ['is_available', 'show_pos', 'show_room_service'], true)
                    ? ($cur[$col] === null ? null : (int)$cur[$col])
                    : ($k === 'price' ? $f['price'] : $cur[$col]);
            }
        }
        $f['description'] = $cur['description'];
        if ($menu_type === 'drink') {
            $f['tags'] = $cur['tags'];
        }
        // Nothing really changed (8500 = 8500.00): no write, so nobody else's open copy goes stale for nothing.
        $changed = false;
        foreach ($set as $k => $v) {
            $col = $keys[$k];
            if ($k === 'price') {
                $same = number_format((float)$cur['price'], 2, '.', '') === $f['price'];
            } elseif (in_array($k, ['is_available', 'show_pos', 'show_room_service'], true)) {
                $same = (int)$cur[$col] === (int)$f[$k];
            } else {
                $same = (string)$cur[$col] === (string)$f[$k];
            }
            if (!$same) {
                $changed = true;
            }
        }
        if (!$changed) {
            $out['hashes'][$id] = rh_stale_hash($cur, $cols);
            continue;
        }
        try {
            $w = rh_mm_item_write($pdo, 'update', $menu_type, $table, $f, $r['hash'], null, $userId, $stockOn);
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException) {
                throw $e; // a database error (deadlock, lost connection) ends the whole save; never carry on row by row
            }
            $out['problems'][] = $label . ': ' . $e->getMessage();
            continue;
        }
        $out['hashes'][$id] = $w['row_hash'];
        $out['saved']++;
        if (number_format((float)$cur['price'], 2, '.', '') !== $f['price']) {
            $out['log'][] = ['page' => 'menu-management.php', 'item' => (string)$f['name'], 'id' => $id,
                'field' => 'Price (' . ($menu_type === 'food' ? 'food' : 'drinks') . ')',
                'old' => (string)$cur['price'], 'new' => $f['price'], 'kind' => 'money'];
        }
    }
    return $out;
}

// Handle menu item actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Security token invalid. Refresh the page and try again.']);
            exit;
        }
        header('Location: ' . basename($_SERVER['PHP_SELF']));
        exit;
    }
    $menuLockName = '';
    $jsonExtra = [];
    try {
        $action = (string)($_POST['action'] ?? '');
        // The drinks tab sends 'drinks'; only that or 'drink' selects drink_menu.
        $menu_type = in_array((string)($_POST['menu_type'] ?? 'food'), ['drink', 'drinks'], true) ? 'drink' : 'food';
        $table = $menu_type === 'food' ? 'food_menu' : 'drink_menu';
        $stockOn = function_exists('ensureStockTablesExist') && ensureStockTablesExist();

        if ($action === 'save_category_order') {
            $menu_type = $_POST['order_type'] ?? 'food';
            $order_setting = $menu_type === 'food' ? 'menu_food_categories_order' : 'menu_drink_categories_order';
            $categories = $_POST['categories'] ?? [];

            updateSetting($order_setting, json_encode($categories));

            // Clear cache
            require_once __DIR__ . '/../config/cache.php';
            clearCache();

            $message = 'Category order updated successfully!';
        } elseif ($action === 'reorder_items') {
            $ids = $_POST['ids'] ?? [];
            if (!is_array($ids)) {
                $ids = [];
            }
            $pdo->beginTransaction();
            $upd = $pdo->prepare("UPDATE `{$table}` SET display_order = ? WHERE id = ?");
            $sel = $pdo->prepare("SELECT item_name, category FROM `{$table}` WHERE id = ?");
            $updPos = $pdo->prepare("UPDATE menu_items SET display_order = ? WHERE id = ?");
            foreach ($ids as $order => $id) {
                $id = (int)$id;
                if ($id <= 0) {
                    continue;
                }
                $upd->execute([$order + 1, $id]);
                $sel->execute([$id]);
                $r = $sel->fetch(PDO::FETCH_ASSOC);
                $p = $r ? rh_menu_pos_find($pdo, (string)$r['item_name'], (string)$r['category']) : null;
                if ($p) {
                    $updPos->execute([$order + 1, $p['id']]);
                }
            }
            $pdo->commit();
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true]);
            exit;
        } elseif ($action === 'add' || $action === 'update') {
            // Parse and check first (no lock yet), exactly as before: the one set of rules is rh_mm_item_input().
            $f = rh_mm_item_input($pdo, $table, $menu_type, $action, $_POST);

            // Same name within the same menu type + category is a duplicate (lock covers check + write).
            $menuLockName = substr('rh_form_menu_item_' . (defined('DB_NAME') ? DB_NAME : 'db'), 0, 64); // one lock for food and drinks: a barcode is unique across both
            if ((int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote($menuLockName) . ', 10)')->fetchColumn() !== 1) {
                $menuLockName = '';
                throw new RuntimeException('Someone else is saving a menu item right now. Please try again in a moment.');
            }

            $recipeLines = null; // null = the stock list was not touched in the form
            if ($stockOn && !empty($_POST['recipe_changed'])) {
                $recipeLines = json_decode((string)($_POST['recipe_lines'] ?? '[]'), true);
                if (!is_array($recipeLines)) {
                    $recipeLines = [];
                }
            }
            // One transaction from the stale-edit check to the till copy: nothing is written when the check fails
            // (rh_mm_item_write throws, the catch below rolls back).
            $pdo->beginTransaction();
            $w = rh_mm_item_write($pdo, $action, $menu_type, $table, $f, rh_stale_posted(), $recipeLines, (int)$user['id'], $stockOn);
            $pdo->commit();
            $message = ($action === 'add' ? 'Menu item added.' : 'Menu item updated.') . $w['stock_msg'];
            $jsonExtra = ['pos_id' => $w['pos']['id'], 'row_hash' => $w['row_hash']];
        } elseif ($action === 'grid_save') {
            // Sheet view (SHEET_VIEW_PLAN S3): many rows in ONE transaction, each through the Edit form's rules and
            // rh_mm_item_write(). One refused row (changed by someone else, a bad price, a duplicate) = nothing saved.
            $gridRows = rh_mm_grid_parse((string)($_POST['rows'] ?? ''));
            $menuLockName = substr('rh_form_menu_item_' . (defined('DB_NAME') ? DB_NAME : 'db'), 0, 64);
            if ((int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote($menuLockName) . ', 10)')->fetchColumn() !== 1) {
                $menuLockName = '';
                throw new RuntimeException('Someone else is saving a menu item right now. Please try again in a moment.');
            }
            $pdo->beginTransaction();
            $g = rh_mm_grid_apply($pdo, $menu_type, $table, $gridRows, (int)$user['id'], $stockOn);
            if ($g['problems']) {
                $pdo->rollBack();
                throw new RuntimeException('Nothing was saved. ' . implode(' ', array_slice($g['problems'], 0, 20))
                    . (count($g['problems']) > 20 ? ' And ' . (count($g['problems']) - 20) . ' more.' : ''));
            }
            // Each real price change, old -> new, in the same transaction as the save.
            if ($g['log']) {
                $logged = rh_value_log_record($pdo, $g['log']);
                if ($logged['failed'] > 0) {
                    $pdo->rollBack();
                    throw new RuntimeException('Nothing was saved: the price change log could not be written. Please try again.');
                }
            }
            $pdo->commit();
            $message = $g['saved'] === 0 ? 'Nothing had changed.' : ('Saved ' . $g['saved'] . ' item' . ($g['saved'] === 1 ? '' : 's') . '.');
            $jsonExtra = ['saved' => $g['saved'], 'hashes' => (object)$g['hashes']];
        } elseif ($action === 'delete') {
            $res = rh_mm_delete_one($pdo, $table, (int)($_POST['id'] ?? 0));
            if ($res['mode'] === 'gone') {
                throw new RuntimeException('This item is already gone. Reload the page.');
            }
            if ($res['mode'] === 'blocked') {
                throw new RuntimeException('This item is on ' . $res['open_lines'] . ' open order line(s). Close or settle those orders first, then delete it (or mark it unavailable now).');
            }
            if ($res['mode'] === 'archived') {
                $message = 'This item has sales history, so it cannot be deleted. It has been marked unavailable and hidden from the till and room service instead.';
            } else {
                $message = 'Menu item deleted.' . ($res['stock_removed'] ? ' What it uses from stock was removed too.' : '') . ($res['deals'] > 0 ? ' (' . $res['deals'] . ' deal(s) updated.)' : '');
            }
        } elseif ($action === 'menu_bulk_delete' || $action === 'menu_delete_all') {
            // Delete selected / Delete all: same rule per item as the one-item Delete, one transaction per item, so an
            // item on an open order is left alone without undoing the others. Never a whole-table DELETE.
            if (!$canBulkDelete) {
                if (function_exists('rh_sa_hook_mark_refused')) {
                    rh_sa_hook_mark_refused();
                }
                http_response_code(403);
                throw new RuntimeException('Only an administrator with the "Clear Stock Data" permission can delete several menu items at once.');
            }
            $todo = []; // table => ids
            if ($action === 'menu_bulk_delete') {
                $ids = $_POST['ids'] ?? [];
                $ids = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), static function ($v) { return $v > 0; }))) : [];
                if (!$ids) {
                    throw new RuntimeException('Tick at least one item first.');
                }
                if (count($ids) > 5000) {
                    throw new RuntimeException('Too many items in one go. Delete them in smaller groups.');
                }
                $todo[$table] = $ids;
            } else {
                $scope = (string)($_POST['scope'] ?? '');
                $tables = $scope === 'food' ? ['food_menu'] : ($scope === 'drinks' ? ['drink_menu'] : ($scope === 'both' ? ['food_menu', 'drink_menu'] : []));
                if (!$tables) {
                    throw new RuntimeException('Choose which menu to delete.');
                }
                if (trim((string)($_POST['confirm_text'] ?? '')) !== 'DELETE') {
                    throw new RuntimeException('Type DELETE to confirm.');
                }
                foreach ($tables as $t) {
                    $todo[$t] = array_map('intval', $pdo->query("SELECT id FROM `{$t}` ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
                }
            }

            // Same lock as add / edit, so a save cannot land half-way through.
            $menuLockName = substr('rh_form_menu_item_' . (defined('DB_NAME') ? DB_NAME : 'db'), 0, 64);
            if ((int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote($menuLockName) . ', 10)')->fetchColumn() !== 1) {
                $menuLockName = '';
                throw new RuntimeException('Someone else is saving a menu item right now. Please try again in a moment.');
            }
            if (function_exists('set_time_limit')) {
                @set_time_limit(300);
            }

            $done = ['deleted' => [], 'archived' => [], 'blocked' => []];
            $deals = 0;
            $failed = 0;
            foreach ($todo as $t => $ids) {
                $label = $t === 'food_menu' ? 'food' : 'drink';
                foreach ($ids as $id) {
                    try {
                        $r = rh_mm_delete_one($pdo, $t, (int)$id);
                    } catch (Throwable $e) {
                        error_log('menu-management bulk delete #' . (int)$id . ': ' . $e->getMessage());
                        $failed++;
                        continue;
                    }
                    if ($r['mode'] === 'gone') {
                        continue;
                    }
                    $done[$r['mode']][] = $r['name'] . ' (' . $label . ')';
                    $deals += $r['deals'];
                }
            }
            $nDel = count($done['deleted']);
            $nArc = count($done['archived']);
            $nBlk = count($done['blocked']);
            $plural = static function (int $n, string $one, string $many): string { return $n . ' ' . ($n === 1 ? $one : $many); };

            if ($nDel + $nArc + $nBlk + $failed === 0) {
                $message = 'There was nothing to delete.';
            } else {
                $parts = [];
                $parts[] = $plural($nDel, 'item', 'items') . ' deleted' . ($nDel > 0 ? ' (and what they use from stock)' : '') . '.';
                if ($nArc > 0) {
                    $parts[] = $plural($nArc, 'item has', 'items have') . ' sales history, so ' . ($nArc === 1 ? 'it was' : 'they were') . ' marked unavailable and hidden instead.';
                }
                if ($nBlk > 0) {
                    $parts[] = $plural($nBlk, 'item is', 'items are') . ' on an open order and ' . ($nBlk === 1 ? 'was' : 'were') . ' left. Close or settle those orders first.';
                }
                if ($failed > 0) {
                    $parts[] = $plural($failed, 'item', 'items') . ' could not be deleted (nothing changed for ' . ($failed === 1 ? 'it' : 'them') . '). Please try again.';
                }
                if ($deals > 0) {
                    $parts[] = $plural($deals, 'deal', 'deals') . ' updated.';
                }
                $message = implode(' ', $parts);

                // System Logs: who, what (every item name) and the outcome. The activity hook adds its own screen row.
                $scopeText = count($todo) === 2 ? 'Food and drink menus' : (isset($todo['food_menu']) ? 'Food menu' : 'Drink menu');
                $logDetails = $scopeText . ': ' . $nDel . ' deleted, ' . $nArc . ' hidden (sales history), ' . $nBlk . ' left (open orders)'
                    . ($failed > 0 ? ', ' . $failed . ' failed' : '') . '.'
                    . ($nDel > 0 ? ' Deleted: ' . implode(', ', $done['deleted']) . '.' : '')
                    . ($nArc > 0 ? ' Hidden: ' . implode(', ', $done['archived']) . '.' : '')
                    . ($nBlk > 0 ? ' Left: ' . implode(', ', $done['blocked']) . '.' : '');
                if (mb_strlen($logDetails) > 3990) {
                    $logDetails = mb_substr($logDetails, 0, 3980) . ' (more)';
                }
                logActivity((int)$user['id'], $action === 'menu_delete_all' ? 'menu_items_all_deleted' : 'menu_items_bulk_deleted', $logDetails);
            }
            $jsonExtra = ['deleted' => $nDel, 'hidden' => $nArc, 'left' => $nBlk, 'failed' => $failed];
        } elseif ($action === 'toggle_availability') {
            // A quick switch is never refused; it hands back the row's new hash (rh_mm_switch_hash) so the next Save is not refused.
            $itemId = (int)($_POST['id'] ?? 0);
            $pdo->beginTransaction();
            $webRow = rh_mm_stale_row($pdo, $table, $itemId, true);
            if (!$webRow) {
                throw new RuntimeException('This item no longer exists. Reload the page.');
            }
            $newAvail = ((int)$webRow['is_available'] === 1) ? 0 : 1;
            $pdo->prepare("UPDATE `{$table}` SET is_available = ? WHERE id = ?")->execute([$newAvail, $itemId]);
            $pos = rh_menu_pos_find($pdo, (string)$webRow['item_name'], (string)$webRow['category']);
            if ($pos) {
                $pdo->prepare("UPDATE menu_items SET is_available = ? WHERE id = ?")->execute([$newAvail, $pos['id']]);
            }
            $rowHash = rh_mm_switch_hash($table, $webRow, rh_mm_stale_row($pdo, $table, $itemId, true), 'is_available', $newAvail, rh_stale_posted());
            $pdo->commit();
            $message = $newAvail ? 'Item is available again.' : 'Item marked unavailable: hidden from the till, room service and the guest menu.';
            $jsonExtra = ['is_available' => $newAvail, 'row_hash' => $rowHash];
        } elseif ($action === 'toggle_room_service') {
            // Room service tab switch: the website row and the till copy together. 'value' 0/1 sets it, absent flips it.
            $itemId = (int)($_POST['id'] ?? 0);
            $rawVal = (string)($_POST['value'] ?? '');
            $before = rh_mm_stale_row($pdo, $table, $itemId); // for the new hash; any other change in between withholds it
            $res = rh_mm_set_room_service($pdo, $table, $itemId, $rawVal === '' ? null : (int)($rawVal === '1'));
            if (!$res) {
                throw new RuntimeException('This item no longer exists. Reload the page.');
            }
            $message = $res['show_room_service']
                ? '"' . $res['name'] . '" is on room service.'
                : '"' . $res['name'] . '" is off room service.';
            $rowHash = rh_mm_switch_hash($table, $before, rh_mm_stale_row($pdo, $table, $itemId), 'show_room_service', (int)$res['show_room_service'], rh_stale_posted());
            $jsonExtra = ['show_room_service' => $res['show_room_service'], 'row_hash' => $rowHash];
        } elseif ($action === 'menu_move_category') {
            // Move selected to category: anyone who may edit items here (same page permission as the Edit form).
            // Drinks for everyone with page access; food moves stay with Clear Stock Data holders (owner asked for drinks).
            if ($menu_type === 'food' && !$canBulkDelete) {
                if (function_exists('rh_sa_hook_mark_refused')) {
                    rh_sa_hook_mark_refused();
                }
                http_response_code(403);
                throw new RuntimeException('Only an administrator with the "Clear Stock Data" permission can move food items in bulk. Use Edit on each item instead.');
            }
            $ids = $_POST['ids'] ?? [];
            $ids = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), static function ($v) { return $v > 0; }))) : [];
            if (!$ids) {
                throw new RuntimeException('Tick at least one item first.');
            }
            if (count($ids) > 5000) {
                throw new RuntimeException('Too many items in one go. Move them in smaller groups.');
            }
            $category = rh_clean_text($_POST['category'] ?? '');
            if ($category === '__new__') {
                $category = rh_clean_text($_POST['new_category'] ?? '');
            }
            if ($category === '' || mb_strlen($category) > 100) {
                throw new RuntimeException('Pick the category to move to (or type a new one, 100 characters maximum).');
            }
            // Other capitals than a category already on this menu join that one (no "Beer" and "beer").
            $sameCat = $pdo->prepare("SELECT category FROM `{$table}` WHERE LOWER(TRIM(category)) = LOWER(?) ORDER BY id ASC LIMIT 1");
            $sameCat->execute([$category]);
            $existingCat = $sameCat->fetchColumn();
            if ($existingCat !== false && trim((string)$existingCat) !== '') {
                $category = (string)$existingCat;
            }

            // Same lock as add / edit / bulk delete.
            $menuLockName = substr('rh_form_menu_item_' . (defined('DB_NAME') ? DB_NAME : 'db'), 0, 64);
            if ((int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote($menuLockName) . ', 10)')->fetchColumn() !== 1) {
                $menuLockName = '';
                throw new RuntimeException('Someone else is saving a menu item right now. Please try again in a moment.');
            }
            if (function_exists('set_time_limit')) {
                @set_time_limit(300);
            }
            $done = ['moved' => [], 'duplicate' => [], 'blocked' => [], 'same' => []];
            $failed = 0;
            $blockReason = '';
            foreach ($ids as $id) {
                try {
                    $r = rh_mm_move_category($pdo, $menu_type, (int)$id, $category);
                } catch (Throwable $e) {
                    error_log('menu-management move category #' . (int)$id . ': ' . $e->getMessage());
                    $failed++;
                    continue;
                }
                if ($r['mode'] === 'gone') {
                    continue;
                }
                $done[$r['mode']][] = $r['name'];
                if ($r['mode'] === 'blocked' && $blockReason === '') {
                    $blockReason = $r['reason'];
                }
            }
            $nMov = count($done['moved']);
            $nDup = count($done['duplicate']);
            $nBlk = count($done['blocked']);
            $nSame = count($done['same']);
            $plural = static function (int $n, string $one, string $many): string { return $n . ' ' . ($n === 1 ? $one : $many); };
            $parts = [$plural($nMov, 'item', 'items') . ' moved to "' . $category . '".'];
            if ($nDup > 0) {
                $parts[] = 'Skipped (an item with the same name is already in "' . $category . '"): ' . implode(', ', $done['duplicate']) . '.';
            }
            if ($nBlk > 0) {
                $parts[] = 'Left where ' . ($nBlk === 1 ? 'it is' : 'they are') . ': ' . implode(', ', $done['blocked']) . ' (' . rtrim($blockReason, '.') . ').';
            }
            if ($nSame > 0) {
                $parts[] = $plural($nSame, 'item was', 'items were') . ' already in "' . $category . '".';
            }
            if ($failed > 0) {
                $parts[] = $plural($failed, 'item', 'items') . ' could not be moved (nothing changed for ' . ($failed === 1 ? 'it' : 'them') . '). Please try again.';
            }
            $message = implode(' ', $parts);
            if ($nMov + $nDup + $nBlk + $failed > 0) {
                $logDetails = ($menu_type === 'food' ? 'Food' : 'Drink') . ' menu, to "' . $category . '": ' . $nMov . ' moved, ' . $nDup . ' skipped (same name there), '
                    . $nBlk . ' left (open orders)' . ($failed > 0 ? ', ' . $failed . ' failed' : '') . '.'
                    . ($nMov > 0 ? ' Moved: ' . implode(', ', $done['moved']) . '.' : '')
                    . ($nDup > 0 ? ' Skipped: ' . implode(', ', $done['duplicate']) . '.' : '')
                    . ($nBlk > 0 ? ' Left: ' . implode(', ', $done['blocked']) . '.' : '');
                if (mb_strlen($logDetails) > 3990) {
                    $logDetails = mb_substr($logDetails, 0, 3980) . ' (more)';
                }
                logActivity((int)$user['id'], 'menu_items_category_moved', $logDetails);
            }
            $jsonExtra = ['moved' => $nMov, 'skipped' => $nDup, 'skipped_names' => $done['duplicate'], 'left' => $nBlk, 'left_names' => $done['blocked'], 'failed' => $failed, 'category' => $category];
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof RuntimeException || $e instanceof InvalidArgumentException) {
            $error = $e->getMessage();
        } else {
            error_log('menu-management: ' . $e->getMessage());
            $error = 'Something went wrong and nothing was changed. Please try again.';
        }
    }
    if ($menuLockName !== '') {
        try { $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($menuLockName) . ')'); } catch (Throwable $e2) {}
    }
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge(['success' => $error === '', 'message' => $error !== '' ? $error : $message], $error === '' ? $jsonExtra : []));
        exit;
    }
}

// Fetch all menu items grouped by category
$food_items = [];
$drink_items = [];
try {
    $food_items = $pdo->query("SELECT * FROM food_menu ORDER BY category ASC, display_order ASC, item_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $drink_items = $pdo->query("SELECT * FROM drink_menu ORDER BY category ASC, display_order ASC, item_name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('menu-management fetch: ' . $e->getMessage());
    $error = 'Could not load the menu items. Please reload the page.';
}

// Every item here needs a till copy (the stock link and the till work from it). Insert-only, idempotent.
try {
    rh_menu_pos_backfill($pdo, ['food' => $food_items, 'drink' => $drink_items]);
} catch (Throwable $e) {
    error_log('menu-management: till sync: ' . $e->getMessage());
}
$posMap = [];
try {
    $posMap = rh_menu_pos_map($pdo);
} catch (Throwable $e) {
    error_log('menu-management: till map: ' . $e->getMessage());
}

// Stock links (recipes) of every item: one query, keyed by till item id + category slug.
$stockReady = function_exists('ensureStockTablesExist') && ensureStockTablesExist();
$recipeBy = [];
if ($stockReady) {
    try {
        $rows = $pdo->query(
            "SELECT sr.menu_item_id, sr.menu_type, i.name, i.unit, i.pack_name, i.pack_size, i.cost_per_unit,
                    ri.quantity_per_portion, ri.yield_percent
               FROM stock_recipes sr
               JOIN stock_recipe_ingredients ri ON ri.recipe_id = sr.id
               JOIN stock_ingredients i ON i.id = ri.ingredient_id
              ORDER BY i.name"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $recipeBy[$r['menu_item_id'] . '|' . $r['menu_type']][] = $r;
        }
    } catch (Throwable $e) {
        error_log('menu-management: recipes: ' . $e->getMessage());
    }
}

$currencySymbol = (string)getSetting('currency_symbol');
$stationLabels = ['kitchen' => 'Kitchen', 'bar' => 'Bar', 'coffee_bar' => 'Coffee bar'];

// Category lists for the item form: the usual ones plus anything already in use.
$groupItems = static function (array $items): array {
    $g = [];
    foreach ($items as $item) {
        $g[$item['category']][] = $item;
    }
    ksort($g, SORT_NATURAL | SORT_FLAG_CASE);
    return $g;
};
$grouped_food = $groupItems($food_items);
$grouped_drinks = $groupItems($drink_items);
$food_categories = array_values(array_unique(array_merge(['Breakfast', 'Lunch', 'Dinner', 'Snacks', 'Room Service'], array_keys($grouped_food))));
sort($food_categories, SORT_NATURAL | SORT_FLAG_CASE);
$drink_categories = array_values(array_unique(array_merge(['Coffee', 'Tea', 'Juice', 'Cocktails', 'Mocktails', 'Beer', 'Wine', 'Spirits', 'Soft Drinks', 'Room Service'], array_keys($grouped_drinks))));
sort($drink_categories, SORT_NATURAL | SORT_FLAG_CASE);

// Filter dropdown: every category that has items, with its count.
$filterCats = [];
foreach (array_merge($food_items, $drink_items) as $it) {
    $filterCats[$it['category']] = ($filterCats[$it['category']] ?? 0) + 1;
}
ksort($filterCats, SORT_NATURAL | SORT_FLAG_CASE);

/** What the Edit form needs for one row (data-item JSON), shared by the Food / Drinks rows and the Room service rows. */
$mmItemData = static function (string $tab, array $item) use ($posMap): array {
    $pos = $posMap[rh_menu_pos_key((string)$item['item_name'], (string)$item['category'])] ?? null;
    $station = $item['station'] ?? ($tab === 'food' ? 'kitchen' : 'bar');
    return [
        'id' => (int)$item['id'], 'type' => $tab, 'name' => $item['item_name'], 'category' => $item['category'],
        'description' => (string)($item['description'] ?? ''), 'price' => (float)$item['price'], 'tags' => (string)($item['tags'] ?? ''),
        'station' => $station,
        'show_pos' => (!isset($item['show_pos']) || (int)$item['show_pos'] === 1) ? 1 : 0,
        'show_rs' => (!isset($item['show_room_service']) || (int)$item['show_room_service'] === 1) ? 1 : 0,
        'avail' => (int)$item['is_available'] === 1 ? 1 : 0,
        'barcode' => $pos && $pos['barcode'] !== null ? (string)$pos['barcode'] : '', 'pos_id' => $pos ? $pos['id'] : 0, 'slug' => $pos ? $pos['slug'] : '',
        // Stale-edit hash of the raw database row (never the float price above); the Edit form posts it back as _row_hash.
        'row_hash' => rh_stale_hash($item, rh_mm_stale_cols($tab === 'food' ? 'food_menu' : 'drink_menu')),
    ];
};
$mmJsonAttr = static function (array $data): string {
    return htmlspecialchars(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
};

/** One menu tab: a card per category with a readable table of its items. */
$mmRenderTab = static function (string $tab, array $grouped) use ($posMap, $recipeBy, $currencySymbol, $stationLabels, $fb_menu_posting_on, $fb_share_attrs, $canBulkDelete, $mmItemData, $mmJsonAttr): void {
    $menuType = $tab === 'food' ? 'food' : 'drink';
    // Tick boxes: Delete selected needs Clear Stock Data; on Drinks they also serve "Move selected to category", which
    // anyone who can edit items here may use (owner 2026-11-21).
    $canTick = $canBulkDelete || $tab === 'drinks';
    if (!$grouped) {
        echo '<div class="empty-state mm-empty-all"><p>No ' . ($tab === 'food' ? 'food' : 'drink') . ' items yet. Use "Add item" to create the first one.</p></div>';
        return;
    }
    if ($tab === 'drinks') {
        // Category buttons: show one category's section at a time (a view, not a filter: ticked rows outside it are unticked).
        $all = 0;
        foreach ($grouped as $items) {
            $all += count($items);
        }
        ?>
        <div class="mm-catbar" role="group" aria-label="Show one drink category">
            <button type="button" class="mm-btn mm-btn-sm mm-catbtn is-active" data-catbtn="" aria-pressed="true" onclick="mmShowDrinkCat('')">All (<?= (int)$all ?>)</button>
            <?php foreach ($grouped as $category => $items): ?>
                <button type="button" class="mm-btn mm-btn-sm mm-catbtn" data-catbtn="<?= htmlspecialchars((string)$category, ENT_QUOTES) ?>" aria-pressed="false" onclick="mmShowDrinkCat(this.dataset.catbtn)"><?= htmlspecialchars((string)$category) ?> (<?= count($items) ?>)</button>
            <?php endforeach; ?>
        </div>
        <?php
    }
    foreach ($grouped as $category => $items) {
        $catId = $tab . '-cat-' . preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$category));
        ?>
        <div class="category-section" id="<?= htmlspecialchars($catId) ?>" data-cat="<?= htmlspecialchars((string)$category, ENT_QUOTES) ?>">
            <h3 class="category-header">
                <span><?= htmlspecialchars((string)$category) ?> <span class="cat-count" data-total="<?= count($items) ?>">(<?= count($items) ?>)</span></span>
                <button type="button" class="mm-btn mm-btn-sm" onclick="mmOpenAdd('<?= $tab ?>', this.closest('.category-section').dataset.cat)">Add item here</button>
            </h3>
            <div class="table-responsive">
                <table class="menu-table">
                    <thead>
                        <tr>
                            <?php if ($canTick): ?>
                                <th class="mm-sel-col"><input type="checkbox" class="mm-sel-cat" aria-label="Select every item shown in <?= htmlspecialchars((string)$category, ENT_QUOTES) ?>"></th>
                            <?php endif; ?>
                            <th class="drag-col" title="Drag to reorder"></th>
                            <th>Item</th>
                            <th>Price (<?= htmlspecialchars($currencySymbol) ?>)</th>
                            <th>Shown in</th>
                            <th>Uses from stock</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item):
                            $pos = $posMap[rh_menu_pos_key((string)$item['item_name'], (string)$item['category'])] ?? null;
                            $lines = $pos ? ($recipeBy[$pos['id'] . '|' . $pos['slug']] ?? []) : [];
                            $price = (float)$item['price'];
                            // Stock cost of one sale, and whether it is above the price (rh_menu_cost_check, menu-recipe-lib.php).
                            $costCheck = rh_menu_cost_check($lines, $price);
                            $cost = $costCheck['cost'];
                            $costOver = $costCheck['over'];
                            $showPos = !isset($item['show_pos']) || (int)$item['show_pos'] === 1;
                            $showRs = !isset($item['show_room_service']) || (int)$item['show_room_service'] === 1;
                            $avail = (int)$item['is_available'] === 1;
                            $station = $item['station'] ?? ($menuType === 'food' ? 'kitchen' : 'bar');
                            $barcode = $pos && $pos['barcode'] !== null ? (string)$pos['barcode'] : '';
                            $data = $mmItemData($tab, $item);
                            $search = mb_strtolower($item['item_name'] . ' ' . $item['category'] . ' ' . $barcode);
                            ?>
                            <tr id="<?= $menuType ?>-row-<?= (int)$item['id'] ?>" class="mm-row" data-tab="<?= $tab ?>" data-cat="<?= htmlspecialchars((string)$item['category'], ENT_QUOTES) ?>"
                                data-search="<?= htmlspecialchars($search, ENT_QUOTES) ?>" data-rs="<?= $showRs ? 1 : 0 ?>" data-avail="<?= $avail ? 1 : 0 ?>" data-stock="<?= $lines ? 1 : 0 ?>"
                                data-item="<?= $mmJsonAttr($data) ?>">
                                <?php if ($canTick): ?>
                                    <td class="mm-sel-col">
                                        <label class="mm-sel-lbl"><input type="checkbox" class="mm-sel" value="<?= (int)$item['id'] ?>" aria-label="Select <?= htmlspecialchars((string)$item['item_name'], ENT_QUOTES) ?>"><span class="mm-sel-txt">Select</span></label>
                                    </td>
                                <?php endif; ?>
                                <td class="drag-col">
                                    <span class="drag-handle" title="Drag to reorder"><i class="fas fa-grip-vertical"></i></span>
                                </td>
                                <td class="mm-c-name" data-label="Item">
                                    <strong class="mm-item-name"><?= htmlspecialchars($item['item_name']) ?></strong>
                                    <?php if (trim((string)($item['description'] ?? '')) !== ''): ?>
                                        <span class="mm-sub"><?= htmlspecialchars(mb_strimwidth((string)$item['description'], 0, 90, '…')) ?></span>
                                    <?php endif; ?>
                                    <?php if ($barcode !== ''): ?>
                                        <span class="mm-sub">Barcode <?= htmlspecialchars($barcode) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($item['tags'])): ?>
                                        <span class="mm-sub"><?= htmlspecialchars((string)$item['tags']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="mm-c-price" data-label="Price"><?= $price > 0 ? number_format($price, 2) : '<span class="mm-tag">Free</span>' ?></td>
                                <td data-label="Shown in">
                                    <span class="mm-tag"><?= htmlspecialchars($stationLabels[$station] ?? 'Kitchen') ?></span>
                                    <?php if ($showPos): ?><span class="mm-tag">Till</span><?php endif; ?>
                                    <span class="mm-tag mm-tag-rs"<?= $showRs ? '' : ' hidden' ?>>Room service</span>
                                    <span class="mm-tag mm-tag-off mm-tag-web" data-pos="<?= $showPos ? 1 : 0 ?>"<?= (!$showPos && !$showRs) ? '' : ' hidden' ?>>Website only</span>
                                    <?php if ($avail && $pos && (int)$pos['is_available'] === 0): ?><span class="mm-tag mm-tag-off" title="Switched off from the till (86). Marking it unavailable and available again here puts it back.">Off at the till</span><?php endif; ?>
                                </td>
                                <td data-label="Uses from stock" class="mm-c-stock">
                                    <?php if ($lines): ?>
                                        <?php foreach (array_slice($lines, 0, 2) as $l): ?>
                                            <span class="mm-uses"><?= htmlspecialchars($l['name']) ?>: <?= htmlspecialchars(rh_recipe_fmt_qty((float)$l['quantity_per_portion'])) ?> <?= htmlspecialchars($l['unit']) ?></span>
                                        <?php endforeach; ?>
                                        <?php if (count($lines) > 2): ?><span class="mm-sub">+<?= count($lines) - 2 ?> more</span><?php endif; ?>
                                        <span class="mm-sub">Cost <?= number_format($cost, 2) ?><?= $price > 0 ? ' (' . round($cost / $price * 100) . '% of price)' : '' ?></span>
                                        <?php if ($costOver): ?>
                                            <span class="mm-cost-flag"><span class="mm-tag mm-tag-off">Costs more than it sells for</span> <i class="help" data-tip="<?= htmlspecialchars('Compares the stock cost of one sale (each linked stock item: the amount one sale uses × its cost per unit) with this item\'s price. Here one sale uses ' . $currencySymbol . ' ' . number_format($cost, 2) . ' of stock but sells for ' . $currencySymbol . ' ' . number_format($price, 2) . '. Open Edit to check the amounts, or the stock cost may be a crate price.', ENT_QUOTES, 'UTF-8') ?>">?</i></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="mm-sub">Not linked to stock</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Status">
                                    <button type="button" class="mm-pill <?= $avail ? 'is-on' : 'is-off' ?>" onclick="mmToggle(<?= (int)$item['id'] ?>, '<?= $tab ?>')"
                                        title="<?= $avail ? 'Click to mark unavailable' : 'Click to mark available' ?>"><?= $avail ? 'Available' : 'Unavailable' ?></button>
                                </td>
                                <td class="actions-cell">
                                    <div class="action-buttons">
                                        <button type="button" class="btn-action btn-edit" onclick="mmOpenEdit(this)">Edit</button>
                                        <button type="button" class="btn-action btn-delete" onclick="mmConfirmDelete(<?= (int)$item['id'] ?>, '<?= $tab ?>')">Delete</button>
                                        <?php if ($fb_menu_posting_on): ?>
                                            <button type="button" class="btn-action btn-facebook"
                                                onclick='openFbMenuModal(<?= (int)$item["id"] ?>, <?= htmlspecialchars(json_encode($item["item_name"]), ENT_QUOTES, "UTF-8") ?>, <?= htmlspecialchars(json_encode((float)$item["price"]), ENT_QUOTES, "UTF-8") ?>, <?= htmlspecialchars(json_encode($item["category"] ?? ""), ENT_QUOTES, "UTF-8") ?>, "<?= $menuType ?>")'
                                                <?= $fb_share_attrs ?>>
                                                <i class="fab fa-facebook-f"></i> Feature
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    }
};

// Room service tab: how many items are on it now (food + drinks). A NULL flag counts as on, as the rows show it.
$rsCount = 0;
foreach (array_merge($food_items, $drink_items) as $it) {
    if (!isset($it['show_room_service']) || (int)$it['show_room_service'] === 1) {
        $rsCount++;
    }
}

/** Room service tab: every food and drink item, grouped by category, with an on/off switch that saves at once. */
$mmRenderRs = static function (array $groups) use ($currencySymbol, $recipeBy, $mmItemData, $mmJsonAttr): void {
    ?>
    <div class="mm-rs-head">
        <div class="mm-rs-filter" role="group" aria-label="Which items to show">
            <button type="button" class="mm-btn mm-btn-sm mm-rsf is-active" data-rsf="on" aria-pressed="true" onclick="mmRsFilter('on')">On room service</button>
            <button type="button" class="mm-btn mm-btn-sm mm-rsf" data-rsf="off" aria-pressed="false" onclick="mmRsFilter('off')">Not on room service</button>
            <button type="button" class="mm-btn mm-btn-sm mm-rsf" data-rsf="all" aria-pressed="false" onclick="mmRsFilter('all')">All</button>
        </div>
        <p class="mm-hint">Switch an item on or off for the room service menu. It saves straight away, on the website menu and the till.</p>
    </div>
    <div class="mm-nomatch" id="mmRsEmpty" hidden>
        <p id="mmRsEmptyText">No items to show.</p>
    </div>
    <?php foreach (['food' => 'Food', 'drinks' => 'Drinks'] as $tab => $label):
        $grouped = $groups[$tab] ?? [];
        $menuType = $tab === 'food' ? 'food' : 'drink';
        ?>
        <div class="mm-rs-group" data-rs-group="<?= $tab ?>">
            <h3 class="mm-rs-group-title"><?= $label ?></h3>
            <?php if (!$grouped): ?>
                <p class="mm-sub mm-rs-none">No <?= $tab === 'food' ? 'food' : 'drink' ?> items yet.</p>
            <?php endif; ?>
            <?php foreach ($grouped as $category => $items): ?>
                <div class="category-section mm-rs-section" data-cat="<?= htmlspecialchars((string)$category, ENT_QUOTES) ?>">
                    <h4 class="category-header">
                        <span><?= htmlspecialchars((string)$category) ?> <span class="cat-count">(<?= count($items) ?>)</span></span>
                    </h4>
                    <div class="table-responsive">
                        <table class="menu-table mm-rs-table">
                            <thead>
                                <tr>
                                    <th>Item</th>
                                    <th>Category</th>
                                    <th>Price (<?= htmlspecialchars($currencySymbol) ?>)</th>
                                    <th>Available <i class="help" data-tip="Whether the item can be ordered at all (till, room service and the guest menu). Change it on the Food or Drinks tab.">?</i></th>
                                    <th>On room service <i class="help" data-tip="Shows the item on the room service menu (website and till). Saves as soon as you switch it. Items that are unavailable stay hidden until they are available again.">?</i></th>
                                    <th><span class="mm-sr">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $item):
                                    $data = $mmItemData($tab, $item);
                                    $on = $data['show_rs'] === 1;
                                    $avail = $data['avail'] === 1;
                                    $hasStock = $data['pos_id'] && !empty($recipeBy[$data['pos_id'] . '|' . $data['slug']]);
                                    $search = mb_strtolower($item['item_name'] . ' ' . $item['category'] . ' ' . $data['barcode']);
                                    ?>
                                    <tr id="rs-<?= $menuType ?>-row-<?= (int)$item['id'] ?>" class="mm-rs-row" data-type="<?= $tab ?>" data-id="<?= (int)$item['id'] ?>"
                                        data-cat="<?= htmlspecialchars((string)$item['category'], ENT_QUOTES) ?>" data-search="<?= htmlspecialchars($search, ENT_QUOTES) ?>"
                                        data-rs="<?= $on ? 1 : 0 ?>" data-avail="<?= $avail ? 1 : 0 ?>" data-stock="<?= $hasStock ? 1 : 0 ?>" data-item="<?= $mmJsonAttr($data) ?>">
                                        <td class="mm-c-name" data-label="Item"><strong class="mm-item-name"><?= htmlspecialchars((string)$item['item_name']) ?></strong></td>
                                        <td class="mm-rs-cat" data-label="Category"><?= htmlspecialchars((string)$item['category']) ?></td>
                                        <td class="mm-c-price" data-label="Price"><?= (float)$item['price'] > 0 ? number_format((float)$item['price'], 2) : '<span class="mm-tag">Free</span>' ?></td>
                                        <td class="mm-rs-avail" data-label="Available"><span class="mm-tag<?= $avail ? '' : ' mm-tag-off' ?>"><?= $avail ? 'Available' : 'Unavailable' ?></span></td>
                                        <td class="mm-rs-sw" data-label="On room service">
                                            <button type="button" role="switch" class="mm-switch" aria-checked="<?= $on ? 'true' : 'false' ?>"
                                                aria-label="On room service: <?= htmlspecialchars((string)$item['item_name'], ENT_QUOTES) ?>" onclick="mmRsToggle(this)">
                                                <span class="mm-switch-track" aria-hidden="true"></span><span class="mm-switch-txt"><?= $on ? 'On' : 'Off' ?></span>
                                            </button>
                                        </td>
                                        <td class="actions-cell">
                                            <div class="action-buttons">
                                                <button type="button" class="btn-action btn-edit" onclick="mmOpenEdit(this)">Edit</button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach;
};
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrf_token, ENT_QUOTES) ?>">
    <script>
        (function() {
            var _t = '<?= htmlspecialchars($csrf_token, ENT_QUOTES) ?>';
            var _f = window.fetch;
            window.fetch = function(u, o) {
                if (o && o.body instanceof FormData && !o.body.has('csrf_token')) o.body.append('csrf_token', _t);
                return _f.apply(this, arguments);
            };
        })();
    </script>
    <title>Menu Management - Admin Panel</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,500;0,600;1,300;1,400;1,500&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-styles.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-styles.css'); ?>">
    <link rel="stylesheet" href="css/admin-components.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-components.css'); ?>">
    <link rel="stylesheet" href="css/sheet-grid.css?v=<?php echo @filemtime(__DIR__ . '/css/sheet-grid.css'); ?>">
    <link rel="stylesheet" href="css/menu-management.css?v=<?php echo @filemtime(__DIR__ . '/css/menu-management.css'); ?>">
    <link rel="stylesheet" href="css/facebook-settings.css?v=<?php echo @filemtime(__DIR__ . '/css/facebook-settings.css'); ?>">
</head>

<body>
    <?php require_once 'includes/admin-header.php'; ?>

    <div class="content mm-restaurant">
        <div class="page-header">
            <h2 class="page-title">Menu Management</h2>
            <button type="button" class="btn-add" onclick="mmOpenAdd(mmActiveTab())">Add item</button>
        </div>

        <?php if ($message): ?>
            <?php showAlert($message, 'success'); ?>
        <?php endif; ?>

        <?php if ($error): ?>
            <?php showAlert($error, 'error'); ?>
        <?php endif; ?>

        <?php if ($fb_menu_posting_on): ?>
            <!-- Share Full Menu on Facebook banner -->
            <div class="rh-share-bar">
                <i class="fab fa-facebook-f rh-share-bar__icon" aria-hidden="true"></i>
                <div class="rh-share-bar__text">
                    <div class="rh-share-bar__title">Share our restaurant menu on Facebook</div>
                    <div class="rh-share-bar__sub">Post a promotional update featuring your food &amp; drink highlights to your Facebook Page.</div>
                </div>
                <button type="button" class="rh-share-bar__btn btn-facebook"
                    onclick="openFbMenuShareAllModal()"<?php echo facebookShareButtonAttrs('Share the full menu on Facebook'); ?>>
                    <i class="fab fa-facebook-f"></i> Share Full Menu
                </button>
            </div>
        <?php endif; ?>

        <!-- Find an item: filters both tabs as you type -->
        <div class="mm-toolbar" id="mmToolbar">
            <div class="mm-search">
                <label for="mmSearch" class="mm-sr">Search menu items</label>
                <input type="search" id="mmSearch" placeholder="Search by item name, category or barcode" autocomplete="off" aria-controls="mmResults">
                <button type="button" class="mm-search-clear" id="mmSearchClear" onclick="mmClearFilters()" aria-label="Clear search" hidden>&times;</button>
            </div>
            <select id="mmCatFilter" aria-label="Filter by category">
                <option value="">All categories</option>
                <?php foreach ($filterCats as $c => $n): ?>
                    <option value="<?= htmlspecialchars((string)$c, ENT_QUOTES) ?>"><?= htmlspecialchars((string)$c) ?> (<?= (int)$n ?>)</option>
                <?php endforeach; ?>
            </select>
            <select id="mmShowFilter" aria-label="Filter by status">
                <option value="">All items</option>
                <option value="avail">Available only</option>
                <option value="unavail">Unavailable only</option>
                <option value="rs">Room service items</option>
                <option value="nostock">Not linked to stock</option>
            </select>
            <span class="mm-count" id="mmCount" aria-live="polite"></span>
        </div>

        <!-- Menu Type Tabs -->
        <div class="menu-type-tabs" role="tablist">
            <button type="button" role="tab" id="mmTabFood" class="menu-type-tab <?php echo $current_tab === 'food' ? 'active' : ''; ?>" onclick="switchTab('food')">
                Food <span class="mm-tab-n" data-tab-count="food"><?= count($food_items) ?></span>
            </button>
            <button type="button" role="tab" id="mmTabDrinks" class="menu-type-tab <?php echo $current_tab === 'drinks' ? 'active' : ''; ?>" onclick="switchTab('drinks')">
                Drinks <span class="mm-tab-n" data-tab-count="drinks"><?= count($drink_items) ?></span>
            </button>
            <button type="button" role="tab" id="mmTabRs" class="menu-type-tab <?php echo $current_tab === 'room-service' ? 'active' : ''; ?>" onclick="switchTab('room-service')">
                Room service <span class="mm-tab-n" id="mmRsCount" title="Items on room service now (food and drinks)"><?= (int)$rsCount ?></span>
            </button>
        </div>

        <?php /* Sheet view (SHEET_VIEW_PLAN S3): the "Grid view / List view" switch of the Food and Drinks tabs, filled by the
           script below (RhSheetGrid.viewSwitch, hidden below 768px and on Room service). Empty when the grid script fails. */ ?>
        <div class="mm-viewbar" id="mmViewBar" hidden></div>

        <!-- Ticked items: Move selected to category (anyone who can edit items here; Drinks tab, and Food for administrators
             with Clear Stock Data) and Delete selected / Delete all (administrators with Clear Stock Data only). Never on Room service. -->
        <div class="mm-bulk" id="mmBulk"<?= $current_tab === 'room-service' || ($current_tab === 'food' && !$canBulkDelete) ? ' hidden' : '' ?>>
            <label class="mm-checkbox-line mm-bulk-all"><input type="checkbox" id="mmSelAll"> <span>Select all shown</span></label>
            <span class="mm-bulk-n" id="mmBulkN" aria-live="polite">0 selected</span>
            <i class="help" data-tip="Ticked items on this tab that your search, filters and category buttons show. Hidden items are never moved or deleted.<?= $canBulkDelete ? ' Delete: an item that has been sold is hidden instead of deleted, so past orders stay readable; an item on an open order is left alone.' : '' ?>">?</i>
            <span class="mm-move" id="mmMove">
                <label for="mmMoveCat" class="mm-move-lbl">Move selected to</label>
                <select id="mmMoveCat" aria-label="Category to move the ticked items to"></select>
                <input type="text" id="mmMoveNew" maxlength="100" placeholder="New category name" aria-label="New category name" hidden>
                <button type="button" class="mm-btn mm-btn-sm" id="mmMoveBtn" onclick="mmBulkMove()" disabled>Move</button>
                <i class="help" data-tip="Moves the ticked items to that category on the website menu and the till; what they use from stock moves with them. An item whose name is already in that category is skipped and named in the message. An item on an open order stays where it is.">?</i>
            </span>
            <?php if ($canBulkDelete): ?>
                <span class="mm-bulk-actions">
                    <button type="button" class="btn-action btn-delete" id="mmBulkDel" onclick="mmBulkDelete()" disabled>Delete selected</button>
                    <button type="button" class="btn-action btn-delete" id="mmDelAll" onclick="mmDeleteAll()">Delete all menu items</button>
                </span>
            <?php endif; ?>
        </div>

        <div id="mmCats" hidden data-food="<?= htmlspecialchars(json_encode($food_categories), ENT_QUOTES, 'UTF-8') ?>" data-drinks="<?= htmlspecialchars(json_encode($drink_categories), ENT_QUOTES, 'UTF-8') ?>"></div>

        <div id="mmResults">
            <div class="mm-nomatch" id="mmNoMatch" hidden>
                <p id="mmNoMatchText">No items match.</p>
                <p><button type="button" class="mm-btn mm-btn-sm" id="mmNoMatchSwitch" hidden></button>
                    <button type="button" class="mm-btn mm-btn-sm" onclick="mmClearFilters()">Clear search and filters</button></p>
            </div>

            <!-- Food Menu Tab Content -->
            <div class="tab-content <?php echo $current_tab === 'food' ? 'active' : ''; ?>" id="food-tab">
                <?php $mmRenderTab('food', $grouped_food); ?>
            </div>

            <!-- Drinks Menu Tab Content -->
            <div class="tab-content <?php echo $current_tab === 'drinks' ? 'active' : ''; ?>" id="drinks-tab">
                <?php if (($user['role'] ?? '') === 'admin' || !function_exists('rh_module_key_enabled') || rh_module_key_enabled('stock')): /* Add from stock (owner 2026-11-22): admin/stock-to-menu.php, Menu permission like this page */ ?>
                    <div class="mm-from-stock" style="display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;margin:0 0 14px;">
                        <a class="mm-btn mm-btn-sm" href="stock-to-menu.php" style="display:inline-flex;align-items:center;gap:6px;min-height:44px;text-decoration:none;"><i class="fas fa-boxes-stacked"></i> Add from stock</a>
                        <span style="font-size:.86rem;color:var(--au-muted,#5f6b7a);">Put drinks from your stock items on this menu: tick the item, type its price.</span>
                        <i class="help" data-tip="Opens the stock items that are not on the drinks menu yet. For each one you choose what one sale is (a bottle, a shot, a glass), type the price with VAT and pick the category. It goes on this menu and the till with its stock link, so each sale takes it off stock.">?</i>
                    </div>
                <?php endif; ?>
                <?php $mmRenderTab('drinks', $grouped_drinks); ?>
            </div>

            <!-- Room service Tab Content -->
            <div class="tab-content <?php echo $current_tab === 'room-service' ? 'active' : ''; ?>" id="room-service-tab">
                <?php $mmRenderRs(['food' => $grouped_food, 'drinks' => $grouped_drinks]); ?>
            </div>
        </div>

        <?php /* Sheet view grids (SHEET_VIEW_PLAN S3). Outside #mmResults' tabs on purpose: mmRefresh() replaces those, the grids stay. */ ?>
        <div class="mm-grid-host" id="mmGridFood" data-grid-tab="food" hidden></div>
        <div class="mm-grid-host" id="mmGridDrinks" data-grid-tab="drinks" hidden></div>

    <!-- Add / edit one menu item (details, where it shows, what it uses from stock) -->
    <div class="mm-modal" id="mmItemModal" role="dialog" aria-modal="true" aria-labelledby="mmItemTitle">
        <div class="mm-modal-card">
            <div class="mm-modal-head">
                <h3 id="mmItemTitle">Add menu item</h3>
                <button type="button" class="mm-modal-close" onclick="mmCloseItem()" aria-label="Close">&times;</button>
            </div>
            <form method="POST" id="mmItemForm" novalidate>
                <div class="mm-modal-body">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES) ?>">
                    <input type="hidden" name="action" id="mmAction" value="add">
                    <input type="hidden" name="id" id="mmId" value="">
                    <input type="hidden" name="_row_hash" id="mmRowHash" value="">
                    <input type="hidden" name="menu_type" id="mmType" value="food">

                    <div class="mm-field">
                        <label for="mmName">Item name <span class="mm-req">*</span></label>
                        <input type="text" name="name" id="mmName" maxlength="200" required autocomplete="off">
                    </div>
                    <div class="mm-field-row">
                        <div class="mm-field">
                            <label for="mmCategory">Category <span class="mm-req">*</span></label>
                            <select name="category" id="mmCategory" required></select>
                            <input type="text" name="new_category" id="mmNewCategory" maxlength="100" placeholder="New category name" hidden>
                        </div>
                        <div class="mm-field">
                            <label for="mmPrice">Price (<?= htmlspecialchars($currencySymbol) ?>) <span class="mm-req">*</span></label>
                            <input type="number" name="price" id="mmPrice" step="0.01" min="0" inputmode="decimal" required>
                            <label class="mm-checkbox-line mm-free"><input type="checkbox" name="free_item" id="mmFree" value="1"> <span>This item is free</span></label>
                        </div>
                    </div>
                    <div class="mm-field">
                        <label for="mmStation">Prepared at</label>
                        <select name="station" id="mmStation">
                            <option value="kitchen">Kitchen</option>
                            <option value="bar">Bar</option>
                            <option value="coffee_bar">Coffee bar</option>
                        </select>
                    </div>
                    <fieldset class="mm-field mm-where">
                        <legend>Where it shows</legend>
                        <label class="mm-checkbox-line"><input type="checkbox" name="is_available" id="mmAvail" value="1" checked> <span>Available (untick to hide it everywhere)</span></label>
                        <label class="mm-checkbox-line"><input type="checkbox" name="show_pos" id="mmShowPos" value="1" checked> <span>On the till (POS)</span></label>
                        <label class="mm-checkbox-line"><input type="checkbox" name="show_room_service" id="mmShowRs" value="1" checked> <span>In room service</span></label>
                    </fieldset>
                    <div class="mm-field">
                        <label for="mmDesc">Description <span class="mm-opt">(optional)</span></label>
                        <textarea name="description" id="mmDesc" rows="2" maxlength="2000"></textarea>
                    </div>
                    <div class="mm-field-row">
                        <div class="mm-field" id="mmTagsWrap" hidden>
                            <label for="mmTags">Tags <span class="mm-opt">(optional, comma separated)</span></label>
                            <input type="text" name="tags" id="mmTags" maxlength="255" placeholder="e.g. Hot, Cold, Premium">
                        </div>
                        <div class="mm-field">
                            <label for="mmBarcode">Barcode <span class="mm-opt">(optional)</span></label>
                            <input type="text" name="barcode" id="mmBarcode" maxlength="100" autocomplete="off" placeholder="Scan or type">
                        </div>
                    </div>

                    <!-- What one sale uses from stock -->
                    <section class="mm-stock" id="mmStock" aria-labelledby="mmStockTitle">
                        <h4 id="mmStockTitle">What it uses from stock</h4>
                        <p class="mm-hint">Each time one is sold, this much comes off stock. Example: one sausage from a packet of 6. Find the packet, choose "pieces" and type 1. For kg or litres, type grams or ml (like 250). Leave this empty if the item does not use stock.</p>
                        <div id="mmStockLines"></div>
                        <div class="mm-picker">
                            <div class="mm-pk-row">
                                <label class="mm-pk-f"><span>Category</span>
                                    <select id="mmIngCat" aria-label="Stock category"><option value="">All categories</option></select></label>
                                <label class="mm-pk-f"><span>Search <span class="mm-pk-hint">(the match shows in Stock item below)</span></span>
                                    <input type="search" id="mmIngSearch" placeholder="Type part of a name" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="mmIngLive" aria-autocomplete="list" aria-label="Search stock items"></label>
                            </div>
                            <ul class="mm-live" id="mmIngLive" role="listbox" aria-label="Matching stock items" hidden></ul>
                            <label class="mm-pk-f"><span>Stock item <span class="mm-pk-hint">(chosen from Search, or pick here)</span></span>
                                <select id="mmIngPick" aria-label="Stock item"><option value="">Choose a stock item</option></select></label>
                            <p class="mm-hint mm-pk-none" id="mmIngNone" role="status" hidden>No stock items match</p>
                            <p class="mm-unitline" id="mmIngUnitLine" aria-live="polite" hidden></p>
                        </div>
                        <div class="mm-stock-add">
                            <input type="number" id="mmIngQty" step="any" min="0" inputmode="decimal" placeholder="How many" aria-label="How much one sale uses">
                            <select id="mmIngUnit" aria-label="Unit"></select>
                            <button type="button" class="mm-btn" id="mmIngAdd" onclick="mmStockAdd()">Add</button>
                        </div>
                        <div class="mm-qtytools" id="mmIngTools" hidden>
                            <span class="mm-quick" role="group" aria-label="Quick amounts">
                                <button type="button" class="mm-btn mm-btn-sm" data-q="1" aria-label="Use 1">1</button>
                                <button type="button" class="mm-btn mm-btn-sm" data-q="2" aria-label="Use 2">2</button>
                                <button type="button" class="mm-btn mm-btn-sm" data-q="3" aria-label="Use 3">3</button>
                                <button type="button" class="mm-btn mm-btn-sm" data-q="0.25" aria-label="Use one quarter">&frac14;</button>
                                <button type="button" class="mm-btn mm-btn-sm" data-q="0.5" aria-label="Use one half">&frac12;</button>
                                <button type="button" class="mm-btn mm-btn-sm" data-q="0.75" aria-label="Use three quarters">&frac34;</button>
                            </span>
                            <span class="mm-per" id="mmIngPerWrap" hidden></span>
                        </div>
                        <p class="mm-preview" id="mmIngPreview" aria-live="polite"></p>
                        <p class="mm-hint"><button type="button" class="mm-linkbtn" onclick="openIngredientModal()">Not in the list? Add a new stock item</button></p>
                        <div class="mm-stock-totals" id="mmStockTotals" hidden>
                            <span>Stock cost for one sale: <strong id="mmCostTotal">-</strong></span>
                            <span id="mmCostPct"></span>
                        </div>
                        <?php /* One sale's stock cost is above the price (owner 2026-11-17). Filled by mmStockTotals(). */ ?>
                        <p class="mm-cost-warn" id="mmCostWarn" role="status" hidden>
                            <span id="mmCostWarnText"></span>
                            <?php if (hasPermission((int)$user['id'], 'stock_management')): ?>
                                <a id="mmCostWarnLink" class="mm-cost-warn-link" href="stock-cost-fix.php" target="_blank" rel="noopener">Fix crate prices</a>
                            <?php endif; ?>
                        </p>
                    </section>
                </div>
                <div class="mm-modal-foot">
                    <button type="button" class="mm-btn" onclick="mmCloseItem()">Cancel</button>
                    <button type="submit" id="mmSaveBtn" class="mm-btn mm-btn-primary">Save item</button>
                </div>
            </form>
        </div>
    </div>

    <!-- New Ingredient Modal -->
    <div class="mm-modal" id="ingredientModal">
        <div class="mm-modal-card sm">
            <div class="mm-modal-head">
                <h3>Add a new stock item</h3>
                <button type="button" class="mm-modal-close" onclick="closeIngredientModal()" aria-label="Close">&times;</button>
            </div>
            <div class="mm-modal-body">
                <div class="mm-field">
                    <label for="ig-name">Name <span class="mm-req">*</span></label>
                    <input type="text" id="ig-name" required>
                </div>
                <div class="mm-field-row">
                    <div class="mm-field">
                        <label for="ig-category">Category</label>
                        <input type="text" id="ig-category" placeholder="for example Meat or Dairy" value="General">
                    </div>
                    <div class="mm-field">
                        <label for="ig-unit">Counted in <span class="mm-req">*</span></label>
                        <select id="ig-unit">
                            <option value="each">each (piece)</option>
                            <option value="g">g (gram)</option>
                            <option value="kg">kg (kilogram)</option>
                            <option value="ml">ml (millilitre)</option>
                            <option value="L">L (litre)</option>
                        </select>
                    </div>
                </div>
                <div class="mm-field-row">
                    <div class="mm-field">
                        <label for="ig-cost">Cost of 1 unit</label>
                        <input type="number" id="ig-cost" step="0.01" value="0">
                    </div>
                    <div class="mm-field">
                        <label for="ig-yield">Usable part (%)</label>
                        <input type="number" id="ig-yield" min="1" max="100" value="100">
                    </div>
                </div>
                <p class="mm-hint">Usable part: 100 means none is wasted. Pack sizes and pieces in a packet are set in Stock.</p>
            </div>
            <div class="mm-modal-foot">
                <button type="button" class="mm-btn" onclick="closeIngredientModal()">Cancel</button>
                <button type="button" class="mm-btn mm-btn-primary" onclick="saveNewIngredient()">Add stock item</button>
            </div>
        </div>
    </div>

    </div><!-- /.mm-restaurant -->

    <script src="js/admin-form-guard.js?v=<?php echo @filemtime(__DIR__ . '/js/admin-form-guard.js'); ?>"></script>
    <script src="js/stock-drink-measures.js?v=<?php echo @filemtime(__DIR__ . '/js/stock-drink-measures.js'); ?>"></script>
    <?php /* Sheet view (SHEET_VIEW_PLAN S3): the shared grid engine, the "check your changes" list and the "also open" box. */ ?>
    <script src="js/sheet-grid.js?v=<?php echo @filemtime(__DIR__ . '/js/sheet-grid.js'); ?>"></script>
    <script src="js/sheet-review.js?v=<?php echo @filemtime(__DIR__ . '/js/sheet-review.js'); ?>"></script>
    <script src="js/edit-presence.js?v=<?php echo @filemtime(__DIR__ . '/js/edit-presence.js'); ?>"></script>
    <script>
        /* ============================================================
           Menu Management page script. Top-level functions are used by the inline
           onclick handlers above (the admin SPA re-exports them after in-place navigation).
           ============================================================ */
        const MM_CURRENCY = <?= json_encode($currencySymbol) ?>;
        const MM_TOL = <?= json_encode((float)BALANCE_TOLERANCE) ?>; // money tolerance, the same one rh_menu_cost_over_price() uses
        const MM_CSRF = <?= json_encode($csrf_token) ?>;
        const MM_RECIPE_API = 'api/menu-recipe.php';
        // View-only people (or a view-only trial) get the grey read-only grid; the server refuses grid_save for them anyway.
        const MM_VIEW_ONLY = <?= json_encode(function_exists('rh_view_only_reason') && rh_view_only_reason() !== '') ?>;
        const MM_CATS = {
            food: [],
            drinks: []
        };

        function mmReadCats(root) {
            const el = (root || document).getElementById('mmCats');
            if (!el) return;
            try {
                MM_CATS.food = JSON.parse(el.getAttribute('data-food') || '[]');
                MM_CATS.drinks = JSON.parse(el.getAttribute('data-drinks') || '[]');
            } catch (e) {}
        }
        const MM_FILTER = {
            q: '',
            cat: '',
            show: ''
        };
        const MM_STATE = {
            tab: <?= json_encode($current_tab) ?>,
            ing: null, // stock items (loaded once, when a form is first opened)
            lines: [], // stock link lines being edited
            changed: false, // stock section touched (only then is it sent on save)
            ready: false, // existing stock link loaded, so saving it is safe
            editing: null, // the row being edited, or null when adding
            busy: false,
            rsFilter: 'on', // Room service tab: 'on' | 'off' | 'all'
            drinkCat: '' // Drinks tab category button ('' = all)
        };

        function mmEl(id) {
            return document.getElementById(id);
        }

        function mmFmtMoney(n) {
            const v = Number(n) || 0;
            return MM_CURRENCY + ' ' + v.toLocaleString('en-US', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });
        }

        function mmFmtQty(n, max) {
            max = max === undefined ? 4 : max;
            let s = Number(n).toFixed(max);
            if (s.indexOf('.') !== -1) s = s.replace(/0+$/, '').replace(/\.$/, '');
            return s === '' || s === '-0' ? '0' : s;
        }

        function mmActiveTab() {
            return MM_STATE.tab;
        }

        /* ---------- Tabs ---------- */
        function switchTab(tab) {
            MM_STATE.tab = (tab === 'drinks' || tab === 'room-service') ? tab : 'food';
            const url = new URL(window.location);
            url.searchParams.set('tab', MM_STATE.tab);
            window.history.replaceState({}, '', url);
            mmEl('mmTabFood').classList.toggle('active', MM_STATE.tab === 'food');
            mmEl('mmTabDrinks').classList.toggle('active', MM_STATE.tab === 'drinks');
            mmEl('mmTabRs').classList.toggle('active', MM_STATE.tab === 'room-service');
            mmEl('food-tab').classList.toggle('active', MM_STATE.tab === 'food');
            mmEl('drinks-tab').classList.toggle('active', MM_STATE.tab === 'drinks');
            mmEl('room-service-tab').classList.toggle('active', MM_STATE.tab === 'room-service');
            mmMoveFill();
            mmApplyFilters(false);
            mmGridApply(); // the sheet view follows the tab (Room service never has one)
        }

        /* ---------- Drinks tab: category buttons (show one category's section; a view, not a filter) ---------- */
        function mmShowDrinkCat(cat, scroll) {
            const tab = mmEl('drinks-tab');
            let found = cat === '';
            tab.querySelectorAll('.category-section').forEach(function(sec) {
                if (sec.dataset.cat === cat) found = true;
            });
            MM_STATE.drinkCat = found ? cat : '';
            let target = null;
            tab.querySelectorAll('.category-section').forEach(function(sec) {
                const hide = MM_STATE.drinkCat !== '' && sec.dataset.cat !== MM_STATE.drinkCat;
                sec.classList.toggle('mm-cathide', hide);
                if (!hide && MM_STATE.drinkCat !== '') target = sec;
            });
            tab.querySelectorAll('.mm-catbtn').forEach(function(b) {
                const on = b.dataset.catbtn === MM_STATE.drinkCat;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            mmBulkSync();
            if (scroll !== false) mmScrollTo(target || tab.querySelector('.mm-catbar'));
        }

        function mmScrollTo(el) {
            if (!el) return;
            const tb = mmEl('mmToolbar').getBoundingClientRect();
            const r = el.getBoundingClientRect();
            window.scrollTo({
                top: Math.max(0, window.pageYOffset + r.top - Math.max(tb.height + 80, 120)),
                behavior: 'smooth'
            });
        }

        /* ---------- Room service tab ---------- */
        function mmRsFilter(f) {
            MM_STATE.rsFilter = (f === 'off' || f === 'all') ? f : 'on';
            document.querySelectorAll('#room-service-tab .mm-rsf').forEach(function(b) {
                const on = b.dataset.rsf === MM_STATE.rsFilter;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            mmApplyFilters(false);
        }

        function mmRsRowOk(tr) {
            if (MM_STATE.rsFilter === 'on') return tr.dataset.rs === '1';
            if (MM_STATE.rsFilter === 'off') return tr.dataset.rs !== '1';
            return true;
        }

        /* Sections, groups, the empty note and the badge of the Room service tab (rows already marked by mmApplyFilters). */
        function mmRsApply(filtering) {
            const root = mmEl('room-service-tab');
            if (!root) return;
            let shown = 0;
            root.querySelectorAll('.mm-rs-section').forEach(function(sec) {
                const rows = sec.querySelectorAll('.mm-rs-row');
                let n = 0;
                rows.forEach(function(r) {
                    if (!r.classList.contains('mm-hide')) n++;
                });
                shown += n;
                sec.classList.toggle('mm-hide', n === 0);
                const c = sec.querySelector('.cat-count');
                if (c) c.textContent = n === rows.length ? '(' + rows.length + ')' : '(' + n + ' of ' + rows.length + ')';
            });
            root.querySelectorAll('.mm-rs-group').forEach(function(g) {
                g.classList.toggle('mm-hide', !!g.querySelector('.mm-rs-row') && !g.querySelector('.mm-rs-section:not(.mm-hide)'));
            });
            const empty = mmEl('mmRsEmpty');
            if (empty) {
                empty.hidden = shown > 0 || root.querySelectorAll('.mm-rs-row').length === 0;
                mmEl('mmRsEmptyText').textContent = filtering ? 'No items here match your search and filters.' :
                    (MM_STATE.rsFilter === 'on' ? 'Nothing is on room service yet. Choose "Not on room service" to switch items on.' : 'Every item is on room service.');
            }
            let on = 0;
            root.querySelectorAll('.mm-rs-row').forEach(function(r) {
                if (r.dataset.rs === '1') on++;
            });
            const badge = mmEl('mmRsCount');
            if (badge) badge.textContent = String(on);
        }

        async function mmRsToggle(btn) {
            const tr = btn.closest('.mm-rs-row');
            if (!tr || btn.disabled) return;
            const want = tr.dataset.rs === '1' ? 0 : 1;
            btn.disabled = true;
            try {
                const res = await mmPost({
                    action: 'toggle_room_service',
                    id: tr.dataset.id,
                    menu_type: tr.dataset.type,
                    value: want,
                    _row_hash: mmRowHashOf(tr)
                });
                if (!res.success) {
                    Alert.show(mmTxt(res.message || 'Could not change room service.'), 'error');
                    return;
                }
                mmRsMark(tr.dataset.type, tr.dataset.id, Number(res.show_room_service) === 1 ? 1 : 0, res.row_hash || '');
                Alert.show(mmTxt(res.message || 'Saved.'), 'success');
                mmApplyFilters(false);
            } catch (e) {
                Alert.show('Could not change room service. Please try again.', 'error');
            } finally {
                btn.disabled = false;
            }
        }

        /* The stale-edit hash a row's Edit form data carries ('' when there is none). */
        function mmRowHashOf(tr) {
            try {
                return (tr && JSON.parse(tr.dataset.item).row_hash) || '';
            } catch (e) {
                return '';
            }
        }

        /* After a switch: the Room service row, the Food / Drinks row (tag, data-rs, Edit form data) and the badge. No reload.
           hash: the row's new stale-edit hash from the reply; '' (someone else changed the item meanwhile) keeps the old one,
           so the next Save is refused and asks for a reload. */
        function mmRsMark(type, id, on, hash) {
            const kind = type === 'drinks' ? 'drink' : 'food';
            const setItem = function(tr) {
                try {
                    const it = JSON.parse(tr.dataset.item);
                    it.show_rs = on;
                    if (hash) it.row_hash = hash;
                    tr.dataset.item = JSON.stringify(it);
                } catch (e) {}
            };
            const rs = mmEl('rs-' + kind + '-row-' + id);
            if (rs) {
                rs.dataset.rs = String(on);
                setItem(rs);
                const sw = rs.querySelector('.mm-switch');
                sw.setAttribute('aria-checked', on ? 'true' : 'false');
                sw.querySelector('.mm-switch-txt').textContent = on ? 'On' : 'Off';
            }
            const row = mmEl(kind + '-row-' + id);
            if (row) {
                row.dataset.rs = String(on);
                setItem(row);
                const tag = row.querySelector('.mm-tag-rs');
                if (tag) tag.hidden = !on;
                const web = row.querySelector('.mm-tag-web');
                if (web) web.hidden = !(!on && web.dataset.pos === '0');
            }
        }

        /* ---------- Search and filters ---------- */
        function mmRowMatches(tr, tokens) {
            const hay = tr.dataset.search || '';
            for (let i = 0; i < tokens.length; i++) {
                if (hay.indexOf(tokens[i]) === -1) return false;
            }
            if (MM_FILTER.cat && tr.dataset.cat !== MM_FILTER.cat) return false;
            switch (MM_FILTER.show) {
                case 'avail':
                    return tr.dataset.avail === '1';
                case 'unavail':
                    return tr.dataset.avail === '0';
                case 'rs':
                    return tr.dataset.rs === '1';
                case 'nostock':
                    return tr.dataset.stock === '0';
            }
            return true;
        }

        function mmApplyFilters(scroll) {
            const tokens = MM_FILTER.q.toLowerCase().split(/\s+/).filter(Boolean);
            const filtering = tokens.length > 0 || MM_FILTER.cat !== '' || MM_FILTER.show !== '';
            const shown = {
                food: 0,
                drinks: 0
            };
            const total = {
                food: 0,
                drinks: 0
            };
            document.querySelectorAll('#mmResults .mm-row').forEach(function(tr) {
                const tab = tr.dataset.tab;
                total[tab]++;
                const ok = mmRowMatches(tr, tokens);
                tr.classList.toggle('mm-hide', !ok);
                if (ok) shown[tab]++;
            });
            // Room service rows: the same search, category and status filters, plus the tab's own on / off / all choice.
            document.querySelectorAll('#mmResults .mm-rs-row').forEach(function(tr) {
                tr.classList.toggle('mm-hide', !(mmRowMatches(tr, tokens) && mmRsRowOk(tr)));
            });
            mmRsApply(filtering);
            document.querySelectorAll('#mmResults .category-section:not(.mm-rs-section)').forEach(function(sec) {
                const rows = sec.querySelectorAll('.mm-row');
                let n = 0;
                rows.forEach(function(r) {
                    if (!r.classList.contains('mm-hide')) n++;
                });
                sec.classList.toggle('mm-hide', n === 0);
                const c = sec.querySelector('.cat-count');
                if (c) c.textContent = filtering ? '(' + n + ' of ' + rows.length + ')' : '(' + rows.length + ')';
            });
            document.querySelectorAll('[data-tab-count]').forEach(function(b) {
                const t = b.getAttribute('data-tab-count');
                b.textContent = filtering ? shown[t] + ' of ' + total[t] : String(total[t]);
            });
            mmEl('mmResults').classList.toggle('mm-filtering', filtering);
            mmEl('mmSearchClear').hidden = !(MM_FILTER.q !== '');

            const cur = MM_STATE.tab;
            const other = cur === 'food' ? 'drinks' : 'food';
            const box = mmEl('mmNoMatch');
            const sw = mmEl('mmNoMatchSwitch');
            const noMatch = cur !== 'room-service' && filtering && total[cur] > 0 && shown[cur] === 0;
            box.hidden = !noMatch;
            if (noMatch) {
                const label = MM_FILTER.q ? ' "' + MM_FILTER.q + '"' : '';
                mmEl('mmNoMatchText').textContent = 'No ' + (cur === 'food' ? 'food' : 'drink') + ' items match' + label + '.';
                if (shown[other] > 0) {
                    sw.hidden = false;
                    sw.textContent = 'Show ' + shown[other] + ' matching ' + (other === 'food' ? 'food' : 'drink') + ' item' + (shown[other] === 1 ? '' : 's');
                    sw.onclick = function() {
                        switchTab(other);
                    };
                } else {
                    sw.hidden = true;
                }
            }
            const all = total.food + total.drinks;
            const hits = shown.food + shown.drinks;
            mmEl('mmCount').textContent = filtering ? hits + ' of ' + all + (all === 1 ? ' item' : ' items') : all + (all === 1 ? ' item' : ' items');
            mmBulkSync();

            if (scroll) {
                // Results must land in view: bring the first match (or the no-match note) up under the toolbar.
                const target = noMatch ? box : document.querySelector('#mmResults .tab-content.active .mm-row:not(.mm-hide), #mmResults .tab-content.active .mm-rs-row:not(.mm-hide)');
                if (target) {
                    const r = target.getBoundingClientRect();
                    if (r.top < 60 || r.top > window.innerHeight * 0.75) {
                        const tb = mmEl('mmToolbar').getBoundingClientRect();
                        window.scrollTo({
                            top: Math.max(0, window.pageYOffset + r.top - Math.max(tb.height + 80, 120)),
                            behavior: 'smooth'
                        });
                    }
                }
            }
        }

        function mmClearFilters() {
            MM_FILTER.q = '';
            MM_FILTER.cat = '';
            MM_FILTER.show = '';
            mmEl('mmSearch').value = '';
            mmEl('mmCatFilter').value = '';
            mmEl('mmShowFilter').value = '';
            mmApplyFilters(true);
            mmEl('mmSearch').focus();
        }

        function mmInitFilters() {
            let timer = null;
            const s = mmEl('mmSearch');
            s.addEventListener('input', function() {
                MM_FILTER.q = s.value.trim();
                mmApplyFilters(false); // instant
                clearTimeout(timer);
                timer = setTimeout(function() {
                    mmApplyFilters(true);
                }, 250);
            });
            s.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    mmClearFilters();
                }
            });
            mmEl('mmCatFilter').addEventListener('change', function() {
                MM_FILTER.cat = this.value;
                mmApplyFilters(true);
            });
            mmEl('mmShowFilter').addEventListener('change', function() {
                MM_FILTER.show = this.value;
                mmApplyFilters(true);
            });
            const params = new URLSearchParams(window.location.search);
            if (params.get('jump') === 'room-service') {
                MM_FILTER.show = 'rs';
                mmEl('mmShowFilter').value = 'rs';
            }
            if (params.get('q')) {
                MM_FILTER.q = params.get('q');
                s.value = MM_FILTER.q;
            }
            mmApplyFilters(false);
        }

        /* ---------- Add / edit form ---------- */
        function mmFillCategories(tab, selected) {
            const sel = mmEl('mmCategory');
            sel.innerHTML = '';
            const first = document.createElement('option');
            first.value = '';
            first.textContent = 'Select category';
            sel.appendChild(first);
            const list = (MM_CATS[tab] || []).slice();
            if (selected && list.indexOf(selected) === -1) list.push(selected);
            list.forEach(function(c) {
                const o = document.createElement('option');
                o.value = c;
                o.textContent = c;
                sel.appendChild(o);
            });
            const n = document.createElement('option');
            n.value = '__new__';
            n.textContent = 'New category…';
            sel.appendChild(n);
            sel.value = selected || '';
            mmEl('mmNewCategory').hidden = true;
            mmEl('mmNewCategory').value = '';
        }

        function mmSyncFree() {
            const free = mmEl('mmFree').checked;
            const p = mmEl('mmPrice');
            if (free) p.value = '0';
            p.disabled = free;
            mmStockTotals();
        }

        function mmOpenAdd(tab, category) {
            mmOpenItem('add', tab === 'drinks' ? 'drinks' : 'food', {
                category: category || ''
            });
        }

        function mmOpenEdit(btn) {
            const tr = btn.closest('tr');
            let it = null;
            try {
                it = JSON.parse(tr.dataset.item);
            } catch (e) {
                it = null;
            }
            if (!it) return;
            mmOpenItem('update', it.type, it);
        }

        function mmOpenItem(mode, tab, it) {
            const form = mmEl('mmItemForm');
            if (window.RHFormGuard) RHFormGuard.clearErrors(form);
            MM_STATE.editing = mode === 'update' ? it : null;
            MM_STATE.lines = [];
            MM_STATE.changed = false;
            MM_STATE.ready = mode === 'add' || !it.pos_id; // nothing to load
            mmEl('mmItemTitle').textContent = mode === 'add' ? (tab === 'food' ? 'Add food item' : 'Add drink item') : 'Edit ' + (it.name || 'item');
            mmEl('mmAction').value = mode;
            mmEl('mmId').value = mode === 'update' ? it.id : '';
            mmEl('mmRowHash').value = mode === 'update' ? (it.row_hash || '') : ''; // stale-edit check: the row as this page last saw it
            mmEl('mmType').value = tab;
            mmEl('mmName').value = mode === 'update' ? it.name : '';
            mmFillCategories(tab, it.category || '');
            const free = mode === 'update' && Number(it.price) === 0;
            mmEl('mmFree').checked = free;
            mmEl('mmPrice').disabled = false;
            mmEl('mmPrice').value = mode === 'update' ? Number(it.price).toFixed(2) : '';
            mmSyncFree();
            mmEl('mmStation').value = mode === 'update' ? it.station : (tab === 'food' ? 'kitchen' : 'bar');
            mmEl('mmAvail').checked = mode === 'update' ? !!it.avail : true;
            mmEl('mmShowPos').checked = mode === 'update' ? !!it.show_pos : true;
            mmEl('mmShowRs').checked = mode === 'update' ? !!it.show_rs : true;
            mmEl('mmDesc').value = mode === 'update' ? it.description : '';
            mmEl('mmTags').value = mode === 'update' ? it.tags : '';
            mmEl('mmTagsWrap').hidden = tab !== 'drinks';
            mmEl('mmBarcode').value = mode === 'update' ? it.barcode : '';
            mmEl('mmSaveBtn').textContent = mode === 'add' ? 'Add item' : 'Save changes';
            mmEl('mmIngPick').value = '';
            mmEl('mmIngCat').value = '';
            mmEl('mmIngSearch').value = '';
            mmEl('mmIngQty').value = '';
            mmLiveClose();
            mmIngRenderPicker();
            mmIngChosen();
            mmStockRender();
            mmEl('mmItemModal').classList.add('open');
            document.body.style.overflow = 'hidden';
            setTimeout(function() {
                mmEl('mmName').focus();
            }, 50);
            const loading = mode === 'update' && it.pos_id;
            if (loading) {
                mmEl('mmSaveBtn').disabled = true;
                mmEl('mmIngPreview').textContent = 'Loading what this item uses…';
            }
            mmLoadStock(mode === 'update' ? it : null).finally(function() {
                if (loading && MM_STATE.editing === it) {
                    mmEl('mmSaveBtn').disabled = false;
                    if (MM_STATE.ready) mmEl('mmIngPreview').textContent = '';
                }
            });
        }

        function mmCloseItem() {
            mmLiveClose();
            mmEl('mmItemModal').classList.remove('open');
            document.body.style.overflow = '';
        }

        async function mmLoadIngredients() {
            if (MM_STATE.ing) return MM_STATE.ing;
            const res = await fetch(MM_RECIPE_API + '?action=list_ingredients', {
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!data.ok) throw new Error(data.error || 'Could not load the stock list');
            MM_STATE.measures = Array.isArray(data.measures) ? data.measures : [];
            if (window.RHDrink) RHDrink.setReady(data.drink_ready === true); // before 089: no measures, the stock unit stays the default
            MM_STATE.ing = data.ingredients.map(function(i) {
                return mmDrinkFields({
                    id: parseInt(i.id, 10),
                    name: i.name,
                    category: i.category || 'General',
                    unit: i.unit,
                    cost: parseFloat(i.cost_per_unit) || 0,
                    stock: parseFloat(i.current_quantity) || 0,
                    pack_name: i.pack_name || '',
                    pack_size: parseFloat(i.pack_size) || 0,
                    pieces: parseFloat(i.pieces_per_unit) || 0
                }, i);
            });
            const cats = [];
            MM_STATE.ing.forEach(function(i) {
                if (cats.indexOf(i.category) === -1) cats.push(i.category);
            });
            cats.sort(function(a, b) {
                return a.localeCompare(b);
            });
            const cs = mmEl('mmIngCat');
            cs.innerHTML = '<option value="">All categories</option>';
            cats.forEach(function(c) {
                const o = document.createElement('option');
                o.value = c;
                o.textContent = c;
                cs.appendChild(o);
            });
            mmIngRenderPicker();
            return MM_STATE.ing;
        }

        /* Drink measures (Step U2): the bottle size and count measure an item carries, under the stock column names RHDrink reads. */
        function mmDrinkFields(o, src) {
            o.volume_ml = src.volume_ml || null;
            o.measure_big_name = src.measure_big_name || '';
            o.measure_small_name = src.measure_small_name || '';
            o.measure_per_big = src.measure_per_big || null;
            o.measure_stock_side = src.measure_stock_side || '';
            return o;
        }

        /* An entry 'm:shot' = typed as a drink measure. */
        function mmIsMeasure(entry) {
            return typeof entry === 'string' && entry.indexOf('m:') === 0;
        }

        /* Alert.show writes HTML: stock item and measure names typed by staff go through this first. */
        function mmTxt(v) {
            return String(v == null ? '' : v).replace(/[&<>"']/g, function(c) {
                return {
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#39;'
                }[c];
            });
        }

        function mmMeasureName(entry) {
            return mmIsMeasure(entry) ? entry.slice(2) : '';
        }

        /* Drink measures this line can be typed in. ml is left out for litre stock (its own "ml" choice already covers it). */
        function mmMeasureOpts(l) {
            if (!window.RHDrink) return [];
            return RHDrink.options(l, MM_STATE.measures || []).filter(function(o) {
                return !(o.kind === 'ml' && mmSmallOf(l.unit));
            });
        }

        /* Money without forced decimals: MWK 15,300 (or MWK 2,550.5). */
        function mmFmtMoneyShort(n) {
            return MM_CURRENCY + ' ' + (Number(n) || 0).toLocaleString('en-US', {
                minimumFractionDigits: 0,
                maximumFractionDigits: 2
            });
        }

        /* A kg or litre item: staff type whole grams / ml (the server divides by 1000). Returns 'g', 'ml' or ''. Same words as rh_recipe_small_unit(). */
        function mmSmallOf(unit) {
            const u = (unit || '').trim();
            if (/^(kgs?|kilograms?|kilos?)$/i.test(u)) return 'g';
            if (/^(l|ltrs?|litres?|liters?)$/i.test(u)) return 'ml';
            return '';
        }

        /* Stock already counted in g or ml: whole numbers in its own unit, with the same quick buttons. Returns 'g', 'ml' or ''. */
        function mmNativeSmall(unit) {
            const u = (unit || '').trim();
            if (/^(g|gm|grams?)$/i.test(u)) return 'g';
            if (/^(mls?|millilit(re|er)s?)$/i.test(u)) return 'ml';
            return '';
        }

        /* Whole grams / ml, 1 to 1,000,000 (what the server accepts). */
        function mmSmallOk(q) {
            return q >= 1 && q <= 1000000 && q === Math.floor(q);
        }

        /* Quick buttons suited to the unit: g 50/100/250/500, ml 25/50/250/330, else 1/2/3 and a quarter, half, three-quarters. */
        const MM_FRAC = {
            '0.25': ['¼', 'Use one quarter'],
            '0.5': ['½', 'Use one half'],
            '0.75': ['¾', 'Use three quarters']
        };

        function mmQuickSet(tools, l) {
            const small = l.entry === 'small' ? mmSmallOf(l.unit) : (l.entry === 'base' ? mmNativeSmall(l.unit) : '');
            const vals = small === 'g' ? ['50', '100', '250', '500', '', ''] : (small === 'ml' ? ['25', '50', '250', '330', '', ''] : ['1', '2', '3', '0.25', '0.5', '0.75']);
            tools.querySelectorAll('[data-q]').forEach(function(b, i) {
                const v = vals[i] || '';
                b.hidden = v === '';
                if (v === '') return;
                b.setAttribute('data-q', v);
                b.textContent = MM_FRAC[v] ? MM_FRAC[v][0] : v;
                b.setAttribute('aria-label', MM_FRAC[v] ? MM_FRAC[v][1] : 'Use ' + v + (small ? ' ' + small : ''));
            });
        }

        /* "50 packets", "1 packet", "2 boxes", "12.5 kg" (short metric units and dozen stay as they are). */
        function mmPlural(unit, n) {
            const u = (unit || '').trim();
            if (Math.abs(n - 1) < 1e-9 || /s$/i.test(u) || /^(kg|g|gm|mg|l|ltr|ml|cl|lb|oz|dozen|dz|doz|each|pc|pcs)$/i.test(u)) return u;
            return /(x|ch|sh)$/i.test(u) ? u + 'es' : u + 's';
        }

        /* "1 sale", "4 sales", "2.5 sales". */
        function mmSales(n) {
            return mmFmtQty(n, 2) + (Math.abs(n - 1) < 0.005 ? ' sale' : ' sales');
        }

        function mmQtyUnit(n, unit, dp) {
            return mmFmtQty(n, dp) + ' ' + mmPlural(unit, n);
        }

        /* One dropdown line: "BBq sausage — 50 packets in stock (6 pieces each) · MWK 15,300 per packet". */
        function mmIngOptionText(i) {
            let t = i.name + ' — ' + mmQtyUnit(i.stock, i.unit, 4) + ' in stock';
            const per = mmPer(i);
            if (mmIsContainer(i.unit) && per > 0) t += ' (' + mmFmtQty(per, 2) + ' pieces each)';
            if (i.cost > 0) t += ' · ' + mmFmtMoneyShort(i.cost) + ' per ' + i.unit;
            return t;
        }

        /* The plain line shown once a stock item is picked: what it is counted in, how many pieces, what is in stock, what it costs. */
        function mmUnitLine(i) {
            const per = mmIsContainer(i.unit) ? mmPer(i) : 0;
            let t = i.name + ' is counted in ' + mmPlural(i.unit, 2) + '.';
            if (mmIsContainer(i.unit)) {
                t += per > 0 ? ' 1 ' + i.unit + ' = ' + mmFmtQty(per, 2) + ' pieces.' : ' The number of pieces in one ' + i.unit + ' is not set, so you cannot use single pieces yet. Set it in Stock.';
            }
            if (i.pack_size > 0) t += ' 1 ' + (i.pack_name || 'pack').toLowerCase() + ' = ' + mmQtyUnit(i.pack_size, i.unit, 3) + '.';
            t += ' In stock: ' + mmQtyUnit(i.stock, i.unit, 4);
            if (per > 0) t += ' (' + mmFmtQty(i.stock * per, 2) + ' pieces)';
            t += '.';
            if (i.cost > 0) t += ' Costs ' + mmFmtMoneyShort(i.cost) + ' for 1 ' + i.unit + (per > 0 ? ' (' + mmFmtMoneyShort(i.cost / per) + ' for 1 piece)' : '') + '.';
            const sm = mmSmallOf(i.unit);
            if (sm) t += ' Type ' + (sm === 'g' ? 'grams' : 'ml') + ' (1,000 ' + sm + ' = 1 ' + i.unit + ').';
            const mo = mmMeasureOpts(i);
            if (mo.length) {
                const sz = window.RHDrink ? RHDrink.itemMl(i) : null;
                if (sz && sz.source !== 'unit' && sz.container) t += ' 1 ' + (i.measure_stock_side === 'small' && i.measure_big_name ? i.measure_big_name : i.unit) + ' = ' + mmFmtQty(sz.container, 2) + ' ml.';
                t += ' You can also choose ' + mo.slice(0, 3).map(function(o) {
                    return o.name;
                }).join(', ') + (mo.length > 3 ? ' and more' : '') + ' in the unit box.';
            }
            return t;
        }

        /* Stock items whose name contains every typed word (any part, any case), inside the chosen category. */
        function mmIngMatches(q, cat) {
            const words = q.toLowerCase().split(/\s+/).filter(Boolean);
            return (MM_STATE.ing || []).filter(function(i) {
                if (cat && i.category !== cat) return false;
                const n = i.name.toLowerCase();
                return words.every(function(w) {
                    return n.indexOf(w) !== -1;
                });
            });
        }

        /* Rebuild the Stock item dropdown from the Category choice and the typed search (and the live list under the search box). */
        function mmIngRenderPicker() {
            const sel = mmEl('mmIngPick');
            const none = mmEl('mmIngNone');
            const keep = sel.value;
            const cat = mmEl('mmIngCat').value;
            const q = mmEl('mmIngSearch').value.trim();
            const list = mmIngMatches(q, cat);
            sel.innerHTML = '';
            const ph = document.createElement('option');
            ph.value = '';
            ph.textContent = !MM_STATE.ing ? 'Loading stock items…' : (list.length ? 'Choose a stock item (' + list.length + ')' : 'No stock items match');
            sel.appendChild(ph);
            let group = null;
            let groupCat = null;
            list.forEach(function(i) {
                if (!cat && i.category !== groupCat) {
                    group = document.createElement('optgroup');
                    group.label = i.category;
                    sel.appendChild(group);
                    groupCat = i.category;
                }
                const o = document.createElement('option');
                o.value = String(i.id);
                o.textContent = mmIngOptionText(i);
                o.title = o.textContent;
                (cat ? sel : group).appendChild(o);
            });
            none.hidden = list.length > 0 || !(MM_STATE.ing && MM_STATE.ing.length) || (MM_LIVE.open && q !== ''); // the live list already says it
            if (keep && list.some(function(i) {
                    return String(i.id) === keep;
                })) sel.value = keep;
            else sel.value = '';
            if (sel.value !== keep) mmIngChosen();
            mmLiveRender();
        }

        /* ---------- Search as you type: a live list of matching stock items under the Search box ---------- */
        const MM_LIVE = {
            open: false, // the list is on screen (typing opens it; picking, Escape or a click elsewhere closes it)
            idx: -1, // the highlighted row
            items: [] // the stock items shown
        };

        function mmLiveClose() {
            MM_LIVE.open = false;
            MM_LIVE.idx = -1;
            const ul = mmEl('mmIngLive');
            const inp = mmEl('mmIngSearch');
            if (ul) ul.hidden = true;
            if (inp) {
                inp.setAttribute('aria-expanded', 'false');
                inp.removeAttribute('aria-activedescendant');
            }
        }

        /* Name with the typed words marked (text nodes only, so a stock item name can never inject markup). */
        function mmLiveMarkName(parent, name, q) {
            /* Lower-case one character at a time and remember where each lower-case unit came from, so the marked part is
               right even for letters whose lower case is longer or shorter (Turkish "İ" becomes two units). */
            let lower = '';
            const fromAt = []; // lower-case unit -> index in name where its character starts
            const toAt = []; // lower-case unit -> index in name where its character ends
            let idx = 0;
            Array.from(name).forEach(function(ch) {
                const lc = ch.toLowerCase();
                for (let k = 0; k < lc.length; k++) {
                    fromAt.push(idx);
                    toAt.push(idx + ch.length);
                }
                lower += lc;
                idx += ch.length;
            });
            const spans = [];
            q.toLowerCase().split(/\s+/).filter(Boolean).forEach(function(w) {
                const at = lower.indexOf(w);
                if (at !== -1) spans.push([fromAt[at], toAt[at + w.length - 1]]);
            });
            spans.sort(function(a, b) {
                return a[0] - b[0];
            });
            let pos = 0;
            spans.forEach(function(sp) {
                if (sp[1] <= pos) return;
                const from = Math.max(sp[0], pos);
                if (from > pos) parent.appendChild(document.createTextNode(name.slice(pos, from)));
                const m = document.createElement('mark');
                m.textContent = name.slice(from, sp[1]);
                parent.appendChild(m);
                pos = sp[1];
            });
            if (pos < name.length) parent.appendChild(document.createTextNode(name.slice(pos)));
        }

        function mmLivePaint() {
            const ul = mmEl('mmIngLive');
            const inp = mmEl('mmIngSearch');
            let active = null;
            ul.querySelectorAll('[role="option"]').forEach(function(li) {
                const on = Number(li.getAttribute('data-i')) === MM_LIVE.idx;
                li.classList.toggle('is-active', on);
                li.setAttribute('aria-selected', on ? 'true' : 'false');
                if (on) active = li;
            });
            if (active) {
                inp.setAttribute('aria-activedescendant', active.id);
                active.scrollIntoView({
                    block: 'nearest'
                });
            } else {
                inp.removeAttribute('aria-activedescendant');
            }
        }

        function mmLiveRender() {
            const ul = mmEl('mmIngLive');
            const inp = mmEl('mmIngSearch');
            if (!ul || !inp) return;
            const q = inp.value.trim();
            if (!MM_LIVE.open || q === '') {
                mmLiveClose();
                return;
            }
            ul.innerHTML = '';
            MM_LIVE.items = [];
            const note = function(text) {
                const li = document.createElement('li');
                li.className = 'mm-live-note';
                li.setAttribute('role', 'presentation');
                li.textContent = text;
                ul.appendChild(li);
            };
            if (!MM_STATE.ing) {
                note('Loading stock items…');
            } else {
                const ql = q.toLowerCase();
                const found = mmIngMatches(q, mmEl('mmIngCat').value).sort(function(a, b) {
                    const as = a.name.toLowerCase().indexOf(ql) === 0 ? 0 : 1;
                    const bs = b.name.toLowerCase().indexOf(ql) === 0 ? 0 : 1;
                    return as - bs || a.name.localeCompare(b.name);
                });
                MM_LIVE.items = found.slice(0, 30);
                if (!found.length) note('No stock items match');
                MM_LIVE.items.forEach(function(i, n) {
                    const li = document.createElement('li');
                    li.id = 'mmIngLive-' + n;
                    li.setAttribute('role', 'option');
                    li.setAttribute('data-i', String(n));
                    li.setAttribute('data-id', String(i.id));
                    li.setAttribute('aria-selected', 'false');
                    const nm = document.createElement('span');
                    nm.className = 'mm-live-name';
                    mmLiveMarkName(nm, i.name, q);
                    const sub = document.createElement('span');
                    sub.className = 'mm-live-sub';
                    sub.textContent = ' — ' + mmQtyUnit(i.stock, i.unit, 4) + ' in stock';
                    li.appendChild(nm);
                    li.appendChild(sub);
                    ul.appendChild(li);
                });
                if (found.length > MM_LIVE.items.length) note('Showing ' + MM_LIVE.items.length + ' of ' + found.length + '. Type more to narrow the list.');
            }
            MM_LIVE.idx = MM_LIVE.items.length ? 0 : -1;
            ul.hidden = false;
            inp.setAttribute('aria-expanded', 'true');
            mmLivePaint();
        }

        /* Picking a row does exactly what choosing it in the Stock item dropdown does. */
        function mmLivePick(id) {
            const ing = mmFindIng(id);
            if (!ing) return;
            mmEl('mmIngSearch').value = '';
            mmLiveClose();
            mmIngRenderPicker(); // the dropdown lists the whole category again
            mmEl('mmIngPick').value = String(ing.id);
            mmIngChosen();
            mmEl('mmIngQty').focus();
        }

        function mmLiveKey(e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                if (!MM_LIVE.open) {
                    if (mmEl('mmIngSearch').value.trim() === '') return;
                    MM_LIVE.open = true;
                    mmLiveRender();
                } else if (MM_LIVE.items.length) {
                    const n = MM_LIVE.items.length;
                    MM_LIVE.idx = (MM_LIVE.idx + (e.key === 'ArrowDown' ? 1 : n - 1)) % n;
                    mmLivePaint();
                }
                e.preventDefault();
            } else if (e.key === 'Enter') {
                e.preventDefault(); // never saves the whole item from this box
                if (MM_LIVE.open && MM_LIVE.idx >= 0 && MM_LIVE.items[MM_LIVE.idx]) mmLivePick(MM_LIVE.items[MM_LIVE.idx].id);
            } else if (e.key === 'Escape' && MM_LIVE.open) {
                e.preventDefault();
                e.stopPropagation();
                mmLiveClose();
            }
        }

        /* A click or Tab anywhere outside the Search box and its list closes the list. */
        function mmLiveOutside(e) {
            if (!MM_LIVE.open || !mmEl('mmIngLive')) return;
            const t = e.target;
            if (t === mmEl('mmIngSearch') || (t.closest && t.closest('#mmIngLive'))) return;
            mmLiveClose();
        }

        async function mmLoadStock(it) {
            const hint = mmEl('mmIngPreview');
            try {
                await mmLoadIngredients();
            } catch (e) {
                hint.textContent = 'Could not load the stock list (' + e.message + '). Close this form and open it again.';
                MM_STATE.ready = false;
                return;
            }
            if (!it || !it.pos_id) return;
            try {
                const res = await fetch(MM_RECIPE_API + '?action=get_recipe&menu_item_id=' + encodeURIComponent(it.pos_id), {
                    credentials: 'same-origin'
                });
                const data = await res.json();
                if (!data.ok) throw new Error(data.error || 'Could not load what this item uses');
                if (MM_STATE.editing !== it) return; // another item was opened meanwhile
                MM_STATE.lines = (data.lines || []).map(function(l) {
                    const o = mmDrinkFields({
                        ingredient_id: parseInt(l.ingredient_id, 10),
                        name: l.name,
                        unit: l.unit,
                        cost: parseFloat(l.cost_per_unit) || 0,
                        pack_name: l.pack_name || '',
                        pack_size: parseFloat(l.pack_size) || 0,
                        qty: parseFloat(l.quantity_per_portion) || 0,
                        entry: 'base', // existing links keep their exact base-unit meaning
                        pieces: parseFloat(l.pieces_per_unit) || 0,
                        yield_percent: parseFloat(l.yield_percent) || 100
                    }, l);
                    // Typed as a drink measure ("2 shots") and still giving the saved figure: show it that way again.
                    // Only when this screen offers that measure; "ml" of litre stock (typed in Recipes) opens as the ml
                    // choice here; anything else opens in the stock unit with the saved figure, never a measure's count.
                    if (l.entry_match && l.entry_match.measure) {
                        const want = String(l.entry_match.measure).toLowerCase();
                        const hit = mmMeasureOpts(o).find(function(x) { return x.name.toLowerCase() === want; });
                        const eq = parseFloat(l.entry_match.qty) || 0;
                        if (hit && eq > 0) {
                            o.entry = 'm:' + hit.name;
                            o.qty = eq;
                            o.fromMeasure = true;
                        } else if (want === 'ml' && mmSmallOf(o.unit) === 'ml' && eq > 0 && Math.abs(eq / 1000 - o.qty) < 0.0000015) {
                            o.entry = 'small';
                            o.qty = eq;
                            o.fromMeasure = true;
                        }
                    }
                    return o;
                }).map(function(o) {
                    return o.fromMeasure ? o : mmShowAsPieces(o);
                });
                MM_STATE.ready = true;
                mmStockRender();
            } catch (e) {
                hint.textContent = 'Could not load what this item uses from stock (' + e.message + '). It will not be changed when you save.';
                MM_STATE.ready = false;
            }
        }

        /* "Pieces": for stock counted in a container (packet, box, dozen...), staff type WHOLE pieces
           (1 sausage) and the page works out the part of the container. Only the base-unit quantity is saved (6 decimals). */
        const MM_CONTAINER_RE = /^(packets?|packs?|packages?|boxe?s?|tins?|trays?|crates?|cartons?|bags?|sachets?|buckets?|containers?|bunch(es)?|bundles?|cases?|punnets?|dozens?|dz|doz)$/i;

        function mmIsContainer(unit) {
            return MM_CONTAINER_RE.test((unit || '').trim());
        }

        function mmIsDozen(unit) {
            return /^(dozens?|dz|doz)$/i.test((unit || '').trim());
        }

        /* Pieces in one base unit: 12 for a dozen, else what the stock item says (set in Stock only, never from this page). 0 = not set. */
        function mmPer(l) {
            if (mmIsDozen(l.unit)) return 12;
            const p = parseFloat(l.pieces);
            return p > 0 ? p : 0;
        }

        /* Reopening an item: show pieces again when the saved quantity is a whole number of pieces (or ends in a quarter, half, three-quarters). */
        function mmShowAsPieces(l) {
            const q = l.qty;
            if (mmSmallOf(l.unit) && q > 0) { // kg / litre item: show whole g / ml again when the saved amount is a whole number of them
                const g = Math.round(q * 1000);
                if (mmSmallOk(g) && Math.abs(g / 1000 - q) < 0.0000005) {
                    l.entry = 'small';
                    l.qty = g;
                }
                return l;
            }
            const per = mmPer(l);
            if (!mmIsContainer(l.unit) || !(q > 0) || q >= 1 || !(per >= 2)) return l;
            const k = Math.round(q * per * 4) / 4;
            if (k >= 0.25 && Math.abs(k / per - q) < 0.000001) {
                l.entry = 'pieces';
                l.qty = k;
            }
            return l;
        }

        /* Unrounded part of a unit, for cost only (1 piece of 6 = exactly 1/6, so 1 piece costs 2,550.00 and the line total agrees). */
        function mmLineExact(l) {
            if (l.entry === 'small') return (parseFloat(l.qty) || 0) / 1000;
            if (l.entry === 'pieces') {
                const per = mmPer(l);
                return per > 0 ? (parseFloat(l.qty) || 0) / per : 0;
            }
            return mmLineBase(l);
        }

        function mmLineBase(l) {
            const q = parseFloat(l.qty) || 0;
            if (mmIsMeasure(l.entry)) return (window.RHDrink && RHDrink.toStock(q, mmMeasureName(l.entry), l, MM_STATE.measures || [])) || 0;
            if (l.entry === 'small') return Math.round(q / 1000 * 1000000) / 1000000;
            if (l.entry === 'pieces') {
                const per = mmPer(l);
                return per > 0 ? Math.round(q / per * 1000000) / 1000000 : 0;
            }
            return Math.round((l.entry === 'pack' && l.pack_size > 0 ? q * l.pack_size : q) * 1000000) / 1000000;
        }

        /* Pieces: whole numbers or ending in .25 / .5 / .75 (typed or from the ¼ ½ ¾ buttons); anything else is cut to a whole number.
           Grams / ml: whole numbers only. */
        function mmPiecesGuard(inp, entry) {
            if (entry !== 'pieces' && entry !== 'small') return;
            const v = inp.value;
            if (entry === 'pieces' && /^\d*(\.(0*|2|25|5|50|7|75))?$/.test(v)) return; // also lets "1.2" stand while 1.25 is being typed
            if (v === '') return;
            const n = parseFloat(v);
            if (!(n >= 0)) {
                inp.value = '';
                return;
            }
            if (n !== Math.floor(n)) inp.value = Math.floor(n) > 0 ? String(Math.floor(n)) : '';
        }

        /* Whole pieces, or ending in a quarter, half or three-quarters (same rule as the server). */
        function mmPiecesOk(q) {
            return q > 0 && q <= 99999 && Math.abs(q * 4 - Math.round(q * 4)) < 1e-9;
        }

        function mmQtyMode(inp, entry, unit) {
            if (mmIsMeasure(entry)) {
                inp.inputMode = 'decimal';
                inp.placeholder = mmMeasureName(entry) === 'ml' ? 'ml' : 'How many';
                return;
            }
            const whole = entry === 'pieces' || entry === 'small';
            inp.inputMode = whole ? 'numeric' : 'decimal';
            const sw = entry === 'small' ? (mmSmallOf(unit) || 'g') : (entry === 'base' ? mmNativeSmall(unit) : '');
            inp.placeholder = entry === 'pieces' ? 'Pieces' : (sw === 'g' ? 'Grams' : (sw === 'ml' ? 'ml' : 'How many'));
        }

        /* Changing the unit keeps the same amount: 250 g = 0.25 kg = 0.333333 of a 0.75 L bottle, 1 piece of 6 = 0.166667 packet.
           Returns the new box text; '' when the amount has no whole-number form in the new unit (the person types it again). */
        function mmKeepAmount(was, now, text, l) {
            const v = parseFloat(text);
            if (!(v > 0) || was === now) return text;
            const per = mmPer(l);
            let base;
            if (mmIsMeasure(was)) base = mmLineBase(Object.assign({}, l, {
                qty: v,
                entry: was
            }));
            else if (was === 'small') base = v / 1000;
            else if (was === 'pack') base = l.pack_size > 0 ? v * l.pack_size : 0;
            else if (was === 'pieces') base = per > 0 ? v / per : 0;
            else base = v;
            if (!(base > 0)) return text;
            if (mmIsMeasure(now)) {
                const one = window.RHDrink ? RHDrink.perOne(l, MM_STATE.measures || [], mmMeasureName(now)) : null;
                return one > 0 ? mmFmtQty(base / one, 4) : '';
            }
            if (now === 'small') {
                const g = Math.round(base * 1000);
                return Math.abs(g - base * 1000) < 0.001 && g >= 1 ? String(g) : '';
            }
            if (now === 'pack') return l.pack_size > 0 ? mmFmtQty(base / l.pack_size, 6) : text;
            if (now === 'pieces') {
                if (!(per > 0)) return text;
                const k = base * per;
                return Math.abs(k * 4 - Math.round(k * 4)) < 0.00001 && k >= 0.25 ? mmFmtQty(Math.round(k * 4) / 4, 2) : '';
            }
            return mmFmtQty(base, 6);
        }

        /* The small grey working for a g / ml amount: "250 g = 0.250 kg off stock for each one sold. Costs MWK 1,750.00 per sale." */
        function mmSmallText(l) {
            const k = parseFloat(l.qty) || 0;
            const sm = mmSmallOf(l.unit) || 'g';
            if (!(k > 0)) return 'Type how many ' + (sm === 'ml' ? 'ml' : 'grams') + ' one sale uses.';
            const base = mmLineBase(l);
            let bs = mmFmtQty(base, 6);
            if ((bs.split('.')[1] || '').length < 3) bs = base.toFixed(3); // at least 3 decimals: 0.250 kg, 1.000 kg
            let t = mmFmtQty(k, 0) + ' ' + sm + ' = ' + bs + ' ' + l.unit + ' off stock for each one sold.';
            if (l.cost > 0) t += ' Costs ' + mmFmtMoney(mmLineExact(l) * l.cost) + ' per sale.';
            if (base > 0 && 1 / base >= 1) t += ' 1 ' + l.unit + ' lasts ' + mmSales(1 / base) + '.';
            return t;
        }

        /* Small grey print under the box: the working, for people who want to check it. */
        function mmPiecesText(l) {
            const per = mmPer(l);
            const k = parseFloat(l.qty) || 0;
            if (!(per > 0)) return 'The number of pieces in one ' + l.unit + ' is not set. Set it in Stock, or choose "' + l.unit + '" in the unit box.';
            if (!(k > 0)) return 'Type how many pieces one sale uses.';
            const base = mmLineBase(l);
            let t = mmFmtQty(k, 2) + (k === 1 ? ' piece' : ' pieces') + ' = ' + mmFmtQty(base, 6) + ' ' + l.unit + ' off stock for each one sold.';
            if (l.cost > 0) t += ' Costs ' + mmFmtMoney(mmLineExact(l) * l.cost) + ' per sale.';
            const n = per / k;
            if (base > 0 && n >= 2 && Math.abs(Math.round(n) - n) < 1e-9) {
                t += ' Every ' + Math.round(n) + ' sold use ' + mmFmtQty(base * Math.round(n), 4) + ' ' + l.unit + '.';
            }
            return t;
        }

        /* "2 shots = 0.06 bottle off stock for each one sold. Costs MWK 1,800.00 per sale. 1 bottle lasts 16.67 sales." */
        function mmMeasureText(l) {
            const k = parseFloat(l.qty) || 0;
            const mn = mmMeasureName(l.entry);
            if (!(k > 0)) return 'Type how many ' + RHDrink.plural(mn, 2) + ' one sale uses.';
            const base = mmLineBase(l);
            if (!(base > 0)) return mn + ' cannot be used for ' + l.name + ' now. Choose ' + l.unit + ' in the unit box.';
            let t = mmFmtQty(k, 4) + ' ' + RHDrink.plural(mn, k) + ' = ' + mmFmtQty(base, 6) + ' ' + mmPlural(l.unit, base) + ' off stock for each one sold.';
            if (l.cost > 0) t += ' Costs ' + mmFmtMoney(base * l.cost) + ' per sale.';
            if (1 / base >= 1) t += ' 1 ' + l.unit + ' lasts ' + mmSales(1 / base) + '.';
            return t;
        }

        function mmPreviewText(l) {
            if (mmIsMeasure(l.entry)) return mmMeasureText(l);
            if (l.entry === 'pieces') return mmPiecesText(l);
            if (l.entry === 'small') return mmSmallText(l);
            const base = mmLineBase(l);
            const hasPack = l.pack_size > 0;
            const pw = (l.pack_name || 'pack').toLowerCase();
            let t = 'Each sale uses ' + mmFmtQty(base, 6) + ' ' + mmPlural(l.unit, base) + ' of ' + l.name + '.';
            if (hasPack && base > 0) t += ' 1 ' + pw + ' (' + mmFmtQty(l.pack_size, 3) + ' ' + mmPlural(l.unit, l.pack_size) + ') lasts ' + mmSales(l.pack_size / base) + '.';
            if (l.cost > 0 && base > 0) t += ' Costs ' + mmFmtMoney(mmLineExact(l) * l.cost) + ' per sale.';
            return t;
        }

        /* The pieces working is small grey print; every other sentence keeps the normal preview look. */
        function mmSetPreview(el, l) {
            el.textContent = mmPreviewText(l);
            el.classList.toggle('mm-math', l.entry === 'pieces' || l.entry === 'small' || mmIsMeasure(l.entry));
        }

        function mmUnitOptions(sel, l, current) {
            sel.innerHTML = '';
            const smallWord = mmSmallOf(l.unit);
            if (smallWord) { // kg / litre item: the small unit comes first (whole grams or ml)
                const s = document.createElement('option');
                s.value = 'small';
                s.textContent = smallWord;
                sel.appendChild(s);
            }
            const b = document.createElement('option');
            b.value = 'base';
            b.textContent = l.unit;
            sel.appendChild(b);
            if (l.pack_size > 0) {
                const p = document.createElement('option');
                p.value = 'pack';
                p.textContent = (l.pack_name || 'Pack') + ' (' + mmFmtQty(l.pack_size, 3) + ' ' + l.unit + ')';
                sel.appendChild(p);
            }
            const per = mmIsContainer(l.unit) ? mmPer(l) : 0;
            if (mmIsContainer(l.unit)) {
                const pc = document.createElement('option');
                pc.value = 'pieces';
                pc.textContent = per > 0 ? 'pieces (' + mmFmtQty(per, 2) + ' in 1 ' + l.unit + ')' : 'pieces (not set in Stock yet)';
                pc.disabled = !(per > 0);
                sel.appendChild(pc);
            }
            let mHit = '';
            mmMeasureOpts(l).forEach(function(o) { // drink measures: shot (25 ml), glass of wine (175 ml), ml...
                const m = document.createElement('option');
                m.value = 'm:' + o.name;
                m.textContent = RHDrink.label(o, l);
                sel.appendChild(m);
                if (mmIsMeasure(current) && mmMeasureName(current).toLowerCase() === o.name.toLowerCase()) mHit = m.value;
            });
            sel.value = mHit || (current === 'pack' && l.pack_size > 0 ? 'pack' : (current === 'pieces' && per > 0 ? 'pieces' : (current === 'small' && smallWord ? 'small' : 'base')));
            sel.disabled = Array.prototype.filter.call(sel.options, function(o) {
                return !o.disabled;
            }).length < 2;
        }

        /* Quick 1 / 2 / 3 / ¼ / ½ / ¾ buttons, shared by the add row and each saved line. */
        function mmWireTools(tools, qtyInput) {
            tools.querySelectorAll('[data-q]').forEach(function(b) {
                b.addEventListener('click', function() {
                    qtyInput.value = b.getAttribute('data-q');
                    qtyInput.dispatchEvent(new Event('input', {
                        bubbles: true
                    }));
                });
            });
        }

        /* Read-only note for packet / box stock: "1 packet = 6 pieces. Change this in Stock." Pieces per packet is never saved from this page. */
        function mmToolsSync(l, perWrap) {
            if (perWrap.parentNode) mmQuickSet(perWrap.parentNode, l); // quick buttons follow the unit chosen
            const per = mmPer(l);
            perWrap.hidden = !mmIsContainer(l.unit);
            perWrap.textContent = per > 0 ? '1 ' + l.unit + ' = ' + mmFmtQty(per, 2) + ' pieces' + (mmIsDozen(l.unit) ? '.' : '. Change this in Stock.') :
                'The number of pieces in one ' + l.unit + ' is not set. Set it in Stock to use single pieces.';
        }

        function mmStockRender() {
            const box = mmEl('mmStockLines');
            box.innerHTML = '';
            if (!MM_STATE.lines.length) {
                const e = document.createElement('div');
                e.className = 'mm-stock-empty';
                e.textContent = 'Nothing added. Selling this item will not take anything off stock.';
                box.appendChild(e);
            }
            MM_STATE.lines.forEach(function(l, idx) {
                const row = document.createElement('div');
                row.className = 'mm-stock-line';
                const name = document.createElement('div');
                name.className = 'mm-stock-name';
                name.textContent = l.name;
                const qty = document.createElement('input');
                qty.type = 'number';
                qty.step = 'any';
                qty.min = '0';
                qty.value = l.qty;
                mmQtyMode(qty, l.entry, l.unit);
                qty.setAttribute('aria-label', 'How much of ' + l.name + ' one sale uses' + (l.entry === 'small' ? ', in ' + mmSmallOf(l.unit) : ''));
                const unit = document.createElement('select');
                unit.setAttribute('aria-label', 'Unit for ' + l.name);
                mmUnitOptions(unit, l, l.entry);
                const rm = document.createElement('button');
                rm.type = 'button';
                rm.className = 'mm-btn mm-btn-sm';
                rm.textContent = 'Remove';
                const pv = document.createElement('p');
                pv.className = 'mm-preview';
                mmSetPreview(pv, l);
                const tools = document.createElement('div');
                tools.className = 'mm-qtytools';
                tools.innerHTML = '<span class="mm-quick" role="group" aria-label="Quick quantity">' +
                    '<button type="button" class="mm-btn mm-btn-sm" data-q="1" aria-label="Use 1">1</button>' +
                    '<button type="button" class="mm-btn mm-btn-sm" data-q="2" aria-label="Use 2">2</button>' +
                    '<button type="button" class="mm-btn mm-btn-sm" data-q="3" aria-label="Use 3">3</button>' +
                    '<button type="button" class="mm-btn mm-btn-sm" data-q="0.25" aria-label="Use one quarter">¼</button>' +
                    '<button type="button" class="mm-btn mm-btn-sm" data-q="0.5" aria-label="Use one half">½</button>' +
                    '<button type="button" class="mm-btn mm-btn-sm" data-q="0.75" aria-label="Use three quarters">¾</button></span>' +
                    '<span class="mm-per"></span>';
                const perWrap = tools.querySelector('.mm-per');
                mmToolsSync(l, perWrap);
                mmWireTools(tools, qty);
                const refresh = function() {
                    MM_STATE.changed = true;
                    mmToolsSync(l, perWrap);
                    mmSetPreview(pv, l);
                    mmStockTotals();
                };
                qty.addEventListener('input', function() {
                    mmPiecesGuard(qty, l.entry);
                    qty.classList.remove('mm-need');
                    l.qty = qty.value;
                    refresh();
                });
                unit.addEventListener('change', function() {
                    const was = l.entry;
                    l.entry = unit.value;
                    mmQtyMode(qty, l.entry, l.unit);
                    qty.setAttribute('aria-label', 'How much of ' + l.name + ' one sale uses' + (l.entry === 'small' ? ', in ' + mmSmallOf(l.unit) : ''));
                    qty.value = mmKeepAmount(was, l.entry, qty.value, l); // the same amount in the new unit (250 g = 0.25 kg = 3 pieces of 12)
                    if (l.entry === 'pieces' || l.entry === 'small') mmPiecesGuard(qty, l.entry);
                    // Never type an amount for the person: an amount with no clean form in the new unit stays empty and is marked.
                    qty.classList.toggle('mm-need', (l.entry === 'pieces' || l.entry === 'small') && !(parseFloat(qty.value) > 0));
                    l.qty = qty.value;
                    refresh();
                });
                rm.addEventListener('click', function() {
                    MM_STATE.lines.splice(idx, 1);
                    MM_STATE.changed = true;
                    mmStockRender();
                });
                row.appendChild(name);
                row.appendChild(qty);
                row.appendChild(unit);
                row.appendChild(rm);
                row.appendChild(tools);
                row.appendChild(pv);
                if (!(l.pack_size > 0) && !mmIsContainer(l.unit)) {
                    const note = document.createElement('p');
                    note.className = 'mm-sub';
                    const sw = mmSmallOf(l.unit);
                    note.textContent = sw ? 'Counted in ' + l.unit + '. Choose ' + sw + ' in the unit box to type whole ' + (sw === 'g' ? 'grams' : 'ml') + ' (250 ' + sw + ' = 0.25 ' + l.unit + ').' :
                        (mmNativeSmall(l.unit) ? 'Counted in ' + l.unit + '. Type a whole number, for example 250.' : 'Counted in ' + l.unit + '. For part of one, type a decimal (0.1 = one tenth).');
                    row.appendChild(note);
                }
                box.appendChild(row);
            });
            mmStockTotals();
        }

        function mmStockTotals() {
            const wrap = mmEl('mmStockTotals');
            const warn = mmEl('mmCostWarn');
            if (!MM_STATE.lines.length) {
                wrap.hidden = true;
                warn.hidden = true;
                return;
            }
            let cost = 0;
            let topId = 0;
            let topCost = 0;
            MM_STATE.lines.forEach(function(l) {
                const y = l.yield_percent > 0 ? l.yield_percent / 100 : 1;
                const c = mmLineExact(l) / y * l.cost;
                cost += c;
                if (c > topCost) {
                    topCost = c;
                    topId = l.ingredient_id;
                }
            });
            wrap.hidden = false;
            mmEl('mmCostTotal').textContent = mmFmtMoney(cost);
            const price = mmEl('mmFree').checked ? 0 : (parseFloat(mmEl('mmPrice').value) || 0);
            mmEl('mmCostPct').textContent = price > 0 ? 'Stock cost is ' + (cost / price * 100).toFixed(1) + '% of the price. You keep ' + mmFmtMoney(price - cost) + '.' : '';
            // One sale's stock costs more than the item sells for (same rule as rh_menu_cost_over_price: a free item is never flagged).
            const over = price > MM_TOL && (cost - price) > MM_TOL;
            warn.hidden = !over;
            if (over) {
                const text = 'One sale uses ' + mmFmtMoneyShort(Math.round(cost * 100) / 100) + ' of stock but sells for ' + mmFmtMoneyShort(price) + '. Check the stock link amount, or the stock cost may be a crate price.';
                const tx = mmEl('mmCostWarnText');
                if (tx.textContent !== text) tx.textContent = text;
                const link = mmEl('mmCostWarnLink'); // only printed for staff who may open Fix crate prices
                if (link) link.href = 'stock-cost-fix.php' + (topId > 0 ? '?item=' + encodeURIComponent(topId) : '');
            }
        }

        /* The picked stock item (the Item dropdown holds the stock item id). */
        function mmFindIng(value) {
            const id = parseInt(value, 10);
            if (!id || !MM_STATE.ing) return null;
            return MM_STATE.ing.find(function(i) {
                return i.id === id;
            }) || null;
        }

        /* The row being typed: pick a stock item, the unit line and unit choices follow it, the sentence updates live. */
        function mmIngChosen() {
            const ing = mmFindIng(mmEl('mmIngPick').value);
            const sel = mmEl('mmIngUnit');
            const ul = mmEl('mmIngUnitLine');
            if (!ing) {
                MM_STATE.draftId = 0;
                mmEl('mmIngQty').classList.remove('mm-need');
                sel.innerHTML = '<option value="base">unit</option>';
                sel.disabled = true;
                mmEl('mmIngPreview').textContent = '';
                mmEl('mmIngTools').hidden = true;
                ul.hidden = true;
                ul.textContent = '';
                mmQtyMode(mmEl('mmIngQty'), 'base', '');
                return;
            }
            let prev = sel.value;
            if (MM_STATE.draftId !== ing.id) { // a different stock item: pieces is the easy default for packets, boxes, dozens
                MM_STATE.draftId = ing.id;
                mmEl('mmIngQty').value = ''; // a number typed for another stock item means something else here: start empty
                prev = mmIsContainer(ing.unit) && mmPer(ing) > 0 ? 'pieces' : (mmSmallOf(ing.unit) ? 'small' : 'base'); // pieces for packets with pieces set, whole g / ml for kg and litres
                const own = mmMeasureOpts(ing).filter(function(o) {
                    return o.kind === 'item';
                })[0];
                if (own && prev === 'base') prev = 'm:' + own.name; // a bottle counted in shots: "1 shot" is the easy default
            }
            mmUnitOptions(sel, ing, prev);
            MM_STATE.draftUnit = sel.value;
            ul.hidden = false;
            ul.textContent = mmUnitLine(ing);
            mmQtyMode(mmEl('mmIngQty'), sel.value, ing.unit);
            mmPiecesGuard(mmEl('mmIngQty'), sel.value);
            mmIngLive();
        }

        /* The row being typed as a line object (so the preview and the Add button share one set of rules). */
        function mmDraftLine(ing) {
            return {
                ingredient_id: ing.id,
                name: ing.name,
                unit: ing.unit,
                cost: ing.cost,
                pack_name: ing.pack_name,
                pack_size: ing.pack_size,
                pieces: ing.pieces,
                volume_ml: ing.volume_ml,
                measure_big_name: ing.measure_big_name,
                measure_small_name: ing.measure_small_name,
                measure_per_big: ing.measure_per_big,
                measure_stock_side: ing.measure_stock_side,
                qty: mmEl('mmIngQty').value,
                entry: mmEl('mmIngUnit').value
            };
        }

        function mmIngLive() {
            const ing = mmFindIng(mmEl('mmIngPick').value);
            const out = mmEl('mmIngPreview');
            if (!ing) {
                out.textContent = '';
                return;
            }
            const d = mmDraftLine(ing);
            mmEl('mmIngTools').hidden = false;
            mmToolsSync(d, mmEl('mmIngPerWrap'));
            const q = parseFloat(mmEl('mmIngQty').value);
            if (!(q > 0)) {
                out.classList.remove('mm-math');
                const sw = d.entry === 'small' ? mmSmallOf(ing.unit) : (d.entry === 'base' ? mmNativeSmall(ing.unit) : '');
                const word = sw === 'g' ? 'grams' : 'ml';
                if (mmIsMeasure(d.entry)) out.textContent = 'Type how many ' + RHDrink.plural(mmMeasureName(d.entry), 2) + ' one sale uses, or tap a number.';
                else if (d.entry === 'pieces') out.textContent = 'Type how many pieces one sale uses (1 for one sausage), or tap a number.';
                else if (sw) out.textContent = 'Type how many ' + word + ' one sale uses (like 250), or tap a number.';
                else if (d.entry === 'pack') out.textContent = 'Type how many ' + mmPlural((ing.pack_name || 'pack').toLowerCase(), 2) + ' one sale uses (' + (ing.pack_name || 'pack').toLowerCase() + ' = ' + mmQtyUnit(ing.pack_size, ing.unit, 3) + ').';
                else if (mmIsContainer(ing.unit)) out.textContent = 'Type how many ' + mmPlural(ing.unit, 2) + ' one sale uses (0.5 = half a ' + ing.unit + ')' + (mmPer(ing) > 0 ? ', or choose "pieces" in the unit box.' : '.');
                else out.textContent = 'Type how much one sale uses (decimals are fine, like 0.15).';
                return;
            }
            mmSetPreview(out, d);
        }

        /* Adds the picked stock item to the list. Returns true when added (Save uses it too), false after showing why not. */
        function mmStockAdd() {
            const ing = mmFindIng(mmEl('mmIngPick').value);
            const q = parseFloat(mmEl('mmIngQty').value);
            if (!MM_STATE.ready) { // still loading, or the load failed: a line added now would be lost on save
                Alert.show('What this item uses from stock is still loading. Wait a moment; if this stays, close the form and open it again.', 'error');
                return false;
            }
            if (!ing) {
                Alert.show('Choose a stock item first.', 'error');
                return false;
            }
            if (MM_STATE.lines.some(function(l) {
                    return l.ingredient_id === ing.id;
                })) {
                mmEl('mmIngPick').value = '';
                mmEl('mmIngQty').value = '';
                mmIngChosen();
                Alert.show(mmTxt(ing.name) + ' is already added. Change the amount in the list above.', 'error');
                return false;
            }
            if (!(q > 0)) {
                Alert.show('Type how much one sale uses.', 'error');
                return false;
            }
            const nl = mmDraftLine(ing);
            nl.qty = q;
            nl.yield_percent = 0; // 0 = not sent: the server keeps this recipe's existing yield for the line, else 100
            if (nl.entry === 'pieces') {
                if (!mmIsContainer(ing.unit)) nl.entry = 'base';
                else if (!mmPiecesOk(q)) {
                    mmEl('mmIngQty').focus();
                    Alert.show('Type whole pieces (1, 2, 3). A quarter, half or three-quarters of a piece is also fine (tap ¼, ½ or ¾).', 'error');
                    return false;
                } else if (!(mmPer(nl) > 0)) {
                    Alert.show(mmTxt('The number of pieces in one ' + ing.unit + ' of ' + ing.name + ' is not set. Set it in Stock, or choose "' + ing.unit + '" in the unit box.'), 'error');
                    return false;
                }
            } else if (nl.entry === 'small') {
                if (!mmSmallOf(ing.unit)) nl.entry = 'base';
                else if (!mmSmallOk(q)) {
                    mmEl('mmIngQty').focus();
                    Alert.show('Type whole ' + (mmSmallOf(ing.unit) === 'g' ? 'grams' : 'ml') + ', like 250. No decimals.', 'error');
                    return false;
                }
            } else if (mmIsMeasure(nl.entry)) {
                if (!(mmLineBase(nl) > 0)) {
                    mmEl('mmIngQty').focus();
                    Alert.show(mmTxt(ing.name + ': that amount is too small to record, or ' + mmMeasureName(nl.entry) + ' cannot be used for this item. Choose ' + ing.unit + ' in the unit box.'), 'error');
                    return false;
                }
            } else if (nl.entry === 'pack' && !(ing.pack_size > 0)) nl.entry = 'base';
            MM_STATE.lines.push(nl);
            MM_STATE.changed = true;
            mmEl('mmIngPick').value = '';
            mmEl('mmIngQty').value = '';
            mmIngChosen();
            mmStockRender();
            return true;
        }

        async function mmSubmit(e) {
            e.preventDefault();
            if (MM_STATE.busy) return;
            const form = mmEl('mmItemForm');
            const fail = function(msg) {
                if (window.RHFormGuard) RHFormGuard.showError(form, msg); // textContent
                else Alert.show(mmTxt(msg), 'error'); // HTML: names in msg are staff-typed
            };
            if (window.RHFormGuard) RHFormGuard.showError(form, '');
            const invalid = form.querySelector('.rh-input-invalid');
            if (invalid) {
                invalid.focus();
                fail(invalid.validationMessage || 'Fix the highlighted field first.');
                return;
            }
            const name = mmEl('mmName').value.trim();
            if (!name) {
                mmEl('mmName').focus();
                return fail('Item name is required.');
            }
            const cat = mmEl('mmCategory').value;
            if (!cat || (cat === '__new__' && !mmEl('mmNewCategory').value.trim())) {
                mmEl('mmCategory').focus();
                return fail('Pick a category, or type the name of a new one.');
            }
            if (!mmEl('mmFree').checked && !(parseFloat(mmEl('mmPrice').value) > 0)) {
                mmEl('mmPrice').focus();
                return fail('Enter the price (more than 0). For a free item, tick "This item is free".');
            }
            // A stock item still in the box above Add: never lose it silently, never nag when it is already listed.
            const waiting = mmFindIng(mmEl('mmIngPick').value);
            if (waiting) {
                if (MM_STATE.lines.some(function(l) {
                        return l.ingredient_id === waiting.id;
                    })) {
                    mmEl('mmIngPick').value = ''; // already in the list: nothing to add
                    mmEl('mmIngQty').value = '';
                    mmIngChosen();
                } else if (parseFloat(mmEl('mmIngQty').value) > 0) {
                    if (!mmStockAdd()) return; // same checks as the Add button; its message is already showing
                } else {
                    mmEl('mmIngQty').classList.add('mm-need');
                    mmEl('mmIngQty').focus();
                    return fail('Type how much ' + waiting.name + ' one sale uses, or clear the Stock item box.');
                }
            }
            const fd = new FormData(form);
            fd.set('price', mmEl('mmFree').checked ? '0' : mmEl('mmPrice').value);
            if (MM_STATE.ready && MM_STATE.changed) {
                for (let i = 0; i < MM_STATE.lines.length; i++) {
                    const ln = MM_STATE.lines[i];
                    if (!(parseFloat(ln.qty) > 0)) return fail('Type how much ' + ln.name + ' one sale uses, or remove it.');
                    if (ln.entry === 'small' && !mmSmallOk(parseFloat(ln.qty))) return fail(ln.name + ': type whole ' + (mmSmallOf(ln.unit) === 'ml' ? 'ml' : 'grams') + ' (like 250), or choose ' + ln.unit + ' in the unit box.');
                    if (ln.entry === 'pieces' && !mmPiecesOk(parseFloat(ln.qty))) return fail(ln.name + ': type whole pieces (1, 2, 3). A quarter, half or three-quarters of a piece is also fine.');
                    if (mmIsMeasure(ln.entry) && !(mmLineBase(ln) > 0)) return fail(ln.name + ': ' + mmMeasureName(ln.entry) + ' cannot be worked out for this item. Choose ' + ln.unit + ' in the unit box.');
                    if (ln.entry === 'pieces' && !(mmPer(ln) > 0)) return fail(ln.name + ': the number of pieces in one ' + ln.unit + ' is not set. Set it in Stock, or choose \"' + ln.unit + '\" in the unit box.');
                }
                fd.set('recipe_changed', '1');
                fd.set('recipe_lines', JSON.stringify(MM_STATE.lines.map(function(l) {
                    const o = {
                        ingredient_id: l.ingredient_id,
                        quantity: parseFloat(l.qty),
                        unit: mmIsMeasure(l.entry) ? 'measure' : l.entry
                    };
                    // A drink measure is sent as typed ("2" + "shot"); the server works out the stock figure itself.
                    if (mmIsMeasure(l.entry)) o.measure = mmMeasureName(l.entry);
                    // Pieces are sent as typed; the server divides by the stock item's own pieces-in-a-unit and stores 6 decimals.
                    if (l.yield_percent > 0) o.yield_percent = l.yield_percent;
                    return o;
                })));
            }
            const btn = mmEl('mmSaveBtn');
            const label = btn.textContent;
            MM_STATE.busy = true;
            btn.disabled = true;
            btn.textContent = 'Saving…';
            try {
                const r = await fetch(window.location.pathname, {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: fd
                });
                if (!r.ok) throw new Error('HTTP ' + r.status);
                const res = await r.json();
                if (!res.success) {
                    fail(res.message || 'Could not save this item.');
                    return;
                }
                mmCloseItem();
                MM_STATE.ing = null; // stock amounts change after a sale: reload the list next time
                Alert.show(mmTxt(res.message || 'Saved.'), 'success');
                mmRefresh();
            } catch (err) {
                fail('Network error. Please try again.');
            } finally {
                MM_STATE.busy = false;
                btn.disabled = false;
                btn.textContent = label;
            }
        }

        /* ---------- Quick actions ---------- */
        async function mmPost(fields) {
            const fd = new FormData();
            Object.keys(fields).forEach(function(k) {
                fd.append(k, fields[k]);
            });
            fd.append('csrf_token', MM_CSRF);
            const r = await fetch(window.location.pathname, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: fd
            });
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        }

        async function mmToggle(id, tab) {
            const row = mmEl((tab === 'drinks' || tab === 'drink' ? 'drink' : 'food') + '-row-' + id);
            try {
                const res = await mmPost({
                    action: 'toggle_availability',
                    id: id,
                    menu_type: tab,
                    _row_hash: mmRowHashOf(row)
                });
                Alert.show(mmTxt(res.message || 'Done'), res.success ? 'success' : 'error');
                if (res.success && res.row_hash && row) {
                    try {
                        const it = JSON.parse(row.dataset.item);
                        it.row_hash = res.row_hash;
                        it.avail = Number(res.is_available) === 1 ? 1 : 0;
                        row.dataset.item = JSON.stringify(it);
                    } catch (e) {}
                }
                if (res.success) mmRefresh();
            } catch (e) {
                Alert.show('Could not change availability. Please try again.', 'error');
            }
        }

        function mmConfirmDelete(id, tab) {
            const overlay = document.createElement('div');
            overlay.className = 'mm-confirm-overlay';
            overlay.innerHTML =
                '<div class="mm-confirm-card" role="alertdialog" aria-modal="true">' +
                '  <p class="mm-confirm-msg">Delete this menu item?<small>What it uses from stock is removed too. An item that has been sold is hidden instead, so past orders stay readable.</small></p>' +
                '  <div class="mm-confirm-actions">' +
                '    <button type="button" class="btn-action btn-delete mm-confirm-yes">Delete</button>' +
                '    <button type="button" class="btn-action mm-confirm-no">Cancel</button>' +
                '  </div>' +
                '</div>';
            document.body.appendChild(overlay);
            const close = function() {
                if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
            };
            overlay.querySelector('.mm-confirm-yes').addEventListener('click', async function() {
                close();
                try {
                    const res = await mmPost({
                        action: 'delete',
                        id: id,
                        menu_type: tab
                    });
                    Alert.show(mmTxt(res.message || 'Done'), res.success ? 'success' : 'error');
                    if (res.success) mmRefresh();
                } catch (e) {
                    Alert.show('Could not delete. Please try again.', 'error');
                }
            });
            overlay.querySelector('.mm-confirm-no').addEventListener('click', close);
            overlay.addEventListener('click', function(ev) {
                if (ev.target === overlay) close();
            });
        }

        /* ---------- Delete selected / Delete all (administrators with the Clear Stock Data permission only) ---------- */
        /* Rows on the active tab that the search and filters show: the only rows "Delete selected" can send. */
        function mmBulkRows() {
            if (MM_STATE.tab === 'room-service') return [];
            return Array.prototype.slice.call(document.querySelectorAll('#' + MM_STATE.tab + '-tab .mm-row:not(.mm-hide)')).filter(function(tr) {
                return !tr.closest('.mm-cathide'); // a category the Drinks buttons hide
            });
        }

        function mmBulkSync() {
            const bar = mmEl('mmBulk');
            if (!bar) return;
            // A ticked row that is now hidden or on another tab is never moved or deleted: untick it so the count is honest.
            document.querySelectorAll('#mmResults .mm-sel:checked').forEach(function(cb) {
                const tr = cb.closest('.mm-row');
                if (!tr || tr.classList.contains('mm-hide') || tr.closest('.mm-cathide') || tr.dataset.tab !== MM_STATE.tab) cb.checked = false;
            });
            // The bar shows only where rows can be ticked (never on Room service).
            bar.hidden = MM_STATE.tab === 'room-service' || !document.querySelector('#' + MM_STATE.tab + '-tab .mm-sel');
            const rows = mmBulkRows();
            let n = 0;
            rows.forEach(function(tr) {
                const cb = tr.querySelector('.mm-sel');
                if (cb && cb.checked) n++;
            });
            mmEl('mmBulkN').textContent = n + ' selected';
            if (mmEl('mmBulkDel')) {
                mmEl('mmBulkDel').disabled = n === 0;
                mmEl('mmBulkDel').textContent = n > 0 ? 'Delete selected (' + n + ')' : 'Delete selected';
            }
            mmEl('mmMoveBtn').disabled = n === 0 || MM_STATE.moving === true;
            mmEl('mmMoveBtn').textContent = n > 0 ? 'Move ' + n : 'Move';
            const all = mmEl('mmSelAll');
            all.checked = rows.length > 0 && n === rows.length;
            all.indeterminate = n > 0 && n < rows.length;
            all.disabled = rows.length === 0;
            document.querySelectorAll('#mmResults .category-section').forEach(function(sec) {
                const head = sec.querySelector('.mm-sel-cat');
                if (!head) return;
                const vis = sec.querySelectorAll('.mm-row:not(.mm-hide) .mm-sel');
                let c = 0;
                vis.forEach(function(cb) {
                    if (cb.checked) c++;
                });
                head.checked = vis.length > 0 && c === vis.length;
                head.indeterminate = c > 0 && c < vis.length;
            });
            if (mmEl('mmDelAll')) mmEl('mmDelAll').disabled = document.querySelectorAll('#mmResults .mm-row').length === 0;
        }

        /* ---------- Move selected to category ---------- */
        function mmMoveFill() {
            const sel = mmEl('mmMoveCat');
            if (!sel) return;
            const tab = MM_STATE.tab === 'food' ? 'food' : 'drinks';
            const keep = sel.dataset.tab === tab ? sel.value : '';
            sel.innerHTML = '';
            const first = document.createElement('option');
            first.value = '';
            first.textContent = 'Choose a category';
            sel.appendChild(first);
            (MM_CATS[tab] || []).forEach(function(c) {
                const o = document.createElement('option');
                o.value = c;
                o.textContent = c;
                sel.appendChild(o);
            });
            const n = document.createElement('option');
            n.value = '__new__';
            n.textContent = 'New category…';
            sel.appendChild(n);
            sel.dataset.tab = tab;
            sel.value = keep;
            if (sel.value !== keep) sel.value = '';
            mmEl('mmMoveNew').hidden = sel.value !== '__new__';
        }

        async function mmBulkMove() {
            const ids = [];
            mmBulkRows().forEach(function(tr) {
                const cb = tr.querySelector('.mm-sel');
                if (cb && cb.checked) ids.push(cb.value);
            });
            if (!ids.length || MM_STATE.moving) return;
            const sel = mmEl('mmMoveCat');
            const nw = mmEl('mmMoveNew');
            if (!sel.value || (sel.value === '__new__' && !nw.value.trim())) {
                Alert.show('Choose the category to move to, or type the name of a new one.', 'error');
                (sel.value === '__new__' ? nw : sel).focus();
                return;
            }
            const fd = new FormData();
            fd.append('action', 'menu_move_category');
            fd.append('menu_type', MM_STATE.tab);
            fd.append('category', sel.value);
            if (sel.value === '__new__') fd.append('new_category', nw.value.trim());
            ids.forEach(function(id) {
                fd.append('ids[]', id);
            });
            const btn = mmEl('mmMoveBtn');
            MM_STATE.moving = true;
            btn.disabled = true;
            btn.textContent = 'Moving…';
            try {
                const res = await mmBulkPost(fd);
                Alert.show(mmTxt(res.message || 'Done'), res.success ? 'success' : 'error');
                if (res.success) {
                    nw.value = '';
                    sel.value = '';
                    nw.hidden = true;
                    await mmRefresh();
                }
            } catch (e) {
                Alert.show('The move could not finish. The list has been reloaded to show what changed.', 'error');
                await mmRefresh();
            } finally {
                MM_STATE.moving = false;
                mmBulkSync();
            }
        }

        function mmBulkWire() {
            if (!mmEl('mmBulk')) return;
            mmEl('mmSelAll').addEventListener('change', function() {
                const on = this.checked;
                mmBulkRows().forEach(function(tr) {
                    const cb = tr.querySelector('.mm-sel');
                    if (cb) cb.checked = on;
                });
                mmBulkSync();
            });
            // One listener on the results area: the tab HTML is replaced after every save (mmRefresh).
            mmEl('mmResults').addEventListener('change', function(ev) {
                const t = ev.target;
                if (!t || !t.classList) return;
                if (t.classList.contains('mm-sel-cat')) {
                    const sec = t.closest('.category-section');
                    if (sec) sec.querySelectorAll('.mm-row:not(.mm-hide) .mm-sel').forEach(function(cb) {
                        cb.checked = t.checked;
                    });
                    mmBulkSync();
                } else if (t.classList.contains('mm-sel')) {
                    mmBulkSync();
                }
            });
        }

        /* Posts and reads the JSON answer even when it is a refusal (403), so the plain reason reaches the user. */
        async function mmBulkPost(fd) {
            fd.append('csrf_token', MM_CSRF);
            const r = await fetch(window.location.pathname, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: fd
            });
            let res = null;
            try {
                res = await r.json();
            } catch (e) {
                res = null;
            }
            if (!res) throw new Error('HTTP ' + r.status);
            return res;
        }

        function mmBulkOverlay(inner) {
            const overlay = document.createElement('div');
            overlay.className = 'mm-confirm-overlay';
            overlay.innerHTML = '<div class="mm-confirm-card mm-bulk-card" role="alertdialog" aria-modal="true">' + inner + '</div>';
            document.body.appendChild(overlay);
            let busy = false;
            const onKey = function(ev) {
                if (ev.key === 'Escape' && !busy) close();
            };
            const close = function() {
                if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
                document.removeEventListener('keydown', onKey);
            };
            document.addEventListener('keydown', onKey);
            overlay.addEventListener('click', function(ev) {
                if (ev.target === overlay && !busy) close();
            });
            overlay.querySelector('.mm-confirm-no').addEventListener('click', function() {
                if (!busy) close();
            });
            return {
                el: overlay,
                close: close,
                busy: function() {
                    busy = true;
                    overlay.querySelectorAll('button, input').forEach(function(b) {
                        b.disabled = true;
                    });
                }
            };
        }

        async function mmBulkSend(box, fd) {
            box.busy();
            const yes = box.el.querySelector('.mm-confirm-yes');
            if (yes) yes.textContent = 'Deleting…';
            try {
                const res = await mmBulkPost(fd);
                box.close();
                Alert.show(mmTxt(res.message || 'Done'), res.success ? 'success' : 'error');
                if (res.success) mmRefresh();
            } catch (e) {
                box.close();
                Alert.show('The delete could not finish. The list has been reloaded to show what changed.', 'error');
                mmRefresh();
            }
        }

        function mmBulkDelete() {
            const ids = [];
            mmBulkRows().forEach(function(tr) {
                const cb = tr.querySelector('.mm-sel');
                if (cb && cb.checked) ids.push(cb.value);
            });
            if (!ids.length) return;
            const kind = MM_STATE.tab === 'food' ? 'food' : 'drink';
            const box = mmBulkOverlay(
                '<p class="mm-confirm-msg">Delete ' + ids.length + ' selected ' + kind + ' item' + (ids.length === 1 ? '' : 's') + '?' +
                '<small>What they use from stock is removed too. Items that have been sold are hidden instead, so past orders stay readable. Items on an open order are left alone.</small></p>' +
                '<div class="mm-confirm-actions">' +
                '  <button type="button" class="btn-action btn-delete mm-confirm-yes">Delete ' + ids.length + '</button>' +
                '  <button type="button" class="btn-action mm-confirm-no">Cancel</button>' +
                '</div>');
            box.el.querySelector('.mm-confirm-yes').addEventListener('click', function() {
                const fd = new FormData();
                fd.append('action', 'menu_bulk_delete');
                fd.append('menu_type', MM_STATE.tab);
                ids.forEach(function(id) {
                    fd.append('ids[]', id);
                });
                mmBulkSend(box, fd);
            });
        }

        function mmDeleteAll() {
            const nFood = document.querySelectorAll('#food-tab .mm-row').length;
            const nDrinks = document.querySelectorAll('#drinks-tab .mm-row').length;
            const cur = MM_STATE.tab;
            const opt = function(val, label, n) {
                return '<label class="mm-checkbox-line"><input type="radio" name="mmDelScope" value="' + val + '"' +
                    (val === cur && n > 0 ? ' checked' : '') + (n === 0 ? ' disabled' : '') + '> <span>' + label + ' (' + n + ' item' + (n === 1 ? '' : 's') + ')</span></label>';
            };
            const box = mmBulkOverlay(
                '<p class="mm-confirm-msg">Delete all menu items?' +
                '<small>Every item in the menu you choose, including items your search or filters hide. What they use from stock is removed too. Items that have been sold are hidden instead; items on an open order are left alone. This cannot be undone.</small></p>' +
                '<div class="mm-bulk-scope" role="radiogroup" aria-label="Which menu">' + opt('food', 'Food menu', nFood) + opt('drinks', 'Drinks menu', nDrinks) + opt('both', 'Food and drinks', nFood + nDrinks) + '</div>' +
                '<label class="mm-bulk-type" for="mmDelAllText">Type DELETE to confirm</label>' +
                '<input type="text" id="mmDelAllText" class="mm-bulk-input" autocomplete="off" spellcheck="false">' +
                '<div class="mm-confirm-actions">' +
                '  <button type="button" class="btn-action btn-delete mm-confirm-yes" disabled>Delete all</button>' +
                '  <button type="button" class="btn-action mm-confirm-no">Cancel</button>' +
                '</div>');
            const yes = box.el.querySelector('.mm-confirm-yes');
            const txt = box.el.querySelector('#mmDelAllText');
            const scope = function() {
                const r = box.el.querySelector('input[name="mmDelScope"]:checked');
                return r ? r.value : '';
            };
            const sync = function() {
                yes.disabled = !(txt.value.trim() === 'DELETE' && scope() !== '');
            };
            txt.addEventListener('input', sync);
            box.el.addEventListener('change', sync);
            txt.focus();
            yes.addEventListener('click', function() {
                if (yes.disabled) return;
                const fd = new FormData();
                fd.append('action', 'menu_delete_all');
                fd.append('scope', scope());
                fd.append('confirm_text', txt.value.trim());
                mmBulkSend(box, fd);
            });
        }

        /* Re-read the lists from the server and keep the search and filters as they are. */
        function mmRefresh() {
            return fetch(window.location.pathname + '?tab=' + MM_STATE.tab, {
                    credentials: 'same-origin'
                })
                .then(function(r) {
                    return r.text();
                })
                .then(function(html) {
                    const doc = new DOMParser().parseFromString(html, 'text/html');
                    ['food-tab', 'drinks-tab', 'room-service-tab'].forEach(function(id) {
                        const next = doc.getElementById(id);
                        const cur = mmEl(id);
                        if (next && cur) cur.innerHTML = next.innerHTML;
                    });
                    const nextCat = doc.getElementById('mmCatFilter');
                    if (nextCat) {
                        mmEl('mmCatFilter').innerHTML = nextCat.innerHTML;
                        mmEl('mmCatFilter').value = MM_FILTER.cat;
                        if (mmEl('mmCatFilter').value !== MM_FILTER.cat) MM_FILTER.cat = '';
                    }
                    mmReadCats(doc);
                    mmMoveFill();
                    mmInitDrag();
                    mmWireNameChecks();
                    mmRsFilter(MM_STATE.rsFilter); // re-marks the new Room service buttons, then applies the filters
                    mmShowDrinkCat(MM_STATE.drinkCat, false); // a category that no longer exists falls back to All
                    mmGridResync(); // the sheet view takes the new rows and hashes (never over unsaved grid edits)
                }).catch(function() {});
        }

        /* ---------- Drag to reorder rows inside a category (off while a filter is on) ---------- */
        function mmInitDrag() {
            document.querySelectorAll('.menu-table tbody').forEach(function(tbody) {
                let dragging = null;
                tbody.querySelectorAll('tr').forEach(function(row) {
                    const handle = row.querySelector('.drag-handle');
                    if (!handle) return;
                    handle.addEventListener('mousedown', function() {
                        row.setAttribute('draggable', 'true');
                    });
                    handle.addEventListener('mouseup', function() {
                        row.setAttribute('draggable', 'false');
                    });
                    row.addEventListener('dragstart', function(e) {
                        dragging = row;
                        row.classList.add('drag-dragging');
                        e.dataTransfer.effectAllowed = 'move';
                    });
                    row.addEventListener('dragend', function() {
                        row.classList.remove('drag-dragging');
                        tbody.querySelectorAll('tr').forEach(function(r) {
                            r.classList.remove('drag-over');
                        });
                        row.setAttribute('draggable', 'false');
                        dragging = null;
                        mmSaveOrder(tbody);
                    });
                    row.addEventListener('dragover', function(e) {
                        e.preventDefault();
                        if (dragging && dragging !== row) {
                            tbody.querySelectorAll('tr').forEach(function(r) {
                                r.classList.remove('drag-over');
                            });
                            row.classList.add('drag-over');
                            const rect = row.getBoundingClientRect();
                            if (e.clientY < rect.top + rect.height / 2) {
                                tbody.insertBefore(dragging, row);
                            } else {
                                tbody.insertBefore(dragging, row.nextSibling);
                            }
                        }
                    });
                });
            });
        }

        function mmSaveOrder(tbody) {
            const rows = Array.from(tbody.querySelectorAll('tr'));
            const tc = tbody.closest('.tab-content');
            const fd = new FormData();
            fd.append('action', 'reorder_items');
            fd.append('menu_type', tc && tc.id === 'drinks-tab' ? 'drinks' : 'food');
            rows.forEach(function(row) {
                const m = row.id.match(/^(?:food|drink)-row-(\d+)$/);
                if (m) fd.append('ids[]', m[1]);
            });
            fd.append('csrf_token', MM_CSRF);
            fetch(window.location.pathname, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: fd
            }).catch(function() {});
        }

        /* ---------- New stock item (small helper form) ---------- */
        function openIngredientModal() {
            mmEl('ig-name').value = mmEl('mmIngSearch').value.trim();
            mmEl('ig-category').value = 'General';
            mmEl('ig-unit').value = 'each';
            mmEl('ig-cost').value = 0;
            mmEl('ig-yield').value = 100;
            mmEl('ingredientModal').classList.add('open');
            setTimeout(function() {
                mmEl('ig-name').focus();
            }, 50);
        }

        function closeIngredientModal() {
            mmEl('ingredientModal').classList.remove('open');
        }

        async function saveNewIngredient() {
            const name = mmEl('ig-name').value.trim();
            if (!name) {
                Alert.show('Type a name for the stock item.', 'error');
                return;
            }
            const fd = new FormData();
            fd.append('action', 'add_ingredient');
            fd.append('name', name);
            fd.append('category', mmEl('ig-category').value.trim() || 'General');
            fd.append('unit', mmEl('ig-unit').value);
            fd.append('cost_per_unit', mmEl('ig-cost').value || 0);
            fd.append('yield_percent', mmEl('ig-yield').value || 100);
            fd.append('csrf_token', MM_CSRF);
            try {
                const res = await fetch(MM_RECIPE_API, {
                    method: 'POST',
                    body: fd
                });
                const data = await res.json();
                if (!data.ok) throw new Error(data.error);
                MM_STATE.ing = null;
                const list = await mmLoadIngredients();
                const madeId = parseInt(data.id, 10);
                const made = list.find(function(i) {
                    return i.id === madeId;
                });
                if (made) {
                    mmEl('mmIngCat').value = '';
                    mmEl('mmIngSearch').value = '';
                    mmIngRenderPicker();
                    mmEl('mmIngPick').value = String(made.id);
                    mmIngChosen();
                }
                Alert.show(data.reused ? 'That stock item is already there. It is picked for you.' : 'Stock item added and picked. Type how much one sale uses.', 'success');
                closeIngredientModal();
            } catch (e) {
                Alert.show('Could not add the stock item: ' + mmTxt(e.message), 'error');
            }
        }

        /* ---------- Wiring ---------- */
        function mmWireNameChecks() {
            if (!window.RHFormGuard) return;
            RHFormGuard.watch(mmEl('mmName'), function() {
                const ed = MM_STATE.editing;
                const cat = mmEl('mmCategory').value === '__new__' ? mmEl('mmNewCategory').value : mmEl('mmCategory').value;
                return {
                    form: mmEl('mmType').value === 'drinks' ? 'menu_drink' : 'menu_food',
                    excludeId: ed ? ed.id : 0,
                    params: {
                        category: cat
                    }
                };
            }, [mmEl('mmCategory')]);
            RHFormGuard.watch(mmEl('mmBarcode'), function() {
                const ed = MM_STATE.editing;
                return {
                    form: 'menu_item_barcode',
                    excludeId: ed && ed.pos_id ? ed.pos_id : 0
                };
            });
        }

        function mmInit() {
            mmBulkWire();
            mmReadCats(document);
            mmMoveFill();
            mmEl('mmMoveCat').addEventListener('change', function() {
                const isNew = this.value === '__new__';
                mmEl('mmMoveNew').hidden = !isNew;
                if (isNew) mmEl('mmMoveNew').focus();
            });
            mmEl('mmMoveNew').addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    mmBulkMove();
                }
            });
            mmInitFilters();
            mmInitDrag();
            mmWireNameChecks();
            mmEl('mmItemForm').addEventListener('submit', mmSubmit);
            mmEl('mmFree').addEventListener('change', mmSyncFree);
            mmEl('mmPrice').addEventListener('input', mmStockTotals);
            mmEl('mmCategory').addEventListener('change', function() {
                const isNew = this.value === '__new__';
                mmEl('mmNewCategory').hidden = !isNew;
                if (isNew) mmEl('mmNewCategory').focus();
            });
            mmEl('mmIngPick').addEventListener('change', mmIngChosen);
            mmEl('mmIngCat').addEventListener('change', mmIngRenderPicker);
            mmEl('mmIngSearch').addEventListener('input', function() {
                MM_LIVE.open = true;
                mmIngRenderPicker();
            });
            mmEl('mmIngSearch').addEventListener('keydown', mmLiveKey);
            mmEl('mmIngLive').addEventListener('mousedown', function(e) {
                e.preventDefault(); // keep the cursor in the Search box while a row is tapped
            });
            mmEl('mmIngLive').addEventListener('click', function(e) {
                const li = e.target.closest ? e.target.closest('[role="option"]') : null;
                if (li) mmLivePick(li.getAttribute('data-id'));
            });
            mmEl('mmIngLive').addEventListener('mousemove', function(e) {
                const li = e.target.closest ? e.target.closest('[role="option"]') : null;
                if (li && Number(li.getAttribute('data-i')) !== MM_LIVE.idx) {
                    MM_LIVE.idx = Number(li.getAttribute('data-i'));
                    mmLivePaint();
                }
            });
            document.addEventListener('mousedown', mmLiveOutside);
            document.addEventListener('focusin', mmLiveOutside);
            mmEl('mmIngQty').addEventListener('input', function() {
                mmEl('mmIngQty').classList.remove('mm-need');
                mmPiecesGuard(mmEl('mmIngQty'), mmEl('mmIngUnit').value);
                mmIngLive();
            });
            mmEl('mmIngUnit').addEventListener('change', function() {
                const q = mmEl('mmIngQty');
                const pk = mmFindIng(mmEl('mmIngPick').value);
                const now = mmEl('mmIngUnit').value;
                if (pk) q.value = mmKeepAmount(MM_STATE.draftUnit || 'base', now, q.value, pk);
                MM_STATE.draftUnit = now;
                mmQtyMode(q, now, pk ? pk.unit : '');
                if (now === 'pieces' || now === 'small') mmPiecesGuard(q, now);
                // Never type an amount for the person: an amount with no clean form in the new unit stays empty and is marked.
                q.classList.toggle('mm-need', (now === 'pieces' || now === 'small') && !(parseFloat(q.value) > 0));
                mmIngLive();
            });
            mmWireTools(mmEl('mmIngTools'), mmEl('mmIngQty'));
            mmEl('mmIngQty').addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    mmStockAdd();
                }
            });
            // Close a form when its dark backdrop is clicked.
            document.querySelectorAll('.mm-modal').forEach(function(m) {
                m.addEventListener('click', function(e) {
                    if (e.target === this) {
                        this.classList.remove('open');
                        document.body.style.overflow = '';
                    }
                });
            });
            if (window.RHFormGuard) RHFormGuard.guardSubmit(mmEl('mmItemForm'), {
                busy: false
            }); // saving is AJAX with its own busy button
        }

        /* ============================================================
           Sheet view (SHEET_VIEW_PLAN S3): the Food and Drinks tabs as a grid at 768px and wider, one "Grid view /
           List view" switch per tab (kept per browser). The grid only collects changes: Save shows the "check your
           changes" list, and only its Save posts grid_save (one transaction, all or none, the Edit form's rules on
           the server). Phones and List view keep the list above. If the grid cannot start, the list stays.
           ============================================================ */
        const MM_GRID = { food: null, drinks: null };
        const MM_STATION_LABELS = <?= json_encode($stationLabels) ?>;
        const MM_GRID_BOOLS = { is_available: true, show_pos: true, show_room_service: true };

        /* A price as a plain 2-decimal string ("8500.00"; '' when blank), so 8500, "8500" and "8500.00" compare equal. */
        function mmGridMoney(v) {
            if (v === null || v === undefined || String(v).trim() === '') return '';
            const x = Number(String(v).replace(/,/g, ''));
            return isFinite(x) ? x.toFixed(2) : String(v);
        }

        function mmGridYes(v) {
            return v === true || v === 1 || v === '1' || /^(yes|true)$/i.test(String(v));
        }

        /* One cell value in the shape the server compares: price -> "8500.00", on/off -> 1 / 0, text -> string. */
        function mmGridNorm(key, v) {
            if (key === 'price') return mmGridMoney(v);
            if (MM_GRID_BOOLS[key]) return mmGridYes(v) ? 1 : 0;
            return v === null || v === undefined ? '' : String(v);
        }

        /* The rows of one tab, read from the list's own data-item (the same data the Edit form opens with). */
        function mmGridRowsFor(tab) {
            const rows = [];
            const meta = {};
            document.querySelectorAll('#' + tab + '-tab tr.mm-row[data-item]').forEach(function(tr) {
                let it = null;
                try {
                    it = JSON.parse(tr.dataset.item);
                } catch (e) {
                    it = null;
                }
                if (!it || !it.id || meta[it.id]) return;
                meta[it.id] = { hash: String(it.row_hash || ''), item: it };
                rows.push({
                    id: it.id,
                    cells: {
                        name: it.name, category: it.category, price: it.price, is_available: mmGridYes(it.avail),
                        station: it.station, show_pos: mmGridYes(it.show_pos), show_room_service: mmGridYes(it.show_rs)
                    }
                });
            });
            return { rows: rows, meta: meta };
        }

        function mmGridColumns(tab, rows) {
            const seen = {};
            const cats = [];
            (MM_CATS[tab] || []).concat(rows.map(function(r) { return r.cells.category; })).forEach(function(c) {
                c = c === null || c === undefined ? '' : String(c);
                if (c !== '' && !seen[c]) {
                    seen[c] = true;
                    cats.push({ value: c, label: c });
                }
            });
            const stations = Object.keys(MM_STATION_LABELS).map(function(k) { return { value: k, label: MM_STATION_LABELS[k] }; });
            const menu = tab === 'food' ? 'food' : 'drinks';
            return [
                { key: 'name', label: 'Name', type: 'text', width: 200, maxLength: 200,
                    help: 'The item name guests and the till see. Double-click a name to open the full Edit form (description, tags, barcode, what it uses from stock).' },
                { key: 'category', label: 'Category', type: 'select', options: cats, filter: true,
                    help: 'The ' + menu + ' menu section the item is listed under. A new category is added in the Edit form.' },
                { key: 'price', label: 'Price (' + MM_CURRENCY + ')', type: 'money', min: 0, max: 99999999, step: 0.01,
                    help: 'What one sells for, with VAT, on the website, the till and room service. More than 0; a free item is set in the Edit form. Every price change is kept old -> new in System Logs with who made it.' },
                { key: 'is_available', label: 'Available', type: 'bool', filter: true,
                    help: 'Yes = it can be ordered now. No = shown as not available on the website and not offered on the till.' },
                { key: 'station', label: 'Station', type: 'select', options: stations, filter: true,
                    help: 'Which screen gets the order to make it: Kitchen, Bar or Coffee bar.' },
                { key: 'show_pos', label: 'Show on till', type: 'bool', filter: true,
                    help: 'Yes = staff can sell it on the till (POS).' },
                { key: 'show_room_service', label: 'Show on room service', type: 'bool', filter: true,
                    help: 'Yes = guests can order it from room service.' }
            ];
        }

        function mmGridNote(tab, text) {
            const st = MM_GRID[tab];
            if (!st || !st.note) return;
            st.note.textContent = text || '';
            st.note.hidden = !text;
        }

        function mmGridCreate(tab) {
            const st = MM_GRID[tab];
            const data = mmGridRowsFor(tab);
            const g = window.RhSheetGrid.create(st.host, {
                columns: mmGridColumns(tab, data.rows),
                rows: data.rows,
                rowLabelKey: 'name',
                readOnly: MM_VIEW_ONLY,
                onSave: MM_VIEW_ONLY ? undefined : function(changes) { return mmGridSave(tab, changes); },
                label: tab === 'food' ? 'Food menu' : 'Drinks menu'
            });
            st.grid = g;
            st.meta = data.meta;
            const hint = document.createElement('span');
            hint.className = 'mm-grid-hint';
            hint.textContent = MM_VIEW_ONLY ? 'View only: nothing can be changed here.' : 'Double-click a name to open its Edit form.';
            g.toolbar.appendChild(hint);
            const note = document.createElement('span');
            note.className = 'mm-grid-note';
            note.setAttribute('role', 'status');
            note.hidden = true;
            g.toolbar.appendChild(note);
            st.note = note;
            // Double-click on a name opens the Edit form (capture: before the grid's own edit-in-place). Typing or F2 still edits the name here.
            st.host.addEventListener('dblclick', function(e) { mmGridOpen(tab, e); }, true);
        }

        /* Which item a name cell is: its name and category as the grid shows them now (unsaved edits included). */
        function mmGridOpen(tab, e) {
            const td = e.target && e.target.closest ? e.target.closest('td.rh-sheet__cell[data-key="name"]') : null;
            const st = MM_GRID[tab];
            if (!td || !st || !st.grid) return;
            e.stopPropagation();
            e.preventDefault();
            const catTd = td.parentNode ? td.parentNode.querySelector('td[data-key="category"]') : null;
            const name = td.textContent;
            const cat = catTd ? catTd.textContent : null;
            const now = {};
            Object.keys(st.meta).forEach(function(id) {
                now[id] = { name: String(st.meta[id].item.name), category: String(st.meta[id].item.category) };
            });
            st.grid.getChanges().forEach(function(c) {
                if (now[c.id] && (c.key === 'name' || c.key === 'category')) now[c.id][c.key] = c.new === null || c.new === undefined ? '' : String(c.new);
            });
            const hits = Object.keys(now).filter(function(id) {
                return now[id].name === name && (cat === null || now[id].category === cat);
            });
            if (hits.length !== 1) {
                mmGridNote(tab, 'Could not tell which item that is: switch to List view to open it.');
                return;
            }
            mmGridNote(tab, '');
            let it = st.meta[hits[0]].item;
            const tr = document.getElementById((tab === 'food' ? 'food' : 'drink') + '-row-' + hits[0]);
            if (tr && tr.dataset.item) {
                try {
                    it = JSON.parse(tr.dataset.item);
                } catch (err) {}
            }
            mmOpenItem('update', it.type, it);
        }

        /* Grid Save: the review list first (prices first, big moves marked); only its Save posts the changes. */
        function mmGridSave(tab, changes) {
            const st = MM_GRID[tab];
            const byId = {};
            const review = [];
            const yesNo = function(v) { return v === 1 ? 'Yes' : 'No'; };
            const stationName = function(v) { return MM_STATION_LABELS[v] || v; };
            changes.forEach(function(c) {
                const o = mmGridNorm(c.key, c.old);
                const n = mmGridNorm(c.key, c.new);
                if (o === n) return; // 8500 -> "8500.00" is not a change
                if (!byId[c.id]) byId[c.id] = { id: Number(c.id), hash: st.meta[c.id] ? st.meta[c.id].hash : '', set: {} };
                byId[c.id].set[c.key] = MM_GRID_BOOLS[c.key] ? n === 1 : n;
                review.push({
                    item: c.item, field: c.field,
                    old: MM_GRID_BOOLS[c.key] ? yesNo(o) : (c.key === 'station' ? stationName(o) : o),
                    new: MM_GRID_BOOLS[c.key] ? yesNo(n) : (c.key === 'station' ? stationName(n) : n),
                    kind: c.key === 'price' ? 'money' : 'text'
                });
            });
            const rows = Object.keys(byId).map(function(k) { return byId[k]; });
            if (!rows.length) return Promise.resolve(true);
            return new Promise(function(resolve) {
                window.RhSheetReview.open({
                    title: 'Check your ' + (tab === 'food' ? 'food' : 'drinks') + ' menu changes',
                    changes: review,
                    onConfirm: function() {
                        const fd = new FormData();
                        fd.append('action', 'grid_save');
                        fd.append('menu_type', tab);
                        fd.append('rows', JSON.stringify(rows));
                        fd.append('csrf_token', MM_CSRF);
                        return fetch(window.location.pathname, {
                                method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }
                            })
                            .then(function(r) {
                                return r.json().catch(function() {
                                    return { success: false, message: 'The server did not answer clearly. Reload the page and check the items' };
                                });
                            }, function() {
                                throw new Error('No connection to the server. Check the network and try again');
                            })
                            .then(function(j) {
                                if (!j || !j.success) {
                                    const m = String((j && j.message) || '').replace(/^Nothing was saved\.\s*/, '').replace(/\.\s*$/, '');
                                    throw new Error(m || 'please try again');
                                }
                                const h = j.hashes || {};
                                Object.keys(h).forEach(function(id) {
                                    if (st.meta[id]) st.meta[id].hash = String(h[id]);
                                });
                                resolve(true);
                                mmRefresh(); // the list (and the grid, once it has no unsaved edits) takes the saved rows
                                return true;
                            });
                    },
                    onCancel: function() { resolve(false); }
                });
            });
        }

        /* After the list is re-read: give the grids the new rows and hashes, never over unsaved grid edits. */
        function mmGridResync() {
            ['food', 'drinks'].forEach(function(tab) {
                const st = MM_GRID[tab];
                if (!st || !st.grid) return;
                if (st.grid.getChanges().length) return; // its next save refreshes it
                const d = mmGridRowsFor(tab);
                st.meta = d.meta;
                st.grid.setRows(d.rows);
            });
        }

        /* The "also open right now" box sits in the shown grid's toolbar (warning only); none in List view. */
        function mmGridPresence(tab) {
            const key = tab === 'food' ? 'menu-food' : (tab === 'drinks' ? 'menu-drink' : '');
            document.querySelectorAll('.mm-grid-presence').forEach(function(n) {
                if (n.getAttribute('data-key') !== key) n.parentNode.removeChild(n);
            });
            if (key && MM_GRID[tab] && MM_GRID[tab].grid && !MM_GRID[tab].grid.toolbar.querySelector('.mm-grid-presence')) {
                const box = document.createElement('div');
                box.className = 'cb-presence mm-grid-presence';
                box.setAttribute('data-edit-presence', '');
                box.setAttribute('data-key', key);
                box.setAttribute('data-id', tab === 'food' ? '1' : '2');
                box.setAttribute('data-endpoint', 'api/presence.php');
                box.setAttribute('role', 'status');
                box.setAttribute('aria-live', 'polite');
                box.hidden = true;
                const title = document.createElement('strong');
                title.className = 'cb-presence__title';
                title.textContent = 'Also open right now';
                box.appendChild(title);
                const ul = document.createElement('ul');
                ul.className = 'cb-presence__list';
                box.appendChild(ul);
                MM_GRID[tab].grid.toolbar.appendChild(box);
            }
            if (window.RHEditPresence) window.RHEditPresence.refresh();
        }

        /* Show the active tab's grid or list (called by switchTab, the switches and boot). */
        function mmGridApply() {
            if (!MM_GRID.food && !MM_GRID.drinks) return;
            const active = MM_STATE.tab;
            let on = '';
            ['food', 'drinks'].forEach(function(tab) {
                const st = MM_GRID[tab];
                if (!st) return;
                st.slot.hidden = tab !== active || st.failed;
                const show = tab === active && st.want && !!st.grid;
                st.host.hidden = !show;
                if (show) on = tab;
            });
            mmEl('mmViewBar').hidden = active === 'room-service';
            const root = document.querySelector('.mm-restaurant');
            if (root) {
                if (on) root.setAttribute('data-mm-grid', on);
                else root.removeAttribute('data-mm-grid');
            }
            mmGridPresence(on);
        }

        function mmGridMode(tab, on) {
            const st = MM_GRID[tab];
            if (!st) return;
            if (!st.host.isConnected) { // the page was left (in-app navigation): this switch is an old one
                if (st.sw) st.sw.destroy();
                return;
            }
            st.want = !!on;
            if (st.want && !st.grid && !st.failed) {
                try {
                    mmGridCreate(tab);
                } catch (e) {
                    st.failed = true; // the list stays, the switch goes
                    st.grid = null;
                    st.host.textContent = '';
                    if (window.console) console.error('Menu grid could not start:', e);
                }
            }
            if (st.failed) st.want = false;
            mmGridApply();
        }

        function mmGridBoot() {
            const bar = mmEl('mmViewBar');
            if (!bar || !window.RhSheetGrid || !window.RhSheetReview) return; // no grid script: the list as before
            if (bar.hasAttribute('data-booted')) return; // once per page (a second run of this script must not add a second switch)
            bar.setAttribute('data-booted', '1');
            ['food', 'drinks'].forEach(function(tab) {
                const slot = document.createElement('span');
                slot.className = 'mm-viewbar__slot';
                slot.setAttribute('data-view-tab', tab);
                bar.appendChild(slot);
                MM_GRID[tab] = {
                    slot: slot, host: mmEl(tab === 'food' ? 'mmGridFood' : 'mmGridDrinks'),
                    grid: null, meta: {}, want: false, failed: false, sw: null, note: null
                };
                try {
                    MM_GRID[tab].sw = window.RhSheetGrid.viewSwitch('rh-menu-view-' + tab, {
                        onGrid: function() { mmGridMode(tab, true); },
                        onList: function() { mmGridMode(tab, false); }
                    });
                    slot.appendChild(MM_GRID[tab].sw.el);
                } catch (e) {
                    MM_GRID[tab].failed = true;
                }
            });
            mmGridApply();
        }

        mmInit();
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mmGridBoot, { once: true }); // after the footer scripts (right-click menu)
        else mmGridBoot();
    </script>

    <?php /* Modals sit before the footer: admin-footer.php closes #rh-admin-page, and the admin SPA
       only swaps that container, so markup printed after it is lost on in-place navigation. */ ?>
    <?php if ($fb_menu_posting_on): ?>
        <!-- Facebook Menu Item Share Modal — two-column with live preview -->
        <div class="modal-overlay" id="fbMenuModal" style="display:none;" onclick="if(event.target===this)closeFbMenuModal()">
            <div class="modal-content" style="max-width:760px;">
                <div class="modal-header">
                    <h3 id="fbMenuTitle"><i class="fab fa-facebook-f"></i> Feature on Facebook</h3>
                    <button class="modal-close" type="button" aria-label="Close" onclick="closeFbMenuModal()">&times;</button>
                </div>
                <div class="modal-body" style="display:grid;grid-template-columns:1fr 1fr;gap:20px;">
                    <!-- Left: compose -->
                    <div>
                        <label style="font-weight:600;font-size:13px;display:block;margin-bottom:6px;">Caption</label>
                        <textarea id="fbMenuCaption" class="form-control" rows="9" style="font-size:13px;line-height:1.6;resize:vertical;" oninput="_fbMenuUpdatePreview()"></textarea>
                        <div style="font-size:11px;color:#6b7280;margin-top:4px;text-align:right;"><span id="fbMenuCharCount">0</span> characters</div>
                        <div class="admin-modal-feedback" id="fbMenuFeedback"></div>
                    </div>
                    <!-- Right: live preview -->
                    <div>
                        <label style="font-weight:600;font-size:13px;display:block;margin-bottom:6px;">Live Preview</label>
                        <div style="border:1.5px solid #dde3f0;border-radius:10px;overflow:hidden;background:#fff;font-family:Helvetica,Arial,sans-serif;font-size:13px;">
                            <div style="display:flex;align-items:center;gap:10px;padding:10px 12px;border-bottom:1px solid #f0f2f5;">
                                <div style="width:38px;height:38px;border-radius:50%;background:#1877F2;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                                    <i class="fab fa-facebook-f" style="color:#fff;font-size:16px;"></i>
                                </div>
                                <div>
                                    <div id="fbMenuPreviewPageName" style="font-weight:700;font-size:13px;color:#050505;"></div>
                                    <div style="font-size:11px;color:#65676b;">Just now &middot; <i class="fas fa-globe-africa"></i></div>
                                </div>
                            </div>
                            <div id="fbMenuPreviewText" style="padding:10px 12px;white-space:pre-wrap;word-break:break-word;color:#050505;font-size:13px;line-height:1.5;min-height:60px;"></div>
                            <div id="fbMenuPreviewEmoji" style="background:linear-gradient(135deg,#fff8f0,#fff3e0);height:70px;display:flex;align-items:center;justify-content:center;font-size:36px;"></div>
                            <div style="padding:8px 12px;border-top:1px solid #f0f2f5;display:flex;gap:16px;">
                                <span style="color:#65676b;font-size:12px;"><i class="far fa-thumbs-up"></i> Like</span>
                                <span style="color:#65676b;font-size:12px;"><i class="far fa-comment"></i> Comment</span>
                                <span style="color:#65676b;font-size:12px;"><i class="fas fa-share"></i> Share</span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeFbMenuModal()">Cancel</button>
                    <button type="button" id="fbMenuSubmitBtn" class="btn btn-primary">
                        <i class="fab fa-facebook-f"></i> Post to Facebook Page
                    </button>
                </div>
            </div>
        </div>

        <!-- Share Full Menu on Facebook modal -->
        <div class="modal-overlay" id="fbMenuShareAllModal" style="display:none;" onclick="if(event.target===this)closeFbMenuShareAllModal()">
            <div class="modal-content" style="max-width:820px;">
                <div class="modal-header">
                    <h3><i class="fab fa-facebook-f"></i> Share Restaurant Menu on Facebook</h3>
                    <button class="modal-close" type="button" aria-label="Close" onclick="closeFbMenuShareAllModal()">&times;</button>
                </div>
                <div class="modal-body" style="display:grid;grid-template-columns:1fr 1fr;gap:20px;">
                    <!-- Left: compose -->
                    <div>
                        <label style="font-weight:600;font-size:13px;display:block;margin-bottom:6px;">Caption</label>
                        <textarea id="fbMenuShareAllCaption" class="form-control" rows="12" style="font-size:13px;line-height:1.6;resize:vertical;" oninput="_fbMenuAllUpdatePreview()"></textarea>
                        <div style="font-size:11px;color:#6b7280;margin-top:4px;text-align:right;"><span id="fbMenuAllCharCount">0</span> characters</div>
                        <div class="admin-modal-feedback" id="fbMenuShareAllFeedback"></div>
                    </div>
                    <!-- Right: live preview -->
                    <div>
                        <label style="font-weight:600;font-size:13px;display:block;margin-bottom:6px;">Live Preview</label>
                        <div style="border:1.5px solid #dde3f0;border-radius:10px;overflow:hidden;background:#fff;font-family:Helvetica,Arial,sans-serif;font-size:13px;">
                            <div style="display:flex;align-items:center;gap:10px;padding:10px 12px;border-bottom:1px solid #f0f2f5;">
                                <div style="width:38px;height:38px;border-radius:50%;background:#1877F2;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                                    <i class="fab fa-facebook-f" style="color:#fff;font-size:16px;"></i>
                                </div>
                                <div>
                                    <div id="fbMenuAllPreviewPageName" style="font-weight:700;font-size:13px;color:#050505;"></div>
                                    <div style="font-size:11px;color:#65676b;">Just now &middot; <i class="fas fa-globe-africa"></i></div>
                                </div>
                            </div>
                            <div id="fbMenuAllPreviewText" style="padding:10px 12px;white-space:pre-wrap;word-break:break-word;color:#050505;font-size:13px;line-height:1.5;min-height:80px;"></div>
                            <div style="background:linear-gradient(135deg,#fff8f0,#fff3e0);height:70px;display:flex;align-items:center;justify-content:center;font-size:30px;gap:12px;color:#c2410c;">
                                <span>&#127869;&#65039;</span><span>&#127867;</span><span>&#129371;</span>
                            </div>
                            <div style="padding:8px 12px;border-top:1px solid #f0f2f5;display:flex;gap:16px;">
                                <span style="color:#65676b;font-size:12px;"><i class="far fa-thumbs-up"></i> Like</span>
                                <span style="color:#65676b;font-size:12px;"><i class="far fa-comment"></i> Comment</span>
                                <span style="color:#65676b;font-size:12px;"><i class="fas fa-share"></i> Share</span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeFbMenuShareAllModal()">Cancel</button>
                    <button type="button" id="fbMenuShareAllSubmitBtn" class="btn btn-primary">
                        <i class="fab fa-facebook-f"></i> Post to Facebook Page
                    </button>
                </div>
            </div>
        </div>
        <script>
            (function() {
                var _fbMenuId = 0;
                var _fbMenuType = 'food';
                var _fbMenuItemEmoji = '\ud83c\udf7d\ufe0f';

                window._fbMenuDefaults = {
                    baseUrl: <?php echo json_encode(defined('BASE_URL') ? rtrim(BASE_URL, '/') : ''); ?>,
                    currency: <?php echo json_encode(getSetting('currency_symbol', 'MWK')); ?>,
                    hashtags: <?php echo json_encode(getSetting('facebook_default_hashtags', '#hotel #accommodation #luxury')); ?>,
                    pageName: <?php echo json_encode(getSetting('facebook_page_name', '')); ?>
                };

                // Update live preview for single menu item modal
                window._fbMenuUpdatePreview = function() {
                    var caption = (document.getElementById('fbMenuCaption').value || '');
                    var previewEl = document.getElementById('fbMenuPreviewText');
                    var charEl = document.getElementById('fbMenuCharCount');
                    var emojiEl = document.getElementById('fbMenuPreviewEmoji');
                    if (previewEl) previewEl.textContent = caption;
                    if (charEl) charEl.textContent = caption.length;
                    if (emojiEl) emojiEl.textContent = _fbMenuItemEmoji;
                };

                window.openFbMenuModal = function(itemId, itemName, price, category, menuType) {
                    _fbMenuId = itemId;
                    _fbMenuType = menuType || 'food';
                    _fbMenuItemEmoji = menuType === 'drink' ? '\ud83c\udf79' : '\ud83c\udf7d\ufe0f';

                    var modal = document.getElementById('fbMenuModal');
                    if (!modal) return;
                    document.getElementById('fbMenuTitle').innerHTML = '<i class="fab fa-facebook-f"></i> Feature &ldquo;' + itemName.replace(/</g, '&lt;') + '&rdquo; on Facebook';

                    var d = window._fbMenuDefaults || {};
                    var icon = _fbMenuItemEmoji;
                    var lines = [icon + ' ' + itemName];
                    if (price) lines.push(d.currency + ' ' + Number(price).toLocaleString());
                    if (category) lines.push('Category: ' + category);
                    lines.push('');
                    lines.push('See our full menu: ' + d.baseUrl + '/restaurant.php');
                    lines.push('');
                    lines.push(d.hashtags || '');
                    document.getElementById('fbMenuCaption').value = lines.join('\n').trim();

                    var pageNameEl = document.getElementById('fbMenuPreviewPageName');
                    if (pageNameEl) pageNameEl.textContent = d.pageName || '';

                    var fb = document.getElementById('fbMenuFeedback');
                    fb.className = 'admin-modal-feedback';
                    fb.innerHTML = '';
                    window._fbMenuUpdatePreview();
                    modal.style.display = 'flex';
                };

                window.closeFbMenuModal = function() {
                    var m = document.getElementById('fbMenuModal');
                    if (m) m.style.display = 'none';
                };

                // ── Share Full Menu ─────────────────────────────────────────────
                window._fbMenuAllUpdatePreview = function() {
                    var caption = (document.getElementById('fbMenuShareAllCaption').value || '');
                    var previewEl = document.getElementById('fbMenuAllPreviewText');
                    var charEl = document.getElementById('fbMenuAllCharCount');
                    if (previewEl) previewEl.textContent = caption;
                    if (charEl) charEl.textContent = caption.length;
                };

                window.openFbMenuShareAllModal = function() {
                    var d = window._fbMenuDefaults || {};
                    var pageNameEl = document.getElementById('fbMenuAllPreviewPageName');
                    if (pageNameEl) pageNameEl.textContent = d.pageName || '';

                    // Build a default promotional menu caption
                    var lines = [
                        '\ud83c\udf7d\ufe0f Our Restaurant Menu is Waiting for You!',
                        '',
                        'From hearty breakfasts to satisfying dinners and refreshing drinks \u2014 there\'s something for everyone.',
                        '',
                        '\ud83c\udf73 Food: Breakfast, Lunch, Dinner, Snacks',
                        '\ud83c\udf79 Drinks: Cocktails, Mocktails, Coffee, Juices & more',
                        '',
                        '\ud83d\udccd Visit us or explore the full menu online:',
                        (d.baseUrl ? d.baseUrl + '/restaurant.php' : ''),
                        '',
                        (d.hashtags || ''),
                    ];
                    document.getElementById('fbMenuShareAllCaption').value = lines.join('\n').trim();

                    var fb = document.getElementById('fbMenuShareAllFeedback');
                    fb.className = 'admin-modal-feedback';
                    fb.innerHTML = '';
                    window._fbMenuAllUpdatePreview();
                    document.getElementById('fbMenuShareAllModal').style.display = 'flex';
                };

                window.closeFbMenuShareAllModal = function() {
                    var m = document.getElementById('fbMenuShareAllModal');
                    if (m) m.style.display = 'none';
                };

                // Run immediately if the DOM is already parsed — this inline block
                // can execute after DOMContentLoaded has fired, in which case a plain
                // addEventListener('DOMContentLoaded') never runs and the Share/submit
                // buttons stay dead until a reload happens to change the timing.
                function _fbMenuBindSubmits() {
                    // ── Single menu item submit ────────────────────────────────
                    var submitBtn = document.getElementById('fbMenuSubmitBtn');
                    if (submitBtn) {
                        submitBtn.addEventListener('click', function() {
                            var caption = (document.getElementById('fbMenuCaption').value || '').trim();
                            var fb = document.getElementById('fbMenuFeedback');
                            if (!caption) {
                                fb.className = 'admin-modal-feedback admin-modal-feedback--error visible';
                                fb.innerHTML = '<i class="fas fa-exclamation-circle"></i> Please enter a caption.';
                                return;
                            }
                            submitBtn.disabled = true;
                            var origHtml = submitBtn.innerHTML;
                            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Posting\u2026';
                            fb.className = 'admin-modal-feedback';
                            fb.innerHTML = '';

                            var csrfMeta = document.querySelector('meta[name="csrf-token"]');
                            var csrfInp = document.querySelector('input[name="csrf_token"]');
                            var csrf = csrfMeta ? csrfMeta.getAttribute('content') : (csrfInp ? csrfInp.value : '');

                            var fd = new FormData();
                            fd.append('csrf_token', csrf);
                            fd.append('type', 'menu_item');
                            fd.append('menu_type', _fbMenuType);
                            fd.append('id', String(_fbMenuId));
                            fd.append('message', caption);

                            fetch('api/facebook-post.php', {
                                    method: 'POST',
                                    headers: {
                                        'X-Requested-With': 'XMLHttpRequest'
                                    },
                                    body: fd
                                })
                                .then(function(r) {
                                    return r.json();
                                })
                                .then(function(data) {
                                    submitBtn.disabled = false;
                                    submitBtn.innerHTML = origHtml;
                                    if (data.success) {
                                        fb.className = 'admin-modal-feedback admin-modal-feedback--success visible';
                                        var lnk = data.post_url ? ' <a href="' + data.post_url + '" target="_blank" rel="noopener">View post</a>' : '';
                                        fb.innerHTML = '<i class="fas fa-check-circle"></i> Posted to Facebook!' + lnk;
                                    } else {
                                        fb.className = 'admin-modal-feedback admin-modal-feedback--error visible';
                                        fb.innerHTML = '<i class="fas fa-exclamation-circle"></i> ' + (data.error || 'Unknown error.');
                                    }
                                })
                                .catch(function() {
                                    submitBtn.disabled = false;
                                    submitBtn.innerHTML = origHtml;
                                    fb.className = 'admin-modal-feedback admin-modal-feedback--error visible';
                                    fb.innerHTML = '<i class="fas fa-exclamation-circle"></i> Network error \u2014 please try again.';
                                });
                        });
                    }

                    // ── Share Full Menu submit ─────────────────────────────────
                    var shareAllBtn = document.getElementById('fbMenuShareAllSubmitBtn');
                    if (shareAllBtn) {
                        shareAllBtn.addEventListener('click', function() {
                            var caption = (document.getElementById('fbMenuShareAllCaption').value || '').trim();
                            var fb = document.getElementById('fbMenuShareAllFeedback');
                            if (!caption) {
                                fb.className = 'admin-modal-feedback admin-modal-feedback--error visible';
                                fb.innerHTML = '<i class="fas fa-exclamation-circle"></i> Please enter a caption.';
                                return;
                            }
                            shareAllBtn.disabled = true;
                            var origHtml = shareAllBtn.innerHTML;
                            shareAllBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Posting\u2026';
                            fb.className = 'admin-modal-feedback';
                            fb.innerHTML = '';

                            var csrfMeta = document.querySelector('meta[name="csrf-token"]');
                            var csrf = csrfMeta ? csrfMeta.getAttribute('content') : '';

                            var fd = new FormData();
                            fd.append('csrf_token', csrf);
                            fd.append('type', 'menu_share');
                            fd.append('message', caption);

                            fetch('api/facebook-post.php', {
                                    method: 'POST',
                                    headers: {
                                        'X-Requested-With': 'XMLHttpRequest'
                                    },
                                    body: fd
                                })
                                .then(function(r) {
                                    return r.json();
                                })
                                .then(function(data) {
                                    shareAllBtn.disabled = false;
                                    shareAllBtn.innerHTML = origHtml;
                                    if (data.success) {
                                        fb.className = 'admin-modal-feedback admin-modal-feedback--success visible';
                                        var lnk = data.post_url ? ' <a href="' + data.post_url + '" target="_blank" rel="noopener">View post</a>' : '';
                                        fb.innerHTML = '<i class="fas fa-check-circle"></i> Posted to Facebook!' + lnk;
                                    } else {
                                        fb.className = 'admin-modal-feedback admin-modal-feedback--error visible';
                                        fb.innerHTML = '<i class="fas fa-exclamation-circle"></i> ' + (data.error || 'Unknown error.');
                                    }
                                })
                                .catch(function() {
                                    shareAllBtn.disabled = false;
                                    shareAllBtn.innerHTML = origHtml;
                                    fb.className = 'admin-modal-feedback admin-modal-feedback--error visible';
                                    fb.innerHTML = '<i class="fas fa-exclamation-circle"></i> Network error \u2014 please try again.';
                                });
                        });
                    }
                }

                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', _fbMenuBindSubmits);
                } else {
                    _fbMenuBindSubmits();
                }
            }());
        </script>
    <?php endif; ?>

    <?php require_once 'includes/admin-footer.php'; ?>


