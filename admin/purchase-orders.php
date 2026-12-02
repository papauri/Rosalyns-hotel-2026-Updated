<?php

/**
 * Stock Management — Purchase Orders (Procurement)
 *
 * Full PO lifecycle: draft -> sent -> partial/received -> closed (or cancelled).
 * Receiving posts stock into the existing batch/FIFO engine via
 * rh_receive_stock_line(), linking supplier_id + purchase_order_id so cost and
 * traceability stay consistent with manual stock-in.
 */
require_once 'admin-init.php';
require_once '../includes/alert.php';
require_once 'includes/procurement-schema.php';
require_once 'includes/stock-budget-lib.php';
require_once __DIR__ . '/../includes/form-validation.php';
require_once __DIR__ . '/includes/value-change-log.php'; // receive: a price on the invoice that differs from the order, old -> new (SHEET_VIEW_PLAN S9)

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
    $error = 'Stock tables not yet created.';
} else {
    ensureProcurementSchema($pdo);
    $sbudSchemaOk = rh_sbud_ensure_schema($pdo);
}
// Approving a PO that goes over a "needs approval" budget line is a separate permission.
$canApproveBudget = hasPermission((int)$user['id'], 'stock_budget_manage');

/** Recompute and persist a PO's subtotal/total from its lines. */
function rh_po_recalc(PDO $pdo, int $poId): void
{
    $t = (float)$pdo->query("SELECT COALESCE(SUM(line_total),0) FROM stock_purchase_order_items WHERE purchase_order_id = " . (int)$poId)->fetchColumn();
    $pdo->prepare("UPDATE stock_purchase_orders SET subtotal = ?, total_cost = ? WHERE id = ?")->execute([$t, $t, $poId]);
}

/**
 * Lines can only be changed while the PO is still open for amendment. A received / closed /
 * cancelled PO is a record of what was ordered and costed - editing its lines rewrites history
 * and its total_cost - and a line can never be cut below what has already been received.
 * Throws when the PO cannot be edited; returns the PO status.
 */
function rh_po_assert_editable(PDO $pdo, int $poId): string
{
    $st = $pdo->prepare("SELECT status FROM stock_purchase_orders WHERE id = ? LIMIT 1 FOR UPDATE");
    $st->execute([$poId]);
    $status = $st->fetchColumn();
    if ($status === false) {
        throw new RuntimeException('Purchase order not found.');
    }
    if (in_array((string)$status, ['received', 'closed', 'cancelled'], true)) {
        throw new RuntimeException('This purchase order is ' . $status . ' - its lines can no longer be changed.');
    }
    return (string)$status;
}

/** Validate a posted quantity/cost: numeric, 0 or more (or > 0 when $positive), sane upper bound. */
function rh_po_number($raw, string $label, bool $positive = false, bool $allowBlank = false): float
{
    $raw = str_replace(',', '', trim((string)$raw));
    if ($raw === '') {
        if ($allowBlank) return 0.0;
        throw new RuntimeException($label . ' is required.');
    }
    if (!is_numeric($raw)) {
        throw new RuntimeException($label . ' must be a number.');
    }
    $v = (float)$raw;
    if ($v < 0 || ($positive && $v <= 0)) {
        throw new RuntimeException($label . ($positive ? ' must be greater than zero.' : ' cannot be negative.'));
    }
    if ($v > 99999999) {
        throw new RuntimeException($label . ' is too large.');
    }
    return $v;
}

/** Validate an optional Y-m-d date; returns '' when blank. */
function rh_po_date($raw, string $label): string
{
    $raw = trim((string)$raw);
    if ($raw === '') return '';
    $d = DateTime::createFromFormat('Y-m-d', $raw);
    if (!$d || $d->format('Y-m-d') !== $raw) {
        throw new RuntimeException($label . ' is not a valid date.');
    }
    return $raw;
}

/** Number of leaf values in a posted array (what PHP's max_input_vars counts). */
function rh_po_post_var_count(array $post): int
{
    $n = 0;
    array_walk_recursive($post, static function () use (&$n) { $n++; });
    return $n;
}

/** True when the request looks cut off by PHP's max_input_vars (PHP silently drops the rest of a bigger post). */
function rh_po_post_truncated(array $post): bool
{
    $max = (int)ini_get('max_input_vars');
    return $max > 0 && rh_po_post_var_count($post) >= $max;
}

/**
 * The receive lines as the old parallel arrays (line_id[], receive_qty[], receive_cost[], receive_qty_in[],
 * receive_cost_in[], expiry_date[], over_note[]), from the packed fields lines_json[] (the page packs only the lines
 * that have a quantity into a few JSON chunks, because ~8 fields per line passes PHP's max_input_vars at ~125 lines
 * and gets refused by the host firewall) or, for older pages/clients, straight from those arrays.
 * @param int[] $ownIds ids of the lines that belong to this purchase order
 * @return array{line_id:array,receive_qty:array,receive_cost:array,receive_qty_in:array,receive_cost_in:array,expiry_date:array,over_note:array}
 * @throws RuntimeException on anything malformed, a line that is not on this order, or a negative/non-numeric number (packed form only) */
function rh_po_read_receive_post(array $post, array $ownIds): array
{
    $out = ['line_id' => [], 'receive_qty' => [], 'receive_cost' => [], 'receive_qty_in' => [], 'receive_cost_in' => [], 'expiry_date' => [], 'over_note' => []];
    if (!isset($post['lines_json'])) {
        foreach ($out as $k => $_) {
            $out[$k] = isset($post[$k]) && is_array($post[$k]) ? $post[$k] : [];
        }
        return $out;
    }
    $bad = 'The received lines were sent in a form this page does not accept. Nothing was saved - reload the page and try again.';
    $chunks = is_array($post['lines_json']) ? $post['lines_json'] : [$post['lines_json']];
    if (count($chunks) > 200) {
        throw new RuntimeException($bad);
    }
    $own = array_flip($ownIds);
    $seen = [];
    $total = 0;
    foreach ($chunks as $chunk) {
        if (!is_string($chunk) || strlen($chunk) > 400000) {
            throw new RuntimeException($bad);
        }
        if (trim($chunk) === '') {
            continue;
        }
        $rows = json_decode($chunk, true);
        if (!is_array($rows)) {
            throw new RuntimeException('The received lines could not be read (the data was cut off or damaged). Nothing was saved - reload the page and try again.');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id']) || !is_numeric($row['id']) || (int)$row['id'] <= 0) {
                throw new RuntimeException('A received line had no valid line number. Nothing was saved - reload the page and try again.');
            }
            $id = (int)$row['id'];
            if (!isset($own[$id])) {
                throw new RuntimeException('A received line is not part of this purchase order. Nothing was saved - reload the page and try again.');
            }
            if (isset($seen[$id])) {
                throw new RuntimeException('The same line was sent twice. Nothing was saved - reload the page and try again.');
            }
            $seen[$id] = true;
            if (++$total > 5000) {
                throw new RuntimeException('Too many lines in one save.');
            }
            $str = static function ($k, int $max) use ($row, $bad): string {
                if (!array_key_exists($k, $row) || $row[$k] === null) {
                    return '';
                }
                if (!is_scalar($row[$k]) || is_bool($row[$k]) || strlen((string)$row[$k]) > $max) {
                    throw new RuntimeException($bad);
                }
                return (string)$row[$k];
            };
            $q = trim($str('q', 40));
            $c = trim($str('c', 40));
            foreach ([['q', $q, 'Receive quantity'], ['c', $c, 'Price']] as [$_k, $v, $label]) {
                if ($v === '') {
                    continue;
                }
                if (!is_numeric(str_replace(',', '', $v)) || (float)str_replace(',', '', $v) < 0) {
                    throw new RuntimeException($label . ' must be a number that is not negative. Nothing was saved.');
                }
            }
            $qi = $str('qi', 8);
            $ci = $str('ci', 8);
            if (!in_array($qi, ['', 'unit', 'pack'], true) || !in_array($ci, ['', 'unit', 'pack'], true)) {
                throw new RuntimeException($bad);
            }
            $out['line_id'][] = $id;
            $out['receive_qty'][] = $q;
            $out['receive_cost'][] = $c;
            $out['receive_qty_in'][] = $qi === '' ? 'unit' : $qi;
            $out['receive_cost_in'][] = $ci === '' ? 'unit' : $ci;
            $out['expiry_date'][] = trim($str('e', 10));
            $out['over_note'][] = $str('n', 500);
        }
    }
    return $out;
}

/**
 * The "Create draft PO" lines from the Reorder page, from its packed fields lines_json[] (50 items per chunk: ~4 hidden
 * fields per item for 250 items passes PHP's max_input_vars). Each row is {id, in, q, c}: ingredient, 'pack'|'unit',
 * quantity (> 0), price (>= 0, blank = none). Every ingredient must be a live (not archived) item whose preferred
 * supplier is the supplier the order is for - what the Reorder page lists under that supplier.
 * @return array<int,array{0:int,1:float,2:float,3:string}> [ingredient id, qty, cost, 'pack'|'unit']
 * @throws RuntimeException on anything malformed - nothing is created */
