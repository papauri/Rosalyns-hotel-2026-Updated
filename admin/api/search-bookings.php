<?php

/**
 * API Endpoint: Search Bookings
 * Provides booking search/autocomplete functionality for payment-add.php
 */

// Enable error logging for debugging
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

require_once __DIR__ . '/api-init.php';
require_once __DIR__ . '/../includes/finance-schema.php';
require_once __DIR__ . '/../../includes/conference-pricing.php';
require_once __DIR__ . '/../../includes/booked-rate.php';

/** @var PDO $pdo */

requireApiAnyPermission(['payment_add', 'payments', 'edit_booking']); // edit_booking: Add charge (admin/charge-add.php)

// DIAGNOSTIC: Log to help identify the issue
error_log("search-bookings.php: Starting - Request: " . $_SERVER['REQUEST_URI']);

$conferenceFields = finance_conference_fields($pdo);

// DIAGNOSTIC: Verify PDO is available
if (!isset($pdo)) {
    error_log("search-bookings.php: ERROR - PDO not defined after including database.php");
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Database connection failed', 'debug' => 'PDO not defined', 'bookings' => []]);
    exit;
}
error_log("search-bookings.php: PDO loaded successfully");

header('Content-Type: application/json');

// Get request parameters
$type = $_GET['type'] ?? '';
$searchTerm = $_GET['q'] ?? '';
$recent = isset($_GET['recent']) ? (int)$_GET['recent'] : 0;

// Validate booking type
if (!in_array($type, ['room', 'conference', 'gym', 'event'], true)) {
    echo json_encode(['error' => 'Invalid booking type', 'bookings' => []]);
    exit;
}
// edit_booking alone (Add charge) searches room bookings only; conference / gym / event stay payment-only.
if ($type !== 'room') {
    requireApiAnyPermission(['payment_add', 'payments']);
}

