<?php
// Include admin initialization (PHP-only, no HTML output)
require_once 'admin-init.php';
require_once 'includes/finance-schema.php';
require_once __DIR__ . '/includes/finance-account-sync.php';
require_once __DIR__ . '/../includes/booked-rate.php';
require_once __DIR__ . '/includes/finance-refunds.php'; // rh_pay_row_state: a payment row says Received + the bill's position

$user = [
    'id' => $_SESSION['admin_user_id'],
    'username' => $_SESSION['admin_username'],
    'role' => $_SESSION['admin_role'],
    'full_name' => $_SESSION['admin_full_name']
];
$site_name = getSetting('site_name');
$currency_symbol = getSetting('currency_symbol');
$conferenceFields = finance_conference_fields($pdo);
$paymentTransactionColumn = finance_payment_transaction_column($pdo);

// Get payment ID
$paymentId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$paymentId) {
    $_SESSION['alert'] = ['type' => 'error', 'message' => 'Payment ID is required'];
    header('Location: payments.php');
    exit;
}

// Get payment details
$stmt = $pdo->prepare("
    SELECT
        p.*,
        CASE
            WHEN p.booking_type = 'room' THEN CONCAT(b.guest_name, ' (', b.booking_reference, ')')
            WHEN p.booking_type = 'conference' THEN CONCAT(ci.{$conferenceFields['company']}, ' (', ci.{$conferenceFields['reference']}, ')')
            WHEN p.booking_type = 'restaurant' THEN CONCAT('Restaurant order ', so.reference, COALESCE(CONCAT(' - ', NULLIF(so.customer_name, '')), ''))
            ELSE 'Unknown'
        END as booking_description,
        CASE
            WHEN p.booking_type = 'room' THEN b.booking_reference
            WHEN p.booking_type = 'conference' THEN ci.{$conferenceFields['reference']}
            WHEN p.booking_type = 'restaurant' THEN so.reference
            ELSE NULL
        END as booking_reference,
        CASE
            WHEN p.booking_type = 'room' THEN b.guest_name
            WHEN p.booking_type = 'conference' THEN ci.{$conferenceFields['contact_name']}
            WHEN p.booking_type = 'restaurant' THEN so.customer_name
            ELSE NULL
        END as customer_name,
        CASE
            WHEN p.booking_type = 'room' THEN b.guest_email
            WHEN p.booking_type = 'conference' THEN ci.{$conferenceFields['email']}
            ELSE NULL
        END as customer_email,
        CASE
            WHEN p.booking_type = 'room' THEN b.guest_phone
            WHEN p.booking_type = 'conference' THEN ci.{$conferenceFields['phone']}
            ELSE NULL
        END as customer_phone,
        p.{$paymentTransactionColumn} as transaction_reference_value,
        -- The account's bill position for the status words (rh_pay_row_state): same columns as the Payments list.
        " . rh_pay_row_account_cols_sql() . "
    FROM payments p
    LEFT JOIN bookings b ON p.booking_type = 'room' AND p.booking_id = b.id
    LEFT JOIN conference_inquiries ci ON p.booking_type = 'conference' AND p.booking_id = ci.id
    LEFT JOIN stock_orders so ON p.booking_type = 'restaurant' AND p.booking_id = so.id
    LEFT JOIN gym_inquiries gi ON p.booking_type = 'gym' AND p.booking_id = gi.id
    LEFT JOIN event_inquiries ei ON p.booking_type = 'event' AND p.booking_id = ei.id
    WHERE p.id = ? AND p.deleted_at IS NULL
");
$stmt->execute([$paymentId]);
$payment = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$payment) {
    $_SESSION['alert'] = ['type' => 'info', 'message' => 'Payment not found. It may have been deleted or does not exist.'];
    header('Location: payments.php');
    exit;
}

// ── Settle refund: pending -> processing -> completed / failed ───────────────────
// The only way a refund row changes state. Locks the refund row, validates the
// transition, then resyncs the original payment's status and the account balance
// (room folio, conference/gym/event snapshot, restaurant order) in the SAME transaction.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'settle_refund') {
    $settleBack = 'payment-details.php?id=' . $paymentId;
    $settlePermKey = isset(getAllPermissions()['refund_payment']) ? 'refund_payment' : 'payment_add';
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'Security token invalid. Refresh and try again.'];
    } elseif (!hasPermission((int)$user['id'], $settlePermKey)) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'You do not have permission to settle refunds.'];
    } else {
        $targetStatus = (string)($_POST['new_refund_status'] ?? '');
        $settleNote   = trim((string)($_POST['settle_notes'] ?? ''));
        try {
            if (!in_array($targetStatus, ['processing', 'completed', 'failed'], true)) {
                throw new Exception('Choose a valid refund status.');
            }
            // Shared with the POS "Settle refund": locks stock_orders -> original payment -> refund row, validates
            // the move, stamps the settler as recorded_by and resyncs the original / account / order.
            $settled = rh_settle_refund_row($pdo, $paymentId, $targetStatus, (int)$user['id'], $settleNote);
            $from = $settled['from'];
            $refundRow = ['payment_reference' => $settled['reference'], 'amt' => $settled['amount']];

            rh_log_event('payment-details', 'info', 'Refund settled', [
                'refund_id' => $paymentId, 'from' => $from, 'to' => $targetStatus,
                'amount' => (float)$refundRow['amt'], 'by' => $user['username'] ?? null,
            ]);
            $_SESSION['alert'] = ['type' => 'success', 'message' => 'Refund ' . htmlspecialchars((string)$refundRow['payment_reference'], ENT_QUOTES, 'UTF-8') . ' is now ' . htmlspecialchars((string)$targetStatus, ENT_QUOTES, 'UTF-8') . '.'];
        } catch (Throwable $settleEx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['alert'] = ['type' => 'error', 'message' => 'Could not settle the refund: ' . htmlspecialchars($settleEx->getMessage(), ENT_QUOTES, 'UTF-8')];
        }
    }
    header('Location: ' . $settleBack);
    exit;
}

// ── Edit payment (owner 2026-11-12): correct a payment already taken, with a reason ───────
// payment_edit (administrators only) is checked here AND inside rh_payment_edit_apply(). One transaction with the
// booking locked; documents, emails and logs follow after the commit (admin/includes/payment-edit.php).
require_once __DIR__ . '/includes/payment-edit.php';
$pdCanEditPayment = hasPermission((int)$user['id'], 'payment_edit');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_payment') {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'Security token invalid. Refresh and try again.'];
        header('Location: payment-details.php?id=' . $paymentId);
        exit;
    }
    if (!$pdCanEditPayment) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'You do not have permission to edit payments (Edit payments).'];
        header('Location: payment-details.php?id=' . $paymentId);
        exit;
    }
    try {
        $editRes = rh_payment_edit_apply($pdo, $paymentId, [
            'amount'                => (string)($_POST['edit_amount'] ?? ''),
            'payment_method'        => (string)($_POST['edit_method'] ?? ''),
            'payment_date'          => (string)($_POST['edit_date'] ?? ''),
            'transaction_reference' => (string)($_POST['edit_reference'] ?? ''),
            'notes'                 => (string)($_POST['edit_notes'] ?? ''),
            'reason'                => (string)($_POST['edit_reason'] ?? ''),
        ], $user);
        $editNotice = rh_payment_edit_after($pdo, $editRes, !empty($_POST['edit_email_guest']), $user);
        $editCur = (string)getSetting('currency_symbol', 'MWK');
        $_SESSION['alert'] = ['type' => 'success', 'message' => htmlspecialchars('Payment ' . $editRes['payment_reference'] . ' updated: '
            . rh_payment_edit_change_text($editRes['changes'], $editCur) . '. The booking now owes ' . $editCur . ' ' . number_format((float)$editRes['due_after'], 2) . '.'
            . $editNotice, ENT_QUOTES, 'UTF-8')];
    } catch (Throwable $editEx) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'The payment was not changed: ' . htmlspecialchars($editEx->getMessage(), ENT_QUOTES, 'UTF-8')];
        header('Location: payment-details.php?id=' . $paymentId . '&edit=1');
        exit;
    }
    header('Location: payment-details.php?id=' . $paymentId);
    exit;
}

