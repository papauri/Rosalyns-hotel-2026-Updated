<?php
// Include admin initialization (PHP-only, no HTML output)
require_once 'admin-init.php';
/** @var array $user */
/** @var string $csrf_token */

require_once '../includes/modal.php';
require_once '../includes/alert.php';
require_once '../includes/room-management.php';
require_once '../includes/station-hours.php';
require_once '../includes/conference-pricing.php';
require_once __DIR__ . '/includes/receivables.php';
require_once __DIR__ . '/includes/front-desk-counts.php'; // arrivals / departures count rules shared with Bookings and End of Day
require_once __DIR__ . '/includes/events-gym-filters.php'; // gym member tab rules shared with Gym Members (pure)
require_once __DIR__ . '/includes/finance-refunds.php'; // rh_pay_count_day_sql: a refund counts on its payout day

$user = [
    'id' => $_SESSION['admin_user_id'],
    'username' => $_SESSION['admin_username'],
    'role' => $_SESSION['admin_role'],
    'full_name' => $_SESSION['admin_full_name']
];
$today = date('Y-m-d');
$roomServiceReminderTime = trim((string)getSetting('room_service_reminder_time', '12:00'));
if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $roomServiceReminderTime)) {
    $roomServiceReminderTime = '12:00';
}
$roomServiceReminderTimezone = trim((string)getSetting('site_timezone', date_default_timezone_get()));
if ($roomServiceReminderTimezone === '' || !in_array($roomServiceReminderTimezone, DateTimeZone::listIdentifiers(), true)) {
    $roomServiceReminderTimezone = 'Africa/Blantyre';
}
$roomServiceNow = new DateTimeImmutable('now', new DateTimeZone($roomServiceReminderTimezone));
$roomServiceReminderDueNow = $roomServiceNow->format('H:i') >= $roomServiceReminderTime;

// Default values so the template never sees undefined variables if DB queries fail
$upcoming_checkins = [];
$today_conference_events = [];
$upcoming_conferences = [];
$today_checkins = 0;
$today_checkouts = 0;
$pending_bookings = 0;
$current_guests = 0;
$pending_conference = 0;
$today_conferences = 0;
$ops = [
    'open_tabs' => 0,
    'open_tabs_value' => 0.0,
    'room_service_pending' => 0,
    'room_service_reminder_pending' => 0,
    'room_service_reminders_due' => 0,
    'kds_kitchen_pending' => 0,
    'kds_bar_pending' => 0,
    'kds_coffee_pending' => 0,
    'orders_today' => 0,
    'restaurant_rev_today' => 0.0,
];
$stock = [
    'low_stock' => 0,
    'never_stocked' => 0,
    'expiring_batches' => 0,
    'expired_batches' => 0,
    'wastage_today' => 0.0,
    'po_pending' => 0,
    'value_on_hand' => 0.0,
];
$finance = [
    'revenue_today' => 0.0,
    'payments_today' => 0,
    'outstanding' => 0.0,
    'outstanding_count' => 0,
    'refunds_pending' => 0,
    'failed' => false,
    'ledger_today' => 0.0,
];
$guestSvc = [
    'pending_reviews' => 0,
    'unread_contact' => 0,
    'pending_gym' => 0,
    'pending_events' => 0,
    'maintenance_open' => 0,
    'housekeeping_due' => 0,
];
$gymDash = [
    'active_members' => 0,
    'expiring_members' => 0,
];
$roomServiceQueue = [];
$roomServiceOpenCount = 0;
$dayProgress = ['arrived' => 0, 'departed' => 0];
$overdueDepartures = 0; // checked in past their checkout date
$departureList = [];
$weekAhead = [];
$revenueTrend = [];
$weekMoves = null; // the week's money movements card (set with the 7-day chart, dashboard_takings only)
$is_card_insight_ajax = isset($_GET['ajax']) && $_GET['ajax'] === 'card_insight';
$station_union_window = null;
$station_union_start_sql = '';
$station_union_end_sql = '';

try {
    if (function_exists('rh_station_union_business_window')) {
        $station_union_window = rh_station_union_business_window();
        $station_union_start_sql = (string)($station_union_window['start_sql'] ?? '');
        $station_union_end_sql = (string)($station_union_window['end_sql'] ?? '');
    }
} catch (Throwable $e) {
    $station_union_window = null;
    $station_union_start_sql = '';
    $station_union_end_sql = '';
}

// Resolve module flags once — used by both queries and HTML
// Every $mod_* flag below means "this module is on AND this user holds a permission
// for it": the widget, its query and its insight card all follow the flag, so a
// bookings-only receptionist gets bookings and a POS user gets POS, nothing else.
// $raw_* are the plain module switches, used where a figure must stay complete
// regardless of the viewer's other permissions (money totals).
$dash_uid = (int)$user['id'];
$dash_perm = static function (string ...$keys) use ($dash_uid): bool {
    foreach ($keys as $k) {
        if (hasPermission($dash_uid, $k)) { return true; }
    }
    return false;
};
// payments.php itself needs 'payments': refund-only users still see the refunds figure, but not as a link there.
$dash_can_open_payments = hasPermission($dash_uid, 'payments');
// Room-service reminder links only for people who can open that page (chip, drawer link, drawer row).
$dash_can_open_rsd = !function_exists('rhCanLinkTo') || rhCanLinkTo($dash_uid, 'room-service-dashboard.php');
// Same for the Stock dashboard and Reports links in the drawers.
$dash_can_open_stock_dash = !function_exists('rhCanLinkTo') || rhCanLinkTo($dash_uid, 'stock-dashboard.php');
$dash_can_open_reports = !function_exists('rhCanLinkTo') || rhCanLinkTo($dash_uid, 'reports.php');
$raw_bookings   = moduleEnabled('bookings');
$raw_pos        = moduleEnabled('pos');
$raw_conference = moduleEnabled('conference');
$raw_gym        = moduleEnabled('gym');
$raw_events     = function_exists('isEventsEnabled') && isEventsEnabled();

$mod_bookings    = $raw_bookings && $dash_perm('bookings');
$mod_housekeeping= moduleEnabled('housekeeping') && $dash_perm('housekeeping', 'room_maintenance');
$mod_roomboard   = ($raw_bookings || moduleEnabled('housekeeping')) && $dash_perm('room_dashboard');
$mod_pos         = $raw_pos && $dash_perm('pos_till', 'stock_orders', 'pos_accounting', 'pos_stations_overview', 'room_service_view', 'kds_view', 'bds_view', 'cds_view', 'kds_reports');
$mod_orders      = moduleEnabled('stock') && $dash_perm('stock_orders', 'pos_till');
$mod_stock       = moduleEnabled('stock') && $dash_perm('stock_dashboard', 'stock_management', 'stock_batches', 'stock_count', 'stock_wastage', 'stock_reports', 'stock_budget');
$mod_conference  = $raw_conference && $dash_perm('conference', 'conference_rooms', 'conference_financials');
$mod_gym         = $raw_gym && $dash_perm('gym', 'gym_checkin', 'gym_packages', 'gym_reports', 'gym_financials');
// Money figures (takings, owed to us, refunds, revenue trend) only for people who already see them on the
// finance pages: accounting, payments or reports (owner 2026-11-11: "too financial for the receptionist or
// other low tier users"). Taking a payment or printing a receipt no longer shows the hotel's totals.
$mod_finance     = moduleEnabled('finance') && $dash_perm('accounting', 'payments', 'reports');
// Finance guide link stays for everyone who handles payments at all.
$finance_guide   = moduleEnabled('finance') && $dash_perm('accounting', 'payments', 'reports', 'invoices', 'receipts', 'pos_accounting', 'payment_add', 'refund_payment');
$mod_website_cms = moduleEnabled('website_cms') && $dash_perm('reviews', 'contact', 'events_bookings', 'events');
$mod_station_kds = moduleEnabled('station_kds') && $dash_perm('kds_view', 'kds_reports');
$mod_station_bds = moduleEnabled('station_bds') && $dash_perm('bds_view', 'kds_reports');
$mod_station_cds = moduleEnabled('station_cds') && $dash_perm('cds_view', 'kds_reports');
$mod_station_room_service = moduleEnabled('station_room_service') && $dash_perm('room_service_view');
$mod_events      = $raw_events && $dash_perm('events', 'events_bookings');
// Room service lives in the POS module but needs bookings (rooms) to exist.
$mod_roomsvc     = $raw_pos && $raw_bookings && $dash_perm('room_service_view');
// Till sales are money: shown to the people who audit the till, and to finance.
// Owner 2026-11-11: the business's money standing is for the finance team and administrators only, one permission
// per card (admin/includes/permissions.php 'Dashboard figures'; role defaults: administrator + accountant).
$pos_sales       = $mod_pos && $dash_perm('dashboard_pos_sales');                     // till / restaurant sales card + till line
$show_takings    = moduleEnabled('finance') && $dash_perm('dashboard_takings');       // Takings today, 7-day chart, rooms & services line
$show_owed       = moduleEnabled('finance') && $dash_perm('dashboard_owed');          // Owed to us card + its details
// Presets that invoice a named client in advance and can therefore carry an
// outstanding balance. Pure-POS presets (bar, retail, supermarket) settle at
// the till, so an "Outstanding Balances" tile would always read zero for them.
// Computed from the plain module switches so the total is the same for every
// finance viewer whatever else they may open.
$mod_receivables = $raw_bookings || $raw_conference || $raw_gym || $raw_events;
// Till revenue must still reach the takings total when the viewer sees takings
// but not the till sales card.
$pos_rev_needed  = $raw_pos && ($pos_sales || $show_takings);
// Needs attention (owner 2026-11-12, admin/includes/dashboard-attention.php): one gate per item = its modules on and
// the permission of the list it counts. The panel, its counts, the popups and their endpoint all read these.
require_once __DIR__ . '/includes/dashboard-attention.php';
$dash_can = static function (string $page) use ($dash_uid): bool {
    return !function_exists('rhCanLinkTo') || rhCanLinkTo($dash_uid, $page);
};
$attnGate = rh_dash_attention_gates($dash_perm, static function (string $k): bool {
    return function_exists('rh_module_key_enabled') ? rh_module_key_enabled($k) : moduleEnabled($k);
});
$dash_open_tabs = $attnGate['open_tabs']; // open tabs tile, money line, popup and Needs-attention item: one rule
$dash_guest_queue_on = rh_dash_guest_services_gate($attnGate, $mod_bookings);
$dash_ops_queue_on = rh_dash_operations_gate($attnGate, $show_owed && $mod_receivables);
// A room-service order charged to a guest folio is not a till sale: it is already part of the guest's
// bill and is paid through a booking payment (End of Day excludes it the same way, eod-revenue.php).
// Without this it was counted once here and again when the folio was paid.
$posNotFolioSql = " AND NOT (order_type = 'room_service' AND EXISTS (SELECT 1 FROM booking_charges bc WHERE bc.stock_order_id = stock_orders.id))";
// Takings counts money actually collected: the statuses the End of Day cash view uses (paid / completed,
// plus payments since partly or fully refunded). 'partial' means not yet collected, so it is not takings.
$ledgerCollectedSql = "payment_status IN ('paid','completed','refunded','partially_refunded')";
// The End of Day cash view (eod-revenue.php rh_eod_cash_row_sql / finance-refunds.php rh_refund_payout_sql): every
// credit-note row is guest credit, not money. A payment made WITH a note is credit used, not money in; money moved
// ONTO a note is credit issued, not a refund paid out. Before 2026-11-25 the dashboard took those moves off takings.
$cashRowSql = "COALESCE(payment_method, '') <> 'credit_note'";
/**
 * Takings per day between two dates (Y-m-d, inclusive) in hotel time: ledger payments collected
 * (non-restaurant) plus POS sales paid (paid / completed / since-refunded / since-voided - the same sale
 * condition as End of Day, because the void of a paid order is paid back as a VOID refund row that is
 * subtracted below; room-service-on-folio left out), less refunds paid out that day. Days with no money are 0. Throws on a failed query so the
 * caller can show "unavailable" instead of a false 0.
 * $parts (optional, by reference) receives the same money split by where it came from, for the week's money
 * movements card: 'room' / 'conference' / 'event' / 'gym' (ledger by booking_type), 'pos', 'refunds' (positive) and
 * 'moved_to_credit' (information only, never taken off). Sources minus refunds always equals the sum of the days.
 */
