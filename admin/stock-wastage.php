<?php

/**
 * Stock Management — Wastage Log
 *
 * Bulk daily wastage entry + history with cost analytics.
 */
require_once 'admin-init.php';
require_once '../includes/alert.php';
require_once __DIR__ . '/../includes/form-validation.php';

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

if (!$error && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!validateCsrfToken($token)) {
        $error = 'Security token invalid.';
    } else {
        try {
            $date    = (string)($_POST['recorded_date'] ?? '');
            $dateObj = DateTime::createFromFormat('!Y-m-d', $date);
            if (!$dateObj || $dateObj->format('Y-m-d') !== $date || $date > date('Y-m-d')) {
                throw new RuntimeException('Enter a valid wastage date (not in the future).');
            }
            $ingIds  = $_POST['ingredient_id'] ?? [];
            $qtys    = $_POST['quantity'] ?? [];
            $reasons = $_POST['reason'] ?? [];

            if (!is_array($ingIds) || !is_array($qtys) || !is_array($reasons)) {
                throw new RuntimeException('Wastage rows are malformed.');
            }
            $count = count($ingIds);
            $saved = 0;
            $bookedNow = false;
            $hasCountedAt = null;

            // Validate every filled row before anything is written.
            for ($k = 0; $k < $count; $k++) {
                $qRaw = trim((string)($qtys[$k] ?? ''));
                $iidChk = (int)($ingIds[$k] ?? 0);
                if ($qRaw === '' && $iidChk <= 0) continue;
                if ($qRaw === '' || (is_numeric($qRaw) && (float)$qRaw == 0.0)) continue; // untouched row
                if (!is_numeric($qRaw) || (float)$qRaw < 0) {
                    throw new RuntimeException('Wastage quantity must be a number greater than zero (row ' . ($k + 1) . ').');
                }
                if ((float)$qRaw > 99999999) {
                    throw new RuntimeException('Wastage quantity is too large (row ' . ($k + 1) . ').');
                }
                if ($iidChk <= 0) {
                    throw new RuntimeException('Choose an ingredient for row ' . ($k + 1) . '.');
                }
                if (mb_strlen(rh_clean_text($reasons[$k] ?? '')) > 255) {
                    throw new RuntimeException('Reason is too long (255 characters maximum, row ' . ($k + 1) . ').');
                }
            }

            // Double-submit guard: an identical submission from this session within 15 seconds is a double click.
            $wastageFp = md5(json_encode([$date, array_values($ingIds), array_values($qtys), array_values($reasons)]));
            if (($_SESSION['wastage_last_fp'] ?? '') === $wastageFp && (time() - (int)($_SESSION['wastage_last_at'] ?? 0)) < 15) {
                throw new RuntimeException('This wastage was just recorded - duplicate submission ignored.');
            }

            $pdo->beginTransaction();
            $costSel = $pdo->prepare("SELECT cost_per_unit, current_quantity FROM stock_ingredients WHERE id = ? FOR UPDATE");
            $wIns = $pdo->prepare("
                INSERT INTO stock_wastage (ingredient_id, batch_id, quantity, cost_per_unit, wastage_cost, reason, recorded_date, recorded_by)
                VALUES (?, NULL, ?, ?, ?, ?, ?, ?)
            ");
            // Update only the reason on the stock_adjustments record — cost_at_time is already set
            // correctly by deductStockBatchFIFO using actual FIFO batch weighted average.
            $adjReasonUpd = $pdo->prepare('UPDATE stock_adjustments SET reason = ? WHERE id = ?');
            $wastageActualCostUpd = $pdo->prepare('UPDATE stock_wastage SET cost_per_unit = ?, wastage_cost = quantity * ? WHERE id = ?');

            for ($k = 0; $k < $count; $k++) {
                $iid = (int)($ingIds[$k] ?? 0);
                $q = (float)($qtys[$k] ?? 0);
                $rs = mb_substr(rh_clean_text($reasons[$k] ?? ''), 0, 255);
                if ($rs === '') $rs = 'Wastage';
                if ($iid <= 0 || $q <= 0) continue;

                $costSel->execute([$iid]);
                $row = $costSel->fetch(PDO::FETCH_ASSOC);
                if (!$row) continue;
                $cost = (float)$row['cost_per_unit'];
                $currentQty = (float)$row['current_quantity'];

                // A loss dated before an APPROVED count of this item is already in that count's shortage:
                // booking it as well would take it off stock twice.
                if ($date < date('Y-m-d')) {
                    if ($hasCountedAt === null) {
                        $hasCountedAt = (bool)$pdo->query("SHOW COLUMNS FROM stock_count_lines LIKE 'counted_at'")->fetch(); // migration 062
                    }
                    $laterCnt = $pdo->prepare("SELECT sc.count_date, i.name FROM stock_counts sc
                                               INNER JOIN stock_count_lines scl ON scl.count_id = sc.id
                                               INNER JOIN stock_ingredients i ON i.id = scl.ingredient_id
                                               WHERE sc.status = 'approved' AND scl.ingredient_id = ? AND sc.count_date > ?"
                                               . ($hasCountedAt ? " AND scl.counted_at IS NOT NULL" : "") . "
                                               ORDER BY sc.count_date DESC LIMIT 1");
                    $laterCnt->execute([$iid, $date]);
                    if ($lc = $laterCnt->fetch(PDO::FETCH_ASSOC)) {
                        throw new RuntimeException('"' . $lc['name'] . '": this loss is already in the count of ' . date('j M Y', strtotime((string)$lc['count_date']))
                            . ' (that count found what was really on the shelf). Nothing was recorded.');
                    }
                }

                if ($q > $currentQty + 0.0001) {
                    throw new RuntimeException('Wastage quantity exceeds current stock for ingredient #' . $iid . '.');
                }

                $wIns->execute([$iid, $q, $cost, $q * $cost, $rs, $date, $user['id']]);
                $wastageId = (int)$pdo->lastInsertId();

                if (!function_exists('deductStockBatchFIFO')) {
                    throw new RuntimeException('Stock engine helper deductStockBatchFIFO is missing.');
                }
                if (function_exists('ensureStockBatchCoverageForDeduction')) {
                    ensureStockBatchCoverageForDeduction(
                        $iid,
                        $q,
                        $cost,
                        $user['id'],
                        'Auto batch sync before wastage entry ' . $wastageId
                    );
                }

                $adjId = (int)(deductStockBatchFIFO($iid, $q, 'wastage', $wastageId, $user['id']) ?? 0);
                if ($adjId <= 0) {
                    throw new RuntimeException('Failed to apply wastage deduction for ingredient #' . $iid . '.');
                }
                $adjReasonUpd->execute([mb_substr($rs, 0, 255), $adjId]);
                // Backdated entry: stamp the ledger row with the recorded date (time stays "now") so the
                // Yield / Usage tabs, which filter stock_adjustments.created_at, agree with this page.
                if ($date < date('Y-m-d')) {
                    // Do not backdate into an open stock count's window (its approval would deduct it again).
                    $openCnt = $pdo->prepare("SELECT COUNT(*) FROM stock_counts sc INNER JOIN stock_count_lines scl ON scl.count_id = sc.id
                                              WHERE sc.status IN ('draft','submitted') AND scl.ingredient_id = ?");
                    $openCnt->execute([$iid]);
                    if ((int)$openCnt->fetchColumn() > 0) {
                        $bookedNow = true;
                    } else {
                        $pdo->prepare('UPDATE stock_adjustments SET created_at = ? WHERE id = ?')->execute([$date . ' ' . date('H:i:s'), $adjId]);
                    }
                }
                // Backfill wastage record with actual FIFO weighted cost (more accurate than ingredient average)
                $actualCostStmt = $pdo->prepare('SELECT cost_at_time FROM stock_adjustments WHERE id = ? LIMIT 1');
                $actualCostStmt->execute([$adjId]);
                $actualCost = (float)($actualCostStmt->fetchColumn() ?: $cost);
                $wastageActualCostUpd->execute([$actualCost, $actualCost, $wastageId]);
                $saved++;
            }
            if ($saved === 0) throw new RuntimeException('No valid wastage rows submitted.');
            $pdo->commit();
            $_SESSION['wastage_last_fp'] = $wastageFp;
            $_SESSION['wastage_last_at'] = time();

            $message = "{$saved} wastage entry(ies) recorded.";
            if ($bookedNow) {
                $message .= ' Some entries were dated for reports but booked now in the stock ledger because a stock count is open for those ingredients.';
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
    header('Location: stock-wastage.php');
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

$ingredients = [];
$entries = [];
$daysSinceLast = null;
$totalThisMonth = 0;
$totalLastMonth = 0;
$topWastedItems = [];

if (!$error || strpos($error, 'not yet') === false) {
    try {
        $ingredients = $pdo->query("SELECT id, name, unit, cost_per_unit, current_quantity FROM stock_ingredients WHERE is_archived = 0 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

        $entries = $pdo->query("
            SELECT w.*, i.name AS ingredient_name, i.unit, u.full_name AS recorded_by_name
            FROM stock_wastage w
            INNER JOIN stock_ingredients i ON i.id = w.ingredient_id
            LEFT JOIN admin_users u ON u.id = w.recorded_by
            ORDER BY w.recorded_date DESC, w.created_at DESC
            LIMIT 2000
        ")->fetchAll(PDO::FETCH_ASSOC);
        $entries = rh_stock_measure_attach($pdo, $entries, 'ingredient_id'); // display only: "2 bottles + 7 shots"

        $stmt = $pdo->query("SELECT MAX(recorded_date) FROM stock_wastage");
        $last = $stmt->fetchColumn();
        if ($last) {
            $daysSinceLast = (int)((new DateTime('today'))->diff(new DateTime($last))->format('%r%a'));
            $daysSinceLast = abs($daysSinceLast);
        }

        $totalThisMonth = (float)$pdo->query("SELECT COALESCE(SUM(wastage_cost), 0) FROM stock_wastage WHERE YEAR(recorded_date) = YEAR(CURDATE()) AND MONTH(recorded_date) = MONTH(CURDATE())")->fetchColumn();
        $totalLastMonth = (float)$pdo->query("SELECT COALESCE(SUM(wastage_cost), 0) FROM stock_wastage WHERE YEAR(recorded_date) = YEAR(CURDATE() - INTERVAL 1 MONTH) AND MONTH(recorded_date) = MONTH(CURDATE() - INTERVAL 1 MONTH)")->fetchColumn();

        $topWastedItems = $pdo->query("
            SELECT i.id, i.name, i.unit, SUM(w.quantity) AS total_qty, SUM(w.wastage_cost) AS total_cost
            FROM stock_wastage w
            INNER JOIN stock_ingredients i ON i.id = w.ingredient_id
            WHERE w.recorded_date > DATE_SUB(CURDATE(), INTERVAL 30 DAY)
            GROUP BY i.id, i.name, i.unit
            ORDER BY total_cost DESC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);
        $topWastedItems = rh_stock_measure_attach($pdo, $topWastedItems); // display only
    } catch (Throwable $e) {
        $error = 'Failed to load: ' . $e->getMessage();
    }
}

$wastageMonthDelta = $totalThisMonth - $totalLastMonth;
$wastageMonthDeltaPct = $totalLastMonth > 0
    ? round(($wastageMonthDelta / $totalLastMonth) * 100, 1)
    : null;

$csrf_token = generateCsrfToken();

/* Sheet view (SHEET_VIEW_PLAN S7, owner FEATURE 2026-11-26): one grid row per stock item for js/stock-wastage-grid.js. The
 * grid only fills the form below (one line per item with an amount); the form posts to the save above as it always has
 * (same checks, one transaction). "In stock" is shown, never changed here. */
$wsGridData = null;
if (!$error && $ingredients) {
    $wsGridData = [
        'rows' => array_map(static fn($i) => ['id' => (int)$i['id'], 'name' => (string)$i['name'], 'unit' => (string)$i['unit'],
            'on_hand' => round((float)($i['current_quantity'] ?? 0), 3),
            // The item's current cost per unit, the figure the save first records the wastage at (before the FIFO batch cost
            // replaces it): the review list shows quantity x this as an estimate only.
            'cpu' => round((float)($i['cost_per_unit'] ?? 0), 4)], $ingredients),
        'currency' => (string)$currency_symbol,
        'reasons' => ['Spoiled', 'Breakage', 'Over-prepared', 'Customer return', 'Trim/peel waste', 'Burnt', 'Spilled', 'Other'],
        'readOnly' => function_exists('rh_view_only_reason') && rh_view_only_reason() !== ''
    ];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Wastage Log — Stock Management</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@400;500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-styles.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-styles.css'); ?>">
    <link rel="stylesheet" href="css/admin-components.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-components.css'); ?>">
    <link rel="stylesheet" href="css/stock-wastage.css?v=<?php echo @filemtime(__DIR__ . '/css/stock-wastage.css'); ?>">
    <?php if ($wsGridData): ?><link rel="stylesheet" href="css/sheet-grid.css?v=<?php echo @filemtime(__DIR__ . '/css/sheet-grid.css'); ?>"><?php endif; ?>
</head>

<body>
    <?php require_once 'includes/admin-header.php'; ?>

    <div class="content">
        <div class="page-header">
            <h2 class="page-title"><i class="fas fa-trash-alt" style="color:#7E684B;"></i> Wastage Log</h2>
        </div>

        <?php if ($message): showAlert($message, 'success');
        endif; ?>
        <?php if ($error):   showAlert($error,   'error');
        endif; ?>

        <?php if ($daysSinceLast !== null && $daysSinceLast > 3): ?>
            <div class="reminder-banner">
                <i class="fas fa-exclamation-triangle"></i> It has been <strong><?php echo $daysSinceLast; ?> days</strong> since the last wastage entry. Daily logging keeps inventory accurate.
            </div>
        <?php elseif ($daysSinceLast === null): ?>
            <div class="reminder-banner">
                <i class="fas fa-info-circle"></i> No wastage has been recorded yet. Use the form below to log spoilage, breakage and over-prep.
            </div>
        <?php endif; ?>

        <div class="ck-kpis ck-kpis--3">
            <button type="button" class="ck-kpi ck-kpi--warn js-stock-wastage-insight-trigger"
                data-insight-key="this-month"
                data-insight-title="Current Month Wastage"
                aria-label="Open current month wastage insight">
                <span class="ck-kpi__label">This month wastage <i class="help" aria-label="About this month wastage" data-tip="Cost of everything recorded as wasted with a date in the current calendar month.">?</i></span>
                <span class="ck-kpi__value ck-kpi__value--money"><span class="ck-cur"><?php echo htmlspecialchars($currency_symbol); ?></span> <?php echo number_format($totalThisMonth, 2); ?></span>
                <span class="ck-kpi__sub"><i class="fas fa-table-list"></i> Open detail</span>
            </button>

            <button type="button" class="ck-kpi js-stock-wastage-insight-trigger"
                data-insight-key="last-month"
                data-insight-title="Previous Month Baseline"
                aria-label="Open previous month baseline insight">
                <span class="ck-kpi__label">Last month <i class="help" aria-label="About last month wastage" data-tip="Cost of everything recorded as wasted with a date in the previous calendar month.">?</i></span>
                <span class="ck-kpi__value ck-kpi__value--money"><span class="ck-cur"><?php echo htmlspecialchars($currency_symbol); ?></span> <?php echo number_format($totalLastMonth, 2); ?></span>
                <span class="ck-kpi__sub"><i class="fas fa-table-list"></i> Open detail</span>
            </button>

            <button type="button" class="ck-kpi js-stock-wastage-insight-trigger"
                data-insight-key="recency"
                data-insight-title="Logging Recency Health"
                aria-label="Open wastage logging recency health">
                <span class="ck-kpi__label">Days since last entry <i class="help" aria-label="About days since last entry" data-tip="Days between today and the date of the newest wastage record. Daily logging keeps stock accurate.">?</i></span>
                <span class="ck-kpi__value"><?php echo $daysSinceLast === null ? '—' : $daysSinceLast; ?></span>
                <span class="ck-kpi__sub"><i class="fas fa-table-list"></i> Open detail</span>
            </button>
        </div>

        <div class="modal-overlay" id="stockWastageInsightModal" style="align-items:flex-start; padding-top:60px;">
            <div class="stock-insight-modal-box">
                <div class="modal-header stock-insight-modal-head">
                    <h3 id="stockWastageInsightTitle">Wastage Insight</h3>
                    <button type="button" class="modal-close stock-insight-close" onclick="closeStockWastageInsight()" aria-label="Close wastage insight">&times;</button>
                </div>
                <div class="modal-body" id="stockWastageInsightBody"></div>
                <div class="modal-footer">
                    <button type="button" class="btn-secondary" onclick="closeStockWastageInsight()">Close</button>
                </div>
            </div>
        </div>

        <template id="stock-wastage-insight-template-this-month">
            <p class="stock-insight-note">Current month wastage should be monitored against last month and top-loss ingredients to catch process drift quickly.</p>
            <table class="stock-insight-table">
                <tbody>
                    <tr><th>This month wastage</th><td><?php echo $currency_symbol . ' ' . number_format($totalThisMonth, 2); ?></td></tr>
                    <tr><th>Last month reference</th><td><?php echo $currency_symbol . ' ' . number_format($totalLastMonth, 2); ?></td></tr>
                    <tr><th>Delta vs last month</th><td><?php echo ($wastageMonthDelta >= 0 ? '+' : '') . $currency_symbol . ' ' . number_format($wastageMonthDelta, 2); ?></td></tr>
                    <tr><th>Delta percent</th><td><?php echo $wastageMonthDeltaPct !== null ? (($wastageMonthDeltaPct >= 0 ? '+' : '') . $wastageMonthDeltaPct . '%') : 'No prior baseline'; ?></td></tr>
                </tbody>
            </table>
            <div class="stock-insight-actions">
                <a class="stock-insight-action" href="stock-wastage.php#wastageEntries">Review recent entries</a>
                <a class="stock-insight-action stock-insight-action--ghost" href="stock-wastage.php#wastage-entry-section">Record new wastage</a>
            </div>
        </template>

        <template id="stock-wastage-insight-template-last-month">
            <p class="stock-insight-note">Last month provides the baseline to evaluate whether this month is improving or deteriorating.</p>
            <table class="stock-insight-table">
                <tbody>
                    <tr><th>Last month wastage</th><td><?php echo $currency_symbol . ' ' . number_format($totalLastMonth, 2); ?></td></tr>
                    <tr><th>This month wastage</th><td><?php echo $currency_symbol . ' ' . number_format($totalThisMonth, 2); ?></td></tr>
                    <tr><th>Change amount</th><td><?php echo ($wastageMonthDelta >= 0 ? '+' : '') . $currency_symbol . ' ' . number_format($wastageMonthDelta, 2); ?></td></tr>
                    <tr><th>Change percent</th><td><?php echo $wastageMonthDeltaPct !== null ? (($wastageMonthDeltaPct >= 0 ? '+' : '') . $wastageMonthDeltaPct . '%') : 'No prior baseline'; ?></td></tr>
                </tbody>
            </table>
            <div class="stock-insight-actions">
                <a class="stock-insight-action" href="stock-wastage.php#wastageEntries">Open history view</a>
            </div>
        </template>

        <template id="stock-wastage-insight-template-recency">
            <p class="stock-insight-note">Recency checks whether wastage logging is consistently maintained for reliable inventory and cost reporting.</p>
            <table class="stock-insight-table">
                <tbody>
                    <tr><th>Days since last wastage entry</th><td><?php echo $daysSinceLast === null ? 'No entries yet' : number_format((int)$daysSinceLast); ?></td></tr>
                    <tr><th>Current month wastage</th><td><?php echo $currency_symbol . ' ' . number_format($totalThisMonth, 2); ?></td></tr>
                    <tr><th>Recommended cadence</th><td>Log daily or at each disposal event</td></tr>
                </tbody>
            </table>
            <div class="stock-insight-actions">
                <a class="stock-insight-action" href="stock-wastage.php#wastage-entry-section">Record new wastage now</a>
            </div>
        </template>

        <?php if (!empty($topWastedItems)): ?>
            <div class="wastage-card">
                <h4 class="wastage-card__title">Top wasted items (last 30 days)</h4>
                <table class="wastage-mini-table">
                    <?php foreach ($topWastedItems as $t): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($t['name']); ?></td>
                            <td class="wastage-mini-table__muted"<?php echo rh_stock_qty_sort_attr((float)$t['total_qty']); ?>><?php echo rh_stock_qty_html((float)$t['total_qty'], $t, (string)$t['unit']); ?></td>
                            <td class="wastage-mini-table__cost"><?php echo $currency_symbol . ' ' . number_format((float)$t['total_cost'], 2); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php endif; ?>

        <div class="wastage-card wastage-entry-card" id="wastage-entry-section">
            <h3 class="wastage-section-title">Record wastage</h3>
            <?php if ($wsGridData): ?>
            <div class="ws-viewbar" id="wsViewBar" hidden><span class="ws-grid-note" id="wsGridNote" role="status" hidden></span></div>
            <div class="ws-grid-host" id="wsGridHost" hidden></div>
            <script type="application/json" id="wsGridData"><?php echo json_encode($wsGridData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?></script>
            <?php endif; ?>
            <form method="POST" class="wastage-entry-form" id="wastageForm">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <div class="wastage-date-field">
                    <label for="wastage-recorded-date">Date</label>
                    <input id="wastage-recorded-date" type="date" name="recorded_date" value="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d'); ?>">
                </div>
                <div id="rows"></div>
                <div class="wastage-form-actions">
                    <button type="button" class="btn-secondary" onclick="addRow()"><i class="fas fa-plus"></i> Add row</button>
                    <button type="submit" class="btn-primary" id="wastageSaveBtn"><i class="fas fa-save"></i> Save wastage</button>
                </div>
            </form>
        </div>

        <h3 class="wastage-section-title wastage-section-title--entries" id="wastageEntries">Recent entries</h3>
        <div class="table-responsive" data-rh-results>
            <table class="stock-table">
                <thead>
                    <tr>
                        <th>Date <i class="help" tabindex="0" role="button" aria-label="About date" data-tip="The day the loss happened, which may be earlier than the day it was typed in. Months on this page follow this date.">?</i></th>
                        <th>Ingredient</th>
                        <th style="text-align:right;">Quantity <i class="help" tabindex="0" role="button" aria-label="About quantity" data-tip="How much was wasted, in the ingredient&#x27;s own unit.">?</i></th>
                        <th style="text-align:right;">Cost <i class="help" tabindex="0" role="button" aria-label="About cost" data-tip="What the wasted amount cost you, worked out when it was recorded: quantity times cost per unit.">?</i></th>
                        <th>Reason</th>
                        <th>Recorded by</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $entries_per_page    = 10;
                    $entries_page        = max(1, (int)($_GET['entries_page'] ?? 1));
                    $entries_total       = count($entries);
                    $entries_total_pages = $entries_total > 0 ? (int)ceil($entries_total / $entries_per_page) : 1;
                    $entries_display     = array_slice($entries, ($entries_page - 1) * $entries_per_page, $entries_per_page);
                    ?>
                    <?php foreach ($entries_display as $e): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($e['recorded_date']); ?></td>
                            <td><?php echo htmlspecialchars($e['ingredient_name']); ?></td>
                            <td style="text-align:right;"<?php echo rh_stock_qty_sort_attr((float)$e['quantity']); ?>><?php echo rh_stock_qty_html((float)$e['quantity'], $e, (string)$e['unit']); ?></td>
                            <td style="text-align:right;font-weight:600;"><?php echo $currency_symbol . ' ' . number_format((float)$e['wastage_cost'], 2); ?></td>
                            <td><?php echo htmlspecialchars($e['reason']); ?></td>
                            <td style="font-size:12px; color:#6c757d;"><?php echo htmlspecialchars($e['recorded_by_name'] ?: '—'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($entries)): ?>
                        <tr>
                            <td colspan="6" style="text-align:center;padding:30px;color:#6c757d;">No wastage entries yet.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($entries_total_pages > 1): ?>
            <nav style="display:flex;align-items:center;justify-content:center;gap:6px;padding:16px 0;flex-wrap:wrap;">
                <?php for ($pg = 1; $pg <= $entries_total_pages; $pg++):
                    $pgHref = 'stock-wastage.php?' . http_build_query(['entries_page' => $pg]);
                    $pgActive = ($pg === $entries_page);
                ?>
                    <a href="<?php echo htmlspecialchars($pgHref, ENT_QUOTES, 'UTF-8'); ?>"
                        style="padding:6px 12px;border:1px solid <?php echo $pgActive ? 'var(--color-primary,#766550)' : '#dee2e6'; ?>;background:<?php echo $pgActive ? 'var(--color-primary,#766550)' : '#fff'; ?>;color:<?php echo $pgActive ? '#fff' : '#374151'; ?>;border-radius:4px;font-size:13px;text-decoration:none;"><?php echo $pg; ?></a>
                <?php endfor; ?>
                <span style="padding:6px 8px;font-size:12px;color:#888;">
                    Showing <?php echo (($entries_page - 1) * $entries_per_page) + 1; ?>–<?php echo min($entries_page * $entries_per_page, $entries_total); ?> of <?php echo $entries_total; ?>
                </span>
            </nav>
        <?php endif; ?>
    </div>

    <?php require_once 'includes/admin-footer.php'; ?>
    <script>
        const ingredients = <?php echo json_encode(array_map(fn($i) => ['id' => (int)$i['id'], 'name' => $i['name'], 'unit' => $i['unit']], $ingredients)); ?>;
        const reasons = ['Spoiled', 'Breakage', 'Over-prepared', 'Customer return', 'Trim/peel waste', 'Burnt', 'Spilled', 'Other'];

        function addRow() {
            const rows = document.getElementById('rows');
            const r = document.createElement('div');
            r.className = 'form-row';
            r.innerHTML = `
                <select name="ingredient_id[]" required>
                    <option value="">Select ingredient...</option>
                    ${ingredients.map(i => `<option value="${i.id}" data-unit="${i.unit}">${i.name} (${i.unit})</option>`).join('')}
                </select>
                <input type="number" name="quantity[]" placeholder="Quantity" step="0.001" min="0" required>
                <select name="reason[]" required>
                    ${reasons.map(rs => `<option>${rs}</option>`).join('')}
                </select>
                <button type="button" class="form-row__remove" onclick="this.closest('.form-row').remove()" aria-label="Remove row"><i class="fas fa-times"></i></button>
            `;
            rows.appendChild(r);
        }

        function closeStockWastageInsight() {
            const modal = document.getElementById('stockWastageInsightModal');
            if (!modal) return;
            modal.classList.remove('active');
            if (!document.querySelector('.modal-overlay.active')) {
                document.body.classList.remove('modal-open');
            }
        }

        function openStockWastageInsight(triggerEl) {
            const key = triggerEl ? triggerEl.getAttribute('data-insight-key') : '';
            if (!key) return;

            const template = document.getElementById('stock-wastage-insight-template-' + key);
            const body = document.getElementById('stockWastageInsightBody');
            const title = document.getElementById('stockWastageInsightTitle');
            const modal = document.getElementById('stockWastageInsightModal');
            if (!template || !body || !title || !modal) return;

            title.textContent = triggerEl.getAttribute('data-insight-title') || 'Wastage Insight';
            body.innerHTML = template.innerHTML;
            modal.classList.add('active');
            document.body.classList.add('modal-open');
        }

        const wastageInsightModal = document.getElementById('stockWastageInsightModal');
        if (wastageInsightModal) {
            wastageInsightModal.addEventListener('click', function(e) {
                if (e.target === wastageInsightModal) {
                    closeStockWastageInsight();
                }
            });
        }

        if (!window.__stockWastageInsightHandlersBound) {
            document.addEventListener('click', function(e) {
                const trigger = e.target.closest('.js-stock-wastage-insight-trigger');
                if (!trigger) return;
                e.preventDefault();
                openStockWastageInsight(trigger);
            });

            document.addEventListener('keydown', function(e) {
                if (e.key !== 'Enter' && e.key !== ' ') return;
                const trigger = e.target && e.target.closest ? e.target.closest('.js-stock-wastage-insight-trigger') : null;
                if (!trigger) return;
                e.preventDefault();
                openStockWastageInsight(trigger);
            });

            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && document.getElementById('stockWastageInsightModal')?.classList.contains('active')) {
                    closeStockWastageInsight();
                }
            });

            window.__stockWastageInsightHandlersBound = true;
        }

        window.closeStockWastageInsight = closeStockWastageInsight;
        addRow();
    </script>
    <?php if ($wsGridData): ?>
    <script src="js/sheet-grid.js?v=<?php echo @filemtime(__DIR__ . '/js/sheet-grid.js'); ?>"></script>
    <script src="js/sheet-review.js?v=<?php echo @filemtime(__DIR__ . '/js/sheet-review.js'); ?>"></script>
    <script src="js/stock-wastage-grid.js?v=<?php echo @filemtime(__DIR__ . '/js/stock-wastage-grid.js'); ?>"></script>
    <?php endif; ?>
</body>

</html>