// Get booking details
$bookingDetails = null;
if ($payment['booking_type'] === 'room') {
    $bookingStmt = $pdo->prepare("
        SELECT
            b.*,
            r.name as room_name,
            r.price_per_night
        FROM bookings b
        LEFT JOIN rooms r ON b.room_id = r.id
        WHERE b.id = ?
    ");
    $bookingStmt->execute([$payment['booking_id']]);
    $booking = $bookingStmt->fetch(PDO::FETCH_ASSOC);

    if ($booking) {
        $bookingDetails = [
            'type' => 'room',
            'id' => (int)$booking['id'],
            'reference' => $booking['booking_reference'],
            'room' => [
                'id' => (int)$booking['room_id'],
                'name' => $booking['room_name'],
                'price_per_night' => (float)$booking['price_per_night']
            ],
            'guest' => [
                'name' => $booking['guest_name'],
                'email' => $booking['guest_email'],
                'phone' => $booking['guest_phone']
            ],
            'dates' => [
                'check_in' => $booking['check_in_date'],
                'check_out' => $booking['check_out_date'],
                'nights' => (int)$booking['number_of_nights']
            ],
            'amounts' => [
                'total_amount' => (float)$booking['total_amount'],
                'amount_paid' => (float)$booking['amount_paid'],
                'amount_due' => (float)$booking['amount_due'],
                'vat_rate' => (float)$booking['vat_rate'],
                'vat_amount' => (float)$booking['vat_amount'],
                'total_with_vat' => (float)$booking['total_with_vat']
            ],
            'status' => $booking['status'],
            // The nightly price this booking was MADE at x nights (owner 2026-11-09), never today's price.
            'booked_rate' => rh_booked_rate_for_booking($pdo, (int)$booking['id'])
        ];
    }
} elseif ($payment['booking_type'] === 'conference') {
    $confStmt = $pdo->prepare("SELECT * FROM conference_inquiries WHERE id = ?");
    $confStmt->execute([$payment['booking_id']]);
    $enquiry = $confStmt->fetch(PDO::FETCH_ASSOC);

    if ($enquiry) {
        $bookingDetails = [
            'type' => 'conference',
            'id' => (int)$enquiry['id'],
            'reference' => $enquiry[$conferenceFields['reference']] ?? '',
            'organization' => [
                'name' => $enquiry[$conferenceFields['company']] ?? '',
                'contact_person' => $enquiry[$conferenceFields['contact_name']] ?? '',
                'email' => $enquiry[$conferenceFields['email']] ?? '',
                'phone' => $enquiry[$conferenceFields['phone']] ?? ''
            ],
            'event' => [
                'type' => $enquiry['event_type'],
                'start_date' => $enquiry[$conferenceFields['start_date']] ?? null,
                'end_date' => $enquiry[$conferenceFields['end_date']] ?? null,
                'expected_attendees' => (int)($enquiry[$conferenceFields['expected_attendees']] ?? 0)
            ],
            'amounts' => [
                'total_amount' => (float)$enquiry['total_amount'],
                'amount_paid' => (float)$enquiry['amount_paid'],
                'amount_due' => (float)$enquiry['amount_due'],
                'vat_rate' => (float)$enquiry['vat_rate'],
                'vat_amount' => (float)$enquiry['vat_amount'],
                'total_with_vat' => (float)$enquiry['total_with_vat'],
                'deposit_required' => (float)$enquiry['deposit_required'],
                'deposit_amount' => (float)$enquiry['deposit_amount'],
                'deposit_paid' => (float)$enquiry['deposit_paid']
            ],
            'status' => $enquiry['status']
        ];
    }
} elseif ($payment['booking_type'] === 'restaurant') {
    $orderStmt = $pdo->prepare("SELECT * FROM stock_orders WHERE id = ?");
    $orderStmt->execute([$payment['booking_id']]);
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

    if ($order) {
        $bookingDetails = [
            'type' => 'restaurant',
            'id' => (int)$order['id'],
            'reference' => $order['reference'],
            'customer' => [
                'name' => $order['customer_name'] ?: 'Walk-in / POS',
                'table_number' => $order['table_number'] ?? '',
            ],
            'amounts' => [
                'total_amount' => (float)$order['total_amount'],
                'amount_paid' => $order['status'] === 'paid' ? (float)$order['total_amount'] : 0.0,
                'amount_due' => $order['status'] === 'paid' ? 0.0 : (float)$order['total_amount'],
                'total_cost' => (float)$order['total_cost'],
            ],
            'status' => $order['status']
        ];
    }
} elseif ($payment['booking_type'] === 'gym') {
    try {
        $gymStmt = $pdo->prepare("SELECT * FROM gym_inquiries WHERE id = ?");
        $gymStmt->execute([$payment['booking_id']]);
        if ($gi = $gymStmt->fetch(PDO::FETCH_ASSOC)) {
            $bookingDetails = [
                'type' => 'gym',
                'id' => (int)$gi['id'],
                'reference' => $gi['reference_number'],
                'person' => [
                    'label' => 'Member',
                    'name' => $gi['name'],
                    'email' => $gi['email'],
                    'phone' => $gi['phone'],
                ],
                'detail_rows' => array_filter([
                    'Membership' => $gi['membership_type'] ?: null,
                ]),
                'amounts' => [
                    'total_amount' => (float)($gi['total_amount'] ?? 0),
                    'amount_paid' => (float)($gi['amount_paid'] ?? 0),
                    'amount_due' => (float)($gi['amount_due'] ?? 0),
                    'vat_rate' => (float)($gi['vat_rate'] ?? 0),
                    'vat_amount' => (float)($gi['vat_amount'] ?? 0),
                ],
                'status' => $gi['status']
            ];
        }
    } catch (Throwable $e) { /* table pending — card simply not shown */ }
} elseif ($payment['booking_type'] === 'event') {
    try {
        $evStmt = $pdo->prepare("SELECT ei.*, e.title AS event_title, e.event_date FROM event_inquiries ei LEFT JOIN events e ON e.id = ei.event_id WHERE ei.id = ?");
        $evStmt->execute([$payment['booking_id']]);
        if ($ei = $evStmt->fetch(PDO::FETCH_ASSOC)) {
            $bookingDetails = [
                'type' => 'event',
                'id' => (int)$ei['id'],
                'reference' => $ei['reference_number'],
                'person' => [
                    'label' => 'Attendee',
                    'name' => $ei['name'],
                    'email' => $ei['email'],
                    'phone' => $ei['phone'],
                ],
                'detail_rows' => array_filter([
                    'Event' => $ei['event_title'] ?: null,
                    'Event Date' => !empty($ei['event_date']) ? date('M j, Y', strtotime($ei['event_date'])) : null,
                    'Attendees' => (int)($ei['guests'] ?? 0) ?: null,
                ]),
                'amounts' => [
                    'total_amount' => (float)($ei['total_amount'] ?? 0),
                    'amount_paid' => (float)($ei['amount_paid'] ?? 0),
                    'amount_due' => (float)($ei['amount_due'] ?? 0),
                    'vat_rate' => (float)($ei['vat_rate'] ?? 0),
                    'vat_amount' => (float)($ei['vat_amount'] ?? 0),
                ],
                'status' => $ei['status']
            ];
        }
    } catch (Throwable $e) { /* table pending — card simply not shown */ }
}

// Get other payments for this booking
$otherPaymentsStmt = $pdo->prepare("
    SELECT * FROM payments
    WHERE booking_type = ? AND booking_id = ? AND id != ? AND deleted_at IS NULL
    ORDER BY payment_date DESC, created_at DESC
");
$otherPaymentsStmt->execute([$payment['booking_type'], $payment['booking_id'], $paymentId]);
$otherPayments = $otherPaymentsStmt->fetchAll(PDO::FETCH_ASSOC);

// Payment summary for this account — canonical net-paid rule (originals incl. refunded /
// partially refunded, minus completed + processing refunds) and the account's GROSS bill.
$paymentSummaryStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN payment_status = 'pending' AND COALESCE(payment_type, '') != 'refund' THEN total_amount ELSE 0 END), 0) as pending_amount,
        COUNT(CASE WHEN payment_status IN ('completed', 'paid', 'refunded', 'partially_refunded') AND COALESCE(payment_type, '') != 'refund' THEN 1 END) as completed_payments,
        COUNT(CASE WHEN payment_status = 'pending' AND COALESCE(payment_type, '') != 'refund' THEN 1 END) as pending_payments
    FROM payments
    WHERE booking_type = ? AND booking_id = ? AND deleted_at IS NULL
");
$paymentSummaryStmt->execute([$payment['booking_type'], $payment['booking_id']]);
$paymentSummary = $paymentSummaryStmt->fetch(PDO::FETCH_ASSOC);
$paymentSummary['total_paid'] = rh_sum_account_paid($pdo, (string)$payment['booking_type'], (int)$payment['booking_id']);

// Account bill (gross): room = folio grand total; conference/gym/event = locked gross
// (a cancelled account's bill is void); restaurant = order total.
$bookingTotalAmount = 0.0;
if ($payment['booking_type'] === 'room') {
    $folioForTotal = getBookingFolioSummary((int)$payment['booking_id']);
    $bookingTotalAmount = (float)($folioForTotal['grand_total'] ?? 0);
} elseif (in_array($payment['booking_type'], ['conference', 'gym', 'event'], true)) {
    $acctTables = ['conference' => 'conference_inquiries', 'gym' => 'gym_inquiries', 'event' => 'event_inquiries'];
    $acctStmt = $pdo->prepare("SELECT status, total_amount, total_with_vat FROM {$acctTables[$payment['booking_type']]} WHERE id = ?");
    $acctStmt->execute([$payment['booking_id']]);
    if ($acctRow = $acctStmt->fetch(PDO::FETCH_ASSOC)) {
        $bookingTotalAmount = ((string)$acctRow['status'] === 'cancelled') ? 0.0 : rh_account_gross_total($acctRow);
    }
} elseif ($bookingDetails && isset($bookingDetails['amounts']['total_amount'])) {
    $bookingTotalAmount = (float)$bookingDetails['amounts']['total_amount'];
}

// Calculate due amount (within BALANCE_TOLERANCE counts as settled)
$dueAmount = $bookingTotalAmount - $paymentSummary['total_paid'];
if ($dueAmount <= BALANCE_TOLERANCE) {
    $dueAmount = 0.0;
}

// "How this total is worked out" popup (room accounts only; same stored figures as the booking total).
$pd_total_info = '';
if ($payment['booking_type'] === 'room' && !empty($booking) && is_array($booking) && !empty($folioForTotal) && !isset($folioForTotal['error'])) {
    $pd_total_info = rh_booking_total_info_btn($booking, [
        'currency' => (string)($currency_symbol ?? ''),
        'folio' => array_merge($folioForTotal, [
            'amount_paid' => (float)$paymentSummary['total_paid'],
            'balance_due' => $dueAmount,
            'credit' => max(0.0, (float)$paymentSummary['total_paid'] - $bookingTotalAmount),
        ]),
    ]);
}