$takingsByDay = static function (string $from, string $to, bool $withLedger, bool $withPos, ?array &$parts = null) use ($pdo, $ledgerCollectedSql, $posNotFolioSql, $cashRowSql): array {
    $by = [];
    $parts = ['room' => 0.0, 'conference' => 0.0, 'event' => 0.0, 'gym' => 0.0, 'pos' => 0.0, 'refunds' => 0.0, 'moved_to_credit' => 0.0];
    $add = static function (array $rows, int $sign, ?string $part) use (&$by, &$parts): void {
        foreach ($rows as $row) {
            $by[$row['d']] = ($by[$row['d']] ?? 0.0) + $sign * (float)$row['v'];
            $k = $part ?? (string)($row['t'] ?? '');
            if (isset($parts[$k])) { $parts[$k] += (float)$row['v']; }
            elseif ($k !== '') { $parts['room'] += (float)$row['v']; } // any other ledger type: never dropped from the split
        }
    };
    if ($withLedger) {
        $st = $pdo->prepare("SELECT DATE(payment_date) d, booking_type t, COALESCE(SUM(total_amount),0) v FROM payments
            WHERE DATE(payment_date) BETWEEN ? AND ? AND {$ledgerCollectedSql} AND {$cashRowSql}
              AND deleted_at IS NULL AND COALESCE(payment_type, '') <> 'refund' AND booking_type <> 'restaurant'
            GROUP BY DATE(payment_date), booking_type");
        $st->execute([$from, $to]);
        $add($st->fetchAll(PDO::FETCH_ASSOC), 1, null);
    }
    if ($withPos) {
        $st = $pdo->prepare("SELECT DATE(COALESCE(paid_at, created_at)) d, COALESCE(SUM(total_amount),0) v FROM stock_orders
            WHERE ((paid_at IS NOT NULL AND status IN ('paid','completed','refunded','voided')) OR (paid_at IS NULL AND status IN ('paid','completed')))
              AND DATE(COALESCE(paid_at, created_at)) BETWEEN ? AND ?{$posNotFolioSql}
            GROUP BY DATE(COALESCE(paid_at, created_at))");
        $st->execute([$from, $to]);
        $add($st->fetchAll(PDO::FETCH_ASSOC), 1, 'pos');
    }
    if ($withLedger || $withPos) {
        $typeSql = ($withLedger && $withPos) ? '' : ($withLedger ? " AND booking_type <> 'restaurant'" : " AND booking_type = 'restaurant'");
        // A refund counts on the day it was paid out (rh_pay_count_day_sql), as End of Day and Reports. Real payouts
        // only (rh_refund_payout_sql): money moved onto a credit note is guest credit and stays in takings.
        $st = $pdo->prepare("SELECT " . rh_pay_count_day_sql() . " d, COALESCE(SUM(" . rh_refund_amount_sql() . "),0) v FROM payments
            WHERE " . rh_pay_count_day_sql() . " BETWEEN ? AND ? AND " . rh_refund_payout_sql() . "
              AND deleted_at IS NULL{$typeSql}
            GROUP BY d");
        $st->execute([$from, $to]);
        $add($st->fetchAll(PDO::FETCH_ASSOC), -1, 'refunds');
        // Shown apart, never taken off: money moved onto a credit note in the period (guest credit issued).
        // Read only when the caller asked for the split.
        if (func_num_args() < 5) { return $by; }
        $st = $pdo->prepare("SELECT COALESCE(SUM(" . rh_refund_amount_sql() . "),0) FROM payments
            WHERE " . rh_pay_count_day_sql() . " BETWEEN ? AND ? AND " . rh_refund_to_credit_sql() . "
              AND deleted_at IS NULL{$typeSql}");
        $st->execute([$from, $to]);
        $parts['moved_to_credit'] = (float)$st->fetchColumn();
    }
    return $by;
};

if (!$is_card_insight_ajax) {

    // Fetch dashboard statistics — skip queries for disabled modules
    try {
        if ($mod_bookings) {
            $checkins_stmt = $pdo->prepare("SELECT COUNT(*) as count FROM bookings WHERE deleted_at IS NULL AND check_in_date = ? AND " . rh_fd_status_in_sql('status', rh_fd_still_to_arrive_statuses()));
            $checkins_stmt->execute([$today]);
            $today_checkins = $checkins_stmt->fetch(PDO::FETCH_ASSOC)['count'];

            $checkouts_stmt = $pdo->prepare("SELECT COUNT(*) as count FROM bookings WHERE deleted_at IS NULL AND check_out_date = ? AND status = 'checked-in'");
            $checkouts_stmt->execute([$today]);
            $today_checkouts = $checkouts_stmt->fetch(PDO::FETCH_ASSOC)['count'];

            $pending_stmt = $pdo->query("SELECT COUNT(*) as count FROM bookings WHERE deleted_at IS NULL AND status = 'pending'");
            $pending_bookings = $pending_stmt->fetch(PDO::FETCH_ASSOC)['count'];

            $current_stmt = $pdo->query("SELECT COUNT(*) as count FROM bookings WHERE deleted_at IS NULL AND status = 'checked-in'");
            $current_guests = $current_stmt->fetch(PDO::FETCH_ASSOC)['count'];

            $upcoming_stmt = $pdo->prepare("
                SELECT b.*, r.name as room_name,
                       ir.room_number as individual_room_number, ir.room_name as individual_room_name,
                       b.total_amount, b.amount_paid, b.amount_due, b.payment_status
                FROM bookings b
                LEFT JOIN rooms r ON b.room_id = r.id
                LEFT JOIN individual_rooms ir ON b.individual_room_id = ir.id
                WHERE b.deleted_at IS NULL AND b.check_in_date BETWEEN DATE_ADD(?, INTERVAL 1 DAY) AND DATE_ADD(?, INTERVAL 7 DAY)
                AND b.status IN ('pending', 'confirmed')
                ORDER BY b.check_in_date ASC
            ");
            $upcoming_stmt->execute([$today, $today]);
            $upcoming_checkins = $upcoming_stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        if ($mod_conference) {
            $pending_conf_stmt = $pdo->query("SELECT COUNT(*) as count FROM conference_inquiries WHERE status = 'pending'");
            $pending_conference = $pending_conf_stmt->fetch(PDO::FETCH_ASSOC)['count'];

            // Multi-day events (end_date, migration 061) count on every day of their range.
            $confTodayCond = rh_conf_has_end_date($pdo)
                ? "(event_date <= ? AND COALESCE(end_date, event_date) >= ?)"
                : "event_date = ?";
            $confTodayParams = rh_conf_has_end_date($pdo) ? [$today, $today] : [$today];
            $today_conf_stmt = $pdo->prepare("SELECT COUNT(*) as count FROM conference_inquiries WHERE {$confTodayCond} AND status IN ('confirmed', 'pending')");
            $today_conf_stmt->execute($confTodayParams);
            $today_conferences = $today_conf_stmt->fetch(PDO::FETCH_ASSOC)['count'];

            $today_conf_events_stmt = $pdo->prepare("
                SELECT ci.*, cr.name as room_name
                FROM conference_inquiries ci
                LEFT JOIN conference_rooms cr ON ci.conference_room_id = cr.id
                WHERE " . (rh_conf_has_end_date($pdo) ? "(ci.event_date <= ? AND COALESCE(ci.end_date, ci.event_date) >= ?)" : "ci.event_date = ?") . " AND ci.status IN ('confirmed', 'pending')
                ORDER BY ci.start_time ASC
            ");
            $today_conf_events_stmt->execute($confTodayParams);
            $today_conference_events = $today_conf_events_stmt->fetchAll(PDO::FETCH_ASSOC);

            $upcoming_conf_stmt = $pdo->prepare("
                SELECT ci.*, cr.name as room_name
                FROM conference_inquiries ci
                LEFT JOIN conference_rooms cr ON ci.conference_room_id = cr.id
                WHERE ci.event_date BETWEEN ? AND DATE_ADD(?, INTERVAL 7 DAY)
                AND ci.status IN ('pending', 'confirmed')
                ORDER BY ci.event_date ASC, ci.start_time ASC
            ");
            $upcoming_conf_stmt->execute([$today, $today]);
            $upcoming_conferences = $upcoming_conf_stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {
        $error = "Unable to load dashboard data.";
    }

    /* =======================================================================
 * Comprehensive operations / stock / finance / guest-services metrics.
 * Each block is wrapped so a single missing/legacy table never breaks the
 * dashboard — falls back to 0/empty arrays.
 * ======================================================================= */
    $ops = [
        'open_tabs'            => 0,
        'open_tabs_value'      => 0.0,
        'room_service_pending' => 0,
        'room_service_reminder_pending' => 0,
        'room_service_reminders_due' => 0,
        'kds_kitchen_pending'  => 0,
        'kds_bar_pending'      => 0,
        'kds_coffee_pending'   => 0,
        'orders_today'         => 0,
        'restaurant_rev_today' => 0.0,
    ];
    if ($mod_pos) {
        try {
            $r = $pdo->query("SELECT COUNT(*) c, COALESCE(SUM(total_amount),0) v FROM stock_orders WHERE status='placed'")->fetch(PDO::FETCH_ASSOC);
            $ops['open_tabs'] = (int)$r['c'];
            $ops['open_tabs_value'] = (float)$r['v'];
            if ($mod_roomsvc || $attnGate['room_service_open']) {
                $ops['room_service_pending'] = (int)$pdo->query("SELECT COUNT(*) FROM stock_orders WHERE order_type='room_service' AND " . rh_fd_status_in_sql('status', rh_fd_room_service_open_statuses()))->fetchColumn();
                $ops['room_service_reminder_pending'] = (int)$pdo->query("SELECT COUNT(*)
                    FROM bookings b
                    INNER JOIN individual_rooms ir ON ir.id = b.individual_room_id
                    WHERE b.deleted_at IS NULL AND b.status = 'checked-in'
                        AND b.individual_room_id IS NOT NULL
                        AND ir.is_active = 1
                            AND " . rh_fd_room_service_unserved_sql('b'))->fetchColumn();
                $ops['room_service_reminders_due'] = $roomServiceReminderDueNow ? (int)$ops['room_service_reminder_pending'] : 0;
            }
            $r = $pdo->query("SELECT COUNT(*) c, COALESCE(SUM(total_amount),0) v FROM stock_orders WHERE status IN ('paid','completed') AND DATE(COALESCE(paid_at, created_at))=CURDATE()" . $posNotFolioSql)->fetch(PDO::FETCH_ASSOC);
            $ops['orders_today'] = (int)$r['c'];
            $ops['restaurant_rev_today'] = (float)$r['v'];
        } catch (Throwable $e) { /* legacy schema — keep zeros */ }
    }

    if (!$mod_pos && $pos_rev_needed) {
        try {
            $ops['restaurant_rev_today'] = (float)$pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM stock_orders WHERE status IN ('paid','completed') AND DATE(COALESCE(paid_at, created_at))=CURDATE()" . $posNotFolioSql)->fetchColumn();
        } catch (Throwable $e) { /* legacy schema */ }
    }

    if ($mod_stock) {
        try {
            // ONE shared alert rule (config/database.php rh_stock_alert_summary): items never stocked add 0 here.
            $stockAlerts               = rh_stock_alert_summary($pdo, 8);
            $stock['low_stock']        = $stockAlerts['attention'];
            $stock['never_stocked']    = $stockAlerts['never_stocked'];
            $stock['expiring_batches'] = (int)$pdo->query("SELECT COUNT(*) FROM stock_batches WHERE status='active' AND quantity_remaining > 0 AND expiry_date IS NOT NULL AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)")->fetchColumn();
            $stock['expired_batches']  = (int)$pdo->query("SELECT COUNT(*) FROM stock_batches WHERE status='active' AND quantity_remaining > 0 AND expiry_date IS NOT NULL AND expiry_date < CURDATE()")->fetchColumn();
            $stock['wastage_today']    = (float)$pdo->query("SELECT COALESCE(SUM(quantity * COALESCE(cost_per_unit,0)),0) FROM stock_wastage WHERE DATE(created_at)=CURDATE()")->fetchColumn();
            $stock['low_items']        = array_map(static function (array $r): array {
                $r['min_quantity'] = $r['threshold']; // effective reorder threshold
                return $r;
            }, array_slice(array_merge($stockAlerts['out_items'], $stockAlerts['low_items']), 0, 8));
            $stock['low_items']        = rh_stock_measure_attach($pdo, $stock['low_items']); // display only: "2 bottles + 7 shots"
        } catch (Throwable $e) { /* fine */ }
    }

    if ($mod_finance || $show_takings || $show_owed) {
        try {
            // Each figure is read only for a viewer who may see it (owner 2026-11-11, 'Dashboard figures' permissions).
            if ($show_takings) {
            // Takings today = money collected today less refunds paid out today (the End of Day
            // "cash collected" rule). One helper feeds this KPI and the 7-day chart so they agree.
            // POS sales sync into payments as booking_type='restaurant', so the ledger sum leaves those
            // rows out and the POS side is added once from stock_orders.
            $r = $pdo->query("SELECT COUNT(*) c FROM payments WHERE DATE(payment_date)=CURDATE() AND {$ledgerCollectedSql} AND {$cashRowSql} AND deleted_at IS NULL AND COALESCE(payment_type, '') <> 'refund' AND booking_type <> 'restaurant'")->fetch(PDO::FETCH_ASSOC);
            $finance['payments_today'] = (int)$r['c'];
            $finance['revenue_today']  = (float)($takingsByDay($today, $today, true, $pos_rev_needed)[$today] ?? 0);
            $finance['ledger_today']   = (float)($takingsByDay($today, $today, true, false)[$today] ?? 0); // everything except the till
            }
            if ($show_owed && $mod_receivables) {
            // Outstanding receivables from every module this preset actually runs —
            // a gym must not be shown "bookings with amount due" it can never have.
            // One rule on every screen (admin/includes/receivables.php): rooms, confirmed conference / event / gym
            // accounts and open unpaid tabs. A source that can not be read shows "Unavailable", never a lower figure.
            $rcvDash = rh_receivable_summary($pdo, rh_receivable_mods());
            $finance['outstanding_count'] = $rcvDash['count'];
            $finance['outstanding']       = $rcvDash['total'];
            $finance['outstanding_failed'] = !empty($rcvDash['failed']);
            }
            if ($mod_finance) { // refunds to approve: a work queue for the finance pages' users, not the money standing
            $finance['refunds_pending']   = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE payment_type='refund' AND refund_status IN ('pending','processing') AND deleted_at IS NULL")->fetchColumn();
            }
        } catch (Throwable $e) { $finance['failed'] = true; /* shown as "unavailable", never as a false 0 */ }
    }

    try {
        if ($mod_website_cms) {
            $guestSvc['pending_reviews'] = (int)$pdo->query("SELECT COUNT(*) FROM reviews WHERE status='pending'")->fetchColumn();
            $guestSvc['unread_contact']  = (int)$pdo->query("SELECT COUNT(*) FROM contact_inquiries WHERE status='new'")->fetchColumn();
        }
        if ($mod_gym) {
            $guestSvc['pending_gym'] = (int)$pdo->query("SELECT COUNT(*) FROM gym_inquiries WHERE status='new'")->fetchColumn(); // = Gym Enquiries "New" tab
            // Membership register (gym_members) — guarded until its migration runs.
            try {
                // Same rules as the Gym Members Active / Expiring tabs (a lapsed member is Expired, not Active).
                $gmWhere = rh_gym_member_filter_where();
                $gymDash['active_members']   = (int)$pdo->query("SELECT COUNT(*) FROM gym_members WHERE " . $gmWhere['active'])->fetchColumn();
                $gymDash['expiring_members'] = (int)$pdo->query("SELECT COUNT(*) FROM gym_members WHERE " . $gmWhere['expiring'])->fetchColumn();
            } catch (Throwable $e) { /* table pending migration */ }
        }
        if ($mod_events) {
            try {
                $guestSvc['pending_events'] = (int)$pdo->query("SELECT COUNT(*) FROM event_inquiries WHERE status='pending'")->fetchColumn();
            } catch (Throwable $e) { $guestSvc['pending_events'] = 0; }
        }
        // Each figure is read when its Needs-attention item shows (rooms out of service follow the bookings module).
        if ($attnGate['rooms_out_of_service']) {
            $guestSvc['maintenance_open'] = rh_room_units_count(rh_fd_out_of_service_statuses()); // a joined room counts once
        }
        if ($attnGate['housekeeping_due']) {
            $guestSvc['housekeeping_due'] = (int)$pdo->query("SELECT COUNT(*) FROM housekeeping_assignments WHERE " . rh_fd_housekeeping_due_sql())->fetchColumn();
        }
    } catch (Throwable $e) { /* fine */ }

    if ($mod_roomsvc) {
        try {
            $roomServiceQueue = $pdo->query("
                SELECT o.id, o.reference, o.room_number, o.customer_name, o.total_amount, o.created_at, o.status,
                       TIMESTAMPDIFF(MINUTE, o.created_at, NOW()) AS age_min,
                       (SELECT COUNT(*) FROM stock_order_items i WHERE i.order_id=o.id) AS item_count
                FROM stock_orders o
                WHERE o.order_type='room_service' AND " . rh_fd_status_in_sql('o.status', rh_fd_room_service_open_statuses()) . "
                ORDER BY o.created_at ASC LIMIT 10
            ")->fetchAll(PDO::FETCH_ASSOC);
            // The tab badge counts every open order, not just the 10 listed.
            $roomServiceOpenCount = (int)$pdo->query("SELECT COUNT(*) FROM stock_orders WHERE order_type='room_service' AND " . rh_fd_status_in_sql('status', rh_fd_room_service_open_statuses()))->fetchColumn();
        } catch (Throwable $e) {
            $roomServiceQueue = [];
            $roomServiceOpenCount = 0;
        }
    }

    /* -----------------------------------------------------------------------
     * Cockpit extras: day progress, departures, 7-day takings trend.
     * Read-only and individually guarded like the blocks above.
     * --------------------------------------------------------------------- */
    if ($mod_bookings) {
        try {
            // Arrived today = checked in, including guests who already left the same day (rh_fd_arrived_statuses),
            // the rule the Today's Check-ins popup uses, so the KPI's "arrived / total" and the popup agree.
            $st = $pdo->prepare("SELECT
                    SUM(check_in_date = ? AND " . rh_fd_status_in_sql('status', rh_fd_arrived_statuses()) . ") AS arrived,
                    SUM(check_out_date = ? AND status = 'checked-out') AS departed
                FROM bookings
                WHERE deleted_at IS NULL AND (check_in_date = ? OR check_out_date = ?)");
            $st->execute([$today, $today, $today, $today]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $dayProgress['arrived']  = (int)($r['arrived'] ?? 0);
            $dayProgress['departed'] = (int)($r['departed'] ?? 0);

            // Everyone due out today (already departed ones included, so the list always matches
            // the Departures card) plus guests still checked in after their checkout date (overdue).
            $st = $pdo->prepare("SELECT b.id, b.booking_reference, b.guest_name, b.room_guest_name, b.check_in_date, b.check_out_date, b.number_of_nights,
                       b.amount_due, b.payment_status, b.status, r.name AS room_name,
                       ir.room_number AS individual_room_number, ir.room_name AS individual_room_name,
                       CASE WHEN b.status = 'checked-out' THEN 'departed'
                            WHEN b.check_out_date < ? THEN 'overdue' ELSE 'due' END AS departure_state
                FROM bookings b
                LEFT JOIN rooms r ON b.room_id = r.id
                LEFT JOIN individual_rooms ir ON b.individual_room_id = ir.id
                WHERE b.deleted_at IS NULL AND ((b.check_out_date = ? AND b.status IN ('checked-in', 'checked-out'))
                      OR (b.check_out_date < ? AND b.status = 'checked-in'))
                ORDER BY FIELD(departure_state, 'overdue', 'due', 'departed'), b.check_out_date ASC, b.amount_due DESC, b.guest_name ASC");
            $st->execute([$today, $today, $today]);
            $departureList = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($departureList as $d) {
                if ($d['departure_state'] === 'overdue') { $overdueDepartures++; }
            }
        } catch (Throwable $e) { /* keep defaults */ }
    }

    // Next 7 days of arrivals bucketed per day (from the list already loaded)
    for ($i = 1; $i <= 7; $i++) {
        $weekAhead[date('Y-m-d', strtotime($today . " +{$i} day"))] = 0;
    }
    foreach ($upcoming_checkins as $uc) {
        if (isset($weekAhead[$uc['check_in_date']])) {
            $weekAhead[$uc['check_in_date']]++;
        }
    }

    // Takings over the last 7 days: the same helper as the "Takings today" KPI (collected less
    // refunds paid out, POS added once), so today's bar always equals the KPI.
    for ($i = 6; $i >= 0; $i--) {
        $revenueTrend[date('Y-m-d', strtotime($today . " -{$i} day"))] = 0.0;
    }
    $trendStart = array_key_first($revenueTrend);
    if ($show_takings) { // the 7-day chart is takings: shown only with dashboard_takings (till included, as in the KPI)
        try {
            $weekParts = null;
            foreach ($takingsByDay($trendStart, $today, true, $pos_rev_needed, $weekParts) as $d => $v) {
                if (isset($revenueTrend[$d])) { $revenueTrend[$d] += (float)$v; }
            }
            // Week's money movements card (owner 2026-11-25): the same 7 days and the same rule as the chart, split
            // by where the money came from, with the 7 days before for comparison.
            $prevEnd = date('Y-m-d', strtotime($trendStart . ' -1 day'));
            $prevStart = date('Y-m-d', strtotime($trendStart . ' -7 day'));
            $weekMoves = [
                'from' => $trendStart, 'to' => $today, 'parts' => $weekParts,
                'net' => array_sum($revenueTrend),
                'prev_from' => $prevStart, 'prev_to' => $prevEnd,
                'prev_net' => array_sum($takingsByDay($prevStart, $prevEnd, true, $pos_rev_needed)),
            ];
        } catch (Throwable $e) { $finance['failed'] = true; $weekMoves = null; }
    }
}

if ($is_card_insight_ajax) {
    header('Content-Type: application/json; charset=utf-8');
    $currency_symbol = getSetting('currency_symbol');
    $card = trim((string)($_GET['card'] ?? ''));

    // Per-preset gate: an insight card is only served when its module is
    // enabled — mirrors the UI gating so disabled-module data can't be
    // fetched by direct URL on presets that hide those cards.
    $insightCardGates = [
        'checkins_today'            => $mod_bookings,
        'checkouts_today'           => $mod_bookings,
        'pending_bookings'          => $attnGate['pending_bookings'],
        'inhouse_guests'            => $mod_bookings,
        'expired_bookings'          => $mod_bookings && !rh_bookings_never_expire($pdo), // off while bookings never expire (Hotel Settings > Booking expiry)
        'pending_conference'        => $attnGate['pending_conference'], // the enquiry list needs 'conference'
        'today_conferences'         => $mod_conference,
        'outstanding_balances'      => $show_owed && $mod_receivables,
        'open_tabs'                 => $dash_open_tabs,
        'room_service_reminders_due'=> $attnGate['room_service_reminders'],
        'room_service_pending'      => $attnGate['room_service_open'],
        'kitchen_tickets'           => $mod_pos && $mod_station_kds,
        'bar_tickets'               => $mod_pos && $mod_station_bds,
        'coffee_tickets'            => $mod_pos && $mod_station_cds,
        'restaurant_revenue_today'  => $pos_sales,
        'total_revenue_today'       => $show_takings,
        // Same gate as its dashboard line; the refund rows themselves only for users who can open Payments.
        'refunds_pending'           => $attnGate['refunds_pending'] && $dash_can_open_payments,
        'stock_health'              => $mod_stock,
        'guest_services_queue'      => $dash_guest_queue_on,
        'operations_facilities'     => $dash_ops_queue_on,
        'room_status_overview'      => $mod_roomboard,
    ];
    $gateKey = str_starts_with($card, 'room_status_') ? 'room_status_overview' : $card;
    if (isset($insightCardGates[$gateKey]) && !$insightCardGates[$gateKey]) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'This insight is not available for the current business setup.']);
        exit;
    }
    $stationWindowStart = $station_union_start_sql;
    $stationWindowEnd = $station_union_end_sql;
    $stationWindowLabel = (string)($station_union_window['window_label'] ?? 'Current service window');
    $stationHoursLabel = (string)($station_union_window['hours_label'] ?? '');

    $formatMoney = static function (float $amount) use ($currency_symbol): string {
        return $currency_symbol . number_format($amount, 2);
    };
    $formatDateTime = static function (?string $raw): string {
        $value = trim((string)($raw ?? ''));
        if ($value === '') {
            return '—';
        }
        $ts = strtotime($value);
        if ($ts === false) {
            return $value;
        }
        return date('M j, Y H:i', $ts);
    };
    $formatAge = static function (?string $raw): string {
        $value = trim((string)($raw ?? ''));
        if ($value === '') {
            return '—';
        }
        $createdAt = strtotime($value);
        if ($createdAt === false) {
            return '—';
        }
        $minutes = (int)floor((time() - $createdAt) / 60);
        if ($minutes < 1) {
            return 'Just now';
        }
        if ($minutes < 60) {
            return $minutes . ' min';
        }
        $hours = (int)floor($minutes / 60);
        $rest = $minutes % 60;
        return $hours . 'h ' . $rest . 'm';
    };
    $locationLabel = static function (?string $tableNumber, ?string $roomNumber, ?string $customerName): string {
        $table = trim((string)($tableNumber ?? ''));
        $room = trim((string)($roomNumber ?? ''));
        $customer = trim((string)($customerName ?? ''));
        if ($table !== '') {
            return 'Table ' . $table;
        }
        if ($room !== '') {
            return 'Room ' . $room;
        }
        if ($customer !== '') {
            return $customer;
        }
        return 'Walk-in';
    };
    $humanizeStatus = static function (?string $status): string {
        $value = trim((string)($status ?? ''));
        if ($value === '') {
            return 'N/A';
        }
        return ucwords(str_replace('_', ' ', $value));
    };
    $buildRowAction = static function (array $row): ?array {
        if (isset($row['order_id']) && (int)$row['order_id'] > 0) {
            return [
                'href' => 'order-lifecycle.php?id=' . (int)$row['order_id'],
                'label' => 'Lifecycle',
                'target' => '_blank',
            ];
        }
        if (isset($row['booking_id']) && (int)$row['booking_id'] > 0) {
            return [
                'href' => 'booking-details.php?id=' . (int)$row['booking_id'],
                'label' => 'Booking',
                'target' => '_blank',
            ];
        }
        if (isset($row['payment_id']) && (int)$row['payment_id'] > 0) {
            return [
                'href' => 'payment-details.php?id=' . (int)$row['payment_id'],
                'label' => 'Payment',
                'target' => '_blank',
            ];
        }
        if (isset($row['inquiry_id']) && (int)$row['inquiry_id'] > 0) {
            return [
                'href' => 'conference-management.php#enquiry-' . (int)$row['inquiry_id'],
                'label' => 'Enquiry',
                'target' => '_blank',
            ];
        }
        return null;
    };
    $normalizeInsightRows = static function (array &$payload) use ($buildRowAction): void {
        $hasActions = false;
        foreach ($payload['rows'] as &$row) {
            if (!is_array($row)) {
                continue;
            }
            if (!isset($row['action']) || !is_array($row['action'])) {
                $action = $buildRowAction($row);
                if ($action !== null) {
                    $row['action'] = $action;
                }
            }
            if (isset($row['action']) && is_array($row['action'])) {
                $hasActions = true;
            }
            unset($row['order_id'], $row['booking_id'], $row['payment_id'], $row['inquiry_id']);
        }
        unset($row);
        if ($hasActions) {
            $hasActionColumn = false;
            foreach (($payload['columns'] ?? []) as $column) {
                if (($column['key'] ?? '') === 'action') {
                    $hasActionColumn = true;
                    break;
                }
            }
            if (!$hasActionColumn) {
                $payload['columns'][] = ['key' => 'action', 'label' => 'Action'];
            }
        }
    };

    $payload = [
        'success' => true,
        'title' => 'Dashboard Insight',
        'subtitle' => 'Latest records',
        'columns' => [],
        'rows' => [],
        'empty' => 'No records found for this card right now.',
        'link' => ['href' => 'dashboard.php', 'label' => 'Open dashboard page'],
    ];

    try {
        switch ($card) {
            case 'checkins_today':
                $payload['title'] = "Today's Check-ins";
                $payload['subtitle'] = 'Everyone due in today, with their status';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Booking'],
                    ['key' => 'guest', 'label' => 'Guest'],
                    ['key' => 'room', 'label' => 'Room'],
                    ['key' => 'checkout', 'label' => 'Check-out'],
                    ['key' => 'status', 'label' => 'Status'],
                    ['key' => 'payment', 'label' => 'Payment'],
                ];
                $payload['link'] = ['href' => 'bookings.php?filter=checkin_today&flash=results', 'label' => 'Open check-ins list'];
                $stmt = $pdo->prepare("SELECT b.id AS booking_id, b.booking_reference, b.guest_name, b.check_out_date, b.status, b.payment_status, b.amount_paid, b.amount_due, b.credit_balance,
                                              r.name AS room_name, ir.room_number, ir.room_name AS individual_room_name
                                       FROM bookings b
                                       LEFT JOIN rooms r ON r.id = b.room_id
                                       LEFT JOIN individual_rooms ir ON ir.id = b.individual_room_id
                                       WHERE b.deleted_at IS NULL AND b.check_in_date = ? AND " . rh_fd_status_in_sql('b.status', array_merge(rh_fd_still_to_arrive_statuses(), rh_fd_arrived_statuses())) . "
                                       ORDER BY FIELD(b.status, 'pending', 'confirmed', 'checked-in', 'checked-out'), b.created_at ASC
                                       LIMIT 30");
                $stmt->execute([$today]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $room = trim((string)($row['individual_room_name'] ?? ''));
                    if ($room === '') {
                        $room = trim((string)($row['room_number'] ?? ''));
                    }
                    if ($room !== '') {
                        $room = (trim((string)($row['room_name'] ?? '')) !== '' ? ((string)$row['room_name'] . ' · ') : '') . $room;
                    } else {
                        $room = (string)($row['room_name'] ?? '—');
                    }
                    $bid = (int)($row['booking_id'] ?? 0);
                    $payload['rows'][] = [
                        'reference' => ['href' => 'booking-details.php?id=' . $bid, 'label' => (string)$row['booking_reference']],
                        'guest' => (string)$row['guest_name'],
                        'room' => $room,
                        'checkout' => date('M j, Y', strtotime((string)$row['check_out_date'])),
                        'status' => ucfirst((string)$row['status']),
                        'payment' => rh_booking_pay_state($row, ['currency' => (string)getSetting('currency_symbol')])['label'], // step 8i: from the money
                    ];
                }
                // Both numbers counted with the list's own rules, not from the 30 rows shown (busy days have more).
                $ciCount = $pdo->prepare("SELECT COALESCE(SUM(" . rh_fd_status_in_sql('b.status', rh_fd_still_to_arrive_statuses()) . "), 0) AS still_to_arrive,
                                                 COALESCE(SUM(" . rh_fd_status_in_sql('b.status', rh_fd_arrived_statuses()) . "), 0) AS arrived
                                          FROM bookings b
                                          LEFT JOIN rooms r ON r.id = b.room_id
                                          WHERE b.deleted_at IS NULL AND b.check_in_date = ? AND " . rh_fd_status_in_sql('b.status', array_merge(rh_fd_still_to_arrive_statuses(), rh_fd_arrived_statuses())));
                $ciCount->execute([$today]);
                $ciCounts = $ciCount->fetch(PDO::FETCH_ASSOC) ?: [];
                $ciStillToArrive = (int)($ciCounts['still_to_arrive'] ?? 0);
                $payload['subtitle'] = rh_fd_checkins_subtitle($ciStillToArrive, (int)($ciCounts['arrived'] ?? 0), count($rows));
                $payload['link']['label'] = $ciStillToArrive > 0 ? 'Open the ' . $ciStillToArrive . ' still to arrive' : 'Open check-ins still to arrive';
                $payload['empty'] = 'No check-ins are due today.';
                break;

            case 'checkouts_today':
                $payload['title'] = "Today's Check-outs";
                $payload['subtitle'] = 'Everyone due out today, plus guests still in after their checkout date';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Booking'],
                    ['key' => 'guest', 'label' => 'Guest'],
                    ['key' => 'room', 'label' => 'Room'],
                    ['key' => 'checkout', 'label' => 'Check-out'],
                    ['key' => 'state', 'label' => 'Status'],
                    ['key' => 'amount_due', 'label' => 'Outstanding'],
                ];
                $payload['link'] = ['href' => 'bookings.php?filter=checkout_today&flash=results', 'label' => 'Open check-outs list'];
                $stmt = $pdo->prepare("SELECT b.id AS booking_id, b.booking_reference, b.guest_name, b.check_out_date, b.amount_due, b.status,
                                              r.name AS room_name, ir.room_number, ir.room_name AS individual_room_name
                                       FROM bookings b
                                       LEFT JOIN rooms r ON r.id = b.room_id
                                       LEFT JOIN individual_rooms ir ON ir.id = b.individual_room_id
                                       WHERE b.deleted_at IS NULL AND ((b.check_out_date = ? AND b.status IN ('checked-in', 'checked-out'))
                                             OR (b.check_out_date < ? AND b.status = 'checked-in'))
                                       ORDER BY (b.status = 'checked-out'), b.check_out_date ASC, b.created_at ASC
                                       LIMIT 30");
                $stmt->execute([$today, $today]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $room = trim((string)($row['individual_room_name'] ?? ''));
                    if ($room === '') {
                        $room = trim((string)($row['room_number'] ?? ''));
                    }
                    if ($room !== '') {
                        $room = (trim((string)($row['room_name'] ?? '')) !== '' ? ((string)$row['room_name'] . ' · ') : '') . $room;
                    } else {
                        $room = (string)($row['room_name'] ?? '—');
                    }
                    $bid = (int)($row['booking_id'] ?? 0);
                    $payload['rows'][] = [
                        'reference' => ['href' => 'booking-details.php?id=' . $bid, 'label' => (string)$row['booking_reference']],
                        'guest' => (string)$row['guest_name'],
                        'room' => $room,
                        'checkout' => date('M j, Y', strtotime((string)$row['check_out_date'])),
                        'state' => $row['status'] === 'checked-out' ? 'Checked out' : ((string)$row['check_out_date'] < $today ? 'Overdue' : 'Due today'),
                        'amount_due' => $formatMoney((float)($row['amount_due'] ?? 0)),
                    ];
                }
                $payload['empty'] = 'No check-outs are due today, and nobody is overdue.';
                break;

            case 'pending_bookings':
                $payload['title'] = 'Pending Bookings';
                $payload['subtitle'] = 'Bookings waiting for confirmation';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Booking'],
                    ['key' => 'guest', 'label' => 'Guest'],
                    ['key' => 'checkin', 'label' => 'Check-in'],
                    ['key' => 'nights', 'label' => 'Nights'],
                    ['key' => 'total', 'label' => 'Total (incl. VAT & levy)'],
                    ['key' => 'amount_due', 'label' => 'Outstanding'],
                ];
                $payload['link'] = ['href' => 'bookings.php?status=pending&flash=status:pending', 'label' => 'Open pending bookings'];
                $stmt = $pdo->query("SELECT id AS booking_id, booking_reference, guest_name, check_in_date, number_of_nights, total_amount, total_with_vat, vat_amount, amount_due,
                                            tourism_levy_amount, tourism_levy_percent, vat_rate, child_supplement_total, child_guests, child_price_multiplier,
                                            child_charge_mode, child_charge_amount, free_children, package_total, rate_plan_label, rate_plan_discount
                                     FROM bookings
                                     WHERE deleted_at IS NULL AND status = 'pending'
                                     ORDER BY created_at ASC
                                     LIMIT 30");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $bid = (int)($row['booking_id'] ?? 0);
                    $payload['rows'][] = [
                        'reference' => ['href' => 'booking-details.php?id=' . $bid, 'label' => (string)$row['booking_reference']],
                        'guest' => (string)$row['guest_name'],
                        'checkin' => date('M j, Y', strtotime((string)$row['check_in_date'])),
                        'nights' => (string)(int)($row['number_of_nights'] ?? 0),
                        'total' => ['type' => 'breakdown', 'text' => $formatMoney(rh_booking_full_total($row)), 'breakdown' => rh_booking_total_breakdown($row)],
                        'amount_due' => $formatMoney((float)($row['amount_due'] ?? 0)),
                    ];
                }
                $payload['empty'] = 'No pending bookings right now.';
                break;

            case 'inhouse_guests':
                $payload['title'] = 'In-House Guests';
                $payload['subtitle'] = 'Bookings currently checked in';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Booking'],
                    ['key' => 'guest', 'label' => 'Guest'],
                    ['key' => 'room', 'label' => 'Room'],
                    ['key' => 'checkout', 'label' => 'Check-out'],
                    ['key' => 'amount_due', 'label' => 'Outstanding'],
                ];
                $payload['link'] = ['href' => 'bookings.php?status=checked-in&flash=status:checked-in', 'label' => 'Open in-house guests'];
                $stmt = $pdo->query("SELECT b.id AS booking_id, b.booking_reference, b.guest_name, b.check_out_date, b.amount_due,
                                            r.name AS room_name, ir.room_number, ir.room_name AS individual_room_name
                                     FROM bookings b
                                     LEFT JOIN rooms r ON r.id = b.room_id
                                     LEFT JOIN individual_rooms ir ON ir.id = b.individual_room_id
                                     WHERE b.deleted_at IS NULL AND b.status = 'checked-in'
                                     ORDER BY b.check_out_date ASC
                                     LIMIT 30");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $room = trim((string)($row['individual_room_name'] ?? ''));
                    if ($room === '') {
                        $room = trim((string)($row['room_number'] ?? ''));
                    }
                    if ($room !== '') {
                        $room = (trim((string)($row['room_name'] ?? '')) !== '' ? ((string)$row['room_name'] . ' · ') : '') . $room;
                    } else {
                        $room = (string)($row['room_name'] ?? '—');
                    }
                    $bid = (int)($row['booking_id'] ?? 0);
                    $payload['rows'][] = [
                        'reference' => ['href' => 'booking-details.php?id=' . $bid, 'label' => (string)$row['booking_reference']],
                        'guest' => (string)$row['guest_name'],
                        'room' => $room,
                        'checkout' => date('M j, Y', strtotime((string)$row['check_out_date'])),
                        'amount_due' => $formatMoney((float)($row['amount_due'] ?? 0)),
                    ];
                }
                $payload['empty'] = 'No guests are currently checked in.';
                break;

            case 'pending_conference':
                $payload['title'] = 'Pending Conference Enquiries';
                $payload['subtitle'] = 'Awaiting quote, call-back, or confirmation';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Reference'],
                    ['key' => 'company', 'label' => 'Company'],
                    ['key' => 'contact', 'label' => 'Contact'],
                    ['key' => 'event_date', 'label' => 'Event Date'],
                    ['key' => 'attendees', 'label' => 'Attendees'],
                ];
                $payload['link'] = ['href' => 'conference-management.php?status=pending', 'label' => 'Open pending enquiries'];
                $stmt = $pdo->query("SELECT id AS inquiry_id, inquiry_reference, company_name, contact_person, event_date, number_of_attendees
                                     FROM conference_inquiries
                                     WHERE status = 'pending'
                                     ORDER BY created_at ASC
                                     LIMIT 30");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $iid = (int)($row['inquiry_id'] ?? 0);
                    $payload['rows'][] = [
                        'reference' => ['href' => 'conference-management.php#enquiry-' . $iid, 'label' => (string)$row['inquiry_reference']],
                        'company' => (string)$row['company_name'],
                        'contact' => (string)$row['contact_person'],
                        'event_date' => date('M j, Y', strtotime((string)$row['event_date'])),
                        'attendees' => (string)(int)($row['number_of_attendees'] ?? 0),
                    ];
                }
                $payload['empty'] = 'No pending conference enquiries right now.';
                break;

            case 'today_conferences':
                $payload['title'] = "Today's Conference Events";
                $payload['subtitle'] = 'Confirmed + pending events due today';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Reference'],
                    ['key' => 'company', 'label' => 'Company'],
                    ['key' => 'room', 'label' => 'Room'],
                    ['key' => 'time', 'label' => 'Time'],
                    ['key' => 'status', 'label' => 'Status'],
                ];
                $payload['link'] = ['href' => 'conference-management.php?event_date=' . urlencode($today), 'label' => 'Open today\'s conference events'];
                $stmt = $pdo->prepare("SELECT ci.id AS inquiry_id, ci.inquiry_reference, ci.company_name, ci.start_time, ci.end_time, ci.status,
                                              cr.name AS room_name
                                       FROM conference_inquiries ci
                                       LEFT JOIN conference_rooms cr ON cr.id = ci.conference_room_id
                                       WHERE " . (rh_conf_has_end_date($pdo) ? "(ci.event_date <= ? AND COALESCE(ci.end_date, ci.event_date) >= ?)" : "ci.event_date = ?") . " AND ci.status IN ('confirmed','pending')
                                       ORDER BY ci.start_time ASC
                                       LIMIT 30");
                $stmt->execute(rh_conf_has_end_date($pdo) ? [$today, $today] : [$today]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $iid = (int)($row['inquiry_id'] ?? 0);
                    $payload['rows'][] = [
                        'reference' => ['href' => 'conference-management.php#enquiry-' . $iid, 'label' => (string)$row['inquiry_reference']],
                        'company' => (string)$row['company_name'],
                        'room' => (string)($row['room_name'] ?? 'Unassigned'),
                        'time' => date('H:i', strtotime((string)$row['start_time'])) . ' - ' . date('H:i', strtotime((string)$row['end_time'])),
                        'status' => ucfirst((string)$row['status']),
                    ];
                }
                $payload['empty'] = 'No conference events are scheduled for today.';
                break;

            case 'expired_bookings':
                $payload['title'] = 'Expired Bookings (Last 24 Hours)';
                $payload['subtitle'] = 'Holds released after payment timeout';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Booking'],
                    ['key' => 'guest', 'label' => 'Guest'],
                    ['key' => 'checkin', 'label' => 'Check-in'],
                    ['key' => 'expired_at', 'label' => 'Expired At'],
                    ['key' => 'amount_due', 'label' => 'Amount Due'],
                ];
                $payload['link'] = ['href' => 'bookings.php?status=expired&flash=status:expired', 'label' => 'Open expired bookings'];
                $stmt = $pdo->query("SELECT id AS booking_id, booking_reference, guest_name, check_in_date, expired_at, amount_due
                                     FROM bookings
                                     WHERE deleted_at IS NULL AND status = 'expired' AND expired_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                                     ORDER BY expired_at DESC
                                     LIMIT 30");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $bid = (int)($row['booking_id'] ?? 0);
                    $payload['rows'][] = [
                        'reference' => ['href' => 'booking-details.php?id=' . $bid, 'label' => (string)$row['booking_reference']],
                        'guest' => (string)$row['guest_name'],
                        'checkin' => date('M j, Y', strtotime((string)$row['check_in_date'])),
                        'expired_at' => $formatDateTime((string)$row['expired_at']),
                        'amount_due' => $formatMoney((float)($row['amount_due'] ?? 0)),
                    ];
                }
                $payload['empty'] = 'No bookings have expired in the last 24 hours.';
                break;

            case 'outstanding_balances':
                $payload['title'] = 'Outstanding Balances';
                $payload['subtitle'] = 'Accounts with amount due still unpaid';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Reference'],
                    ['key' => 'department', 'label' => 'Department'],
                    ['key' => 'guest', 'label' => 'Client'],
                    ['key' => 'status', 'label' => 'Status'],
                    ['key' => 'total', 'label' => 'Total (incl. VAT & extras)'],
                    ['key' => 'paid', 'label' => 'Paid'],
                    ['key' => 'due', 'label' => 'Outstanding'],
                ];
                $payload['link'] = ['href' => 'payments.php?balance=outstanding', 'label' => 'Open outstanding balances'];
                // Pull receivables only from modules this preset runs. The grand total
                // shown is amount_paid + amount_due (the gross, VAT-inclusive amount
                // owed, plus any folio extras for rooms) so Outstanding can never
                // exceed Total — total_amount alone is the NET base and would read
                // lower than the gross balance due.
                $rows = [];
                $obFailed = [];
                foreach (rh_receivable_rows($pdo, rh_receivable_mods(), $obFailed) as $obr) {
                    $rows[] = ['id' => $obr['id'], 'ref' => $obr['reference'], 'who' => $obr['client'], 'status' => $obr['status'],
                               'amount_paid' => $obr['amount_paid'], 'amount_due' => $obr['amount_due'],
                               'src' => $obr['type'] === 'room' ? 'booking' : $obr['type']];
                }
                usort($rows, static fn($a, $b) => (float)$b['amount_due'] <=> (float)$a['amount_due']);
                $rows = array_slice($rows, 0, 30);
                // Land on the record's own page/row (scrolled + flashed) rather
                // than dumping the user on a general list. Bookings have a detail
                // page; the inquiry lists deep-link to the anchored row.
                $ob_links = ['booking' => 'booking-details.php?id=', 'conference' => 'conference-management.php#enquiry-', 'gym' => 'gym-inquiries.php#inquiry-', 'event' => 'events-inquiries.php#inquiry-'];
                // Which department the receivable belongs to, so the modal makes
                // clear whether an outstanding balance is for a room booking, the
                // gym, an event, etc.
                $ob_departments = ['booking' => 'Rooms', 'conference' => 'Conference', 'gym' => 'Gym', 'event' => 'Events', 'restaurant' => 'Open tabs (unpaid)'];
                foreach ($rows as $row) {
                    $bid = (int)($row['id'] ?? 0);
                    $src = (string)($row['src'] ?? '');
                    $rowPaid = (float)($row['amount_paid'] ?? 0);
                    $rowDue  = (float)($row['amount_due'] ?? 0);
                    // Grand total (gross, incl. VAT and any room folio extras) is the
                    // sum of what has been paid and what is still owed. This is the
                    // authoritative invoiced total and guarantees Paid + Outstanding
                    // reconcile to Total on the card.
                    $rowGrand = $rowPaid + $rowDue;
                    // Other sources (open tabs): their payments on Payments, by source type + id; plain text if either is missing.
                    if (isset($ob_links[$src])) {
                        $obRef = ['href' => $ob_links[$src] . $bid, 'label' => (string)$row['ref']];
                    } elseif ($dash_can_open_payments && $src !== '' && $bid > 0) {
                        $obRef = ['href' => 'payments.php?booking_type=' . urlencode($src) . '&booking_id=' . urlencode((string)$bid), 'label' => (string)$row['ref']];
                    } else {
                        $obRef = (string)$row['ref'];
                    }
                    $payload['rows'][] = [
                        'reference' => $obRef,
                        'department' => $ob_departments[$src] ?? ucfirst($src),
                        'guest' => (string)$row['who'],
                        'status' => ucfirst((string)$row['status']),
                        'total' => $formatMoney($rowGrand),
                        'paid' => $formatMoney($rowPaid),
                        'due' => $formatMoney($rowDue),
                    ];
                }
                $payload['empty'] = 'No outstanding balances right now.';
                if (!empty($obFailed)) {
                    // A source could not be read: never present a shorter list as the full picture.
                    $payload['rows'] = [];
                    $payload['empty'] = 'Unavailable - some figures could not be loaded (see System Logs).';
                }
                break;

            case 'open_tabs':
                $payload['title'] = isRestaurantEnabled() ? 'Open Restaurant Tabs Awaiting Payment' : 'Placed Orders Awaiting Payment';
                $payload['subtitle'] = isRestaurantEnabled() ? 'Oldest open tabs first (max 30 shown)' : 'Oldest pending orders first (max 30 shown)';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Order'],
                    ['key' => 'location', 'label' => 'Location'],
                    ['key' => 'foh', 'label' => 'FOH (POS)'],
                    ['key' => 'items', 'label' => 'Items'],
                    ['key' => 'total', 'label' => isRestaurantEnabled() ? 'Tab Total' : 'Order Total'],
                    ['key' => 'age', 'label' => 'Age'],
                    ['key' => 'status', 'label' => 'Status'],
                ];
                $payload['link'] = $mod_orders
                    ? ['href' => 'stock-orders.php?status=placed', 'label' => 'Open full tabs list']
                    : ['href' => 'pos.php', 'label' => 'Open POS till'];
                $stmt = $pdo->query("SELECT o.id AS order_id,
                                            o.reference,
                                            o.table_number,
                                            o.room_number,
                                            o.customer_name,
                                            o.total_amount,
                                            o.created_at,
                                            o.status,
                                            COALESCE(NULLIF(u.full_name, ''), u.username, 'POS') AS foh_in_charge
                                     FROM stock_orders o
                                     LEFT JOIN admin_users u ON u.id = o.created_by
                                     WHERE o.status = 'placed'
                                     ORDER BY o.created_at ASC
                                     LIMIT 30");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $itemsByOrder = [];
                $orderIds = [];
                foreach ($rows as $row) {
                    $orderId = (int)($row['order_id'] ?? 0);
                    if ($orderId > 0) {
                        $orderIds[] = $orderId;
                    }
                }
                $orderIds = array_values(array_unique($orderIds));

                if ($orderIds !== []) {
                    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
                    $itemStmt = $pdo->prepare(
                        "SELECT order_id,
                                item_name,
                                quantity,
                                COALESCE(kds_status, 'pending') AS kds_status
                         FROM stock_order_items
                         WHERE order_id IN ($placeholders)
                         ORDER BY order_id ASC, id ASC"
                    );
                    $itemStmt->execute($orderIds);
                    foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $itemRow) {
                        $orderId = (int)($itemRow['order_id'] ?? 0);
                        if ($orderId <= 0) {
                            continue;
                        }
                        $itemsByOrder[$orderId][] = [
                            'name' => trim((string)($itemRow['item_name'] ?? '')),
                            'quantity' => (int)($itemRow['quantity'] ?? 0),
                            'kds_status' => (string)($itemRow['kds_status'] ?? 'pending'),
                        ];
                    }
                }

                foreach ($rows as $row) {
                    $orderId = (int)($row['order_id'] ?? 0);
                    $orderStatus = $humanizeStatus((string)($row['status'] ?? ''));
                    $orderItems = $itemsByOrder[$orderId] ?? [];
                    $detailsItems = [];
                    foreach ($orderItems as $itemRow) {
                        $detailsItems[] = [
                            'name' => trim((string)($itemRow['name'] ?? '')) !== '' ? (string)$itemRow['name'] : 'Item',
                            'quantity' => (int)($itemRow['quantity'] ?? 0),
                            'kds_status' => $humanizeStatus((string)($itemRow['kds_status'] ?? '')),
                            'pos_status' => $orderStatus,
                        ];
                    }

                    $reference = trim((string)($row['reference'] ?? ''));
                    if ($reference === '' && $orderId > 0) {
                        $reference = 'Order #' . $orderId;
                    }
                    $itemCount = count($detailsItems);
                    $payload['rows'][] = [
                        'order_id' => $orderId,
                        'reference' => [
                            'type' => 'details',
                            'summary' => $reference !== '' ? $reference : 'Order',
                            'caption' => $itemCount . ' item' . ($itemCount === 1 ? '' : 's'),
                            'items' => $detailsItems,
                        ],
                        'location' => $locationLabel((string)($row['table_number'] ?? ''), (string)($row['room_number'] ?? ''), (string)($row['customer_name'] ?? '')),
                        'foh' => trim((string)($row['foh_in_charge'] ?? '')) !== '' ? (string)$row['foh_in_charge'] : 'POS',
                        'items' => (string)$itemCount,
                        'total' => $formatMoney((float)($row['total_amount'] ?? 0)),
                        'age' => $formatAge((string)$row['created_at']),
                        'status' => $orderStatus,
                    ];
                }
                $payload['empty'] = isRestaurantEnabled() ? 'No open restaurant tabs are awaiting payment.' : 'No placed orders are awaiting payment.';
                break;

            case 'room_service_reminders_due':
                $payload['title'] = 'Room-Service Daily Reminder';
                $payload['subtitle'] = $roomServiceReminderDueNow
                    ? 'Occupied rooms still waiting for today\'s room-service completion.'
                    : ('Reminder becomes active daily at ' . $roomServiceReminderTime . ' (' . $roomServiceReminderTimezone . ').');
                $payload['columns'] = [
                    ['key' => 'room', 'label' => 'Occupied Room'],
                    ['key' => 'guest', 'label' => 'Guest'],
                    ['key' => 'service_state', 'label' => 'Room Service Today'],
                    ['key' => 'last_service', 'label' => 'Last Service'],
                    ['key' => 'housekeeping', 'label' => 'Housekeeping Assignee'],
                    ['key' => 'workload', 'label' => 'Staff Workload'],
                    ['key' => 'action', 'label' => 'Follow-up'],
                ];
                $payload['link'] = $dash_can_open_rsd ? ['href' => 'room-service-dashboard.php', 'label' => 'Open Room Service Dashboard'] : null;

                $stmt = $pdo->query("SELECT
                                        b.id AS booking_id,
                                        b.booking_reference,
                                        b.guest_name,
                                        ir.room_number,
                                        ir.room_name,
                                        hk_user.username AS housekeeping_assignee,
                                        COALESCE(hk_workload.active_tasks, 0) AS staff_active_tasks,
                                        COALESCE(hk_workload.completed_today, 0) AS staff_completed_today,
                                        COALESCE(rs_booking.active_orders_today, 0) + COALESCE(rs_room.active_orders_today, 0) AS room_service_active_today,
                                        COALESCE(rs_booking.last_service_at, rs_room.last_service_at) AS last_service_at
                                    FROM bookings b
                                    INNER JOIN individual_rooms ir ON ir.id = b.individual_room_id
                                    LEFT JOIN (
                                        SELECT h1.individual_room_id, h1.assigned_to
                                        FROM housekeeping_assignments h1
                                        INNER JOIN (
                                            SELECT individual_room_id, MAX(id) AS latest_id
                                            FROM housekeeping_assignments
                                            WHERE status IN ('pending', 'in_progress')
                                            GROUP BY individual_room_id
                                        ) h2 ON h2.latest_id = h1.id
                                    ) hk_latest ON hk_latest.individual_room_id = b.individual_room_id
                                    LEFT JOIN admin_users hk_user ON hk_user.id = hk_latest.assigned_to
                                    LEFT JOIN (
                                        SELECT
                                            ha.assigned_to,
                                            COUNT(CASE WHEN ha.status IN ('pending', 'in_progress') THEN 1 END) AS active_tasks,
                                            COUNT(CASE WHEN ha.status = 'completed' AND DATE(ha.completed_at) = CURDATE() THEN 1 END) AS completed_today
                                        FROM housekeeping_assignments ha
                                        WHERE ha.assigned_to IS NOT NULL
                                          AND (ha.status IN ('pending', 'in_progress') OR (ha.status = 'completed' AND DATE(ha.completed_at) = CURDATE()))
                                        GROUP BY ha.assigned_to
                                    ) hk_workload ON hk_workload.assigned_to = hk_latest.assigned_to
                                    LEFT JOIN (
                                        SELECT
                                            booking_id,
                                            SUM(CASE
                                                WHEN (status IN ('completed', 'paid') OR kitchen_status = 'served')
                                                 AND DATE(COALESCE(served_at, updated_at, created_at)) = CURDATE()
                                                THEN 1 ELSE 0 END) AS completed_today,
                                            SUM(CASE
                                                WHEN status IN ('placed', 'pending', 'confirmed')
                                                  OR kitchen_status IN ('new', 'in_progress', 'ready', 'recalled', 'collection')
                                                THEN 1 ELSE 0 END) AS active_orders_today,
                                            MAX(CASE
                                                WHEN (status IN ('completed', 'paid') OR kitchen_status = 'served')
                                                THEN COALESCE(served_at, updated_at, created_at)
                                                ELSE NULL END) AS last_service_at
                                        FROM stock_orders
                                        WHERE order_type = 'room_service'
                                          AND booking_id IS NOT NULL
                                        GROUP BY booking_id
                                    ) rs_booking ON rs_booking.booking_id = b.id
                                    LEFT JOIN (
                                        SELECT
                                            individual_room_id,
                                            SUM(CASE
                                                WHEN (status IN ('completed', 'paid') OR kitchen_status = 'served')
                                                 AND DATE(COALESCE(served_at, updated_at, created_at)) = CURDATE()
                                                THEN 1 ELSE 0 END) AS completed_today,
                                            SUM(CASE
                                                WHEN status IN ('placed', 'pending', 'confirmed')
                                                  OR kitchen_status IN ('new', 'in_progress', 'ready', 'recalled', 'collection')
                                                THEN 1 ELSE 0 END) AS active_orders_today,
                                            MAX(CASE
                                                WHEN (status IN ('completed', 'paid') OR kitchen_status = 'served')
                                                THEN COALESCE(served_at, updated_at, created_at)
                                                ELSE NULL END) AS last_service_at
                                        FROM stock_orders
                                        WHERE order_type = 'room_service'
                                          AND booking_id IS NULL
                                          AND individual_room_id IS NOT NULL
                                        GROUP BY individual_room_id
                                    ) rs_room ON rs_room.individual_room_id = b.individual_room_id
                                    WHERE b.deleted_at IS NULL AND b.status = 'checked-in'
                                      AND b.individual_room_id IS NOT NULL
                                      AND ir.is_active = 1
                                      AND " . rh_fd_room_service_unserved_sql('b') . "
                                    ORDER BY ir.room_number ASC, b.id ASC
                                    LIMIT 80");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $roomNumber = trim((string)($row['room_number'] ?? ''));
                    $roomName = trim((string)($row['room_name'] ?? ''));
                    $roomLabel = $roomNumber !== '' ? ('Room ' . $roomNumber) : 'Room';
                    if ($roomName !== '') {
                        $roomLabel .= ' - ' . $roomName;
                    }

                    // Only rooms the reminder counts are listed (no order served today), so none is "Completed".
                    $activeOrdersToday = (int)($row['room_service_active_today'] ?? 0);
                    if ($activeOrdersToday > 0) {
                        $serviceState = 'In Progress';
                    } elseif ($roomServiceReminderDueNow) {
                        $serviceState = 'Due - Pending';
                    } else {
                        $serviceState = 'Pending (Not Due Yet)';
                    }

                    $housekeepingAssignee = trim((string)($row['housekeeping_assignee'] ?? ''));
                    if ($housekeepingAssignee === '') {
                        $housekeepingAssignee = 'Unassigned';
                    }
                    $workload = 'No active assignee';
                    if ($housekeepingAssignee !== 'Unassigned') {
                        $workload = (int)($row['staff_active_tasks'] ?? 0) . ' active / ' . (int)($row['staff_completed_today'] ?? 0) . ' completed today';
                    }

                    $housekeepingLink = 'housekeeping.php';
                    if ($roomNumber !== '') {
                        $housekeepingLink .= '?room=' . rawurlencode($roomNumber);
                    }

                    $payload['rows'][] = [
                        'booking_id' => (int)($row['booking_id'] ?? 0),
                        'room' => $roomLabel,
                        'guest' => trim((string)($row['guest_name'] ?? '')) !== '' ? (string)$row['guest_name'] : 'Walk-in guest',
                        'service_state' => $serviceState,
                        'last_service' => $formatDateTime((string)($row['last_service_at'] ?? '')),
                        'housekeeping' => $housekeepingAssignee,
                        'workload' => $workload,
                        'action' => ['href' => $housekeepingLink, 'label' => 'Housekeeping', 'target' => '_blank'],
                    ];
                }
                // The same rooms the chip counts (rh_fd_room_service_unserved_sql); note when the 80-row cap cut the list.
                $rsRemTotal = (int)$pdo->query("SELECT COUNT(*) FROM bookings b
                                                INNER JOIN individual_rooms ir ON ir.id = b.individual_room_id
                                                WHERE b.deleted_at IS NULL AND b.status = 'checked-in' AND b.individual_room_id IS NOT NULL
                                                  AND ir.is_active = 1 AND " . rh_fd_room_service_unserved_sql('b'))->fetchColumn();
                $payload['subtitle'] = ($roomServiceReminderDueNow
                        ? $rsRemTotal . ' occupied room(s) with no room-service order served today.'
                        : $rsRemTotal . ' occupied room(s) with no order served yet today; the reminder becomes active daily at ' . $roomServiceReminderTime . ' (' . $roomServiceReminderTimezone . ').')
                    . ($rsRemTotal > count($rows) ? ' Showing the first ' . count($rows) . '.' : '');
                $payload['empty'] = 'Every occupied room has had a room-service order served today.';
                break;

            case 'room_service_pending':
                $payload['title'] = 'Room-Service Orders In Flight';
                $payload['subtitle'] = 'Room orders that still need fulfilment or settlement';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Order'],
                    ['key' => 'room', 'label' => 'Room'],
                    ['key' => 'guest', 'label' => 'Guest'],
                    ['key' => 'items', 'label' => 'Items'],
                    ['key' => 'total', 'label' => 'Total'],
                    ['key' => 'status', 'label' => 'Status'],
                ];
                $payload['link'] = ['href' => rh_fd_room_service_open_href(), 'label' => 'Open room-service orders'];
                $stmt = $pdo->query("SELECT o.id AS order_id, o.reference, o.room_number, o.customer_name, o.total_amount, o.status,
                                            (SELECT COUNT(*) FROM stock_order_items oi WHERE oi.order_id = o.id) AS item_count
                                     FROM stock_orders o
                                     WHERE o.order_type = 'room_service' AND " . rh_fd_status_in_sql('o.status', rh_fd_room_service_open_statuses()) . "
                                     ORDER BY o.created_at ASC
                                     LIMIT 30");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $payload['rows'][] = [
                        'order_id' => (int)($row['order_id'] ?? 0),
                        'reference' => (string)$row['reference'],
                        'room' => trim((string)($row['room_number'] ?? '')) !== '' ? ('Room ' . (string)$row['room_number']) : '—',
                        'guest' => trim((string)($row['customer_name'] ?? '')) !== '' ? (string)$row['customer_name'] : '—',
                        'items' => (string)(int)($row['item_count'] ?? 0),
                        'total' => $formatMoney((float)($row['total_amount'] ?? 0)),
                        'status' => ucfirst((string)$row['status']),
                    ];
                }
                $payload['empty'] = 'No room-service orders are pending right now.';
                break;

            case 'kitchen_tickets':
            case 'bar_tickets':
            case 'coffee_tickets':
                $station = $card === 'kitchen_tickets' ? 'kitchen' : ($card === 'bar_tickets' ? 'bar' : 'coffee_bar');
                $stationLabel = $card === 'kitchen_tickets' ? 'Kitchen' : ($card === 'bar_tickets' ? 'Bar' : 'Coffee');
                $payload['title'] = $stationLabel . ' Ticket Queue';
                $payload['subtitle'] = 'Active station tickets for ' . $stationWindowLabel . ($stationHoursLabel !== '' ? (' (' . $stationHoursLabel . ')') : '');
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Order'],
                    ['key' => 'location', 'label' => 'Location'],
                    ['key' => 'queue', 'label' => 'Queue Breakdown'],
                    ['key' => 'total', 'label' => 'Order Total'],
                    ['key' => 'fired', 'label' => 'Fired At'],
                ];
                $payload['link'] = ['href' => ($card === 'kitchen_tickets' ? 'kds.php' : ($card === 'bar_tickets' ? 'bds.php' : 'cds.php')), 'label' => 'Open ' . $stationLabel . ' display'];
                $queueSql = "SELECT o.id AS order_id, o.reference, o.table_number, o.room_number, o.customer_name, o.total_amount,
                                    o.fired_at,
                                    SUM(CASE WHEN oi.kds_status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                                    SUM(CASE WHEN oi.kds_status = 'preparing' THEN 1 ELSE 0 END) AS preparing_count,
                                    SUM(CASE WHEN oi.kds_status = 'ready' THEN 1 ELSE 0 END) AS ready_count,
                                    SUM(CASE WHEN oi.kds_status = 'collection' THEN 1 ELSE 0 END) AS collection_count
                             FROM stock_orders o
                             INNER JOIN stock_order_items oi ON oi.order_id = o.id AND oi.station = ?
                             WHERE o.kitchen_status IN ('new','in_progress','ready','recalled')
                               AND o.fired_at IS NOT NULL
                               AND oi.kds_status NOT IN ('served','void')";
                $queueParams = [$station];
                if ($stationWindowStart !== '' && $stationWindowEnd !== '') {
                    $queueSql .= " AND o.fired_at >= ? AND o.fired_at < ?";
                    $queueParams[] = $stationWindowStart;
                    $queueParams[] = $stationWindowEnd;
                }
                $queueSql .= " GROUP BY o.id ORDER BY o.fired_at ASC LIMIT 30";
                $stmt = $pdo->prepare($queueSql);
                $stmt->execute($queueParams);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $parts = [];
                    $pendingCount = (int)($row['pending_count'] ?? 0);
                    $preparingCount = (int)($row['preparing_count'] ?? 0);
                    $readyCount = (int)($row['ready_count'] ?? 0);
                    $collectionCount = (int)($row['collection_count'] ?? 0);
                    if ($pendingCount > 0) {
                        $parts[] = $pendingCount . ' pending';
                    }
                    if ($preparingCount > 0) {
                        $parts[] = $preparingCount . ' preparing';
                    }
                    if ($readyCount > 0) {
                        $parts[] = $readyCount . ' ready';
                    }
                    if ($collectionCount > 0) {
                        $parts[] = $collectionCount . ' collection';
                    }
                    $payload['rows'][] = [
                        'order_id' => (int)($row['order_id'] ?? 0),
                        'reference' => (string)$row['reference'],
                        'location' => $locationLabel((string)($row['table_number'] ?? ''), (string)($row['room_number'] ?? ''), (string)($row['customer_name'] ?? '')),
                        'queue' => $parts ? implode(' · ', $parts) : 'No active queue',
                        'total' => $formatMoney((float)($row['total_amount'] ?? 0)),
                        'fired' => $formatDateTime((string)$row['fired_at']),
                    ];
                }
                $payload['empty'] = 'No ' . strtolower($stationLabel) . ' tickets are waiting right now.';
                break;

            case 'restaurant_revenue_today':
                $payload['title'] = 'Restaurant Revenue Today';
                $payload['subtitle'] = 'Settled restaurant orders in the current day';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Order'],
                    ['key' => 'type', 'label' => 'Type'],
                    ['key' => 'method', 'label' => 'Payment Method'],
                    ['key' => 'amount', 'label' => 'Amount'],
                    ['key' => 'settled_at', 'label' => 'Settled At'],
                ];
                $payload['link'] = $dash_can_open_reports ? ['href' => 'reports.php?tab=fnb&range=today', 'label' => 'Open restaurant revenue report'] : null;
                $stmt = $pdo->query("SELECT id AS order_id, reference, order_type, payment_method, total_amount, COALESCE(paid_at, created_at) AS settled_at
                                     FROM stock_orders
                                     WHERE status IN ('paid','completed')
                                       AND DATE(COALESCE(paid_at, created_at)) = CURDATE()" . $posNotFolioSql . "
                                     ORDER BY COALESCE(paid_at, created_at) DESC
                                     LIMIT 30");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $payload['rows'][] = [
                        'order_id' => (int)($row['order_id'] ?? 0),
                        'reference' => (string)$row['reference'],
                        'type' => ucwords(str_replace('_', ' ', (string)$row['order_type'])),
                        'method' => ucwords(str_replace('_', ' ', (string)($row['payment_method'] ?? 'N/A'))),
                        'amount' => $formatMoney((float)($row['total_amount'] ?? 0)),
                        'settled_at' => $formatDateTime((string)$row['settled_at']),
                    ];
                }
                $payload['empty'] = 'No restaurant orders have been settled today yet.';
                break;

            case 'total_revenue_today':
                $payload['title'] = 'Total Revenue Today';
                $payload['subtitle'] = $pos_rev_needed
                    ? ('Payments collected plus settled ' . (isRestaurantEnabled() ? 'restaurant' : 'POS') . ' orders, less refunds paid out today (latest entries shown)')
                    : 'Payments collected, less refunds paid out today (latest entries shown)';
                $payload['columns'] = [
                    ['key' => 'source', 'label' => 'Source'],
                    ['key' => 'reference', 'label' => 'Reference'],
                    ['key' => 'context', 'label' => 'Context'],
                    ['key' => 'method', 'label' => 'Method'],
                    ['key' => 'amount', 'label' => 'Amount'],
                    ['key' => 'time', 'label' => 'Time'],
                ];
                $payload['link'] = ['href' => 'payments.php?start_date=' . urlencode($today) . '&end_date=' . urlencode($today), 'label' => 'Open payments captured today'];
                $combined = [];

                $payStmt = $pdo->query("SELECT id AS payment_id,
                                                COALESCE(payment_reference, CONCAT('PAY-', id)) AS payment_reference,
                                                COALESCE(booking_reference, booking_type, 'Payment') AS context_label,
                                                COALESCE(payment_method, 'other') AS payment_method,
                                                COALESCE(total_amount, 0) AS amount,
                                                COALESCE(created_at, CONCAT(payment_date, ' 00:00:00')) AS ts
                                         FROM payments
                                         WHERE DATE(payment_date) = CURDATE()
                                           AND {$ledgerCollectedSql} AND {$cashRowSql}
                                           AND deleted_at IS NULL
                                           AND COALESCE(payment_type, '') <> 'refund'
                                           AND booking_type <> 'restaurant'
                                         ORDER BY COALESCE(created_at, CONCAT(payment_date, ' 00:00:00')) DESC
                                         LIMIT 20");
                foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $combined[] = [
                        'payment_id' => (int)($row['payment_id'] ?? 0),
                        'source' => 'Payments',
                        'reference' => (string)$row['payment_reference'],
                        'context' => (string)$row['context_label'],
                        'method' => ucwords(str_replace('_', ' ', (string)$row['payment_method'])),
                        'amount' => $formatMoney((float)($row['amount'] ?? 0)),
                        'time' => $formatDateTime((string)$row['ts']),
                        '_ts' => (string)$row['ts'],
                    ];
                }

                // Refunds paid out today are deducted from the Takings figure, so they are listed (negative). A refund
                // counts on the day it was PAID OUT (rh_pay_count_day_sql, owner 2026-11-14), and its time is the payout
                // moment: the first pending -> processing/completed audit step (same rule as the helper), else created_at.
                $refStmt = $pdo->query("SELECT id AS payment_id,
                                                COALESCE(payment_reference, CONCAT('PAY-', id)) AS payment_reference,
                                                COALESCE(booking_reference, booking_type, 'Refund') AS context_label,
                                                COALESCE(payment_method, 'other') AS payment_method,
                                                COALESCE(" . rh_refund_amount_sql() . ", 0) AS amount,
                                                COALESCE((SELECT MIN(rh_pal.created_at) FROM payment_audit_log rh_pal
                                                          WHERE rh_pal.payment_id = payments.id AND rh_pal.action IN ('refund_processing','refund_completed')
                                                            AND rh_pal.field_name = 'refund_status' AND rh_pal.old_value = 'pending'),
                                                         created_at, CONCAT(payment_date, ' 00:00:00')) AS ts
                                         FROM payments
                                         WHERE " . rh_pay_count_day_sql() . " = CURDATE()
                                           AND " . rh_refund_payout_sql() . "
                                           AND deleted_at IS NULL"
                                           . ($pos_rev_needed ? '' : " AND booking_type <> 'restaurant'") . "
                                         ORDER BY ts DESC
                                         LIMIT 20");
                foreach ($refStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $combined[] = [
                        'payment_id' => (int)($row['payment_id'] ?? 0),
                        'source' => 'Refund',
                        'reference' => (string)$row['payment_reference'],
                        'context' => (string)$row['context_label'],
                        'method' => ucwords(str_replace('_', ' ', (string)$row['payment_method'])),
                        'amount' => '-' . $formatMoney((float)($row['amount'] ?? 0)),
                        'time' => $formatDateTime((string)$row['ts']),
                        '_ts' => (string)$row['ts'],
                    ];
                }

                if ($pos_rev_needed) {
                $restStmt = $pdo->query("SELECT id AS order_id, reference, order_type, payment_method, total_amount, COALESCE(paid_at, created_at) AS ts
                                          FROM stock_orders
                                          WHERE status IN ('paid','completed','refunded')
                                            AND DATE(COALESCE(paid_at, created_at)) = CURDATE()" . $posNotFolioSql . "
                                          ORDER BY COALESCE(paid_at, created_at) DESC
                                          LIMIT 15");
                foreach ($restStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $combined[] = [
                        'order_id' => (int)($row['order_id'] ?? 0),
                        'source' => isRestaurantEnabled() ? 'Restaurant' : 'POS',
                        'reference' => (string)$row['reference'],
                        'context' => ucwords(str_replace('_', ' ', (string)$row['order_type'])),
                        'method' => ucwords(str_replace('_', ' ', (string)($row['payment_method'] ?? 'N/A'))),
                        'amount' => $formatMoney((float)($row['total_amount'] ?? 0)),
                        'time' => $formatDateTime((string)$row['ts']),
                        '_ts' => (string)$row['ts'],
                    ];
                }
                }

                usort($combined, static function (array $a, array $b): int {
                    return strtotime((string)($b['_ts'] ?? '')) <=> strtotime((string)($a['_ts'] ?? ''));
                });
                $combined = array_slice($combined, 0, 30);
                foreach ($combined as $row) {
                    unset($row['_ts']);
                    $payload['rows'][] = $row;
                }
                $payload['empty'] = 'No revenue entries were captured today yet.';
                break;

            case 'refunds_pending':
                $payload['title'] = 'Refunds Pending';
                $payload['subtitle'] = 'Refund entries awaiting approval or processing';
                $payload['columns'] = [
                    ['key' => 'reference', 'label' => 'Payment Ref'],
                    ['key' => 'booking', 'label' => 'Booking Ref'],
                    ['key' => 'method', 'label' => 'Method'],
                    ['key' => 'amount', 'label' => 'Amount'],
                    ['key' => 'status', 'label' => 'Refund Status'],
                    ['key' => 'requested', 'label' => 'Requested'],
                ];
                if ($dash_can_open_payments) {
                    $payload['link'] = ['href' => 'payments.php?refund_status=pending,processing', 'label' => 'Open refunds to approve'];
                } else {
                    $payload['link'] = null; // no link the user would be denied on (drawer footer hides)
                }
                $stmt = $pdo->query("SELECT id AS payment_id,
                                            COALESCE(payment_reference, CONCAT('PAY-', id)) AS payment_reference,
                                            COALESCE(booking_reference, '—') AS booking_reference,
                                            COALESCE(payment_method, 'other') AS payment_method,
                                            COALESCE(total_amount, payment_amount, 0) AS amount,
                                            COALESCE(refund_status, 'pending') AS refund_status,
                                            COALESCE(created_at, CONCAT(payment_date, ' 00:00:00')) AS requested_at
                                     FROM payments
                                     WHERE payment_type = 'refund'
                                       AND refund_status IN ('pending','processing')
                                       AND deleted_at IS NULL
                                     ORDER BY COALESCE(created_at, CONCAT(payment_date, ' 00:00:00')) DESC
                                     LIMIT 30");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $payload['rows'][] = [
                        'payment_id' => (int)($row['payment_id'] ?? 0),
                        'reference' => (string)$row['payment_reference'],
                        'booking' => (string)$row['booking_reference'],
                        'method' => ucwords(str_replace('_', ' ', (string)$row['payment_method'])),
                        'amount' => $formatMoney((float)($row['amount'] ?? 0)),
                        'status' => ucfirst((string)$row['refund_status']),
                        'requested' => $formatDateTime((string)$row['requested_at']),
                    ];
                }
                $payload['empty'] = 'No refunds are pending right now.';
                break;

            case 'stock_health':
                $payload['title'] = 'Stock Health';
                $payload['subtitle'] = 'Inventory risk and wastage overview';
                $payload['columns'] = [
                    ['key' => 'metric', 'label' => 'Metric'],
                    ['key' => 'current', 'label' => 'Current'],
                    ['key' => 'detail', 'label' => 'Detail'],
                ];
                $payload['link'] = $dash_can_open_stock_dash ? ['href' => 'stock-dashboard.php', 'label' => 'Open stock dashboard'] : null;

                $stockAlertsCard = rh_stock_alert_summary($pdo, 3);
                $lowCount = $stockAlertsCard['attention'];
                $expiringCount = (int)$pdo->query("SELECT COUNT(*) FROM stock_batches WHERE status = 'active' AND quantity_remaining > 0 AND expiry_date IS NOT NULL AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)")->fetchColumn();
                $expiredCount = (int)$pdo->query("SELECT COUNT(*) FROM stock_batches WHERE status = 'active' AND quantity_remaining > 0 AND expiry_date IS NOT NULL AND expiry_date < CURDATE()")->fetchColumn();
                $wastageToday = (float)$pdo->query("SELECT COALESCE(SUM(quantity * COALESCE(cost_per_unit,0)), 0) FROM stock_wastage WHERE DATE(created_at) = CURDATE()")->fetchColumn();

                $lowItemRows = rh_stock_measure_attach($pdo, array_slice(array_merge($stockAlertsCard['out_items'], $stockAlertsCard['low_items']), 0, 3)); // display only
                $expiringRows = $pdo->query("SELECT i.name, b.expiry_date
                                             FROM stock_batches b
                                             INNER JOIN stock_ingredients i ON i.id = b.ingredient_id
                                             WHERE b.status = 'active'
                                               AND b.quantity_remaining > 0
                                               AND b.expiry_date IS NOT NULL
                                               AND b.expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                                             ORDER BY b.expiry_date ASC
                                             LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);

                $lowDetail = 'All tracked ingredients are above minimum.';
                if ($lowItemRows !== []) {
                    $lowParts = [];
                    foreach ($lowItemRows as $itemRow) {
                        $lowParts[] = (string)$itemRow['name'] . ' (' . rh_stock_qty_words((float)($itemRow['current_quantity'] ?? 0), $itemRow, (string)($itemRow['unit'] ?? '')) . ' / ' . rh_stock_qty_words((float)($itemRow['min_quantity'] ?? 0), $itemRow, (string)($itemRow['unit'] ?? '')) . ')';
                    }
                    $lowDetail = implode(' · ', $lowParts);
                }
                if ($stockAlertsCard['never_stocked'] > 0) {
                    $lowDetail .= ($lowItemRows !== [] ? ' · ' : ' ') . 'Opening stock not recorded for ' . $stockAlertsCard['never_stocked'] . ' items (record a stock count).';
                }

                $expiringDetail = 'No batches expiring in the next 7 days.';
                if ($expiringRows !== []) {
                    $expiringParts = [];
                    foreach ($expiringRows as $itemRow) {
                        $expiringParts[] = (string)$itemRow['name'] . ' (' . $formatDateTime((string)($itemRow['expiry_date'] ?? '')) . ')';
                    }
                    $expiringDetail = implode(' · ', $expiringParts);
                }

                $payload['rows'][] = [
                    'metric' => 'Low stock ingredients',
                    'current' => (string)$lowCount,
                    'detail' => $lowDetail,
                    'action' => ['href' => 'stock-ingredients.php?filter=low', 'label' => 'Ingredients', 'target' => '_blank'],
                ];
                $payload['rows'][] = [
                    'metric' => 'Expiring batches (<= 7 days)',
                    'current' => (string)$expiringCount,
                    'detail' => $expiringDetail,
                    'action' => ['href' => 'stock-batches.php?filter=expiring', 'label' => 'Batches', 'target' => '_blank'],
                ];
                $payload['rows'][] = [
                    'metric' => 'Expired active batches',
                    'current' => (string)$expiredCount,
                    'detail' => $expiredCount > 0 ? 'Immediate review required' : 'No expired active stock',
                    'action' => ['href' => 'stock-batches.php?filter=expired', 'label' => 'Review', 'target' => '_blank'],
                ];
                $payload['rows'][] = [
                    'metric' => 'Wastage today',
                    'current' => $formatMoney($wastageToday),
                    'detail' => $wastageToday > 0 ? 'Recorded from stock_wastage log' : 'No wastage entries logged today',
                    'action' => ['href' => 'stock-wastage.php', 'label' => 'Wastage', 'target' => '_blank'],
                ];
                $payload['empty'] = 'No stock health entries are available right now.';
                break;

            case 'guest_services_queue':
                // Only queues from modules this preset runs — a gym must not see
                // "Today's check-ins", a shop must not see gym inquiries. Mirrors
                // the row gating of the Guest Services widget on the dashboard.
                // Rows follow the Needs-attention gates ($attnGate): each row only for people who can see that list.
                // Guest / Customer wording follows the business type (rooms module), not the viewer's permissions.
                $payload['title'] = ($raw_bookings ? 'Guest' : 'Customer') . ' Services Queue';
                $payload['subtitle'] = $mod_bookings
                    ? 'Front-desk and guest communication workloads'
                    : 'Customer communication workloads';
                $payload['columns'] = [
                    ['key' => 'queue', 'label' => 'Queue'],
                    ['key' => 'count', 'label' => 'Open'],
                    ['key' => 'priority', 'label' => 'Priority'],
                    ['key' => 'detail', 'label' => 'Detail'],
                ];
                $payload['link'] = null;
                foreach ([
                    [$attnGate['pending_reviews'], 'reviews.php?status=pending', 'Open reviews'],
                    [$attnGate['unread_contact'], 'contact-inquiries.php?status=new', 'Open contact messages'],
                    [$attnGate['pending_gym'], 'gym-inquiries.php', 'Open gym inquiries'],
                    [$attnGate['pending_events'], 'events-inquiries.php?status=pending', 'Open event bookings'],
                    [$mod_bookings, 'bookings.php', 'Open bookings'],
                ] as [$gsOn, $gsHref, $gsLabel]) {
                    if ($gsOn && $dash_can(rh_dash_link_page($gsHref))) { $payload['link'] = ['href' => $gsHref, 'label' => $gsLabel]; break; }
                }

                if ($mod_website_cms) {
                    if ($attnGate['pending_reviews']) {
                    $pendingReviews = (int)$pdo->query("SELECT COUNT(*) FROM reviews WHERE status = 'pending'")->fetchColumn();
                    $payload['rows'][] = [
                        'queue' => 'Reviews awaiting moderation',
                        'count' => (string)$pendingReviews,
                        'priority' => $pendingReviews > 0 ? 'Medium' : 'Low',
                        'detail' => ($mod_bookings ? 'Guest' : 'Customer') . ' feedback waiting publication decision',
                        'action' => ['href' => 'reviews.php?status=pending', 'label' => 'Reviews', 'target' => '_blank'],
                    ];
                    }
                    if ($attnGate['unread_contact']) {
                    $unreadContact = (int)$pdo->query("SELECT COUNT(*) FROM contact_inquiries WHERE status = 'new'")->fetchColumn();
                    $payload['rows'][] = [
                        'queue' => 'Unread contact inquiries',
                        'count' => (string)$unreadContact,
                        'priority' => $unreadContact > 0 ? 'High' : 'Low',
                        'detail' => 'Website contact messages awaiting first response',
                        'action' => ['href' => 'contact-inquiries.php?status=new', 'label' => 'Contacts', 'target' => '_blank'],
                    ];
                    }
                }
                if ($attnGate['pending_gym']) { // enquiries need 'gym', not check-in / packages / reports access
                    $pendingGym =(int)$pdo->query("SELECT COUNT(*) FROM gym_inquiries WHERE status = 'new'")->fetchColumn();
                    $payload['rows'][] = [
                        'queue' => 'Gym inquiries pending',
                        'count' => (string)$pendingGym,
                        'priority' => $pendingGym > 0 ? 'Medium' : 'Low',
                        'detail' => 'New requests not yet answered',
                        'action' => ['href' => 'gym-inquiries.php?status=new', 'label' => 'Gym', 'target' => '_blank'],
                    ];
                }
                if ($attnGate['pending_events']) {
                    try {
                        $pendingEventsQueue = (int)$pdo->query("SELECT COUNT(*) FROM event_inquiries WHERE status = 'pending'")->fetchColumn();
                        $payload['rows'][] = [
                            'queue' => 'Event bookings pending',
                            'count' => (string)$pendingEventsQueue,
                            'priority' => $pendingEventsQueue > 0 ? 'Medium' : 'Low',
                            'detail' => 'Event inquiries awaiting confirmation',
                            'action' => ['href' => 'events-inquiries.php?status=pending', 'label' => 'Events', 'target' => '_blank'],
                        ];
                    } catch (Throwable $e) { /* events table may not exist yet */ }
                }
                if ($mod_bookings) {
                    $todayCheckinsStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE deleted_at IS NULL AND check_in_date = ? AND " . rh_fd_status_in_sql('status', rh_fd_still_to_arrive_statuses()));
                    $todayCheckinsStmt->execute([$today]);
                    $todayCheckins = (int)$todayCheckinsStmt->fetchColumn();
                    $inHouseGuests = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE deleted_at IS NULL AND status = 'checked-in'")->fetchColumn();
                    $payload['rows'][] = [
                        'queue' => "Today's check-ins",
                        'count' => (string)$todayCheckins,
                        'priority' => $todayCheckins > 0 ? 'High' : 'Low',
                        'detail' => 'Arrivals that need front-desk readiness',
                        'action' => ['href' => 'bookings.php?filter=checkin_today', 'label' => 'Arrivals', 'target' => '_blank'],
                    ];
                    $payload['rows'][] = [
                        'queue' => 'In-house guests',
                        'count' => (string)$inHouseGuests,
                        'priority' => 'Monitor',
                        'detail' => 'Current occupied stays requiring guest support',
                        'action' => ['href' => 'bookings.php?status=checked-in', 'label' => 'In-house', 'target' => '_blank'],
                    ];
                }
                $payload['empty'] = 'No customer-services queues are active right now.';
                break;

            case 'operations_facilities':
                // Each metric only appears when its module is on — a gym or shop
                // must never see hotel rows (maintenance, housekeeping, room
                // service). Mirrors the Operations & Facilities widget gating.
                $payload['title'] = 'Operations & Facilities';
                // Rows follow the Needs-attention gates ($attnGate): maintenance and housekeeping each need their own
                // permission, open tabs need Orders & Tabs, the owed total needs dashboard_owed.
                $opsRoomsOn = $attnGate['rooms_out_of_service'] || $attnGate['housekeeping_due'];
                $payload['subtitle'] = $opsRoomsOn
                    ? 'Maintenance, housekeeping, service and payment pressure points'
                    : 'Service and payment pressure points';
                $payload['columns'] = [
                    ['key' => 'metric', 'label' => 'Metric'],
                    ['key' => 'current', 'label' => 'Current'],
                    ['key' => 'detail', 'label' => 'Detail'],
                ];
                $payload['link'] = null;
                foreach ([
                    [$attnGate['rooms_out_of_service'], 'room-maintenance.php', 'Open operations tools'],
                    [$attnGate['housekeeping_due'], 'housekeeping.php', 'Open housekeeping'],
                    [$dash_open_tabs, 'stock-orders.php', 'Open orders'],
                    [$attnGate['room_service_open'], rh_fd_room_service_open_href(), 'Open room-service orders'],
                    [$show_owed && $mod_receivables, 'payments.php?balance=outstanding', 'Open payments'],
                ] as [$opOn, $opHref, $opLabel]) {
                    if ($opOn && $dash_can(rh_dash_link_page($opHref))) { $payload['link'] = ['href' => $opHref, 'label' => $opLabel]; break; }
                }

                if ($attnGate['rooms_out_of_service']) {
                    $maintenanceOpen = rh_room_units_count(rh_fd_out_of_service_statuses()); // a joined room counts once
                    $payload['rows'][] = [
                        'metric' => 'Rooms in maintenance / out of order',
                        'current' => (string)$maintenanceOpen,
                        'detail' => $maintenanceOpen > 0 ? 'Unavailable inventory requiring engineering follow-up' : 'No rooms blocked by maintenance',
                        'action' => ['href' => 'room-maintenance.php?status=out_of_service', 'label' => 'Maintenance', 'target' => '_blank'],
                    ];
                }
                if ($attnGate['housekeeping_due']) {
                    $housekeepingDue = (int)$pdo->query("SELECT COUNT(*) FROM housekeeping_assignments WHERE " . rh_fd_housekeeping_due_sql())->fetchColumn();
                    $payload['rows'][] = [
                        'metric' => 'Housekeeping due today',
                        'current' => (string)$housekeepingDue,
                        'detail' => 'Assignments in pending/in-progress status due now',
                        'action' => ['href' => 'housekeeping.php?due=now', 'label' => 'Housekeeping', 'target' => '_blank'],
                    ];
                }
                if ($attnGate['room_service_open']) {
                    $roomServiceOpen = (int)$pdo->query("SELECT COUNT(*) FROM stock_orders WHERE order_type = 'room_service' AND " . rh_fd_status_in_sql('status', rh_fd_room_service_open_statuses()))->fetchColumn();
                    $payload['rows'][] = [
                        'metric' => 'Room-service orders open',
                        'current' => (string)$roomServiceOpen,
                        'detail' => 'Orders awaiting fulfilment or settlement',
                        'action' => ['href' => rh_fd_room_service_open_href(), 'label' => 'Room Service', 'target' => '_blank'],
                    ];
                }
                if ($attnGate['room_service_reminders']) {
                    $roomServiceReminderPending = (int)$pdo->query("SELECT COUNT(*)
                                        FROM bookings b
                                        INNER JOIN individual_rooms ir ON ir.id = b.individual_room_id
                                        WHERE b.deleted_at IS NULL AND b.status = 'checked-in'
                                            AND b.individual_room_id IS NOT NULL
                                            AND ir.is_active = 1
                                            AND " . rh_fd_room_service_unserved_sql('b'))->fetchColumn();
                    $roomServiceReminderDue = $roomServiceReminderDueNow ? $roomServiceReminderPending : 0;
                    $payload['rows'][] = [
                        'metric' => 'Room-service reminders due',
                        'current' => (string)$roomServiceReminderDue,
                        'detail' => $roomServiceReminderDueNow
                            ? ('Reminder active now - ' . $roomServiceReminderDue . ' occupied room(s) pending today')
                            : ('Reminder starts at ' . $roomServiceReminderTime . ' (' . $roomServiceReminderTimezone . ')'),
                        'action' => $dash_can_open_rsd ? ['href' => 'room-service-dashboard.php', 'label' => 'Room Service', 'target' => '_blank'] : '',
                    ];
                }
                if ($dash_open_tabs) { // the open tabs list (Orders & Tabs), not any stock permission
                    $openTabsStmt =$pdo->query("SELECT COUNT(*) AS c, COALESCE(SUM(total_amount), 0) AS v FROM stock_orders WHERE status = 'placed'")->fetch(PDO::FETCH_ASSOC);
                    $openTabsCount = (int)($openTabsStmt['c'] ?? 0);
                    $openTabsValue = (float)($openTabsStmt['v'] ?? 0);
                    $payload['rows'][] = [
                        'metric' => isRestaurantEnabled() ? 'Open restaurant tabs' : 'Pending orders',
                        'current' => (string)$openTabsCount,
                        'detail' => $formatMoney($openTabsValue) . ' awaiting payment',
                        'action' => ['href' => 'stock-orders.php?status=placed', 'label' => isRestaurantEnabled() ? 'Open Tabs' : 'Orders', 'target' => '_blank'],
                    ];
                }
                if ($show_owed && $mod_receivables) { // owner 2026-11-11: the owed total follows dashboard_owed
                    // Same multi-module receivables union as the Outstanding
                    // Balances tile — not just bookings.
                    $rcvOf = rh_receivable_summary($pdo, rh_receivable_mods());
                    $outstandingCount = $rcvOf['count'];
                    $outstandingValue = $rcvOf['total'];
                    $payload['rows'][] = [
                        'metric' => ($raw_bookings ? 'Bookings' : 'Accounts') . ' with balance due', // business type, not viewer
                        'current' => (string)$outstandingCount,
                        'detail' => (!empty($rcvOf['failed']) ? 'Unavailable (some accounts could not be read)' : $formatMoney($outstandingValue) . ' still receivable'),
                        'action' => ['href' => 'payments.php?balance=outstanding', 'label' => 'Balances', 'target' => '_blank'],
                    ];
                }
                $payload['empty'] = 'No operations or facilities issues are active right now.';
                break;

            case 'room_status_overview':
                $payload['title'] = 'Room Status Overview';
                $payload['subtitle'] = 'Active room inventory by operational state';
                $payload['columns'] = [
                    ['key' => 'status', 'label' => 'Status'],
                    ['key' => 'count', 'label' => 'Rooms'],
                    ['key' => 'share', 'label' => 'Share'],
                    ['key' => 'detail', 'label' => 'Detail'],
                ];
                $payload['link'] = ['href' => 'room-dashboard.php', 'label' => 'Open room dashboard'];
                // The rows are the physical state now; the line above them says what tonight and tomorrow hold.
                $ovOutlook = rh_rooms_night_outlook($today, 2);
                $ovTomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
                if (!empty($ovOutlook['ok']) && isset($ovOutlook['nights'][$today], $ovOutlook['nights'][$ovTomorrow])) {
                    $payload['description'] = rh_fd_rooms_outlook_line((int)$ovOutlook['units'], (int)$ovOutlook['nights'][$today]['free'], (int)$ovOutlook['nights'][$ovTomorrow]['booked'], (int)$ovOutlook['nights'][$ovTomorrow]['unassigned'])
                        . '. The table below is each room\'s state right now.';
                }

                // A joined-only pair is ONE room: it is counted once, in its most restrictive state.
                $statusTotals = array_map('intval', array_count_values(rh_room_unit_statuses()));
                $totalRooms = array_sum($statusTotals);
                $roomStatusLabels = [
                    'available' => 'Available now (clean and empty)',
                    'occupied' => 'Occupied',
                    'cleaning' => 'Cleaning',
                    'inspection' => 'Inspection',
                    'maintenance' => 'Maintenance',
                    'out_of_order' => 'Out of Order',
                ];

                foreach ($roomStatusLabels as $statusKey => $statusLabel) {
                    $count = (int)($statusTotals[$statusKey] ?? 0);
                    $share = $totalRooms > 0 ? round(($count / $totalRooms) * 100, 1) . '%' : '0%';
                    $payload['rows'][] = [
                        'status' => $statusLabel,
                        'count' => (string)$count,
                        'share' => $share,
                        'detail' => 'Active rooms in this state',
                        'action' => ['href' => 'individual-rooms.php?status=' . urlencode($statusKey), 'label' => 'Rooms', 'target' => '_blank'],
                    ];
                }
                $payload['empty'] = 'Room status counts are unavailable right now.';
                break;

            default:
                if (str_starts_with($card, 'room_status_')) {
                    $statusKey = trim(substr($card, strlen('room_status_')));
                    $roomStatusLabels = [
                        'available' => 'Available now',
                        'occupied' => 'Occupied',
                        'cleaning' => 'Cleaning',
                        'inspection' => 'Inspection',
                        'maintenance' => 'Maintenance',
                        'out_of_order' => 'Out of Order',
                    ];
                    if (!isset($roomStatusLabels[$statusKey])) {
                        throw new RuntimeException('Unknown room status insight card');
                    }

                    $payload['title'] = $roomStatusLabels[$statusKey] . ' Rooms';
                    $payload['subtitle'] = $statusKey === 'available'
                        ? 'Rooms that are clean and empty right now, with each room\'s next booking'
                        : 'Rooms in this state right now, with the guest in each and its next booking';
                    $payload['columns'] = [
                        ['key' => 'room', 'label' => 'Room'],
                        ['key' => 'type', 'label' => 'Type'],
                        ['key' => 'floor', 'label' => 'Floor'],
                        ['key' => 'housekeeping', 'label' => 'Housekeeping'],
                        ['key' => 'booking', 'label' => 'Current Booking'],
                        ['key' => 'guest', 'label' => 'Guest'],
                        ['key' => 'next', 'label' => 'Next booking'],
                    ];
                    $payload['link'] = ['href' => 'individual-rooms.php?status=' . urlencode($statusKey), 'label' => 'Open filtered room list'];

                    // Tonight / tomorrow from the booking engine: the line above the table.
                    $rsOutlook = rh_rooms_night_outlook($today, 2);
                    $rsTomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
                    $rsLine = '';
                    if (!empty($rsOutlook['ok']) && isset($rsOutlook['nights'][$today], $rsOutlook['nights'][$rsTomorrow])) {
                        $rsLine = rh_fd_rooms_outlook_line((int)$rsOutlook['units'], (int)$rsOutlook['nights'][$today]['free'], (int)$rsOutlook['nights'][$rsTomorrow]['booked'], (int)$rsOutlook['nights'][$rsTomorrow]['unassigned']) . '.';
                        if ((int)$rsOutlook['nights'][$rsTomorrow]['booked'] > 0) {
                            // Bookings with no room yet cannot sit on a room row: the arrivals list shows them.
                            $payload['link2'] = ['href' => 'bookings.php?date_type=arrival&date_from=' . urlencode($rsTomorrow) . '&date_to=' . urlencode($rsTomorrow), 'label' => 'Tomorrow\'s arrivals'];
                        }
                    }
                    if ($rsLine !== '') {
                        $payload['description'] = $rsLine . ' Rooms below are in this state right now; Current Booking is the guest checked in, Next booking is the earliest booking still to come on that room and what is left to pay.';
                    }

                    // Every active room is read so a joined-only pair is matched (and listed) as ONE room in its most
                    // restrictive state, the same way the legend counts it (rh_room_unit_statuses).
                    $statusStmt = $pdo->query("SELECT ir.id AS room_id,
                                                        ir.room_number,
                                                        ir.room_name,
                                                        ir.floor,
                                                        ir.status,
                                                        CASE WHEN ir.housekeeping_status IN ('pending', 'in_progress') AND ir.status <> 'cleaning' AND NOT " . rh_room_open_task_sql('ir') . " THEN 'completed' ELSE COALESCE(ir.housekeeping_status, '') END AS housekeeping_status,
                                                        COALESCE(r.name, '—') AS room_type
                                                 FROM individual_rooms ir
                                                 LEFT JOIN rooms r ON r.id = ir.room_type_id
                                                 WHERE ir.is_active = 1
                                                 ORDER BY ir.room_number ASC");
                    $rsRooms = [];
                    foreach ($statusStmt->fetchAll(PDO::FETCH_ASSOC) as $rsRow) {
                        $rsRooms[(int)$rsRow['room_id']] = $rsRow;
                    }
                    $rsUnits = [];
                    $rsPaired = [];
                    foreach (rh_joined_only_pairs(true) as $rsPair) {
                        $rsA = $rsRooms[$rsPair['room_a_id']] ?? null;
                        $rsB = $rsRooms[$rsPair['room_b_id']] ?? null;
                        if (!$rsA || !$rsB) {
                            continue;
                        }
                        $rsPaired[$rsPair['room_a_id']] = $rsPaired[$rsPair['room_b_id']] = true;
                        $rsUnits[] = ['status' => rh_joined_pair_status((string)$rsA['status'], (string)$rsB['status']), 'members' => [$rsA, $rsB], 'pair' => $rsPair];
                    }
                    foreach ($rsRooms as $rsId => $rsRow) {
                        if (!isset($rsPaired[$rsId])) {
                            $rsUnits[] = ['status' => (string)$rsRow['status'], 'members' => [$rsRow], 'pair' => null];
                        }
                    }
                    $rsUnits = array_values(array_filter($rsUnits, static fn($u) => $u['status'] === $statusKey));
                    usort($rsUnits, static fn($x, $y) => strnatcasecmp((string)$x['members'][0]['room_number'], (string)$y['members'][0]['room_number']));
                    $rsUnits = array_slice($rsUnits, 0, 50);

                    // Current guest and next booking per room: two queries for the whole list (primary room and booking_rooms).
                    $rsIds = [];
                    foreach ($rsUnits as $u) {
                        foreach ($u['members'] as $m) {
                            $rsIds[] = (int)$m['room_id'];
                        }
                    }
                    $rsSlots = rh_fd_room_booking_slots(rh_rooms_live_booking_rows($rsIds, $today), $today);
                    $rsDate = static function ($d): string {
                        $ts = strtotime((string)$d);
                        return $ts ? date('j M', $ts) : '—';
                    };

                    foreach ($rsUnits as $u) {
                        $current = null;
                        $next = null;
                        foreach ($u['members'] as $m) {
                            $slot = $rsSlots[(int)$m['room_id']] ?? null;
                            if (!$slot) {
                                continue;
                            }
                            if ($slot['current'] && $current === null) {
                                $current = $slot['current'];
                            }
                            if ($slot['next'] && ($next === null || [(string)$slot['next']['ci'], (int)$slot['next']['booking_id']] < [(string)$next['ci'], (int)$next['booking_id']])) {
                                $next = $slot['next'];
                            }
                        }

                        $first = $u['members'][0];
                        if ($u['pair']) {
                            $roomLabel = (string)$u['pair']['label'];
                            if (trim((string)($u['pair']['combined_name'] ?? '')) !== '') {
                                $roomLabel .= ' · ' . trim((string)$u['pair']['combined_name']);
                            }
                            $roomType = (string)($u['pair']['type_name'] ?? $first['room_type']);
                        } else {
                            $roomNumber = trim((string)($first['room_number'] ?? ''));
                            $roomName = trim((string)($first['room_name'] ?? ''));
                            $roomLabel = $roomNumber !== '' ? $roomNumber : ('Room #' . (int)($first['room_id'] ?? 0));
                            if ($roomName !== '') {
                                $roomLabel .= ' · ' . $roomName;
                            }
                            $roomType = (string)($first['room_type'] ?? '—');
                        }
                        $floors = [];
                        $hk = [];
                        foreach ($u['members'] as $m) {
                            if (trim((string)($m['floor'] ?? '')) !== '') {
                                $floors[(string)$m['floor']] = true;
                            }
                            $h = trim((string)($m['housekeeping_status'] ?? ''));
                            $hk[$h !== '' ? $humanizeStatus($h) : 'N/A'] = true;
                        }

                        $nextText = '—';
                        if ($next) {
                            $state = rh_fd_payment_state($next['amount_due'] ?? 0, $next['amount_paid'] ?? 0);
                            $payText = $state === 'paid' ? 'Paid' : ($state === 'partial' ? 'Partial · ' . $formatMoney((float)$next['amount_due']) . ' left to pay' : 'Unpaid');
                            $nextText = $rsDate($next['ci']) . ' → ' . $rsDate($next['co'])
                                . ' · ' . (string)($next['booking_reference'] ?? '')
                                . (trim((string)($next['guest_name'] ?? '')) !== '' ? ' · ' . trim((string)$next['guest_name']) : '')
                                . ' · ' . $payText;
                        }

                        $rowAction = ['href' => 'individual-rooms.php?status=' . urlencode($statusKey), 'label' => 'Rooms', 'target' => '_blank'];
                        $linkBooking = $current ?: $next;
                        if ($linkBooking && (int)$linkBooking['booking_id'] > 0) {
                            $rowAction = ['href' => 'booking-details.php?id=' . (int)$linkBooking['booking_id'], 'label' => 'Booking', 'target' => '_blank'];
                        }

                        $payload['rows'][] = [
                            'room' => $roomLabel,
                            'type' => $roomType !== '' ? $roomType : '—',
                            'floor' => $floors ? implode(' / ', array_keys($floors)) : '—',
                            'housekeeping' => implode(' / ', array_keys($hk)),
                            'booking' => $current && trim((string)($current['booking_reference'] ?? '')) !== '' ? (string)$current['booking_reference'] : '—',
                            'guest' => $current && trim((string)($current['guest_name'] ?? '')) !== '' ? (string)$current['guest_name'] : '—',
                            'next' => $nextText,
                            'action' => $rowAction,
                        ];
                    }
                    $payload['empty'] = 'No rooms currently match this status.' . ($rsLine !== '' ? ' ' . $rsLine : '');
                    break;
                }
                throw new RuntimeException('Unknown insight card');
        }

        $normalizeInsightRows($payload);
        // No popup offers a page the user would be refused (card buttons, row actions, linked cells).
        $payload = rh_dash_insight_strip_links($payload, $dash_can);
        // Group booking icon (owner 2026-12-06): a linked booking cell (booking-details.php?id=N) gets 'grp', one query.
        if (is_file(__DIR__ . '/includes/group-icon.php')) { require_once __DIR__ . '/includes/group-icon.php'; }
        $dbInsId = static function ($cell): int {
            return (is_array($cell) && preg_match('/^booking-details\.php\?id=(\d+)$/', (string)($cell['href'] ?? ''), $m)) ? (int)$m[1] : 0;
        };
        $dbInsIds = [];
        foreach ($payload['rows'] ?? [] as $insRow) {
            foreach ((array)$insRow as $insCell) {
                $dbInsIds[] = $dbInsId($insCell);
            }
        }
        $dbInsGrp = (function_exists('rh_group_info_batch') ? rh_group_info_batch($pdo, $dbInsIds) : []);
        if ($dbInsGrp) {
            foreach ($payload['rows'] as $insRi => $insRow) {
                foreach ((array)$insRow as $insKey => $insCell) {
                    $insBid = $dbInsId($insCell);
                    if ($insBid > 0 && isset($dbInsGrp[$insBid])) {
                        $payload['rows'][$insRi][$insKey]['grp'] = $dbInsGrp[$insBid];
                    }
                }
            }
        }

        echo json_encode($payload);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'Unable to load this card detail right now.',
        ]);
    }
    exit;
}

$site_name = getSetting('site_name');
$currency_symbol = getSetting('currency_symbol');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="RH Admin">
    <link rel="manifest" href="manifest.php" crossorigin="use-credentials">
    <link rel="icon" href="../favicon.ico" sizes="any">
    <link rel="shortcut icon" href="../favicon.ico">
    <title>Dashboard | <?php echo htmlspecialchars($site_name); ?> Admin</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,500;0,600;1,300;1,400;1,500&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-styles.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-styles.css'); ?>">
    <link rel="stylesheet" href="css/admin-components.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-components.css'); ?>">
<link rel="stylesheet" href="css/admin-kpi.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-kpi.css'); ?>">
    <link rel="stylesheet" href="css/admin-cockpit.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-cockpit.css'); ?>">
    <link rel="stylesheet" href="css/dashboard.css?v=<?php echo @filemtime(__DIR__ . '/css/dashboard.css'); ?>">
</head>

<body>

    <?php require_once 'includes/admin-header.php'; ?>

    <div class="content" data-rh-page-header-normalized="1"><?php /* the cockpit hero is this page's header */ ?>
        <?php if (isset($_GET['error']) && $_GET['error'] === 'access_denied'): ?>
            <div style="background:#fff3e0; border:1px solid #ffe0b2; border-radius:8px; padding:14px 20px; margin-bottom:20px; color:#e65100; display:flex; align-items:center; gap:10px; font-size:14px;">
                <i class="fas fa-exclamation-triangle"></i> You do not have permission to access that page. Contact your administrator to request access.
            </div>
        <?php endif; ?>
        <?php if (isset($_GET['error']) && $_GET['error'] === 'module_disabled'): ?>
            <div style="background:#fff3e0; border:1px solid #ffe0b2; border-radius:8px; padding:14px 20px; margin-bottom:20px; color:#e65100; display:flex; align-items:center; gap:10px; font-size:14px;">
                <i class="fas fa-puzzle-piece"></i> That page belongs to a module that's disabled for this installation. Enable it from Module Settings if you need access.
            </div>
        <?php endif; ?>
        <?php
        // Backup freshness warning (one plain message; the health panel below skips its own copy).
        $bkBannerShown = false;
        if (hasPermission((int)$user['id'], 'booking_settings')) {
            $bkTs = (int)strtotime((string)getSetting('last_backup_at', ''));
            if ($bkTs <= 0 || (time() - $bkTs) > 36 * 3600):
                $bkBannerShown = true;
                $bkErrAt = trim((string)getSetting('last_backup_error_at', ''));
                $bkCanOpen = in_array($user['role'] ?? '', ['admin', 'manager'], true); ?>
            <div style="background:#fff3e0; border:1px solid #ffe0b2; border-radius:8px; padding:14px 20px; margin-bottom:20px; color:#e65100; display:flex; align-items:center; gap:10px; font-size:14px; flex-wrap:wrap;">
                <i class="fas fa-database"></i>
                <span style="flex:1 1 260px;">
                    <?php echo $bkTs > 0
                        ? 'Your hotel data has not been backed up for ' . (int)floor((time() - $bkTs) / 3600) . ' hours.'
                        : 'Your hotel data has not been backed up yet.'; ?>
                    If the system failed now, recent bookings could be lost.
                    Ask an administrator to open Backups and press Run Backup Now.
                    <?php if ($bkErrAt !== ''): ?>The last attempt failed on <?php echo htmlspecialchars($bkErrAt); ?>.<?php endif; ?>
                </span>
                <?php if ($bkCanOpen): ?>
                    <a href="backup-management.php" class="btn btn-sm btn-outline" style="white-space:nowrap;">Open Backups</a>
                <?php endif; ?>
            </div>
        <?php endif;
        } ?>

        <?php
        /* =====================================================================
         * Cockpit view-model — everything the page shows is decided here so the
         * markup below stays a plain render.
         * =================================================================== */
        $uid = (int)$user['id'];
        $cur = htmlspecialchars((string)$currency_symbol, ENT_QUOTES, 'UTF-8');
        $money = static function ($v) use ($cur): string {
            return '<span class="ck-cur">' . $cur . '</span>' . number_format((float)$v, 2);
        };
        $moneyShort = static function ($v) use ($cur): string {
            $v = (float)$v;
            if (abs($v) >= 1000000) { return $cur . number_format($v / 1000000, 1) . 'M'; }
            if (abs($v) >= 10000)   { return $cur . number_format($v / 1000, 1) . 'k'; }
            return $cur . number_format($v, 0);
        };
        $initials = static function (string $name): string {
            $parts = preg_split('/\s+/', trim($name)) ?: [];
            $out = '';
            foreach (array_slice($parts, 0, 2) as $p) { $out .= mb_strtoupper(mb_substr($p, 0, 1)); }
            return $out !== '' ? $out : '?';
        };
        // "Room 12 · Baobab": the room number always, plus the room's name when it has its own.
        $unitText = static function ($number, $name): string {
            $number = trim((string)$number);
            $name = trim((string)$name);
            if ($number === '') { return $name; }
            $text = 'Room ' . $number;
            if ($name !== '' && strcasecmp($name, $number) !== 0 && strcasecmp($name, $text) !== 0) { $text .= ' · ' . $name; }
            return $text;
        };
        // "in 14 Nov → out 17 Nov · 3 nights": the whole stay on one line.
        $stayText = static function (array $b): string {
            $in = strtotime((string)($b['check_in_date'] ?? ''));
            $out = strtotime((string)($b['check_out_date'] ?? ''));
            $n = (int)($b['number_of_nights'] ?? 0);
            $text = ($in ? 'in ' . date('j M', $in) : '') . ($out ? ' → out ' . date('j M', $out) : '');
            if ($n > 0) { $text .= ' · ' . $n . ' night' . ($n === 1 ? '' : 's'); }
            return trim($text);
        };
        // Room(s) per booking id for the dashboard lists, filled once below (every unit of a joined room).
        $unitLabels = [];
        $roomLabel = static function (array $b) use (&$unitLabels, $unitText): string {
            $id = (int)($b['id'] ?? 0);
            if ($id > 0 && isset($unitLabels[$id])) { return $unitLabels[$id]; }
            $unit = $unitText($b['individual_room_number'] ?? '', $b['individual_room_name'] ?? '');
            return $unit !== '' ? $unit : 'Unassigned';
        };
        $can = static function (string $page) use ($uid): bool {
            return !function_exists('rhCanLinkTo') || rhCanLinkTo($uid, $page);
        };

        $hour = (int)date('G');
        $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
        $firstName = trim(explode(' ', trim((string)($user['full_name'] ?: $user['username'])))[0] ?? '');

        // Today's arrivals still to come (pending/confirmed)
        $checkin_bookings = [];
        if ($mod_bookings) {
            try {
                $st = $pdo->prepare("
                    SELECT b.*, r.name as room_name,
                           ir.room_number as individual_room_number, ir.room_name as individual_room_name
                    FROM bookings b
                    LEFT JOIN rooms r ON b.room_id = r.id
                    LEFT JOIN individual_rooms ir ON b.individual_room_id = ir.id
                    WHERE b.deleted_at IS NULL AND b.check_in_date = ? AND " . rh_fd_status_in_sql('b.status', array_merge(rh_fd_still_to_arrive_statuses(), rh_fd_arrived_statuses())) . "
                    ORDER BY FIELD(b.status, 'pending', 'confirmed', 'checked-in', 'checked-out'), b.created_at ASC");
                $st->execute([$today]);
                $checkin_bookings = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { $checkin_bookings = []; }
        }

        // Movements ahead (owner 2026-11-25): the Today's movements card flips between Today, Tomorrow, the next
        // 7 days and the next 30 days. Today's own lists above stay exactly as they are; the days after today
        // (tomorrow to +30) load here, display only. Each row carries its dates and the switcher shows the rows
        // in the chosen range. Arrivals = confirmed/pending due in; departures = due out (in house or still to
        // arrive); events = any day of the event inside the range.
        $mvAheadFrom = date('Y-m-d', strtotime($today . ' +1 day'));
        $mvWeekTo    = date('Y-m-d', strtotime($today . ' +7 day'));
        $mvAheadTo   = date('Y-m-d', strtotime($today . ' +30 day'));
        $mvAheadCap  = 500; // rows per list; the note under a list says when there are more
        $mvArrAhead = $mvDepAhead = $mvEvtAhead = [];
        if ($mod_bookings) {
            try {
                $st = $pdo->prepare("
                    SELECT b.*, r.name AS room_name,
                           ir.room_number AS individual_room_number, ir.room_name AS individual_room_name
                    FROM bookings b
                    LEFT JOIN rooms r ON b.room_id = r.id
                    LEFT JOIN individual_rooms ir ON b.individual_room_id = ir.id
                    WHERE b.deleted_at IS NULL AND b.check_in_date BETWEEN ? AND ?
                      AND " . rh_fd_status_in_sql('b.status', rh_fd_still_to_arrive_statuses()) . "
                    ORDER BY b.check_in_date ASC, FIELD(b.status, 'pending', 'confirmed'), b.created_at ASC
                    LIMIT " . ($mvAheadCap + 1));
                $st->execute([$mvAheadFrom, $mvAheadTo]);
                $mvArrAhead = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { $mvArrAhead = []; }
            try {
                $st = $pdo->prepare("
                    SELECT b.id, b.booking_reference, b.guest_name, b.room_guest_name, b.check_in_date, b.check_out_date,
                           b.number_of_nights, b.amount_due, b.payment_status, b.status, r.name AS room_name,
                           ir.room_number AS individual_room_number, ir.room_name AS individual_room_name
                    FROM bookings b
                    LEFT JOIN rooms r ON b.room_id = r.id
                    LEFT JOIN individual_rooms ir ON b.individual_room_id = ir.id
                    WHERE b.deleted_at IS NULL AND b.check_out_date BETWEEN ? AND ?
                      AND " . rh_fd_status_in_sql('b.status', array_merge(['checked-in'], rh_fd_still_to_arrive_statuses())) . "
                    ORDER BY b.check_out_date ASC, b.guest_name ASC
                    LIMIT " . ($mvAheadCap + 1));
                $st->execute([$mvAheadFrom, $mvAheadTo]);
                $mvDepAhead = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { $mvDepAhead = []; }
        }
        if ($mod_conference) {
            try {
                $mvHasEnd = rh_conf_has_end_date($pdo);
                $st = $pdo->prepare("
                    SELECT ci.id, ci.company_name, ci.contact_person, ci.event_date, " . ($mvHasEnd ? 'ci.end_date' : 'NULL AS end_date') . ",
                           ci.start_time, ci.end_time, ci.number_of_attendees, ci.status, cr.name AS room_name
                    FROM conference_inquiries ci
                    LEFT JOIN conference_rooms cr ON ci.conference_room_id = cr.id
                    WHERE " . ($mvHasEnd ? "ci.event_date <= ? AND COALESCE(ci.end_date, ci.event_date) >= ?" : "ci.event_date BETWEEN ? AND ?") . "
                      AND ci.status IN ('confirmed', 'pending')
                    ORDER BY ci.event_date ASC, ci.start_time ASC
                    LIMIT " . ($mvAheadCap + 1));
                $st->execute($mvHasEnd ? [$mvAheadTo, $mvAheadFrom] : [$mvAheadFrom, $mvAheadTo]);
                $mvEvtAhead = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { $mvEvtAhead = []; }
        }
        $mvMore = [
            'arrivals' => count($mvArrAhead) > $mvAheadCap,
            'departures' => count($mvDepAhead) > $mvAheadCap,
            'events' => count($mvEvtAhead) > $mvAheadCap,
        ];
        $mvArrAhead = array_slice($mvArrAhead, 0, $mvAheadCap);
        $mvDepAhead = array_slice($mvDepAhead, 0, $mvAheadCap);
        $mvEvtAhead = array_slice($mvEvtAhead, 0, $mvAheadCap);

        // Rooms held by the bookings in Today's movements and Week ahead, in one read: every unit a
        // booking holds (both rooms of a joined room). A checked-out stay has released its rooms, so
        // those few use getBookingRooms(), which returns the set the stay last held. Display only.
        if ($mod_bookings) {
            $unitIds = [];
            foreach ([$checkin_bookings, $departureList, $upcoming_checkins, $mvArrAhead, $mvDepAhead] as $unitList) {
                foreach ($unitList as $ub) { $unitIds[(int)($ub['id'] ?? 0)] = (string)($ub['status'] ?? ''); }
            }
            unset($unitIds[0]);
            if ($unitIds) {
                try {
                    if (bookingAvailabilityTableExists('booking_rooms')) {
                        $marks = implode(',', array_fill(0, count($unitIds), '?'));
                        $st = $pdo->prepare("SELECT br.booking_id, ir.room_number, ir.room_name
                            FROM booking_rooms br
                            JOIN individual_rooms ir ON ir.id = br.individual_room_id
                            WHERE br.booking_id IN ($marks) AND br.released_at IS NULL
                            ORDER BY br.booking_id, br.is_primary DESC, ir.room_number ASC, br.id ASC");
                        $st->execute(array_keys($unitIds));
                        $unitParts = [];
                        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                            $text = $unitText($ur['room_number'] ?? '', $ur['room_name'] ?? '');
                            if ($text !== '') { $unitParts[(int)$ur['booking_id']][$text] = true; }
                        }
                        foreach ($unitParts as $bid => $texts) { $unitLabels[$bid] = implode(' + ', array_keys($texts)); }
                    }
                    foreach ($unitIds as $bid => $ustatus) {
                        if (isset($unitLabels[$bid]) || $ustatus !== 'checked-out') { continue; }
                        $texts = [];
                        foreach (getBookingRooms((int)$bid) as $ur) {
                            $text = $unitText($ur['room_number'] ?? '', $ur['room_name'] ?? '');
                            if ($text !== '') { $texts[$text] = true; }
                        }
                        if ($texts) { $unitLabels[$bid] = implode(' + ', array_keys($texts)); }
                    }
                } catch (Throwable $e) { /* rows fall back to the booking's own room */ }
            }
        }

        // Guest flag chips on Today's movements arrivals and Week ahead (B3, owner 2026-11-24): returning guest
        // (one batch query, the guest-history rule), special request, deposit unpaid (pending/confirmed only; never a
        // group child room or a company-billed booking). Shown only when true. Display only.
        $guestFlags = [];
        if ($mod_bookings && ($checkin_bookings || $upcoming_checkins || $mvArrAhead)) {
            require_once __DIR__ . '/../includes/guest-history.php';
            $flagRows = [];
            foreach (array_merge($checkin_bookings, $upcoming_checkins, $mvArrAhead) as $fr) { $flagRows[(int)($fr['id'] ?? 0)] = $fr; }
            unset($flagRows[0]);
            $flagRows = array_values($flagRows);
            $flagStays = rh_guest_history_stays_for($pdo, $flagRows);
            $flagAccounts = null;
            foreach ($flagRows as $fb) {
                $fid = (int)($fb['id'] ?? 0);
                if ($fid <= 0 || isset($guestFlags[$fid])) { continue; }
                $onAccount = (int)($fb['billing_account_id'] ?? 0) > 0; // unreadable company billing = no chip (never a false "unpaid")
                if ($onAccount && rh_fd_deposit_unpaid($fb) && is_file(__DIR__ . '/../includes/billing-accounts.php')) {
                    try {
                        require_once __DIR__ . '/../includes/billing-accounts.php';
                        if ($flagAccounts === null) {
                            $flagAccounts = [];
                            foreach (rh_billing_accounts($pdo) as $fa) { $flagAccounts[(int)$fa['id']] = $fa; }
                        }
                        $onAccount = !empty(rh_booking_billing($pdo, $fb, $flagAccounts)['on_account']);
                    } catch (Throwable $e) { $onAccount = true; }
                }
                $guestFlags[$fid] = [
                    'returning' => rh_guest_history_return_label((int)($flagStays[$fid] ?? 0)),
                    'request' => rh_fd_request_short($fb['special_requests'] ?? ''),
                    'request_full' => trim((string)($fb['special_requests'] ?? '')),
                    'deposit' => rh_fd_deposit_unpaid($fb, $onAccount),
                ];
            }
        }
        $flagChips = static function (array $b) use ($guestFlags): string {
            $f = $guestFlags[(int)($b['id'] ?? 0)] ?? null;
            if (!$f) { return ''; }
            $h = '';
            if ($f['returning'] !== '') {
                $h .= '<span class="ck-flag ck-flag--return">' . htmlspecialchars($f['returning'], ENT_QUOTES, 'UTF-8') . '</span>';
            }
            if ($f['request'] !== '') {
                $h .= '<span class="ck-flag ck-flag--request" title="' . htmlspecialchars($f['request_full'], ENT_QUOTES, 'UTF-8') . '">Request: '
                    . htmlspecialchars($f['request'], ENT_QUOTES, 'UTF-8') . '</span>';
            }
            if ($f['deposit']) {
                $h .= '<span class="ck-flag ck-flag--deposit">Deposit unpaid</span>';
            }
            return $h !== '' ? '<span class="ck-flags">' . $h . '</span>' : '';
        };

        $roomSummary =($mod_bookings || $mod_roomboard || $mod_housekeeping) ? getRoomDashboardSummary() : [];
        $roomStatuses = $mod_roomboard ? getRoomStatuses() : [];
        $statusCounts = $roomSummary['status_counts'] ?? [];
        $totalRooms = $mod_roomboard ? array_sum($statusCounts) : 0;
        $occupiedRooms = (int)($statusCounts['occupied'] ?? 0);
        // Occupancy base (owner 2026-10-21): all rooms minus out-of-order minus maintenance.
        $sellableRooms = max(0, $totalRooms - (int)($statusCounts['out_of_order'] ?? 0) - (int)($statusCounts['maintenance'] ?? 0));
        $occupancy = (float)($roomSummary['occupancy_rate'] ?? 0);
        $noShows = (int)($roomSummary['no_show_candidates'] ?? 0);
        // Owner fault 2026-11-12: the panel counted clean rooms now as sellable while tomorrow was full. The physical state
        // (donut) stays; the sub line now says what is free tonight and booked tomorrow, from the booking engine.
        $roomOutlook = ($mod_roomboard && $totalRooms > 0) ? rh_rooms_night_outlook($today, 2) : ['ok' => false];
        $outlookTomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
        $outlookTonightRow = $roomOutlook['nights'][$today] ?? null;
        $outlookTomorrowRow = $roomOutlook['nights'][$outlookTomorrow] ?? null;

        $arrivalsTotal = (int)$today_checkins + $dayProgress['arrived'];
        // Overdue guests (still in after their checkout date) count as departures still to do.
        $departuresTotal = (int)$today_checkouts + $dayProgress['departed'] + $overdueDepartures;
        $departuresStillToGo = (int)$today_checkouts + $overdueDepartures;
        // Due out today and owing: exactly the guests Bookings "Today's Check-outs" lists (overdue guests have their own chip).
        $departuresOwing = rh_fd_departures_owing($departureList);
        // Confirmed arrivals still owing inside the pre-arrival reminder window: the same shared list as Bookings
        // ?chase=arrivals and the daily staff email (includes/arrivals-chase.php). Red when any is urgent.
        $arrivalsOwing = 0;
        $attnOver = [];
        if (!empty($attnGate['arrivals_owing'])) {
            try {
                require_once __DIR__ . '/../includes/arrivals-chase.php';
                $arrChase = rh_arrivals_to_chase($pdo);
                $arrivalsOwing = count($arrChase['rows']);
                $attnOver['arrivals_owing'] = [
                    'tone' => $arrChase['urgent'] > 0 ? 'red' : 'amber',
                    'hint' => rh_arrivals_chase_rule_words((int)$arrChase['window'], (int)$arrChase['urgent_days']),
                ];
            } catch (Throwable $e) {
                error_log('Dashboard arrivals to chase: ' . $e->getMessage());
            }
        }

        // ---- Needs-attention queue: only what is non-zero is shown loudly ----
        // Items, gates, links and hints: admin/includes/dashboard-attention.php (one gate per item, $attnGate above);
        // a link shows only when the user can open its page, otherwise the item is plain text.
        $attn = rh_dash_attention_items($attnGate, [
            'overdue_arrivals'       => $noShows,
            'overdue_departures'     => $overdueDepartures,
            'pending_bookings'       => (int)$pending_bookings,
            'departures_owing'       => $departuresOwing,
            'arrivals_owing'         => $arrivalsOwing,
            'refunds_pending'        => (int)$finance['refunds_pending'],
            'pending_conference'     => (int)$pending_conference,
            'unread_contact'         => (int)$guestSvc['unread_contact'],
            'pending_reviews'        => (int)$guestSvc['pending_reviews'],
            'pending_events'         => (int)$guestSvc['pending_events'],
            'pending_gym'            => (int)$guestSvc['pending_gym'],
            'gym_expiring'           => (int)$gymDash['expiring_members'],
            'rooms_out_of_service'   => (int)$guestSvc['maintenance_open'],
            'housekeeping_due'       => (int)$guestSvc['housekeeping_due'],
            'room_service_open'      => (int)$ops['room_service_pending'],
            'room_service_reminders' => (int)$ops['room_service_reminders_due'],
            'open_tabs'              => (int)$ops['open_tabs'],
            'expired_batches'        => (int)$stock['expired_batches'],
            'low_stock'              => (int)$stock['low_stock'],
        ], $can, isRestaurantEnabled(), $attnOver);
        [$attnOpen, $attnClear, $attnTotal] = rh_dash_attention_split($attn);

        // ---- Hero sentence ----
        $lede = [];
        if ($mod_bookings) {
            $lede[] = $arrivalsTotal . ' arrival' . ($arrivalsTotal === 1 ? '' : 's');
            $lede[] = $departuresTotal . ' departure' . ($departuresTotal === 1 ? '' : 's');
        } elseif ($mod_pos) {
            $lede[] = (int)$ops['orders_today'] . ' order' . ((int)$ops['orders_today'] === 1 ? '' : 's') . ' settled';
        } elseif ($mod_gym) {
            $lede[] = (int)$gymDash['active_members'] . ' active members';
        }
        if ($mod_conference && $today_conferences > 0) { $lede[] = $today_conferences . ' event' . ($today_conferences == 1 ? '' : 's'); }
        $ledeText = $lede ? implode(', ', $lede) . ' today' : 'Here is your day';
        // Same live figure as the Needs-attention badge ($attnTotal = sum of the open items' counts), so the two always match.
        $ledeTail = $attnTotal > 0 ? ' — ' . $attnTotal . ' thing' . ($attnTotal === 1 ? '' : 's') . ' need' . ($attnTotal === 1 ? 's' : '') . ' you.' : ' — nothing needs you right now.';
        $ledeText .= $ledeTail;

        // ---- Last sign-in line + day status chip (first-login plan A2-A4) ----
        require_once __DIR__ . '/includes/dashboard-firstlogin.php';
        require_once __DIR__ . '/includes/dashboard-since-data.php';
        $heroPrevSignin = rh_dash_prev_signin($pdo, $uid, (int)($_SESSION['admin_login_log_id'] ?? 0));
        $heroSigninText = $heroPrevSignin === null ? '' : rh_dash_last_signin_text($heroPrevSignin, date('Y-m-d'));
        $heroEodChip = null;
        if ($can('end-of-day-report.php')) {
            $heroEodStatus = rh_dash_eod_status($pdo, new DateTimeImmutable('now'));
            $heroEodChip = $heroEodStatus === null ? null : rh_dash_eod_chip($heroEodStatus, date('Y-m-d'));
        }
        // ---- Since you were last here (first-login plan B1/B2): replaces the lede when there is an earlier sign-in ----
        // Window = previous sign-in -> now; each count is the row count of the list its link opens (same since). Bookings
        // items need the bookings module, the money item needs dashboard_takings ($show_takings); links only via $can.
        require_once __DIR__ . '/includes/bookings-list-filters.php'; // rh_bk_since_filter / rh_bk_since_clause (pure)
        $heroSinceHtml = '';
        $heroSince =is_array($heroPrevSignin) ? rh_bk_since_filter((string)($heroPrevSignin['at'] ?? '')) : '';
        if ($heroSince !== '') {
            $heroSinceCounts = rh_dash_since_counts($pdo, $heroSince, ['bookings' => $mod_bookings, 'payments' => $show_takings,
                'scope_types' => rh_dash_pay_scope_types(function_exists('rh_enabled_booking_types') ? rh_enabled_booking_types() : [])]);
            if ($heroSinceCounts !== null) {
                $heroSinceHtml = rh_dash_since_line($heroSinceCounts, $heroSince, $money, $can, $ledeTail); // HTML, each part escaped inside
            }
        }

        // ---- Handover note + first-login welcome card (first-login plan C3/C4) ----
        // null = the handover tables are not there yet (migration 091 runs by hand): no button, no item, page as before.
        $handover = rh_dash_handover_unread($pdo, $uid);
        $handoverNote = $handover['note'] ?? null;
        $handoverFrom = $handoverNote ? rh_dash_handover_from_text($handoverNote['from'], $handoverNote['at'], date('Y-m-d'), (int)$handover['more']) : '';
        // One list for the hero Guides menu and the welcome card (same conditions).
        $guideLinks = rh_dash_guide_links([
            'bookings' => $mod_bookings, 'pos' => $mod_pos, 'kds' => $mod_station_kds, 'bds' => $mod_station_bds, 'cds' => $mod_station_cds,
            'room_service' => $mod_station_room_service, 'housekeeping' => $mod_housekeeping, 'stock' => $mod_stock || $mod_orders,
            'finance' => $finance_guide, 'reports' => $mod_finance && $dash_perm('reports'),
        ]);
        $welcomeCard = null;
        if (rh_dash_welcome_show($pdo, $uid)) {
            $welcomeRole = (string)($user['role'] ?? '');
            $welcomeRoles = getAllRoles();
            $welcomeCard = [
                'label' => rh_role_display_label(['role' => $welcomeRole, 'is_super_admin' => rh_is_super_admin($uid) ? 1 : 0]),
                'desc' => (string)($welcomeRoles[$welcomeRole]['description'] ?? ''),
                'pages' => rh_dash_welcome_pages($welcomeRole, $can),
            ];
        }

        // ---- Trend chart scaling ----
        $trendMax = max(1.0, ...array_values($revenueTrend ?: [0]));
        $trendTotal = array_sum($revenueTrend);
        $weekMax = max(1, ...array_values($weekAhead ?: [0]));
        $confByDay = [];
        foreach ($upcoming_conferences as $c) { $confByDay[$c['event_date']] = ($confByDay[$c['event_date']] ?? 0) + 1; }
        // The Money panel: the takings chart only with dashboard_takings, the till line only with dashboard_pos_sales;
        // refunds to approve (and open tabs with it) are work queues and keep their own gates (Owed to us has no line here).
        $moneyRefundLine = $mod_finance && $dash_perm('payments', 'refund_payment');
        $hasMoney = $show_takings || $pos_sales || $moneyRefundLine;
        $roomColors = [
            'occupied' => '#231F1C', 'available' => '#3f8f5a', 'cleaning' => '#c9a227',
            'inspection' => '#2f6fad', 'maintenance' => '#b4632f', 'out_of_order' => '#9aa1ab',
        ];
        ?>

        <div class="ck" data-ck-root>

        <!-- ============ HERO ============ -->
        <header class="ck-hero">
            <div class="ck-hero__intro">
                <p class="ck-eyebrow"><i class="far fa-calendar"></i> <?php echo date('l, j F Y'); ?> <span class="ck-dot"></span> <span id="ckClock"><?php echo date('H:i'); ?></span><?php if ($heroEodChip): ?> <span class="ck-dot"></span> <?php if ($heroEodChip['href'] !== null): ?><a class="ck-daychip ck-daychip--<?php echo $heroEodChip['state']; ?>" href="<?php echo htmlspecialchars($heroEodChip['href']); ?>"><i class="fas fa-circle-exclamation" aria-hidden="true"></i> <?php echo htmlspecialchars($heroEodChip['text']); ?></a><?php else: ?><span class="ck-daychip ck-daychip--<?php echo $heroEodChip['state']; ?>"><i class="fas fa-check" aria-hidden="true"></i> <?php echo htmlspecialchars($heroEodChip['text']); ?></span><?php endif; ?><?php endif; ?></p>
                <h1 class="ck-hero__title"><?php echo $greeting; ?><?php echo $firstName !== '' ? ', ' . htmlspecialchars($firstName) : ''; ?></h1>
                <?php if ($heroSinceHtml !== ''): ?>
                <p class="ck-hero__lede ck-hero__since"><?php echo $heroSinceHtml; ?></p>
                <?php else: ?>
                <p class="ck-hero__lede"><?php echo htmlspecialchars($ledeText); ?></p>
                <?php endif; ?>
                <?php if ($heroSigninText !== ''): ?>
                    <p class="ck-hero__signin"><?php echo htmlspecialchars($heroSigninText); ?> Not you? <a href="change-password.php">Change your password</a></p>
                <?php endif; ?>
            </div>
            <nav class="ck-hero__actions" aria-label="Quick actions">
                <?php if ($mod_bookings && $can('create-booking.php')): ?>
                    <a class="ck-btn ck-btn--primary" href="create-booking.php"><i class="fas fa-plus"></i><span>New booking</span></a>
                <?php endif; ?>
                <?php if ($mod_bookings && $can('calendar.php')): ?>
                    <a class="ck-btn" href="calendar.php"><i class="far fa-calendar-days"></i><span>Calendar</span></a>
                <?php endif; ?>
                <?php if ($mod_pos && $can('pos.php')): ?>
                    <a class="ck-btn<?php echo $mod_bookings ? '' : ' ck-btn--primary'; ?>" href="pos.php" target="_blank" rel="noopener"><i class="fas fa-cash-register"></i><span>POS</span></a>
                <?php endif; ?>
                <?php if ($raw_gym && !$mod_bookings && $can('gym-checkin.php')): ?>
                    <a class="ck-btn ck-btn--primary" href="gym-checkin.php"><i class="fas fa-id-badge"></i><span>Member check-in</span></a>
                <?php endif; ?>
                <?php if ($can('end-of-day-report.php')): ?>
                    <a class="ck-btn" href="end-of-day-report.php"><i class="fas fa-file-invoice-dollar"></i><span>Day report</span></a>
                <?php endif; ?>
                <?php if ($mod_finance && $can('accounting-dashboard.php')): ?>
                    <a class="ck-btn" href="accounting-dashboard.php"><i class="fas fa-scale-balanced"></i><span>Accounting</span></a>
                <?php endif; ?>
                <?php if ($handover !== null): ?>
                    <button type="button" class="ck-btn ck-btn--ghost" id="ckHandoverOpen" aria-expanded="false" aria-controls="ckHandoverForm"><i class="fas fa-clipboard"></i><span>Handover note</span></button>
                <?php endif; ?>
                <details class="ck-menu">
                    <summary class="ck-btn ck-btn--ghost" aria-label="Guides"><i class="fas fa-book-open"></i><span>Guides</span><i class="fas fa-chevron-down ck-menu__caret"></i></summary>
                    <div class="ck-menu__list">
                        <?php foreach ($guideLinks as $gl): ?>
                        <a href="<?php echo htmlspecialchars($gl['href']); ?>" target="_blank" rel="noopener"><i class="fas <?php echo htmlspecialchars($gl['icon']); ?>"></i> <?php echo htmlspecialchars($gl['label']); ?></a>
                        <?php endforeach; ?>
                    </div>
                </details>
            </nav>
        </header>

        <?php if ($handover !== null): ?>
        <!-- Handover note form (first-login plan C3): opened by the hero button, posts to api/handover-notes.php. -->
        <form class="ck-panel ck-handover-form" id="ckHandoverForm" hidden>
            <label class="ck-field" for="ckHandoverBody"><span>Handover note for the next shift</span></label>
            <textarea id="ckHandoverBody" name="body" maxlength="1000" rows="3" required></textarea><?php /* 1000: the browser counts emoji as 2; the 500-character limit is checked on Save (JS + server, both per character) */ ?>
            <p class="ck-handover-form__hint">Everyone sees it at the top of Needs attention until they mark it read. It stops showing after 48 hours.</p>
            <div class="ck-handover-form__actions">
                <button type="submit" class="ck-btn ck-btn--primary ck-btn--sm" id="ckHandoverSave">Save</button>
                <button type="button" class="ck-btn ck-btn--sm" id="ckHandoverCancel">Cancel</button>
            </div>
        </form>
        <?php endif; ?>

        <?php if ($welcomeCard): ?>
        <!-- First-login welcome card (first-login plan C4): shown until "Got it" (api/dashboard-seen.php). -->
        <section class="ck-panel ck-welcome" id="ckWelcome" aria-labelledby="ckWelcomeTitle">
            <div class="ck-welcome__body">
                <h2 class="ck-panel__title" id="ckWelcomeTitle">Welcome to your dashboard</h2>
                <p class="ck-welcome__role">You are signed in as <strong><?php echo htmlspecialchars($welcomeCard['label']); ?></strong><?php echo $welcomeCard['desc'] !== '' ? '. ' . htmlspecialchars($welcomeCard['desc']) . '.' : '.'; ?></p>
                <?php if ($welcomeCard['pages']): ?>
                <p class="ck-welcome__label">Your main pages</p>
                <div class="ck-welcome__links">
                    <?php foreach ($welcomeCard['pages'] as $wp): ?>
                    <a class="ck-chip" href="<?php echo htmlspecialchars($wp['page']); ?>"><i class="fas <?php echo htmlspecialchars($wp['icon']); ?>"></i> <?php echo htmlspecialchars($wp['label']); ?></a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php if ($guideLinks): ?>
                <p class="ck-welcome__label">Guides</p>
                <div class="ck-welcome__links">
                    <?php foreach ($guideLinks as $gl): ?>
                    <a class="ck-chip ck-chip--muted" href="<?php echo htmlspecialchars($gl['href']); ?>" target="_blank" rel="noopener"><i class="fas <?php echo htmlspecialchars($gl['icon']); ?>"></i> <?php echo htmlspecialchars($gl['label']); ?></a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <button type="button" class="ck-btn ck-btn--sm" id="ckWelcomeDismiss">Got it</button>
        </section>
        <?php endif; ?>

        <?php if (hasPermission($uid, 'system_logs')): ?>
        <!-- System health: silent while all is well; appears only when something needs the owner's attention.
             Polls admin/api/system-health.php every 5 minutes. -->
        <div class="dashboard-health-alert" id="sysHealthAlert" role="status" hidden>
            <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
            <div class="dashboard-health-alert__body">
                <strong>System needs attention</strong>
                <ul id="sysHealthIssues"></ul>
            </div>
            <div class="dashboard-health-alert__actions">
                <a href="backup-management.php" class="btn btn-sm btn-outline">Backups</a>
                <a href="system-logs.php" class="btn btn-sm btn-outline">System Logs</a>
            </div>
        </div>
        <?php endif; ?>

        <?php
        // The small "?" beside a figure (shared dot: admin/css/help-tooltips.css, bubble from admin/includes/help-tooltips.php).
        // tabindex/role are set here because a dot inside a card link is left out of the tab order by the shared script.
        $ckHelp = static function (string $name, string $tip): string {
            return '<i class="help" data-tip="' . htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') . '" aria-label="What ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ' shows" tabindex="0" role="button">?</i>';
        };
        ?>
        <!-- ============ KPI STRIP ============ -->
        <section class="ck-kpis" aria-label="Key figures">
            <?php if ($mod_bookings): ?>
                <?php if ($mod_roomboard && $totalRooms > 0): ?>
                <a class="ck-kpi ck-kpi--dark js-dashboard-insight" data-insight-card="room_status_overview" data-insight-label="Room status" href="room-dashboard.php">
                    <span class="ck-kpi__icon"><i class="fas fa-bed"></i></span>
                    <span class="ck-kpi__label">Occupancy<?php echo $ckHelp('Occupancy', 'Rooms with a guest checked in right now, over rooms that can be sold (all rooms minus out of order minus maintenance). Bookings for tonight or later are not counted until the guest checks in.'); ?></span>
                    <span class="ck-kpi__value"><?php echo rtrim(rtrim(number_format($occupancy, 1), '0'), '.'); ?><small>%</small></span>
                    <span class="ck-meter"><span style="width:<?php echo min(100, $occupancy); ?>%"></span></span>
                    <span class="ck-kpi__sub"><?php echo $occupiedRooms; ?> of <?php echo $sellableRooms; ?> sellable rooms occupied now</span>
                </a>
                <?php endif; ?>
                <a class="ck-kpi js-dashboard-insight" data-insight-card="checkins_today" data-insight-label="Today's check-ins" href="bookings.php?filter=checkin_today">
                    <span class="ck-kpi__icon"><i class="fas fa-plane-arrival"></i></span>
                    <span class="ck-kpi__label">Arrivals<?php echo $ckHelp('Arrivals', 'Arrived = arrival date today and checked in, including guests who already checked out today. Still to arrive = confirmed or pending, not yet checked in. The figure is arrived out of everyone due today.'); ?></span>
                    <span class="ck-kpi__value"><?php echo $dayProgress['arrived']; ?><small>/<?php echo $arrivalsTotal; ?></small></span>
                    <span class="ck-meter ck-meter--info"><span style="width:<?php echo $arrivalsTotal ? round($dayProgress['arrived'] / $arrivalsTotal * 100) : 0; ?>%"></span></span>
                    <span class="ck-kpi__sub"><?php echo (int)$today_checkins > 0 ? (int)$today_checkins . ' still to arrive' : ($arrivalsTotal ? 'Everyone has arrived' : 'No arrivals today'); ?></span>
                </a>
                <a class="ck-kpi js-dashboard-insight" data-insight-card="checkouts_today" data-insight-label="Today's check-outs" href="bookings.php?filter=checkout_today">
                    <span class="ck-kpi__icon"><i class="fas fa-plane-departure"></i></span>
                    <span class="ck-kpi__label">Departures<?php echo $ckHelp('Departures', 'Checked out today, out of everyone due out today. The total also includes guests still checked in after their check-out date (overdue), counted in "still to check out".'); ?></span>
                    <span class="ck-kpi__value"><?php echo $dayProgress['departed']; ?><small>/<?php echo $departuresTotal; ?></small></span>
                    <span class="ck-meter ck-meter--gold"><span style="width:<?php echo $departuresTotal ? round($dayProgress['departed'] / $departuresTotal * 100) : 0; ?>%"></span></span>
                    <span class="ck-kpi__sub"><?php echo $departuresStillToGo > 0 ? $departuresStillToGo . ' still to check out' . ($overdueDepartures ? ' (' . $overdueDepartures . ' overdue)' : '') : ($departuresTotal ? 'All checked out' : 'No departures today'); ?></span>
                </a>
                <a class="ck-kpi js-dashboard-insight" data-insight-card="inhouse_guests" data-insight-label="In-house guests" href="bookings.php?status=checked-in">
                    <span class="ck-kpi__icon"><i class="fas fa-people-roof"></i></span>
                    <span class="ck-kpi__label">In house<?php echo $ckHelp('In house', 'Bookings with the status Checked in right now, whatever their check-out date. It counts bookings, not people or rooms.'); ?></span>
                    <span class="ck-kpi__value"><?php echo (int)$current_guests; ?></span>
                    <span class="ck-kpi__sub">Bookings checked in now</span>
                </a>
            <?php elseif ($mod_pos): ?>
                <a class="ck-kpi ck-kpi--dark" href="pos.php" target="_blank" rel="noopener">
                    <span class="ck-kpi__icon"><i class="fas fa-receipt"></i></span>
                    <span class="ck-kpi__label">Orders today<?php echo $ckHelp('Orders today', 'Till orders paid or completed today. Room-service orders charged to a guest bill are left out: they are paid with the booking.'); ?></span>
                    <span class="ck-kpi__value"><?php echo (int)$ops['orders_today']; ?></span>
                    <span class="ck-kpi__sub">Settled through the till</span>
                </a>
                <?php if ($pos_sales): ?>
                <?php $ckRepTag = $can('reports.php') ? 'a' : 'div'; // no Reports access = plain figure, no link ?>
                <<?php echo $ckRepTag; ?> class="ck-kpi<?php echo $ckRepTag === 'a' ? ' js-dashboard-insight' : ''; ?>"<?php if ($ckRepTag === 'a'): ?> data-insight-card="restaurant_revenue_today" data-insight-label="<?php echo isRestaurantEnabled() ? 'Restaurant revenue today' : 'POS revenue today'; ?>" href="reports.php?tab=fnb&range=today"<?php endif; ?>>
                    <span class="ck-kpi__icon"><i class="fas fa-cash-register"></i></span>
                    <span class="ck-kpi__label"><?php echo isRestaurantEnabled() ? 'Restaurant sales' : 'POS sales'; ?><?php echo $ckHelp(isRestaurantEnabled() ? 'Restaurant sales' : 'POS sales', 'Total of till orders paid or completed today. Room-service orders charged to a guest bill are left out: they are paid with the booking.'); ?></span>
                    <span class="ck-kpi__value ck-kpi__value--money"><?php echo $money($ops['restaurant_rev_today']); ?></span>
                    <span class="ck-kpi__sub">Gross settled today</span>
                </<?php echo $ckRepTag; ?>>
                <?php endif; ?>
                <?php if ($dash_open_tabs): // the Orders & Tabs list it opens (stock_orders), same rule as its popup ?>
                <a class="ck-kpi<?php echo $ops['open_tabs'] > 0 ? ' ck-kpi--warn' : ''; ?> js-dashboard-insight" data-insight-card="open_tabs" data-insight-label="<?php echo isRestaurantEnabled() ? 'Open tabs' : 'Pending orders'; ?>" href="stock-orders.php?status=placed">
                    <span class="ck-kpi__icon"><i class="fas fa-hourglass-half"></i></span>
                    <span class="ck-kpi__label"><?php echo isRestaurantEnabled() ? 'Open tabs' : 'Pending orders'; ?><?php echo $ckHelp(isRestaurantEnabled() ? 'Open tabs' : 'Pending orders', 'Till orders placed and not yet paid, with their total value. Counts every open order, not only today\'s.'); ?></span>
                    <span class="ck-kpi__value"><?php echo (int)$ops['open_tabs']; ?></span>
                    <span class="ck-kpi__sub"><?php echo $money($ops['open_tabs_value']); ?> unpaid</span>
                </a>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($mod_gym && !$mod_bookings): ?>
                <a class="ck-kpi<?php echo $mod_pos ? '' : ' ck-kpi--dark'; ?>" href="gym-members.php?filter=active">
                    <span class="ck-kpi__icon"><i class="fas fa-id-card"></i></span>
                    <span class="ck-kpi__label">Active members<?php echo $ckHelp('Active members', 'Gym members whose membership is active right now (a lapsed member counts as expired). Renewing = memberships ending within 30 days. Same rules as the Gym Members tabs.'); ?></span>
                    <span class="ck-kpi__value"><?php echo (int)$gymDash['active_members']; ?></span>
                    <span class="ck-kpi__sub"><?php echo (int)$gymDash['expiring_members']; ?> renewing in 30 days</span>
                </a>
            <?php endif; ?>
            <?php if ($mod_gym && $mod_bookings): ?>
                <a class="ck-kpi" href="gym-members.php?filter=active">
                    <span class="ck-kpi__icon"><i class="fas fa-dumbbell"></i></span>
                    <span class="ck-kpi__label">Gym members<?php echo $ckHelp('Gym members', 'Gym members whose membership is active right now (a lapsed member counts as expired). Renewing = memberships ending within 30 days. Same rules as the Gym Members tabs.'); ?></span>
                    <span class="ck-kpi__value"><?php echo (int)$gymDash['active_members']; ?></span>
                    <span class="ck-kpi__sub"><?php echo (int)$gymDash['expiring_members']; ?> renewing in 30 days</span>
                </a>
            <?php endif; ?>
            <?php if ($show_takings): ?>
                <a class="ck-kpi js-dashboard-insight" data-insight-card="total_revenue_today" data-insight-label="Total revenue today" href="payments.php?start_date=<?php echo $today; ?>&end_date=<?php echo $today; ?>">
                    <span class="ck-kpi__icon"><i class="fas fa-coins"></i></span>
                    <span class="ck-kpi__label">Takings today<?php echo $ckHelp('Takings today', 'Money collected today (payments paid or completed) less refunds paid out today, plus till sales where the till is in use. The small bars are the last 7 days; the last one is today.'); ?></span>
                    <span class="ck-kpi__value ck-kpi__value--money"><?php echo !empty($finance['failed']) ? 'Unavailable' : $money($finance['revenue_today']); ?></span>
                    <span class="ck-spark" aria-hidden="true">
                        <?php foreach ($revenueTrend as $d => $v): ?><span style="height:<?php echo max(6, round($v / $trendMax * 100)); ?>%"<?php echo $d === $today ? ' class="is-today"' : ''; ?>></span><?php endforeach; ?>
                    </span>
                    <span class="ck-kpi__sub"><?php echo (int)$finance['payments_today']; ?> payment(s)<?php echo $mod_pos ? ' + till' : ''; ?></span>
                </a>
            <?php endif; ?>
            <?php if ($show_owed): ?>
                <?php if ($mod_receivables): ?>
                <a class="ck-kpi<?php echo $finance['outstanding'] > BALANCE_TOLERANCE ? ' ck-kpi--alert' : ''; ?> js-dashboard-insight" data-insight-card="outstanding_balances" data-insight-label="Outstanding balances" href="payments.php?balance=outstanding">
                    <span class="ck-kpi__icon"><i class="fas fa-file-invoice-dollar"></i></span>
                    <span class="ck-kpi__label">Owed to us<?php echo $ckHelp('Owed to us', 'Unpaid balances on accounts as they stand now (not only today): rooms, confirmed conference, event and gym accounts, and open unpaid tabs. Shows Unavailable if any source cannot be read.'); ?></span>
                    <span class="ck-kpi__value ck-kpi__value--money"><?php echo (!empty($finance['failed']) || !empty($finance['outstanding_failed'])) ? 'Unavailable' : $money($finance['outstanding']); ?></span>
                    <span class="ck-kpi__sub"><?php echo (int)$finance['outstanding_count']; ?> <?php echo $mod_bookings ? 'item(s)' : 'account(s)'; ?> with a balance (incl. open tabs)</span>
                </a>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <?php if (!($mod_bookings || $mod_pos || $mod_stock || $mod_orders || $mod_conference || $mod_gym || $mod_finance || $show_takings || $show_owed || $mod_website_cms || $mod_housekeeping || $mod_roomboard)): ?>
        <section class="ck-panel"><div class="ck-empty"><i class="fas fa-circle-info"></i><p>Your account has no dashboard widgets. Use the menu on the left to open the pages you have access to.</p></div></section>
        <?php endif; ?>

        <!-- ============ BENTO ============ -->
        <div class="ck-bento">

            <?php
            $todayTabs = [];
            if ($mod_bookings) {
                // Count = still to arrive (confirmed/pending due today), the same as Bookings "Today's Check-ins";
                // guests who already arrived stay in the list with their status but are not counted.
                $todayTabs['arrivals'] = ['Arrivals', rh_fd_count_still_to_arrive($checkin_bookings, $today)];
                $todayTabs['departures'] = ['Departures', count($departureList)];
            }
            if ($mod_conference) { $todayTabs['events'] = ['Events', count($today_conference_events)]; }
            if ($mod_roomsvc) { $todayTabs['roomservice'] = ['Room service', max($roomServiceOpenCount, count($roomServiceQueue))]; }

            // Period switcher (owner 2026-11-25): Today -> Tomorrow -> Next 7 days -> Next 30 days, round and round.
            // The later periods start tomorrow (Next 7 days = the same days as the Week ahead panel).
            $mvDay = static function (string $d): string { return date('D j M', strtotime($d)); };
            $mvSpan = static function (string $a, string $b): string { return date('j M', strtotime($a)) . ' – ' . date('j M', strtotime($b)); };
            $mvPeriods = [
                ['key' => 'today', 'name' => 'Today', 'title' => "Today's movements", 'dates' => $mvDay($today), 'from' => $today, 'to' => $today, 'phrase' => 'today'],
                ['key' => 'tomorrow', 'name' => 'Tomorrow', 'title' => "Tomorrow's movements", 'dates' => $mvDay($mvAheadFrom), 'from' => $mvAheadFrom, 'to' => $mvAheadFrom, 'phrase' => 'tomorrow'],
                ['key' => 'week', 'name' => 'Next 7 days', 'title' => 'Movements: next 7 days', 'dates' => $mvSpan($mvAheadFrom, $mvWeekTo), 'from' => $mvAheadFrom, 'to' => $mvWeekTo, 'phrase' => 'in the next 7 days'],
                ['key' => 'month', 'name' => 'Next 30 days', 'title' => 'Movements: next 30 days', 'dates' => $mvSpan($mvAheadFrom, $mvAheadTo), 'from' => $mvAheadFrom, 'to' => $mvAheadTo, 'phrase' => 'in the next 30 days'],
            ];
            // The dates a row covers: arrivals their arrival day, departures their departure day, events every day
            // of the event from tomorrow on (today's part is in Today's own list, so no row shows twice).
            $mvRowSpan = static function (array $r, string $kind) use ($mvAheadFrom): array {
                if ($kind === 'arrivals') { return [(string)$r['check_in_date'], (string)$r['check_in_date']]; }
                if ($kind === 'departures') { return [(string)$r['check_out_date'], (string)$r['check_out_date']]; }
                $from = max((string)$r['event_date'], $mvAheadFrom);
                $to = (string)($r['end_date'] ?: $r['event_date']);
                return [$from, max($from, $to)];
            };
            $mvAheadRows = ['arrivals' => $mvArrAhead, 'departures' => $mvDepAhead, 'events' => $mvEvtAhead];
            $mvCounts = [];
            foreach ($todayTabs as $key => [$label, $n]) {
                $mvCounts[$key] = ['today' => (int)$n];
                if (!isset($mvAheadRows[$key])) { continue; } // room service: open orders now, Today only
                foreach (array_slice($mvPeriods, 1) as $p) {
                    $c = 0;
                    foreach ($mvAheadRows[$key] as $r) {
                        [$rf, $rt] = $mvRowSpan($r, $key);
                        if ($rf <= $p['to'] && $rt >= $p['from']) { $c++; }
                    }
                    $mvCounts[$key][$p['key']] = $c;
                }
            }
            $mvJson = static function ($v): string {
                return htmlspecialchars(json_encode($v, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
            };
            ?>
            <?php if ($todayTabs): ?>
            <!-- Today: the front-desk worklist, with a period switcher (Today / Tomorrow / Next 7 days / Next 30 days) -->
            <?php // Group booking icon (owner 2026-12-06): every booking row of the movements and upcoming lists, one query.
            if (is_file(__DIR__ . '/includes/group-icon.php')) { require_once __DIR__ . '/includes/group-icon.php'; }
            $dbGrp = (function_exists('rh_group_info_batch') ? rh_group_info_batch($pdo, array_merge(array_column($checkin_bookings ?? [], 'id'), array_column($mvArrAhead ?? [], 'id'),
                array_column($departureList ?? [], 'id'), array_column($mvDepAhead ?? [], 'id'), array_column($upcoming_checkins ?? [], 'id'))) : []); ?>
            <section class="ck-panel ck-span-2 ck-today" data-ck-tabs data-ck-movements="<?php echo $mvJson($mvPeriods); ?>" data-ck-period="today">
                <header class="ck-panel__head">
                    <div>
                        <div class="ck-mv-head">
                            <h2 class="ck-panel__title"><span data-ck-mv-title>Today's movements</span><?php echo $ckHelp('Movements', 'Arrivals, departures, events and room service for the period picked with the arrows. Today: arrivals still to come (the count) with guests already in, everyone due out today plus overdue stays, today\'s events and open room-service orders. Tomorrow, Next 7 days and Next 30 days start tomorrow: confirmed or pending bookings arriving, bookings due to leave (in house or still to arrive), and confirmed or pending events on any day of the period. Room service is live orders, so it shows under Today only.'); ?></h2>
                            <?php if (array_intersect_key($todayTabs, $mvAheadRows)): // room service alone has no later periods ?>
                            <div class="ck-period" role="group" aria-label="Period shown">
                                <button type="button" class="ck-period__btn" data-ck-mv-step="-1" aria-label="Previous period"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>
                                <span class="ck-period__label" aria-live="polite" aria-atomic="true"><strong data-ck-mv-name>Today</strong><small data-ck-mv-dates><?php echo htmlspecialchars($mvDay($today)); ?></small></span>
                                <button type="button" class="ck-period__btn" data-ck-mv-step="1" aria-label="Next period"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>
                            </div>
                            <?php endif; ?>
                        </div>
                        <p class="ck-panel__sub">Act straight from the list — tap a row for the full record.</p>
                    </div>
                    <div class="ck-tabs" role="tablist">
                        <?php $firstTab = true; foreach ($todayTabs as $key => [$label, $n]): ?>
                            <button type="button" class="ck-tab<?php echo $firstTab ? ' is-active' : ''; ?>" role="tab" aria-selected="<?php echo $firstTab ? 'true' : 'false'; ?>" data-ck-tab="<?php echo $key; ?>"<?php echo isset($mvAheadRows[$key]) ? '' : ' data-ck-today-only'; ?>>
                                <?php echo $label; ?> <span class="ck-tab__count" data-ck-counts="<?php echo $mvJson($mvCounts[$key]); ?>"><?php echo (int)$n; ?></span>
                            </button>
                        <?php $firstTab = false; endforeach; ?>
                    </div>
                </header>

                <?php $firstPane = array_key_first($todayTabs); ?>
                <?php if ($mod_bookings): ?>
                <div class="ck-pane" role="tabpanel" data-ck-pane="arrivals"<?php echo $firstPane === 'arrivals' ? '' : ' hidden'; ?>>
                    <div class="ck-mv-block" data-ck-block="today">
                    <?php if ($checkin_bookings): ?>
                    <ul class="ck-rows">
                        <?php foreach ($checkin_bookings as $booking):
                            // The one check-in rule (validateCheckIn): confirmed, arrival date reached, and a payment
                            // recorded (partial is enough), nothing owed, or the pay-later arrangement switched on.
                            $ci_rule = validateCheckIn($booking);
                            $can_checkin = !empty($ci_rule['allowed']);
                            $ci_block_msg = $can_checkin ? '' : getBookingActionErrorMessage('check_in', (string)$ci_rule['reason']);
                            $ci_arrangement = !empty($booking['checkin_without_payment']);
                            $guestJs = htmlspecialchars(addslashes($booking['guest_name']), ENT_QUOTES, 'UTF-8'); ?>
                        <li class="ck-row" id="checkin-row-<?php echo (int)$booking['id']; ?>">
                            <span class="ck-avatar"><?php echo htmlspecialchars($initials((string)$booking['guest_name'])); ?></span>
                            <a class="ck-row__main" href="booking-details.php?id=<?php echo (int)$booking['id']; ?>">
                                <strong><?php echo htmlspecialchars($booking['guest_name']); ?></strong><?php if (trim((string)($booking['room_guest_name'] ?? '')) !== ''): ?><small class="room-guest-line">Room guest: <?php echo htmlspecialchars((string)$booking['room_guest_name']); ?></small><?php endif; ?>
                                <span><?php echo htmlspecialchars($booking['booking_reference']); ?><?php echo (function_exists('rh_group_icon_for') ? rh_group_icon_for($dbGrp ?? [], $booking['id'] ?? 0) : ''); ?> · <?php echo htmlspecialchars((string)($booking['room_name'] ?? '—')); ?> · <?php echo htmlspecialchars($stayText($booking)); ?></span>
                                <?php echo $flagChips($booking); ?>
                            </a>
                            <span class="ck-chip<?php echo $roomLabel($booking) === 'Unassigned' ? ' ck-chip--muted' : ''; ?>"><i class="fas fa-door-open"></i> <?php echo htmlspecialchars($roomLabel($booking)); ?></span>
                            <span class="ck-row__meta">
                                <span class="badge badge-<?php echo htmlspecialchars($booking['status']); ?>" id="status-<?php echo (int)$booking['id']; ?>"><?php echo ucfirst(htmlspecialchars($booking['status'])); ?></span>
                                <?php if ((float)$booking['amount_due'] > BALANCE_TOLERANCE): ?>
                                    <small class="ck-due">Due <?php echo $money($booking['amount_due']); ?></small>
                                <?php else: ?>
                                    <small class="ck-paid"><i class="fas fa-check"></i> Paid</small>
                                <?php endif; ?>
                                <?php if ($ci_arrangement): ?>
                                    <span class="ck-chip ck-chip--muted" title="<?php echo htmlspecialchars('May check in before paying' . (trim((string)($booking['checkin_arrangement_note'] ?? '')) !== '' ? ': ' . trim((string)$booking['checkin_arrangement_note']) : '') . '. The balance stays owed.', ENT_QUOTES, 'UTF-8'); ?>">Pay-later arrangement</span>
                                <?php endif; ?>
                            </span>
                            <span class="ck-row__act">
                                <?php if (in_array($booking['status'], ['checked-in', 'checked-out'], true) || !$dash_perm('checkin_guest')): ?>
                                <a class="ck-btn ck-btn--sm" href="booking-details.php?id=<?php echo (int)$booking['id']; ?>"><i class="fas fa-eye"></i> View</a>
                                <?php else: ?>
                                <button type="button" id="checkin-btn-<?php echo (int)$booking['id']; ?>"
                                    class="ck-btn ck-btn--sm <?php echo $can_checkin ? 'ck-btn--primary' : ''; ?>"
                                    <?php echo $can_checkin ? '' : 'aria-disabled="true"'; ?>
                                    <?php echo $can_checkin ? '' : 'title="' . htmlspecialchars($ci_block_msg, ENT_QUOTES, 'UTF-8') . '"'; ?>
                                    onclick="<?php echo $can_checkin ? "processCheckIn(" . (int)$booking['id'] . ", '" . $guestJs . "')" : htmlspecialchars('Alert.show(' . json_encode($ci_block_msg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ", 'error')", ENT_QUOTES, 'UTF-8'); ?>">
                                    <i class="fas fa-right-to-bracket"></i> Check in
                                </button>
                                <?php endif; ?>
                            </span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php else: ?>
                        <div class="ck-empty"><i class="fas fa-mug-saucer"></i><p><?php echo $dayProgress['arrived'] ? 'All ' . $dayProgress['arrived'] . ' of today\'s arrivals have arrived.' : 'No arrivals scheduled for today.'; ?></p></div>
                    <?php endif; ?>
                    </div>
                    <div class="ck-mv-block" data-ck-block="ahead" data-ck-empty="No arrivals" hidden>
                        <?php if ($mvArrAhead): ?>
                        <ul class="ck-rows">
                            <?php foreach ($mvArrAhead as $booking): [$rf, $rt] = $mvRowSpan($booking, 'arrivals'); $inTs = strtotime($rf); ?>
                            <li class="ck-row" data-ck-from="<?php echo htmlspecialchars($rf); ?>" data-ck-to="<?php echo htmlspecialchars($rt); ?>" data-filter-hidden="1" hidden>
                                <span class="ck-date" title="Arrives <?php echo htmlspecialchars(date('D j M', $inTs)); ?>"><b><?php echo date('j', $inTs); ?></b><?php echo date('M', $inTs); ?></span>
                                <a class="ck-row__main" href="booking-details.php?id=<?php echo (int)$booking['id']; ?>">
                                    <strong><?php echo htmlspecialchars($booking['guest_name']); ?></strong><?php if (trim((string)($booking['room_guest_name'] ?? '')) !== ''): ?><small class="room-guest-line">Room guest: <?php echo htmlspecialchars((string)$booking['room_guest_name']); ?></small><?php endif; ?>
                                    <span><?php echo htmlspecialchars($booking['booking_reference']); ?><?php echo (function_exists('rh_group_icon_for') ? rh_group_icon_for($dbGrp ?? [], $booking['id'] ?? 0) : ''); ?> · <?php echo htmlspecialchars((string)($booking['room_name'] ?? '—')); ?> · <?php echo htmlspecialchars($stayText($booking)); ?></span>
                                    <?php echo $flagChips($booking); ?>
                                </a>
                                <span class="ck-chip<?php echo $roomLabel($booking) === 'Unassigned' ? ' ck-chip--muted' : ''; ?>"><i class="fas fa-door-open"></i> <?php echo htmlspecialchars($roomLabel($booking)); ?></span>
                                <span class="ck-row__meta">
                                    <span class="badge badge-<?php echo htmlspecialchars($booking['status']); ?>"><?php echo ucfirst(htmlspecialchars($booking['status'])); ?></span>
                                    <?php if ((float)$booking['amount_due'] > BALANCE_TOLERANCE): ?>
                                        <small class="ck-due">Due <?php echo $money($booking['amount_due']); ?></small>
                                    <?php else: ?>
                                        <small class="ck-paid"><i class="fas fa-check"></i> Paid</small>
                                    <?php endif; ?>
                                </span>
                                <span class="ck-row__act"><a class="ck-btn ck-btn--sm" href="booking-details.php?id=<?php echo (int)$booking['id']; ?>"><i class="fas fa-eye"></i> View</a></span>
                            </li>
                            <?php endforeach; ?>
                            <?php /* Inside the list (not counted by the pager), so the pager keeps its place on an empty period. */ ?>
                            <li class="ck-empty" data-ck-ahead-empty data-admin-auto-pagination-ignore="1" hidden><i class="fas fa-mug-saucer"></i><p>No arrivals tomorrow.</p></li>
                        </ul>
                        <?php if ($mvMore['arrivals']): ?><p class="ck-panel__sub">Showing the first <?php echo (int)$mvAheadCap; ?> arrivals. <a href="bookings.php">See all in Bookings</a></p><?php endif; ?>
                        <?php else: ?>
                        <div class="ck-empty" data-ck-ahead-empty><i class="fas fa-mug-saucer"></i><p>No arrivals tomorrow.</p></div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="ck-pane" role="tabpanel" data-ck-pane="departures" hidden>
                    <div class="ck-mv-block" data-ck-block="today">
                    <?php if ($departureList): ?>
                    <ul class="ck-rows">
                        <?php foreach ($departureList as $d): $dState = $d['departure_state']; $owes = rh_fd_departure_owes($d); $hasBalance = rh_fd_departure_has_balance($d); ?>
                        <li class="ck-row">
                            <span class="ck-avatar ck-avatar--gold"><?php echo htmlspecialchars($initials((string)$d['guest_name'])); ?></span>
                            <a class="ck-row__main" href="booking-details.php?id=<?php echo (int)$d['id']; ?>">
                                <strong><?php echo htmlspecialchars($d['guest_name']); ?></strong><?php if (trim((string)($d['room_guest_name'] ?? '')) !== ''): ?><small class="room-guest-line">Room guest: <?php echo htmlspecialchars((string)$d['room_guest_name']); ?></small><?php endif; ?>
                                <span><?php echo htmlspecialchars($d['booking_reference']); ?><?php echo (function_exists('rh_group_icon_for') ? rh_group_icon_for($dbGrp ?? [], $d['id'] ?? 0) : ''); ?> · <?php echo htmlspecialchars((string)($d['room_name'] ?? '—')); ?> · <?php echo htmlspecialchars($stayText($d)); ?></span>
                            </a>
                            <span class="ck-chip"><i class="fas fa-door-open"></i> <?php echo htmlspecialchars($roomLabel($d)); ?></span>
                            <span class="ck-row__meta">
                                <?php if ($dState === 'departed'): ?>
                                    <span class="badge badge-checked-out">Checked out</span>
                                <?php elseif ($dState === 'overdue'): ?>
                                    <span class="ck-due ck-due--strong">Overdue · was due <?php echo date('j M', strtotime($d['check_out_date'])); ?></span>
                                <?php endif; ?>
                                <?php if ($owes): /* the rows counted by "Departures with a balance" */ ?>
                                    <span class="ck-due ck-due--strong">Owes <?php echo $money($d['amount_due']); ?></span>
                                <?php elseif ($hasBalance): /* overdue and owing: counted by "Overdue departures" */ ?>
                                    <small class="ck-due">Balance <?php echo $money($d['amount_due']); ?></small>
                                <?php elseif ($dState !== 'departed'): ?>
                                    <small class="ck-paid"><i class="fas fa-check"></i> Settled</small>
                                <?php endif; ?>
                            </span>
                            <span class="ck-row__act">
                                <?php if ($dState === 'departed' || !$dash_perm('checkout_guest')): ?>
                                <a class="ck-btn ck-btn--sm" href="booking-details.php?id=<?php echo (int)$d['id']; ?>"><i class="fas fa-eye"></i> View</a>
                                <?php else: /* overdue: straight into the checkout settlement (when did the guest leave?) on Bookings */ ?>
                                <a class="ck-btn ck-btn--sm <?php echo $hasBalance ? '' : 'ck-btn--primary'; ?>" href="<?php echo $dState === 'overdue' ? 'bookings.php?action=checkout&amp;booking_id=' . (int)$d['id'] : 'booking-details.php?id=' . (int)$d['id']; ?>">
                                    <i class="fas <?php echo $hasBalance ? 'fa-hand-holding-dollar' : 'fa-right-from-bracket'; ?>"></i> <?php echo $hasBalance ? 'Settle &amp; check out' : 'Check out'; ?>
                                </a>
                                <?php endif; ?>
                            </span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php else: ?>
                        <div class="ck-empty"><i class="fas fa-suitcase-rolling"></i><p><?php echo $dayProgress['departed'] ? 'All ' . $dayProgress['departed'] . ' departures are checked out.' : 'No departures due today.'; ?></p></div>
                    <?php endif; ?>
                    </div>
                    <div class="ck-mv-block" data-ck-block="ahead" data-ck-empty="No departures" hidden>
                        <?php if ($mvDepAhead): ?>
                        <ul class="ck-rows">
                            <?php foreach ($mvDepAhead as $d): [$rf, $rt] = $mvRowSpan($d, 'departures'); $outTs = strtotime($rf); ?>
                            <li class="ck-row" data-ck-from="<?php echo htmlspecialchars($rf); ?>" data-ck-to="<?php echo htmlspecialchars($rt); ?>" data-filter-hidden="1" hidden>
                                <span class="ck-date" title="Leaves <?php echo htmlspecialchars(date('D j M', $outTs)); ?>"><b><?php echo date('j', $outTs); ?></b><?php echo date('M', $outTs); ?></span>
                                <a class="ck-row__main" href="booking-details.php?id=<?php echo (int)$d['id']; ?>">
                                    <strong><?php echo htmlspecialchars($d['guest_name']); ?></strong><?php if (trim((string)($d['room_guest_name'] ?? '')) !== ''): ?><small class="room-guest-line">Room guest: <?php echo htmlspecialchars((string)$d['room_guest_name']); ?></small><?php endif; ?>
                                    <span><?php echo htmlspecialchars($d['booking_reference']); ?><?php echo (function_exists('rh_group_icon_for') ? rh_group_icon_for($dbGrp ?? [], $d['id'] ?? 0) : ''); ?> · <?php echo htmlspecialchars((string)($d['room_name'] ?? '—')); ?> · <?php echo htmlspecialchars($stayText($d)); ?></span>
                                </a>
                                <span class="ck-chip<?php echo $roomLabel($d) === 'Unassigned' ? ' ck-chip--muted' : ''; ?>"><i class="fas fa-door-open"></i> <?php echo htmlspecialchars($roomLabel($d)); ?></span>
                                <span class="ck-row__meta">
                                    <span class="badge badge-<?php echo htmlspecialchars($d['status']); ?>"><?php echo $d['status'] === 'checked-in' ? 'In house' : ucfirst(htmlspecialchars($d['status'])); ?></span>
                                    <?php if ((float)$d['amount_due'] > BALANCE_TOLERANCE): ?>
                                        <small class="ck-due">Balance <?php echo $money($d['amount_due']); ?></small>
                                    <?php else: ?>
                                        <small class="ck-paid"><i class="fas fa-check"></i> Settled</small>
                                    <?php endif; ?>
                                </span>
                                <span class="ck-row__act"><a class="ck-btn ck-btn--sm" href="booking-details.php?id=<?php echo (int)$d['id']; ?>"><i class="fas fa-eye"></i> View</a></span>
                            </li>
                            <?php endforeach; ?>
                            <li class="ck-empty" data-ck-ahead-empty data-admin-auto-pagination-ignore="1" hidden><i class="fas fa-suitcase-rolling"></i><p>No departures tomorrow.</p></li>
                        </ul>
                        <?php if ($mvMore['departures']): ?><p class="ck-panel__sub">Showing the first <?php echo (int)$mvAheadCap; ?> departures. <a href="bookings.php">See all in Bookings</a></p><?php endif; ?>
                        <?php else: ?>
                        <div class="ck-empty" data-ck-ahead-empty><i class="fas fa-suitcase-rolling"></i><p>No departures tomorrow.</p></div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($mod_conference): ?>
                <div class="ck-pane" role="tabpanel" data-ck-pane="events"<?php echo $firstPane === 'events' ? '' : ' hidden'; ?>>
                    <div class="ck-mv-block" data-ck-block="today">
                    <?php if ($today_conference_events): ?>
                    <ol class="ck-timeline">
                        <?php foreach ($today_conference_events as $conf): ?>
                        <li class="ck-timeline__item">
                            <span class="ck-timeline__time"><?php echo date('H:i', strtotime($conf['start_time'])); ?></span>
                            <a class="ck-timeline__card" href="conference-management.php">
                                <strong><?php echo htmlspecialchars($conf['company_name']); ?></strong>
                                <span><?php echo date('H:i', strtotime($conf['start_time'])); ?>–<?php echo date('H:i', strtotime($conf['end_time'])); ?> · <?php echo htmlspecialchars($conf['room_name'] ?? 'Room TBC'); ?> · <?php echo (int)$conf['number_of_attendees']; ?> guests · <?php echo htmlspecialchars($conf['contact_person']); ?></span>
                                <span class="badge badge-<?php echo htmlspecialchars($conf['status']); ?>"><?php echo ucfirst(htmlspecialchars($conf['status'])); ?></span>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ol>
                    <?php else: ?>
                        <div class="ck-empty"><i class="fas fa-calendar-xmark"></i><p>No conference events today.</p></div>
                    <?php endif; ?>
                    </div>
                    <div class="ck-mv-block" data-ck-block="ahead" data-ck-empty="No conference events" hidden>
                        <?php if ($mvEvtAhead): ?>
                        <ul class="ck-rows">
                            <?php foreach ($mvEvtAhead as $conf): [$rf, $rt] = $mvRowSpan($conf, 'events'); $evTs = strtotime((string)$conf['event_date']); $evEnd = (string)($conf['end_date'] ?: ''); ?>
                            <li class="ck-row" data-ck-from="<?php echo htmlspecialchars($rf); ?>" data-ck-to="<?php echo htmlspecialchars($rt); ?>" data-filter-hidden="1" hidden>
                                <span class="ck-date ck-date--event" title="Starts <?php echo htmlspecialchars(date('D j M', $evTs)); ?>"><b><?php echo date('j', $evTs); ?></b><?php echo date('M', $evTs); ?></span>
                                <a class="ck-row__main" href="conference-management.php">
                                    <strong><?php echo htmlspecialchars((string)$conf['company_name']); ?></strong>
                                    <span><?php echo htmlspecialchars(date('D j M', $evTs) . ($evEnd !== '' && $evEnd !== (string)$conf['event_date'] ? ' – ' . date('D j M', strtotime($evEnd)) : '')); ?> · <?php echo date('H:i', strtotime((string)$conf['start_time'])); ?>–<?php echo date('H:i', strtotime((string)$conf['end_time'])); ?> · <?php echo (int)$conf['number_of_attendees']; ?> guests · <?php echo htmlspecialchars((string)$conf['contact_person']); ?></span>
                                </a>
                                <span class="ck-chip ck-chip--event"><i class="fas fa-users"></i> <?php echo htmlspecialchars((string)($conf['room_name'] ?? 'Room TBC')); ?></span>
                                <span class="ck-row__meta"><span class="badge badge-<?php echo htmlspecialchars((string)$conf['status']); ?>"><?php echo ucfirst(htmlspecialchars((string)$conf['status'])); ?></span></span>
                                <span class="ck-row__act"><a class="ck-btn ck-btn--sm" href="conference-management.php"><i class="fas fa-eye"></i> View</a></span>
                            </li>
                            <?php endforeach; ?>
                            <li class="ck-empty" data-ck-ahead-empty data-admin-auto-pagination-ignore="1" hidden><i class="fas fa-calendar-xmark"></i><p>No conference events tomorrow.</p></li>
                        </ul>
                        <?php if ($mvMore['events']): ?><p class="ck-panel__sub">Showing the first <?php echo (int)$mvAheadCap; ?> events. <a href="conference-management.php">See all events</a></p><?php endif; ?>
                        <?php else: ?>
                        <div class="ck-empty" data-ck-ahead-empty><i class="fas fa-calendar-xmark"></i><p>No conference events tomorrow.</p></div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($mod_roomsvc): ?>
                <div class="ck-pane" role="tabpanel" data-ck-pane="roomservice" hidden>
                    <?php if ($roomServiceQueue): ?>
                    <ul class="ck-rows">
                        <?php foreach ($roomServiceQueue as $rs): $age = (int)$rs['age_min']; $ageTone = $age >= 30 ? 'red' : ($age >= 15 ? 'amber' : 'green'); ?>
                        <li class="ck-row">
                            <span class="ck-avatar ck-avatar--soft"><i class="fas fa-bell-concierge"></i></span>
                            <a class="ck-row__main" href="stock-orders.php?id=<?php echo (int)$rs['id']; ?>">
                                <strong>Room <?php echo htmlspecialchars($rs['room_number'] ?? '—'); ?> · <?php echo htmlspecialchars($rs['customer_name'] ?? 'Guest'); ?></strong>
                                <span><?php echo htmlspecialchars($rs['reference']); ?> · <?php echo (int)$rs['item_count']; ?> item(s) · <?php echo $money($rs['total_amount']); ?></span>
                            </a>
                            <span class="ck-pill ck-pill--<?php echo $ageTone; ?>"><i class="far fa-clock"></i> <?php echo rh_format_age($age); ?></span>
                            <span class="ck-row__meta"><span class="badge badge-<?php echo htmlspecialchars($rs['status']); ?>"><?php echo ucfirst(htmlspecialchars($rs['status'])); ?></span></span>
                            <span class="ck-row__act">
                                <?php if ($dash_perm('pos_take_payment') && $can('pos.php')): ?>
                                <a href="pos.php?settle=<?php echo (int)$rs['id']; ?>" target="_blank" rel="noopener" class="ck-btn ck-btn--sm ck-btn--primary"><i class="fas fa-credit-card"></i> Take payment</a>
                                <?php elseif ($can('stock-orders.php')): ?>
                                <a href="stock-orders.php?id=<?php echo (int)$rs['id']; ?>" class="ck-btn ck-btn--sm"><i class="fas fa-eye"></i> View</a>
                                <?php endif; ?>
                            </span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($roomServiceOpenCount > count($roomServiceQueue)): ?>
                        <p class="ck-panel__sub">Showing the oldest <?php echo count($roomServiceQueue); ?> of <?php echo (int)$roomServiceOpenCount; ?> open orders.<?php if ($can('stock-orders.php')): ?> <a href="<?php echo htmlspecialchars(rh_fd_room_service_open_href()); ?>">See all</a><?php endif; ?></p>
                    <?php endif; ?>
                    <?php else: ?>
                        <div class="ck-empty"><i class="fas fa-bell-concierge"></i><p>No room-service orders in flight.</p></div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </section>
            <?php endif; ?>

            <?php if ($attn || $handoverNote): // the handover note is not an attention item: never in $attnTotal (badge, hero) ?>
            <!-- Needs attention -->
            <section class="ck-panel ck-attn<?php echo $todayTabs ? ' ck-rows-2' : ''; ?>">
                <header class="ck-panel__head">
                    <div>
                        <h2 class="ck-panel__title">Needs attention <?php if ($attnTotal): ?><span class="ck-badge"><?php echo (int)$attnTotal; ?></span><?php endif; ?><?php echo $ckHelp('Needs attention', 'Work waiting for someone right now, from the pages you can open (bookings, till, rooms, stock, guest enquiries). The number is all open items added together; the most urgent are listed first.'); ?></h2>
                        <p class="ck-panel__sub">Most urgent first.</p>
                        <?php
                        // Optional note (includes/ai/ai-attention-note.php): only while the Assistant is usable for this
                        // person and 2+ items are open; otherwise prints nothing. The panel never depends on it.
                        if ($attnOpen && is_file(__DIR__ . '/../includes/ai/ai-attention-note.php')) {
                            try {
                                require_once __DIR__ . '/../includes/ai/ai-attention-note.php';
                                rh_ai_an_mount($attnOpen, $dash_uid);
                            } catch (Throwable $e) {
                                error_log('dashboard attention note: ' . $e->getMessage());
                            }
                        }
                        ?>
                    </div>
                    <div class="ck-panel__tools">
                        <?php if ($dash_guest_queue_on): // at least one row the user may see ?>
                            <button type="button" class="ck-icon-btn js-dashboard-insight" data-insight-card="guest_services_queue" data-insight-label="Guest services queue" title="Guest services overview"><i class="fas fa-headset"></i></button>
                        <?php endif; ?>
                        <?php if ($dash_ops_queue_on): ?>
                            <button type="button" class="ck-icon-btn js-dashboard-insight" data-insight-card="operations_facilities" data-insight-label="Operations &amp; facilities" title="Operations overview"><i class="fas fa-screwdriver-wrench"></i></button>
                        <?php endif; ?>
                    </div>
                </header>
                <?php if ($attnOpen || $handoverNote): ?>
                <ul class="ck-attn__list" id="ckAttnList">
                    <?php if ($handoverNote): ?>
                    <li data-handover-item>
                        <div class="ck-attn__item ck-attn__item--amber ck-attn__item--note">
                            <span class="ck-attn__icon"><i class="fas fa-clipboard"></i></span>
                            <span class="ck-attn__text">
                                <strong>Handover note</strong>
                                <span class="ck-attn__note" data-handover-body><?php echo nl2br(htmlspecialchars($handoverNote['body'])); ?></span>
                                <small data-handover-from><?php echo htmlspecialchars($handoverFrom); ?></small>
                            </span>
                            <button type="button" class="ck-btn ck-btn--sm" data-handover-read="<?php echo (int)$handoverNote['id']; ?>">Mark read</button>
                        </div>
                    </li>
                    <?php endif; ?>
                    <?php foreach ($attnOpen as $i => $a): ?>
                    <?php $attnTag = $a['href'] !== '' ? 'a' : 'div'; // no href = plain text (user cannot open that page) ?>
                    <li>
                        <<?php echo $attnTag; ?> class="ck-attn__item ck-attn__item--<?php echo $a['tone']; ?><?php echo $i === 0 ? ' is-top' : ''; ?><?php echo $a['insight'] ? ' js-dashboard-insight' : ''; ?>"
                           <?php if ($attnTag === 'a'): ?>href="<?php echo htmlspecialchars($a['href']); ?>"<?php endif; ?>
                           <?php if ($a['insight']): ?>data-insight-card="<?php echo htmlspecialchars($a['insight']); ?>" data-insight-label="<?php echo htmlspecialchars($a['label']); ?>"<?php endif; ?>>
                            <span class="ck-attn__icon"><i class="fas <?php echo $a['icon']; ?>"></i></span>
                            <span class="ck-attn__text">
                                <strong><?php echo htmlspecialchars($a['label']); ?></strong>
                                <?php if ($a['hint']): ?><small><?php echo htmlspecialchars($a['hint']); ?></small><?php endif; ?>
                            </span>
                            <span class="ck-attn__count"><?php echo (int)$a['count']; ?></span>
                        </<?php echo $attnTag; ?>>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
                <?php if (!$attnOpen): // hidden while a handover note shows; Mark read on the last note brings it back (JS) ?>
                    <div class="ck-empty ck-empty--good" id="ckAttnAllClear"<?php echo $handoverNote ? ' hidden' : ''; ?>><i class="fas fa-circle-check"></i><p><strong>All clear.</strong> Nothing is waiting on you.</p></div>
                <?php endif; ?>
                <?php if ($attnClear): ?>
                <details class="ck-clear">
                    <summary><i class="fas fa-check"></i> <?php echo count($attnClear); ?> queue<?php echo count($attnClear) === 1 ? '' : 's'; ?> clear</summary>
                    <div class="ck-clear__chips">
                        <?php foreach ($attnClear as $a): ?>
                            <?php if ($a['href'] !== ''): ?>
                            <a href="<?php echo htmlspecialchars($a['href']); ?>" class="ck-chip ck-chip--muted"><i class="fas <?php echo $a['icon']; ?>"></i> <?php echo htmlspecialchars($a['label']); ?></a>
                            <?php else: ?>
                            <span class="ck-chip ck-chip--muted"><i class="fas <?php echo $a['icon']; ?>"></i> <?php echo htmlspecialchars($a['label']); ?></span>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </details>
                <?php endif; ?>
            </section>
            <?php endif; ?>

            <?php if ($hasMoney): ?>
            <!-- Money -->
            <section class="ck-panel ck-money">
                <header class="ck-panel__head">
                    <div>
                        <h2 class="ck-panel__title">Money<?php echo $ckHelp('Money', 'The chart and the weekly figure are takings for the last 7 days ending today: payments received less refunds paid out in cash, bank or mobile money, plus till sales. The same rule as End of Day "Cash collected". Money moved onto a credit note is guest credit, not a refund, so it is not taken off; a payment made with a credit note is not new money, so it is not added. The lines below are for today only; open tabs and refunds pending are counted as they stand now.'); ?></h2>
                        <p class="ck-panel__sub"><?php echo $show_takings ? 'Money in less refunds paid out' : 'Today'; ?></p>
                    </div>
                    <div class="ck-panel__tools">
                        <?php if ($can('end-of-day-report.php')): ?><a class="ck-link" href="end-of-day-report.php">Day report <i class="fas fa-arrow-right"></i></a><?php endif; ?>
                    </div>
                </header>
                <?php if ($show_takings): ?>
                <div class="ck-money__headline">
                    <span class="ck-money__label" data-ck-trend-label>Taken this week</span>
                    <span class="ck-money__value" data-ck-trend-value><?php echo $money($trendTotal); ?></span>
                </div>
                <div class="ck-bars" role="list" aria-label="Takings for the last 7 days">
                    <?php foreach ($revenueTrend as $d => $v): $isToday = $d === $today; ?>
                        <button type="button" role="listitem" class="ck-bars__col<?php echo $isToday ? ' is-today' : ''; ?>"
                            data-ck-trend="<?php echo htmlspecialchars($cur . number_format($v, 2)); ?>"
                            data-ck-trend-day="<?php echo $isToday ? 'Today' : date('l j M', strtotime($d)); ?>"
                            aria-label="<?php echo date('l j M', strtotime($d)) . ': ' . htmlspecialchars($cur . number_format($v, 2)); ?>">
                            <span class="ck-bars__bar"><span style="height:<?php echo max(3, round($v / $trendMax * 100)); ?>%"></span></span>
                            <span class="ck-bars__day"><?php echo $isToday ? 'Today' : date('D', strtotime($d)); ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <ul class="ck-kv">
                    <?php if ($show_takings && $pos_rev_needed): ?>
                        <li><span><i class="fas fa-bed"></i> <?php echo $mod_bookings ? 'Rooms &amp; services' : 'Invoiced sales'; ?> today</span><strong><?php echo !empty($finance['failed']) ? 'Unavailable' : $money($finance['ledger_today']); ?></strong></li>
                    <?php endif; ?>
                    <?php if ($pos_sales): ?>
                        <?php if ($can('reports.php')): ?>
                        <li><a class="js-dashboard-insight" data-insight-card="restaurant_revenue_today" data-insight-label="Till sales today" href="reports.php?tab=fnb&range=today"><span><i class="fas fa-cash-register"></i> <?php echo isRestaurantEnabled() ? 'Restaurant &amp; bar' : 'Till sales'; ?> today · <?php echo (int)$ops['orders_today']; ?> order(s)</span><strong><?php echo $money($ops['restaurant_rev_today']); ?></strong></a></li>
                        <?php else: ?>
                        <li><span><i class="fas fa-cash-register"></i> <?php echo isRestaurantEnabled() ? 'Restaurant &amp; bar' : 'Till sales'; ?> today · <?php echo (int)$ops['orders_today']; ?> order(s)</span><strong><?php echo $money($ops['restaurant_rev_today']); ?></strong></li>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($dash_open_tabs && $mod_bookings): ?>
                        <li><a class="js-dashboard-insight" data-insight-card="open_tabs" data-insight-label="Open tabs" href="stock-orders.php?status=placed"><span><i class="fas fa-receipt"></i> <?php echo (int)$ops['open_tabs']; ?> open tab(s)</span><strong><?php echo $money($ops['open_tabs_value']); ?></strong></a></li>
                    <?php endif; ?>
                    <?php if ($moneyRefundLine): ?>
                        <?php if ($dash_can_open_payments): ?>
                        <li><a class="js-dashboard-insight" data-insight-card="refunds_pending" data-insight-label="Refunds pending" href="payments.php?refund_status=pending,processing"><span><i class="fas fa-rotate-left"></i> Refunds pending</span><strong><?php echo (int)$finance['refunds_pending']; ?></strong></a></li>
                        <?php else: ?>
                        <li><span><i class="fas fa-rotate-left"></i> Refunds pending</span><strong><?php echo (int)$finance['refunds_pending']; ?></strong></li>
                        <?php endif; ?>
                    <?php endif; ?>
                </ul>
            </section>
            <?php endif; ?>

            <?php if ($show_takings && is_array($weekMoves) && empty($finance['failed'])): ?>
            <?php
            // Week's money movements (owner 2026-11-25): the same 7 days and rule as the Money chart, split by source.
            $wmP = $weekMoves['parts'];
            $wmIn = $wmP['room'] + $wmP['conference'] + $wmP['event'] + $wmP['gym'] + $wmP['pos'];
            $wmRange = date('j M', strtotime($weekMoves['from'])) . ' to ' . date('j M', strtotime($weekMoves['to']));
            $wmPrevRange = date('j M', strtotime($weekMoves['prev_from'])) . ' to ' . date('j M', strtotime($weekMoves['prev_to']));
            $wmDiff = $weekMoves['net'] - $weekMoves['prev_net'];
            $wmPct = $weekMoves['prev_net'] > BALANCE_TOLERANCE ? round($wmDiff / $weekMoves['prev_net'] * 100) : null;
            $wmSources = [
                ['room', 'fa-bed', $mod_bookings ? 'Rooms' : 'Invoiced sales', $raw_bookings, 'Payments received on room bookings (deposits, part payments, balances and folio extras) dated in these 7 days.'],
                ['conference', 'fa-briefcase', 'Conference', $raw_conference, 'Payments received on conference bookings dated in these 7 days.'],
                ['event', 'fa-calendar-day', 'Events', $raw_events, 'Payments received on event bookings dated in these 7 days.'],
                ['gym', 'fa-dumbbell', 'Gym', $raw_gym, 'Payments received on gym memberships and packages dated in these 7 days.'],
                ['pos', 'fa-cash-register', isRestaurantEnabled() ? 'Restaurant &amp; bar' : 'Till sales', $pos_rev_needed, 'Till sales paid in these 7 days (room service charged to a guest bill is left out: it is paid with the room).'],
            ];
            $wmLink = $dash_can_open_payments ? 'payments.php?start_date=' . urlencode($weekMoves['from']) . '&end_date=' . urlencode($weekMoves['to']) : '';
            ?>
            <!-- Week's money movements -->
            <section class="ck-panel ck-week-moves">
                <header class="ck-panel__head">
                    <div>
                        <h2 class="ck-panel__title">This week's movements<?php echo $ckHelp('This week\'s movements', 'Money in and out for the last 7 days ending today (' . $wmRange . '), by where it came from. Net taken is the same figure as "Taken this week" on the Money card and adds up the End of Day "Cash collected" of each day. The lines above it are by what was paid for (a room payment that covers meals stays under Rooms), so they do not match the End of Day department lines. Compared with the 7 days before (' . $wmPrevRange . ').'); ?></h2>
                        <p class="ck-panel__sub"><?php echo htmlspecialchars($wmRange); ?></p>
                    </div>
                    <?php if ($wmLink !== ''): ?>
                    <div class="ck-panel__tools"><a class="ck-link" href="<?php echo htmlspecialchars($wmLink); ?>">Payments <i class="fas fa-arrow-right"></i></a></div>
                    <?php endif; ?>
                </header>
                <ul class="ck-kv">
                    <?php foreach ($wmSources as [$wmKey, $wmIcon, $wmLabel, $wmOn, $wmTip]): ?>
                        <?php if (abs($wmP[$wmKey]) < BALANCE_TOLERANCE && !($wmOn && $wmKey === 'room')) { continue; } // no money from it this week: no line ?>
                        <li><span><i class="fas <?php echo $wmIcon; ?>"></i> <?php echo $wmLabel; ?><?php echo $ckHelp(html_entity_decode(strip_tags($wmLabel), ENT_QUOTES, 'UTF-8'), $wmTip); ?></span><strong><?php echo $money($wmP[$wmKey]); ?></strong></li>
                    <?php endforeach; ?>
                    <li class="is-total"><span><i class="fas fa-arrow-down"></i> Money in<?php echo $ckHelp('Money in', 'All the lines above added together: money received in these 7 days, before refunds.'); ?></span><strong><?php echo $money($wmIn); ?></strong></li>
                    <li><span><i class="fas fa-arrow-up"></i> Refunds paid out<?php echo $ckHelp('Refunds paid out', 'Refunds paid back to guests in cash, bank or mobile money, on the day each was paid out (approved or completed). Refunds still waiting for approval are not counted.'); ?></span><strong><?php echo $wmP['refunds'] > BALANCE_TOLERANCE ? '&minus;' : ''; ?><?php echo $money($wmP['refunds']); ?></strong></li>
                    <li class="is-total"><span><i class="fas fa-scale-balanced"></i> Net taken<?php echo $ckHelp('Net taken', 'Money in less refunds paid out. The same figure as "Taken this week" on the Money card.'); ?></span><strong><?php echo $money($weekMoves['net']); ?></strong></li>
                    <li><span><i class="fas fa-chart-line"></i> On the 7 days before<?php echo $ckHelp('On the 7 days before', 'Net taken this week compared with net taken from ' . $wmPrevRange . ' (' . html_entity_decode((string)$cur, ENT_QUOTES, 'UTF-8') . number_format($weekMoves['prev_net'], 2) . ').'); ?></span><strong><?php echo ($wmDiff > 0 ? '+' : ($wmDiff < 0 ? '&minus;' : '')) . $money(abs($wmDiff)); ?><?php echo $wmPct !== null ? ' (' . ($wmPct > 0 ? '+' : ($wmPct < 0 ? '&minus;' : '')) . abs($wmPct) . '%)' : ''; ?></strong></li>
                    <?php if ($wmP['moved_to_credit'] > BALANCE_TOLERANCE): ?>
                    <li><span><i class="fas fa-ticket"></i> Moved to guest credit<?php echo $ckHelp('Moved to guest credit', 'Money moved onto a credit note in these 7 days (an overpayment or a refund kept as credit). No money left the business, so it is not taken off Net taken; the guest can use it later. Goodwill credit notes are not in it (End of Day "Guest credit issued" counts those too).'); ?></span><strong><?php echo $money($wmP['moved_to_credit']); ?></strong></li>
                    <?php endif; ?>
                </ul>
            </section>
            <?php endif; ?>

            <?php if ($mod_roomboard && $totalRooms > 0): ?>
            <!-- Rooms -->
            <section class="ck-panel ck-rooms">
                <?php
                // One tip for the panel: the ring, the centre figure and the line under the title (their old title= texts).
                $roomsTipOutlook = !empty($roomOutlook['ok']) && $outlookTonightRow && $outlookTomorrowRow;
                $roomsTip = 'Ring: rooms in each state right now. Centre: rooms free tonight, from the bookings. If that cannot be read, the centre shows Occupied now = rooms with a guest checked in, over rooms that can be sold (out of order and maintenance left out).';
                if ($roomsTipOutlook) {
                    $roomsTip .= ' Free tonight = rooms that can still be sold for tonight: rooms not booked tonight (in-house guests, and pending, tentative or confirmed bookings, with or without a room), not blocked and not out of service. A joined room counts once.'
                        . ' Tomorrow = rooms booked for tomorrow night out of ' . (int)$roomOutlook['units'] . ' rooms that can be sold (out of order and maintenance left out)'
                        . ((int)$outlookTomorrowRow['unassigned'] > 0 ? '; ' . (int)$outlookTomorrowRow['unassigned'] . ' of these bookings have no room yet' : '') . '.';
                } else {
                    $roomsTip .= ' Available now = rooms that are clean and empty right now; bookings for tonight or later are not counted here.';
                }
                if (!empty($roomSummary['cleaning_queue'])) {
                    $roomsTip .= ' To clean = rooms being cleaned or with an open housekeeping task.';
                }
                ?>
                <header class="ck-panel__head">
                    <div>
                        <h2 class="ck-panel__title">Rooms<?php echo $ckHelp('Rooms', $roomsTip); ?></h2>
                        <p class="ck-panel__sub"><?php if (!empty($roomOutlook['ok']) && $outlookTonightRow && $outlookTomorrowRow): ?><span><?php echo (int)$outlookTonightRow['free']; ?> free tonight</span> · <span>tomorrow <?php echo (int)$outlookTomorrowRow['booked']; ?> of <?php echo (int)$roomOutlook['units']; ?> booked</span><?php else: ?><span><?php echo (int)($statusCounts['available'] ?? 0); ?> available now</span><?php endif; ?><?php if (!empty($roomSummary['cleaning_queue'])): ?> · <span><?php echo (int)$roomSummary['cleaning_queue']; ?> to clean</span><?php endif; ?></p>
                    </div>
                    <div class="ck-panel__tools">
                        <?php if ($can('room-dashboard.php')): ?><a class="ck-link" href="room-dashboard.php">Room board <i class="fas fa-arrow-right"></i></a><?php endif; ?>
                    </div>
                </header>
                <?php
                $stops = []; $acc = 0.0;
                foreach ($roomStatuses as $status => $info) {
                    $n = (int)($statusCounts[$status] ?? 0);
                    if ($n <= 0) { continue; }
                    $from = $acc; $acc += $n / $totalRooms * 100;
                    $stops[] = ($roomColors[$status] ?? '#ccc') . ' ' . round($from, 2) . '% ' . round($acc, 2) . '%';
                }
                ?>
                <div class="ck-rooms__body">
                    <button type="button" class="ck-donut js-dashboard-insight" data-insight-card="room_status_overview" data-insight-label="Room status"
                        style="--ck-donut: conic-gradient(<?php echo htmlspecialchars(implode(', ', $stops)); ?>);" aria-label="Room status overview">
                        <?php if (!empty($roomOutlook['ok']) && is_array($outlookTonightRow)): ?>
                        <span class="ck-donut__hole"><strong><?php echo (int)$outlookTonightRow['free']; ?></strong><small>free tonight</small></span>
                        <?php else: ?>
                        <span class="ck-donut__hole"><strong><?php echo rtrim(rtrim(number_format($occupancy, 1), '0'), '.'); ?>%</strong><small>occupied now</small></span>
                        <?php endif; ?>
                    </button>
                    <ul class="ck-legend">
                        <?php foreach ($roomStatuses as $status => $info): $n = (int)($statusCounts[$status] ?? 0);
                            // The legend is the physical state right now; "Available" means clean and empty now, not free tonight.
                            $legendLabel = $status === 'available' ? 'Available now' : (string)$info['label'];
                            $legendHelp = $status === 'available'
                                ? 'Clean and empty right now. A room booked for tonight or tomorrow can still be here: see the free tonight and tomorrow figures above.'
                                : (string)($info['description'] ?? $info['label']) . ', right now. A joined room counts once.'; ?>
                        <li>
                            <button type="button" class="ck-legend__item js-dashboard-insight<?php echo $n ? '' : ' is-zero'; ?>"
                                data-insight-card="room_status_<?php echo htmlspecialchars((string)$status, ENT_QUOTES, 'UTF-8'); ?>"
                                data-insight-label="<?php echo htmlspecialchars($legendLabel, ENT_QUOTES, 'UTF-8'); ?> rooms"
                                title="<?php echo htmlspecialchars($legendHelp, ENT_QUOTES, 'UTF-8'); ?>">
                                <span class="ck-legend__dot" style="background:<?php echo $roomColors[$status] ?? '#ccc'; ?>"></span>
                                <span class="ck-legend__label"><?php echo htmlspecialchars($legendLabel); ?></span>
                                <strong><?php echo $n; ?></strong>
                            </button>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </section>
            <?php endif; ?>

            <?php if ($mod_bookings || $mod_conference): ?>
            <!-- Week ahead -->
            <section class="ck-panel ck-span-2 ck-week" data-ck-week>
                <header class="ck-panel__head">
                    <div>
                        <h2 class="ck-panel__title">Week ahead<?php echo $ckHelp('Week ahead', 'Pending and confirmed bookings arriving on each of the next 7 days (tomorrow onward, today is not included). "+ev" = conference or event bookings that day. Tap a day to filter the list.'); ?></h2>
                        <p class="ck-panel__sub"><?php echo count($upcoming_checkins); ?> arrival(s)<?php echo $mod_conference ? ' · ' . count(array_filter($upcoming_conferences, static fn($c) => (string)$c['event_date'] > $today)) . ' event(s)' : ''; ?> in the next 7 days — tap a day to filter.</p>
                    </div>
                    <div class="ck-panel__tools">
                        <button type="button" class="ck-link" data-ck-day="" hidden>Show all</button>
                        <?php if ($mod_bookings && $can('calendar.php')): ?><a class="ck-link" href="calendar.php">Calendar <i class="fas fa-arrow-right"></i></a><?php endif; ?>
                    </div>
                </header>
                <div class="ck-days">
                    <?php foreach ($weekAhead as $d => $n): $ev = (int)($confByDay[$d] ?? 0); ?>
                        <button type="button" class="ck-day<?php echo ($n + $ev) ? '' : ' is-empty'; ?>" data-ck-day="<?php echo $d; ?>">
                            <span class="ck-day__name"><?php echo date('D', strtotime($d)); ?></span>
                            <span class="ck-day__date"><?php echo date('j', strtotime($d)); ?></span>
                            <span class="ck-day__bar"><span style="height:<?php echo round($n / $weekMax * 100); ?>%"></span></span>
                            <span class="ck-day__count"><?php echo $n; ?><?php if ($ev): ?><i title="<?php echo $ev; ?> event(s)"> +<?php echo $ev; ?>ev</i><?php endif; ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
                <?php if ($upcoming_checkins || $upcoming_conferences): ?>
                <ul class="ck-rows ck-rows--compact">
                    <?php foreach ($upcoming_checkins as $booking): ?>
                    <li class="ck-row" data-ck-day-row="<?php echo htmlspecialchars($booking['check_in_date']); ?>">
                        <span class="ck-date"><b><?php echo date('j', strtotime($booking['check_in_date'])); ?></b><?php echo date('M', strtotime($booking['check_in_date'])); ?></span>
                        <a class="ck-row__main" href="booking-details.php?id=<?php echo (int)$booking['id']; ?>">
                            <strong><?php echo htmlspecialchars($booking['guest_name']); ?></strong><?php if (trim((string)($booking['room_guest_name'] ?? '')) !== ''): ?><small class="room-guest-line">Room guest: <?php echo htmlspecialchars((string)$booking['room_guest_name']); ?></small><?php endif; ?>
                            <span><?php echo htmlspecialchars($booking['booking_reference']); ?><?php echo (function_exists('rh_group_icon_for') ? rh_group_icon_for($dbGrp ?? [], $booking['id'] ?? 0) : ''); ?> · <?php echo htmlspecialchars((string)($booking['room_name'] ?? '—')); ?> · <?php echo htmlspecialchars($stayText($booking)); ?></span>
                            <?php echo $flagChips($booking); ?>
                        </a>
                        <span class="ck-chip<?php echo $roomLabel($booking) === 'Unassigned' ? ' ck-chip--muted' : ''; ?>"><i class="fas fa-door-open"></i> <?php echo htmlspecialchars($roomLabel($booking)); ?></span>
                        <span class="ck-row__meta">
                            <span class="badge badge-<?php echo htmlspecialchars($booking['status']); ?>"><?php echo ucfirst(htmlspecialchars($booking['status'])); ?></span>
                            <?php if ((float)$booking['amount_due'] > BALANCE_TOLERANCE): ?><small class="ck-due">Due <?php echo $money($booking['amount_due']); ?></small><?php else: ?><small class="ck-paid"><i class="fas fa-check"></i> Paid</small><?php endif; ?>
                        </span>
                        <span class="ck-row__act">
                            <?php if ($booking['status'] === 'pending' && $dash_perm('edit_booking')): ?>
                                <a href="booking-details.php?id=<?php echo (int)$booking['id']; ?>&action=confirm" class="ck-btn ck-btn--sm ck-btn--primary">Confirm</a>
                            <?php else: ?>
                                <a href="booking-details.php?id=<?php echo (int)$booking['id']; ?>" class="ck-btn ck-btn--sm">View</a>
                            <?php endif; ?>
                        </span>
                    </li>
                    <?php endforeach; ?>
                    <?php foreach ($upcoming_conferences as $conf): if ($conf['event_date'] === $today) { continue; } ?>
                    <li class="ck-row" data-ck-day-row="<?php echo htmlspecialchars($conf['event_date']); ?>">
                        <span class="ck-date ck-date--event"><b><?php echo date('j', strtotime($conf['event_date'])); ?></b><?php echo date('M', strtotime($conf['event_date'])); ?></span>
                        <a class="ck-row__main" href="conference-management.php">
                            <strong><?php echo htmlspecialchars($conf['company_name']); ?></strong>
                            <span><?php echo htmlspecialchars($conf['inquiry_reference']); ?> · <?php echo date('H:i', strtotime($conf['start_time'])); ?>–<?php echo date('H:i', strtotime($conf['end_time'])); ?> · <?php echo (int)$conf['number_of_attendees']; ?> guests</span>
                        </a>
                        <span class="ck-chip ck-chip--event"><i class="fas fa-users"></i> Event</span>
                        <span class="ck-row__meta"><span class="badge badge-<?php echo htmlspecialchars($conf['status']); ?>"><?php echo ucfirst(htmlspecialchars($conf['status'])); ?></span></span>
                        <span class="ck-row__act"><a href="conference-management.php" class="ck-btn ck-btn--sm">Manage</a></span>
                    </li>
                    <?php endforeach; ?>
                    <?php /* Inside the list (not counted by the pager), so the pager keeps its place on an empty day. */ ?>
                    <li class="ck-empty" data-ck-day-empty data-admin-auto-pagination-ignore="1" hidden><i class="far fa-calendar"></i><p>Nothing booked for this day.</p></li>
                </ul>
                <?php else: ?>
                    <div class="ck-empty"><i class="far fa-calendar"></i><p>Nothing booked in the next 7 days.</p></div>
                <?php endif; ?>
            </section>
            <?php endif; ?>

            <?php if ($mod_stock): ?>
            <!-- Stock -->
            <section class="ck-panel ck-stock">
                <header class="ck-panel__head">
                    <div>
                        <h2 class="ck-panel__title">Stock</h2>
                        <p class="ck-panel__sub"><?php echo $stock['wastage_today'] > 0 ? 'Wastage today ' . $money($stock['wastage_today']) : 'No wastage logged today'; ?></p>
                    </div>
                    <div class="ck-panel__tools">
                        <button type="button" class="ck-icon-btn js-dashboard-insight" data-insight-card="stock_health" data-insight-label="Stock health" title="Stock health overview"><i class="fas fa-chart-simple"></i></button>
                        <?php if ($can('stock-dashboard.php')): ?><a class="ck-link" href="stock-dashboard.php">Manage <i class="fas fa-arrow-right"></i></a><?php endif; ?>
                    </div>
                </header>
                <div class="ck-stock__trio">
                    <a <?php echo $can('stock-ingredients.php') ? 'href="stock-ingredients.php?filter=low"' : ''; ?> class="ck-mini<?php echo $stock['low_stock'] ? ' ck-mini--amber' : ''; ?>"><strong><?php echo (int)$stock['low_stock']; ?></strong><span>Low</span></a>
                    <a <?php echo $can('stock-batches.php') ? 'href="stock-batches.php?filter=expiring"' : ''; ?> class="ck-mini<?php echo $stock['expiring_batches'] ? ' ck-mini--amber' : ''; ?>"><strong><?php echo (int)$stock['expiring_batches']; ?></strong><span>Expiring 7d</span></a>
                    <a <?php echo $can('stock-batches.php') ? 'href="stock-batches.php?filter=expired"' : ''; ?> class="ck-mini<?php echo $stock['expired_batches'] ? ' ck-mini--red' : ''; ?>"><strong><?php echo (int)$stock['expired_batches']; ?></strong><span>Expired</span></a>
                </div>
                <?php if (!empty($stock['low_items'])): ?>
                <ul class="ck-levels">
                    <?php foreach (array_slice($stock['low_items'], 0, 5) as $li): $pct = (float)$li['min_quantity'] > 0 ? min(100, (float)$li['current_quantity'] / (float)$li['min_quantity'] * 100) : 0; ?>
                    <li>
                        <span class="ck-levels__name"><?php echo htmlspecialchars($li['name']); ?></span>
                        <span class="ck-levels__qty"><?php echo rh_stock_qty_html((float)$li['current_quantity'], $li, (string)$li['unit']); ?> / <?php echo rh_stock_qty_html((float)$li['min_quantity'], $li, (string)$li['unit']); ?></span>
                        <span class="ck-meter ck-meter--<?php echo $pct < 34 ? 'red' : 'amber'; ?>"><span style="width:<?php echo round($pct); ?>%"></span></span>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php elseif ((int)$stock['never_stocked'] === 0): ?>
                    <div class="ck-empty ck-empty--good"><i class="fas fa-circle-check"></i><p>All <?php echo isRestaurantEnabled() ? 'ingredients' : 'stock items'; ?> are above minimum.</p></div>
                <?php endif; ?>
                <?php if ((int)$stock['never_stocked'] > 0): ?>
                    <div class="ck-empty"><i class="fas fa-clipboard-list"></i><p>Opening stock not recorded (<?php echo (int)$stock['never_stocked']; ?> items) &mdash; <a href="<?php echo htmlspecialchars(rh_stock_opening_count_url()); ?>">record a stock count</a>.</p></div>
                <?php endif; ?>
            </section>
            <?php endif; ?>

        </div><!-- /.ck-bento -->
        </div><!-- /.ck -->

    </div>

    <div class="dashboard-insight-modal modal-overlay" data-modal id="dashboardInsightModal" aria-hidden="true" inert>
        <div class="dashboard-insight-modal__backdrop" data-close-dashboard-insight></div>
        <div class="dashboard-insight-modal__dialog modal-content" role="dialog" aria-modal="true" aria-labelledby="dashboardInsightTitle">
            <header class="dashboard-insight-modal__header modal-header">
                <div>
                    <p class="dashboard-insight-modal__eyebrow" id="dashboardInsightEyebrow">Dashboard Insight</p>
                    <h3 id="dashboardInsightTitle">Loading details…</h3>
                    <p class="dashboard-insight-modal__subtitle" id="dashboardInsightSubtitle">Fetching latest records.</p>
                </div>
                <button type="button" class="dashboard-insight-modal__close modal-close" data-close-dashboard-insight aria-label="Close modal">
                    <i class="fas fa-times"></i>
                </button>
            </header>
            <div class="dashboard-insight-modal__body modal-body" id="dashboardInsightBody">
                <p class="dashboard-insight-modal__loading"><i class="fas fa-spinner fa-spin"></i> Loading details…</p>
            </div>
            <footer class="dashboard-insight-modal__footer modal-footer" id="dashboardInsightFooter">
                <a id="dashboardInsightLink2" class="btn btn-secondary dashboard-insight-modal__link" href="bookings.php" style="display:none"></a>
                <a id="dashboardInsightLink" class="btn btn-primary dashboard-insight-modal__link" href="dashboard.php">Open full page</a>
            </footer>
        </div>
    </div>

    <script src="js/admin-components.js"></script>
    <script>
        const _dashCsrf = <?php echo json_encode($csrf_token); ?>;

        // ---- Handover note + welcome card (first-login plan C3/C4) ----
        function dashPost(url, fields) {
            const fd = new FormData();
            Object.keys(fields).forEach((k) => fd.append(k, fields[k]));
            fd.append('csrf_token', _dashCsrf);
            return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then((r) => r.json().catch(() => ({ success: false, error: 'Unexpected answer from the server.' })));
        }
        function dashShowError(msg) {
            if (window.Alert && typeof window.Alert.show === 'function') { window.Alert.show(msg, 'error'); } else { window.alert(msg); }
        }
        (function () {
            const openBtn = document.getElementById('ckHandoverOpen');
            const form = document.getElementById('ckHandoverForm');
            if (openBtn && form) {
                const body = document.getElementById('ckHandoverBody');
                const save = document.getElementById('ckHandoverSave');
                const close = () => { form.hidden = true; openBtn.setAttribute('aria-expanded', 'false'); };
                openBtn.addEventListener('click', () => {
                    form.hidden = !form.hidden;
                    openBtn.setAttribute('aria-expanded', form.hidden ? 'false' : 'true');
                    if (!form.hidden) { body.focus(); }
                });
                document.getElementById('ckHandoverCancel').addEventListener('click', close);
                form.addEventListener('submit', (ev) => {
                    ev.preventDefault();
                    if (save.disabled) { return; } // one save per click: no double note
                    const text = body.value.trim();
                    // Array.from counts characters like the server's mb_strlen (an emoji is 1, not 2).
                    if (text === '' || Array.from(text).length > 500) { dashShowError('Write a note of 1 to 500 characters.'); return; }
                    save.disabled = true;
                    dashPost('api/handover-notes.php', { action: 'write', body: text }).then((d) => {
                        if (d && d.success) {
                            body.value = '';
                            close();
                            if (window.Alert && typeof window.Alert.show === 'function') { window.Alert.show('Handover note saved. Everyone else sees it on their dashboard.', 'success'); }
                        } else {
                            dashShowError((d && d.error) || 'The note could not be saved.');
                        }
                    }).catch(() => dashShowError('The note could not be saved. Check the connection and try again.'))
                      .finally(() => { save.disabled = false; });
                });
            }

            // Mark read: show the next unread note in the same row, or remove the row.
            const fillBody = (el, text) => {
                el.textContent = '';
                String(text).split('\n').forEach((line, i) => { if (i) { el.appendChild(document.createElement('br')); } el.appendChild(document.createTextNode(line)); });
            };
            // Remove the note row; when the list is then empty, drop it and bring "All clear" back.
            const removeNoteRow = (li) => {
                const list = li.parentElement;
                li.remove();
                if (list && !list.querySelector('li')) {
                    list.remove();
                    const allClear = document.getElementById('ckAttnAllClear');
                    if (allClear) { allClear.hidden = false; }
                }
            };
            document.querySelectorAll('[data-handover-read]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    if (btn.disabled) { return; }
                    btn.disabled = true;
                    dashPost('api/dashboard-seen.php', { action: 'handover_read', note_id: btn.getAttribute('data-handover-read') }).then((d) => {
                        const li = btn.closest('[data-handover-item]');
                        if (!d || !d.success) {
                            // A note that expired meanwhile is gone anyway.
                            if (d && d.error === 'That note is no longer there.' && li) { removeNoteRow(li); return; }
                            else { dashShowError((d && d.error) || 'Could not mark the note read.'); }
                            btn.disabled = false;
                            return;
                        }
                        const next = d.data && d.data.next;
                        if (next && li) {
                            fillBody(li.querySelector('[data-handover-body]'), next.body);
                            li.querySelector('[data-handover-from]').textContent = next.from;
                            btn.setAttribute('data-handover-read', String(next.id));
                            btn.disabled = false;
                        } else if (li) {
                            removeNoteRow(li);
                        }
                    }).catch(() => { btn.disabled = false; dashShowError('Could not mark the note read. Check the connection and try again.'); });
                });
            });

            const gotIt = document.getElementById('ckWelcomeDismiss');
            if (gotIt) {
                gotIt.addEventListener('click', () => {
                    gotIt.disabled = true;
                    const card = document.getElementById('ckWelcome');
                    if (card) { card.hidden = true; } // hidden now; the saved choice keeps it hidden next time
                    dashPost('api/dashboard-seen.php', { action: 'welcome_dismissed' }).then((d) => {
                        if (!d || !d.success) { if (card) { card.hidden = false; } gotIt.disabled = false; dashShowError((d && d.error) || 'Could not save that right now.'); }
                    }).catch(() => { if (card) { card.hidden = false; } gotIt.disabled = false; });
                });
            }
        })();

        const _insightModal = document.getElementById('dashboardInsightModal');
        const _insightEyebrow = document.getElementById('dashboardInsightEyebrow');
        const _insightTitle = document.getElementById('dashboardInsightTitle');
        const _insightSubtitle = document.getElementById('dashboardInsightSubtitle');
        const _insightBody = document.getElementById('dashboardInsightBody');
        const _insightLink = document.getElementById('dashboardInsightLink');
        const _insightFooter = document.getElementById('dashboardInsightFooter');
        const _insightCloseBtn = _insightModal ? _insightModal.querySelector('[data-close-dashboard-insight][aria-label="Close modal"]') : null;
        let _insightLastTrigger = null;
        let _insightLastFocused = null;

        document.querySelectorAll('.js-dashboard-insight').forEach((anchor) => {
            anchor.setAttribute('data-no-spa', '1');
            anchor.setAttribute('data-no-admin-loader', '1');
        });

        function dashboardInsightEscape(value) {
            return String(value == null ? '' : value).replace(/[&<>"']/g, (char) => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            } [char]));
        }

        function dashboardInsightSetOpen(open) {
            if (!_insightModal) return;
            const shouldOpen = !!open;
            const isOpen = _insightModal.classList.contains('is-open');
            if (shouldOpen === isOpen) {
                return;
            }

            if (shouldOpen) {
                _insightLastFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null;
                _insightModal.removeAttribute('inert');
                _insightModal.classList.add('is-open', 'active');
                _insightModal.setAttribute('aria-hidden', 'false');
                document.body.classList.add('modal-open'); // the shared lock: the admin SPA clears it when the page is left
                if (_insightCloseBtn instanceof HTMLElement) {
                    requestAnimationFrame(() => {
                        _insightCloseBtn.focus();
                    });
                }
                return;
            }

            if (document.activeElement instanceof HTMLElement && _insightModal.contains(document.activeElement)) {
                document.activeElement.blur();
            }
            _insightModal.classList.remove('is-open', 'active');
            _insightModal.setAttribute('aria-hidden', 'true');
            _insightModal.setAttribute('inert', '');
            if (!document.querySelector('.modal-overlay.active')) {
                document.body.classList.remove('modal-open');
            }

            let restoreTarget = null;
            if (_insightLastTrigger instanceof HTMLElement && document.contains(_insightLastTrigger)) {
                restoreTarget = _insightLastTrigger;
            } else if (_insightLastFocused instanceof HTMLElement && document.contains(_insightLastFocused)) {
                restoreTarget = _insightLastFocused;
            }
            if (restoreTarget instanceof HTMLElement) {
                requestAnimationFrame(() => {
                    restoreTarget.focus();
                });
            }
        }

        function dashboardInsightShowLoading(cardLabel) {
            if (_insightEyebrow) _insightEyebrow.textContent = 'Dashboard Insight';
            if (_insightTitle) _insightTitle.textContent = cardLabel || 'Loading details…';
            if (_insightSubtitle) _insightSubtitle.textContent = 'Fetching latest records.';
            if (_insightBody) {
                _insightBody.innerHTML = '<p class="dashboard-insight-modal__loading"><i class="fas fa-spinner fa-spin"></i> Loading details…</p>';
            }
            if (_insightFooter) _insightFooter.hidden = true;
        }

        function dashboardInsightRender(payload) {
            if (!_insightModal || !payload) return;
            if (_insightEyebrow) _insightEyebrow.textContent = 'Dashboard Insight';
            if (_insightTitle) _insightTitle.textContent = payload.title || 'Insight';
            if (_insightSubtitle) _insightSubtitle.textContent = payload.subtitle || 'Latest operational records';

            const columns = Array.isArray(payload.columns) ? payload.columns : [];
            const rows = Array.isArray(payload.rows) ? payload.rows : [];
            const descriptionText = typeof payload.description === 'string' ? payload.description.trim() : '';

            if (_insightBody) {
                if (!rows.length || !columns.length) {
                    _insightBody.innerHTML = '<div class="dashboard-insight-modal__empty"><i class="fas fa-inbox"></i><p>' +
                        dashboardInsightEscape(payload.empty || 'No matching records right now.') +
                        '</p></div>';
                } else {
                    const summaryText = descriptionText !== '' ?
                        descriptionText :
                        (rows.length + ' record' + (rows.length === 1 ? '' : 's') + ' shown.');
                    const summaryHtml = '<p class="dashboard-insight-modal__description">' + dashboardInsightEscape(summaryText) + '</p>';
                    const normalizedColumns = columns.map((column, index) => {
                        const key = typeof column.key === 'string' && column.key !== '' ? column.key : String(index);
                        const label = typeof column.label === 'string' && column.label !== '' ? column.label : key;
                        return {
                            key,
                            label
                        };
                    });
                    const headHtml = normalizedColumns.map((column) => '<th>' + dashboardInsightEscape(column.label) + '</th>').join('');
                    const bodyHtml = rows.map((row) => {
                        const cells = normalizedColumns.map((column) => {
                            const dataLabel = dashboardInsightEscape(column.label || 'Field');
                            const dataLabelAttr = ' data-label="' + dataLabel + '"';
                            const cellValue = row[column.key];
                            if (cellValue && typeof cellValue === 'object' && !Array.isArray(cellValue) && cellValue.href) {
                                const href = dashboardInsightEscape(cellValue.href);
                                const label = dashboardInsightEscape(cellValue.label || 'Open');
                                const target = cellValue.target === '_blank' ? ' target="_blank" rel="noopener"' : '';
                                return '<td' + dataLabelAttr + '><a class="dashboard-insight-modal__row-link" href="' + href + '"' + target + '>' + label + '</a></td>';
                            }
                            if (cellValue && typeof cellValue === 'object' && !Array.isArray(cellValue) && cellValue.type === 'breakdown') {
                                const infoHtml = typeof window.rhTotalInfoHtml === 'function' ? window.rhTotalInfoHtml(cellValue.breakdown) : '';
                                return '<td' + dataLabelAttr + '>' + dashboardInsightEscape(cellValue.text ?? '—') + infoHtml + '</td>';
                            }
                            if (cellValue && typeof cellValue === 'object' && !Array.isArray(cellValue) && cellValue.type === 'details') {
                                const summary = dashboardInsightEscape(cellValue.summary || 'View details');
                                const caption = cellValue.caption ? '<span class="dashboard-insight-modal__cell-details-caption">' + dashboardInsightEscape(cellValue.caption) + '</span>' : '';
                                const detailItems = Array.isArray(cellValue.items) ? cellValue.items : [];
                                const detailHtml = detailItems.length ?
                                    '<ul class="dashboard-insight-modal__cell-details-list">' + detailItems.map((item) => {
                                        const itemName = dashboardInsightEscape(item && item.name ? item.name : 'Item');
                                        const qty = Number(item && item.quantity ? item.quantity : 0);
                                        const qtyLabel = Number.isFinite(qty) && qty > 0 ? ' x' + qty : '';
                                        const kdsStatus = dashboardInsightEscape(item && item.kds_status ? item.kds_status : 'N/A');
                                        const posStatus = dashboardInsightEscape(item && item.pos_status ? item.pos_status : 'N/A');
                                        return '<li><span class="dashboard-insight-modal__cell-details-item">' + itemName + qtyLabel + '</span><span class="dashboard-insight-modal__cell-details-status">KDS: ' + kdsStatus + ' · POS: ' + posStatus + '</span></li>';
                                    }).join('') + '</ul>' :
                                    '<p class="dashboard-insight-modal__cell-details-empty">No item details captured.</p>';
                                return '<td class="dashboard-insight-modal__details-cell"' + dataLabelAttr + '><details class="dashboard-insight-modal__cell-details"><summary><span class="dashboard-insight-modal__cell-details-summary">' + summary + '</span>' + caption + '</summary>' + detailHtml + '</details></td>';
                            }
                            return '<td' + dataLabelAttr + '>' + dashboardInsightEscape(cellValue ?? '—') + '</td>';
                        }).join('');
                        return '<tr>' + cells + '</tr>';
                    }).join('');
                    _insightBody.innerHTML = summaryHtml + '<div class="dashboard-insight-modal__table-wrap">' +
                        '<table class="dashboard-insight-modal__table no-card-mobile">' +
                        '<thead><tr>' + headHtml + '</tr></thead>' +
                        '<tbody>' + bodyHtml + '</tbody>' +
                        '</table>' +
                        '</div>';
                    // Group booking icon (owner 2026-12-06): after the linked booking cell, built as elements (js/group-icon.js).
                    if (window.rhGroupIcon) {
                        const grpRows = _insightBody.querySelectorAll('.dashboard-insight-modal__table tbody tr');
                        rows.forEach((row, ri) => {
                            normalizedColumns.forEach((column, ci) => {
                                const v = row[column.key];
                                const td = grpRows[ri] && grpRows[ri].children[ci];
                                const ic = v && typeof v === 'object' && v.grp ? window.rhGroupIcon(v.grp) : null;
                                if (ic && td) td.appendChild(ic);
                            });
                        });
                    }
                }
            }

            if (_insightLink && _insightFooter) {
                const href = payload.link && payload.link.href ? String(payload.link.href) : '';
                if (href !== '') {
                    _insightLink.href = href;
                    _insightLink.textContent = payload.link.label || 'Open full page';
                    _insightFooter.hidden = false;
                } else {
                    _insightFooter.hidden = true;
                }
                // Optional second link (room lists: tomorrow's arrivals, where bookings with no room yet are listed).
                const link2 = document.getElementById('dashboardInsightLink2');
                const href2 = payload.link2 && payload.link2.href ? String(payload.link2.href) : '';
                if (link2) {
                    link2.style.display = href2 === '' ? 'none' : ''; // .btn sets display, so the hidden attribute alone would not hide it
                    if (href2 !== '') {
                        link2.href = href2;
                        link2.textContent = payload.link2.label || 'Open';
                        _insightFooter.hidden = false;
                    }
                }
            }
        }

        async function dashboardInsightOpen(cardEl) {
            if (!_insightModal || !cardEl) return;
            const cardKey = String(cardEl.dataset.insightCard || '').trim();
            if (cardKey === '') return;
            const cardLabel = cardEl.dataset.insightLabel || cardEl.querySelector('.ck-kpi__label')?.textContent?.trim() || 'Loading details…';
            _insightLastTrigger = cardEl instanceof HTMLElement ? cardEl : null;

            dashboardInsightSetOpen(true);
            dashboardInsightShowLoading(cardLabel);

            try {
                const response = await fetch('dashboard.php?ajax=card_insight&card=' + encodeURIComponent(cardKey), {
                    credentials: 'same-origin',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    }
                });
                const payload = await response.json();
                if (!response.ok || !payload.success) {
                    throw new Error(payload.error || 'Unable to load details');
                }
                dashboardInsightRender(payload);
            } catch (error) {
                if (_insightTitle) _insightTitle.textContent = cardLabel;
                if (_insightSubtitle) _insightSubtitle.textContent = 'Could not load details right now.';
                if (_insightBody) {
                    _insightBody.innerHTML = '<div class="dashboard-insight-modal__empty"><i class="fas fa-triangle-exclamation"></i><p>' +
                        dashboardInsightEscape(error.message || 'Unable to load details.') +
                        '</p></div>';
                }
                if (_insightFooter) _insightFooter.hidden = true;
            }
        }

        // The admin SPA re-runs this script on every return to the Dashboard. Listeners left on `document`
        // by an earlier visit still point at that visit's (now removed) modal: they caught the click first,
        // opened the removed modal and blocked this one, so the cards stopped opening after leaving the page
        // and coming back. Drop the earlier visit's listeners before adding this visit's.
        if (window.__rhDashInsightClick) document.removeEventListener('click', window.__rhDashInsightClick);
        if (window.__rhDashInsightKey) document.removeEventListener('keydown', window.__rhDashInsightKey);
        // A link inside the modal (Open full page, a row link) leaves the Dashboard in place without a reload:
        // close the modal first so its scroll lock does not follow onto the next page.
        if (_insightModal) {
            _insightModal.addEventListener('click', (event) => {
                if (event.target.closest('a[href]')) dashboardInsightSetOpen(false);
            });
        }

        window.__rhDashInsightClick = (event) => {
            const trigger = event.target.closest('.js-dashboard-insight');
            if (!trigger) return;
            if (!_insightModal || !_insightModal.isConnected) return; // this visit's page is gone
            if (event.defaultPrevented) return;
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            dashboardInsightOpen(trigger);
        };
        document.addEventListener('click', window.__rhDashInsightClick);

        document.querySelectorAll('[data-close-dashboard-insight]').forEach((node) => {
            node.addEventListener('click', () => dashboardInsightSetOpen(false));
        });

        window.__rhDashInsightKey = (event) => {
            if (event.key === 'Escape' && _insightModal?.isConnected && _insightModal.classList.contains('is-open')) {
                dashboardInsightSetOpen(false);
            }
        };
        document.addEventListener('keydown', window.__rhDashInsightKey);

        function dashboardConfirm(options) {
            if (window.AdminConfirm && typeof window.AdminConfirm.request === 'function') {
                return window.AdminConfirm.request(options);
            }
            return Promise.resolve(confirm(options.message || options.title || 'Confirm action'));
        }

        // emailGuest: '1' / '0' from the "Email the guest a check-in confirmation" box (owner 2026-11-12, ticked by
        // default); carried into the "room not marked clean" retry so the choice is asked once.
        async function processCheckIn(bookingId, guestName, roomOverride, emailGuest) {
            let emailChoice = emailGuest === '0' ? '0' : '1';
            if (!roomOverride) {
                const checkOpt = {
                    label: 'Email the guest a check-in confirmation',
                    help: 'Untick to check in quietly: no check-in email goes to the guest.',
                    checked: true
                };
                const confirmOpts = {
                    title: 'Confirm guest check-in',
                    message: `Check in ${guestName}?`,
                    details: ['The booking status will be changed to checked-in.', 'This action will be recorded in the audit trail.'],
                    confirmText: 'Check In',
                    icon: 'fa-right-to-bracket',
                    tone: 'success',
                    check: checkOpt
                };
                if (window.AdminConfirm && typeof window.AdminConfirm.ask === 'function') {
                    const res = await window.AdminConfirm.ask(confirmOpts);
                    if (!res || !res.confirmed) return;
                    if (res.checkShown) emailChoice = res.checked ? '1' : '0';
                } else if (!(await dashboardConfirm(Object.assign({}, confirmOpts, { check: null })))) { // no box: sends as before
                    return;
                }
            }

            const actionButton = document.getElementById(`checkin-btn-${bookingId}`);
            if (window.ButtonLoader && actionButton) ButtonLoader.show(actionButton, {
                text: 'Checking in...'
            });
            if (window.AdminPageLoader) AdminPageLoader.show('Checking in guest...');

            const formData = new FormData();
            formData.append('action', 'checkin');
            formData.append('booking_id', bookingId);
            formData.append('csrf_token', _dashCsrf);
            if (roomOverride) formData.append('confirm_checkin_room_not_ready', '1');
            formData.append('email_guest', emailChoice);

            fetch('process-checkin.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        // Update UI
                        const statusBadge = document.getElementById(`status-${bookingId}`);
                        if (statusBadge) {
                            statusBadge.className = 'badge badge-checked-in';
                            statusBadge.textContent = 'Checked-in';
                        }

                        const button = document.getElementById(`checkin-btn-${bookingId}`);
                        if (button) {
                            button.outerHTML = `<button onclick="cancelCheckIn(${bookingId}, '${guestName.replace(/'/g, "\\'")}')" id="cancel-checkin-btn-${bookingId}" type="button" class="ck-btn ck-btn--sm"><i class="fas fa-rotate-left"></i> Undo check-in</button>`;
                        }

                        if (window.AdminPageLoader) AdminPageLoader.hide();
                        Alert.show(`${guestName} successfully checked in!` + (emailChoice === '0' ? ' No email sent (you chose not to).' : ''), 'success');
                    } else {
                        if (window.AdminPageLoader) AdminPageLoader.hide();
                        if (window.ButtonLoader && actionButton) ButtonLoader.hide(actionButton);
                        if (data.needs_confirm_room && !roomOverride) {
                            dashboardConfirm({ title: 'Room not marked clean', message: data.message, confirmText: 'Check in anyway', icon: 'fa-broom' })
                                .then(ok => { if (ok) processCheckIn(bookingId, guestName, true, emailChoice); });
                            return;
                        }
                        if (data.late_checkin_url) {
                            // Late arrival: open this booking's Late Check-In choices on Bookings (nothing was changed here).
                            dashboardConfirm({ title: 'Late arrival', message: data.message, confirmText: 'Open Late Check-In', icon: 'fa-right-to-bracket' })
                                .then(ok => { if (ok) window.location.href = String(data.late_checkin_url); });
                            return;
                        }
                        Alert.show('Error: ' + (data.message || 'Failed to check in guest'), 'error');
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    if (window.AdminPageLoader) AdminPageLoader.hide();
                    if (window.ButtonLoader && actionButton) ButtonLoader.hide(actionButton);
                    Alert.show('An error occurred during check-in', 'error');
                });
        }

        async function cancelCheckIn(bookingId, guestName) {
            const confirmed = await dashboardConfirm({
                title: 'Cancel check-in',
                message: `Cancel check-in for ${guestName}?`,
                details: ['The booking will be reverted to confirmed.', 'This action will be recorded in the audit trail.'],
                confirmText: 'Cancel Check-in',
                icon: 'fa-rotate-left',
                tone: 'warning'
            });
            if (!confirmed) return;

            const actionButton = document.getElementById(`cancel-checkin-btn-${bookingId}`);
            if (window.ButtonLoader && actionButton) ButtonLoader.show(actionButton, {
                text: 'Cancelling...'
            });
            if (window.AdminPageLoader) AdminPageLoader.show('Cancelling check-in...');

            const formData = new FormData();
            formData.append('action', 'cancel_checkin');
            formData.append('booking_id', bookingId);
            formData.append('csrf_token', _dashCsrf);

            fetch('process-checkin.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        const statusBadge = document.getElementById(`status-${bookingId}`);
                        if (statusBadge) {
                            statusBadge.className = 'badge badge-confirmed';
                            statusBadge.textContent = 'Confirmed';
                        }

                        const button = document.getElementById(`cancel-checkin-btn-${bookingId}`);
                        if (button) {
                            button.outerHTML = `<span class="ck-pill ck-pill--amber">Reverted</span>`;
                        }

                        if (window.AdminPageLoader) AdminPageLoader.hide();
                        Alert.show(`Check-in cancelled for ${guestName}.`, 'success');
                    } else {
                        if (window.AdminPageLoader) AdminPageLoader.hide();
                        if (window.ButtonLoader && actionButton) ButtonLoader.hide(actionButton);
                        Alert.show('Error: ' + (data.message || 'Failed to cancel check-in'), 'error');
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    if (window.AdminPageLoader) AdminPageLoader.hide();
                    if (window.ButtonLoader && actionButton) ButtonLoader.hide(actionButton);
                    Alert.show('An error occurred while cancelling check-in', 'error');
                });
        }
        // -------------------------------------------------------------------
        // Cockpit interactions: tabs, week-ahead day filter, takings readout, clock
        // -------------------------------------------------------------------
        (function () {
            'use strict';
            document.querySelectorAll('[data-ck-tabs]').forEach(function (panel) {
                const tabs = panel.querySelectorAll('[data-ck-tab]');
                tabs.forEach(function (tab) {
                    tab.addEventListener('click', function () {
                        tabs.forEach(function (t) {
                            const on = t === tab;
                            t.classList.toggle('is-active', on);
                            t.setAttribute('aria-selected', on ? 'true' : 'false');
                        });
                        panel.querySelectorAll('[data-ck-pane]').forEach(function (pane) {
                            pane.hidden = pane.dataset.ckPane !== tab.dataset.ckTab;
                            // A pane that started hidden could not be measured: refresh its pager(s) now it shows
                            // (only the lists on screen: the movements card keeps one list per period block).
                            if (pane.hidden) return;
                            pane.querySelectorAll('ul.ck-rows').forEach(function (list) {
                                if (typeof list.rhPagerRefresh === 'function' && list.getClientRects().length) list.rhPagerRefresh(false);
                            });
                        });
                    });
                });
            });

            // Movements card period switcher (owner 2026-11-25): the arrows rotate Today -> Tomorrow -> Next 7 days ->
            // Next 30 days and round again. Today shows the page's own worklists; the later periods show the rows
            // loaded for tomorrow to +30 days whose dates fall in the range. Counts come from the server per period.
            document.querySelectorAll('[data-ck-movements]').forEach(function (panel) {
                let periods = [];
                try { periods = JSON.parse(panel.dataset.ckMovements || '[]'); } catch (e) { periods = []; }
                if (!Array.isArray(periods) || periods.length < 2) return;
                const title = panel.querySelector('[data-ck-mv-title]');
                const name = panel.querySelector('[data-ck-mv-name]');
                const dates = panel.querySelector('[data-ck-mv-dates]');
                let at = 0;

                function filterBlock(block, p) {
                    const list = block.querySelector('ul.ck-rows');
                    const empty = block.querySelector('[data-ck-ahead-empty]');
                    const paged = !!(list && typeof list.rhPagerRefresh === 'function');
                    let shown = 0;
                    if (list) {
                        list.querySelectorAll(':scope > li[data-ck-from]').forEach(function (row) {
                            const on = (row.dataset.ckFrom || '') <= p.to && (row.dataset.ckTo || '') >= p.from;
                            if (on) { row.removeAttribute('data-filter-hidden'); shown++; } else { row.setAttribute('data-filter-hidden', '1'); }
                            if (!paged) row.hidden = !on;
                        });
                    }
                    // The empty message sits inside the list, so an empty period keeps the list, and the pager
                    // ("Showing 0 of 0") stays in its place (owner 2026-11-26).
                    if (empty) empty.hidden = shown > 0;
                    if (paged) list.rhPagerRefresh(true);
                    if (empty) {
                        const text = empty.querySelector('p');
                        if (text) text.textContent = (block.dataset.ckEmpty || 'Nothing') + ' ' + p.phrase + '.';
                    }
                }

                function show(i) {
                    at = (i % periods.length + periods.length) % periods.length;
                    const p = periods[at];
                    const isToday = at === 0;
                    panel.dataset.ckPeriod = p.key;
                    if (title) title.textContent = p.title;
                    if (name) name.textContent = p.name;
                    if (dates) dates.textContent = p.dates;
                    panel.querySelectorAll('[data-ck-counts]').forEach(function (c) {
                        let n = {};
                        try { n = JSON.parse(c.dataset.ckCounts || '{}'); } catch (e) { n = {}; }
                        c.textContent = String(typeof n[p.key] === 'number' ? n[p.key] : 0);
                    });
                    // Room service is live orders: its tab shows under Today only. It keeps its space (invisible, not
                    // removed) so the tab row never re-wraps and the card keeps one height.
                    let lost = false;
                    panel.querySelectorAll('[data-ck-tab][data-ck-today-only]').forEach(function (t) {
                        t.classList.toggle('ck-tab--off', !isToday);
                        t.setAttribute('aria-hidden', isToday ? 'false' : 'true');
                        t.tabIndex = isToday ? 0 : -1;
                        if (!isToday && t.classList.contains('is-active')) lost = true;
                    });
                    // Show the period's block first so the lists can be measured, then filter them.
                    panel.querySelectorAll('[data-ck-block]').forEach(function (block) {
                        block.hidden = (block.dataset.ckBlock === 'today') !== isToday;
                    });
                    if (!isToday) panel.querySelectorAll('[data-ck-block="ahead"]').forEach(function (block) { filterBlock(block, p); });
                    if (lost) {
                        const first = panel.querySelector('[data-ck-tab]:not([hidden]):not(.ck-tab--off)');
                        if (first) first.click();
                    } else if (isToday) {
                        const pane = panel.querySelector('[data-ck-pane]:not([hidden])');
                        if (pane) pane.querySelectorAll('ul.ck-rows').forEach(function (list) {
                            if (typeof list.rhPagerRefresh === 'function' && list.getClientRects().length) list.rhPagerRefresh(false);
                        });
                    }
                }

                panel.querySelectorAll('[data-ck-mv-step]').forEach(function (btn) {
                    btn.addEventListener('click', function () { show(at + (parseInt(btn.dataset.ckMvStep, 10) || 1)); });
                });
            });

            document.querySelectorAll('[data-ck-week]').forEach(function (week) {
                const rows = week.querySelectorAll('[data-ck-day-row]');
                const list = week.querySelector('ul.ck-rows');
                const empty = week.querySelector('[data-ck-day-empty]');
                const reset = week.querySelector('.ck-panel__tools [data-ck-day]');
                function filter(day) {
                    // Rows outside the day are flagged data-filter-hidden; the shared pager (if the list
                    // has one) then pages only the matching rows and shows their count.
                    const paged = !!(list && typeof list.rhPagerRefresh === 'function');
                    let shown = 0;
                    rows.forEach(function (row) {
                        const on = day === '' || row.dataset.ckDayRow === day;
                        if (on) {
                            row.removeAttribute('data-filter-hidden');
                            shown++;
                        } else {
                            row.setAttribute('data-filter-hidden', '1');
                        }
                        if (!paged) row.hidden = !on;
                    });
                    // The empty message is inside the list, so a day with nothing booked keeps the pager
                    // ("Showing 0 of 0") in its place (owner 2026-11-26).
                    if (empty) empty.hidden = shown > 0 || rows.length === 0;
                    if (paged) list.rhPagerRefresh(true);
                    week.querySelectorAll('.ck-days [data-ck-day]').forEach(function (b) {
                        b.classList.toggle('is-active', b.dataset.ckDay === day);
                    });
                    if (reset) reset.hidden = day === '';
                }
                week.querySelectorAll('[data-ck-day]').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        filter(btn.classList.contains('is-active') ? '' : btn.dataset.ckDay);
                    });
                });
            });

            document.querySelectorAll('.ck-money').forEach(function (box) {
                const label = box.querySelector('[data-ck-trend-label]');
                const value = box.querySelector('[data-ck-trend-value]');
                const cols = box.querySelectorAll('[data-ck-trend]');
                const bars = box.querySelector('.ck-bars');
                // The headline shows the 7-day total; a bar shows its day while pointed at, focused or tapped,
                // and leaving the bars puts the 7-day total back.
                const totalLabel = label ? label.textContent : '';
                const totalValue = value ? value.innerHTML : '';
                function reset() {
                    cols.forEach(function (c) { c.classList.remove('is-active'); });
                    if (label) label.textContent = totalLabel;
                    if (value) value.innerHTML = totalValue;
                }
                function showCol(col) {
                    cols.forEach(function (c) { c.classList.toggle('is-active', c === col); });
                    if (label) label.textContent = col.dataset.ckTrendDay;
                    if (value) value.textContent = col.dataset.ckTrend;
                }
                cols.forEach(function (col) {
                    function show() { showCol(col); }
                    col.addEventListener('mouseenter', show);
                    col.addEventListener('focus', show);
                    col.addEventListener('click', show);
                });
                if (bars) {
                    // A bar still focused (tapped or keyboard) keeps its day; otherwise back to the 7-day total.
                    bars.addEventListener('mouseleave', function () {
                        const f = document.activeElement;
                        if (f && bars.contains(f) && f.hasAttribute('data-ck-trend')) { showCol(f); } else { reset(); }
                    });
                    bars.addEventListener('focusout', function (e) { if (!bars.contains(e.relatedTarget)) reset(); });
                }
            });

            const clock = document.getElementById('ckClock');
            if (clock) {
                setInterval(function () {
                    const d = new Date();
                    clock.textContent = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
                }, 30000);
            }

            document.addEventListener('click', function (e) {
                document.querySelectorAll('.ck-menu[open]').forEach(function (m) {
                    if (!m.contains(e.target)) m.removeAttribute('open');
                });
            });
        })();

        // -------------------------------------------------------------------
        // System health: stays hidden unless something needs attention
        // -------------------------------------------------------------------
        (function () {
            'use strict';
            const box  = document.getElementById('sysHealthAlert');
            const list = document.getElementById('sysHealthIssues');
            if (!box || !list) return;
            const CHECK_SWEEP = <?php echo $mod_bookings ? 'true' : 'false'; ?>;
            const BACKUP_SHOWN = <?php echo !empty($bkBannerShown) ? 'true' : 'false'; ?>;
            const POLL_MS = 300000;

            function hoursSince(iso) {
                return Math.round((Date.now() - new Date(iso).getTime()) / 3600000);
            }

            async function check() {
                let d;
                try {
                    const res = await fetch('api/system-health.php', {
                        credentials: 'same-origin',
                        headers: { 'X-Requested-With': 'XMLHttpRequest' }
                    });
                    if (!res.ok) return;
                    d = await res.json();
                } catch (err) {
                    console.error('[SysHealth]', err);
                    return;
                }
                const issues = [];
                if (d.db !== 'ok') issues.push('The database is not responding.');
                if (!BACKUP_SHOWN) { // the banner at the top of the page already says it
                    const backupTail = ' If the system failed now, recent bookings could be lost. Ask an administrator to open Backups and press Run Backup Now.' +
                        (d.last_backup_error_at ? ' The last attempt failed on ' + d.last_backup_error_at + '.' : '');
                    if (!d.last_backup_at) {
                        issues.push('Your hotel data has not been backed up yet.' + backupTail);
                    } else if (d.last_backup_age_hours !== null && d.last_backup_age_hours >= 36) {
                        issues.push('Your hotel data has not been backed up for ' + Math.floor(d.last_backup_age_hours) + ' hours.' + backupTail);
                    }
                }
                if (d.disk_free_pct !== null && d.disk_free_pct <= 10) {
                    issues.push('Server disk space is low (' + d.disk_free_pct + '% free).');
                }
                if (CHECK_SWEEP && d.last_tentative_sweep_at && hoursSince(d.last_tentative_sweep_at) >= 25) {
                    issues.push('Unpaid booking holds have not been released for ' + hoursSince(d.last_tentative_sweep_at) + ' hours.');
                }
                list.innerHTML = '';
                issues.forEach(function (text) {
                    const li = document.createElement('li');
                    li.textContent = text;
                    list.appendChild(li);
                });
                box.hidden = issues.length === 0;
            }

            check();
            setInterval(check, POLL_MS);
        })();
    </script>

    <?php require_once 'includes/admin-footer.php'; ?>