try {
    $bookings = [];

    if ($type === 'room') {
        // Search room bookings
        if ($recent) {
            // Get recent bookings (last 30 days)
            $roomRecentSelect = "
                SELECT
                    b.id,
                    b.booking_reference,
                    b.guest_name,
                    b.guest_email,
                    b.number_of_guests,
                    b.adult_guests,
                    b.child_guests,
                    b.child_supplement_total,
                    b.check_in_date,
                    b.check_out_date,
                    b.total_amount, b.total_with_vat, b.vat_amount,
                    b.amount_paid,
                    b.amount_due,
                    b.guest_phone,
                    b.number_of_nights, b.package_total, b.rate_plan_discount, b.tourism_levy_amount, b.status,
                    b.occupancy_type, b.room_combination_id,
                    r.price_per_night AS rh_pp_night, r.price_single_occupancy AS rh_pp_single,
                    r.price_double_occupancy AS rh_pp_double, r.price_triple_occupancy AS rh_pp_triple,
                    r.name as room_name
                FROM bookings b
                LEFT JOIN rooms r ON b.room_id = r.id
                WHERE b.deleted_at IS NULL AND %s
                ORDER BY b.created_at DESC
                LIMIT 10
            ";
            $stmt = $pdo->prepare(sprintf($roomRecentSelect, 'b.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)'));
            $stmt->execute();
        } else {
            // Search by booking reference, guest name, or ID
            $searchTerm = '%' . $searchTerm . '%';
            $stmt = $pdo->prepare("
                SELECT
                    b.id,
                    b.booking_reference,
                    b.guest_name,
                    b.guest_email,
                    b.number_of_guests,
                    b.adult_guests,
                    b.child_guests,
                    b.child_supplement_total,
                    b.check_in_date,
                    b.check_out_date,
                    b.total_amount, b.total_with_vat, b.vat_amount,
                    b.amount_paid,
                    b.amount_due,
                    b.guest_phone,
                    b.number_of_nights, b.package_total, b.rate_plan_discount, b.tourism_levy_amount, b.status,
                    b.occupancy_type, b.room_combination_id,
                    r.price_per_night AS rh_pp_night, r.price_single_occupancy AS rh_pp_single,
                    r.price_double_occupancy AS rh_pp_double, r.price_triple_occupancy AS rh_pp_triple,
                    r.name as room_name
                FROM bookings b
                LEFT JOIN rooms r ON b.room_id = r.id
                WHERE b.deleted_at IS NULL AND (
                    b.booking_reference LIKE ?
                    OR b.guest_name LIKE ?
                    OR b.room_guest_name LIKE ?
                    OR b.id LIKE ?
                    OR b.guest_email LIKE ?
                    OR b.guest_phone LIKE ?
                )
                ORDER BY b.check_in_date DESC
                LIMIT 20
            ");
            $stmt->execute([$searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        }

        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($recent) {
            // Group bookings Ship B1 (owner 2026-11-17): rooms older than 30 days that still owe (the receivables rule,
            // rh_receivable_status_sql) are listed after the recent ones, so an old group's owing rooms can be paid.
            require_once __DIR__ . '/../includes/receivables.php';
            $olderStmt = $pdo->prepare(sprintf($roomRecentSelect,
                'b.created_at < DATE_SUB(NOW(), INTERVAL 30 DAY) AND b.amount_due > ? AND ' . rh_receivable_status_sql('room', 'b')));
            $olderStmt->execute([(float)BALANCE_TOLERANCE]);
            $bookings = array_merge($bookings, $olderStmt->fetchAll(PDO::FETCH_ASSOC));
        }
        // Group label (Ship B1): "Room x of N, group <lead ref>" for a room in a group (lead + rooms pointing at it, not
        // deleted; lead first, then by id - the order of the group room table).
        if ($bookings) {
            $gIds = array_map(static fn($r) => (int)$r['id'], $bookings);
            $gStmt = $pdo->prepare("
                SELECT b.id, lb.booking_reference AS group_lead_ref, COALESCE(NULLIF(b.primary_booking_id, 0), b.id) AS group_root,
                       (SELECT COUNT(*) FROM bookings g WHERE g.deleted_at IS NULL
                          AND (g.id = COALESCE(NULLIF(b.primary_booking_id, 0), b.id) OR g.primary_booking_id = COALESCE(NULLIF(b.primary_booking_id, 0), b.id))) AS group_size,
                       (SELECT COUNT(*) FROM bookings g WHERE g.deleted_at IS NULL
                          AND (g.id = COALESCE(NULLIF(b.primary_booking_id, 0), b.id)
                               OR (g.primary_booking_id = COALESCE(NULLIF(b.primary_booking_id, 0), b.id)
                                   AND b.id <> COALESCE(NULLIF(b.primary_booking_id, 0), b.id) AND g.id <= b.id))) AS group_pos
                FROM bookings b
                LEFT JOIN bookings lb ON lb.id = COALESCE(NULLIF(b.primary_booking_id, 0), b.id)
                WHERE b.id IN (" . implode(',', array_fill(0, count($gIds), '?')) . ")
            ");
            $gStmt->execute($gIds);
            $gInfo = [];
            foreach ($gStmt->fetchAll(PDO::FETCH_ASSOC) as $gr) {
                $gInfo[(int)$gr['id']] = $gr;
            }
            // The label names the group's effective lead (rh_booking_group_effective_lead: the lead, or the room that took
            // over from a cancelled lead); if that room is deleted, the first room not deleted (lead first, then by id).
            $gLeadRef = [];
            $gLeadSt = $pdo->prepare('SELECT id, booking_reference, deleted_at FROM bookings WHERE id = ? OR primary_booking_id = ? ORDER BY (id = ?) DESC, id');
            foreach ($gInfo as $gr) {
                $gRoot = (int)$gr['group_root'];
                if ($gRoot <= 0 || isset($gLeadRef[$gRoot]) || (int)$gr['group_size'] <= 1) {
                    continue;
                }
                $gLeadSt->execute([$gRoot, $gRoot, $gRoot]);
                $gMembers = $gLeadSt->fetchAll(PDO::FETCH_ASSOC);
                $gEff = function_exists('rh_booking_group_effective_lead') ? rh_booking_group_effective_lead($pdo, $gRoot) : $gRoot;
                $gPick = '';
                foreach ($gMembers as $gm) {
                    if ((int)$gm['id'] === $gEff && empty($gm['deleted_at'])) {
                        $gPick = (string)$gm['booking_reference'];
                        break;
                    }
                }
                if ($gPick === '') {
                    foreach ($gMembers as $gm) {
                        if (empty($gm['deleted_at'])) {
                            $gPick = (string)$gm['booking_reference'];
                            break;
                        }
                    }
                }
                $gLeadRef[$gRoot] = $gPick !== '' ? $gPick : (string)($gr['group_lead_ref'] ?? '');
            }
            foreach ($bookings as &$gb) {
                $gr = $gInfo[(int)$gb['id']] ?? null;
                $gSize = $gr ? (int)$gr['group_size'] : 1;
                $gb['group_size'] = $gSize;
                $gb['group_pos'] = $gr ? (int)$gr['group_pos'] : 1;
                $gb['group_lead_ref'] = $gr ? (string)($gLeadRef[(int)$gr['group_root']] ?? ($gr['group_lead_ref'] ?? '')) : '';
                $gb['group_label'] = $gSize > 1
                    ? 'Room ' . $gb['group_pos'] . ' of ' . $gSize . ', group ' . $gb['group_lead_ref']
                    : '';
            }
            unset($gb);
        }
    } elseif ($type === 'conference') {
        // Search conference bookings
        if ($recent) {
            // Get recent enquiries (last 30 days)
            $stmt = $pdo->prepare("
                SELECT
                    ci.id,
                    ci.{$conferenceFields['reference']} as enquiry_reference,
                    ci.{$conferenceFields['company']} as organization_name,
                    ci.{$conferenceFields['contact_name']} as contact_name,
                    ci.{$conferenceFields['email']} as contact_email,
                    ci.{$conferenceFields['start_date']} as start_date,
                    ci.{$conferenceFields['end_date']} as end_date,
                    ci.total_amount,
                    ci.total_with_vat,
                    ci.vat_amount,
                    ci.amount_paid,
                    ci.amount_due,
                    ci.{$conferenceFields['phone']} as contact_phone
                FROM conference_inquiries ci
                WHERE ci.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                ORDER BY ci.created_at DESC
                LIMIT 10
            ");
            $stmt->execute();
        } else {
            // Search by enquiry reference, organization, contact name, or ID
            $searchTerm = '%' . $searchTerm . '%';
            $stmt = $pdo->prepare("
                SELECT
                    ci.id,
                    ci.{$conferenceFields['reference']} as enquiry_reference,
                    ci.{$conferenceFields['company']} as organization_name,
                    ci.{$conferenceFields['contact_name']} as contact_name,
                    ci.{$conferenceFields['email']} as contact_email,
                    ci.{$conferenceFields['start_date']} as start_date,
                    ci.{$conferenceFields['end_date']} as end_date,
                    ci.total_amount,
                    ci.total_with_vat,
                    ci.vat_amount,
                    ci.amount_paid,
                    ci.amount_due,
                    ci.{$conferenceFields['phone']} as contact_phone
                FROM conference_inquiries ci
                WHERE (
                    ci.{$conferenceFields['reference']} LIKE ?
                    OR ci.{$conferenceFields['company']} LIKE ?
                    OR ci.{$conferenceFields['contact_name']} LIKE ?
                    OR ci.id LIKE ?
                    OR ci.{$conferenceFields['email']} LIKE ?
                    OR ci.{$conferenceFields['phone']} LIKE ?
                )
                ORDER BY ci.{$conferenceFields['start_date']} DESC
                LIMIT 20
            ");
            $stmt->execute([$searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        }

        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($type === 'gym' || $type === 'event') {
        // Gym & event receivable accounts share the same shape. The grand total
        // shown to the collector is the gross invoiced amount (amount_paid +
        // amount_due), computed client-side; here we return the raw figures.
        $tbl = $type === 'gym' ? 'gym_inquiries' : 'event_inquiries';
        // gym inquiries carry a preferred_date; event inquiries have no event-date
        // column of their own (the date lives on the linked events row), so fall
        // back to the enquiry created date for the display range.
        $dateCol = $type === 'gym' ? 'preferred_date' : 'created_at';
        $baseCols = "id,
                     reference_number AS enquiry_reference,
                     name AS organization_name,
                     name AS contact_name,
                     email AS contact_email,
                     {$dateCol} AS start_date,
                     {$dateCol} AS end_date,
                     total_amount,
                     total_with_vat,
                     amount_paid,
                     amount_due,
                     phone AS contact_phone";
        if ($recent) {
            $stmt = $pdo->prepare("SELECT {$baseCols} FROM {$tbl}
                                   WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                                   ORDER BY created_at DESC LIMIT 10");
            $stmt->execute();
        } else {
            $like = '%' . $searchTerm . '%';
            $stmt = $pdo->prepare("SELECT {$baseCols} FROM {$tbl}
                                   WHERE (reference_number LIKE ? OR name LIKE ? OR id LIKE ? OR email LIKE ? OR phone LIKE ?)
                                   ORDER BY created_at DESC LIMIT 20");
            $stmt->execute([$like, $like, $like, $like, $like]);
        }
        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Company pays later: who owes each room booking (one batch: Payments > Add Payment asks "Paid by" on an on-account booking).
    $billSplits = [];
    if ($type === 'room' && $bookings && is_file(__DIR__ . '/../../includes/billing-accounts.php')) {
        require_once __DIR__ . '/../../includes/billing-accounts.php';
        if (rh_billing_ready($pdo)) {
            $sbIds = array_map(static fn($r) => (int)$r['id'], $bookings);
            $sbSt = $pdo->prepare('SELECT * FROM bookings WHERE id IN (' . implode(',', array_fill(0, count($sbIds), '?')) . ')');
            $sbSt->execute($sbIds);
            $billSplits = rh_billing_splits_for_rows($pdo, $sbSt->fetchAll(PDO::FETCH_ASSOC));
        }
    }

    // Whole-group payment (owner 2026-11-13): rooms in each booking's group, so Add Payment asks "This room only /
    // Whole group" for a group only (one query; a single booking never runs the group check).
    $groupRooms = [];
    if ($type === 'room' && $bookings && is_file(__DIR__ . '/../includes/group-payment.php')) {
        require_once __DIR__ . '/../includes/group-payment.php';
        $groupRooms = rh_group_pay_counts($pdo, array_map(static fn($r) => (int)$r['id'], $bookings));
    }
    // Group booking icon (owner 2026-12-06): 'grp' = {root, rooms, lead_ref, is_lead} or null (admin/includes/group-icon.php).
    if ($type === 'room' && $bookings) {
        if (is_file(__DIR__ . '/../includes/group-icon.php')) { require_once __DIR__ . '/../includes/group-icon.php'; }
        $grpIcons = (function_exists('rh_group_info_batch') ? rh_group_info_batch($pdo, array_map(static fn($r) => (int)$r['id'], $bookings)) : []);
        foreach ($bookings as &$grpRow) {
            $grpRow['grp'] = $grpIcons[(int)$grpRow['id']] ?? null;
        }
        unset($grpRow);
    }

    // Format dates for display
    foreach ($bookings as &$booking) {
        if ($type === 'room') {
            $booking['group_rooms'] = (int)($groupRooms[(int)$booking['id']] ?? 1);
            $sp = $billSplits[(int)$booking['id']] ?? null;
            $booking['on_account'] = !empty($sp['on_account']);
            $booking['company_name'] = $booking['on_account'] ? (string)$sp['name'] : '';
            $booking['company_due'] = $booking['on_account'] ? (float)$sp['company_due'] : 0.0;
            $booking['guest_due'] = $booking['on_account'] ? (float)$sp['guest_due'] : 0.0;
        }
        if ($type === 'room') {
            // The nightly price this booking was MADE at x nights (owner 2026-11-09), with today's price note for staff.
            $br = rh_booked_rate_line($booking, rh_room_today_price_lookup($pdo, $booking)['price']);
            $booking['booked_rate'] = $br['ok'] ? ['text' => $br['text'], 'compact' => $br['compact'], 'today_text' => $br['today_text']] : null;
            unset($booking['rh_pp_night'], $booking['rh_pp_single'], $booking['rh_pp_double'], $booking['rh_pp_triple'],
                $booking['package_total'], $booking['rate_plan_discount'], $booking['room_combination_id'], $booking['occupancy_type']);
        }
        if (isset($booking['check_in_date'])) {
            $booking['check_in_date'] = date('M j, Y', strtotime($booking['check_in_date']));
        }
        if (isset($booking['check_out_date'])) {
            $booking['check_out_date'] = date('M j, Y', strtotime($booking['check_out_date']));
        }
        if (isset($booking['start_date'])) {
            $booking['start_date'] = date('M j, Y', strtotime($booking['start_date']));
        }
        if (isset($booking['end_date'])) {
            $booking['end_date'] = date('M j, Y', strtotime($booking['end_date']));
        }
        // Ensure numeric values
        // Room bookings: "Total" is the full amount (room + VAT + levy), owner 2026-10-23.
        // Conference: gross via rh_conf_gross (the stored total_amount is the quote base).
        if ($type === 'conference') {
            $booking['total_amount'] = rh_conf_gross($booking);
        } else {
            $booking['total_amount'] = ($type === 'room') ? rh_booking_full_total($booking) : (float)($booking['total_amount'] ?? 0);
        }
        $booking['amount_paid'] = (float)($booking['amount_paid'] ?? 0);
        $booking['amount_due'] = (float)($booking['amount_due'] ?? 0);
        if (isset($booking['number_of_guests'])) {
            $booking['number_of_guests'] = (int)$booking['number_of_guests'];
            $booking['child_guests'] = (int)($booking['child_guests'] ?? 0);
            $booking['adult_guests'] = (int)($booking['adult_guests'] ?? max(1, $booking['number_of_guests'] - $booking['child_guests']));
            $booking['child_supplement_total'] = (float)($booking['child_supplement_total'] ?? 0);
        }
    }

    echo json_encode(['success' => true, 'bookings' => $bookings]);
} catch (PDOException $e) {
    error_log("Search Bookings API Error: " . $e->getMessage());
    echo json_encode(['error' => 'Database error', 'bookings' => []]);
}