function rh_po_read_reorder_json(PDO $pdo, array $post, int $supplierId): array
{
    $bad = 'The order lines were sent in a form this page does not accept. Nothing was created - go back to Reorder / Buying and try again.';
    $chunks = is_array($post['lines_json']) ? $post['lines_json'] : [$post['lines_json']];
    if (count($chunks) > 200) {
        throw new RuntimeException($bad);
    }
    $lines = [];
    $seen = [];
    foreach ($chunks as $chunk) {
        if (!is_string($chunk) || strlen($chunk) > 400000) {
            throw new RuntimeException($bad);
        }
        if (trim($chunk) === '') {
            continue;
        }
        $rows = json_decode($chunk, true);
        if (!is_array($rows)) {
            throw new RuntimeException('The order lines could not be read (the data was cut off or damaged). Nothing was created - go back to Reorder / Buying and try again.');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id']) || !is_numeric($row['id']) || (int)$row['id'] <= 0) {
                throw new RuntimeException($bad);
            }
            $iid = (int)$row['id'];
            foreach (['q', 'c'] as $k) {
                if (isset($row[$k]) && (!is_scalar($row[$k]) || is_bool($row[$k]) || strlen((string)$row[$k]) > 40)) {
                    throw new RuntimeException($bad);
                }
            }
            $oin = (string)($row['in'] ?? 'unit');
            if (!in_array($oin, ['unit', 'pack'], true)) {
                throw new RuntimeException($bad);
            }
            $qRaw = trim((string)($row['q'] ?? ''));
            if ($qRaw === '' || (is_numeric($qRaw) && (float)$qRaw == 0.0)) {
                continue;
            }
            $q = rh_po_number($qRaw, 'Order quantity', true);
            $c = rh_po_number($row['c'] ?? '', 'Unit cost', false, true);
            if (isset($seen[$iid])) {
                throw new RuntimeException('The same ingredient appears more than once in this order.');
            }
            if (count($seen) >= 5000) {
                throw new RuntimeException('Too many lines in one order.');
            }
            $seen[$iid] = true;
            $lines[] = [$iid, $q, $c, $oin];
        }
    }
    if ($lines) {
        $ok = [];
        foreach (array_chunk(array_keys($seen), 500) as $part) {
            $in = implode(',', array_fill(0, count($part), '?'));
            $st = $pdo->prepare("SELECT id FROM stock_ingredients WHERE is_archived = 0 AND preferred_supplier_id = ? AND id IN ($in)");
            $st->execute(array_merge([$supplierId], $part));
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $ok[(int)$id] = true;
            }
        }
        if (count($ok) !== count($seen)) {
            throw new RuntimeException('Some items on this order are no longer bought from this supplier (or have been archived). Nothing was created - go back to Reorder / Buying and try again.');
        }
    }
    return $lines;
}

$redirectTo = 'purchase-orders.php';

