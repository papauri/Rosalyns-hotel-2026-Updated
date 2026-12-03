<?php
// Include admin initialization (PHP-only, no HTML output)
require_once 'admin-init.php';
/** @var string $csrf_token */

require_once '../config/email.php';
require_once '../config/invoice.php';
require_once 'includes/finance-schema.php';
require_once 'includes/booking-lifecycle.php';
require_once 'includes/finance-account-sync.php';
require_once '../includes/idempotency.php';
require_once '../includes/finance-sequences.php';
require_once '../config/credit-notes.php';
require_once '../includes/booked-rate.php';

$user = [
    'id' => $_SESSION['admin_user_id'],
    'username' => $_SESSION['admin_username'],
    'role' => $_SESSION['admin_role'],
    'full_name' => $_SESSION['admin_full_name']
];
$site_name = getSetting('site_name');
$currency_symbol = getSetting('currency_symbol');
$csrf_token = $csrf_token ?? generateCsrfToken();
$conferenceFields = finance_conference_fields($pdo);
$paymentTransactionColumn = finance_payment_transaction_column($pdo);
finance_ensure_sequence_tables($pdo);

// Get VAT settings
$vatEnabled = rh_vat_enabled();
$vatRate = $vatEnabled ? (float)getSetting('vat_rate') : 0;

// Whole-group payment preview (owner 2026-11-13): read-only JSON for the Record payment dialogs (this page and the
// Bookings list). Is the room in a group, what each room owes, and how an amount would be split. Writes nothing.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['rh_group_split'])) {
    require_once __DIR__ . '/includes/group-payment.php';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!hasPermission((int)($user['id'] ?? 0), 'payment_add') || !(function_exists('moduleEnabled') && moduleEnabled('bookings'))) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'You do not have permission to record payments.']);
        exit;
    }
    try {
        echo json_encode(rh_group_pay_preview($pdo, (int)($_GET['booking_id'] ?? 0), max(0.0, (float)($_GET['amount'] ?? 0))));
    } catch (Throwable $e) {
        error_log('payment-add group split preview: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => 'Could not read the group. Try again.']);
    }
    exit;
}

// Check if editing existing payment
$editId = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;
$payment = null;

if ($editId) {
    $stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$editId]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        $_SESSION['alert'] = ['type' => 'info', 'message' => 'Payment not found. It may have been deleted or does not exist.'];
        header('Location: payments.php');
        exit;
    }
}

// Refund rows are never edited through this form: their lifecycle (pending ->
// processing -> completed/failed) is the "Settle refund" action on the details page.
if ($payment && (string)($payment['payment_type'] ?? '') === 'refund') {
    $_SESSION['alert'] = ['type' => 'info', 'message' => 'Refund records cannot be edited here. Use "Settle refund" on the payment details page to move a refund through pending, processing, completed or failed.'];
    header('Location: payment-details.php?id=' . (int)$editId);
    exit;
}

// A payment that was received (owner 2026-11-12) is corrected only with "Edit payment" on its details page: the
// Edit payments permission, a reason, the booking-balance limits and History. This form keeps editing pending rows.
if ($payment && in_array((string)($payment['payment_status'] ?? ''), ['completed', 'paid', 'partially_refunded', 'refunded'], true)) {
    $paEditAllowed = hasPermission((int)($user['id'] ?? 0), 'payment_edit');
    $_SESSION['alert'] = $paEditAllowed
        ? ['type' => 'info', 'message' => 'A payment that was received is corrected here, with a reason.']
        : ['type' => 'error', 'message' => 'This payment was already received. It can only be corrected from this page by someone with the Edit payments permission.'];
    header('Location: payment-details.php?id=' . (int)$editId . ($paEditAllowed ? '&edit=1' : ''));
    exit;
}