// Refunds issued AGAINST this specific payment (when this is the original)
$refundsAgainstStmt = $pdo->prepare("
    SELECT id, payment_reference, payment_date, refund_amount, refund_reason, refund_status, refund_notes, total_amount, created_at, payment_method
    FROM payments
    WHERE original_payment_id = ? AND payment_type = 'refund' AND deleted_at IS NULL
    ORDER BY created_at DESC
");
$refundsAgainstStmt->execute([$paymentId]);
$refundsAgainst = $refundsAgainstStmt->fetchAll(PDO::FETCH_ASSOC);
// Refunded = completed + processing refunds only (the canonical net-paid rule); a pending refund is not money out yet
// and is shown on its own line.
$totalRefundedHere = 0.0;
$pendingRefundHere = 0.0;
foreach ($refundsAgainst as $r) {
    if (in_array($r['refund_status'], ['completed', 'processing'], true)) {
        $totalRefundedHere += (float)($r['refund_amount'] ?: $r['total_amount']);
    } elseif (($r['refund_status'] ?? '') === 'pending') {
        $pendingRefundHere += (float)($r['refund_amount'] ?: $r['total_amount']);
    }
}
$totalRefundedHere = round($totalRefundedHere, 2);
$pendingRefundHere = round($pendingRefundHere, 2);

// If THIS payment is itself a refund, fetch the original
$originalPayment = null;
if (($payment['payment_type'] ?? '') === 'refund' && !empty($payment['original_payment_id'])) {
    $opStmt = $pdo->prepare("SELECT id, payment_reference, payment_date, total_amount, payment_method, payment_status FROM payments WHERE id = ? AND deleted_at IS NULL");
    $opStmt->execute([(int)$payment['original_payment_id']]);
    $originalPayment = $opStmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Edit payment dialog: what it may do for this row (the server re-checks everything under the booking lock).
if (!function_exists('rh_billing_payment_is_company_leg')) {
    require_once __DIR__ . '/../includes/billing-accounts.php';
}

// Who received it, who paid (company on account or the guest), the group it belongs to and the credit note it is
// linked to (read-only, shown in the Payment panel).
$pdReceivedBy = '';
if ((int)($payment['recorded_by'] ?? 0) > 0) {
    $rbSt = $pdo->prepare("SELECT COALESCE(NULLIF(full_name, ''), username) FROM admin_users WHERE id = ?");
    $rbSt->execute([(int)$payment['recorded_by']]);
    $pdReceivedBy = (string)($rbSt->fetchColumn() ?: '');
}
if ($pdReceivedBy === '') {
    $pdReceivedBy = trim((string)($payment['processed_by'] ?? ''));
}
$pdCompanyLeg = rh_billing_payment_is_company_leg($pdo, (int)($payment['id'] ?? 0));
$pdPaidBy = '';
if (($payment['payment_type'] ?? '') !== 'refund') {
    $pdPaidBy = $pdCompanyLeg ? 'The company (on account)' : trim((string)($payment['customer_name'] ?? ''));
}
$pdGroup = null;
if ($payment['booking_type'] === 'room' && (int)($payment['booking_id'] ?? 0) > 0) {
    try {
        $gSt = $pdo->prepare("SELECT p.id, p.booking_reference,
                (SELECT COUNT(*) FROM bookings g WHERE (g.id = p.id OR g.primary_booking_id = p.id) AND g.deleted_at IS NULL) AS rooms
            FROM bookings b JOIN bookings p ON p.id = COALESCE(NULLIF(b.primary_booking_id, 0), b.id) WHERE b.id = ?");
        $gSt->execute([(int)$payment['booking_id']]);
        $gRow = $gSt->fetch(PDO::FETCH_ASSOC);
        if ($gRow && (int)$gRow['rooms'] > 1) {
            $pdGroup = ['id' => (int)$gRow['id'], 'ref' => (string)$gRow['booking_reference'], 'rooms' => (int)$gRow['rooms']];
        }
    } catch (Throwable $gEx) {
        $pdGroup = null;
    }
}
$pdCreditNote = null;
if ((int)($payment['credit_note_id'] ?? 0) > 0) {
    $cnSt = $pdo->prepare("SELECT id, credit_note_number, status FROM credit_notes WHERE id = ?");
    $cnSt->execute([(int)$payment['credit_note_id']]);
    $pdCreditNote = $cnSt->fetch(PDO::FETCH_ASSOC) ?: null;
}
$pdEditRefusal = rh_payment_edit_refusal($payment + ['_company_leg' => $pdCompanyLeg]);
if ($pdEditRefusal === null && !empty($booking) && in_array((string)($booking['status'] ?? ''), ['cancelled', 'no-show', 'expired'], true)) {
    $pdEditRefusal = 'The booking is ' . $booking['status'] . '.';
}
$pdEdit = null;
if ($pdCanEditPayment && $pdEditRefusal === null && !empty($booking)) {
    $pdEditTotal = round((float)$payment['total_amount'], 2);
    $pdEdit = [
        'total'        => $pdEditTotal,
        'refunded'     => rh_payment_edit_refunded_from($pdo, $paymentId),
        // What the booking owed before this payment (stored figures; the save re-derives them from the ledger).
        'owed_without' => round((float)($booking['amount_due'] ?? 0) - (float)($booking['credit_balance'] ?? 0) + $pdEditTotal, 2),
        'date'         => substr((string)$payment['payment_date'], 0, 10),
        'method'       => (string)$payment['payment_method'],
        'reference'    => (string)($payment['transaction_reference_value'] ?? ''),
        'notes'        => (string)($payment['notes'] ?? ''),
        'type'         => (string)($payment['payment_type'] ?? ''),
        'receipt'      => (string)($payment['receipt_number'] ?? ''),
        'email'        => (string)($booking['guest_email'] ?? ''),
        'today'        => date('Y-m-d'),
    ];
}

// Group payment view (owner 2026-12-04, display only: nothing is written). A room payment of a group booking shows the
// whole real-world payment it belongs to (rh_group_payments_list: one row per payment as staff took it, split per room),
// when it was paid and when it was entered, and the group's position from the rooms table (rh_group_room_table, the
// same figures as Booking details), so a room's share is never read as the whole. Refund rows are left as they were.
$pdGv = null;
if ($pdGroup !== null && ($payment['payment_type'] ?? '') !== 'refund') {
    try {
        require_once __DIR__ . '/../includes/group-room-table.php';
        require_once __DIR__ . '/../includes/group-payments-list.php';
        $pdGvCur = trim((string)$currency_symbol);
        $pdGvTable = rh_group_room_table($pdo, (int)$payment['booking_id'], $pdGvCur);
        $pdGvList = rh_group_payments_list($pdo, (int)$payment['booking_id'], $pdGvCur, $pdGvTable['rows']);
        $pdGvRow = null;
        foreach ($pdGvList['rows'] as $gvR) {
            foreach ($gvR['legs'] as $gvL) {
                if ((int)$gvL['payment_id'] === (int)$paymentId) {
                    $pdGvRow = $gvR;
                    break 2;
                }
            }
        }
        // Money taken back off the group, dated by the day it was paid out (rh_pay_count_day_sql): the same rows as the
        // rooms table's Refunds (paid out) and credit-note columns, plus refunds still waiting (listed, never taken off).
        $pdGvIds = array_map(static fn ($r) => (int)$r['id'], $pdGvTable['rows']);
        $pdGvDeductions = [];
        if ($pdGvIds) {
            if (!function_exists('rh_pay_count_day_sql')) {
                require_once __DIR__ . '/includes/finance-refunds.php';
            }
            $gvPh = implode(',', array_fill(0, count($pdGvIds), '?'));
            $gvSt = $pdo->prepare("SELECT id, booking_id, payment_reference, payment_method, total_amount, refund_status, payment_date,
                    " . rh_pay_count_day_sql() . " AS count_day
                FROM payments
                WHERE booking_type = 'room' AND booking_id IN ($gvPh) AND deleted_at IS NULL
                  AND payment_type = 'refund' AND refund_status IN ('pending', 'processing', 'completed')
                ORDER BY count_day ASC, id ASC");
            $gvSt->execute($pdGvIds);
            $pdGvDeductions = $gvSt->fetchAll(PDO::FETCH_ASSOC);
        }
        $gvRooms = [];
        foreach ($pdGvTable['rows'] as $r) {
            $gvRooms[(int)$r['id']] = $r;
        }
        $gvT = $pdGvTable['totals'];
        $gvCn = 0.0;
        foreach ($pdGvTable['rows'] as $r) {
            $gvCn = round($gvCn + (float)$r['credit_note_refunds'], 2);
        }
        $gvReceived = round((float)$pdGvList['total_received'], 2);
        $gvPaidCalc = round($gvReceived - (float)$gvT['refunds'] - $gvCn, 2);
        $gvLeftCalc = round((float)$gvT['billed'] - (float)$gvT['paid'], 2);
        $gvEnteredDays = 0;
        if ($pdGvRow !== null && $pdGvRow['date'] !== '' && $pdGvRow['entered'] !== '') {
            // Whole days between the payment date and the day it was entered (calendar days, never the hours).
            $gvPayDay = strtotime(substr((string)$pdGvRow['date'], 0, 10));
            $gvEntDay = strtotime(substr((string)$pdGvRow['entered'], 0, 10));
            if ($gvPayDay && $gvEntDay) {
                $gvEnteredDays = (int)round(($gvEntDay - $gvPayDay) / 86400);
            }
        }
        $pdGv = [
            'cur' => $pdGvCur, 'row' => $pdGvRow, 'list' => $pdGvList, 'table' => $pdGvTable, 'rooms' => $gvRooms,
            'deductions' => $pdGvDeductions, 'cn_total' => $gvCn, 'received' => $gvReceived,
            'paid_gap' => round((float)$gvT['paid'] - $gvPaidCalc, 2),
            'left_calc' => $gvLeftCalc,
            'left_gap' => round($gvLeftCalc - ((float)$gvT['owed'] - (float)$gvT['credit']), 2),
            'entered_days' => $gvEnteredDays,
        ];
    } catch (Throwable $gvEx) {
        error_log('payment-details group view: ' . $gvEx->getMessage());
        $pdGv = null;
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Details | <?php echo htmlspecialchars($site_name); ?> Admin</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,500;0,600;1,300;1,400;1,500&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-styles.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-styles.css'); ?>">
    <link rel="stylesheet" href="css/admin-components.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-components.css'); ?>">
    <link rel="stylesheet" href="css/admin-finance.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-finance.css'); ?>">
</head>

<body>

    <?php require_once 'includes/admin-header.php'; ?>

    <div class="content finance-page">
        <?php
        $pd_is_refund = (($payment['payment_type'] ?? '') === 'refund');
        // A payment row's status is the TRANSACTION's: "Received" means the money came in, never that the bill is
        // settled; the bill's own position is the note beside it (rh_pay_row_state, same words as the Payments list).
        // Refund rows read their refund step ("Refund: Paid out"), never "Received".
        $pdAcctKeys = ['account_amount_due' => null, 'account_status' => null, 'account_in_rule' => 0, 'account_unconfirmed' => 0];
        $pdAcct = array_intersect_key($payment, $pdAcctKeys) + $pdAcctKeys;
        $pd_row_state = static function (array $row) use ($pdAcct, $currency_symbol): array {
            // Rows on this page all belong to the same account as this payment: reuse its bill columns (no query per row).
            return rh_pay_row_state(array_intersect_key($row, ['payment_type' => 1, 'payment_status' => 1, 'refund_status' => 1, 'payment_method' => 1]) + $pdAcct,
                (float)BALANCE_TOLERANCE, (string)$currency_symbol);
        };
        $pd_row_pill = static function (array $state, bool $noteBelow = true): string {
            $html = '<span class="rh-pill rh-pill--' . rh_pay_row_pill_tone($state['badge']) . '">' . htmlspecialchars($state['label']) . '</span>';
            if ($state['note'] !== '') {
                $html .= $noteBelow
                    ? '<div class="rh-page-head__meta">' . htmlspecialchars($state['note']) . '</div>'
                    : ' <span class="rh-pill rh-pill--' . rh_pay_row_pill_tone($state['tone']) . '">' . htmlspecialchars($state['note']) . '</span>';
            }
            return $html;
        };
        $pdState = $pd_row_state($payment);
        ?>
        <header class="rh-page-head">
            <div class="rh-page-head__main">
                <div class="rh-page-head__title">
                    <h1>Payment <?php echo htmlspecialchars($payment['payment_reference']); ?></h1>
                    <?php echo $pd_row_pill($pdState, false); ?>
                    <?php if ($pd_is_refund): ?>
                        <span class="rh-pill rh-pill--alert">Refund</span>
                    <?php endif; ?>
                </div>
                <p class="rh-page-head__meta">
                    <?php echo date('M j, Y', strtotime($payment['payment_date'])); ?> &middot;
                    <?php echo htmlspecialchars(ucfirst((string)$payment['booking_type'])); ?><?php
                    // Group booking icon (owner 2026-12-06): room payment whose booking is in a group.
                    if ((string)$payment['booking_type'] === 'room' && (int)($payment['booking_id'] ?? 0) > 0) {
                        if (is_file(__DIR__ . '/includes/group-icon.php')) { require_once __DIR__ . '/includes/group-icon.php'; }
                        echo (function_exists('rh_group_icon_for') ? rh_group_icon_for((function_exists('rh_group_info_batch') ? rh_group_info_batch($pdo, [(int)$payment['booking_id']]) : []), (int)$payment['booking_id']) : '');
                    } ?> &middot;
                    <?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', (string)$payment['payment_method']))); ?>
                </p>
            </div>
            <div class="rh-page-head__actions">
                <?php if (!in_array((string)$payment['payment_status'], ['completed', 'paid', 'partially_refunded', 'refunded'], true) && !$pd_is_refund): ?>
                    <a href="payment-add.php?edit=<?php echo $paymentId; ?>" class="btn btn--primary btn--sm">
                        <i class="fas fa-edit"></i> Edit
                    </a>
                <?php endif; ?>
                <?php if ($pdEdit !== null): ?>
                    <button type="button" class="btn btn-primary btn-sm" onclick="pdOpenEditModal()" title="Correct the amount, method, date, reference or notes of this payment (a reason is required)">
                        <i class="fas fa-pen-to-square"></i> Edit payment
                    </button>
                <?php endif; ?>
                <?php if (in_array($payment['payment_status'], ['completed', 'paid', 'partially_refunded'], true) && !$pd_is_refund): ?>
                    <a href="payment-refund.php?id=<?php echo $paymentId; ?>" class="btn btn--secondary btn--sm">
                        <i class="fas fa-undo"></i> Refund
                    </a>
                <?php endif; ?>
                <?php if (in_array($payment['payment_status'], ['completed', 'paid'], true) && !$pd_is_refund): ?>
                    <?php if (($payment['booking_type'] ?? '') === 'restaurant' && !empty($payment['booking_id'])): ?>
                        <button type="button" class="btn btn--secondary btn--sm" onclick="pdOpenReceiptModal(<?php echo (int)$payment['booking_id']; ?>, 'order')">
                            <i class="fas fa-paper-plane"></i> Send Receipt
                        </button>
                    <?php else: ?>
                        <button type="button" class="btn btn--secondary btn--sm" onclick="pdOpenReceiptModal(<?php echo $paymentId; ?>, 'payment')">
                            <i class="fas fa-paper-plane"></i> Send Receipt
                        </button>
                    <?php endif; ?>
                <?php endif; ?>
                <button type="button" class="btn btn--secondary btn--sm" data-rh-history="payment:<?php echo (int)$paymentId; ?>" title="Every step for this payment: who recorded it, refunds, credit notes and the booking's money steps">
                    <i class="fas fa-clock-rotate-left"></i> History
                </button>
                <a href="invoices.php?search=<?php echo urlencode($payment['payment_reference']); ?>" class="btn btn--secondary btn--sm">
                    <i class="fas fa-file-invoice"></i> Invoice
                </a>
                <a href="payments.php" class="btn btn--ghost btn--sm" onclick="if(history.length>1){history.back();return false;}">
                    <i class="fas fa-arrow-left"></i> Back
                </a>
            </div>
        </header>


        <?php
        $paymentPercentage = $bookingTotalAmount > 0 ? ($paymentSummary['total_paid'] / $bookingTotalAmount) * 100 : 0;
        $paymentStatusText = $dueAmount <= 0 ? 'Fully Paid' : ($paymentSummary['total_paid'] > 0 ? 'Partially Paid' : 'Unpaid');
        ?>
        <div class="rh-strip" role="group" aria-label="Payment summary">
            <?php
            // Group room (owner 2026-12-04): the labels say these are this room's figures, so a share is never read as
            // the whole payment or the group's bill. The figures themselves are unchanged.
            $pdGvRowS = $pdGv['row'] ?? null;
            $pdGvIsLeg = $pdGvRowS !== null && $pdGvRowS['kind'] === 'group';
            ?>
            <div class="rh-strip__cell">
                <?php if ($pdGv !== null): ?>
                    <span class="rh-strip__label"><?php echo $pdGvIsLeg ? 'This room&#39;s share' : 'This room&#39;s payment'; ?> <i class="help" data-tip="<?php echo $pdGvIsLeg
                        ? 'This payment line is one room&#39;s share of a payment taken for the whole group. The whole payment and how it was split are in Group payment below.'
                        : 'This payment line belongs to this room of the group only.'; ?>">?</i></span>
                <?php else: ?>
                    <span class="rh-strip__label">This payment</span>
                <?php endif; ?>
                <strong class="rh-strip__value"><?php echo $currency_symbol . number_format((float)$payment['total_amount'], 2); ?></strong>
                <?php if ($pdGvIsLeg): ?>
                    <span class="rh-strip__sub" style="display:block;">of <?php echo htmlspecialchars((string)$currency_symbol) . number_format((float)$pdGvRowS['amount'], 2); ?> whole-group payment</span>
                <?php endif; ?>
                <?php $pdStripSplit = rh_payment_vat_lines($pdo, $payment); $pdStripLevy = (float)$pdStripSplit['levy'] > BALANCE_TOLERANCE; $pdStripCur = htmlspecialchars((string)$currency_symbol, ENT_QUOTES, 'UTF-8'); ?>
                <span class="rh-strip__sub">
                    <?php if ($pdStripLevy): ?>
                        Net <?php echo $pdStripCur . number_format((float)$pdStripSplit['net'], 2); ?>
                        &middot; Levy <?php echo $pdStripCur . number_format((float)$pdStripSplit['levy'], 2); ?>
                    <?php else: ?>
                        Subtotal <?php echo $pdStripCur . number_format((float)$payment['payment_amount'], 2); ?>
                    <?php endif; ?>
                    <?php if ((float)$payment['vat_amount'] > 0): ?>
                        &middot; VAT <?php echo $pdStripCur . number_format((float)$payment['vat_amount'], 2); ?>
                    <?php endif; ?>
                </span>
            </div>
            <div class="rh-strip__cell">
                <?php if ($pdGv !== null): ?>
                    <span class="rh-strip__label">This room&#39;s total <i class="help" data-tip="The bill of this one room (its Booking details total), not the whole group. The group's bill is in Group position below.">?</i></span>
                <?php else: ?>
                    <span class="rh-strip__label">Booking total</span>
                <?php endif; ?>
                <span class="rh-strip__valrow"><strong class="rh-strip__value"><?php echo $currency_symbol . number_format((float)$bookingTotalAmount, 2); ?></strong><?php echo $pd_total_info; ?></span>
                <span class="rh-strip__sub">Paid <?php echo $currency_symbol . number_format((float)$paymentSummary['total_paid'], 2); ?> of total</span>
                <?php if (!empty($bookingDetails['booked_rate']['ok'])): ?>
                    <span class="rh-strip__sub" style="display:block;" title="The nightly price this guest booked at (VAT and levy included) times the nights. It never changes when the room price changes later.">Booked at <?php echo htmlspecialchars($bookingDetails['booked_rate']['compact']) . ((int)$bookingDetails['booked_rate']['nights'] === 1 ? ' night' : ' nights'); ?></span>
                <?php endif; ?>
            </div>
            <div class="rh-strip__cell">
                <?php if ($pdGv !== null): ?>
                    <span class="rh-strip__label">This room owes <i class="help" data-tip="What this one room still owes: its total less what has been paid on it. What the whole group owes is in Group position below.">?</i></span>
                <?php else: ?>
                    <span class="rh-strip__label">Outstanding</span>
                <?php endif; ?>
                <strong class="rh-strip__value <?php echo $dueAmount > 0 ? 'rh-strip__value--alert' : 'rh-strip__value--ok'; ?>"><?php echo $currency_symbol . number_format(max(0, (float)$dueAmount), 2); ?></strong>
                <span class="rh-strip__sub"><?php echo htmlspecialchars($paymentStatusText); ?> &middot; <?php echo number_format($paymentPercentage, 0); ?>% complete</span>
            </div>
            <div class="rh-strip__cell">
                <span class="rh-strip__label">Refunded <i class="help" data-tip="Refunds of this payment that are completed or being processed. A pending refund is not money out yet and is shown below, not counted.">?</i></span>
                <strong class="rh-strip__value"><?php echo $currency_symbol . number_format($totalRefundedHere, 2); ?></strong>
                <span class="rh-strip__sub"><?php echo count($refundsAgainst); ?> refund<?php echo count($refundsAgainst) === 1 ? '' : 's'; ?></span>
                <?php if ($pendingRefundHere > BALANCE_TOLERANCE): ?>
                    <span class="rh-strip__sub" style="display:block;">Pending <?php echo $currency_symbol . number_format($pendingRefundHere, 2); ?> (not counted yet)</span>
                <?php endif; ?>
            </div>
        </div>

        <?php
        $pd_pill = static function (string $status): string {
            $map = ['completed' => 'ok', 'paid' => 'ok', 'confirmed' => 'ok', 'checked-in' => 'ok', 'checked-out' => 'muted', 'refunded' => 'muted',
                'partially_refunded' => 'warn', 'pending' => 'warn', 'processing' => 'warn', 'tentative' => 'warn',
                'failed' => 'alert', 'cancelled' => 'alert', 'no-show' => 'alert'];
            return '<span class="rh-pill rh-pill--' . ($map[$status] ?? 'muted') . '">' . htmlspecialchars(ucfirst(str_replace(['_', '-'], ' ', $status))) . '</span>';
        };
        if ($bookingDetails) {
            // Per-type vocabulary: a gym payment is a membership, an event payment
            // an event booking, a restaurant payment an order - not a room booking.
            $pd_type_labels = [
                'room'       => ['heading' => 'Booking',       'noun' => 'Booking'],
                'conference' => ['heading' => 'Booking',       'noun' => 'Booking'],
                'restaurant' => ['heading' => 'Order',         'noun' => 'Order'],
                'gym'        => ['heading' => 'Membership',    'noun' => 'Membership'],
                'event'      => ['heading' => 'Event booking', 'noun' => 'Event Booking'],
            ];
            $pd_labels = $pd_type_labels[$bookingDetails['type']] ?? ['heading' => 'Record', 'noun' => 'Record'];
            // Preset-aware source link: restaurant payments go to the orders console only
            // when the stock module is on (POS-only presets keep the till); gym/event
            // payments go to their inquiry pages.
            $pd_source_href = match ($bookingDetails['type']) {
                'room'       => 'booking-details.php?id=' . $bookingDetails['id'],
                'restaurant' => (function_exists('moduleEnabled') && moduleEnabled('stock')) ? 'stock-orders.php' : 'pos.php',
                'gym'        => 'gym-inquiries.php',
                'event'      => 'events-inquiries.php',
                default      => 'conference-management.php',
            };
        }
        ?>
        <div class="rh-layout">
            <div>
                <?php if ($originalPayment): ?>
                    <section class="rh-panel">
                        <p class="rh-empty">
                            <i class="fas fa-rotate-left"></i> This is a refund of original payment
                            <a class="rh-mini-link" href="payment-details.php?id=<?php echo (int)$originalPayment['id']; ?>"><?php echo htmlspecialchars($originalPayment['payment_reference']); ?></a>
                            &middot; <?php echo $currency_symbol . number_format((float)$originalPayment['total_amount'], 0); ?>
                            &middot; <?php echo date('M j, Y', strtotime($originalPayment['payment_date'])); ?>
                        </p>
                    </section>
                <?php endif; ?>

                <?php if (($payment['payment_type'] ?? '') === 'refund' && in_array((string)($payment['refund_status'] ?? ''), ['pending', 'processing'], true) && (string)$payment['payment_method'] !== 'credit_note'): ?>
                    <section class="rh-panel">
                        <div class="rh-panel__head">
                            <h2 class="rh-panel__title">Settle this refund</h2>
                            <span class="rh-page-head__meta">Currently <?php echo htmlspecialchars((string)$payment['refund_status']); ?></span>
                        </div>
                        <form method="POST" action="payment-details.php?id=<?php echo (int)$paymentId; ?>" class="rh-panel__body pd-settle-form"
                            data-admin-confirm="Update this refund's status?" data-admin-confirm-title="Settle refund">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token ?? generateCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="settle_refund">
                            <div class="pd-settle-form__field">
                                <label for="new_refund_status">Move to</label>
                                <select id="new_refund_status" name="new_refund_status" required>
                                    <?php if ((string)$payment['refund_status'] === 'pending'): ?>
                                        <option value="processing">Processing (sent to provider)</option>
                                    <?php endif; ?>
                                    <?php if (!((string)$payment['refund_status'] === 'pending' && (string)$payment['payment_method'] === 'mobile_money')): // mobile money goes through Processing first (rh_settle_refund_row) ?>
                                        <option value="completed">Completed (money paid out)</option>
                                    <?php endif; ?>
                                    <option value="failed">Failed (money not paid out)</option>
                                </select>
                            </div>
                            <div class="pd-settle-form__field pd-settle-form__field--grow">
                                <label for="settle_notes">Note (optional)</label>
                                <input type="text" id="settle_notes" name="settle_notes" maxlength="250" placeholder="Provider reference, reason for failure...">
                            </div>
                            <button type="submit" class="btn btn--primary btn--sm"><i class="fas fa-check"></i> Update refund</button>
                        </form>
                    </section>
                <?php endif; ?>

                <!-- Payment -->
                <section class="rh-panel">
                    <div class="rh-panel__head">
                        <h2 class="rh-panel__title">Payment</h2>
                    </div>
                    <table class="rh-kv no-auto-pagination">
                        <tbody>
                            <tr><th scope="row">Reference</th><td><?php echo htmlspecialchars($payment['payment_reference']); ?></td></tr>
                            <tr><th scope="row">Date</th><td><?php echo date('F j, Y', strtotime($payment['payment_date'])); ?></td></tr>
                            <tr><th scope="row">Method</th><td><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', (string)$payment['payment_method']))); ?></td></tr>
                            <tr><th scope="row" title="Received = this payment's money came in. The line under it says whether the bill is settled or still owes.">Status</th><td><?php echo $pd_row_pill($pdState); ?></td></tr>
                            <?php if (!empty($payment['transaction_reference_value'])): ?>
                                <tr><th scope="row">Transaction reference</th><td><?php echo htmlspecialchars($payment['transaction_reference_value']); ?></td></tr>
                            <?php endif; ?>
                            <?php if ($pdPaidBy !== ''): ?>
                                <tr><th scope="row" title="Who the money came from: the guest or customer, or the company when the booking is on a company account.">Paid by</th><td><?php echo htmlspecialchars($pdPaidBy); ?></td></tr>
                            <?php endif; ?>
                            <tr><th scope="row" title="The staff member who recorded this payment (System when it came from the website or an automatic step).">Received by</th><td><?php echo htmlspecialchars($pdReceivedBy !== '' ? $pdReceivedBy : 'System'); ?></td></tr>
                            <?php if ($pdGroup !== null): ?>
                                <tr><th scope="row" title="This room is one of a group booked together; the link opens the group&#39;s first booking.">Group</th><td><a class="rh-mini-link" href="booking-details.php?id=<?php echo (int)$pdGroup['id']; ?>"><?php echo htmlspecialchars($pdGroup['ref']); ?></a> &middot; <?php echo (int)$pdGroup['rooms']; ?> rooms</td></tr>
                            <?php endif; ?>
                            <?php if ($pdCreditNote !== null): ?>
                                <tr><th scope="row" title="The credit note this money was paid from or moved into.">Credit note</th><td><a class="rh-mini-link" href="credit-notes.php?search=<?php echo urlencode((string)$pdCreditNote['credit_note_number']); ?>"><?php echo htmlspecialchars((string)$pdCreditNote['credit_note_number']); ?></a> &middot; <?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', (string)$pdCreditNote['status']))); ?></td></tr>
                            <?php endif; ?>
                            <tr><th scope="row" title="Date and time the payment was saved.">Recorded at</th><td><?php echo date('F j, Y g:i A', strtotime($payment['created_at'])); ?></td></tr>
                            <?php if ($payment['updated_at'] !== $payment['created_at']): ?>
                                <tr><th scope="row">Last updated</th><td><?php echo date('F j, Y g:i A', strtotime($payment['updated_at'])); ?></td></tr>
                            <?php endif; ?>
                            <tr><th scope="row">Receipt no.</th><td><?php echo $payment['receipt_number'] ? htmlspecialchars($payment['receipt_number']) : '<span class="rh-page-head__meta">Not generated yet</span>'; ?></td></tr>
                            <?php if ($payment['notes']): ?>
                                <tr><th scope="row">Notes</th><td><?php echo nl2br(htmlspecialchars($payment['notes'])); ?></td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </section>

                <?php if ($pdGv !== null):
                    // Group payment + Group position (owner 2026-12-04, display only; built above from
                    // rh_group_payments_list + rh_group_room_table). Every figure is labelled with where it comes from.
                    $gvE = static fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
                    $gvM = static fn (float $v): string => htmlspecialchars($pdGv['cur'] . ' ' . number_format($v, 2), ENT_QUOTES, 'UTF-8');
                    $gvMinus = static fn (float $v): string => $v > BALANCE_TOLERANCE ? '&minus; ' . $gvM($v) : $gvM(0.0);
                    $gvD = static function (string $d): string {
                        $t = strtotime($d);
                        return $t ? date('D j M Y', $t) : htmlspecialchars($d, ENT_QUOTES, 'UTF-8');
                    };
                    $gvDT = static function (string $d): string {
                        $t = strtotime($d);
                        return $t ? date('D j M Y, H:i', $t) : htmlspecialchars($d, ENT_QUOTES, 'UTF-8');
                    };
                    $gvH = static fn (string $tip): string => ' <i class="help" data-tip="' . htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') . '">?</i>';
                    $gvRoomName = static function (array $leg) use ($gvE): string {
                        $room = trim((string)($leg['room'] ?? ''));
                        $ref = trim((string)($leg['ref'] ?? ''));
                        return $gvE($room !== '' ? $room : 'Room') . ($ref !== '' ? ' <span class="rh-page-head__meta">(' . $gvE($ref) . ')</span>' : '');
                    };
                    $gvRow = $pdGv['row'];
                    $gvT = $pdGv['table']['totals'];
                    $gvN = (int)$gvT['rooms'];
                ?>
                    <!-- Group payment -->
                    <section class="rh-panel pd-group">
                        <div class="rh-panel__head">
                            <h2 class="rh-panel__title">Group payment</h2>
                            <span class="rh-page-head__meta">Group <?php echo $gvE($pdGroup['ref']); ?> &middot; <?php echo $gvN; ?> rooms</span>
                        </div>
                        <?php if ($gvRow === null): ?>
                            <p class="rh-empty">This payment line was not found among the group&#39;s payments.</p>
                        <?php else: ?>
                            <table class="rh-kv no-auto-pagination">
                                <tbody>
                                    <?php if (!$gvRow['counted']): ?>
                                        <tr><th scope="row">Not counted<?php echo $gvH('This entry is not part of what has been paid (for example it is still pending), so it is in no total on this page or on Booking details.'); ?></th>
                                            <td class="pd-group__nc"><?php echo $gvE($gvRow['not_counted_text']); ?></td></tr>
                                    <?php elseif ($gvRow['kind'] === 'credit_note'): ?>
                                        <tr><th scope="row">Paid from credit<?php echo $gvH('Paid with a credit note: credit the guest already held was used. No new money came in.'); ?></th>
                                            <td><?php echo $gvM((float)$gvRow['amount']); ?><div class="rh-page-head__meta">Credit already held was used<?php echo $gvRow['credit_note_number'] !== '' ? ' (' . $gvE($gvRow['credit_note_number']) . ')' : ''; ?>; no new money came in.</div></td></tr>
                                    <?php else: ?>
                                        <tr><th scope="row"><?php echo $gvRow['kind'] === 'group' ? 'Whole amount received' : 'Amount received'; ?><?php echo $gvH($gvRow['kind'] === 'group'
                                            ? 'The whole payment as it was taken: every room\'s share below added together (VAT and levy included).'
                                            : 'The money received on this payment line.'); ?></th>
                                            <td><strong><?php echo $gvM((float)$gvRow['amount']); ?></strong> &middot; <?php echo $gvE($gvRow['method']); ?></td></tr>
                                    <?php endif; ?>
                                    <tr><th scope="row">Paid on<?php echo $gvH('The payment date entered on the payment: the day the money was paid. Totals by date count it on this day.'); ?></th>
                                        <td><?php echo $gvD((string)$gvRow['date']); ?></td></tr>
                                    <tr><th scope="row">Entered on<?php echo $gvH('When the payment was typed into the system, and by whom. It can be later than the day the money was paid.'); ?></th>
                                        <td><?php echo $gvDT((string)$gvRow['entered']); ?> by <?php echo $gvE($pdReceivedBy !== '' ? $pdReceivedBy : 'System'); ?>
                                            <?php if ($pdGv['entered_days'] > 0): ?>
                                                <div class="rh-page-head__meta"><strong>Entered <?php echo (int)$pdGv['entered_days']; ?> day<?php echo $pdGv['entered_days'] === 1 ? '' : 's'; ?> after the payment date.</strong></div>
                                            <?php elseif ($pdGv['entered_days'] < 0): ?>
                                                <div class="rh-page-head__meta"><strong>Entered <?php echo -(int)$pdGv['entered_days']; ?> day<?php echo $pdGv['entered_days'] === -1 ? '' : 's'; ?> before the payment date.</strong></div>
                                            <?php endif; ?></td></tr>
                                    <tr><th scope="row">Split<?php echo $gvH('Whether this payment was shared across the rooms of the group or taken for one room.'); ?></th>
                                        <td>
                                            <?php if (!$gvRow['counted']): ?>
                                                Not counted, so it is not split and is in no total.
                                            <?php elseif ($gvRow['kind'] === 'group'): ?>
                                                Split across <?php echo count($gvRow['legs']); ?> rooms; each room&#39;s share is its own payment line with its own receipt.
                                            <?php elseif ($gvRow['kind'] === 'credit_note'): ?>
                                                Used for this room only.
                                            <?php else: ?>
                                                Taken for this room only; not split across the group.
                                            <?php endif; ?>
                                            <?php if ($gvRow['kind'] === 'group' && $gvRow['note_amount'] !== null && abs((float)$gvRow['note_amount'] - (float)$gvRow['amount']) > BALANCE_TOLERANCE): ?>
                                                <div class="rh-page-head__meta">Recorded as <?php echo $gvM((float)$gvRow['note_amount']); ?> for the whole group; the shares below are what is on this group&#39;s rooms now.</div>
                                            <?php endif; ?>
                                        </td></tr>
                                </tbody>
                            </table>
                            <?php if ($gvRow['kind'] === 'group'): ?>
                                <div class="acct-table-wrap">
                                    <table class="acct-table pd-group__table no-auto-pagination">
                                        <thead>
                                            <tr>
                                                <th>Room<?php echo $gvH('The room of the group this share went to, with its booking reference.'); ?></th>
                                                <th class="num">Share<?php echo $gvH('The part of the whole payment put on this room (its own payment line).'); ?></th>
                                                <th>Receipt<?php echo $gvH('The receipt number of this room\'s share.'); ?></th>
                                                <th aria-label="Payment line"></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($gvRow['legs'] as $gvL): $gvMine = (int)$gvL['payment_id'] === (int)$paymentId; ?>
                                                <tr<?php echo $gvMine ? ' class="pd-group__mine"' : ''; ?>>
                                                    <td data-label="Room"><?php echo $gvRoomName($gvL); ?></td>
                                                    <td data-label="Share" class="num"><strong><?php echo $gvM((float)$gvL['amount']); ?></strong></td>
                                                    <td data-label="Receipt"><?php echo $gvL['receipt'] !== '' ? $gvE($gvL['receipt']) : '&mdash;'; ?></td>
                                                    <td data-label="Open"><?php if ($gvMine): ?><span class="rh-pill rh-pill--muted">this payment</span><?php else: ?><a class="rh-mini-link" href="payment-details.php?id=<?php echo (int)$gvL['payment_id']; ?>"><?php echo $gvE($gvL['payment_reference']); ?></a><?php endif; ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                        <tfoot>
                                            <tr><th>Whole payment</th><th class="num"><?php echo $gvM((float)$gvRow['amount']); ?></th><th colspan="2"></th></tr>
                                        </tfoot>
                                    </table>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </section>

                    <!-- Group position -->
                    <?php
                    $gvRoomsWords = [];
                    foreach ($pdGv['table']['rows'] as $gvRr) {
                        $gvRoomsWords[] = trim($gvRr['room'] . ' ' . $gvRr['room_number']) . ' (' . $gvRr['ref'] . ', ' . str_replace('-', ' ', $gvRr['status']) . ')';
                    }
                    ?>
                    <section class="rh-panel pd-group">
                        <div class="rh-panel__head">
                            <h2 class="rh-panel__title">Group position</h2>
                            <span class="rh-page-head__meta">All <?php echo $gvN; ?> rooms, any status</span>
                        </div>
                        <table class="rh-kv no-auto-pagination">
                            <tbody>
                                <tr><th scope="row">Rooms counted<?php echo $gvH('Every room of the group that is not deleted, whatever its status (checked out, cancelled and no-show rooms included). The same rooms as the table on Booking details.'); ?></th>
                                    <td><?php echo $gvE(implode('; ', $gvRoomsWords)); ?></td></tr>
                                <tr><th scope="row">Money received<?php echo $gvH('All counted payments of every room of the group added together (listed by date below). Entries that are not counted are left out.'); ?></th>
                                    <td><?php echo $gvM($pdGv['received']); ?></td></tr>
                                <tr><th scope="row">Refunds paid out<?php echo $gvH('Money given back to the guest from any room of the group (refunds completed or being paid out), listed by the day paid out below.'); ?></th>
                                    <td><?php echo $gvMinus((float)$gvT['refunds']); ?></td></tr>
                                <tr><th scope="row">Moved to a credit note<?php echo $gvH('Money taken off a room and kept for the guest on a credit note, listed below with its date.'); ?></th>
                                    <td><?php echo $gvMinus((float)$pdGv['cn_total']); ?></td></tr>
                                <?php if (abs((float)$pdGv['paid_gap']) > BALANCE_TOLERANCE): ?>
                                    <tr class="pd-group__gap"><th scope="row">Not matched<?php echo $gvH('The difference between the lines above and the Paid figure of the rooms. Shown so it gets checked, never hidden.'); ?></th>
                                        <td><?php echo $gvM((float)$pdGv['paid_gap']); ?></td></tr>
                                <?php endif; ?>
                                <tr class="pd-group__sum"><th scope="row">Paid (after refunds)<?php echo $gvH('Money received less money paid back or moved to a credit note: the Paid of all rooms on Booking details.'); ?></th>
                                    <td><strong><?php echo $gvM((float)$gvT['paid']); ?></strong></td></tr>
                                <tr><th scope="row">Billed, all <?php echo $gvN; ?> rooms<?php echo $gvH('Every room\'s bill added together (each room\'s Booking details total, extras included).'); ?></th>
                                    <td><?php echo $gvM((float)$gvT['billed']); ?></td></tr>
                                <tr><th scope="row">Less paid (after refunds)<?php echo $gvH('The Paid figure above.'); ?></th>
                                    <td><?php echo $gvMinus((float)$gvT['paid']); ?></td></tr>
                                <tr class="pd-group__sum"><th scope="row">Left to pay, whole group<?php echo $gvH('Billed less paid for the whole group. Below zero means more was paid than billed.'); ?></th>
                                    <td><strong><?php echo $gvM((float)$pdGv['left_calc']); ?></strong>
                                        <?php if ((float)$gvT['credit'] > BALANCE_TOLERANCE): ?>
                                            <div class="rh-page-head__meta">Made of <?php echo $gvM((float)$gvT['owed']); ?> owed by rooms less <?php echo $gvM((float)$gvT['credit']); ?> credit held on rooms (paid above a room&#39;s bill).</div>
                                        <?php endif; ?></td></tr>
                                <?php if (abs((float)$pdGv['left_gap']) > BALANCE_TOLERANCE): ?>
                                    <tr class="pd-group__gap"><th scope="row">Not matched<?php echo $gvH('The difference between billed less paid and what the rooms show as owed less credit. Shown so it gets checked, never hidden.'); ?></th>
                                        <td><?php echo $gvM((float)$pdGv['left_gap']); ?></td></tr>
                                <?php endif; ?>
                                <?php if ((float)$gvT['credit'] > BALANCE_TOLERANCE): ?>
                                    <tr><th scope="row">Credit held<?php echo $gvH('Money paid above a room\'s bill, held for the guest (Credit on Booking details).'); ?></th>
                                        <td><?php echo $gvM((float)$gvT['credit']); ?></td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>

                        <h3 class="pd-group__sub">Payments of this group, by date<?php echo $gvH('Every payment for the rooms of this group, one row per payment as it was taken, oldest first. Greyed rows are not counted and are in no total.'); ?></h3>
                        <?php
                        $gvListRows = array_values(array_filter($pdGv['list']['rows'], static fn ($r) => $r['counted'] || $r['needs_action']));
                        ?>
                        <?php if (!$gvListRows): ?>
                            <p class="rh-empty">No payments recorded for this group yet.</p>
                        <?php else: ?>
                            <div class="acct-table-wrap">
                                <table class="acct-table pd-group__table no-auto-pagination">
                                    <thead>
                                        <tr>
                                            <th>Paid on<?php echo $gvH('The payment date entered on the payment.'); ?></th>
                                            <th>Entered<?php echo $gvH('The day the payment was typed into the system.'); ?></th>
                                            <th>Method<?php echo $gvH('How the money was paid. Credit note: credit already held was used, no new money came in.'); ?></th>
                                            <th class="num">Amount<?php echo $gvH('The whole payment: for a whole-group payment, all the rooms\' shares added together.'); ?></th>
                                            <th>Split per room<?php echo $gvH('Which rooms the payment went to and how much each got, with each share\'s receipt.'); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($gvListRows as $gvP):
                                            $gvHere = false;
                                            foreach ($gvP['legs'] as $gvL) { if ((int)$gvL['payment_id'] === (int)$paymentId) { $gvHere = true; } }
                                            $gvCls = trim(($gvP['counted'] ? '' : 'is-not-counted') . ($gvHere ? ' pd-group__mine' : ''));
                                        ?>
                                            <tr<?php echo $gvCls !== '' ? ' class="' . $gvCls . '"' : ''; ?>>
                                                <td data-label="Paid on"><?php echo $gvD((string)$gvP['date']); ?></td>
                                                <td data-label="Entered"><?php echo $gvD(substr((string)$gvP['entered'], 0, 10)); ?></td>
                                                <td data-label="Method"><?php echo $gvE($gvP['method']); ?></td>
                                                <td data-label="Amount" class="num"><?php echo $gvP['counted'] ? '<strong>' . $gvM((float)$gvP['amount']) . '</strong>' : $gvM((float)$gvP['amount']); ?></td>
                                                <td data-label="Split per room">
                                                    <?php if (!$gvP['counted']): ?>
                                                        <span class="pd-group__nc-text">Not counted: <?php echo $gvE($gvP['status']); ?>, entered <?php echo $gvD(substr((string)$gvP['entered'], 0, 10)); ?>. Not in any total.</span>
                                                        <div><?php echo $gvRoomName($gvP['legs'][0]); ?></div>
                                                    <?php else: ?>
                                                        <?php foreach ($gvP['legs'] as $gvL): ?>
                                                            <div><?php echo $gvRoomName($gvL); ?>: <?php echo $gvM((float)$gvL['amount']); ?><?php echo $gvL['receipt'] !== '' ? ' &middot; ' . $gvE($gvL['receipt']) : ''; ?></div>
                                                        <?php endforeach; ?>
                                                    <?php endif; ?>
                                                    <?php if ($gvHere): ?><span class="rh-pill rh-pill--muted">includes this payment</span><?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                    <tfoot>
                                        <tr><th colspan="3">Money received (counted rows only)</th><th class="num"><?php echo $gvM($pdGv['received']); ?></th><th></th></tr>
                                    </tfoot>
                                </table>
                            </div>
                        <?php endif; ?>

                        <?php if ($pdGv['deductions']): ?>
                            <h3 class="pd-group__sub">Money taken back off the group<?php echo $gvH('Refunds and moves to a credit note on any room of the group, dated by the day the money was paid out. A refund still waiting is listed greyed and is not taken off yet.'); ?></h3>
                            <div class="acct-table-wrap">
                                <table class="acct-table pd-group__table no-auto-pagination">
                                    <thead>
                                        <tr>
                                            <th>Date<?php echo $gvH('The day the money was paid out (a refund waiting shows the day it was asked for).'); ?></th>
                                            <th>Room<?php echo $gvH('The room of the group the money was taken off.'); ?></th>
                                            <th>What<?php echo $gvH('Refund paid out to the guest, or moved to a credit note (kept as guest credit).'); ?></th>
                                            <th class="num">Amount<?php echo $gvH('The amount taken off that room\'s Paid.'); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pdGv['deductions'] as $gvR):
                                            $gvRs = (string)$gvR['refund_status'];
                                            $gvRm = $pdGv['rooms'][(int)$gvR['booking_id']] ?? ['room' => '', 'room_number' => '', 'ref' => ''];
                                            $gvWaiting = $gvRs === 'pending';
                                        ?>
                                            <tr<?php echo $gvWaiting ? ' class="is-not-counted"' : ''; ?>>
                                                <td data-label="Date"><?php echo $gvD((string)($gvWaiting ? $gvR['payment_date'] : $gvR['count_day'])); ?></td>
                                                <td data-label="Room"><?php echo $gvRoomName(['room' => trim($gvRm['room'] . ' ' . $gvRm['room_number']), 'ref' => $gvRm['ref']]); ?></td>
                                                <td data-label="What"><?php echo (string)$gvR['payment_method'] === 'credit_note' ? 'Moved to a credit note' : 'Refund paid out'; ?><?php echo $gvRs === 'processing' ? ' (being paid out)' : ''; ?><?php echo $gvWaiting ? ' (waiting, not taken off yet)' : ''; ?>
                                                    &middot; <a class="rh-mini-link" href="payment-details.php?id=<?php echo (int)$gvR['id']; ?>"><?php echo $gvE($gvR['payment_reference']); ?></a></td>
                                                <td data-label="Amount" class="num"><?php echo $gvWaiting ? $gvM((float)$gvR['total_amount']) : '&minus; ' . $gvM((float)$gvR['total_amount']); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <!-- Amount breakdown -->
                <section class="rh-panel">
                    <div class="rh-panel__head">
                        <h2 class="rh-panel__title">Amount breakdown</h2>
                    </div>
                    <?php
                    // Room rows carry the tourism levy inside payment_amount (outside the VAT base). Show it on
                    // its own line, pro rata to the booking (levy / account gross x this row's total), and the
                    // true VAT rate on the net without levy. Stored figures are never changed.
                    $pdCur  = htmlspecialchars((string)$currency_symbol, ENT_QUOTES, 'UTF-8');
                    $pdVat  = (float)($payment['vat_amount'] ?? 0);
                    $pdNetStored = (float)($payment['payment_amount'] ?? 0);
                    $pdSplit = rh_payment_vat_lines($pdo, $payment);
                    $pdHasLevy = $pdSplit['levy'] > BALANCE_TOLERANCE;
                    $pdRateTxt = number_format((float)$pdSplit['rate'], 2) . '%';
                    ?>
                    <table class="rh-kv no-auto-pagination">
                        <tbody>
                            <?php if ($pdHasLevy): ?>
                                <tr><th scope="row">Net (excl. VAT and levy)</th><td><?php echo $pdCur . number_format((float)$pdSplit['net'], 2); ?><div class="rh-page-head__meta">The value VAT is charged on.</div></td></tr>
                                <?php if ($pdVat > BALANCE_TOLERANCE): ?>
                                    <tr><th scope="row">VAT (<?php echo htmlspecialchars($pdRateTxt, ENT_QUOTES, 'UTF-8'); ?>)</th><td><?php echo $pdCur . number_format($pdVat, 2); ?><div class="rh-page-head__meta">VAT on the net above.</div></td></tr>
                                <?php endif; ?>
                                <tr><th scope="row">Tourism levy</th><td><?php echo $pdCur . number_format((float)$pdSplit['levy'], 2); ?><div class="rh-page-head__meta">This amount's share of the booking's levy. Levy is charged on the net, not on VAT.</div></td></tr>
                            <?php else: ?>
                                <tr><th scope="row">Subtotal (excl. VAT)</th><td><?php echo $pdCur . number_format($pdNetStored, 2); ?><div class="rh-page-head__meta">The amount before VAT.</div></td></tr>
                                <?php if ($pdVat > BALANCE_TOLERANCE): ?>
                                    <tr><th scope="row">VAT (<?php echo htmlspecialchars($pdRateTxt, ENT_QUOTES, 'UTF-8'); ?>)</th><td><?php echo $pdCur . number_format($pdVat, 2); ?><div class="rh-page-head__meta">VAT on the subtotal above.</div></td></tr>
                                <?php endif; ?>
                            <?php endif; ?>
                            <tr><th scope="row">Total</th><td><strong><?php echo $pdCur . number_format((float)$payment['total_amount'], 2); ?></strong><div class="rh-page-head__meta"><?php echo ($payment['payment_type'] ?? '') === 'refund' ? 'The full amount refunded.' : 'The full amount received.'; ?></div></td></tr>
                        </tbody>
                    </table>
                </section>

                <?php if (!empty($refundsAgainst)): ?>
                    <section class="rh-panel rh-panel--flush">
                        <div class="rh-panel__head">
                            <h2 class="rh-panel__title">Refunds against this payment</h2>
                            <span class="rh-page-head__meta"><?php echo count($refundsAgainst); ?> total &middot; <?php echo $currency_symbol . number_format($totalRefundedHere, 2); ?> refunded<?php echo $pendingRefundHere > BALANCE_TOLERANCE ? ' &middot; ' . $currency_symbol . number_format($pendingRefundHere, 2) . ' pending' : ''; ?></span>
                        </div>
                        <div class="rh-panel__body">
                            <table class="acct-table">
                                <thead>
                                    <tr>
                                        <th>Reference</th>
                                        <th>Date</th>
                                        <th class="num">Amount</th>
                                        <th>Reason</th>
                                        <th>Status</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($refundsAgainst as $r): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($r['payment_reference']); ?></td>
                                            <td><?php echo date('M j, Y', strtotime($r['payment_date'])); ?></td>
                                            <td class="num"><strong><?php echo $currency_symbol . number_format((float)($r['refund_amount'] ?: $r['total_amount']), 0); ?></strong></td>
                                            <td><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', (string)($r['refund_reason'] ?? '-')))); ?></td>
                                            <td><?php echo $pd_row_pill($pd_row_state(['payment_type' => 'refund', 'refund_status' => (string)($r['refund_status'] ?? 'pending')] + $r)); ?></td>
                                            <td><a class="rh-mini-link" href="payment-details.php?id=<?php echo (int)$r['id']; ?>">View</a></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                <?php endif; ?>

                <?php if (!empty($otherPayments)): ?>
                    <section class="rh-panel rh-panel--flush">
                        <div class="rh-panel__head">
                            <h2 class="rh-panel__title">Other payments for this <?php echo htmlspecialchars(isset($pd_labels) ? strtolower($pd_labels['noun']) : 'record'); ?></h2>
                        </div>
                        <div class="rh-panel__body">
                            <table class="acct-table">
                                <thead>
                                    <tr>
                                        <th>Reference</th>
                                        <th>Date</th>
                                        <th class="num">Amount</th>
                                        <th>Status</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($otherPayments as $otherPayment): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($otherPayment['payment_reference']); ?></td>
                                            <td><?php echo date('M j, Y', strtotime($otherPayment['payment_date'])); ?></td>
                                            <td class="num"><strong><?php echo $currency_symbol; ?><?php echo number_format($otherPayment['total_amount'], 0); ?></strong></td>
                                            <td><?php echo $pd_row_pill($pd_row_state($otherPayment)); ?></td>
                                            <td><a class="rh-mini-link" href="payment-details.php?id=<?php echo (int)$otherPayment['id']; ?>">View</a></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                <?php endif; ?>
            </div>

            <aside class="rh-layout__side">
                <?php if ($bookingDetails): ?>
                    <section class="rh-panel">
                        <div class="rh-panel__head">
                            <h2 class="rh-panel__title"><?php echo htmlspecialchars($pd_labels['heading']); ?></h2>
                            <div class="rh-panel__actions">
                                <a href="<?php echo htmlspecialchars($pd_source_href); ?>" class="btn btn--secondary btn--sm">
                                    <i class="fas fa-external-link-alt"></i> View full <?php echo htmlspecialchars(strtolower($pd_labels['noun'])); ?>
                                </a>
                            </div>
                        </div>
                        <?php
                        $pd_amt = $bookingDetails['amounts'];
                        $pd_fmt = static function ($v) use ($currency_symbol) { return $currency_symbol . number_format((float)$v, 0); };
                        ?>
                        <table class="rh-kv no-auto-pagination">
                            <tbody>
                                <tr><th scope="row">Reference</th><td><?php echo htmlspecialchars((string)$bookingDetails['reference']); ?></td></tr>
                                <?php if ($bookingDetails['type'] === 'room'): ?>
                                    <tr><th scope="row">Room</th><td><?php echo htmlspecialchars((string)$bookingDetails['room']['name']); ?></td></tr>
                                    <tr><th scope="row">Guest</th><td><?php echo htmlspecialchars((string)$bookingDetails['guest']['name']); ?></td></tr>
                                    <tr><th scope="row">Email</th><td><?php echo htmlspecialchars((string)$bookingDetails['guest']['email']); ?></td></tr>
                                    <tr><th scope="row">Dates</th><td><?php echo date('M j, Y', strtotime($bookingDetails['dates']['check_in'])); ?> &ndash; <?php echo date('M j, Y', strtotime($bookingDetails['dates']['check_out'])); ?> (<?php echo (int)$bookingDetails['dates']['nights']; ?> nights)</td></tr>
                                    <?php if (!empty($bookingDetails['booked_rate']['ok'])): $pd_br = $bookingDetails['booked_rate']; ?>
                                        <tr><th scope="row">Booked at <i class="help" data-tip="The nightly price this guest booked at (VAT and levy included) times the nights. It never changes when the room price changes later; charge from this, not today's price.">?</i></th>
                                            <td><?php echo htmlspecialchars($pd_br['text']); ?><?php echo !empty($pd_br['cancelled']) ? ' <span class="rh-strip__sub">(booking cancelled)</span>' : ''; ?>
                                                <?php if ($pd_br['today_text'] !== ''): ?><br><small style="color:var(--rh-muted);"><?php echo htmlspecialchars($pd_br['today_text']); ?></small><?php endif; ?></td></tr>
                                    <?php endif; ?>
                                <?php elseif ($bookingDetails['type'] === 'conference'): ?>
                                    <tr><th scope="row">Organization</th><td><?php echo htmlspecialchars((string)$bookingDetails['organization']['name']); ?></td></tr>
                                    <tr><th scope="row">Contact</th><td><?php echo htmlspecialchars((string)$bookingDetails['organization']['contact_person']); ?></td></tr>
                                    <tr><th scope="row">Email</th><td><?php echo htmlspecialchars((string)$bookingDetails['organization']['email']); ?></td></tr>
                                    <tr><th scope="row">Event type</th><td><?php echo htmlspecialchars((string)$bookingDetails['event']['type']); ?></td></tr>
                                    <tr><th scope="row">Dates</th><td><?php echo date('M j, Y', strtotime($bookingDetails['event']['start_date'])); ?> &ndash; <?php echo date('M j, Y', strtotime($bookingDetails['event']['end_date'])); ?></td></tr>
                                <?php elseif (in_array($bookingDetails['type'], ['gym', 'event'], true)): ?>
                                    <tr><th scope="row"><?php echo htmlspecialchars($bookingDetails['person']['label']); ?></th><td><?php echo htmlspecialchars((string)$bookingDetails['person']['name']); ?></td></tr>
                                    <?php if (!empty($bookingDetails['person']['email'])): ?>
                                        <tr><th scope="row">Email</th><td><?php echo htmlspecialchars((string)$bookingDetails['person']['email']); ?></td></tr>
                                    <?php endif; ?>
                                    <?php foreach ($bookingDetails['detail_rows'] as $pd_dl => $pd_dv): ?>
                                        <tr><th scope="row"><?php echo htmlspecialchars($pd_dl); ?></th><td><?php echo htmlspecialchars((string)$pd_dv); ?></td></tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><th scope="row">Customer</th><td><?php echo htmlspecialchars((string)$bookingDetails['customer']['name']); ?></td></tr>
                                    <?php if (!empty($bookingDetails['customer']['table_number'])): ?>
                                        <tr><th scope="row">Table</th><td><?php echo htmlspecialchars((string)$bookingDetails['customer']['table_number']); ?></td></tr>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <tr><th scope="row"><?php echo $bookingDetails['type'] === 'room' ? 'Total (incl. VAT &amp; levy)' : 'Total'; ?></th><td><?php echo $pd_fmt($bookingDetails['type'] === 'room' ? $bookingTotalAmount : $pd_amt['total_amount']); ?><?php echo $bookingDetails['type'] === 'room' ? $pd_total_info : ''; ?></td></tr>
                                <?php if ($bookingDetails['type'] === 'restaurant'): ?>
                                    <tr><th scope="row">Est. stock cost</th><td><?php echo $pd_fmt($pd_amt['total_cost']); ?></td></tr>
                                <?php else: ?>
                                    <tr><th scope="row">Paid</th><td><?php echo $pd_fmt($pd_amt['amount_paid']); ?></td></tr>
                                    <tr><th scope="row">Due</th><td><strong class="<?php echo $pd_amt['amount_due'] > 0 ? 'rh-strip__value--alert' : 'rh-strip__value--ok'; ?>"><?php echo $pd_fmt($pd_amt['amount_due']); ?></strong></td></tr>
                                    <?php if ($bookingDetails['type'] === 'conference' && $pd_amt['deposit_required'] > 0): ?>
                                        <tr><th scope="row">Deposit</th><td><?php echo $pd_fmt($pd_amt['deposit_required']); ?> (paid <?php echo $pd_fmt($pd_amt['deposit_paid']); ?>)</td></tr>
                                    <?php endif; ?>
                                    <?php if (($pd_amt['vat_amount'] ?? 0) > 0): ?>
                                        <tr><th scope="row">VAT</th><td><?php echo $pd_fmt($pd_amt['vat_amount']); ?> (<?php echo htmlspecialchars((string)$pd_amt['vat_rate']); ?>%)</td></tr>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <tr><th scope="row">Status</th><td><?php echo $pd_pill((string)$bookingDetails['status']); ?></td></tr>
                            </tbody>
                        </table>
                    </section>
                <?php endif; ?>
            </aside>
        </div>
    </div>

    <?php if ($pdEdit !== null): $pdE = static function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }; ?>
    <!-- Edit payment (payment_edit): correct a payment already taken, with a reason -->
    <div class="modal-overlay" id="pdEditModal" aria-hidden="true" style="display:none;">
        <div class="modal-content pd-receipt-dialog rh-dialog-narrow" role="dialog" aria-modal="true" aria-labelledby="pdEditTitle">
            <div class="modal-header">
                <div>
                    <h3 id="pdEditTitle"><i class="fas fa-pen-to-square"></i> Edit payment</h3>
                    <div class="pd-receipt-ref"><?php echo $pdE($payment['payment_reference']); ?><?php echo $pdEdit['receipt'] !== '' ? ' &middot; receipt ' . $pdE($pdEdit['receipt']) : ''; ?></div>
                </div>
                <button type="button" class="modal-close" aria-label="Close" onclick="pdCloseEditModal()">&times;</button>
            </div>
            <form method="POST" action="payment-details.php?id=<?php echo (int)$paymentId; ?>" id="pdEditForm"
                data-admin-confirm="Save this correction to payment <?php echo $pdE($payment['payment_reference']); ?>? The booking balance, receipt and History will follow it."
                data-admin-confirm-title="Edit payment" data-admin-confirm-ok="Save correction" data-admin-confirm-icon="fa-pen-to-square">
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo $pdE($csrf_token ?? generateCsrfToken()); ?>">
                    <input type="hidden" name="action" value="edit_payment">
                    <div class="form-group">
                        <label for="pdEditAmount">Amount the guest paid (<?php echo $pdE($currency_symbol); ?>, incl. VAT) *</label>
                        <input type="number" step="0.01" min="0.01" name="edit_amount" id="pdEditAmount" class="form-control" required value="<?php echo $pdE(number_format($pdEdit['total'], 2, '.', '')); ?>">
                        <small>
                            Recorded now: <?php echo $pdE($currency_symbol . ' ' . number_format($pdEdit['total'], 2)); ?>.
                            The booking owed <?php echo $pdE($currency_symbol . ' ' . number_format(max(0, $pdEdit['owed_without']), 2)); ?> before this payment, so it can be at most that.
                            <?php if ($pdEdit['refunded'] > BALANCE_TOLERANCE): ?>
                                <?php echo $pdE($currency_symbol . ' ' . number_format($pdEdit['refunded'], 2)); ?> of it was already refunded or moved to a credit note, so it cannot go below that.
                            <?php endif; ?>
                        </small>
                        <p id="pdEditPreview" class="rh-live-note" aria-live="polite"></p>
                    </div>
                    <div class="form-group">
                        <label for="pdEditMethod">How the guest paid *</label>
                        <select name="edit_method" id="pdEditMethod" class="form-control" required>
                            <?php $pdMethods = rh_payment_edit_methods();
                            if (!isset($pdMethods[$pdEdit['method']]) && $pdEdit['method'] !== '') { $pdMethods = [$pdEdit['method'] => ucwords(str_replace('_', ' ', $pdEdit['method']))] + $pdMethods; }
                            foreach ($pdMethods as $pdMv => $pdMl): ?>
                                <option value="<?php echo $pdE($pdMv); ?>"<?php echo $pdMv === $pdEdit['method'] ? ' selected' : ''; ?>><?php echo $pdE($pdMl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="pdEditDate">Payment date *</label>
                        <input type="date" name="edit_date" id="pdEditDate" class="form-control" required max="<?php echo $pdE($pdEdit['today']); ?>" value="<?php echo $pdE($pdEdit['date']); ?>">
                        <p id="pdEditPastDay" class="rh-review-card rh-review-card--warn" style="display:none;"></p>
                    </div>
                    <div class="form-group">
                        <label for="pdEditRef">Transaction reference</label>
                        <input type="text" name="edit_reference" id="pdEditRef" class="form-control" maxlength="100" value="<?php echo $pdE($pdEdit['reference']); ?>" placeholder="Bank ref, mobile money ID, cheque no...">
                    </div>
                    <div class="form-group">
                        <label for="pdEditNotes">Notes</label>
                        <textarea name="edit_notes" id="pdEditNotes" class="form-control" rows="2" maxlength="1000"><?php echo $pdE($pdEdit['notes']); ?></textarea>
                    </div>
                    <div class="form-group">
                        <label for="pdEditReason">Reason for the change *</label>
                        <textarea name="edit_reason" id="pdEditReason" class="form-control" rows="2" maxlength="500" required minlength="3" placeholder="Example: guest paid part only, recorded as full by mistake"></textarea>
                        <small>Shown in the payment's and the booking's History with who changed what.</small>
                    </div>
                    <label class="rh-check rh-check--top">
                        <input type="checkbox" name="edit_email_guest" value="1" id="pdEditEmail"<?php echo $pdEdit['email'] === '' ? ' disabled' : ''; ?>>
                        <span><?php echo $pdEdit['email'] !== ''
                            ? 'Email the guest a corrected receipt (to ' . $pdE($pdEdit['email']) . ')'
                            : 'Email the guest a corrected receipt (no email address on file)'; ?>
                            <small>Left unticked, nothing is sent; the receipt on file still shows the corrected amount<?php echo $pdEdit['receipt'] !== '' ? ', marked "Corrected receipt", with the same number' : ''; ?>.</small></span>
                    </label>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="pdCloseEditModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="pdEditSubmit"><i class="fas fa-check"></i> Save correction</button>
                </div>
            </form>
        </div>
    </div>
    <script>
    (function () {
        const d = <?php echo json_encode(['total' => $pdEdit['total'], 'owed' => $pdEdit['owed_without'], 'refunded' => $pdEdit['refunded'], 'date' => $pdEdit['date'], 'today' => $pdEdit['today'], 'cur' => (string)$currency_symbol], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const tol = 0.01;
        function fmt(n) { return d.cur + ' ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
        function el(id) { return document.getElementById(id); }
        function niceDate(s) { const t = new Date(s + 'T00:00:00'); return isNaN(t) ? s : t.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }); }
        function sync() {
            const amt = parseFloat(el('pdEditAmount').value || '0');
            const p = el('pdEditPreview');
            let ok = true;
            if (!(amt > 0)) {
                p.textContent = 'Enter the amount the guest actually paid (more than zero).'; p.style.color = '#b42318'; ok = false;
            } else if (amt + tol < d.refunded) {
                p.textContent = 'Too low: ' + fmt(d.refunded) + ' of this payment was already refunded or moved to a credit note.'; p.style.color = '#b42318'; ok = false;
            } else if (amt > d.total + tol && amt > d.owed + tol) {
                p.textContent = 'Too high: the booking owed ' + fmt(Math.max(0, d.owed)) + ' before this payment. Record any extra as a new payment.'; p.style.color = '#b42318'; ok = false;
            } else {
                const due = Math.max(0, d.owed - amt);
                p.textContent = 'After saving: this is a ' + (amt + tol >= d.owed ? 'full' : 'part') + ' payment and the booking owes ' + fmt(due) + '.';
                p.style.color = '';
            }
            el('pdEditSubmit').disabled = !ok;
            const dt = el('pdEditDate').value;
            const day = (d.date < d.today) ? d.date : ((dt && dt < d.today) ? dt : '');
            const w = el('pdEditPastDay');
            if (day) {
                w.textContent = 'This payment is dated ' + niceDate(day) + '. Saving changes that day\'s End of Day figures, so a copy printed or emailed earlier will be out of date. The change is kept in History.';
                w.style.display = '';
            } else {
                w.style.display = 'none';
            }
        }
        window.pdOpenEditModal = function () {
            const m = el('pdEditModal');
            if (m) { m.style.display = 'flex'; m.setAttribute('aria-hidden', 'false'); }
            sync();
            setTimeout(function () { el('pdEditAmount').focus(); }, 60);
        };
        window.pdCloseEditModal = function () {
            const m = el('pdEditModal');
            if (m) { m.style.display = 'none'; m.setAttribute('aria-hidden', 'true'); }
        };
        el('pdEditAmount').addEventListener('input', sync);
        el('pdEditDate').addEventListener('change', sync);
        el('pdEditModal').addEventListener('click', function (e) { if (e.target === this) { window.pdCloseEditModal(); } });
        <?php if (!empty($_GET['edit'])): ?>
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', window.pdOpenEditModal); } else { window.pdOpenEditModal(); }
        <?php endif; ?>
    }());
    </script>
    <?php endif; ?>

    <!-- Send Receipt Modal -->
    <div class="modal-overlay" id="pdReceiptModal" aria-hidden="true" style="display:none;">
        <div class="modal-content pd-receipt-dialog" role="dialog" aria-modal="true" aria-labelledby="pdReceiptTitle">
            <div class="modal-header">
                <div>
                    <h3 id="pdReceiptTitle"><i class="fas fa-paper-plane"></i> Send Receipt</h3>
                    <div class="pd-receipt-ref" id="pdReceiptRef"><?php echo htmlspecialchars($payment['payment_reference'] ?? ''); ?></div>
                </div>
                <button type="button" class="modal-close" aria-label="Close" onclick="pdCloseReceiptModal()">&times;</button>
            </div>
            <div class="modal-body">
                <div class="pd-receipt-grid">
                    <div>
                        <label for="pdReceiptEmail">Email</label>
                        <input type="email" id="pdReceiptEmail" placeholder="guest@example.com" value="<?php echo htmlspecialchars((string)($payment['customer_email'] ?? '')); ?>">
                        <button type="button" id="pdReceiptEmailBtn" class="btn btn-primary pd-receipt-send" onclick="pdSendReceipt('email')"><i class="fas fa-envelope"></i> Send email</button>
                        <div id="pdReceiptEmailStatus" class="pd-receipt-status"></div>
                    </div>
                    <div>
                        <label for="pdReceiptPhone">WhatsApp</label>
                        <input type="tel" id="pdReceiptPhone" placeholder="+265 999 123 456" value="<?php echo htmlspecialchars(preg_replace('/[^0-9+]/', '', (string)($payment['customer_phone'] ?? ''))); ?>">
                        <button type="button" id="pdReceiptWhatsAppBtn" class="btn btn-success pd-receipt-send" onclick="pdSendReceipt('whatsapp')"><i class="fab fa-whatsapp"></i> Send WhatsApp</button>
                        <div id="pdReceiptWhatsAppStatus" class="pd-receipt-status"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <?php if (($payment['booking_type'] ?? '') === 'restaurant' && !empty($payment['booking_id'])): ?>
                    <a href="stock-receipt.php?id=<?php echo (int)$payment['booking_id']; ?>&amp;print=1" target="_blank" rel="noopener" class="btn btn-secondary"><i class="fas fa-print"></i> Print</a>
                <?php endif; ?>
                <button type="button" class="btn-primary" onclick="pdCloseReceiptModal()">Done</button>
            </div>
        </div>
    </div>

    <script>
    (function () {
        const pdCsrfToken = <?php echo json_encode(generateCsrfToken()); ?>;
        let pdReceiptId = 0;
        let pdReceiptMode = 'payment'; // 'payment' | 'order'

        function pdOpenReceiptModal(id, mode) {
            pdReceiptId = id;
            pdReceiptMode = mode || 'payment';
            document.getElementById('pdReceiptEmailStatus').textContent = '';
            document.getElementById('pdReceiptWhatsAppStatus').textContent = '';
            ['pdReceiptEmailBtn', 'pdReceiptWhatsAppBtn'].forEach(function (bid) {
                const b = document.getElementById(bid);
                if (b) { b.disabled = false; b.style.opacity = '1'; }
            });
            const modal = document.getElementById('pdReceiptModal');
            if (modal) { modal.style.display = 'flex'; modal.setAttribute('aria-hidden', 'false'); }
        }

        function pdCloseReceiptModal() {
            const modal = document.getElementById('pdReceiptModal');
            if (modal) { modal.style.display = 'none'; modal.setAttribute('aria-hidden', 'true'); }
        }

        async function pdSendReceipt(channel) {
            if (!pdReceiptId) return;
            const isEmail = channel === 'email';
            const recipient = (isEmail
                ? document.getElementById('pdReceiptEmail').value
                : document.getElementById('pdReceiptPhone').value
            ).trim();
            if (!recipient) {
                const sid = isEmail ? 'pdReceiptEmailStatus' : 'pdReceiptWhatsAppStatus';
                document.getElementById(sid).innerHTML = '<span style="color:#dc2626;">Enter ' + (isEmail ? 'an email address' : 'a phone number') + '.</span>';
                return;
            }

            const btnId = isEmail ? 'pdReceiptEmailBtn' : 'pdReceiptWhatsAppBtn';
            const statusId = isEmail ? 'pdReceiptEmailStatus' : 'pdReceiptWhatsAppStatus';
            const btn = document.getElementById(btnId);
            const statusEl = document.getElementById(statusId);
            btn.disabled = true;
            btn.style.opacity = '0.6';
            statusEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending…';
            statusEl.style.color = '#6c757d';

            try {
                let url, fd;
                if (pdReceiptMode === 'order') {
                    // Restaurant/POS order — use stock-receipt.php
                    fd = new FormData();
                    fd.append('csrf_token', pdCsrfToken);
                    fd.append('action', isEmail ? 'email_receipt' : 'whatsapp_receipt');
                    fd.append('order_id', String(pdReceiptId));
                    fd.append('recipient', recipient);
                    url = 'stock-receipt.php?id=' + pdReceiptId;
                } else {
                    // Hotel / conference payment — use ajax-receipt.php
                    fd = new FormData();
                    fd.append('csrf_token', pdCsrfToken);
                    fd.append('payment_id', String(pdReceiptId));
                    fd.append('action', isEmail ? 'email' : 'whatsapp');
                    fd.append('recipient', recipient);
                    url = 'ajax-receipt.php';
                }

                const r = await fetch(url, {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: fd,
                    credentials: 'same-origin',
                });
                const j = await r.json();

                if (j.ok) {
                    if (!isEmail && j.url) {
                        window.open(j.url, '_blank', 'noopener');
                    }
                    statusEl.innerHTML = '<i class="fas fa-check-circle" style="color:#16a34a;"></i> ' + (j.message || 'Sent');
                    statusEl.style.color = '#16a34a';
                } else {
                    statusEl.innerHTML = '<i class="fas fa-times-circle" style="color:#dc2626;"></i> ' + (j.error || 'Failed');
                    statusEl.style.color = '#dc2626';
                    btn.disabled = false;
                    btn.style.opacity = '1';
                }
            } catch (err) {
                statusEl.innerHTML = '<i class="fas fa-times-circle" style="color:#dc2626;"></i> Network error';
                statusEl.style.color = '#dc2626';
                btn.disabled = false;
                btn.style.opacity = '1';
            }
        }

        // Close on overlay click
        document.getElementById('pdReceiptModal').addEventListener('click', function (e) {
            if (e.target === this) pdCloseReceiptModal();
        });

        // Expose to inline onclick handlers
        window.pdOpenReceiptModal = pdOpenReceiptModal;
        window.pdCloseReceiptModal = pdCloseReceiptModal;
        window.pdSendReceipt = pdSendReceipt;

        <?php if (!empty($_GET['new_payment'])): ?>
        // Auto-open receipt modal when redirected here after a new payment
        document.addEventListener('DOMContentLoaded', function () {
            pdOpenReceiptModal(
                <?php echo ($payment['booking_type'] === 'restaurant' && !empty($payment['booking_id'])) ? (int)$payment['booking_id'] : $paymentId; ?>,
                '<?php echo ($payment['booking_type'] === 'restaurant' && !empty($payment['booking_id'])) ? 'order' : 'payment'; ?>'
            );
        });
        <?php endif; ?>
    }());
    </script>

    <?php require_once __DIR__ . '/includes/history-panel.php'; ?>
    <?php require_once 'includes/admin-footer.php'; ?>