if (!$error && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!validateCsrfToken($token)) {
        $error = 'Security token invalid.';
    } else {
        try {
            if (rh_po_post_truncated($_POST)) {
                /* Refuse rather than save a part: PHP keeps only the first max_input_vars fields of a larger post. */
                throw new RuntimeException('The page sent too many fields at once, so the server may have cut it off. Nothing was saved. Reload the page and try again; if it keeps happening, tell your administrator.');
            }
            $action = $_POST['action'] ?? '';

            if ($action === 'create' || $action === 'create_from_reorder') {
                $supplierId = (int)($_POST['supplier_id'] ?? 0);
                $orderDate  = rh_po_date($_POST['order_date'] ?? '', 'Order date') ?: date('Y-m-d');
                $expected   = rh_po_date($_POST['expected_date'] ?? '', 'Expected delivery date');
                $notes      = trim((string)($_POST['notes'] ?? ''));
                if (mb_strlen($notes) > 5000) {
                    throw new RuntimeException('Notes are too long (5000 characters maximum).');
                }

                // The supplier must exist and be active: a stale form or the Reorder
                // page could otherwise raise a PO against a deactivated supplier.
                if ($supplierId > 0) {
                    $supChk = $pdo->prepare("SELECT name, is_active FROM stock_suppliers WHERE id = ?");
                    $supChk->execute([$supplierId]);
                    $supRow = $supChk->fetch(PDO::FETCH_ASSOC);
                    if (!$supRow) {
                        throw new RuntimeException('That supplier no longer exists. Pick another supplier.');
                    }
                    if ((int)$supRow['is_active'] !== 1) {
                        throw new RuntimeException('"' . $supRow['name'] . '" is deactivated. Reactivate it on the Suppliers page before ordering from it.');
                    }
                }
                if ($expected !== '' && $expected < $orderDate) {
                    throw new RuntimeException('Expected delivery date cannot be before the order date.');
                }

                // Validate reorder lines up front (quantities numeric > 0, costs numeric >= 0, no ingredient twice).
                $reorderLines = [];
                if ($action === 'create_from_reorder' && isset($_POST['lines_json'])) {
                    $reorderLines = rh_po_read_reorder_json($pdo, $_POST, $supplierId);
                } elseif ($action === 'create_from_reorder') {
                    $ids   = $_POST['ingredient_id'] ?? [];
                    $qtys  = $_POST['order_qty'] ?? [];
                    $costs = $_POST['unit_cost'] ?? [];
                    $ordIns = $_POST['order_in'] ?? [];
                    $seenIds = [];
                    $n = is_array($ids) ? count($ids) : 0;
                    for ($k = 0; $k < $n; $k++) {
                        $iid = (int)($ids[$k] ?? 0);
                        $qRaw = trim((string)($qtys[$k] ?? ''));
                        if ($iid <= 0 || $qRaw === '' || (is_numeric($qRaw) && (float)$qRaw == 0.0)) continue;
                        $q = rh_po_number($qRaw, 'Order quantity', true);
                        $c = rh_po_number($costs[$k] ?? '', 'Unit cost', false, true);
                        if (isset($seenIds[$iid])) {
                            throw new RuntimeException('The same ingredient appears more than once in this order.');
                        }
                        $seenIds[$iid] = true;
                        $reorderLines[] = [$iid, $q, $c, (string)($ordIns[$k] ?? 'unit') === 'pack' ? 'pack' : 'unit'];
                    }
                }

                // Double-submit guard: the same user, supplier and dates raising an identical draft within
                // the last 30 seconds is a double click - open the draft that already exists instead.
                $dupPoId = 0;
                $poLockOk = rh_with_create_lock($pdo, 'stock_po_create', function () use ($pdo, $action, $supplierId, $orderDate, $expected, $notes, $user, $reorderLines, &$message, &$redirectTo, &$dupPoId) {
                    $recent = $pdo->prepare("
                        SELECT id, reference FROM stock_purchase_orders
                        WHERE status = 'draft' AND created_by <=> ? AND supplier_id <=> ? AND order_date = ?
                          AND expected_date <=> ? AND COALESCE(notes, '') = ?
                          AND created_at >= (NOW() - INTERVAL 30 SECOND)
                        ORDER BY id DESC LIMIT 1
                    ");
                    $recent->execute([$user['id'], $supplierId ?: null, $orderDate, $expected ?: null, $notes]);
                    if ($existing = $recent->fetch(PDO::FETCH_ASSOC)) {
                        $dupPoId = (int)$existing['id'];
                        $message = "Draft purchase order {$existing['reference']} was already created.";
                        $redirectTo = 'purchase-orders.php?id=' . $dupPoId;
                        return true;
                    }

                    $pdo->beginTransaction();
                    $ref = rh_next_po_reference($pdo);
                    $pdo->prepare("
                        INSERT INTO stock_purchase_orders (reference, supplier_id, status, order_date, expected_date, notes, created_by)
                        VALUES (?, ?, 'draft', ?, ?, ?, ?)
                    ")->execute([$ref, $supplierId ?: null, $orderDate, $expected ?: null, $notes ?: null, $user['id']]);
                    $poId = (int)$pdo->lastInsertId();

                    if ($action === 'create_from_reorder') {
                        $lineIns = $pdo->prepare("
                            INSERT INTO stock_purchase_order_items
                                (purchase_order_id, ingredient_id, description, unit, ordered_qty, unit_cost, line_total, order_in, pack_size_snapshot, pack_name_snapshot)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $ingMeta = $pdo->prepare("SELECT name, unit FROM stock_ingredients WHERE id = ?");
                        foreach ($reorderLines as $rl) {
                            [$iid, $q, $c, $oin] = $rl;
                            $ingMeta->execute([$iid]);
                            $m = $ingMeta->fetch(PDO::FETCH_ASSOC);
                            if (!$m) continue;
                            // A pack line: quantity and price on the form are per pack; the line is saved in stock units.
                            $fig = rh_po_line_figures($pdo, $iid, $oin, $q, $c, $oin);
                            $isPack = $fig['order_in'] === 'pack';
                            $lineIns->execute([$poId, $iid, $m['name'], $m['unit'], $fig['ordered_qty'], $fig['unit_cost'], $fig['line_total'], $fig['order_in'], $isPack ? $fig['pack_size'] : null, $isPack ? $fig['pack_name'] : null]);
                        }
                        rh_po_recalc($pdo, $poId);
                    }
                    $pdo->commit();
                    $message = "Draft purchase order {$ref} created.";
                    $redirectTo = 'purchase-orders.php?id=' . $poId;
                    return true;
                });

            } elseif ($action === 'add_line') {
                $poId = (int)($_POST['po_id'] ?? 0);
                $iid  = (int)($_POST['ingredient_id'] ?? 0);
                $desc = rh_clean_text($_POST['description'] ?? '');
                $unit = rh_clean_text($_POST['unit'] ?? '');
                $q    = rh_po_number($_POST['ordered_qty'] ?? '', 'Quantity', true);
                $c    = rh_po_number($_POST['unit_cost'] ?? '', 'Price', false, true);
                $orderIn = (string)($_POST['order_in'] ?? 'unit') === 'pack' ? 'pack' : 'unit';
                $priceIn = (string)($_POST['price_in'] ?? 'unit') === 'pack' ? 'pack' : 'unit';
                if (mb_strlen($desc) > 255) throw new RuntimeException('Description is too long (255 characters maximum).');
                if (mb_strlen($unit) > 50) throw new RuntimeException('Unit is too long (50 characters maximum).');
                if ($poId <= 0) throw new RuntimeException('Purchase order not found.');
                $pdo->beginTransaction();
                rh_sbud_lock($pdo); // first statement: see rh_sbud_lock()
                $poStatus = rh_po_assert_editable($pdo, $poId);
                if ($iid > 0) {
                    $m = $pdo->prepare("SELECT name, unit, cost_per_unit FROM stock_ingredients WHERE id = ?");
                    $m->execute([$iid]);
                    if ($row = $m->fetch(PDO::FETCH_ASSOC)) {
                        if ($desc === '') $desc = $row['name'];
                        if ($unit === '') $unit = $row['unit'];
                        if ($c <= 0) { $c = (float)$row['cost_per_unit']; $priceIn = 'unit'; }   // no price typed: the item's current cost per stock unit
                    }
                }
                if ($desc === '') throw new RuntimeException('Enter an item or description.');
                // Stock-unit figures: a pack line is converted here, so stock, receiving and the budget never see packs.
                $fig = rh_po_line_figures($pdo, $iid, $orderIn, $q, $c, $priceIn);
                $isPack = $fig['order_in'] === 'pack';
                $pdo->prepare("
                    INSERT INTO stock_purchase_order_items
                        (purchase_order_id, ingredient_id, description, unit, ordered_qty, unit_cost, line_total, order_in, pack_size_snapshot, pack_name_snapshot)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([$poId, $iid ?: null, $desc, $unit ?: null, $fig['ordered_qty'], $fig['unit_cost'], $fig['line_total'], $fig['order_in'], $isPack ? $fig['pack_size'] : null, $isPack ? $fig['pack_name'] : null]);
                rh_po_recalc($pdo, $poId);
                // A PO that has already been sent is promised money: growing it is checked against the budget again.
                if ($poStatus !== 'draft') {
                    $bud = rh_sbud_authorize_po($pdo, $poId, (int)$user['id'], $canApproveBudget, !empty($_POST['budget_confirm']), (string)($_POST['budget_reason'] ?? ''));
                    if (!$bud['ok']) throw new RuntimeException($bud['error']);
                }
                $pdo->commit();
                $message = 'Line added.';
                $redirectTo = 'purchase-orders.php?id=' . $poId;

            } elseif ($action === 'remove_line') {
                $lineId = (int)($_POST['line_id'] ?? 0);
                $poId   = (int)($_POST['po_id'] ?? 0);
                rh_po_assert_editable($pdo, $poId);
                $recvChk = $pdo->prepare("SELECT received_qty FROM stock_purchase_order_items WHERE id = ? AND purchase_order_id = ?");
                $recvChk->execute([$lineId, $poId]);
                if ((float)$recvChk->fetchColumn() > 0.0001) {
                    throw new RuntimeException('Stock has already been received against this line - it cannot be removed.');
                }
                $pdo->prepare("DELETE FROM stock_purchase_order_items WHERE id = ? AND purchase_order_id = ?")->execute([$lineId, $poId]);
                rh_po_recalc($pdo, $poId);
                $message = 'Line removed.';
                $redirectTo = 'purchase-orders.php?id=' . $poId;

            } elseif ($action === 'update_line') {
                $lineId = (int)($_POST['line_id'] ?? 0);
                $poId   = (int)($_POST['po_id'] ?? 0);
                $q = rh_po_number($_POST['ordered_qty'] ?? '', 'Quantity', true);
                $c = rh_po_number($_POST['unit_cost'] ?? '', 'Unit cost', false, true);
                $orderIn = (string)($_POST['order_in'] ?? 'unit') === 'pack' ? 'pack' : 'unit';
                $priceIn = (string)($_POST['price_in'] ?? 'unit') === 'pack' ? 'pack' : 'unit';
                $pdo->beginTransaction();
                rh_sbud_lock($pdo); // first statement: see rh_sbud_lock()
                $poStatus = rh_po_assert_editable($pdo, $poId);
                $recvChk = $pdo->prepare("SELECT received_qty, line_total, ingredient_id FROM stock_purchase_order_items WHERE id = ? AND purchase_order_id = ?");
                $recvChk->execute([$lineId, $poId]);
                $recvRow = $recvChk->fetch(PDO::FETCH_ASSOC) ?: ['received_qty' => 0, 'line_total' => 0, 'ingredient_id' => 0];
                $fig = rh_po_line_figures($pdo, (int)$recvRow['ingredient_id'], $orderIn, $q, $c, $priceIn);
                $q = $fig['ordered_qty']; $c = $fig['unit_cost'];
                $alreadyRecv = (float)$recvRow['received_qty'];
                if ($q + 0.0001 < $alreadyRecv) {
                    throw new RuntimeException('Quantity cannot be lower than the ' . rtrim(rtrim(number_format($alreadyRecv, 6, '.', ''), '0'), '.') . ' already received.');
                }
                $isPack = $fig['order_in'] === 'pack';
                $pdo->prepare("UPDATE stock_purchase_order_items SET ordered_qty = ?, unit_cost = ?, line_total = ?, order_in = ?, pack_size_snapshot = ?, pack_name_snapshot = ? WHERE id = ? AND purchase_order_id = ?")
                    ->execute([$q, $c, $fig['line_total'], $fig['order_in'], $isPack ? $fig['pack_size'] : null, $isPack ? $fig['pack_name'] : null, $lineId, $poId]);
                rh_po_recalc($pdo, $poId);
                // Only a bigger line on an already-sent PO is checked against the budget again.
                if ($poStatus !== 'draft' && $fig['line_total'] > (float)$recvRow['line_total'] + BALANCE_TOLERANCE) {
                    $bud = rh_sbud_authorize_po($pdo, $poId, (int)$user['id'], $canApproveBudget, !empty($_POST['budget_confirm']), (string)($_POST['budget_reason'] ?? ''));
                    if (!$bud['ok']) throw new RuntimeException($bud['error']);
                }
                $pdo->commit();
                $message = 'Line updated.';
                $redirectTo = 'purchase-orders.php?id=' . $poId;

            } elseif ($action === 'send') {
                $poId = (int)($_POST['po_id'] ?? 0);
                $redirectTo = 'purchase-orders.php?id=' . $poId;
                $pdo->beginTransaction();
                rh_sbud_lock($pdo); // first statement: see rh_sbud_lock()
                $stLock = $pdo->prepare("SELECT status FROM stock_purchase_orders WHERE id = ? FOR UPDATE");
                $stLock->execute([$poId]);
                $curStatus = $stLock->fetchColumn();
                if ($curStatus === false) throw new RuntimeException('Purchase order not found.');
                if ($curStatus !== 'draft') throw new RuntimeException('Only a draft purchase order can be sent (this one is ' . $curStatus . ').');
                $cnt = (int)$pdo->query("SELECT COUNT(*) FROM stock_purchase_order_items WHERE purchase_order_id = " . $poId)->fetchColumn();
                if ($cnt < 1) throw new RuntimeException('Add at least one line before sending.');
                // Budget check: warn lines need a confirm, needs-approval lines need a budget manager and a reason.
                $bud = rh_sbud_authorize_po($pdo, $poId, (int)$user['id'], $canApproveBudget, !empty($_POST['budget_confirm']), (string)($_POST['budget_reason'] ?? ''));
                if (!$bud['ok']) throw new RuntimeException($bud['error']);
                $pdo->prepare("UPDATE stock_purchase_orders SET status = 'sent', sent_at = NOW() WHERE id = ? AND status = 'draft'")->execute([$poId]);
                $pdo->commit();
                $message = $bud['overridden'] ? 'Purchase order marked as sent. It is over budget and that has been recorded.' : 'Purchase order marked as sent.';

            } elseif ($action === 'cancel') {
                $poId = (int)($_POST['po_id'] ?? 0);
                $redirectTo = 'purchase-orders.php?id=' . $poId;
                $cancelStmt = $pdo->prepare("UPDATE stock_purchase_orders SET status = 'cancelled', cancelled_at = NOW() WHERE id = ? AND status IN ('draft','sent')");
                $cancelStmt->execute([$poId]);
                if ($cancelStmt->rowCount() < 1) {
                    throw new RuntimeException('A purchase order that has received stock cannot be cancelled. Close it instead.');
                }
                $message = 'Purchase order cancelled.';

            } elseif ($action === 'close') {
                $poId = (int)($_POST['po_id'] ?? 0);
                $redirectTo = 'purchase-orders.php?id=' . $poId;
                $pdo->beginTransaction();
                $pdo->prepare("SELECT id FROM stock_purchase_orders WHERE id = ? FOR UPDATE")->execute([$poId]);
                // Lines still short of the ordered quantity when the PO is closed: leave a note on the PO.
                $shortStmt = $pdo->prepare("SELECT COUNT(*) FROM stock_purchase_order_items WHERE purchase_order_id = ? AND received_qty + 0.0001 < ordered_qty");
                $shortStmt->execute([$poId]);
                $shortLines = (int)$shortStmt->fetchColumn();
                $closeStmt = $pdo->prepare("UPDATE stock_purchase_orders SET status = 'closed', closed_at = NOW() WHERE id = ? AND status IN ('partial','received','sent')");
                $closeStmt->execute([$poId]);
                if ($closeStmt->rowCount() < 1) {
                    $pdo->rollBack();
                    throw new RuntimeException('Only a sent or partly received purchase order can be closed.');
                }
                if ($shortLines > 0) {
                    $pdo->prepare("UPDATE stock_purchase_orders SET notes = CONCAT_WS(CHAR(10), NULLIF(notes, ''), ?) WHERE id = ?")
                        ->execute(['Closed short: ' . $shortLines . ' line(s) not fully received', $poId]);
                }
                $pdo->commit();
                $message = 'Purchase order closed.';

            } elseif ($action === 'receive') {
                $poId = (int)($_POST['po_id'] ?? 0);
                $ownQ = $pdo->prepare("SELECT id FROM stock_purchase_order_items WHERE purchase_order_id = ?");
                $ownQ->execute([$poId]);
                $recvPost = rh_po_read_receive_post($_POST, array_map('intval', $ownQ->fetchAll(PDO::FETCH_COLUMN)));
                $lineIds  = $recvPost['line_id'];
                $recvQtys = $recvPost['receive_qty'];
                $recvCosts = $recvPost['receive_cost'];
                $recvQtyIn = $recvPost['receive_qty_in'];
                $recvCostIn = $recvPost['receive_cost_in'];
                $expiries = $recvPost['expiry_date'];
                $overNotes = $recvPost['over_note'];

                $poStmt = $pdo->prepare("SELECT * FROM stock_purchase_orders WHERE id = ? LIMIT 1");
                $poStmt->execute([$poId]);
                $po = $poStmt->fetch(PDO::FETCH_ASSOC);
                if (!$po) throw new RuntimeException('Purchase order not found.');
                if (in_array($po['status'], ['cancelled', 'closed'], true)) {
                    throw new RuntimeException('This purchase order can no longer receive stock.');
                }

                $supplierName = null; $supplierContact = null;
                if (!empty($po['supplier_id'])) {
                    $s = $pdo->prepare("SELECT name, contact_name, phone FROM stock_suppliers WHERE id = ?");
                    $s->execute([(int)$po['supplier_id']]);
                    if ($sr = $s->fetch(PDO::FETCH_ASSOC)) {
                        $supplierName = $sr['name'];
                        $supplierContact = $sr['contact_name'] ?: $sr['phone'];
                    }
                }

                // Double-submit guard: the identical receipt of this order from this session within 20 seconds is a
                // double click or a resent form - refuse it so the stock is never booked twice.
                $poRecvFp = md5(json_encode([$poId, $lineIds, $recvQtys, $recvCosts, $recvQtyIn, $recvCostIn, $expiries]));
                if (($_SESSION['po_receive_last_fp'] ?? '') === $poRecvFp && (time() - (int)($_SESSION['po_receive_last_at'] ?? 0)) < 20) {
                    throw new RuntimeException('This delivery was just received - duplicate submission ignored.');
                }

                $pdo->beginTransaction();
                // Re-read the status under the row lock: only sent / confirmed / partially-received POs
                // accept stock (a draft has not gone to the supplier; cancelled/closed/received are done).
                $stLock = $pdo->prepare("SELECT status FROM stock_purchase_orders WHERE id = ? FOR UPDATE");
                $stLock->execute([$poId]);
                $lockedStatus = (string)$stLock->fetchColumn();
                if (!in_array($lockedStatus, ['sent', 'partial'], true)) {
                    throw new RuntimeException('Stock can only be received against a sent or partially-received purchase order (current status: ' . ($lockedStatus !== '' ? $lockedStatus : 'unknown') . ').');
                }
                $lineSel = $pdo->prepare("SELECT * FROM stock_purchase_order_items WHERE id = ? AND purchase_order_id = ? FOR UPDATE");
                $received = 0;
                $priceLog = []; // invoice prices that differ from the order (per unit, 4 decimals): logged old -> new below
                $n = is_array($lineIds) ? count($lineIds) : 0;
                for ($k = 0; $k < $n; $k++) {
                    $lid = (int)($lineIds[$k] ?? 0);
                    $rqRaw = trim((string)($recvQtys[$k] ?? ''));
                    if ($lid <= 0 || $rqRaw === '') continue;
                    $rq = rh_po_number($rqRaw, 'Receive quantity', false);
                    if ($rq <= 0) continue;
                    $lineSel->execute([$lid, $poId]);
                    $line = $lineSel->fetch(PDO::FETCH_ASSOC);
                    if (!$line) continue;

                    /* Packs: a pack line may be typed in packs or in units (quantity) and priced per pack or per unit.
                     * The pack size is the one saved on the PO line - never a value from the form. Everything below
                     * (over-delivery check, batch, cost) works in stock units. */
                    $lnPackSize = (($line['order_in'] ?? 'unit') === 'pack' && (float)($line['pack_size_snapshot'] ?? 0) > 0) ? (float)$line['pack_size_snapshot'] : null;
                    // A missing choice means units (what a receive form opened before packs existed posts).
                    $qtyIn  = ($lnPackSize !== null && (string)($recvQtyIn[$k] ?? 'unit') === 'pack') ? 'pack' : 'unit';
                    $costIn = ($lnPackSize !== null && (string)($recvCostIn[$k] ?? 'unit') === 'pack') ? 'pack' : 'unit';
                    if ($qtyIn === 'pack') {
                        $rq = round($rq * $lnPackSize, 6);
                    }

                    /* Over-delivery is allowed (the stock is physically here and must be booked), but it needs
                     * a note saying why, and the line is flagged so the buyer can chase the supplier. */
                    $outstanding = max(0.0, (float)$line['ordered_qty'] - (float)$line['received_qty']);
                    $overQty = 0.0;
                    $overNote = '';
                    if ($rq > $outstanding + 0.0001) {
                        $overQty = round($rq - $outstanding, 3);
                        $overNote = trim(rh_clean_text((string)($overNotes[$k] ?? '')));
                        if (mb_strlen($overNote) < 5) {
                            throw new RuntimeException('"' . (string)($line['description'] ?? 'Line') . '": receiving ' . rtrim(rtrim(number_format($overQty, 3, '.', ''), '0'), '.') . ' more than ordered needs an over-delivery note (at least 5 characters) explaining why.');
                        }
                        $overNote = mb_substr($overNote, 0, 200);
                    }

                    // The price on the supplier's invoice (typed per pack or per unit); blank = the price on the PO line.
                    // The PO line itself is not changed - only the stock batch and its cost use the received price.
                    if (isset($recvCosts[$k]) && trim((string)$recvCosts[$k]) !== '') {
                        $typedCost = rh_po_number($recvCosts[$k], 'Price');
                        $cost = $costIn === 'pack' ? round($typedCost / $lnPackSize, 4) : round($typedCost, 4);
                        $orderPrice4 = number_format((float)$line['unit_cost'], 4, '.', '');
                        $invoicePrice4 = number_format($cost, 4, '.', '');
                        if ($orderPrice4 !== $invoicePrice4) {
                            $priceLog[] = ['page' => 'purchase-orders.php', 'item' => (string)($line['description'] ?? ''),
                                'id' => (int)($line['ingredient_id'] ?? 0),
                                'field' => 'Price per ' . (trim((string)($line['unit'] ?? '')) !== '' ? (string)$line['unit'] : 'unit') . ' on invoice (PO ' . (string)$po['reference'] . ')',
                                'old' => $orderPrice4, 'new' => $invoicePrice4, 'kind' => 'number', 'decimals' => 4];
                        }
                    } else {
                        $cost = (float)$line['unit_cost'];
                    }
                    $expiry = rh_po_date($expiries[$k] ?? '', 'Expiry date');

                    if (!empty($line['ingredient_id'])) {
                        if ($cost <= 0.00001) {
                            // Say which item needs a price before the batch is booked (no price on the order and no average yet).
                            $avgChk = $pdo->prepare("SELECT cost_per_unit FROM stock_ingredients WHERE id = ?");
                            $avgChk->execute([(int)$line['ingredient_id']]);
                            if ((float)$avgChk->fetchColumn() <= 0.00001) {
                                throw new RuntimeException('"' . (string)($line['description'] ?? 'Line') . '": enter the price on the supplier\'s invoice - this item has no price on the order and no average cost yet.');
                            }
                        }
                        rh_receive_stock_line(
                            $pdo,
                            (int)$line['ingredient_id'],
                            $rq,
                            $cost,
                            !empty($po['supplier_id']) ? (int)$po['supplier_id'] : null,
                            $supplierName,
                            $supplierContact,
                            $expiry !== '' ? $expiry : null,
                            7,
                            $poId,
                            $user['id'],
                            'PO ' . $po['reference'] . ($overQty > 0 ? ' | over-delivery +' . rtrim(rtrim(number_format($overQty, 3, '.', ''), '0'), '.') . ': ' . $overNote : '')
                        );
                    } elseif (function_exists('rh_sbud_record_nonstock_receipt') && !empty($sbudSchemaOk)) {
                        // No stock to book, but the money was spent: the budget counts it as received.
                        rh_sbud_record_nonstock_receipt($pdo, $poId, (int)$lid, (string)($line['description'] ?? ''), $rq, $cost, (int)$user['id']);
                    }
                    $pdo->prepare("UPDATE stock_purchase_order_items SET received_qty = received_qty + ? WHERE id = ?")
                        ->execute([$rq, $lid]);
                    if ($overQty > 0 && rh_column_exists($pdo, 'stock_purchase_order_items', 'over_received_qty')) {
                        $pdo->prepare("UPDATE stock_purchase_order_items SET over_received_qty = over_received_qty + ?, over_note = LEFT(CONCAT_WS(' | ', over_note, ?), 500) WHERE id = ?")
                            ->execute([$overQty, mb_substr(date('Y-m-d') . ' +' . rtrim(rtrim(number_format($overQty, 3, '.', ''), '0'), '.') . ': ' . $overNote, 0, 300), $lid]);
                    }
                    $received++;
                }

                if ($received === 0) throw new RuntimeException('Enter a quantity to receive on at least one line.');

                /* Invoice prices that differ from the order (value change log, SHEET_VIEW_PLAN S9): written in THIS
                 * transaction, so the receipt and its log are saved together or not at all. Stock and money are unchanged. */
                if ($priceLog) {
                    $logged = rh_value_log_record($pdo, $priceLog);
                    if ($logged['failed'] > 0) {
                        throw new RuntimeException('Nothing was received: the invoice price change log could not be written. Please try again.');
                    }
                }

                // Recompute PO status line by line: received only when EVERY line has arrived in full
                // (an over-delivered line must not hide a short one).
                if (rh_sbud_po_fully_received($pdo, $poId)) {
                    $pdo->prepare("UPDATE stock_purchase_orders SET status = 'received', received_at = NOW() WHERE id = ?")->execute([$poId]);
                } else {
                    $pdo->prepare("UPDATE stock_purchase_orders SET status = 'partial', received_at = COALESCE(received_at, NOW()) WHERE id = ?")->execute([$poId]);
                }
                $pdo->commit();
                $_SESSION['po_receive_last_fp'] = $poRecvFp;
                $_SESSION['po_receive_last_at'] = time();
                if (function_exists('deleteCache')) rh_clear_stock_dashboard_cache();
                $message = 'Stock received against purchase order.';
                $redirectTo = 'purchase-orders.php?id=' . $poId;
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
        }
    }
    if ($message) $_SESSION['stock_msg'] = $message;
    if ($error)   $_SESSION['stock_err'] = $error;
    header('Location: ' . $redirectTo);
    exit;
}

if (!empty($_SESSION['stock_msg'])) { $message = $_SESSION['stock_msg']; unset($_SESSION['stock_msg']); }
if (!empty($_SESSION['stock_err'])) { $error   = $_SESSION['stock_err']; unset($_SESSION['stock_err']); }

$viewId = (int)($_GET['id'] ?? 0);
$statusColors = [
    'draft' => ['#8a8172', '#f0ece4'], 'sent' => ['#2f5f8a', '#e3ecf3'],
    'partial' => ['#8a6a2f', '#f3ecdf'], 'received' => ['#2e6b34', '#e3f0e4'],
    'closed' => ['#555', '#eaeaea'], 'cancelled' => ['#8a3a3a', '#f0e3e3'],
];

$suppliers = [];
$ingredients = [];
try {
    $suppliers = $pdo->query("SELECT id, name FROM stock_suppliers WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    $ingredients = $pdo->query("SELECT id, name, unit, cost_per_unit, pack_name, pack_size FROM stock_ingredients WHERE is_archived = 0 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { /* schema not ready */ }

$po = null; $lines = []; $budgetEffect = null;
if (!$error && $viewId > 0) {
    $st = $pdo->prepare("
        SELECT po.*, s.name AS supplier_name, s.email AS supplier_email, s.phone AS supplier_phone, u.full_name AS creator,
               ou.full_name AS budget_override_name
        FROM stock_purchase_orders po
        LEFT JOIN stock_suppliers s ON s.id = po.supplier_id
        LEFT JOIN admin_users u ON u.id = po.created_by
        LEFT JOIN admin_users ou ON ou.id = po.budget_override_by
        WHERE po.id = ? LIMIT 1
    ");
    $st->execute([$viewId]);
    $po = $st->fetch(PDO::FETCH_ASSOC);
    if ($po) {
        $ls = $pdo->prepare("SELECT * FROM stock_purchase_order_items WHERE purchase_order_id = ? ORDER BY id");
        $ls->execute([$viewId]);
        $lines = $ls->fetchAll(PDO::FETCH_ASSOC);
        if (in_array($po['status'], ['draft', 'sent', 'partial'], true) && $lines) {
            try { $budgetEffect = rh_sbud_po_effect($pdo, (int)$po['id']); } catch (Throwable $e) { $budgetEffect = null; }
        }
    } else {
        $error = 'Purchase order not found.';
    }
}

$listOrders = [];
if (!$error && $viewId <= 0) {
    try {
        $listOrders = $pdo->query("
            SELECT po.*, s.name AS supplier_name,
                   (SELECT COUNT(*) FROM stock_purchase_order_items i WHERE i.purchase_order_id = po.id) AS line_count
            FROM stock_purchase_orders po
            LEFT JOIN stock_suppliers s ON s.id = po.supplier_id
            ORDER BY po.created_at DESC
            LIMIT 300
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $listOrders = []; }
}

$csrf_token = generateCsrfToken();
$isEditable = $po && $po['status'] === 'draft';
$canReceive = $po && in_array($po['status'], ['sent', 'partial'], true);

/* Receive sheet view (SHEET_VIEW_PLAN S9, owner FEATURE 2026-11-26): what js/po-receive-grid.js shows next to the receive
 * inputs (which stay the only thing posted). Read-only facts per line, by line id; quantities and prices come from the
 * inputs themselves. */
$rcGridData = null;
if ($canReceive && $lines) {
    $rcGridRows = [];
    foreach ($lines as $ln) {
        $isPack = ($ln['order_in'] ?? 'unit') === 'pack' && (float)($ln['pack_size_snapshot'] ?? 0) > 0;
        $out = max(0.0, (float)$ln['ordered_qty'] - (float)$ln['received_qty']);
        $rcGridRows[] = [
            'id' => (int)$ln['id'],
            'name' => (string)$ln['description'] . (!empty($ln['unit']) ? ' (' . (string)$ln['unit'] . ')' : ''),
            'unit' => trim((string)($ln['unit'] ?? '')) !== '' ? (string)$ln['unit'] : 'unit',
            'ordered' => $isPack
                ? rh_pack_describe((float)$ln['ordered_qty'], (string)($ln['unit'] ?? ''), 'pack', (float)$ln['pack_size_snapshot'], (string)($ln['pack_name_snapshot'] ?? ''))
                : number_format((float)$ln['ordered_qty'], 3, '.', ''),
            'received' => round((float)$ln['received_qty'], 3),
            'out' => round($out, 6),
            'pack' => $isPack ? (float)$ln['pack_size_snapshot'] : 0,
            'pack_name' => $isPack ? (string)($ln['pack_name_snapshot'] ?: 'pack') : '',
            'unit_cost' => number_format((float)$ln['unit_cost'], 4, '.', ''),
            'non_stock' => empty($ln['ingredient_id']),
        ];
    }
    $rcGridData = ['rows' => $rcGridRows, 'currency' => (string)$currency_symbol, 'reference' => (string)$po['reference'],
        'readOnly' => function_exists('rh_view_only_reason') && rh_view_only_reason() !== ''];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Purchase Orders — Stock Management</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@400;500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-styles.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-styles.css'); ?>">
    <link rel="stylesheet" href="css/admin-components.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-components.css'); ?>">
    <?php if ($rcGridData): ?><link rel="stylesheet" href="css/sheet-grid.css?v=<?php echo @filemtime(__DIR__ . '/css/sheet-grid.css'); ?>"><?php endif; ?>
    <style>
        .po-table { width:100%; border-collapse:collapse; background:#fff; border:1px solid #e6e0d6; }
        .po-table th, .po-table td { padding:10px 14px; border-bottom:1px solid #efeae1; font-size:.88rem; text-align:left; }
        .po-table th { background:#faf8f4; font-size:.72rem; text-transform:uppercase; letter-spacing:.05em; color:#8a8172; }
        .po-table td.num, .po-table th.num { text-align:right; font-variant-numeric:tabular-nums; }
        .po-table tr:hover td { background:#faf8f4; }
        .badge { display:inline-block; padding:3px 11px; border-radius:20px; font-size:.72rem; font-weight:600; text-transform:capitalize; }
        .card { background:#fff; border:1px solid #e6e0d6; border-radius:2px; padding:18px 20px; margin-bottom:20px; box-shadow:0 2px 8px rgba(70,60,50,.06); }
        .card h3 { margin:0 0 14px; font-family:'Cormorant Garamond',serif; font-size:1.3rem; color:#3e3930; }
        .po-meta { display:grid; grid-template-columns:repeat(auto-fit,minmax(160px,1fr)); gap:14px; }
        .po-meta .lbl { font-size:.72rem; text-transform:uppercase; letter-spacing:.05em; color:#8a8172; }
        .po-meta .val { font-size:.95rem; color:#3e3930; }
        .row-form { display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap; }
        .row-form label { display:block; font-size:.72rem; text-transform:uppercase; letter-spacing:.04em; color:#8a8172; margin-bottom:4px; }
        .row-form input, .row-form select { padding:8px 10px; border:1px solid #d3cbc0; border-radius:2px; font-family:inherit; font-size:.88rem; background:#fff; }
        .btn { padding:9px 16px; border:none; border-radius:2px; cursor:pointer; font-family:inherit; font-size:.86rem; }
        .btn-primary { background:#7E684B; color:#fff; }
        .btn-ghost { background:transparent; border:1px solid #d3cbc0; color:#6a6255; }
        .btn-danger { background:#a25048; color:#fff; }
        .btn-sm { padding:5px 10px; font-size:.8rem; }
        .po-actions { display:flex; gap:10px; flex-wrap:wrap; margin-top:8px; }
        .mini { width:90px; }
        .recv-out { display:block; margin-top:3px; font-size:.74rem; color:#8a8172; white-space:nowrap; }
        .mono { font-variant-numeric:tabular-nums; }
        .po-link { color:#7E684B; text-decoration:none; font-weight:600; }
        .po-bud { margin-top:14px; }
        .po-bud h4 { margin:0 0 8px; font-size:.95rem; color:#3e3930; }
        .po-bud h4 small { font-weight:400; color:#8a8172; font-size:.78rem; margin-left:6px; }
        .po-neg { color:#8a3a3a; font-weight:600; }
        .card .po-bud-table, .po-bud-table { min-width:0; width:100%; border-collapse:collapse; background:#fff; border:1px solid #e6e0d6; }
        .po-bud-table th, .po-bud-table td { padding:9px 12px; border-bottom:1px solid #efeae1; font-size:.86rem; text-align:left; }
        .po-bud-table th { background:#faf8f4; font-size:.7rem; text-transform:uppercase; letter-spacing:.04em; color:#8a8172; }
        .po-bud-table .num { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
        .po-actions { align-items:flex-start; }
        .po-bud-ack { display:block; font-size:.84rem; color:#6a6255; margin-bottom:8px; max-width:420px; }
        .po-bud-ack input[type="text"] { display:block; width:100%; margin-top:4px; padding:8px 10px; border:1px solid #d3cbc0; border-radius:2px; font-family:inherit; box-sizing:border-box; }
        .po-bud-ack input[type="checkbox"] { margin-right:6px; }
        .po-bud-block { font-size:.84rem; color:#8a3a3a; background:#f0e3e3; padding:8px 12px; border-radius:2px; margin:0 0 8px; }
        .po-send { display:flex; flex-direction:column; align-items:flex-start; }
        .rc-note { display:block; width:100%; margin-top:4px; font-size:.8rem; box-sizing:border-box; }
        /* Touch widths (phones and tablets): every control in the receive area is a 44px target. */
        @media (max-width:1024px){
            .po-receive .rc-cell input:not([type="hidden"]), .po-receive .rc-cell select { min-height:44px; box-sizing:border-box; font-size:16px; padding:8px 10px; }
            .po-receive .rc-cell select { min-width:0; }
        }
        /* Phones and tablets: the shared admin card layout (admin-mobile.js, .mobile-enhanced) stacks each line and labels every cell from the header row.
           The receive cells take the full card width so the quantity, price, note and expiry are easy to read and hit. */
        @media (max-width:1024px){
            .po-table.po-receive.mobile-enhanced tbody tr > td[data-label="Item"] { grid-column:1 / -1; }
            .po-table.po-receive.mobile-enhanced tbody tr > td.rc-cell { grid-column:1 / -1; display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); gap:6px 8px; align-items:center; text-align:left; }
            .po-table.po-receive.mobile-enhanced tbody tr > td.rc-cell::before { grid-column:1 / -1; }
            .po-table.po-receive.mobile-enhanced tbody tr > td.rc-cell .mini, .po-table.po-receive.mobile-enhanced tbody tr > td.rc-cell input[type="date"] { width:100%; min-width:0; }
            .po-table.po-receive.mobile-enhanced tbody tr > td.rc-cell input[type="date"] { grid-column:1 / -1; }
            .po-table.po-receive.mobile-enhanced tbody tr > td.rc-cell .recv-out, .po-table.po-receive.mobile-enhanced tbody tr > td.rc-cell .rc-note { grid-column:1 / -1; margin-top:0; white-space:normal; text-align:left; }
        }
        @media (max-width:640px){ .po-bud-table th, .po-bud-table td { padding:7px 5px; font-size:.74rem; } .po-bud-table th { font-size:.62rem; letter-spacing:0; } .po-bud .badge { padding:2px 7px; font-size:.64rem; } }
        /* Receive sheet view (SHEET_VIEW_PLAN S9): Grid view / List view switch; in Grid view the receive table is hidden
           (its inputs are still what is posted) and "Receive stock" stays. */
        .rc-viewbar { display:flex; justify-content:flex-end; align-items:center; flex-wrap:wrap; gap:10px; margin:0 0 12px; }
        .rc-viewbar[hidden], .rc-grid-host[hidden], .rc-grid-note[hidden] { display:none; }
        .rc-grid-note, .rc-grid-hint { font-size:13px; color:#5f6b7a; }
        .rc-grid-host { margin:0 0 12px; }
        #receiveForm[data-rc-grid] .po-receive-wrap { display:none; }
        @media (pointer:coarse){
            .po-receive .rc-cell input:not([type="hidden"]), .po-receive .rc-cell select, #receiveForm .po-actions .btn, .rc-viewbar button { min-height:44px; box-sizing:border-box; }
        }
    </style>
</head>

<body>
    <?php require_once 'includes/admin-header.php'; ?>

    <div class="content">
        <div class="page-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
            <h2 class="page-title"><i class="fas fa-file-invoice" style="color:#7E684B;"></i> Purchase Orders</h2>
            <?php if ($viewId <= 0): ?>
                <button class="btn btn-primary" onclick="document.getElementById('newPoCard').scrollIntoView({behavior:'smooth'});"><i class="fas fa-plus"></i> New PO</button>
            <?php else: ?>
                <a href="purchase-orders.php" class="po-link"><i class="fas fa-arrow-left"></i> All purchase orders</a>
            <?php endif; ?>
        </div>

        <?php if ($message): showAlert($message, 'success'); endif; ?>
        <?php if ($error):   showAlert($error,   'error');   endif; ?>

        <?php if ($viewId > 0 && $po): ?>
            <?php [$fg, $bg] = $statusColors[$po['status']] ?? ['#555', '#eee']; ?>
            <div class="card">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;">
                    <h3><?php echo htmlspecialchars($po['reference']); ?></h3>
                    <span class="badge" style="color:<?php echo $fg; ?>;background:<?php echo $bg; ?>;"><?php echo htmlspecialchars($po['status']); ?></span>
                </div>
                <div class="po-meta">
                    <div><div class="lbl">Supplier</div><div class="val"><?php echo htmlspecialchars($po['supplier_name'] ?? 'Unassigned'); ?></div></div>
                    <div><div class="lbl">Order date</div><div class="val"><?php echo htmlspecialchars($po['order_date']); ?></div></div>
                    <div><div class="lbl">Expected</div><div class="val"><?php echo htmlspecialchars($po['expected_date'] ?? '—'); ?></div></div>
                    <div><div class="lbl">Total <i class="help" tabindex="0" role="button" aria-label="About order total" data-tip="What the order is worth: the sum of its line totals at the order prices. It can change when lines are added or edited.">?</i></div><div class="val"><?php echo htmlspecialchars($currency_symbol) . number_format((float)$po['total_cost'], 2); ?></div></div>
                    <div><div class="lbl">Raised by</div><div class="val"><?php echo htmlspecialchars($po['creator'] ?? '—'); ?></div></div>
                </div>
                <?php if (!empty($po['notes'])): ?>
                    <p style="margin-top:12px;color:#6a6255;"><?php echo nl2br(htmlspecialchars($po['notes'])); ?></p>
                <?php endif; ?>
                <?php if (!empty($po['budget_override_at'])): ?>
                    <p class="po-bud-block" style="margin-top:12px;"><i class="fas fa-scale-balanced"></i> Went over budget &mdash; approved by <?php echo htmlspecialchars((string)($po['budget_override_name'] ?? 'a manager')); ?>: <?php echo htmlspecialchars((string)$po['budget_override_reason']); ?></p>
                <?php endif; ?>
                <?php if ($budgetEffect && !empty($budgetEffect['rows'])): ?>
                    <div class="po-bud">
                        <h4><i class="fas fa-scale-balanced"></i> Budget effect <small>in <?php echo htmlspecialchars($currency_symbol); ?>, for <?php echo htmlspecialchars(date('F Y')); ?> &middot; <a class="po-link" href="stock-budget.php">open the budget</a></small></h4>
                        <div style="overflow-x:auto;"><table class="po-bud-table no-card-mobile no-auto-sort">
                            <thead><tr><th>Category</th><th class="num">Left now <i class="help" aria-label="About left now" data-tip="What is left of this budget line for the month before this order: budget minus received minus other orders already sent.">?</i></th><th class="num">This order <i class="help" aria-label="About this order" data-tip="The value of this order's lines in that category: quantity still to arrive times order price.">?</i></th><th class="num">Left after <i class="help" aria-label="About left after" data-tip="Left now minus This order. A minus figure means the order takes the budget over.">?</i></th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($budgetEffect['rows'] as $be): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($be['label']); ?></td>
                                    <td class="num"><?php echo number_format($be['left_before'], 0); ?></td>
                                    <td class="num"><?php echo number_format($be['po_value'], 0); ?></td>
                                    <td class="num<?php echo $be['over'] ? ' po-neg' : ''; ?>"><?php echo number_format($be['left_after'], 0); ?></td>
                                    <td><?php if ($be['over']): ?><span class="badge" style="color:#8a3a3a;background:#f0e3e3;"><?php echo $be['control'] === 'approval' ? 'Approval' : 'Over'; ?></span><?php else: ?><span class="badge" style="color:#2e6b34;background:#e3f0e4;">OK</span><?php endif; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    </div>
                <?php endif; ?>
                <div class="po-actions">
                    <?php if ($po['status'] === 'draft'):
                        $beOver = $budgetEffect['over'] ?? [];
                        $beNeeds = !empty($budgetEffect['needs_approval']);
                        $beBlocked = $beNeeds && !$canApproveBudget; ?>
                        <form method="POST" class="po-send" onsubmit="return confirm('Mark this PO as sent to the supplier?');">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                            <input type="hidden" name="action" value="send">
                            <input type="hidden" name="po_id" value="<?php echo (int)$po['id']; ?>">
                            <?php if ($beOver && !$beNeeds): ?>
                                <label class="po-bud-ack"><input type="checkbox" name="budget_confirm" value="1" required> I know this order goes over budget and I want to send it anyway</label>
                            <?php elseif ($beOver && $beNeeds && $canApproveBudget): ?>
                                <label class="po-bud-ack">Why is it going over budget? <span style="color:#a25048;">(needed to approve)</span>
                                    <input type="text" name="budget_reason" maxlength="500" minlength="5" required placeholder="Reason, at least 5 characters"></label>
                            <?php elseif ($beBlocked): ?>
                                <p class="po-bud-block"><i class="fas fa-lock"></i> This order takes the budget over and needs approval. A budget manager has to send it.</p>
                            <?php endif; ?>
                            <button class="btn btn-primary"<?php echo $beBlocked ? ' disabled' : ''; ?>><i class="fas fa-paper-plane"></i> Mark as sent</button>
                        </form>
                    <?php endif; ?>
                    <?php if (in_array($po['status'], ['draft','sent'], true)): ?>
                        <form method="POST" onsubmit="return confirm('Cancel this purchase order?');">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                            <input type="hidden" name="action" value="cancel">
                            <input type="hidden" name="po_id" value="<?php echo (int)$po['id']; ?>">
                            <button class="btn btn-danger"><i class="fas fa-ban"></i> Cancel</button>
                        </form>
                    <?php endif; ?>
                    <?php if (in_array($po['status'], ['partial','received','sent'], true)): ?>
                        <form method="POST" onsubmit="return confirm('Close this purchase order? Outstanding lines will not be received.');">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                            <input type="hidden" name="action" value="close">
                            <input type="hidden" name="po_id" value="<?php echo (int)$po['id']; ?>">
                            <button class="btn btn-ghost"><i class="fas fa-box-archive"></i> Close</button>
                        </form>
                    <?php endif; ?>
                    <button type="button" class="btn btn-ghost" onclick="window.print();"><i class="fas fa-print"></i> Print</button>
                </div>
            </div>

            <!-- Lines / Receiving -->
            <?php if ($rcGridData): ?>
            <div class="rc-viewbar" id="rcViewBar" hidden><span class="rc-grid-note" id="rcGridNote" role="status" hidden></span></div>
            <div class="rc-grid-host" id="rcGridHost" hidden></div>
            <script type="application/json" id="rcGridData"><?php echo json_encode($rcGridData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?></script>
            <?php endif; ?>
            <form method="POST" id="receiveForm" onsubmit="rcPackLines(this)">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="action" value="receive">
                <input type="hidden" name="po_id" value="<?php echo (int)$po['id']; ?>">
                <div class="po-receive-wrap" style="overflow-x:auto;"><table class="po-table po-receive">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th class="num">Ordered <i class="help" tabindex="0" role="button" aria-label="About quantity ordered" data-tip="How much you asked the supplier for on this line. Lines bought in packs also show the number of units.">?</i></th>
                            <th class="num">Received <i class="help" tabindex="0" role="button" aria-label="About quantity received" data-tip="How much of this line has been booked in so far, in the item&#x27;s own unit. More than ordered is flagged as over-delivered.">?</i></th>
                            <th class="num">Unit cost <i class="help" tabindex="0" role="button" aria-label="About unit cost" data-tip="The price per unit you agreed on this order. It is the order price, not the invoice price.">?</i></th>
                            <th class="num">Line total <i class="help" tabindex="0" role="button" aria-label="About line total" data-tip="Quantity ordered times the unit cost for this line.">?</i></th>
                            <?php if ($canReceive): ?><th class="num">Receive now <i class="help" tabindex="0" role="button" aria-label="About receive now" data-tip="How much has arrived in this delivery. Saving adds it to stock. Entering more than is outstanding counts as an over-delivery and needs a note.">?</i></th><th class="num">Price on invoice <i class="help" tabindex="0" role="button" aria-label="About price on invoice" data-tip="The price on the supplier&#x27;s invoice for this delivery. It sets the cost of the stock received; the order itself does not change.">?</i></th><th>Expiry <i class="help" tabindex="0" role="button" aria-label="About expiry date" data-tip="The use-by date of the stock in this delivery. Leave blank if it has none.">?</i></th><?php endif; ?>
                            <?php if ($isEditable): ?><th></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($lines)): ?>
                            <tr><td colspan="9" style="text-align:center;padding:24px;color:#8a8172;">No lines yet. Add items below.</td></tr>
                        <?php else: foreach ($lines as $ln):
                            $outstanding = (float)$ln['ordered_qty'] - (float)$ln['received_qty']; ?>
                            <tr>
                                <td data-label="Item">
                                    <strong><?php echo htmlspecialchars($ln['description']); ?></strong>
                                    <?php if (!empty($ln['unit'])): ?><span style="color:#8a8172;"> (<?php echo htmlspecialchars($ln['unit']); ?>)</span><?php endif; ?>
                                    <?php if (empty($ln['ingredient_id'])): ?><br><span style="color:#a06a3a;font-size:.76rem;">Non-stock line (no ingredient link)</span><?php endif; ?>
                                </td>
                                <td class="num" data-label="Ordered"><?php
                                    $lnPack = ($ln['order_in'] ?? 'unit') === 'pack' && (float)($ln['pack_size_snapshot'] ?? 0) > 0;
                                    if ($lnPack) {
                                        echo '<strong>' . htmlspecialchars(rh_pack_describe((float)$ln['ordered_qty'], (string)($ln['unit'] ?? ''), 'pack', (float)$ln['pack_size_snapshot'], (string)($ln['pack_name_snapshot'] ?? ''))) . '</strong>';
                                    } else {
                                        echo number_format((float)$ln['ordered_qty'], 3);
                                    } ?></td>
                                <td class="num" data-label="Received"><?php echo number_format((float)$ln['received_qty'], 3); ?>
                                    <?php if ((float)($ln['over_received_qty'] ?? 0) > 0): ?><br><span style="color:#a06a3a;font-size:.76rem;" title="<?php echo htmlspecialchars((string)($ln['over_note'] ?? '')); ?>"><i class="fas fa-flag"></i> over-delivered +<?php echo number_format((float)$ln['over_received_qty'], 3); ?><?php echo !empty($ln['over_note']) ? ': ' . htmlspecialchars((string)$ln['over_note']) : ''; ?></span><?php endif; ?>
                                </td>
                                <td class="num" data-label="Unit cost"><?php echo number_format((float)$ln['unit_cost'], 4); ?>
                                    <?php if ($lnPack): ?><br><span style="color:#8a8172;font-size:.76rem;"><?php echo htmlspecialchars($currency_symbol) . number_format((float)$ln['unit_cost'] * (float)$ln['pack_size_snapshot'], 2); ?> per <?php echo htmlspecialchars((string)($ln['pack_name_snapshot'] ?: 'pack')); ?></span><?php endif; ?></td>
                                <td class="num" data-label="Line total"><?php echo htmlspecialchars($currency_symbol) . number_format((float)$ln['line_total'], 2); ?></td>
                                <?php if ($canReceive): ?>
                                    <?php
                                        $rcPackSize = $lnPack ? (float)$ln['pack_size_snapshot'] : 0.0;
                                        $rcPackName = (string)($ln['pack_name_snapshot'] ?: 'pack');
                                        $rcUnit     = trim((string)($ln['unit'] ?? '')) !== '' ? (string)$ln['unit'] : 'unit';
                                        $rcOutPacks = $lnPack ? $outstanding / $rcPackSize : 0.0;
                                        // Pack lines are received in packs by default; if what is left is not a whole number of packs, start in units.
                                        $rcQtyInPack = $lnPack && ($outstanding <= 0.0001 || abs($rcOutPacks - round($rcOutPacks)) < 0.0005);
                                        $rcQtyVal    = $outstanding > 0 ? ($rcQtyInPack ? round($rcOutPacks) : round($outstanding, 3)) : 0;
                                        $rcCostVal   = (float)$ln['unit_cost'] > 0 ? ($lnPack ? round((float)$ln['unit_cost'] * $rcPackSize, 4) : (float)$ln['unit_cost']) : '';
                                    ?>
                                    <td class="num rc-cell" data-label="Receive now">
                                        <input type="hidden" name="line_id[]" value="<?php echo (int)$ln['id']; ?>">
                                        <input class="mini rc-qty" type="number" name="receive_qty[]" step="0.001" min="0"
                                               value="<?php echo htmlspecialchars((string)$rcQtyVal); ?>"
                                               title="<?php echo $outstanding > 0 ? htmlspecialchars((string)round($outstanding, 3)) . ' still outstanding. Entering more is an over-delivery and needs a note.' : 'Fully received. Entering a quantity is an over-delivery and needs a note.'; ?>">
                                        <?php if ($lnPack): ?>
                                            <select name="receive_qty_in[]" class="rc-qty-in" data-pack="<?php echo htmlspecialchars((string)$rcPackSize); ?>" data-last="<?php echo $rcQtyInPack ? 'pack' : 'unit'; ?>" onchange="rcSwitch(this, 'qty')" aria-label="Quantity typed in">
                                                <option value="pack"<?php echo $rcQtyInPack ? ' selected' : ''; ?>><?php echo htmlspecialchars(rh_pack_label($rcPackName, 2)); ?></option>
                                                <option value="unit"<?php echo $rcQtyInPack ? '' : ' selected'; ?>><?php echo htmlspecialchars(rh_unit_label($rcUnit, 2)); ?></option>
                                            </select>
                                        <?php else: ?>
                                            <input type="hidden" name="receive_qty_in[]" value="unit">
                                        <?php endif; ?>
                                        <span class="recv-out"><?php echo $outstanding > 0 ? number_format($outstanding, 3) . ' ' . htmlspecialchars((string)($ln['unit'] ?? '')) . ' outstanding' : 'fully received'; ?><?php if ($lnPack && $outstanding > 0): ?> (<?php echo htmlspecialchars(rh_pack_num($outstanding / (float)$ln['pack_size_snapshot'])); ?> <?php echo htmlspecialchars(rh_pack_label((string)($ln['pack_name_snapshot'] ?: 'pack'), $outstanding / (float)$ln['pack_size_snapshot'])); ?>)<?php endif; ?></span>
                                        <input class="rc-note" type="text" name="over_note[]" maxlength="200" placeholder="Only if more than ordered: why?" aria-label="Over-delivery note">
                                    </td>
                                    <td class="num rc-cell" data-label="Price on invoice">
                                        <input class="mini" type="number" name="receive_cost[]" step="0.0001" min="0"
                                               value="<?php echo htmlspecialchars((string)$rcCostVal); ?>"
                                               placeholder="<?php echo $lnPack ? 'Price per ' . htmlspecialchars($rcPackName) : 'Price per ' . htmlspecialchars($rcUnit); ?>"
                                               title="The price on the supplier's invoice. Leave it as it is if it matches the order; the order itself is not changed.">
                                        <?php if ($lnPack): ?>
                                            <select name="receive_cost_in[]" class="rc-cost-in" data-pack="<?php echo htmlspecialchars((string)$rcPackSize); ?>" data-last="pack" onchange="rcSwitch(this, 'cost')" aria-label="Price is per">
                                                <option value="pack" selected>per <?php echo htmlspecialchars($rcPackName); ?></option>
                                                <option value="unit">per <?php echo htmlspecialchars($rcUnit); ?></option>
                                            </select>
                                        <?php else: ?>
                                            <input type="hidden" name="receive_cost_in[]" value="unit">
                                            <span class="recv-out">per <?php echo htmlspecialchars($rcUnit); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="rc-cell" data-label="Expiry"><input type="date" name="expiry_date[]" aria-label="Expiry date"></td>
                                <?php endif; ?>
                                <?php if ($isEditable): ?>
                                    <td>
                                        <button type="submit" form="rm<?php echo (int)$ln['id']; ?>" class="btn btn-danger btn-sm" title="Remove line"><i class="fas fa-trash"></i></button>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table></div>
                <?php if ($canReceive): ?>
                    <div class="po-actions">
                        <button class="btn btn-primary" id="rcReceiveBtn" onclick="return confirm('Receive the entered quantities into stock?');"><i class="fas fa-truck-ramp-box"></i> Receive stock</button>
                    </div>
                <?php endif; ?>
            </form>

            <?php if ($isEditable): ?>
                <?php foreach ($lines as $ln): ?>
                    <form method="POST" id="rm<?php echo (int)$ln['id']; ?>" style="display:none;">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                        <input type="hidden" name="action" value="remove_line">
                        <input type="hidden" name="po_id" value="<?php echo (int)$po['id']; ?>">
                        <input type="hidden" name="line_id" value="<?php echo (int)$ln['id']; ?>">
                    </form>
                <?php endforeach; ?>

                <div class="card">
                    <h3>Add line</h3>
                    <form method="POST" class="row-form">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                        <input type="hidden" name="action" value="add_line">
                        <input type="hidden" name="po_id" value="<?php echo (int)$po['id']; ?>">
                        <div>
                            <label>Ingredient</label>
                            <select name="ingredient_id" id="al_ing" onchange="alFill(this)">
                                <option value="0">— Custom / non-stock —</option>
                                <?php foreach ($ingredients as $ing): ?>
                                    <option value="<?php echo (int)$ing['id']; ?>"
                                            data-unit="<?php echo htmlspecialchars($ing['unit']); ?>"
                                            data-cost="<?php echo htmlspecialchars((string)$ing['cost_per_unit']); ?>"
                                            data-pack-name="<?php echo htmlspecialchars((string)($ing['pack_size'] !== null && (float)$ing['pack_size'] > 0 ? ($ing['pack_name'] ?: 'pack') : '')); ?>"
                                            data-pack-size="<?php echo htmlspecialchars((string)((float)$ing['pack_size'] > 0 ? rtrim(rtrim(number_format((float)$ing['pack_size'], 3, '.', ''), '0'), '.') : '')); ?>">
                                        <?php echo htmlspecialchars($ing['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div><label>Description</label><input type="text" name="description" id="al_desc" maxlength="255" placeholder="Item name"></div>
                        <div><label>Unit</label><input type="text" name="unit" id="al_unit" maxlength="50" class="mini"></div>
                        <div id="al_orderin_wrap" hidden><label>Order in</label>
                            <select name="order_in" id="al_orderin" onchange="alPackChange()"><option value="unit">Units</option></select></div>
                        <div><label id="al_qty_lbl">Qty</label><input type="number" name="ordered_qty" id="al_qty" step="0.001" min="0.001" class="mini" required oninput="alPreview()"></div>
                        <div><label>Price</label><input type="number" name="unit_cost" id="al_cost" step="0.0001" min="0" class="mini" oninput="alPreview()"></div>
                        <div id="al_pricein_wrap" hidden><label>Price is per</label>
                            <select name="price_in" id="al_pricein" onchange="alPackChange()"><option value="unit">Unit</option></select></div>
                        <div><button class="btn btn-primary"><i class="fas fa-plus"></i> Add</button></div>
                    </form>
                    <p id="al_preview" style="margin:10px 0 0;color:#6a6255;font-size:.86rem;" hidden></p>
                </div>
            <?php endif; ?>

        <?php else: ?>
            <!-- LIST VIEW -->
            <table class="po-table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Supplier</th>
                        <th>Status</th>
                        <th class="num">Lines <i class="help" tabindex="0" role="button" aria-label="About lines" data-tip="How many different items are on this order.">?</i></th>
                        <th class="num">Total <i class="help" tabindex="0" role="button" aria-label="About total" data-tip="What the order is worth: the sum of its line totals at the order prices.">?</i></th>
                        <th>Order date</th>
                        <th>Expected <i class="help" tabindex="0" role="button" aria-label="About expected date" data-tip="The date the supplier is due to deliver, if one was entered.">?</i></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($listOrders)): ?>
                        <tr><td colspan="7" style="text-align:center;padding:26px;color:#8a8172;">No purchase orders yet. Create one below or from the Reorder / Buying report.</td></tr>
                    <?php else: foreach ($listOrders as $o): [$fg, $bg] = $statusColors[$o['status']] ?? ['#555', '#eee']; ?>
                        <tr onclick="location.href='purchase-orders.php?id=<?php echo (int)$o['id']; ?>'" style="cursor:pointer;">
                            <td><a class="po-link" href="purchase-orders.php?id=<?php echo (int)$o['id']; ?>"><?php echo htmlspecialchars($o['reference']); ?></a></td>
                            <td><?php echo htmlspecialchars($o['supplier_name'] ?? 'Unassigned'); ?></td>
                            <td><span class="badge" style="color:<?php echo $fg; ?>;background:<?php echo $bg; ?>;"><?php echo htmlspecialchars($o['status']); ?></span></td>
                            <td class="num"><?php echo (int)$o['line_count']; ?></td>
                            <td class="num"><?php echo htmlspecialchars($currency_symbol) . number_format((float)$o['total_cost'], 2); ?></td>
                            <td><?php echo htmlspecialchars($o['order_date']); ?></td>
                            <td><?php echo htmlspecialchars($o['expected_date'] ?? '—'); ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>

            <div class="card" id="newPoCard" style="margin-top:22px;">
                <h3>New purchase order</h3>
                <form method="POST" class="row-form">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    <input type="hidden" name="action" value="create">
                    <div>
                        <label>Supplier</label>
                        <select name="supplier_id">
                            <option value="0">— Unassigned —</option>
                            <?php foreach ($suppliers as $s): ?>
                                <option value="<?php echo (int)$s['id']; ?>"><?php echo htmlspecialchars($s['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div><label>Order date</label><input type="date" name="order_date" value="<?php echo date('Y-m-d'); ?>"></div>
                    <div><label>Expected date</label><input type="date" name="expected_date"></div>
                    <div style="flex:1;min-width:180px;"><label>Notes</label><input type="text" name="notes" maxlength="500" style="width:100%;"></div>
                    <div><button class="btn btn-primary"><i class="fas fa-plus"></i> Create draft</button></div>
                </form>
                <?php if (empty($suppliers)): ?>
                    <p style="color:#a06a3a;margin-top:10px;"><i class="fas fa-circle-info"></i> Tip: add <a class="po-link" href="stock-suppliers.php">suppliers</a> first to enable reorder grouping and traceability.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <script>
        var alPack = null; // {name, size} of the chosen item when it is bought in packs, else null
        function alOpts(sel, list) {
            sel.textContent = '';
            list.forEach(function (x) { var op = document.createElement('option'); op.value = x[0]; op.textContent = x[1]; sel.appendChild(op); });
        }
        function alMoney(n) { return n.toLocaleString('en-US', {maximumFractionDigits: 2}); }
        function alNum(n) { return parseFloat(n.toFixed(3)).toLocaleString('en-US', {maximumFractionDigits: 3}); }
        function alFill(sel) {
            var o = sel.options[sel.selectedIndex];
            var oi = document.getElementById('al_orderin'), pi = document.getElementById('al_pricein');
            alPack = null;
            if (!o || !o.value || o.value === '0') {
                alOpts(oi, [['unit', 'Units']]); alOpts(pi, [['unit', 'Unit']]);
                document.getElementById('al_orderin_wrap').hidden = true; document.getElementById('al_pricein_wrap').hidden = true;
                alPreview();
                return;
            }
            var unit = o.getAttribute('data-unit') || '';
            var size = parseFloat(o.getAttribute('data-pack-size') || '0');
            document.getElementById('al_desc').value = o.textContent.trim();
            document.getElementById('al_unit').value = unit;
            if (size > 0) {
                var pn = o.getAttribute('data-pack-name') || 'pack';
                alPack = {name: pn, size: size, unit: unit};
                alOpts(oi, [['pack', pn + 's (' + alNum(size) + ' ' + unit + ' each)'], ['unit', unit + ' (single)']]);
                alOpts(pi, [['pack', 'per ' + pn], ['unit', 'per ' + unit]]);
                alLastPriceIn = 'pack';
                document.getElementById('al_orderin_wrap').hidden = false; document.getElementById('al_pricein_wrap').hidden = false;
                // Packs by default; the item's current cost per unit becomes a price per pack.
                var cu = parseFloat(o.getAttribute('data-cost') || '0');
                document.getElementById('al_cost').value = cu > 0 ? parseFloat((cu * size).toFixed(2)) : '';
            } else {
                alOpts(oi, [['unit', 'Units']]); alOpts(pi, [['unit', 'Unit']]);
                document.getElementById('al_orderin_wrap').hidden = true; document.getElementById('al_pricein_wrap').hidden = true;
                document.getElementById('al_cost').value = o.getAttribute('data-cost') || '';
            }
            alPackChange();
        }
        // Switching what the price is "per" keeps the same money, re-expressed.
        var alLastPriceIn = 'pack';
        function alPackChange() {
            var pi = document.getElementById('al_pricein');
            var cost = document.getElementById('al_cost');
            if (alPack && pi.value !== alLastPriceIn && cost.value !== '') {
                var v = parseFloat(cost.value);
                cost.value = parseFloat((pi.value === 'unit' ? v / alPack.size : v * alPack.size).toFixed(4));
            }
            alLastPriceIn = pi.value;
            var oi = document.getElementById('al_orderin');
            document.getElementById('al_qty_lbl').textContent = alPack && oi.value === 'pack' ? 'How many ' + alPack.name + 's' : 'Qty';
            alPreview();
        }
        // Receive form: switching packs/units (or price per pack/unit) re-expresses the number already typed.
        // The server converts again from the pack size saved on the order line; this is only for the screen.
        function rcSwitch(sel, what) {
            var size = parseFloat(sel.getAttribute('data-pack') || '0');
            var last = sel.getAttribute('data-last');
            var cell = sel.parentNode;
            var inp = cell.querySelector(what === 'qty' ? 'input[name="receive_qty[]"]' : 'input[name="receive_cost[]"]');
            if (inp && size > 0 && inp.value !== '' && last !== sel.value) {
                var v = parseFloat(inp.value);
                if (!isNaN(v)) {
                    var toUnits = (what === 'qty') ? (sel.value === 'unit') : (sel.value === 'pack');
                    inp.value = parseFloat((toUnits ? v * size : v / size).toFixed(what === 'qty' ? 3 : 4));
                }
            }
            sel.setAttribute('data-last', sel.value);
        }
        /* Receiving a big order posts ~8 fields per line; PHP drops everything past max_input_vars (1000) and the host
         * firewall can refuse it. So at submit the lines that have a quantity travel in a few JSON fields (lines_json[],
         * 50 lines each) and the per-line inputs are switched off for that one request. The server reads lines_json[]
         * first and the old arrays as a fallback. */
        function rcPackLines(form) {
            if (!form) return;
            form.querySelectorAll('input[data-rc-packed]').forEach(function (el) { el.remove(); });
            var fields = Array.from(form.querySelectorAll('[name$="[]"]'));
            if (!fields.length) return;
            var rows = [];
            form.querySelectorAll('input[name="line_id[]"]').forEach(function (idEl) {
                var cell = idEl.closest('tr');
                if (!cell) return;
                var get = function (n) { var el = cell.querySelector('[name="' + n + '[]"]'); return el ? el.value : ''; };
                var q = get('receive_qty');
                if (q === '') return;
                rows.push({ id: parseInt(idEl.value, 10), q: q, qi: get('receive_qty_in'), c: get('receive_cost'), ci: get('receive_cost_in'), e: get('expiry_date'), n: get('over_note') });
            });
            for (var i = 0; i < rows.length; i += 50) {
                var h = document.createElement('input');
                h.type = 'hidden';
                h.name = 'lines_json[]';
                h.value = JSON.stringify(rows.slice(i, i + 50));
                h.setAttribute('data-rc-packed', '1');
                form.appendChild(h);
            }
            /* Disabled only while the browser builds the request (it does that before this timer fires), so a cancelled
             * send or a page restored from history leaves the inputs usable. */
            fields.forEach(function (el) { el.disabled = true; });
            setTimeout(function () {
                fields.forEach(function (el) { el.disabled = false; });
                form.querySelectorAll('input[data-rc-packed]').forEach(function (el) { el.remove(); });
            }, 0);
        }
        function alPreview() {
            var p = document.getElementById('al_preview');
            var q = parseFloat(document.getElementById('al_qty').value);
            var c = parseFloat(document.getElementById('al_cost').value);
            if (!alPack || !(q > 0)) { p.hidden = true; return; }
            var oi = document.getElementById('al_orderin').value, pi = document.getElementById('al_pricein').value;
            var units = oi === 'pack' ? q * alPack.size : q;
            var txt = (oi === 'pack' ? alNum(q) + ' ' + alPack.name + (q === 1 ? '' : 's') + ' = ' : '') + alNum(units) + ' ' + (units === 1 || !/^[a-z]{4,}$/i.test(alPack.unit) || /s$/i.test(alPack.unit) ? alPack.unit : alPack.unit + 's');
            if (c >= 0 && !isNaN(c)) {
                var perUnit = pi === 'pack' ? c / alPack.size : c;
                txt += ' \u00b7 ' + alMoney(perUnit) + ' each \u00b7 line total ' + alMoney(Math.round(units * perUnit * 100) / 100);
            }
            p.textContent = txt; p.hidden = false;
        }
    </script>
    <?php if ($rcGridData): ?>
    <script src="js/sheet-grid.js?v=<?php echo @filemtime(__DIR__ . '/js/sheet-grid.js'); ?>"></script>
    <script src="js/sheet-review.js?v=<?php echo @filemtime(__DIR__ . '/js/sheet-review.js'); ?>"></script>
    <script src="js/po-receive-grid.js?v=<?php echo @filemtime(__DIR__ . '/js/po-receive-grid.js'); ?>"></script>
    <?php endif; ?>

    <?php require_once 'includes/admin-footer.php'; ?>
</body>
</html>