// An original that already has refunds against it keeps its amount and status: both are
// owned by the refund records. The amount can never be edited below what was refunded.
$editLocked = false;
$editRefundedTotal = 0.0;
if ($payment) {
    $rfSumStmt = $pdo->prepare("
        SELECT COALESCE(SUM(COALESCE(refund_amount, total_amount)), 0) FROM payments
        WHERE original_payment_id = ? AND payment_type = 'refund' AND deleted_at IS NULL
          AND refund_status IN ('pending','processing','completed')
    ");
    $rfSumStmt->execute([$editId]);
    $editRefundedTotal = round((float)$rfSumStmt->fetchColumn(), 2);
    $editLocked = in_array((string)$payment['payment_status'], ['refunded', 'partially_refunded'], true);
}

$paymentTransactionValue = $payment[$paymentTransactionColumn] ?? '';

// Module flags — the booking picker only offers account types whose module
// is enabled for this installation's business preset. Gym and event carry
// receivable balances too, so they are collectible here (not just from their
// own inquiry pages).
$pa_mod_bookings = function_exists('moduleEnabled') && moduleEnabled('bookings');
$pa_mod_conf     = function_exists('moduleEnabled') && moduleEnabled('conference');
$pa_mod_gym      = function_exists('moduleEnabled') && moduleEnabled('gym');
$pa_mod_event    = function_exists('isEventsEnabled') && isEventsEnabled();
$pa_any_booking  = $pa_mod_bookings || $pa_mod_conf || $pa_mod_gym || $pa_mod_event;
$pa_default_type = $pa_mod_bookings ? 'room' : ($pa_mod_conf ? 'conference' : ($pa_mod_gym ? 'gym' : ($pa_mod_event ? 'event' : 'room')));

// Get booking type and ID from query params for new payment
$bookingType = isset($_GET['booking_type']) ? $_GET['booking_type'] : '';
$bookingId = isset($_GET['booking_id']) ? (int)$_GET['booking_id'] : 0;

// Pre-fill from existing payment or query params
if ($payment) {
    $bookingType = $payment['booking_type'];
    $bookingId = $payment['booking_id'];
}

// Get booking details
$bookingDetails = null;
$outstandingAmount = 0;

if ($bookingType && $bookingId) {
    if ($bookingType === 'room') {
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
                b.total_amount,
                b.folio_charges_total,
                b.amount_paid,
                b.amount_due,
                b.vat_rate,
                b.check_in_date,
                b.check_out_date,
                r.name as room_name
            FROM bookings b
            LEFT JOIN rooms r ON b.room_id = r.id
            WHERE b.id = ?
        ");
        $stmt->execute([$bookingId]);
        $bookingDetails = $stmt->fetch(PDO::FETCH_ASSOC);

        // Calculate folio summary for accurate totals
        $folioSummary = getBookingFolioSummary($bookingId);
        $outstandingAmount = $folioSummary['balance_due'] ?? $bookingDetails['amount_due'] ?? 0;
    } elseif ($bookingType === 'conference') {
        $stmt = $pdo->prepare("
            SELECT
                ci.id,
                ci.{$conferenceFields['reference']} as enquiry_reference,
                ci.{$conferenceFields['company']} as organization_name,
                ci.{$conferenceFields['contact_name']} as contact_name,
                ci.{$conferenceFields['email']} as contact_email,
                ci.total_amount,
                ci.amount_paid,
                ci.amount_due,
                ci.vat_rate,
                ci.{$conferenceFields['start_date']} as start_date,
                ci.{$conferenceFields['end_date']} as end_date,
                ci.deposit_required,
                ci.deposit_paid
            FROM conference_inquiries ci
            WHERE ci.id = ?
        ");
        $stmt->execute([$bookingId]);
        $bookingDetails = $stmt->fetch(PDO::FETCH_ASSOC);
        $outstandingAmount = $bookingDetails['amount_due'] ?? 0;
    } elseif ($bookingType === 'gym') {
        $stmt = $pdo->prepare("
            SELECT id, reference_number AS enquiry_reference, name AS contact_name,
                   name AS organization_name, email AS contact_email,
                   total_amount, total_with_vat, amount_paid, amount_due, vat_rate,
                   created_at AS start_date, preferred_date AS end_date,
                   deposit_required, deposit_paid
            FROM gym_inquiries WHERE id = ?
        ");
        $stmt->execute([$bookingId]);
        $bookingDetails = $stmt->fetch(PDO::FETCH_ASSOC);
        $outstandingAmount = $bookingDetails['amount_due'] ?? 0;
    } elseif ($bookingType === 'event') {
        $stmt = $pdo->prepare("
            SELECT id, reference_number AS enquiry_reference, name AS contact_name,
                   name AS organization_name, email AS contact_email,
                   total_amount, total_with_vat, amount_paid, amount_due, vat_rate,
                   created_at AS start_date, created_at AS end_date,
                   deposit_required, deposit_paid
            FROM event_inquiries WHERE id = ?
        ");
        $stmt->execute([$bookingId]);
        $bookingDetails = $stmt->fetch(PDO::FETCH_ASSOC);
        $outstandingAmount = $bookingDetails['amount_due'] ?? 0;
    }
}

// Unified card display figures. "Total" must be the GROSS grand total (incl. VAT
// and, for rooms, folio extras) so it always equals Paid + Outstanding and can
// never read lower than the amount due. total_amount alone is the net base.
$paidDisplay = (float)($bookingDetails['amount_paid'] ?? 0);
$grandTotalDisplay = $paidDisplay + (float)$outstandingAmount;
// Room bookings: the nightly price the guest BOOKED at and the nights (owner 2026-11-09), so nobody charges today's price.
$paBookedRate = ($bookingType === 'room' && $bookingDetails) ? rh_booked_rate_for_booking($pdo, (int)$bookingId) : null;
// Whole-group payment (owner 2026-11-13): how many rooms of this booking's group count (one cheap query). Only a group
// (2+) makes the page ask "This room only / Whole group"; a single booking never runs the group check.
$paGroupRooms = 1;
if (!$editId && $bookingType === 'room' && $bookingDetails) {
    require_once __DIR__ . '/includes/group-payment.php';
    $paGroupRooms = (int)(rh_group_pay_counts($pdo, [(int)$bookingId])[(int)$bookingId] ?? 1);
}
// Company pays later: a new payment on an on-account room booking asks who paid (guest / company), nothing preselected.
$paPreSplit = null;
if (!$editId && $bookingType === 'room' && $bookingDetails) {
    require_once __DIR__ . '/../includes/billing-accounts.php';
    $paPreSplit = rh_booking_bill_split($pdo, (int)$bookingId);
    if (empty($paPreSplit['on_account'])) {
        $paPreSplit = null;
    }
}

// Process form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'Security token invalid. Refresh and try again.'];
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'payment-add.php'));
        exit;
    }

    // Idempotency: redirect to existing payment if this client_uuid was already used.
    // Edits (?edit=N) bypass this — user is intentionally re-saving the same row.
    $__incomingClientUuid = $_POST['client_uuid'] ?? null;
    // Serialise same-uuid submissions (double click / retried tap): the second request waits here until
    // the first has finished, then finds the payment it recorded below. The lock frees when this request ends.
    if (!$editId && ($__idemKey = idem_normalize_uuid($__incomingClientUuid))) {
        if ((int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote('rh_idem_pay_' . md5($__idemKey)) . ', 15)')->fetchColumn() !== 1) {
            // The first click is still being saved: never risk recording the payment twice.
            http_response_code(409);
            echo '<!doctype html><meta charset="utf-8"><title>Still saving</title><body style="font-family:system-ui,sans-serif;max-width:560px;margin:60px auto;padding:0 16px;line-height:1.6">'
                . '<h1 style="font-size:1.3rem">This payment is still being saved</h1>'
                . '<p>It was submitted twice (a double click or a retry) and the first copy is still saving. To avoid recording it twice, this second copy was not saved.</p>'
                . '<p><a href="payments.php">Open the Payments list</a> and check for it before trying again.</p></body>';
            exit;
        }
    }
    if (!$editId && ($__existingPayment = idem_find_existing_payment($pdo, $__incomingClientUuid))) {
        $_SESSION['alert'] = ['type' => 'success', 'message' => 'Payment already recorded (' . htmlspecialchars((string)$__existingPayment['payment_reference']) . '). Duplicate submission ignored.'];
        header('Location: payment-details.php?id=' . (int)$__existingPayment['id']);
        exit;
    }
    $bookingType = $_POST['booking_type'] ?? '';
    $bookingId = (int)($_POST['booking_id'] ?? 0);
    $paymentAmount = (float)($_POST['payment_amount'] ?? 0);
    $paymentDate = $_POST['payment_date'] ?? date('Y-m-d');
    $paymentMethod = $_POST['payment_method'] ?? '';
    $paymentStatus = (string)($_POST['payment_status'] ?? '');
    // Record payment is for money that has arrived (owner 2026-12-04): a NEW payment is always 'completed',
    // whatever status is posted. Part or full payment is set from the amount (payment_type), never from a status.
    if (!$editId) {
        $paymentStatus = 'completed';
    }
    $transactionReference = $_POST['transaction_reference'] ?? '';
    $notes = $_POST['notes'] ?? '';
    // Strip newlines before storage to prevent email header injection
    $ccEmails = str_replace(["\r", "\n"], '', $_POST['cc_emails'] ?? '');
    $processedBy = $user['full_name'] ?? ($user['username'] ?? 'System');

    if ($editId && $payment) {
        // The account a payment belongs to never changes through an edit.
        $bookingType = (string)$payment['booking_type'];
        $bookingId   = (int)$payment['booking_id'];
        if ($editLocked) {
            // Amount and status belong to the refund records once refunds exist.
            $paymentAmount = (float)$payment['total_amount'];
            $paymentStatus = (string)$payment['payment_status'];
        }
    }

    $allowedPaymentTypes = ['room', 'conference', 'restaurant', 'gym', 'event'];
    $typeEnabled = [
        'room'       => $pa_mod_bookings,
        'conference' => $pa_mod_conf,
        'gym'        => $pa_mod_gym,
        'event'      => $pa_mod_event,
    ];
    // Existing ledger rows must remain editable even if their module/preset is
    // currently off, or if they are POS/restaurant rows created by the till.
    $editingExistingPaymentType = $editId && $payment && $bookingType === (string)($payment['booking_type'] ?? '');

    // Validate
    if (!in_array($bookingType, $allowedPaymentTypes, true)
        || (!$editingExistingPaymentType && empty($typeEnabled[$bookingType]))) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'This account type is not available for the active preset.'];
    } elseif (!$bookingId || !$paymentMethod) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'Please fill in all required fields'];
    } elseif ($paymentAmount <= 0) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'Payment amount must be greater than zero'];
    } elseif ($paymentAmount > 99999999) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'Payment amount exceeds the maximum allowed value'];
    } elseif ($editId && $payment && !$editLocked && !isset(rh_payment_add_status_choices($payment)[$paymentStatus])) {
        // A pending / part entry is either money received now or cancelled; a cancelled entry stays cancelled.
        $_SESSION['alert'] = ['type' => 'error', 'message' => in_array((string)$payment['payment_status'], ['completed', 'paid', 'cancelled'], true)
            ? 'Invalid payment status.'
            : 'Choose "Money received" or "Cancel this entry". Nothing was changed.'];
    } elseif (!in_array($paymentStatus, ['pending', 'partial', 'paid', 'completed', 'cancelled', 'refunded', 'partially_refunded'], true)) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'Invalid payment status.'];
    } elseif (in_array($paymentStatus, ['refunded', 'partially_refunded'], true) && !($editId && $editLocked)) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'Refunded statuses are set by the refund process only. Use "Process Refund" on the payment details page.'];
    } elseif ($editId && $payment && $editRefundedTotal > 0 && $paymentAmount + BALANCE_TOLERANCE < $editRefundedTotal) {
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'This payment already has ' . $currency_symbol . number_format($editRefundedTotal, 2) . ' refunded against it, so the amount cannot be lowered below that.'];
    } elseif (
        $editId && $payment
        && in_array((string)$payment['payment_status'], ['completed', 'paid'], true)
        && in_array($paymentStatus, ['refunded', 'cancelled'], true)
    ) {
        // A payment that was actually collected must not be un-collected by editing
        // its status directly — that removes it from the paid total with no refund
        // row, no refund_amount, and no money-out audit trail. Route through the
        // dedicated refund flow instead, which creates a proper refund record.
        $_SESSION['alert'] = ['type' => 'error', 'message' => 'This payment has already been collected. Use "Process Refund" from the payment details page to refund it — changing the status here would remove it from the books with no refund record.'];
    } else {
        try {
            if ($editId) {
                // Update existing payment. The entered amount is the GROSS received. The row
                // keeps its OWN stored VAT ratio (set pro rata when it was recorded) so editing
                // never re-prices it at today's rate: payment_amount (NET) + vat_amount = total_amount.
                $storedTotal = (float)$payment['total_amount'];
                $storedVat   = (float)$payment['vat_amount'];
                $paymentVatRate = (float)$payment['vat_rate'];
                $totalAmount = $paymentAmount;                       // gross = what was received
                if (abs($paymentAmount - $storedTotal) <= BALANCE_TOLERANCE) {
                    $totalAmount      = $storedTotal;
                    $paymentVatAmount = $storedVat;
                } elseif ($storedTotal > BALANCE_TOLERANCE && $storedVat > 0.001) {
                    $paymentVatAmount = round($paymentAmount * ($storedVat / $storedTotal), 2);
                } else {
                    $paymentVatAmount = 0.0;
                }
                $paymentNet  = round($totalAmount - $paymentVatAmount, 2);

                $updateFields = [
                    'payment_date = ?',
                    'payment_amount = ?',
                    'payment_method = ?',
                    'payment_status = ?',
                    'status = ?',
                    "{$paymentTransactionColumn} = ?",
                    'notes = ?',
                    'cc_emails = ?',
                    'processed_by = ?'
                ];

                $params = [
                    $paymentDate,
                    $paymentNet,
                    $paymentMethod,
                    $paymentStatus,
                    rh_legacy_payment_status((string)$paymentStatus),
                    $transactionReference ?: null,
                    $notes ?: null,
                    $ccEmails ?: null,
                    $processedBy
                ];

                $updateFields[] = 'vat_rate = ?';
                $updateFields[] = 'vat_amount = ?';
                $updateFields[] = 'total_amount = ?';
                $params[] = $paymentVatRate;
                $params[] = $paymentVatAmount;
                $params[] = $totalAmount;

                $pdo->beginTransaction();

                // Re-read the row under lock: refund state may have changed since the form loaded.
                $lockEdit = $pdo->prepare("SELECT payment_status, payment_type, receipt_number FROM payments WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
                $lockEdit->execute([$editId]);
                $lockedRow = $lockEdit->fetch(PDO::FETCH_ASSOC);
                if (!$lockedRow || (string)$lockedRow['payment_type'] === 'refund') {
                    throw new Exception('This payment can no longer be edited.');
                }
                $lockRefunds = $pdo->prepare("
                    SELECT COALESCE(SUM(COALESCE(refund_amount, total_amount)), 0) FROM payments
                    WHERE original_payment_id = ? AND payment_type = 'refund' AND deleted_at IS NULL
                      AND refund_status IN ('pending','processing','completed')
                ");
                $lockRefunds->execute([$editId]);
                $lockedRefunded = round((float)$lockRefunds->fetchColumn(), 2);
                if ($lockedRefunded > 0 && (
                    in_array((string)$lockedRow['payment_status'], ['refunded', 'partially_refunded'], true)
                    || $paymentStatus !== (string)$lockedRow['payment_status']
                    || $totalAmount + BALANCE_TOLERANCE < $lockedRefunded
                )) {
                    throw new Exception('Refunds were recorded against this payment while you were editing. Reload the page; its amount and status are now managed by the refund records.');
                }
                // A payment cancelled with its booking stays cancelled (same rule as the API).
                if ((string)$lockedRow['payment_status'] === 'cancelled' && $paymentStatus !== 'cancelled') {
                    throw new Exception('This payment was cancelled and cannot be reopened. Record a new payment instead.');
                }

                $needsReceiptNumber = in_array($paymentStatus, ['completed', 'paid'], true)
                    && !in_array((string)$lockedRow['payment_status'], ['completed', 'paid'], true)
                    && !$lockedRow['receipt_number'];

                if ($needsReceiptNumber) {
                    $updateFields[] = 'receipt_number = ?';
                    $params[] = finance_next_receipt_number($pdo, $paymentDate);
                }

                $params[] = $editId;

                $sql = "UPDATE payments SET " . implode(', ', $updateFields) . ", updated_at = NOW() WHERE id = ?";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);

                rh_log_payment_audit($pdo, $editId, (string)($payment['payment_reference'] ?? ''), 'edited', [
                    'payment_date'          => [$payment['payment_date'] ?? null, $paymentDate],
                    'total_amount'          => [$payment['total_amount'] ?? null, $totalAmount],
                    'payment_method'        => [$payment['payment_method'] ?? null, $paymentMethod],
                    'payment_status'        => [$lockedRow['payment_status'] ?? null, $paymentStatus],
                    'transaction_reference' => [$payment[$paymentTransactionColumn] ?? null, $transactionReference ?: null],
                    'notes'                 => [$payment['notes'] ?? null, $notes ?: null],
                ], (int)($user['id'] ?? 0), (string)($user['full_name'] ?? ($user['username'] ?? '')));

                // Update account totals (every receivable type; restaurant has no balance row)
                if (!rh_sync_account_payments($pdo, $bookingType, $bookingId)) {
                    throw new Exception('Could not recalculate the account balance.');
                }

                // Raising an amount (or marking a pending payment collected) may overpay the
                // account: the excess lives only in a credit note, same as when recording a payment.
                $editOverpayCn = null;
                if (in_array($bookingType, ['room', 'conference', 'gym', 'event'], true) && in_array($paymentStatus, ['completed', 'paid'], true)) {
                    $wasCollected = in_array((string)$lockedRow['payment_status'], ['completed', 'paid'], true);
                    $editMaxExcess = $wasCollected ? round($totalAmount - $storedTotal, 2) : round($totalAmount, 2);
                    if ($editMaxExcess > BALANCE_TOLERANCE) {
                        $editCredit = rh_account_credit_owed($pdo, $bookingType, (int)$bookingId);
                        if (min($editCredit, $editMaxExcess) > BALANCE_TOLERANCE && empty($_POST['confirm_overpay'])) {
                            throw new Exception(rh_payment_overpay_message());
                        }
                        $editOverpayCn = rh_auto_credit_overpayment($pdo, $bookingType, (int)$bookingId, $editMaxExcess, (string)$payment['payment_reference'], (int)$user['id']);
                    }
                }

                $pdo->commit();

                if ($editOverpayCn) {
                    // History, after the commit: the edit moved the extra into a credit note. Never blocks the saved edit.
                    try {
                        rh_log_payment_audit($pdo, $editId, (string)($payment['payment_reference'] ?? ''), 'overpay_credit_note', [], (int)($user['id'] ?? 0),
                            (string)($user['full_name'] ?? ($user['username'] ?? '')), 'Credit note ' . $editOverpayCn['credit_note_number'] . ' for '
                            . number_format((float)$editOverpayCn['excess'], 2) . ' issued for the amount over what was owed'
                            . (!empty($_POST['confirm_overpay']) ? ' (overpay box ticked).' : '.'));
                    } catch (Throwable $histEx) {
                        error_log('payment-add edit history log: ' . $histEx->getMessage());
                    }
                }

                // Audit trail: log every payment edit with before/after details
                rh_log_event('payment-add', 'info', 'Payment record updated', [
                    'payment_id'   => $editId,
                    'booking_type' => $bookingType,
                    'booking_id'   => $bookingId,
                    'amount'       => $totalAmount,
                    'status'       => $paymentStatus,
                    'method'       => $paymentMethod,
                    'by'           => $user['username'] ?? null,
                ]);

                // A pending payment marked completed/paid is money received now: send its receipt (once; a
                // payment that already had its receipt emailed is skipped by receipt_auto_send).
                $editReceiptNotice = '';
                if (in_array($paymentStatus, ['completed', 'paid'], true)) {
                    require_once __DIR__ . '/../config/receipts.php';
                    // Only a pending -> collected move is new money; a plain edit of an already-collected payment must
                    // never re-issue the paid-in-full statement.
                    $editIsNewMoney = isset($lockedRow['payment_status']) && !in_array((string)$lockedRow['payment_status'], ['completed', 'paid'], true);
                    $editReceiptNotice = receipt_after_payment($pdo, (int)$editId, $user, $editIsNewMoney)['notice'];
                }

                $_SESSION['alert'] = ['type' => 'success', 'message' => 'Payment updated successfully'
                    . ($editOverpayCn ? ' Overpayment detected - credit note ' . $editOverpayCn['credit_note_number'] . ' for ' . number_format((float)$editOverpayCn['excess'], 2) . ' issued.' : '')
                    . $editReceiptNotice];
                header('Location: payment-details.php?id=' . $editId);
                exit;
            } else {
                // Create new payment
                // Whole group (owner 2026-11-13): staff chose "Whole group (split across rooms)" on a room in a group. One row,
                // reference and receipt per room, split by each room's balance, all in ONE transaction (all rooms or none).
                // "This room only" (or no choice posted: single bookings, older pages) carries on below exactly as before.
                if ($bookingType === 'room' && (string)($_POST['pay_scope'] ?? '') === 'group') {
                    require_once __DIR__ . '/includes/group-payment.php';
                    if (!hasPermission((int)($user['id'] ?? 0), 'payment_add')) {
                        throw new Exception('You do not have permission to record payments. Nothing was recorded.');
                    }
                    $gpExpect = json_decode((string)($_POST['group_expect'] ?? ''), true);
                    $gpOverpay = !empty($_POST['confirm_overpay']);
                    $pdo->beginTransaction();
                    $gpRes = rh_group_pay_record($pdo, (int)$bookingId, [
                        'amount' => $paymentAmount, 'method' => (string)$paymentMethod, 'date' => (string)$paymentDate, 'status' => (string)$paymentStatus,
                        'reference' => (string)$transactionReference, 'notes' => (string)$notes, 'cc_emails' => (string)$ccEmails,
                        'client_uuid' => $__incomingClientUuid, 'confirm_overpay' => $gpOverpay, 'expect' => is_array($gpExpect) ? $gpExpect : [],
                        'vat_rate' => (float)$vatRate, 'processed_by' => (string)$processedBy, 'txn_column' => (string)$paymentTransactionColumn,
                    ], $user);
                    $pdo->commit();
                    unset($_SESSION['admin_payment_add_uuid']);

                    // After the commit (shared with Payments & balance): History on every room, credit note email, a receipt per room.
                    $gpAfter = rh_group_pay_after_commit($pdo, $gpRes, $user, (string)$paymentMethod, (string)$paymentStatus, $gpOverpay, 'payment-add');
                    $gpMsg = $gpAfter['message'];
                    $_SESSION['alert'] = ['type' => 'success', 'message' => htmlspecialchars($gpMsg, ENT_QUOTES, 'UTF-8')];
                    header('Location: ' . ((($_POST['return_to'] ?? '') === 'bookings') ? 'bookings.php' : 'payment-details.php?id=' . (int)$gpRes['legs'][0]['payment_id'] . '&new_payment=1'));
                    exit;
                }
                // Company pays later (fix 2026-11-13): on an on-account room booking staff say who paid, nothing preselected,
                // exactly like the booking's Record payment dialog. Company money becomes a one-line company payment through
                // rh_billing_record_remittance() (the same path as Company accounts and the dialog: lock, limit = what the
                // company owes, VAT split, receipt number, History, system log); guest money carries on below as before.
                if ($bookingType === 'room') {
                    require_once __DIR__ . '/../includes/billing-accounts.php';
                    $paBill = rh_booking_billing($pdo, ['id' => (int)$bookingId]);
                    if (!empty($paBill['on_account'])) {
                        $paPaidBy = (string)($_POST['paid_by'] ?? '');
                        if (!in_array($paPaidBy, ['guest', 'company'], true)) {
                            throw new Exception('Choose who paid: the guest or ' . $paBill['name'] . '. Nothing was recorded.');
                        }
                        if ($paPaidBy === 'company') {
                            // Same permission as recording it on Company accounts (page company_accounts + Add Payment).
                            if (!hasPermission((int)($user['id'] ?? 0), 'company_accounts') || !hasPermission((int)($user['id'] ?? 0), 'payment_add')) {
                                throw new Exception('You do not have permission to record company payments (Company accounts). Nothing was recorded.');
                            }
                            if (!empty($_POST['confirm_overpay'])) {
                                throw new Exception('A company payment cannot be more than the company owes on this booking. Nothing was recorded.');
                            }
                            if (!in_array($paymentStatus, ['completed', 'paid'], true)) {
                                throw new Exception('A company payment is recorded as money received: set the status to Completed or Paid. Nothing was recorded.');
                            }
                            $paRem = rh_billing_record_remittance($pdo, (int)$paBill['account_id'], [
                                'amount' => (string)$paymentAmount, 'payment_method' => (string)$paymentMethod, 'received_date' => (string)$paymentDate,
                                'bank_reference' => (string)$transactionReference, 'notes' => (string)$notes, 'lines' => [(int)$bookingId => (string)$paymentAmount],
                                'client_uuid' => idem_normalize_uuid($__incomingClientUuid ?? null),
                            ], $user);
                            unset($_SESSION['admin_payment_add_uuid']);
                            $paLeg = $paRem['legs'][0];
                            if (function_exists('logBookingAudit')) {
                                try {
                                    logBookingAudit((int)$bookingId, 'payment_consolidation', ['amount_paid' => null],
                                        ['amount_paid' => $paymentAmount, 'payment_reference' => $paLeg['payment_reference'], 'paid_by' => 'company', 'company' => $paBill['name'],
                                            'remittance' => $paRem['reference']],
                                        'Company payment ' . $paRem['reference'] . ' from ' . $paBill['name'] . ' recorded on the booking (Payments > Add Payment) by '
                                            . ($user['full_name'] ?? ($user['username'] ?? '')), (string)$paLeg['reference']);
                                } catch (Throwable $paAuditEx) {
                                    error_log('payment-add company audit: ' . $paAuditEx->getMessage());
                                }
                            }
                            $paMsg = $paBill['name'] . ' paid ' . $currency_symbol . ' ' . number_format((float)$paymentAmount, 2) . ' (company payment ' . $paRem['reference']
                                . ', receipt ' . $paLeg['receipt_number'] . '). The company still owes ' . $currency_symbol . ' ' . number_format((float)$paLeg['company_due_after'], 2)
                                . ' on this booking. Send the payment advice from Company accounts.';
                            $_SESSION['alert'] = ['type' => 'success', 'message' => htmlspecialchars($paMsg, ENT_QUOTES, 'UTF-8')];
                            header('Location: ' . ((($_POST['return_to'] ?? '') === 'bookings') ? 'bookings.php' : 'payment-details.php?id=' . (int)$paLeg['payment_id'] . '&new_payment=1'));
                            exit;
                        }
                    }
                }
                // Lifecycle guard: block new payments on terminal / fully-settled bookings
                $lcTerminalStatus = '';   // set for a no-show / cancelled / expired room: it may never be overpaid
                if ($bookingType === 'room') {
                    $lcStmt = $pdo->prepare("SELECT id, status, amount_paid, amount_due, total_amount, deleted_at FROM bookings WHERE id = ?");
                    $lcStmt->execute([$bookingId]);
                    $lcRow = $lcStmt->fetch(PDO::FETCH_ASSOC);
                    if ($lcRow && !empty($lcRow['deleted_at'])) {
                        throw new Exception('This booking has been deleted. Restore it before recording a payment.');
                    }
                    // A no-show / cancelled / expired room is judged on its real amount_due only: bring it up to date first.
                    if ($lcRow && in_array((string)$lcRow['status'], BOOKING_TERMINAL_STATUSES, true)) {
                        if (!recalculateBookingFinancials((int)$bookingId)) {
                            throw new Exception('Could not recalculate the booking balance. Nothing was recorded.');
                        }
                        $lcStmt->execute([$bookingId]);
                        $lcRow = $lcStmt->fetch(PDO::FETCH_ASSOC) ?: $lcRow;
                        $lcTerminalStatus = (string)$lcRow['status'];
                    }
                    if ($lcRow) {
                        $lcCheck = bookingAllowsAction($lcRow, 'record_payment');
                        if (!$lcCheck['allowed']) {
                            throw new Exception($lcCheck['reason']);
                        }
                    }
                }

                // The entered amount is the GROSS received (VAT-inclusive). Extract
                // the VAT portion so the payment row is internally consistent:
                // payment_amount (NET) + vat_amount = total_amount (GROSS).
                // VAT is split pro rata to the account's own VAT / gross ratio (levy and zero-rated
                // lines carry none); the global rate is only the fallback for accounts with no VAT data.
                $vatSplit = rh_account_vat_split($pdo, $bookingType, $bookingId, $paymentAmount, $vatRate);
                $paymentVatRate   = $vatSplit['rate'];
                $paymentVatAmount = $vatSplit['vat'];
                $totalAmount = $paymentAmount;                       // gross = what was received
                $paymentNet  = $vatSplit['net'];                     // ex-VAT portion

                // Generate payment reference
                do {
                    $paymentRef = 'PAY' . date('Ym') . strtoupper(substr(uniqid(), -6));
                    $refCheck = $pdo->prepare("SELECT COUNT(*) as count FROM payments WHERE payment_reference = ?");
                    $refCheck->execute([$paymentRef]);
                    $refExists = $refCheck->fetch(PDO::FETCH_ASSOC)['count'] > 0;
                } while ($refExists);

                $pdo->beginTransaction();

                // Nothing owed = no payment; more than owed only with the explicit tick. The balance is
                // re-read under the account row lock so two staff can never both collect the same balance.
                $lockTables = ['room' => 'bookings', 'conference' => 'conference_inquiries', 'gym' => 'gym_inquiries', 'event' => 'event_inquiries'];
                $histOwedBefore = null;   // History: what was owed when this payment was saved
                if (isset($lockTables[$bookingType])) {
                    $pdo->prepare("SELECT id FROM {$lockTables[$bookingType]} WHERE id = ? FOR UPDATE")->execute([$bookingId]);
                    $histOwedBefore = rh_account_balance_due($pdo, $bookingType, (int)$bookingId);
                    if ($bookingType === 'room') {
                        // Re-check the room under the lock (status / balance may have changed since the check above),
                        // so the never-overpay cap for a no-show / cancelled / expired room cannot be skipped.
                        $lcStmt->execute([$bookingId]);
                        $lcRow = $lcStmt->fetch(PDO::FETCH_ASSOC);
                        if (!$lcRow || !empty($lcRow['deleted_at'])) {
                            throw new Exception('This booking has been deleted. Restore it before recording a payment.');
                        }
                        $lcTerminalStatus = in_array((string)$lcRow['status'], BOOKING_TERMINAL_STATUSES, true) ? (string)$lcRow['status'] : '';
                        $lcCheck = bookingAllowsAction($lcRow, 'record_payment');
                        if (!$lcCheck['allowed']) {
                            throw new Exception($lcCheck['reason']);
                        }
                    }
                    // Ship B1: a no-show / cancelled / expired room takes at most what it owes, tick or no tick
                    // (an overpay there would sit as credit with no credit note).
                    if ($lcTerminalStatus !== '' && $paymentAmount > (float)$histOwedBefore + BALANCE_TOLERANCE) {
                        throw new Exception('This ' . $lcTerminalStatus . ' booking owes ' . $currency_symbol . ' '
                            . number_format(max(0, (float)$histOwedBefore), 2) . '. A payment on it cannot be more than that. Nothing was recorded.');
                    }
                    $limitErr =rh_payment_limit_error($paymentAmount, $histOwedBefore, !empty($_POST['confirm_overpay']));
                    if ($limitErr !== null && $bookingType === 'room') {
                        // Say what the room was booked at (x nights) next to the balance and the amount typed.
                        $limitErr = rh_payment_limit_error($paymentAmount, $histOwedBefore, !empty($_POST['confirm_overpay']),
                            rh_booked_rate_for_booking($pdo, (int)$bookingId)) ?? $limitErr;
                    }
                    if ($limitErr !== null) {
                        throw new Exception($limitErr);
                    }
                }

                $receiptNumber = in_array($paymentStatus, ['completed', 'paid'], true)
                    ? finance_next_receipt_number($pdo, $paymentDate)
                    : null;

                // Get booking reference for the payment record
                $bookingReference = '';
                if ($bookingType === 'room') {
                    $refStmt = $pdo->prepare("SELECT booking_reference FROM bookings WHERE id = ?");
                    $refStmt->execute([$bookingId]);
                    $refData = $refStmt->fetch(PDO::FETCH_ASSOC);
                    $bookingReference = $refData['booking_reference'] ?? '';
                } elseif ($bookingType === 'conference') {
                    $refStmt = $pdo->prepare("SELECT {$conferenceFields['reference']} as conference_reference FROM conference_inquiries WHERE id = ?");
                    $refStmt->execute([$bookingId]);
                    $refData = $refStmt->fetch(PDO::FETCH_ASSOC);
                    $bookingReference = $refData['conference_reference'] ?? '';
                } elseif ($bookingType === 'gym') {
                    $refStmt = $pdo->prepare("SELECT reference_number FROM gym_inquiries WHERE id = ?");
                    $refStmt->execute([$bookingId]);
                    $bookingReference = (string)($refStmt->fetchColumn() ?: '');
                } elseif ($bookingType === 'event') {
                    $refStmt = $pdo->prepare("SELECT reference_number FROM event_inquiries WHERE id = ?");
                    $refStmt->execute([$bookingId]);
                    $bookingReference = (string)($refStmt->fetchColumn() ?: '');
                }

                $stmt = $pdo->prepare("
                    INSERT INTO payments (
                        payment_reference, booking_type, booking_id, booking_reference, payment_date,
                        payment_amount, vat_rate, vat_amount, total_amount,
                        payment_method, payment_status, status, {$paymentTransactionColumn},
                        receipt_number, cc_emails, processed_by, notes, client_uuid, payment_type
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                // Full when it covers what was owed, part otherwise (owner 2026-11-12: never a "full" label on a part payment).
                $paPaymentType = $histOwedBefore !== null
                    ? ($paymentAmount + BALANCE_TOLERANCE >= $histOwedBefore ? 'full_payment' : 'partial_payment')
                    : null;

                $__paymentClientUuid = idem_normalize_uuid($__incomingClientUuid ?? null);
                $stmt->execute([
                    $paymentRef,
                    $bookingType,
                    $bookingId,
                    $bookingReference,
                    $paymentDate,
                    $paymentNet,
                    $paymentVatRate,
                    $paymentVatAmount,
                    $totalAmount,
                    $paymentMethod,
                    $paymentStatus,
                    rh_legacy_payment_status((string)$paymentStatus),
                    $transactionReference ?: null,
                    $receiptNumber,
                    $ccEmails ?: null,
                    $processedBy,
                    $notes ?: null,
                    $__paymentClientUuid,
                    $paPaymentType
                ]);

                $newPaymentId = $pdo->lastInsertId();

                // Update account totals (room folio, conference/gym/event snapshots; restaurant has no balance row)
                if (!rh_sync_account_payments($pdo, $bookingType, $bookingId)) {
                    throw new Exception('Could not recalculate the account balance.');
                }

                // Overpayment — auto-issue a credit note when the customer has overpaid, INSIDE the
                // payment transaction (payment, note, refund legs and resync commit together).
                // Same rule for every account: the excess lives only in the credit note and the
                // account reads settled. A cancelled account keeps its paid money as credit owed
                // back (staff refund it deliberately) and is never auto-converted.
                $overpayMsg = '';
                $overpayCnId = 0;
                $overpayEmail = '';
                if (in_array($bookingType, ['room', 'conference', 'gym', 'event'], true) && in_array($paymentStatus, ['completed', 'paid'], true)) {
                    $ovTables = ['room' => 'bookings', 'conference' => 'conference_inquiries', 'gym' => 'gym_inquiries', 'event' => 'event_inquiries'];
                    $ovSel = $pdo->prepare([
                        'room'       => "SELECT status, booking_reference AS ref, guest_name AS contact_name, guest_email AS contact_email FROM bookings WHERE id = ? FOR UPDATE",
                        'conference' => "SELECT status, {$conferenceFields['reference']} AS ref, {$conferenceFields['contact_name']} AS contact_name, {$conferenceFields['email']} AS contact_email FROM conference_inquiries WHERE id = ? FOR UPDATE",
                        'gym'        => "SELECT status, reference_number AS ref, name AS contact_name, email AS contact_email FROM gym_inquiries WHERE id = ? FOR UPDATE",
                        'event'      => "SELECT status, reference_number AS ref, name AS contact_name, email AS contact_email FROM event_inquiries WHERE id = ? FOR UPDATE",
                    ][$bookingType]);
                    $ovSel->execute([$bookingId]);
                    $ovRow = $ovSel->fetch(PDO::FETCH_ASSOC);
                    if ($ovRow && (string)$ovRow['status'] !== 'cancelled') {
                        $ovCredit = rh_account_credit_owed($pdo, $bookingType, $bookingId);
                        $excess = round(min($ovCredit, $paymentAmount), 2);
                        if ($excess > BALANCE_TOLERANCE) {
                            $ovRef = (string)($ovRow['ref'] ?? '');
                            // One note per payer on a company account (company money overpaid -> made out to the company), else
                            // one note to the guest/contact; VAT = the account's pro-rata share (levy outside the VAT base).
                            try {
                                $ovNotes = rh_issue_overpay_credit_notes($pdo, $bookingType, (int)$bookingId, $excess,
                                    ['ref' => $ovRef, 'name' => (string)($ovRow['contact_name'] ?? ''), 'email' => (string)($ovRow['contact_email'] ?? '')],
                                    (string)$paymentRef, (int)$user['id'], (float)$vatRate);
                            } catch (RuntimeException $ovEx) {
                                throw new Exception($ovEx->getMessage() . ' Payment not recorded.');
                            }
                            if (!rh_sync_account_payments($pdo, $bookingType, (int)$bookingId)) {
                                throw new Exception('Could not recalculate the account balance.');
                            }
                            $cnResult = ['credit_note_id' => (int)$ovNotes[0]['credit_note_id'], 'credit_note_number' => implode(', ', array_column($ovNotes, 'credit_note_number')),
                                'notes' => $ovNotes];
                            $overpayCnId = (int)$cnResult['credit_note_id'];
                            $overpayEmail = (string)$ovNotes[0]['email'];
                            $overpayMsg = ' Overpayment detected — credit note ' . $cnResult['credit_note_number'] . ' for ' . number_format($excess, 2) . ' issued and queued under Credit Notes.';
                        }
                    }
                }

                $pdo->commit();
                // Burn the per-render idempotency token so a fresh one is issued next render.
                unset($_SESSION['admin_payment_add_uuid']);

                // History (after the commit, so a failed or deadlocked log write can never undo a saved payment): who saved
                // it, how much, owed before and after, the overpay tick and the credit note.
                $histNote = '';
                $histOwedAfter = null;
                try {
                    require_once __DIR__ . '/../includes/booking-history-format.php';
                    $histOwedAfter = isset($lockTables[$bookingType]) ? rh_account_balance_due($pdo, $bookingType, (int)$bookingId) : null;
                    $histNote = rh_hist_payment_saved_note((float)$totalAmount, (string)$paymentMethod, $histOwedBefore, $histOwedAfter,
                        !empty($_POST['confirm_overpay']), $overpayCnId > 0 ? (string)$cnResult['credit_note_number'] : null,
                        $overpayCnId > 0 ? (float)$excess : null, (string)getSetting('currency_symbol', 'MWK'));
                    rh_log_payment_audit($pdo, (int)$newPaymentId, (string)$paymentRef, 'created', [], (int)($user['id'] ?? 0),
                        (string)($user['full_name'] ?? ($user['username'] ?? '')), $histNote);
                } catch (Throwable $histEx) {
                    error_log('payment-add history log: ' . $histEx->getMessage());
                }

                if ($bookingType === 'room' && $histNote !== '') {
                    try {
                        if (!function_exists('logBookingEvent')) {
                            require_once __DIR__ . '/../includes/booking-timeline.php';
                        }
                        logBookingEvent((int)$bookingId, (string)$bookingReference, 'Payment ' . $paymentRef . ' recorded', 'payment', $histNote,
                            null, (string)$paymentStatus, 'admin', (int)($user['id'] ?? 0) ?: null, (string)($user['full_name'] ?? ($user['username'] ?? '')),
                            ['payment_id' => (int)$newPaymentId, 'payment_ref' => (string)$paymentRef, 'amount' => (float)$totalAmount,
                                'method' => (string)$paymentMethod, 'balance_before' => $histOwedBefore, 'balance_after' => $histOwedAfter ?? null,
                                'overpay_confirmed' => !empty($_POST['confirm_overpay']), 'credit_note_id' => $overpayCnId ?: null]);
                    } catch (Throwable $histEx) {
                        error_log('payment-add timeline log: ' . $histEx->getMessage());
                    }
                }

                if ($overpayCnId > 0) {
                    rh_email_overpay_credit_notes($pdo, $cnResult); // every note with an address (company note -> billing email)
                }

                // RECEIPT: proof of money received. Every account type (room, conference, gym, event), once,
                // right after the money is committed. An invoice is NOT sent here: invoices request payment
                // (manual Send invoice button, or the final invoice at checkout when a balance is owed).
                $receiptNotice = '';
                if (in_array($paymentStatus, ['completed', 'paid'], true)) {
                    require_once __DIR__ . '/../config/receipts.php';
                    $receiptNotice = receipt_after_payment($pdo, (int)$newPaymentId, $user)['notice'];
                }

                $successMsg = 'Payment recorded successfully.' . ($overpayMsg ?? '') . $receiptNotice;
                if (($_POST['return_to'] ?? '') === 'bookings') {
                    // Quick pay on the Bookings list: back to the list, saying what was recorded.
                    $successMsg = 'Payment ' . htmlspecialchars((string)$paymentRef, ENT_QUOTES, 'UTF-8') . ' of '
                        . htmlspecialchars((string)getSetting('currency_symbol', 'MWK') . ' ' . number_format((float)$totalAmount, 2), ENT_QUOTES, 'UTF-8')
                        . ' recorded for ' . htmlspecialchars((string)$bookingReference, ENT_QUOTES, 'UTF-8') . '.'
                        . ($histOwedAfter !== null && $histOwedAfter > BALANCE_TOLERANCE
                            ? ' Still owed: ' . htmlspecialchars((string)getSetting('currency_symbol', 'MWK') . ' ' . number_format((float)$histOwedAfter, 2), ENT_QUOTES, 'UTF-8') . '.'
                            : ' Nothing more is owed.')
                        . ($overpayMsg ?? '') . $receiptNotice;
                    $_SESSION['alert'] = ['type' => 'success', 'message' => $successMsg];
                    header('Location: bookings.php');
                    exit;
                }
                $_SESSION['alert'] = ['type' => 'success', 'message' => $successMsg];
                header('Location: payment-details.php?id=' . $newPaymentId . '&new_payment=1');
                exit;
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['alert'] = ['type' => 'error', 'message' => 'Database error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')];
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['alert'] = ['type' => 'error', 'message' => 'Error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')];
        }
    }
    // Quick pay on the Bookings list: a refused payment goes back to the list with the reason (nothing was saved).
    if (!$editId && ($_POST['return_to'] ?? '') === 'bookings') {
        if (!empty($_SESSION['alert']['message'])) {
            $_SESSION['alert']['message'] = 'The payment was not recorded. ' . $_SESSION['alert']['message'];
        }
        header('Location: bookings.php');
        exit;
    }
}

// Helper functions
function updateRoomBookingPayments(PDO $pdo, int $bookingId)
{
    recalculateBookingFinancials($bookingId);
}

function updateConferenceEnquiryPayments(PDO $pdo, int $enquiryId)
{
    // Single source of truth for conference balances (gross/locked model, refunds netted).
    syncConferenceInquiryPaymentSnapshot($pdo, $enquiryId);
}

/**
 * The statuses this form offers (owner 2026-12-04), value => label. A new payment is money received ('completed').
 * A pending or part entry is either "Money received" (completed: counted, receipt, balances re-synced by the edit path)
 * or "Cancel this entry". A cancelled entry stays cancelled. A received entry keeps Paid / Completed (collected lock).
 */
function rh_payment_add_status_choices(?array $payment): array
{
    if (!$payment) {
        return ['completed' => 'Received'];
    }
    $current = (string)($payment['payment_status'] ?? '');
    if (in_array($current, ['completed', 'paid'], true)) {
        return ['paid' => 'Paid', 'completed' => 'Completed'];
    }
    if ($current === 'cancelled') {
        return ['cancelled' => 'Cancelled'];
    }
    return ['completed' => 'Money received', 'cancelled' => 'Cancel this entry'];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $editId ? 'Edit Payment' : 'Record Payment'; ?> | <?php echo htmlspecialchars($site_name); ?> Admin</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,500;0,600;1,300;1,400;1,500&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-styles.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-styles.css'); ?>">
    <link rel="stylesheet" href="css/admin-components.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-components.css'); ?>">
    <link rel="stylesheet" href="css/admin-finance.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-finance.css'); ?>">
    <link rel="stylesheet" href="css/payment-add.css?v=<?php echo @filemtime(__DIR__ . '/css/payment-add.css'); ?>">
    <link rel="stylesheet" href="css/admin-walkme.css" data-no-spa>
</head>

<body>

    <?php require_once 'includes/admin-header.php'; ?>

    <!-- ══ Payment Workspace ══════════════════════════════════════════════ -->
    <div class="admin-container payment-add-container">

        <!-- Hero header -->
        <div class="payment-workspace__hero" id="pa-hero">
            <div>
                <?php /* The page title (Record Payment / Edit Payment) is the shared page header above; no second title here. */ ?>
                <p class="payment-workspace__subtitle">
                    <?php if ($editId): ?>
                        Updating payment record. Receipts and booking balances will be recalculated on save.
                    <?php else: ?>
                        Link a booking, choose how the guest paid, enter the amount — done.
                    <?php endif; ?>
                </p>
            </div>
            <div class="payment-workspace__hero-actions">
                <a href="payments.php" class="tbl-btn tbl-btn--view">
                    <i class="fas fa-arrow-left"></i> Back to Payments
                </a>
                <?php if (!$editId): ?>
                    <span id="pa-tour-anchor"></span>
                <?php endif; ?>
            </div>
        </div>

        <form id="pa-form" method="POST" data-offline-queue="1"
            data-admin-confirm="Record this payment change now?"
            data-admin-confirm-title="Confirm payment"
            data-admin-confirm-details="Please verify the booking, amount, method, date, and status before saving.|Receipts and account balances may be updated."
            data-admin-confirm-ok="<?php echo $editId ? 'Update Payment' : 'Record Payment'; ?>"
            data-admin-confirm-icon="fa-money-bill-wave"
            data-admin-loader-text="Saving payment..."
            data-admin-submit-text="Saving...">

            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
            <?php
            if (!$editId && empty($_SESSION['admin_payment_add_uuid'])) {
                $_SESSION['admin_payment_add_uuid'] = bin2hex(random_bytes(16));
            }
            ?>
            <?php if (!$editId): ?>
                <input type="hidden" name="client_uuid" value="<?php echo htmlspecialchars($_SESSION['admin_payment_add_uuid']); ?>">
            <?php endif; ?>
            <input type="hidden" name="booking_type" id="hd-booking-type" value="<?php echo htmlspecialchars($bookingType !== '' ? $bookingType : $pa_default_type); ?>">
            <input type="hidden" name="booking_id"   id="hd-booking-id"   value="<?php echo $bookingId; ?>">

            <div class="payment-console">

                <!-- ── MAIN column ──────────────────────────────────── -->
                <div class="payment-console__main">

                    <!-- Step 1: Booking -->
                    <div class="payment-panel" id="pa-booking-panel">
                        <div class="payment-panel__header">
                            <div>
                                <span class="payment-panel__kicker">Step 1</span>
                                <h2 class="payment-panel__title"><i class="fas fa-calendar-check"></i> Booking</h2>
                            </div>
                            <?php if ($bookingDetails): ?>
                                <span class="payment-chip payment-chip--success"><i class="fas fa-check"></i> Linked</span>
                            <?php endif; ?>
                        </div>

                        <?php if ($bookingDetails): ?>
                            <!-- Pre-linked booking card -->
                            <div class="payment-booking-card" id="pa-linked-card">
                                <div class="payment-booking-card__summary">
                                    <div>
                                        <p class="payment-booking-card__type"><?php echo ucfirst($bookingType); ?> Booking</p>
                                        <h3>
                                            <?php if ($bookingType === 'room'): ?>
                                                <?php echo htmlspecialchars($bookingDetails['guest_name']); ?>
                                            <?php else: ?>
                                                <?php echo htmlspecialchars($bookingDetails['organization_name'] ?? $bookingDetails['contact_name']); ?>
                                            <?php endif; ?>
                                        </h3>
                                        <p>
                                            <?php if ($bookingType === 'room'): ?>
                                                <?php echo htmlspecialchars($bookingDetails['booking_reference']); ?>
                                                &bull; <?php echo htmlspecialchars($bookingDetails['room_name']); ?>
                                            <?php else: ?>
                                                <?php echo htmlspecialchars($bookingDetails['enquiry_reference']); ?>
                                            <?php endif; ?>
                                        </p>
                                    </div>
                                    <div class="payment-booking-card__balance">
                                        <span>Amount Due</span>
                                        <strong style="color:<?php echo $outstandingAmount > 0 ? 'var(--finance-danger)' : 'var(--finance-success)'; ?>">
                                            <?php echo $currency_symbol . number_format($outstandingAmount, 0); ?>
                                        </strong>
                                    </div>
                                </div>
                                <dl class="payment-booking-card__meta">
                                    <?php if ($bookingType === 'room'): ?>
                                        <div><dt>Check-in</dt><dd><?php echo date('M j, Y', strtotime($bookingDetails['check_in_date'])); ?></dd></div>
                                        <div><dt>Check-out</dt><dd><?php echo date('M j, Y', strtotime($bookingDetails['check_out_date'])); ?></dd></div>
                                    <?php else: ?>
                                        <div><dt>Start</dt><dd><?php echo !empty($bookingDetails['start_date']) ? date('M j, Y', strtotime($bookingDetails['start_date'])) : '—'; ?></dd></div>
                                        <div><dt>End</dt><dd><?php echo !empty($bookingDetails['end_date']) ? date('M j, Y', strtotime($bookingDetails['end_date'])) : '—'; ?></dd></div>
                                    <?php endif; ?>
                                    <div><dt>Total (incl. VAT<?php echo $bookingType === 'room' ? ' &amp; extras' : ''; ?>)</dt><dd><?php echo $currency_symbol . number_format($grandTotalDisplay, 0); ?></dd></div>
                                    <div><dt>Paid</dt><dd><?php echo $currency_symbol . number_format($paidDisplay, 0); ?></dd></div>
                                    <?php if (!empty($paBookedRate['ok'])): ?>
                                        <div><dt>Booked at <button type="button" class="wm-help" data-tooltip="The nightly price this guest booked at, VAT and levy included, times the nights. It never changes when the room price changes later." aria-label="Help">?</button></dt><dd><?php echo htmlspecialchars($paBookedRate['text']); ?></dd></div>
                                    <?php endif; ?>
                                </dl>
                            </div>
                            <?php if (!$editId && (float)$outstandingAmount <= BALANCE_TOLERANCE): ?>
                                <div id="pa-owed-none" style="margin-top:1rem; padding:1rem; background:var(--finance-warning-bg); border:1px solid var(--finance-warning-border); border-radius:8px;">
                                    <p style="margin:0 0 0.5rem; font-weight:600; color:var(--finance-warning);"><i class="fas fa-circle-check"></i> Nothing is owed on this booking.</p>
                                    <p style="margin:0; font-size:0.85rem; color:var(--finance-muted);">No payment can be recorded here. Use a credit note or refund instead.</p>
                                </div>
                            <?php endif; ?>

                        <?php else: ?>
                            <?php if (!$pa_any_booking): ?>
                            <!-- No bookable account types on this preset — direct payments
                                 are captured at the POS till or from inquiry pages instead. -->
                            <div class="pa-picker" id="pa-picker">
                                <p style="margin:0;padding:0.9rem 1rem;background:var(--finance-warning-bg,#fff8e6);border:1px solid var(--finance-warning-border,#e8c98a);border-radius:8px;font-size:0.87rem;color:var(--finance-muted,#6b6156);">
                                    <i class="fas fa-circle-info"></i>
                                    No receivable account types are enabled for this business preset. POS sales are settled at the till; enable rooms, conference, gym or events in Module Settings to record account payments here.
                                </p>
                            </div>
                            <?php else: ?>
                            <!-- Booking search picker -->
                            <div class="pa-picker" id="pa-picker">
                                <div class="pa-picker__type-row">
                                    <?php if ($pa_mod_bookings): ?>
                                    <button type="button" class="pa-type-btn <?php echo $pa_default_type === 'room' ? 'is-active' : ''; ?>" data-type="room" id="pa-type-room">
                                        <i class="fas fa-bed"></i> Room Booking
                                    </button>
                                    <?php endif; ?>
                                    <?php if ($pa_mod_conf): ?>
                                    <button type="button" class="pa-type-btn <?php echo $pa_default_type === 'conference' ? 'is-active' : ''; ?>" data-type="conference" id="pa-type-conference">
                                        <i class="fas fa-users"></i> Conference
                                    </button>
                                    <?php endif; ?>
                                    <?php if ($pa_mod_gym): ?>
                                    <button type="button" class="pa-type-btn <?php echo $pa_default_type === 'gym' ? 'is-active' : ''; ?>" data-type="gym" id="pa-type-gym">
                                        <i class="fas fa-dumbbell"></i> Gym
                                    </button>
                                    <?php endif; ?>
                                    <?php if ($pa_mod_event): ?>
                                    <button type="button" class="pa-type-btn <?php echo $pa_default_type === 'event' ? 'is-active' : ''; ?>" data-type="event" id="pa-type-event">
                                        <i class="fas fa-calendar-star"></i> Event
                                    </button>
                                    <?php endif; ?>
                                </div>

                                <div class="pa-search-wrap" id="pa-search-wrap">
                                    <label class="pa-search-label" for="pa-search-input">
                                        <i class="fas fa-search"></i>
                                        Search by <?php echo $pa_mod_bookings ? 'guest' : 'contact'; ?> name, reference, or email
                                        <button type="button" class="wm-help" data-tooltip="Type at least 2 characters to search. Results show outstanding balance. Click any row to link it." aria-label="Help">?</button>
                                    </label>
                                    <input type="text"
                                        id="pa-search-input"
                                        class="pa-search-input"
                                        placeholder="e.g. Smith, RH-2024-001, guest@email.com…"
                                        autocomplete="off"
                                        spellcheck="false">
                                    <div id="pa-search-results" class="booking-search-results" hidden></div>
                                </div>
                            </div>

                            <!-- Selected booking card (hidden until picked) -->
                            <div class="payment-booking-card" id="pa-selected-card" hidden>
                                <div class="payment-booking-card__summary">
                                    <div>
                                        <p class="payment-booking-card__type" id="psc-type"></p>
                                        <h3 id="psc-name"></h3>
                                        <p id="psc-ref"></p>
                                    </div>
                                    <div class="payment-booking-card__balance">
                                        <span>Amount Due</span>
                                        <strong id="psc-due"></strong>
                                    </div>
                                </div>
                                <dl class="payment-booking-card__meta" id="psc-meta"></dl>
                                <div style="margin-top:1rem;">
                                    <button type="button" class="tbl-btn tbl-btn--view" id="pa-clear-btn">
                                        <i class="fas fa-times"></i> Change Booking
                                    </button>
                                </div>
                            </div>

                            <!-- Nothing owed: no payment can be recorded -->
                            <div id="pa-fullypaid-warn" style="display:none; margin-top:1rem; padding:1rem; background:var(--finance-warning-bg); border:1px solid var(--finance-warning-border); border-radius:8px;">
                                <p style="margin:0 0 0.5rem; font-weight:600; color:var(--finance-warning);"><i class="fas fa-circle-check"></i> Nothing is owed on this booking.</p>
                                <p style="margin:0; font-size:0.85rem; color:var(--finance-muted);">No payment can be recorded here. Use a credit note or refund instead.</p>
                            </div>
                            <?php endif; /* $pa_any_booking */ ?>
                        <?php endif; ?>
                        <?php if (!$editId && $pa_mod_bookings): ?>
                            <!-- Company pays later: who paid, on an on-account booking only (nothing preselected; the server checks it too) -->
                            <fieldset class="rh-choices pa-paid-by" id="pa-paid-by" <?php echo $paPreSplit ? '' : 'hidden disabled'; ?>>
                                <legend>Paid by * <small id="pa-paid-by-note"><?php
                                    if ($paPreSplit) {
                                        echo htmlspecialchars($paPreSplit['name'] . ' owes ' . $currency_symbol . ' ' . number_format((float)$paPreSplit['company_due'], 2)
                                            . ' · the guest owes ' . $currency_symbol . ' ' . number_format((float)$paPreSplit['guest_due'], 2), ENT_QUOTES, 'UTF-8');
                                    }
                                ?></small></legend>
                                <label class="rh-choice"><input type="radio" name="paid_by" value="guest" required> <span>The guest</span></label>
                                <label class="rh-choice"><input type="radio" name="paid_by" value="company" required> <span><span id="pa-paid-by-company"><?php echo htmlspecialchars((string)($paPreSplit['name'] ?? 'The company'), ENT_QUOTES, 'UTF-8'); ?></span> (company payment)<small>Recorded as a company payment, like Company accounts. Needs the Company accounts permission.</small></span></label>
                            </fieldset>
                            <!-- Room in a group (owner 2026-11-13): this room only, or the whole group split across its rooms. Shown only for a group. -->
                            <fieldset class="rh-choices pa-group-scope" id="pa-group-scope" hidden disabled>
                                <legend>Which rooms is this payment for? * <small id="pa-group-note"></small></legend>
                                <label class="rh-choice"><input type="radio" name="pay_scope" value="room" required> <span>This room only</span></label>
                                <label class="rh-choice"><input type="radio" name="pay_scope" value="group" required> <span>Whole group (split across rooms)<small>Split by what each room still owes. Rooms paid in full get nothing; every room gets its own receipt.</small></span></label>
                                <input type="hidden" name="group_expect" id="pa-group-expect" value="">
                            </fieldset>
                            <p id="pa-group-blocked" class="rh-review-card" hidden></p>
                        <?php endif; ?>
                    </div>

                    <!-- Step 2: Payment method visual picker -->
                    <div class="payment-panel" id="pa-method-panel">
                        <div class="payment-panel__header payment-panel__header--compact">
                            <div>
                                <span class="payment-panel__kicker">Step 2</span>
                                <h2 class="payment-panel__title"><i class="fas fa-wallet"></i> Payment Method</h2>
                            </div>
                        </div>

                        <?php
                        $currentMethod = $payment['payment_method'] ?? '';
                        $methods = [
                            ['value' => 'cash',          'label' => 'Cash',          'icon' => 'fa-money-bill-wave'],
                            ['value' => 'bank_transfer',  'label' => 'Bank Transfer', 'icon' => 'fa-university'],
                            ['value' => 'credit_card',   'label' => 'Credit Card',   'icon' => 'fa-credit-card'],
                            ['value' => 'debit_card',    'label' => 'Debit Card',    'icon' => 'fa-credit-card'],
                            ['value' => 'mobile_money',  'label' => 'Mobile Money',  'icon' => 'fa-mobile-alt'],
                            ['value' => 'cheque',        'label' => 'Cheque',        'icon' => 'fa-file-invoice'],
                            ['value' => 'other',         'label' => 'Other',         'icon' => 'fa-ellipsis-h'],
                        ];
                        ?>
                        <div class="payment-method-grid" id="pa-method-grid">
                            <?php foreach ($methods as $m): ?>
                                <button type="button"
                                    class="payment-method-card <?php echo $currentMethod === $m['value'] ? 'is-active' : ''; ?>"
                                    data-method="<?php echo $m['value']; ?>"
                                    data-tooltip="<?php echo $m['label']; ?>">
                                    <i class="fas <?php echo $m['icon']; ?>"></i>
                                    <strong><?php echo $m['label']; ?></strong>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <input type="hidden" name="payment_method" id="pa-method-hidden" value="<?php echo htmlspecialchars($currentMethod); ?>" required>
                        <p id="pa-method-err" class="pa-field-err" style="display:none; color:var(--finance-danger); font-size:0.82rem; margin-top:0.25rem;">Please choose a payment method.</p>

                        <div class="payment-form-row" style="margin-top:1rem;">
                            <div>
                                <label class="pa-label" for="pa-txn-ref">
                                    Transaction Reference
                                    <button type="button" class="wm-help" data-tooltip="Bank reference number, cheque number, mobile money transaction ID, etc." aria-label="Help">?</button>
                                </label>
                                <input type="text" id="pa-txn-ref" name="transaction_reference"
                                    value="<?php echo htmlspecialchars($paymentTransactionValue); ?>"
                                    placeholder="e.g. TXN-2024-00123, CHQ-0047…"
                                    class="pa-input">
                            </div>
                        </div>
                    </div>

                    <!-- Step 3: Amount & details -->
                    <div class="payment-panel" id="pa-amount-panel">
                        <div class="payment-panel__header payment-panel__header--compact">
                            <div>
                                <span class="payment-panel__kicker">Step 3</span>
                                <h2 class="payment-panel__title"><i class="fas fa-coins"></i> Amount & Details</h2>
                            </div>
                        </div>

                        <div class="payment-form-row">
                            <div>
                                <label class="pa-label" for="pa-amount">
                                    Payment Amount <span class="pa-required">*</span>
                                    <button type="button" class="wm-help" data-tooltip="Enter the total amount received<?php echo $vatEnabled ? ' (including VAT — the VAT portion is shown below)' : ''; ?>. This is what reduces the balance due. Leave blank only if fully paid and recording an adjustment." aria-label="Help">?</button>
                                </label>
                                <div class="pa-amount-wrap">
                                    <span class="pa-currency"><?php echo htmlspecialchars($currency_symbol); ?></span>
                                    <input type="number" id="pa-amount" name="payment_amount"
                                        step="0.01" min="0"
                                        value="<?php echo htmlspecialchars((string)($payment['total_amount'] ?? '')); ?>"
                                        <?php echo $editLocked ? 'readonly title="Locked: this payment has refunds against it"' : ''; ?>
                                        <?php echo ($editId && $editRefundedTotal > 0 && !$editLocked) ? 'min="' . htmlspecialchars((string)$editRefundedTotal) . '"' : ''; ?>
                                        class="pa-input pa-input--amount"
                                        placeholder="0.00"
                                        required>
                                </div>
                                <?php $paRateOk = !empty($paBookedRate['ok']); ?>
                                <div id="pa-booked-rate" class="pa-booked-rate" style="<?php echo $paRateOk ? '' : 'display:none;'; ?>margin-top:0.5rem;padding:0.6rem 0.75rem;border:1px solid var(--finance-border);border-radius:8px;background:var(--finance-surface-alt, transparent);">
                                    <p id="pa-booked-rate-line" style="margin:0;font-weight:600;font-size:0.9rem;"><?php
                                        if ($paRateOk) {
                                            // Editing a payment: this payment is already inside Paid / Balance, so show only the booked rate
                                            // (the hint below the box shows the balance this edit may use).
                                            echo htmlspecialchars('Booked at ' . $paBookedRate['text'] . ($editId ? '' : ' · Paid so far ' . rh_booked_rate_money($paidDisplay, $paBookedRate['currency']) . ' · Balance due ' . rh_booked_rate_money(max(0, (float)$outstandingAmount), $paBookedRate['currency'])));
                                        }
                                    ?></p>
                                    <small style="display:block;margin-top:0.25rem;color:var(--finance-muted);">The nightly price this guest booked at (VAT and levy included) times the nights. Charge from this, not today's room price. The balance also counts any extras on the bill.</small>
                                    <p id="pa-booked-rate-today" style="<?php echo ($paRateOk && $paBookedRate['today_text'] !== '') ? '' : 'display:none;'; ?>margin:0.35rem 0 0;color:var(--finance-warning);font-size:0.85rem;"><?php echo $paRateOk ? htmlspecialchars($paBookedRate['today_text']) : ''; ?></p>
                                </div>
                                <small id="pa-due-hint" style="display:none;color:var(--finance-muted);margin-top:0.35rem;"></small>
                                <div id="pa-over-wrap" style="display:none;margin-top:0.5rem;">
                                    <p id="pa-over-warn" style="margin:0 0 0.35rem;color:var(--finance-warning);font-size:0.85rem;"></p>
                                    <label style="display:flex;align-items:flex-start;gap:0.5rem;font-size:0.85rem;cursor:pointer;">
                                        <input type="checkbox" name="confirm_overpay" value="1" id="pa-over-cb" style="margin-top:3px;"> <span>The guest paid more than owed</span>
                                    </label>
                                </div>
                                <div id="pa-group-preview" class="rh-review-card" hidden aria-live="polite"></div>
                            </div>
                            <div>
                                <label class="pa-label" for="pa-date">
                                    Payment Date <span class="pa-required">*</span>
                                </label>
                                <input type="date" id="pa-date" name="payment_date"
                                    value="<?php echo htmlspecialchars($payment['payment_date'] ?? date('Y-m-d')); ?>"
                                    class="pa-input"
                                    required>
                            </div>
                        </div>

                        <div class="payment-form-row" style="margin-top:1rem;">
                            <div id="pa-status-field">
                                <?php if (!$editId): ?>
                                    <?php /* Record payment is money that has arrived (owner 2026-12-04): no status choice; the server stores 'completed'. */ ?>
                                    <span class="pa-label">
                                        Payment Status
                                        <button type="button" class="wm-help" data-tooltip="Record only money that has arrived. Part or full payment is worked out from the amount." aria-label="Help">?</button>
                                    </span>
                                    <input type="hidden" id="pa-status" name="payment_status" value="completed">
                                    <p class="pa-static">Received</p>
                                <?php else: ?>
                                <?php $paOpenEntry = !$editLocked && !in_array((string)$payment['payment_status'], ['completed', 'paid', 'cancelled'], true); ?>
                                <label class="pa-label" for="pa-status">
                                    Payment Status <span class="pa-required">*</span>
                                    <?php if ($paOpenEntry): ?>
                                    <button type="button" class="wm-help" data-tooltip="This entry is not counted yet. Money received counts it now, issues the receipt and updates the balance. Cancel this entry if the money never arrived, or if it was already entered again as a new payment (otherwise it is counted twice)." aria-label="Help">?</button>
                                    <?php else: ?>
                                    <button type="button" class="wm-help" data-tooltip="'Completed' or 'Paid' triggers a receipt email to the guest and updates the booking balance immediately." aria-label="Help">?</button>
                                    <?php endif; ?>
                                </label>
                                <?php if ($editLocked): ?>
                                    <input type="hidden" name="payment_status" value="<?php echo htmlspecialchars((string)$payment['payment_status']); ?>">
                                <?php endif; ?>
                                <select id="pa-status" name="payment_status" class="pa-input" required <?php echo $editLocked ? 'disabled' : ''; ?>>
                                    <?php
                                    $statuses = [
                                        'pending'   => 'Pending',
                                        'partial'   => 'Partial',
                                        'paid'      => 'Paid',
                                        'completed' => 'Completed',
                                        'refunded'  => 'Refunded',
                                        'partially_refunded' => 'Partially refunded',
                                        'cancelled' => 'Cancelled',
                                    ];
                                    // Money already collected stays collected: Pending / Partial would silently
                                    // un-collect it, so only the two collected statuses are offered.
                                    $collectedLock = !$editLocked && $payment && in_array((string)$payment['payment_status'], ['completed', 'paid'], true);
                                    if ($collectedLock) {
                                        $statuses = array_intersect_key($statuses, ['paid' => true, 'completed' => true]);
                                    } elseif (!$editLocked) {
                                        // Pending / part entry: "Money received" or "Cancel this entry"; a cancelled entry stays cancelled.
                                        $statuses = rh_payment_add_status_choices($payment);
                                    } else {
                                        $statuses = array_intersect_key($statuses, [(string)$payment['payment_status'] => true]);
                                    }
                                    $currentStatus = $payment['payment_status'] ?? 'completed';
                                    if (!isset($statuses[$currentStatus])):
                                        // Nothing preselected: saving must never mark the entry received (or cancel it) by default.
                                    ?>
                                        <option value="" selected disabled>Choose…</option>
                                    <?php
                                    endif;
                                    foreach ($statuses as $val => $lbl):
                                    ?>
                                        <option value="<?php echo htmlspecialchars((string)$val); ?>" <?php echo $currentStatus === $val ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars((string)$lbl); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if (!empty($collectedLock)): ?>
                                    <p class="pa-hint">Use Process Refund to give money back.</p>
                                <?php elseif ($paOpenEntry): ?>
                                    <p class="pa-hint">Part or full payment is worked out from the amount.</p>
                                    <p class="pa-hint"><strong>Already entered this money again as a new payment?</strong> Choose Cancel this entry, or it will be counted twice.</p>
                                <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div style="margin-top:1rem;">
                            <label class="pa-label" for="pa-cc">
                                Additional CC Emails
                                <button type="button" class="wm-help" data-tooltip="Comma-separated addresses that will receive a copy of the receipt email in addition to default finance recipients." aria-label="Help">?</button>
                            </label>
                            <input type="text" id="pa-cc" name="cc_emails"
                                value="<?php echo htmlspecialchars($payment['cc_emails'] ?? ''); ?>"
                                placeholder="extra@example.com, manager@hotel.com"
                                class="pa-input">
                        </div>

                        <div style="margin-top:1rem;">
                            <label class="pa-label" for="pa-notes">Notes</label>
                            <textarea id="pa-notes" name="notes" class="pa-input pa-textarea"
                                placeholder="Any additional notes about this payment…"><?php echo htmlspecialchars($payment['notes'] ?? ''); ?></textarea>
                        </div>
                    </div>

                    <!-- Actions bar -->
                    <div class="payment-actions-bar" id="pa-actions-bar">
                        <a href="payments.php" class="tbl-btn tbl-btn--view">Cancel</a>
                        <button type="submit" class="tbl-btn tbl-btn--confirm" id="pa-submit-btn">
                            <i class="fas fa-save"></i>
                            <?php echo $editId ? 'Update Payment' : 'Record Payment'; ?>
                        </button>
                    </div>

                </div><!-- /.payment-console__main -->

                <!-- ── SIDE column: live summary ─────────────────────── -->
                <div class="payment-console__side">

                    <div class="payment-summary-card payment-summary-card--sticky" id="pa-summary-card">
                        <div class="payment-panel__kicker">Live Summary</div>
                        <h2 class="payment-summary-card__title" style="margin-top:0.25rem; font-size:1.15rem;">
                            Payment Preview
                        </h2>

                        <!-- Amount breakdown -->
                        <div class="payment-total-preview" id="pa-preview">
                            <div class="payment-total-preview__row">
                                <span>Subtotal</span>
                                <strong id="prev-subtotal"><?php echo $currency_symbol; ?>0.00</strong>
                            </div>
                            <?php if ($vatEnabled): ?>
                                <div class="payment-total-preview__row">
                                    <span>VAT (<?php echo $vatRate; ?>%)</span>
                                    <strong id="prev-vat"><?php echo $currency_symbol; ?>0.00</strong>
                                </div>
                            <?php endif; ?>
                            <div class="payment-total-preview__row payment-total-preview__row--total">
                                <span>Total to record</span>
                                <strong id="prev-total"><?php echo $currency_symbol; ?>0.00</strong>
                            </div>
                        </div>

                        <!-- Outstanding meter (shows when booking linked) -->
                        <div class="payment-summary-card__meter" id="pa-meter" style="display:none;">
                            <span>Outstanding after this payment</span>
                            <strong id="pa-meter-val">—</strong>
                            <div id="pa-meter-bar-wrap" style="margin-top:0.5rem; height:6px; border-radius:4px; background:var(--finance-border); overflow:hidden;">
                                <div id="pa-meter-bar" style="height:100%; border-radius:4px; background:var(--finance-success); width:0%; transition:width 0.4s;"></div>
                            </div>
                        </div>

                        <!-- Method recap -->
                        <div style="margin-top:1rem; padding:0.75rem; background:var(--finance-bg); border:1px solid var(--finance-border); border-radius:8px; font-size:0.85rem;">
                            <div style="color:var(--finance-muted); font-size:0.72rem; font-weight:700; letter-spacing:0.06em; text-transform:uppercase; margin-bottom:0.35rem;">Method</div>
                            <span id="prev-method" style="color:var(--finance-text); font-weight:600;">—</span>
                        </div>

                        <!-- Status recap -->
                        <div style="margin-top:0.65rem; padding:0.75rem; background:var(--finance-bg); border:1px solid var(--finance-border); border-radius:8px; font-size:0.85rem;">
                            <div style="color:var(--finance-muted); font-size:0.72rem; font-weight:700; letter-spacing:0.06em; text-transform:uppercase; margin-bottom:0.35rem;">Status</div>
                            <span id="prev-status" style="color:var(--finance-text); font-weight:600;">—</span>
                        </div>

                        <!-- Email notice -->
                        <div id="pa-email-notice" style="display:none; margin-top:0.65rem; padding:0.75rem; background:var(--finance-info-bg); border:1px solid var(--finance-info-border); border-radius:8px; font-size:0.82rem; color:var(--finance-info);">
                            <i class="fas fa-envelope"></i> A receipt email will be sent to the guest on save.
                        </div>
                    </div>

                </div><!-- /.payment-console__side -->

            </div><!-- /.payment-console -->
        </form>
    </div><!-- /.admin-container -->

    <script src="js/admin-walkme.js" data-no-spa></script>
    <script>
    (function () {
        'use strict';

        /* ── PHP data ─────────────────────────────────────────── */
        const VAT_RATE      = <?php echo (float)$vatRate; ?>;
        const VAT_ENABLED   = <?php echo $vatEnabled ? 'true' : 'false'; ?>;
        const CURRENCY      = <?php echo json_encode($currency_symbol); ?>;
        const IS_EDIT       = <?php echo $editId ? 'true' : 'false'; ?>;
        const PRE_BOOKING   = <?php echo $bookingDetails ? 'true' : 'false'; ?>;
        const PRE_DUE       = <?php echo (float)$outstandingAmount; ?>;
        const PRE_GROUP_ROOMS = <?php echo (int)$paGroupRooms; ?>; // rooms in this booking's group (1 = single booking: no group check)
        const PRE_RATE      = <?php echo json_encode(!empty($paBookedRate['ok']) ? ['text' => $paBookedRate['text'], 'today_text' => $paBookedRate['today_text']] : null, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const EDIT_CREDITED = <?php echo ($editId && $payment && in_array((string)$payment['payment_status'], ['completed', 'paid'], true)) ? (float)$payment['total_amount'] : 0; ?>;

        /* ── Element refs ─────────────────────────────────────── */
        const amountInput   = document.getElementById('pa-amount');
        const statusSel     = document.getElementById('pa-status');
        const methodHidden  = document.getElementById('pa-method-hidden');
        const hdType        = document.getElementById('hd-booking-type');
        const hdId          = document.getElementById('hd-booking-id');

        /* ── Helpers ──────────────────────────────────────────── */
        function fmt(n) {
            return CURRENCY + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        function el(id) { return document.getElementById(id); }
        /* Same money format as the booked-rate line (rh_booked_rate_money): "K356,000.00" / "MWK 356,000.50", always 2 decimals. */
        function money(n) {
            let v = Math.round((Number(n) || 0) * 100) / 100;
            const neg = v < 0; v = Math.abs(v);
            const dec = 2;
            const sep = (CURRENCY.length > 1 && /^[A-Za-z]+$/.test(CURRENCY)) ? ' ' : '';
            return (neg ? '-' : '') + CURRENCY + sep + v.toLocaleString('en-US', { minimumFractionDigits: dec, maximumFractionDigits: dec });
        }
        /* "Booked at K356,000 × 3 nights = K1,068,000 · Paid so far · Balance due" by the amount box (room bookings). */
        function renderBookedRate(paid, due) {
            const box = el('pa-booked-rate');
            if (!box) return;
            if (!_linkedRate || !_linkedRate.text) { box.style.display = 'none'; return; }
            el('pa-booked-rate-line').textContent = 'Booked at ' + _linkedRate.text + ' · Paid so far ' + money(paid) + ' · Balance due ' + money(Math.max(0, due));
            const t = el('pa-booked-rate-today');
            t.textContent = _linkedRate.today_text || '';
            t.style.display = _linkedRate.today_text ? '' : 'none';
            box.style.display = '';
        }

        /* ── Live calculation preview ─────────────────────────────
           The amount entered is the GROSS received (what the payer actually
           hands over, VAT included) — this is exactly what is stored as the
           payment's total_amount and what reduces the account balance. We
           EXTRACT the VAT portion from it (never add on top), so the preview
           matches how the payment is recorded and reconciles against the
           account's gross outstanding. */
        function updatePreview() {
            const gross = parseFloat(amountInput.value) || 0;
            const net   = VAT_ENABLED && VAT_RATE > 0 ? gross / (1 + VAT_RATE / 100) : gross;
            const vat   = gross - net;

            el('prev-subtotal').textContent = fmt(net);
            if (VAT_ENABLED && el('prev-vat')) el('prev-vat').textContent = fmt(vat);
            el('prev-total').textContent    = fmt(gross);

            // Outstanding meter — compare the gross received against the gross due.
            const total = gross;
            const dueEl = el('pa-meter');
            if (dueEl && _linkedDue !== null) {
                dueEl.style.display = '';
                const remaining = Math.max(0, _linkedDue - total);
                el('pa-meter-val').textContent = remaining <= 0
                    ? '✓ Fully covered'
                    : fmt(remaining) + ' remaining';
                el('pa-meter-val').style.color = remaining <= 0
                    ? 'var(--finance-success)'
                    : 'var(--finance-danger)';
                const pct = _linkedDue > 0 ? Math.min(100, (total / _linkedDue) * 100) : 100;
                el('pa-meter-bar').style.width = pct + '%';
                el('pa-meter-bar').style.background = remaining <= 0
                    ? 'var(--finance-success)'
                    : 'var(--finance-accent)';
            }

            syncOverpay(gross);

            // Email notice
            const emailNotice = el('pa-email-notice');
            if (emailNotice) {
                const triggerStatus = ['completed', 'paid'];
                emailNotice.style.display = triggerStatus.includes(statusSel.value) ? '' : 'none';
            }
        }

        /* Company pays later: "Paid by" shows only for an on-account room booking; nothing preselected, required then. */
        function setPaidBy(b) {
            const fs = el('pa-paid-by');
            if (!fs) return;
            const on = !!b;
            fs.hidden = !on;
            fs.disabled = !on;
            fs.querySelectorAll('input[name="paid_by"]').forEach(function (r) { r.checked = false; });
            if (on) {
                el('pa-paid-by-company').textContent = b.company_name || 'The company';
                el('pa-paid-by-note').textContent = (b.company_name || 'The company') + ' owes ' + fmt(b.company_due) + ' · the guest owes ' + fmt(b.guest_due);
            }
            updatePreview();
        }
        function paidByCompany() {
            const fs = el('pa-paid-by');
            const c = fs && !fs.disabled ? fs.querySelector('input[name="paid_by"]:checked') : null;
            return !!(c && c.value === 'company');
        }
        if (el('pa-paid-by')) {
            el('pa-paid-by').querySelectorAll('input[name="paid_by"]').forEach(function (r) { r.addEventListener('change', updatePreview); });
        }

        /* Balance due next to the amount; more than owed needs the explicit tick (the server enforces it too). */
        function syncOverpay(gross) {
            const hint = el('pa-due-hint'), wrap = el('pa-over-wrap'), warn = el('pa-over-warn'), cb = el('pa-over-cb');
            if (!hint || !wrap) return;
            if (_linkedDue === null) { hint.style.display = 'none'; wrap.style.display = 'none'; cb.required = false; return; }
            if (paidByCompany()) {
                // A company payment can never be more than the company owes (no overpay tick; the server refuses it).
                hint.style.display = 'none'; wrap.style.display = 'none'; cb.required = false; cb.checked = false; return;
            }
            const limit = _linkedDue + EDIT_CREDITED;
            hint.style.display = '';
            hint.textContent = 'Balance due ' + fmt(limit);
            const extra = gross - limit;
            const over = limit > 0.01 && extra > 0.01;
            wrap.style.display = over ? '' : 'none';
            let overText = 'That is ' + fmt(extra) + ' more than owed. The extra will be issued to the guest as a credit note.';
            if (over && _linkedRate && _linkedRate.text && groupScope() !== 'group') {
                overText = 'This booking was booked at ' + _linkedRate.text + '; balance due ' + money(limit) + '. You are entering ' + money(gross) + ' (' + money(extra) + ' more than owed).'
                    + (_linkedRate.today_text ? ' ' + _linkedRate.today_text : '')
                    + ' Tick the box only if the guest really paid more: the extra becomes a credit note.';
            }
            warn.textContent = over ? overText : '';
            cb.required = over;
            if (!over) cb.checked = false;
        }

        /* ── Method card picker ───────────────────────────────── */
        const methodLabels = {
            cash: 'Cash', bank_transfer: 'Bank Transfer', credit_card: 'Credit Card',
            debit_card: 'Debit Card', mobile_money: 'Mobile Money', cheque: 'Cheque', other: 'Other'
        };

        document.querySelectorAll('#pa-method-grid .payment-method-card').forEach(function (btn) {
            btn.addEventListener('click', function () {
                document.querySelectorAll('#pa-method-grid .payment-method-card').forEach(function (b) {
                    b.classList.remove('is-active');
                });
                btn.classList.add('is-active');
                const val = btn.dataset.method;
                methodHidden.value = val;
                localStorage.setItem('lastPaymentMethod', val);
                el('prev-method').textContent = methodLabels[val] || val;
                el('pa-method-err').style.display = 'none';
            });
        });

        // Restore last method on fresh form
        if (!IS_EDIT && !methodHidden.value) {
            const last = localStorage.getItem('lastPaymentMethod');
            if (last) {
                const btn = document.querySelector('#pa-method-grid [data-method="' + last + '"]');
                if (btn) btn.click();
            }
        } else if (methodHidden.value) {
            el('prev-method').textContent = methodLabels[methodHidden.value] || methodHidden.value;
        }

        /* ── Booking type toggle ──────────────────────────────── */
        let _activeType = hdType.value || 'room';
        let _linkedDue  = PRE_BOOKING ? PRE_DUE : null;
        let _linkedRate = PRE_RATE;   // room booking: { text, today_text } from includes/booked-rate.php, else null

        function setActiveType(type) {
            _activeType = type;
            hdType.value = type;
            document.querySelectorAll('.pa-type-btn').forEach(function (b) {
                b.classList.toggle('is-active', b.dataset.type === type);
            });
            // Clear any existing selection when switching type
            _clearSelection();
        }

        document.querySelectorAll('.pa-type-btn').forEach(function (btn) {
            btn.addEventListener('click', function () { setActiveType(btn.dataset.type); });
        });

        /* ── Booking search ───────────────────────────────────── */
        let _searchTimer = null;
        const searchInput   = el('pa-search-input');
        const searchResults = el('pa-search-results');
        const selectedCard  = el('pa-selected-card');
        const pickerEl      = el('pa-picker');

        if (searchInput) {
            searchInput.addEventListener('input', function () {
                const q = searchInput.value.trim();
                clearTimeout(_searchTimer);
                if (q.length < 2) {
                    if (searchResults) { searchResults.innerHTML = ''; searchResults.hidden = true; }
                    return;
                }
                _searchTimer = setTimeout(function () { _doSearch(q); }, 280);
            });

            searchInput.addEventListener('focus', function () {
                const q = searchInput.value.trim();
                if (q.length >= 2) _doSearch(q);
                else _loadRecent();
            });
        }

        document.addEventListener('click', function (e) {
            if (searchResults && !e.target.closest('#pa-search-wrap')) {
                searchResults.hidden = true;
            }
        });

        function _doSearch(q) {
            if (!searchResults) return;
            searchResults.innerHTML = '<div class="booking-search-loading"><i class="fas fa-spinner fa-spin"></i> Searching…</div>';
            searchResults.hidden = false;
            fetch('api/search-bookings.php?type=' + encodeURIComponent(_activeType) + '&q=' + encodeURIComponent(q))
                .then(function (r) { return r.json(); })
                .then(function (data) { _renderResults(data); })
                .catch(function () {
                    searchResults.innerHTML = '<div class="booking-search-no-results">Search error — please try again.</div>';
                });
        }

        function _loadRecent() {
            if (!searchResults) return;
            searchResults.innerHTML = '<div class="booking-search-loading"><i class="fas fa-spinner fa-spin"></i> Loading recent…</div>';
            searchResults.hidden = false;
            fetch('api/search-bookings.php?type=' + encodeURIComponent(_activeType) + '&recent=1')
                .then(function (r) { return r.json(); })
                .then(function (data) { _renderResults(data, true); })
                .catch(function () {
                    searchResults.innerHTML = '<div class="booking-search-no-results">Could not load recent bookings.</div>';
                });
        }

        function _renderResults(data, isRecent) {
            if (!searchResults) return;
            const bookings = (data && data.bookings) ? data.bookings : [];
            if (bookings.length === 0) {
                searchResults.innerHTML = '<div class="booking-search-no-results">' +
                    (isRecent ? 'No recent bookings.' : 'No bookings found.') + '</div>';
                return;
            }
            let html = '';
            bookings.forEach(function (b) {
                const isDue = b.amount_due > 0;
                const dueCls = isDue ? 'is-due' : 'is-settled';
                const dueLabel = isDue ? 'Balance due ' + fmt(b.amount_due) : '✓ Nothing owed';
                let ref, name, sub;
                if (_activeType === 'room') {
                    ref  = b.booking_reference || '';
                    name = b.guest_name || '';
                    sub  = _esc(b.room_name || '') + ' &bull; ' + _esc(b.check_in_date || '') + ' → ' + _esc(b.check_out_date || '')
                        + (b.group_label ? ' &bull; ' + _esc(b.group_label) : '');
                } else {
                    ref  = b.enquiry_reference || '';
                    name = b.organization_name || b.contact_name || '';
                    sub  = (b.start_date || '') + ' → ' + (b.end_date || '');
                }
                html += '<button type="button" class="booking-search-item" data-booking=\'' +
                    JSON.stringify(b).replace(/'/g, '&#39;') + '\'>' +
                    '<strong>' + _esc(ref) + ' &mdash; ' + _esc(name) + '</strong>' +
                    '<small>' + sub + '</small>' +
                    '<small class="' + dueCls + '">' + dueLabel + '</small>' +
                    '</button>';
            });
            searchResults.innerHTML = html;
            searchResults.querySelectorAll('.booking-search-item').forEach(function (item) {
                item.addEventListener('click', function () {
                    const b = JSON.parse(item.dataset.booking);
                    _selectBooking(b);
                    searchResults.hidden = true;
                });
            });
        }

        function _selectBooking(b) {
            hdId.value    = b.id;
            hdType.value  = _activeType;
            _linkedDue    = parseFloat(b.amount_due) || 0;
            _linkedRate   = (_activeType === 'room' && b.booked_rate && b.booked_rate.text) ? b.booked_rate : null;

            // Populate selected card
            const typeLabels = { room: 'Room Booking', conference: 'Conference Booking', gym: 'Gym Membership', event: 'Event Booking' };
            el('psc-type').textContent = typeLabels[_activeType] || 'Booking';

            // Grand total (gross, incl. VAT + any room folio extras) = paid + due,
            // so the card's Total always reconciles with Paid + Amount Due and is
            // never lower than the outstanding balance.
            const _paid  = parseFloat(b.amount_paid) || 0;
            const _due   = parseFloat(b.amount_due) || 0;
            const _grand = _paid + _due;

            if (_activeType === 'room') {
                el('psc-name').textContent = b.guest_name || '';
                el('psc-ref').textContent  = (b.booking_reference || '') + ' · ' + (b.room_name || '') + (b.group_label ? ' · ' + b.group_label : '');
                el('psc-meta').innerHTML   =
                    _metaItem('Check-in',  b.check_in_date) +
                    _metaItem('Check-out', b.check_out_date) +
                    _metaItem('Total (incl. VAT & extras)', fmt(_grand)) +
                    _metaItem('Paid',      fmt(_paid)) +
                    (_linkedRate ? _metaItem('Booked at', _linkedRate.text) : '');
            } else {
                el('psc-name').textContent = b.organization_name || b.contact_name || '';
                el('psc-ref').textContent  = b.enquiry_reference || '';
                el('psc-meta').innerHTML   =
                    _metaItem('Start', b.start_date) +
                    _metaItem('End',   b.end_date) +
                    _metaItem('Total (incl. VAT)', fmt(_grand)) +
                    _metaItem('Paid',  fmt(_paid));
            }

            renderBookedRate(_paid, _due);
            setPaidBy(_activeType === 'room' && b.on_account ? b : null);
            loadGroupFor(_activeType === 'room' && _linkedDue > 0.01 ? b.id : 0, b.group_rooms || 1);

            const dueEl = el('psc-due');
            dueEl.textContent = fmt(_linkedDue);
            dueEl.style.color = _linkedDue > 0 ? 'var(--finance-danger)' : 'var(--finance-success)';

            // Show card, hide picker
            if (pickerEl)      pickerEl.style.display = 'none';
            if (selectedCard)  selectedCard.hidden = false;

            // Fully paid warning
            const fpWarn = el('pa-fullypaid-warn');
            if (fpWarn) {
                if (_linkedDue <= 0) {
                    fpWarn.style.display = '';
                    amountInput.disabled = true;
                    amountInput.value    = '';
                    setSubmitBlocked(true);
                } else {
                    fpWarn.style.display = 'none';
                    amountInput.disabled = false;
                    setSubmitBlocked(false);
                    // Auto-fill outstanding amount
                    amountInput.value = _linkedDue.toFixed(2);
                }
            } else {
                amountInput.value = _linkedDue > 0 ? _linkedDue.toFixed(2) : '';
            }

            // Auto-set status to completed
            if (statusSel.value === 'pending') statusSel.value = 'completed';

            // Show the outstanding meter
            const meter = el('pa-meter');
            if (meter) meter.style.display = '';

            updatePreview();
        }

        function setSubmitBlocked(blocked) {
            const sb = el('pa-submit-btn');
            if (sb) sb.disabled = !!blocked;
        }

        function _clearSelection() {
            hdId.value   = '';
            _linkedDue   = null;
            _linkedRate  = null;
            renderBookedRate(0, 0);
            setPaidBy(null);
            loadGroupFor(0);
            if (selectedCard) selectedCard.hidden = true;
            if (pickerEl)     pickerEl.style.display = '';
            if (searchInput)  searchInput.value = '';
            if (searchResults){ searchResults.innerHTML = ''; searchResults.hidden = true; }
            amountInput.disabled = false;
            amountInput.value    = '';
            setSubmitBlocked(false);
            const fpWarn = el('pa-fullypaid-warn');
            if (fpWarn) fpWarn.style.display = 'none';
            const meter = el('pa-meter');
            if (meter) meter.style.display = 'none';
            updatePreview();
        }

        const clearBtn = el('pa-clear-btn');
        if (clearBtn) clearBtn.addEventListener('click', _clearSelection);

        // Linked account with nothing owed: no payment can be recorded
        if (PRE_BOOKING && !IS_EDIT && PRE_DUE <= 0.01) {
            amountInput.disabled = true;
            amountInput.value = '';
            setSubmitBlocked(true);
        }

        /* ── Status change watcher ────────────────────────────── */
        // A new payment has no status choice (a hidden 'completed' = Received); an edit of a pending entry has a select.
        function statusText() {
            if (statusSel.tagName !== 'SELECT') return 'Received';
            const o = statusSel.selectedIndex >= 0 ? statusSel.options[statusSel.selectedIndex] : null;
            return o && o.value ? o.text.trim() : '—';
        }
        statusSel.addEventListener('change', function () {
            el('prev-status').textContent = statusText();
            updatePreview();
            requestGroupPreview();
        });
        el('prev-status').textContent = statusText();

        /* ── Amount watcher ───────────────────────────────────── */
        amountInput.addEventListener('input', updatePreview);
        amountInput.addEventListener('input', requestGroupPreview);

        /* ── Form submission guard ────────────────────────────── */
        document.getElementById('pa-form').addEventListener('submit', function (e) {
            let ok = true;
            if (!methodHidden.value) {
                el('pa-method-err').style.display = '';
                el('pa-method-panel').scrollIntoView({ behavior: 'smooth', block: 'center' });
                ok = false;
            }
            // Room in a group: the choice is required, and a whole-group payment only goes with the split shown for this amount.
            const gfs = el('pa-group-scope');
            if (ok && gfs && !gfs.disabled && !groupScope()) {
                gfs.scrollIntoView({ behavior: 'smooth', block: 'center' });
                el('pa-group-note').textContent = 'Choose this room only or the whole group.';
                ok = false;
            }
            if (ok && groupScope() === 'group' && !groupPreviewReady()) {
                renderGroupPreview();
                el('pa-group-preview').scrollIntoView({ behavior: 'smooth', block: 'center' });
                ok = false;
            }
            if (!ok) e.preventDefault();
        });

        /* -- Room in a group (owner 2026-11-13): "This room only" / "Whole group (split across rooms)" --
           The split comes from the server (payment-add.php?rh_group_split, read-only) so what staff see is exactly what is
           recorded; the balances it used are posted back and the server refuses if any changed. Nothing is recorded
           until Record Payment is confirmed. */
        let _group = null, _roomDue = null, _gpPreview = null, _gpTimer = null, _gpLoadSeq = 0, _gpPrevSeq = 0;
        function groupScope() {
            const fs = el('pa-group-scope');
            const c = fs && !fs.disabled ? fs.querySelector('input[name="pay_scope"]:checked') : null;
            return c ? c.value : '';
        }
        function gpFetch(id, amount) {
            return fetch('payment-add.php?rh_group_split=1&booking_id=' + encodeURIComponent(id) + '&amount=' + encodeURIComponent((Number(amount) || 0).toFixed(2)),
                { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
                .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.json(); });
        }
        function setGroup(data) {
            const fs = el('pa-group-scope');
            if (!fs) return;
            if (_group && groupScope() === 'group' && _roomDue !== null) { _linkedDue = _roomDue; }
            _group = (data && data.ok && data.is_group && data.can_group) ? data : null;
            // A group that cannot take a whole-group payment here (company-billed): say why, in plain words.
            const blk = el('pa-group-blocked');
            if (blk) {
                const why = (data && data.ok && data.is_group && !data.can_group && data.reason) ? data.reason : '';
                blk.textContent = why;
                blk.hidden = why === '';
            }
            _roomDue = _group ? _linkedDue : null;
            _gpPreview = null;
            fs.hidden = !_group;
            fs.disabled = !_group;
            fs.querySelectorAll('input[name="pay_scope"]').forEach(function (r) { r.checked = false; });
            el('pa-group-expect').value = '';
            if (_group) {
                const owing = _group.rooms.filter(function (r) { return r.owed > 0.009; }).length;
                el('pa-group-note').textContent = _group.rooms.length + ' rooms in this group, ' + owing + ' still owe. Group balance ' + fmt(_group.group_owed) + '.';
            }
            renderGroupPreview();
            updatePreview();
        }
        function loadGroupFor(id, rooms) {
            const seq = ++_gpLoadSeq;
            setGroup(null);
            // Only rooms the server counted as part of a group pay for the group check; single bookings never wait for it.
            if (IS_EDIT || !id || hdType.value !== 'room' || !el('pa-group-scope') || !(Number(rooms) > 1)) return;
            gpFetch(id, 0).then(function (d) {
                if (seq === _gpLoadSeq && String(hdId.value) === String(id)) setGroup(d);
            }).catch(function () { /* not readable: this room only, exactly as before */ });
        }
        function onScopeChange() {
            if (!_group) return;
            const cur = Math.round((parseFloat(amountInput.value) || 0) * 100) / 100;
            if (groupScope() === 'group') {
                _linkedDue = _group.group_owed;
                if (!amountInput.value || Math.abs(cur - (_roomDue || 0)) < 0.005) amountInput.value = _group.group_owed.toFixed(2);
            } else {
                _linkedDue = _roomDue;
                if (!amountInput.value || Math.abs(cur - _group.group_owed) < 0.005) amountInput.value = (_roomDue || 0).toFixed(2);
            }
            updatePreview();
            requestGroupPreview();
        }
        /* A whole-group payment is money received only (the server refuses pending ones too). */
        function groupStatusOk() {
            return !statusSel || ['completed', 'paid'].indexOf(statusSel.value) !== -1;
        }
        function groupPreviewReady() {
            const amt = Math.round((parseFloat(amountInput.value) || 0) * 100) / 100;
            return !!(groupStatusOk() && _gpPreview && _gpPreview.ok && _gpPreview.can_group && amt > 0 && Math.abs(_gpPreview.amount - amt) < 0.005 && el('pa-group-expect').value);
        }
        function requestGroupPreview() {
            clearTimeout(_gpTimer);
            if (groupScope() !== 'group') { _gpPreview = null; if (el('pa-group-expect')) el('pa-group-expect').value = ''; renderGroupPreview(); return; }
            const amt = Math.round((parseFloat(amountInput.value) || 0) * 100) / 100;
            if (!groupPreviewReady()) { _gpPreview = null; el('pa-group-expect').value = ''; }
            renderGroupPreview();
            if (!(amt > 0)) return;
            const id = hdId.value, seq = ++_gpPrevSeq;
            _gpTimer = setTimeout(function () {
                gpFetch(id, amt).then(function (d) {
                    if (seq !== _gpPrevSeq || String(hdId.value) !== String(id)) return;
                    _gpPreview = d;
                    el('pa-group-expect').value = (d && d.ok && d.can_group) ? JSON.stringify(d.expect || {}) : '';
                    renderGroupPreview();
                }).catch(function () {
                    if (seq !== _gpPrevSeq) return;
                    _gpPreview = { ok: false, error: 'Could not work out the split. Check the connection and try again.' };
                    renderGroupPreview();
                });
            }, 250);
        }
        function renderGroupPreview() {
            const box = el('pa-group-preview');
            if (!box) return;
            if (groupScope() !== 'group') { box.hidden = true; box.innerHTML = ''; return; }
            box.hidden = false;
            const amt = Math.round((parseFloat(amountInput.value) || 0) * 100) / 100;
            if (!groupStatusOk()) { box.innerHTML = '<strong>Pending whole-group payments are not allowed.</strong> Split a payment across the group only once the money is received: set the status to Completed or Paid, or choose "This room only".'; return; }
            if (!(amt > 0)) { box.innerHTML = '<strong>Enter the amount received to see how it is split across the rooms.</strong>'; return; }
            if (_gpPreview && _gpPreview.ok === false) { box.innerHTML = '<strong>' + _esc(_gpPreview.error || 'Could not work out the split.') + '</strong>'; return; }
            if (!groupPreviewReady()) { box.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Working out the split...'; return; }
            box.innerHTML = groupSplitHtml(_gpPreview, fmt);
        }
        /* The per-room split table (same layout as the Bookings list dialog). */
        function groupSplitHtml(d, money) {
            let rows = '', paidFull = 0, n = 0;
            d.rooms.forEach(function (r) {
                if (!(r.owed > 0.009) && !(r.apply > 0.009)) { paidFull++; return; }
                if (r.apply > 0.009) n++;
                rows += '<tr><td data-label="Room"><span class="rh-group-split-room">' + _esc(r.room || r.booking_reference) + (r.status === 'no-show' ? ' <small>(no-show)</small>' : (r.status === 'cancelled' ? ' <small>(cancelled - fee owed)</small>' : '')) + '<br><small>' + _esc(r.booking_reference) + '</small></span></td>'
                    + '<td data-label="Guest">' + _esc(r.guest_name) + '</td><td class="num" data-label="Owed">' + _esc(money(r.owed)) + '</td><td class="num" data-label="To apply"><strong>' + _esc(money(r.apply)) + '</strong></td></tr>';
            });
            let foot = '<p class="rh-group-split-note">' + _esc(money(d.amount)) + ' split across ' + n + ' room' + (n === 1 ? '' : 's') + ', one receipt each.'
                + (paidFull ? ' ' + paidFull + ' room' + (paidFull === 1 ? ' is' : 's are') + ' already paid in full and get nothing.' : '') + '</p>';
            if (d.excess > 0.009) {
                const xr = d.rooms.filter(function (r) { return r.id === d.excess_room_id; })[0];
                foot += '<p class="rh-group-split-note">' + _esc(money(d.excess)) + ' is more than the group owes. It goes on ' + _esc(xr ? (xr.room || xr.booking_reference) : 'one room') + ' and becomes a credit note (tick the box above).</p>';
            }
            return '<strong>How this payment is split</strong>'
                + '<p class="rh-group-split-help">Owed is what the room still owes. To apply is the share of the payment for that room.</p>'
                + '<div class="rh-group-split-wrap"><table class="rh-group-split"><thead><tr><th>Room<small>Room and booking reference</small></th><th>Guest<small>Who the room is booked for</small></th><th class="num">Owed<small>Still unpaid on this room</small></th><th class="num">To apply<small>Share of the payment for this room</small></th></tr></thead><tbody>'
                + rows + '</tbody></table></div>' + foot;
        }
        if (el('pa-group-scope')) {
            el('pa-group-scope').querySelectorAll('input[name="pay_scope"]').forEach(function (r) { r.addEventListener('change', onScopeChange); });
        }

        /* ── Initial render ───────────────────────────────────── */
        updatePreview();

        // Populate outstanding meter for pre-linked bookings, and — when arriving
        // to collect a specific account (e.g. the "Collect" button) — prefill the
        // full gross outstanding so a full settlement is one click. Skips edits.
        if (PRE_BOOKING) {
            const meter = el('pa-meter');
            if (meter) meter.style.display = '';
            if (!IS_EDIT && PRE_DUE > 0 && amountInput && !amountInput.value) {
                amountInput.value = PRE_DUE.toFixed(2);
            }
            updatePreview();
            if (!IS_EDIT && PRE_DUE > 0.01 && hdType.value === 'room') loadGroupFor(hdId.value, PRE_GROUP_ROOMS);
        }

        /* ── Helpers ──────────────────────────────────────────── */
        function _metaItem(label, value) {
            return '<div><dt>' + label + '</dt><dd>' + _esc(value || '—') + '</dd></div>';
        }
        function _esc(s) {
            return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
        }

        /* ══════════════════════════════════════════════════════
           WalkMe tour registration
           ══════════════════════════════════════════════════════ */
        if (window.AdminWalkMe && !IS_EDIT) {
            AdminWalkMe.registerTour('payment-add', [
                {
                    target: '#pa-booking-panel',
                    icon: 'fa-calendar-check',
                    label: 'Step 1 of 5',
                    title: 'Link a Booking',
                    text: 'Choose <strong>Room</strong> or <strong>Conference</strong>, then type the guest name, reference number, or email address to find the booking. Click any result to link it.',
                },
                {
                    target: '#pa-method-panel',
                    icon: 'fa-wallet',
                    label: 'Step 2 of 5',
                    title: 'Pick the Payment Method',
                    text: 'Click the card that matches how the guest paid — Cash, Card, Bank Transfer, Mobile Money, etc. The last method you used is remembered automatically.',
                },
                {
                    target: '#pa-amount',
                    icon: 'fa-coins',
                    label: 'Step 3 of 5',
                    title: 'Enter the Amount',
                    text: 'The outstanding balance is pre-filled for you. You can change it for partial payments. <?php echo $vatEnabled ? 'VAT at ' . $vatRate . '% is added automatically.' : ''; ?>',
                },
                {
                    target: '#pa-status-field',
                    icon: 'fa-check-circle',
                    label: 'Step 4 of 5',
                    title: 'Money received',
                    text: 'Record only money that has arrived. It is counted straight away, a receipt is sent and the balance drops. Part or full payment is worked out from the amount.',
                },
                {
                    target: '#pa-summary-card',
                    icon: 'fa-receipt',
                    label: 'Step 5 of 5',
                    title: 'Review & Save',
                    text: 'The live summary on the right shows the total, remaining balance, and whether an email will be sent. When everything looks right, click <strong>Record Payment</strong>.',
                    placement: 'left',
                },
            ]);

            // Add "Take a tour" button into hero actions
            const tourAnchor = el('pa-tour-anchor');
            if (tourAnchor) {
                AdminWalkMe.addStartButton(tourAnchor, 'payment-add', 'Tour this page');
            }

            // Auto-start for first-time visitors
            AdminWalkMe.startTour('payment-add');
        }

        // Wire all remaining tooltips (including the ? help buttons)
        if (window.AdminWalkMe) AdminWalkMe.wireTooltips(document);

    }());
    </script>

    <?php require_once 'includes/admin-footer.php'; ?>

