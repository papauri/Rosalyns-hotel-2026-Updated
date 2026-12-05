<?php

/**
 * Booking Details Page
 * Comprehensive booking management with folio/charges and invoice generation
 */
require_once 'admin-init.php';
/** @var PDO $pdo */
/** @var array $user */
/** @var string $csrf_token */

$user = [
    'id' => $_SESSION['admin_user_id'],
    'username' => $_SESSION['admin_username'],
    'role' => $_SESSION['admin_role'],
    'full_name' => $_SESSION['admin_full_name']
];

// Currency symbol is referenced in POST handlers (success messages) and in HTML output below.
// Load it once, early, so it is always defined no matter which branch runs.
$currency_symbol = getSetting('currency_symbol');

$raw_booking_id = $_GET['id'] ?? ($_GET['booking_id'] ?? 0);
$booking_id = filter_var($raw_booking_id, FILTER_VALIDATE_INT);

if (!$booking_id) {
    $_SESSION['error_message'] = 'Invalid booking details request.';
    header('Location: bookings.php');
    exit;
}

// Include timeline functions
require_once '../includes/booking-timeline.php';
require_once '../includes/finance-sequences.php';
require_once __DIR__ . '/includes/booking-lifecycle.php';
require_once __DIR__ . '/includes/finance-account-sync.php';
require_once __DIR__ . '/includes/account-receipt-send.php';
require_once __DIR__ . '/../includes/booked-rate.php'; // booked rate × nights line (owner 2026-11-09)
require_once __DIR__ . '/../includes/quotation-convert.php'; // "Made from quotation" on the Invoices panel
require_once __DIR__ . '/../includes/cancel-reason.php'; // required cancel / no-show reason + ready-made reasons (owner 2026-11-24)
require_once __DIR__ . '/../includes/email-wording.php'; // edit an email's wording before it goes (owner 2026-11-26)
finance_ensure_sequence_tables($pdo);

// Get folio charges for this booking
$folio_charges = getBookingCharges($booking_id, true); // Include voided for display
$folio_summary = getBookingFolioSummary($booking_id);

// Get menu items for quick-add (grouped by category)
$food_menu_items = getMenuItemsForFolio('food');
$drink_menu_items = getMenuItemsForFolio('drink');
$isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

// Lightweight early booking fetch so action handlers can run lifecycle guards
// before the full $booking array is populated later.
$_early_booking = null;
try {
    $_eb = $pdo->prepare("SELECT id, status, amount_paid, amount_due, total_amount, deleted_at FROM bookings WHERE id = ?");
    $_eb->execute([$booking_id]);
    $_early_booking = $_eb->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (PDOException $e) { /* will fail gracefully below */ }

// CSRF guard - covers all 5 state-changing POST handlers on this page
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'Security token invalid. Refresh the page.']);
            exit;
        }
        $_SESSION['error_message'] = 'Security token invalid. Refresh the page.';
        header('Location: booking-details.php?id=' . $booking_id);
        exit;
    }
    // A deleted booking is read-only until restored (restore runs through bookings.php).
    if (!empty($_early_booking['deleted_at'])) {
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'This booking has been deleted. Restore it before making changes.']);
            exit;
        }
        $_SESSION['error_message'] = 'This booking has been deleted. Restore it before making changes.';
        header('Location: booking-details.php?id=' . $booking_id);
        exit;
    }
    // Each action needs the permission its button is shown for (the buttons are hidden without it).
    $_bdNeed = null;
    if (isset($_POST['booking_action'])) {
        $_bdNeed = rhBookingActionPermission((string)$_POST['booking_action']);
    } elseif (in_array((string)($_POST['action'] ?? ''), ['preview_stay_correction', 'stay_correction_apply'], true)) {
        $_bdNeed = rhBookingActionPermission((string)$_POST['action']); // correct_stay_after_checkout (group bookings plan A8)
    } elseif (in_array((string)($_POST['action'] ?? ''), ['reactivate_preview', 'reactivate_apply'], true)) {
        $_bdNeed = rhBookingActionPermission('reactivate'); // reactivate_booking: an expired booking back to pending (owner 2026-11-29)
    } elseif (in_array((string)($_POST['action'] ?? ''), ['group_op_preview', 'group_op_apply'], true)) {
        $_bdNeed = 'edit_booking'; // Make primary room / Remove from group (group bookings plan R3 / R6)
    } elseif ((string)($_POST['action'] ?? '') === 'group_room_guest_save') {
        $_bdNeed = 'edit_booking'; // G3 "Who's staying" on a group room (checked again in the helper)
    } elseif (in_array((string)($_POST['action'] ?? ''), ['group_credit_preview', 'group_credit_apply'], true)) {
        $_bdNeed = 'refund_payment'; // A5: a room's credit pays the rooms that owe (money moves through a credit note)
    } elseif (isset($_POST['adjust_dates']) || isset($_POST['adjust_dates_preview'])) {
        $_bdNeed = rhBookingActionPermission('adjust_dates');
    } elseif (isset($_POST['update_payment'])) {
        $_bdNeed = rhBookingActionPermission('payment');
    } elseif (isset($_POST['charge_action'])) {
        $_bdNeed = rhBookingActionPermission((string)$_POST['charge_action']);
    } elseif (isset($_POST['checkin_arrangement_save'])) {
        $_bdNeed = 'edit_booking'; // pay-later check-in arrangement (owner 2026-11-12: anyone who can edit bookings)
    } elseif (isset($_POST['billing_save'])) {
        $_bdNeed = 'billing_on_account'; // Who pays: company account (owner 2026-11-13, migration 084)
    } elseif (isset($_POST['lower_cancel_fee'])) {
        $_bdNeed = 'waive_cancellation_fee'; // lower / waive a kept cancellation fee (cancellation policy, owner 2026-11-14)
    }
    if ($_bdNeed !== null && !hasPermission((int)($user['id'] ?? 0), $_bdNeed)) {
        $_bdMsg = 'You do not have permission to do that (' . (getAllPermissions()[$_bdNeed]['label'] ?? $_bdNeed) . ').';
        if ($isAjax) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => $_bdMsg]);
            exit;
        }
        $_SESSION['error_message'] = $_bdMsg;
        header('Location: booking-details.php?id=' . $booking_id);
        exit;
    }
}

// Handle charge actions (POST-only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['charge_action'])) {
    $action = $_POST['charge_action'];

    // Lifecycle guard — block charge mutations on terminal / closed bookings
    $lcAction = ($action === 'void_charge') ? 'void_charge' : 'add_charge';
    if ($_early_booking) {
        $lcCheck = bookingAllowsAction($_early_booking, $lcAction);
        if (!$lcCheck['allowed']) {
            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => $lcCheck['reason']]);
                exit;
            }
            $_SESSION['error_message'] = $lcCheck['reason'];
            header('Location: booking-details.php?id=' . $booking_id . '#folio');
            exit;
        }
    }

    try {
        switch ($action) {
            case 'add_charge':
                $description = trim($_POST['description'] ?? '');
                $charge_type = $_POST['charge_type'] ?? 'custom';
                $quantity = (float)($_POST['quantity'] ?? 1);
                $unit_price = (float)($_POST['unit_price'] ?? 0);

                if (!in_array($charge_type, ['custom', 'service', 'minibar', 'laundry', 'room_service', 'breakfast', 'other'], true)) {
                    $_SESSION['error_message'] = 'Invalid charge type.';
                } elseif (mb_strlen($description) > 255) {
                    $_SESSION['error_message'] = 'The description is too long (255 characters maximum).';
                } elseif ($quantity <= 0 || $quantity > 100000) {
                    $_SESSION['error_message'] = 'Quantity must be greater than 0.';
                } elseif (empty($description)) {
                    $_SESSION['error_message'] = 'Please provide a description for the charge.';
                } elseif ($unit_price < 0) {
                    $_SESSION['error_message'] = 'Unit price cannot be negative.';
                } elseif (in_array($_POST['charge_scope'] ?? 'room', ['group_line', 'group_split'], true)) {
                    // Whole group (owner 2026-11-14): one line on the group's lead, or split evenly across the rooms.
                    require_once __DIR__ . '/includes/group-charge.php';
                    $gcMode = $_POST['charge_scope'] === 'group_line' ? 'line' : 'split';
                    if (!empty($_POST['group_preview'])) {
                        $gcPlan = rh_group_charge_plan(rh_group_charge_rooms($pdo, (int)$booking_id), $gcMode, $description, $quantity, $unit_price);
                        $gcOut = rh_group_charge_preview_json($gcPlan, (string)$currency_symbol);
                        if (!empty($gcPlan['ok'])) { // one-time confirm token for this preview (a resend of the confirm is refused)
                            if (!isset($_SESSION['rh_gc_nonce']) || !is_array($_SESSION['rh_gc_nonce'])) {
                                $_SESSION['rh_gc_nonce'] = [];
                            }
                            $gcOut['nonce'] = rh_group_charge_nonce_issue($_SESSION['rh_gc_nonce'], (int)$booking_id, (string)$gcPlan['sig']);
                        }
                        header('Content-Type: application/json; charset=utf-8');
                        echo json_encode($gcOut);
                        exit;
                    }
                    $gcSig = trim((string)($_POST['group_sig'] ?? ''));
                    if (!isset($_SESSION['rh_gc_nonce']) || !is_array($_SESSION['rh_gc_nonce'])) {
                        $_SESSION['rh_gc_nonce'] = [];
                    }
                    // The token is used up here, before anything is posted, whatever happens next.
                    $gcRefuse = $gcSig === '' ? 'Check the per-room preview first, then confirm. Nothing was added.'
                        : rh_group_charge_nonce_take($_SESSION['rh_gc_nonce'], (int)$booking_id, trim((string)($_POST['group_nonce'] ?? '')), $gcSig);
                    if ($gcRefuse !== '') {
                        $_SESSION['error_message'] = $gcRefuse;
                    } else {
                        $gcRes = rh_group_charge_post($pdo, (int)$booking_id, $gcMode, $charge_type, $description, $quantity, $unit_price, $user, $gcSig);
                        $_SESSION[$gcRes['success'] ? 'success_message' : 'error_message'] = $gcRes['success'] ? $gcRes['message'] : 'Failed to add the group charge: ' . $gcRes['message'];
                    }
                } else {
                    $result = addBookingCharge($booking_id, $charge_type, $description, $quantity, $unit_price, null, $user['id']);
                    if ($result['success']) {
                        $_SESSION['success_message'] = "Charge added successfully. Line total: {$currency_symbol}" . number_format($result['line_total'], 2);
                    } else {
                        $_SESSION['error_message'] = 'Failed to add charge: ' . $result['message'];
                    }
                }
                break;

            case 'add_menu_item':
                $menu_type = $_POST['menu_type'] ?? 'food';
                $menu_item_id = (int)($_POST['menu_item_id'] ?? 0);
                $quantity = (float)($_POST['quantity'] ?? 1);

                if ($menu_item_id <= 0) {
                    $_SESSION['error_message'] = 'Please select a menu item.';
                } elseif ($quantity <= 0) {
                    $_SESSION['error_message'] = 'Quantity must be greater than 0.';
                } else {
                    $result = addBookingChargeFromMenu($booking_id, $menu_type, $menu_item_id, $quantity, $user['id']);
                    if ($result['success']) {
                        $_SESSION['success_message'] = "Menu item added to folio. Line total: {$currency_symbol}" . number_format($result['line_total'], 2);
                    } else {
                        $_SESSION['error_message'] = 'Failed to add menu item: ' . $result['message'];
                    }
                }
                break;

            case 'void_charge':
                $charge_id = (int)($_POST['charge_id'] ?? 0);
                $void_reason = trim($_POST['void_reason'] ?? '');

                // The lifecycle guard above checked THIS booking; the charge must belong to it, or a
                // charge on a checked-out/cancelled booking could be voided through an open one.
                $chargeOwner = $pdo->prepare('SELECT booking_id FROM booking_charges WHERE id = ?');
                $chargeOwner->execute([max(0, $charge_id)]);
                $chargeOwnerId = $chargeOwner->fetchColumn();

                if ($charge_id <= 0 || $chargeOwnerId === false || (int)$chargeOwnerId !== (int)$booking_id) {
                    $_SESSION['error_message'] = 'Invalid charge ID.';
                } elseif (mb_strlen($void_reason) > 255) {
                    $_SESSION['error_message'] = 'The void reason is too long (255 characters maximum).';
                } elseif (empty($void_reason)) {
                    $_SESSION['error_message'] = 'Please provide a reason for voiding the charge.';
                } else {
                    $result = voidBookingCharge($charge_id, $void_reason, $user['id']);
                    if ($result['success']) {
                        $_SESSION['success_message'] = 'Charge voided successfully.';
                    } else {
                        $_SESSION['error_message'] = 'Failed to void charge: ' . $result['message'];
                    }
                }
                break;
        }

        // Refresh data after changes
        $folio_charges = getBookingCharges($booking_id, true);
        $folio_summary = getBookingFolioSummary($booking_id);

        if ($isAjax) {
            $ajaxMsg = $_SESSION['success_message'] ?? ($_SESSION['error_message'] ?? 'Unknown error');
            $ajaxOk  = isset($_SESSION['success_message']);
            unset($_SESSION['success_message'], $_SESSION['error_message']);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => $ajaxOk, 'message' => $ajaxMsg]);
            exit;
        }
        // Redirect to prevent form resubmission
        header('Location: booking-details.php?id=' . $booking_id . '#folio');
        exit;
    } catch (Exception $e) {
        $_SESSION['error_message'] = 'Error: ' . $e->getMessage();
    }
}

// Handle invoice generation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['invoice_action'])) {
    $invoice_action = $_POST['invoice_action'];

    // Lifecycle guard — block invoice actions on tentative / terminal bookings
    $lcInvoiceAction = in_array($invoice_action, ['send_invoice', 'send_invoice_whatsapp'], true)
        ? 'send_invoice' : 'generate_invoice';
    if ($_early_booking) {
        $lcCheck = bookingAllowsAction($_early_booking, $lcInvoiceAction);
        if (!$lcCheck['allowed']) {
            $_SESSION['error_message'] = $lcCheck['reason'];
            header('Location: booking-details.php?id=' . $booking_id . '#invoices');
            exit;
        }
    }

    // A settled booking gets its receipt, never an invoice (owner rule).
    if ($lcInvoiceAction === 'send_invoice') {
        require_once 'includes/finance-account-sync.php';
        $paidRefusal = rh_invoice_paid_refusal($pdo, 'room', (int)$booking_id);
        if ($paidRefusal !== null) {
            $_SESSION['error_message'] = $paidRefusal;
            header('Location: booking-details.php?id=' . $booking_id . '#invoices');
            exit;
        }
    }

    try {
        switch ($invoice_action) {
            case 'guest_extras_invoice':
            case 'guest_extras_email':
                // Company pays the stay only (owner 2026-11-13): the guest's extras-only document, EXT-<booking ref>.
                require_once '../config/invoice.php';
                $gxRes = rh_guest_extras_document($pdo, (int)$booking_id, $invoice_action === 'guest_extras_email', (int)($user['id'] ?? 0));
                if (empty($gxRes['success'])) {
                    $_SESSION['error_message'] = $gxRes['message'];
                    break;
                }
                if ($invoice_action === 'guest_extras_invoice' && is_file((string)$gxRes['filepath'])) {
                    header('Content-Type: application/pdf');
                    header('Content-Disposition: inline; filename="' . basename((string)$gxRes['filepath']) . '"');
                    readfile((string)$gxRes['filepath']);
                    exit;
                }
                $_SESSION[!empty($gxRes['email_sent']) ? 'success_message' : 'error_message'] = $gxRes['message'];
                break;

            case 'generate_invoice':
                // Generate invoice without sending
                require_once '../config/invoice.php';
                // A settled booking gets its paid-in-full statement under the number it already holds, never a new invoice.
                if (rh_account_fully_paid($pdo, 'room', (int)$booking_id)) {
                    $stmtRes = rh_issue_paid_statement($pdo, (int)$booking_id, false);
                    if (!empty($stmtRes['success'])) {
                        $_SESSION['success_message'] = 'This booking is paid in full, so the paid-in-full statement was generated: ' . $stmtRes['invoice_number'];
                    } else {
                        $_SESSION['error_message'] = 'Failed to generate the statement: ' . $stmtRes['message'];
                    }
                    break;
                }
                // The booking keeps the invoice number it already holds (a converted quotation): never a second number.
                $genNumStmt = $pdo->prepare("SELECT final_invoice_number FROM bookings WHERE id = ?");
                $genNumStmt->execute([$booking_id]);
                $genNumber = trim((string)$genNumStmt->fetchColumn());
                $invoice_result = generateInvoicePDF($booking_id, $genNumber !== '' ? $genNumber : null);
                if ($invoice_result) {
                    // Update booking with invoice details if not exists
                    $updateStmt = $pdo->prepare("
                        UPDATE bookings
                        SET final_invoice_path = ?,
                            final_invoice_number = COALESCE(final_invoice_number, ?),
                            updated_at = NOW()
                        WHERE id = ? AND final_invoice_path IS NULL
                    ");
                    $updateStmt->execute([$invoice_result['relative_path'], $invoice_result['invoice_number'], $booking_id]);

                    $_SESSION['success_message'] = "Invoice generated successfully: {$invoice_result['invoice_number']}";
                } else {
                    $_SESSION['error_message'] = 'Failed to generate invoice.';
                }
                break;

            case 'send_invoice':
                // Generate and send invoice
                require_once '../config/invoice.php';

                // Get invoice recipients
                $cc_recipients = [];
                $invoice_recipients = getEmailSetting('invoice_recipients', '');
                $smtp_username = getEmailSetting('smtp_username', '');

                if (!empty($invoice_recipients)) {
                    $cc_recipients = array_filter(array_map('trim', explode(',', $invoice_recipients)));
                }
                if (!empty($smtp_username) && !in_array($smtp_username, $cc_recipients)) {
                    $cc_recipients[] = $smtp_username;
                }

                $result = sendPaymentInvoiceEmailWithCC($booking_id, $cc_recipients);

                if ($result['success']) {
                    logBookingAudit($booking_id, 'email_sent', null, null, 'Invoice email sent by admin (' . ($user['full_name'] ?? ($user['username'] ?? '')) . ')');
                    $_SESSION['success_message'] = "Invoice sent successfully to guest." .
                        (!empty($result['cc_recipients']) ? " CC: " . implode(', ', $result['cc_recipients']) : '');
                } else {
                    $_SESSION['error_message'] = 'Failed to send invoice: ' . $result['message'];
                }
                break;

            case 'regenerate_invoice':
                // Force regenerate invoice
                require_once '../config/invoice.php';
                // Regenerating keeps the number already issued (it never burns a new one from the sequence). A
                // settled booking gets the paid-in-full statement instead of an invoice.
                if (rh_account_fully_paid($pdo, 'room', (int)$booking_id)) {
                    $stmtRes = rh_issue_paid_statement($pdo, (int)$booking_id, false);
                    if (!empty($stmtRes['success'])) {
                        $_SESSION['success_message'] = 'This booking is paid in full, so the paid-in-full statement was regenerated: ' . $stmtRes['invoice_number'];
                    } else {
                        $_SESSION['error_message'] = 'Failed to regenerate the statement: ' . $stmtRes['message'];
                    }
                    break;
                }
                $regenNumStmt = $pdo->prepare("SELECT final_invoice_number FROM bookings WHERE id = ?");
                $regenNumStmt->execute([$booking_id]);
                $regenNumber = trim((string)$regenNumStmt->fetchColumn());
                $invoice_result = generateInvoicePDF($booking_id, $regenNumber !== '' ? $regenNumber : null);
                if ($invoice_result) {
                    // Update booking with new invoice
                    $updateStmt = $pdo->prepare("
                        UPDATE bookings
                        SET final_invoice_path = ?,
                            final_invoice_number = ?,
                            updated_at = NOW()
                        WHERE id = ?
                    ");
                    $updateStmt->execute([$invoice_result['relative_path'], $invoice_result['invoice_number'], $booking_id]);

                    $_SESSION['success_message'] = "Invoice regenerated: {$invoice_result['invoice_number']}";
                } else {
                    $_SESSION['error_message'] = 'Failed to regenerate invoice.';
                }
                break;

            case 'send_invoice_whatsapp':
                // Send invoice link to guest via WhatsApp
                require_once '../config/invoice.php';
                require_once '../includes/whatsapp-functions.php';

                if (!isWhatsAppEnabled()) {
                    $_SESSION['error_message'] = 'WhatsApp notifications are disabled. Enable them in WhatsApp Settings.';
                    break;
                }

                // Ensure the invoice exists first
                $waBookingStmt = $pdo->prepare("
                    SELECT guest_name, guest_phone, booking_reference,
                           final_invoice_path, final_invoice_number,
                           check_in_date, check_out_date, total_amount, total_with_vat, vat_amount
                    FROM bookings WHERE id = ?
                ");
                $waBookingStmt->execute([$booking_id]);
                $waBooking = $waBookingStmt->fetch(PDO::FETCH_ASSOC);

                if (!$waBooking) {
                    $_SESSION['error_message'] = 'Booking not found.';
                    break;
                }

                // Auto-generate invoice if missing
                if (empty($waBooking['final_invoice_path'])) {
                    $inv = generateInvoicePDF($booking_id, trim((string)($waBooking['final_invoice_number'] ?? '')) !== '' ? trim((string)$waBooking['final_invoice_number']) : null);
                    if ($inv) {
                        $pdo->prepare("UPDATE bookings SET final_invoice_path = ?, final_invoice_number = COALESCE(final_invoice_number, ?), updated_at = NOW() WHERE id = ? AND final_invoice_path IS NULL")
                            ->execute([$inv['relative_path'], $inv['invoice_number'], $booking_id]);
                        $waBooking['final_invoice_path']   = $inv['relative_path'];
                        $waBooking['final_invoice_number'] = $inv['invoice_number'];
                    }
                }

                $guestPhone = $waBooking['guest_phone'] ?? '';
                if (empty($guestPhone)) {
                    $_SESSION['error_message'] = 'This booking has no guest phone number on record.';
                    break;
                }

                // Private link that expires in 30 days (invoices/ itself is closed to the web).
                require_once '../includes/doc-links.php';
                $invoiceUrl = empty($waBooking['final_invoice_path']) ? '' : rh_doc_signed_url('booking_invoice', (int)$booking_id, 30);
                if ($invoiceUrl === '') {
                    $_SESSION['error_message'] = 'The invoice link could not be created, so nothing was sent.';
                    break;
                }
                $invoiceRef = $waBooking['final_invoice_number'] ?? $waBooking['booking_reference'];
                $hotelName  = getSetting('hotel_name', 'Hotel');
                $guestName  = $waBooking['guest_name'] ?? 'Guest';

                // Full amount on the invoice: room + VAT + levy + folio extras (owner 2026-10-23), not the ex-VAT base.
                $waFolio = getBookingFolioSummary((int)$booking_id);
                $waInvoiceTotal = isset($waFolio['grand_total']) ? (float)$waFolio['grand_total'] : rh_booking_full_total($waBooking);

                $waMsg = "Dear {$guestName},\n\n"
                    . "Please find your invoice ({$invoiceRef}) for your stay at {$hotelName}.\n\n"
                    . "Check-in: " . date('d M Y', strtotime($waBooking['check_in_date'])) . "\n"
                    . "Check-out: " . date('d M Y', strtotime($waBooking['check_out_date'])) . "\n"
                    . "Total: " . getSetting('currency_symbol', 'MWK') . ' ' . number_format($waInvoiceTotal, 2) . "\n\n"
                    . "View your invoice (link valid for 30 days): {$invoiceUrl}\n\n"
                    . "Thank you for staying with us!";

                $waResult = sendWhatsAppMessage($guestPhone, $waMsg);

                if ($waResult['success']) {
                    logBookingAudit($booking_id, 'email_sent', null, null, 'Invoice sent via WhatsApp to ' . $guestPhone, $waBooking['booking_reference']);
                    $_SESSION['success_message'] = "Invoice sent via WhatsApp to {$guestPhone}.";
                } else {
                    $_SESSION['error_message'] = 'WhatsApp send failed: ' . ($waResult['message'] ?? 'Unknown error');
                }
                break;
        }

        header('Location: booking-details.php?id=' . $booking_id . '#invoices');
        exit;
    } catch (Exception $e) {
        $_SESSION['error_message'] = 'Invoice error: ' . $e->getMessage();
    }
}

// Pay-later check-in arrangement (owner 2026-11-12): anyone with Edit Booking switches "Check in before payment"
// on or off with a short note (invoiced company, owner's stay). Only the check-in payment gate changes; the bill,
// the balance owed and the checkout-with-balance rule stay as they are. Every change goes to the booking history.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['checkin_arrangement_save'])) {
    $arrOn = !empty($_POST['checkin_without_payment']) ? 1 : 0;
    $arrNote = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['checkin_arrangement_note'] ?? '')));
    if (!hasPermission((int)($user['id'] ?? 0), 'edit_booking')) {
        $_SESSION['error_message'] = 'You do not have permission to do that (Edit Booking).';
    } elseif (!rh_checkin_arrangement_columns_present($pdo)) {
        $_SESSION['error_message'] = 'Check in before payment is not available yet: database update 083 has not been run.';
    } elseif ($arrOn && $arrNote === '') {
        $_SESSION['error_message'] = 'Add a short note saying why the guest may check in before paying (for example "ICTAM - invoiced monthly" or "Owner\'s stay").';
    } elseif (mb_strlen($arrNote) > 255) {
        $_SESSION['error_message'] = 'The note is too long (255 characters maximum).';
    } else {
        $arrLog = null;
        try {
            $pdo->beginTransaction();
            $arrSt = $pdo->prepare("SELECT booking_reference, status, checkin_without_payment, checkin_arrangement_note FROM bookings WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $arrSt->execute([$booking_id]);
            $arrRow = $arrSt->fetch(PDO::FETCH_ASSOC);
            if (!$arrRow) {
                $pdo->rollBack();
                $_SESSION['error_message'] = 'Booking not found.';
            } elseif (!in_array((string)$arrRow['status'], ['pending', 'tentative', 'confirmed'], true)) {
                $pdo->rollBack();
                $_SESSION['error_message'] = 'Check in before payment can only be changed before the guest checks in.';
            } else {
                $oldOn = !empty($arrRow['checkin_without_payment']) ? 1 : 0;
                $oldNote = trim((string)($arrRow['checkin_arrangement_note'] ?? ''));
                $newNote = $arrOn ? $arrNote : '';
                if ($oldOn === $arrOn && $oldNote === $newNote) {
                    $pdo->rollBack();
                    $_SESSION['success_message'] = 'Nothing changed.';
                } else {
                    $pdo->prepare("UPDATE bookings SET checkin_without_payment = ?, checkin_arrangement_note = ?, updated_at = NOW() WHERE id = ?")
                        ->execute([$arrOn, $arrOn ? $newNote : null, $booking_id]);
                    $pdo->commit();
                    $arrLog = [(string)$arrRow['booking_reference'], $oldOn, $arrOn, $oldNote, $newNote];
                    $_SESSION['success_message'] = $arrOn
                        ? 'Check in before payment is on for this booking. The balance stays owed.'
                        : 'Check in before payment is off: a payment is needed again before check-in.';
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[checkin-arrangement] save failed for booking ' . $booking_id . ': ' . $e->getMessage());
            $_SESSION['error_message'] = 'Could not save the change. Nothing was changed.';
        }
        if ($arrLog !== null) {
            [$arrRef, $oldOn, $newOn, $oldNote, $newNote] = $arrLog;
            $onOff = static function (int $v): string { return $v ? 'On' : 'Off'; };
            if ($oldOn !== $newOn) {
                $arrDesc = 'Check in before payment: ' . $onOff($oldOn) . ' → ' . $onOff($newOn) . '.'
                    . ($newOn ? ' Note: ' . $newNote : ($oldNote !== '' ? ' Previous note: ' . $oldNote : ''));
            } else {
                $arrDesc = 'Check in before payment note: "' . $oldNote . '" → "' . $newNote . '".';
            }
            logBookingEvent(
                (int)$booking_id, $arrRef,
                $newOn ? ($oldOn ? 'Pay-later arrangement note changed' : 'Pay-later arrangement switched on') : 'Pay-later arrangement switched off',
                'update', $arrDesc, $onOff($oldOn), $onOff($newOn), 'admin',
                isset($user['id']) ? (int)$user['id'] : null, $user['full_name'] ?? null,
                ['checkin_without_payment' => ['old' => $oldOn, 'new' => $newOn], 'arrangement_note' => ['old' => $oldNote, 'new' => $newNote]]
            );
        }
    }
    header('Location: booking-details.php?id=' . $booking_id);
    exit;
}

// Who pays: put the booking on a company account / take it off (owner 2026-11-13, migration 084; admin/includes/billing-panel.php).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['billing_save'])) {
    require_once __DIR__ . '/includes/billing-panel.php';
    rh_billing_panel_save($pdo, (int)$booking_id, $_POST, $user);
    header('Location: booking-details.php?id=' . $booking_id);
    exit;
}

// Lower or waive the fee a cancelled booking kept under its cancellation policy (permission waive_cancellation_fee, a
// reason is required). Under the row lock: retained lowered, balance recalculated, History 'Cancellation fee lowered'.
// The difference becomes credit owed back to the guest; staff refund it or issue a credit note on the usual screens.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['lower_cancel_fee'])) {
    $lfUid = (int)($user['id'] ?? 0);
    $lfCur = (string)getSetting('currency_symbol', 'MWK');
    $lfLog = null;
    try {
        if ($lfUid <= 0 || !hasPermission($lfUid, 'waive_cancellation_fee')) {
            throw new RuntimeException('You do not have permission to lower or waive cancellation fees.');
        }
        $lfRaw = trim((string)($_POST['new_fee'] ?? ''));
        $lfWhy = trim((string)($_POST['fee_reason'] ?? ''));
        if ($lfRaw === '' || !is_numeric($lfRaw)) {
            throw new RuntimeException('Enter the new fee (0 waives it). Nothing was changed.');
        }
        if ($lfWhy === '') {
            throw new RuntimeException('Give a reason for lowering the cancellation fee. Nothing was changed.');
        }
        if ((function_exists('mb_strlen') ? mb_strlen($lfWhy) : strlen($lfWhy)) > 300) {
            throw new RuntimeException('Keep the reason to 300 characters. Nothing was changed.');
        }
        $lfNew = round((float)$lfRaw, 2);
        $pdo->beginTransaction();
        $lfSt = $pdo->prepare('SELECT * FROM bookings WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
        $lfSt->execute([$booking_id]);
        $lfRow = $lfSt->fetch(PDO::FETCH_ASSOC);
        if (!$lfRow) {
            throw new RuntimeException('Booking not found.');
        }
        if ((string)$lfRow['status'] !== 'cancelled') {
            throw new RuntimeException('Only a cancelled booking\'s fee can be lowered here. Nothing was changed.');
        }
        if (rh_cancel_policy_snapshot($lfRow) === null) {
            throw new RuntimeException('This booking was not made under a cancellation policy. Nothing was changed.');
        }
        $lfOld = round((float)($lfRow['cancellation_retained_amount'] ?? 0), 2);
        if ($lfOld <= BALANCE_TOLERANCE) {
            throw new RuntimeException('This booking kept no cancellation fee. Nothing was changed.');
        }
        if ($lfNew < 0 || $lfNew > $lfOld + BALANCE_TOLERANCE) {
            throw new RuntimeException('The fee can only be lowered: enter an amount from 0 to ' . $lfCur . ' ' . number_format($lfOld, 2) . '. Nothing was changed.');
        }
        if (abs($lfNew - $lfOld) <= BALANCE_TOLERANCE) {
            $pdo->rollBack();
            $_SESSION['success_message'] = 'The fee is already ' . $lfCur . ' ' . number_format($lfOld, 2) . '. Nothing changed.';
        } else {
            $lfNew = max(0.0, min($lfOld, $lfNew));
            $pdo->prepare('UPDATE bookings SET cancellation_retained_amount = ?, updated_at = NOW() WHERE id = ?')->execute([$lfNew, $booking_id]);
            if (!recalculateBookingFinancials((int)$booking_id)) {
                throw new RuntimeException('Could not recalculate the booking balance. Nothing was changed.');
            }
            $lfMoney = static fn (float $v): string => $lfCur . ' ' . number_format($v, 2);
            logBookingEvent((int)$booking_id, (string)$lfRow['booking_reference'], 'Cancellation fee lowered', 'financial',
                'Cancellation fee lowered after cancellation from ' . $lfMoney($lfOld) . ' to ' . $lfMoney($lfNew) . '. Reason: ' . $lfWhy,
                $lfMoney($lfOld), $lfMoney($lfNew), 'admin', $lfUid, $user['full_name'] ?? null,
                ['fee' => $lfOld, 'new_fee' => $lfNew, 'reason' => $lfWhy]);
            $lfCr = $pdo->prepare('SELECT credit_balance FROM bookings WHERE id = ?');
            $lfCr->execute([$booking_id]);
            $lfCredit = round((float)$lfCr->fetchColumn(), 2);
            $pdo->commit();
            $lfLog = ['from' => $lfOld, 'to' => $lfNew];
            $_SESSION['success_message'] = 'Cancellation fee lowered from ' . $lfMoney($lfOld) . ' to ' . $lfMoney($lfNew) . '.'
                . ($lfCredit > BALANCE_TOLERANCE ? ' ' . $lfMoney($lfCredit) . ' is now owed back to the guest: refund it or issue a credit note.' : '');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['error_message'] = $e instanceof RuntimeException ? $e->getMessage() : 'Could not lower the fee. Nothing was changed.';
        if (!($e instanceof RuntimeException)) {
            error_log('[lower-cancel-fee] booking ' . $booking_id . ': ' . $e->getMessage());
        }
    }
    if ($lfLog !== null && function_exists('rh_log_event')) {
        rh_log_event('bookings', 'info', 'Cancellation fee lowered', ['booking_id' => $booking_id, 'from' => $lfLog['from'], 'to' => $lfLog['to'], 'by' => $user['username'] ?? null]);
    }
    header('Location: booking-details.php?id=' . $booking_id);
    exit;
}

// Handle status changes (POST-only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['booking_action'])) {
    $action = $_POST['booking_action'];

    try {
        switch ($action) {
            case 'convert':
                // Edited email wording (owner 2026-11-27): checked before anything changes; a refusal stops here.
                $convertWording = rh_email_wording_from_post('tentative_booking_converted', $_POST);
                if ($convertWording !== null && empty($convertWording['ok'])) {
                    $_SESSION['error_message'] = 'Nothing was confirmed. ' . $convertWording['error'];
                    break;
                }
                // Convert tentative booking to confirmed
                $stmt = $pdo->prepare("
                    SELECT b.*, r.name as room_name, r.slug as room_slug
                    FROM bookings b
                    LEFT JOIN rooms r ON b.room_id = r.id
                    WHERE b.id = ?
                ");
                $stmt->execute([$booking_id]);
                $booking_data = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$booking_data) {
                    $_SESSION['error_message'] = 'Booking not found.';
                } elseif ($booking_data['status'] !== 'tentative' || $booking_data['is_tentative'] != 1) {
                    $_SESSION['error_message'] = 'This is not a tentative booking.';
                } else {
                    // Convert exactly once: the status condition in the UPDATE decides the winner, so a
                    // double click / second tab can neither double-decrement stock nor send two emails.
                    $pdo->beginTransaction();
                    $update = $pdo->prepare("UPDATE bookings SET status = 'confirmed', is_tentative = 0, tentative_expires_at = NULL, converted_to_confirmed_at = NOW(), converted_from_tentative = 1, updated_at = NOW() WHERE id = ? AND status = 'tentative' AND is_tentative = 1");
                    $update->execute([$booking_id]);
                    if ($update->rowCount() !== 1) {
                        $pdo->rollBack();
                        $_SESSION['error_message'] = 'This booking was already converted or changed.';
                        break;
                    }

                    // Decrement room availability — tentative bookings don't consume rooms_available,
                    // but confirmed bookings do; apply the same decrement as pending→confirmed.
                    $pdo->prepare("UPDATE rooms SET rooms_available = rooms_available - 1 WHERE id = ? AND rooms_available > 0")
                        ->execute([$booking_data['room_id']]);
                    $pdo->prepare("INSERT INTO tentative_booking_log (booking_id, action, performed_by, action_reason) VALUES (?, 'converted', ?, ?)")
                        ->execute([$booking_id, (int)$user['id'], 'Converted to confirmed by ' . $user['full_name']]);
                    $pdo->commit();

                    $auto_assign_msg = '';
                    if (in_array($booking_data['payment_status'] ?? '', ['paid', 'completed'], true) && empty($booking_data['individual_room_id'])) {
                        $autoAssignResult = autoAssignConfirmedPaidBooking($booking_id);
                        if ($autoAssignResult['success'] && !empty($autoAssignResult['assigned_room_number'])) {
                            $auto_assign_msg = ' Room ' . htmlspecialchars($autoAssignResult['assigned_room_number']) . ' auto-assigned.';
                        } elseif (!$autoAssignResult['success']) {
                            $auto_assign_msg = ' (Room auto-assignment skipped: ' . htmlspecialchars($autoAssignResult['message']) . ')';
                        }
                    }

                    // Log to timeline
                    logTentativeConversion($booking_id, $booking_data['booking_reference'], 'admin', $user['id'], $user['full_name']);

                    // Send conversion email
                    require_once '../config/email.php';
                    $email_result = rh_email_wording_send($convertWording, static function () use ($booking_data) {
                        return sendTentativeBookingConvertedEmail($booking_data);
                    }, (int)$booking_id, (string)($booking_data['booking_reference'] ?? ''), $user);

                    $_SESSION['success_message'] = 'Tentative booking converted to confirmed!' . $auto_assign_msg .
                        ($email_result['success'] ? ' Confirmation email sent.'
                            : ($convertWording !== null ? ' Email NOT sent: ' : ' (Email failed: ') . (string)($email_result['message'] ?? '') . ($convertWording !== null ? '' : ')'));
                }
                break;

            case 'confirm':
                // Edited email wording (owner 2026-11-26): checked before anything changes; a refusal stops here.
                $confirmWording = rh_email_wording_from_post('booking_confirmed', $_POST);
                if ($confirmWording !== null && empty($confirmWording['ok'])) {
                    $_SESSION['error_message'] = 'Booking not confirmed. ' . $confirmWording['error'];
                    break;
                }
                $stmt = $pdo->prepare("UPDATE bookings SET status = 'confirmed', updated_at = NOW() WHERE id = ? AND status = 'pending'");
                $stmt->execute([$booking_id]);
                $confirm_changed = $stmt->rowCount() > 0;

                if (!$confirm_changed) {
                    $_SESSION['error_message'] = 'Only pending bookings can be confirmed.';
                    break;
                }

                // Decrement room availability and get booking details
                $room_stmt = $pdo->prepare("SELECT room_id, booking_reference, payment_status, individual_room_id FROM bookings WHERE id = ?");
                $room_stmt->execute([$booking_id]);
                $booking_room = $room_stmt->fetch(PDO::FETCH_ASSOC);
                $auto_assign_msg = '';
                if ($booking_room) {
                    $pdo->prepare("UPDATE rooms SET rooms_available = rooms_available - 1 WHERE id = ? AND rooms_available > 0")
                        ->execute([$booking_room['room_id']]);

                    // Auto-assign individual room only when this booking is confirmed and paid.
                    if (in_array($booking_room['payment_status'] ?? '', ['paid', 'completed'], true) && empty($booking_room['individual_room_id'])) {
                        $autoAssignResult = autoAssignConfirmedPaidBooking($booking_id);
                        if ($autoAssignResult['success'] && !empty($autoAssignResult['assigned_room_number'])) {
                            $auto_assign_msg = ' Room ' . htmlspecialchars($autoAssignResult['assigned_room_number']) . ' auto-assigned.';
                        } elseif (!$autoAssignResult['success']) {
                            $auto_assign_msg = ' (Room auto-assignment skipped: ' . htmlspecialchars($autoAssignResult['message']) . ')';
                        }
                    }

                    // Log to timeline
                    logBookingStatusChange($booking_id, $booking_room['booking_reference'], 'pending', 'confirmed', 'admin', $user['id'], $user['full_name']);
                }

                // Send confirmation email
                require_once '../config/email.php';
                $conf_stmt = $pdo->prepare("SELECT b.*, r.name as room_name FROM bookings b LEFT JOIN rooms r ON b.room_id = r.id WHERE b.id = ?");
                $conf_stmt->execute([$booking_id]);
                $conf_booking = $conf_stmt->fetch(PDO::FETCH_ASSOC);
                if ($conf_booking) {
                    $email_result = rh_email_wording_send($confirmWording, static function () use ($conf_booking) {
                        return sendBookingConfirmedEmail($conf_booking);
                    }, (int)$booking_id, (string)($conf_booking['booking_reference'] ?? ''), $user);
                    $_SESSION['success_message'] = 'Booking confirmed.' . ($email_result['success'] ? ' Confirmation email sent.'
                        : ($confirmWording !== null ? ' Email NOT sent: ' . (string)($email_result['message'] ?? '') : '')) . $auto_assign_msg; // escaped where shown
                }
                break;

            case 'checkin':
                $check_stmt = $pdo->prepare("SELECT b.status, b.payment_status, b.individual_room_id, b.room_id, b.booking_reference, b.check_in_date" . rh_checkin_rule_select('b') . ", ir.status as room_status FROM bookings b LEFT JOIN individual_rooms ir ON b.individual_room_id = ir.id WHERE b.id = ?");
                $check_stmt->execute([$booking_id]);
                $check_row = $check_stmt->fetch(PDO::FETCH_ASSOC);

                if (!$check_row) {
                    $_SESSION['error_message'] = 'Booking not found.';
                } else {
                    $validation = validateCheckIn($check_row);
                    // A joined-room booking with no rooms yet is given a free pair now (or the check-in is refused),
                    // before the clean-room gate looks at its rooms. Late arrivals go through Late Check-In instead.
                    $joinedPair = ($validation['allowed'] && (int)($validation['late_days'] ?? 0) === 0)
                        ? rh_checkin_ensure_joined_pair((int)$booking_id)
                        : ['ok' => true, 'message' => '', 'assigned' => ''];
                    $roomGate = $validation['allowed'] && $joinedPair['ok']
                        ? evaluateCheckInRoomReady((int)$booking_id, (int)($user['id'] ?? 0), !empty($_POST['confirm_checkin_room_not_ready']))
                        : null;
                    if ($validation['allowed'] && !$joinedPair['ok']) {
                        $_SESSION['error_message'] = $joinedPair['message'];
                    } elseif (!$validation['allowed']) {
                        $_SESSION['error_message'] = getBookingActionErrorMessage('check_in', $validation['reason']);
                    } elseif ((int)($validation['late_days'] ?? 0) > 0) {
                        // A late arrival is checked in on the bookings list, where the dialog asks what happened
                        // (owner 2026-11-12 "Dont assume, have options"). Nothing is changed here.
                        $_SESSION['error_message'] = 'This arrival is ' . (int)$validation['late_days'] . ' day(s) late. Use Late Check-In so you can say when the guest arrived.';
                    } elseif (!$roomGate['allowed']) {
                        $_SESSION['error_message'] = $roomGate['message'];
                    } else {
                        $pdo->beginTransaction();
                        $pdo->prepare("UPDATE bookings SET status = 'checked-in', updated_at = NOW() WHERE id = ?")->execute([$booking_id]);
                        $updatedRoomCount = updateBookingRoomsStatus($booking_id, 'occupied', 'Guest checked in', $user['id'] ?? null);
                        $pdo->commit();

                        // Timeline event (outside transaction — non-fatal if it fails)
                        logBookingCheckIn($booking_id, $check_row['booking_reference'], 'admin', $user['id'], $user['full_name']);
                        if ($roomGate['override']) {
                            logCheckInRoomNotReadyOverride((int)$booking_id, (string)$check_row['booking_reference'], $roomGate['rooms'], $user['id'] ?? null, $user['full_name'] ?? null);
                        }
                        if (!empty($validation['via_arrangement'])) {
                            logCheckInUnderArrangement((int)$booking_id, (string)$check_row['booking_reference'], (string)$validation['arrangement_note'], $user['id'] ?? null, $user['full_name'] ?? null);
                        }

                        // Late check-in detection for audit trail
                        $ciScheduled = (new DateTime((string)$check_row['check_in_date']))->setTime(0, 0, 0);
                        $ciToday = new DateTime('today');
                        $isLateCI = $ciScheduled < $ciToday;
                        $lateCIDays = $isLateCI ? (int)$ciScheduled->diff($ciToday)->days : 0;
                        $lateAuditNote = $isLateCI ? 'Late check-in (' . $lateCIDays . ' day(s) overdue)' : null;

                        logBookingAudit(
                            $booking_id,
                            'checked-in',
                            ['status' => 'confirmed'],
                            ['status' => 'checked-in'],
                            $lateAuditNote,
                            $check_row['booking_reference']
                        );
                        rh_log_event('bookings', $isLateCI ? 'warning' : 'info',
                            $isLateCI ? 'Late guest check-in' : 'Guest checked in',
                            ['booking_id' => $booking_id, 'ref' => $check_row['booking_reference'], 'by' => $user['full_name'] ?? $user['username']]
                        );

                        $successMsg = 'Guest checked in successfully.';
                        if ($updatedRoomCount > 0) $successMsg .= ' Room marked as occupied.';
                        if ($isLateCI) $successMsg .= ' Note: late check-in (' . $lateCIDays . ' day(s) overdue).';
                        // "Email the guest a check-in confirmation" box (owner 2026-11-12). No field (old cached page)
                        // = today's behaviour on this page: no email. Never blocks the check-in.
                        if (array_key_exists('email_guest', $_POST)) {
                            require_once __DIR__ . '/../config/email.php';
                            $ciEmailWanted = rh_checkin_email_choice($_POST, false);
                            $ciEmailSent = rh_checkin_guest_email($pdo, (int)$booking_id, $ciEmailWanted, isset($user['id']) ? (int)$user['id'] : null, $user['full_name'] ?? null);
                            $successMsg .= $ciEmailWanted ? ($ciEmailSent ? ' Check-in email sent.' : ' The check-in email could not be sent.') : ' No email sent (you chose not to).';
                        }
                        $_SESSION['success_message'] = $successMsg;
                    }
                }
                break;

            case 'checkout':
                $checkout_stmt = $pdo->prepare("SELECT b.room_id, b.individual_room_id, b.booking_reference, b.check_out_date, b.status, ir.status as room_status FROM bookings b LEFT JOIN individual_rooms ir ON b.individual_room_id = ir.id WHERE b.id = ?");
                $checkout_stmt->execute([$booking_id]);
                $checkout_row = $checkout_stmt->fetch(PDO::FETCH_ASSOC);

                if (!$checkout_row) {
                    $_SESSION['error_message'] = 'Booking not found.';
                } else {
                    $validation = validateCheckOut($checkout_row);
                    if (!$validation['allowed']) {
                        $_SESSION['error_message'] = getBookingActionErrorMessage('check_out', $validation['reason']);
                    } else {
                        // Balance gate (server-side): lock the booking, recalculate, then
                        // block unless settled or a 'checkout_with_balance' user confirmed.
                        $pdo->beginTransaction();
                        $balGate = null;
                        try {
                            $pdo->prepare("SELECT id FROM bookings WHERE id = ? FOR UPDATE")->execute([$booking_id]);
                            $balGate = evaluateCheckoutBalance($pdo, (int)$booking_id, (int)($user['id'] ?? 0), !empty($_POST['confirm_checkout_with_balance']));
                            if ($balGate['allowed']) {
                                $stmt = $pdo->prepare("UPDATE bookings SET status = 'checked-out', checkout_completed_at = NOW(), updated_at = NOW() WHERE id = ?");
                                $stmt->execute([$booking_id]);

                                // Restore room availability
                                $pdo->prepare("UPDATE rooms SET rooms_available = rooms_available + 1 WHERE id = ? AND rooms_available < total_rooms")
                                    ->execute([$checkout_row['room_id']]);
                                // The stay is over: stop holding its rooms (booking_rooms.released_at).
                                rh_release_booking_room_holds($pdo, (int)$booking_id);
                                $pdo->commit();
                            } else {
                                $pdo->rollBack();
                            }
                        } catch (\Throwable $coErr) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            throw new RuntimeException('Checkout failed - nothing was changed. ' . $coErr->getMessage());
                        }
                    }
                    if (isset($balGate) && !$balGate['allowed']) {
                        $_SESSION['error_message'] = $balGate['message'];
                    } elseif (isset($balGate)) {
                        if ($balGate['override']) {
                            logCheckoutBalanceOverride((int)$booking_id, (string)$checkout_row['booking_reference'], (float)$balGate['balance'], (int)($user['id'] ?? 0), $user['full_name'] ?? null);
                        }

                        logBookingCheckOut($booking_id, $checkout_row['booking_reference'], 'admin', $user['id'], $user['full_name']);

                        $updatedRoomCount = updateBookingRoomsStatus($booking_id, 'cleaning', 'Guest checked out', $user['id'] ?? null);

                        // Generate and send final invoice
                        require_once '../config/invoice.php';
                        // Pay-later booking: emailed to the guest only when "Email the final invoice to the guest" was ticked.
                        $invoice_result = generateAndSendFinalInvoice($booking_id, $user['id'], !empty($_POST['email_final_invoice']) ? true : null);

                        // "Guest has left": a room cleaned before checkout is not sent to cleaning again - say so.
                        $coCleaningRooms = 0;
                        $coMaintRooms = 0;
                        $coRoomIds = $updatedRoomCount > 0 ? getBookingRoomIds((int)$booking_id, true) : [];
                        if ($coRoomIds) {
                            $coSt = $pdo->prepare("SELECT SUM(status = 'cleaning'), SUM(status = 'maintenance') FROM individual_rooms WHERE id IN (" . implode(',', array_fill(0, count($coRoomIds), '?')) . ")");
                            $coSt->execute(array_values($coRoomIds));
                            $coCounts = $coSt->fetch(PDO::FETCH_NUM) ?: [0, 0];
                            $coCleaningRooms = (int)$coCounts[0];
                            $coMaintRooms = (int)$coCounts[1];
                        }
                        $checkout_message = 'Guest checked out successfully. Room availability restored.' .
                            ($updatedRoomCount > 0
                                ? ($coCleaningRooms > 0 ? ' Room assignment marked for cleaning.' : ($coMaintRooms > 0 ? ' Room is in maintenance; its clean waits until the maintenance is finished.' : ' Room was already cleaned after the guest left.'))
                                : '');

                        if ($invoice_result['success']) {
                            if (!$invoice_result['idempotent']) {
                                $checkout_message .= ' Final invoice generated.';
                            }
                            if (!empty($invoice_result['staff_note'])) {
                                $checkout_message .= ' ' . (string)$invoice_result['staff_note']; // company account: sent to the company (or why not)
                            } elseif (!empty($invoice_result['email_skipped'])) {
                                $checkout_message .= ' The final invoice was not emailed to the guest (pay-later booking, box not ticked).';
                            } elseif (!$invoice_result['email_sent']) {
                                $checkout_message .= ' Note: Final invoice email could not be sent.';
                            }
                        } else {
                            $checkout_message .= ' Warning: Failed to generate final invoice.';
                        }

                        $_SESSION['success_message'] = $checkout_message;
                    }
                }
                break;

            case 'noshow':
                // One transaction (orders, status, rooms, holds, refund) in rh_mark_booking_no_show();
                // the guest email stays here, after the commit.
                require_once __DIR__ . '/../includes/booking-functions.php';
                // Staff must say why (owner 2026-11-24): the note goes to the audit, the timeline and the System Logs.
                $noshowCheck = rh_noshow_note_check($_POST['noshow_note'] ?? '');
                if (!$noshowCheck['ok']) {
                    $_SESSION['error_message'] = $noshowCheck['error'];
                    break;
                }
                $ns = rh_mark_booking_no_show($pdo, (int)$booking_id, (int)($user['id'] ?? 0), (string)($user['full_name'] ?? ''), $noshowCheck['reason']);
                if (!$ns['success']) {
                    $_SESSION['error_message'] = $ns['error'];
                } else {
                    $noshow_row = $ns['booking'];
                    $refund_result = $ns['refund'];

                    $email_result = ['success' => false, 'message' => 'No guest email on record'];
                    if (!empty($noshow_row['guest_email'])) {
                        require_once __DIR__ . '/../config/email.php';
                        $email_result = sendNoShowEmail(
                            $noshow_row,
                            (float)($refund_result['refund_amount'] ?? 0.0),
                            (string)($refund_result['refund_ref'] ?? '')
                        );
                    }

                    $msg = 'Booking marked as no-show.';
                    if (!empty($ns['closed_orders'])) {
                        $msg .= ' Closed order(s) ' . implode(', ', $ns['closed_orders']) . '.';
                    }
                    if ($refund_result['created']) {
                        $msg .= ' Pending refund ' . $refund_result['refund_ref']
                            . ' (' . getSetting('currency_symbol', 'MWK') . ' ' . number_format((float) $refund_result['refund_amount'], 2) . ') queued - review in Payments.';
                    }
                    if (!empty($refund_result['error'])) {
                        $msg .= ' WARNING: the automatic refund could not be created (' . $refund_result['error'] . ') - raise it manually in Payments.';
                    }
                    $msg .= $email_result['success'] ? ' No-show email sent to guest.' : ' (No-show email could not be sent.)';
                    $_SESSION['success_message'] = $msg;
                }
                break;

            case 'cancel':
                $booking_stmt = $pdo->prepare("
                    SELECT b.*, r.name as room_name, ir.status as individual_room_status
                    FROM bookings b
                    LEFT JOIN rooms r ON b.room_id = r.id
                    LEFT JOIN individual_rooms ir ON b.individual_room_id = ir.id
                    WHERE b.id = ?
                ");
                $booking_stmt->execute([$booking_id]);
                $booking_to_cancel = $booking_stmt->fetch(PDO::FETCH_ASSOC);

                if (!$booking_to_cancel) {
                    $_SESSION['error_message'] = 'Booking not found.';
                } else {
                    $validation = validateBookingCancellation($booking_to_cancel);
                    if (!$validation['allowed']) {
                        $_SESSION['error_message'] = getBookingActionErrorMessage('cancel', $validation['reason']);
                    } else {
                        $previous_status = $booking_to_cancel['status'];
                        // Staff must say why (owner 2026-11-24); checked before anything changes.
                        require_once __DIR__ . '/../includes/cancel-reason.php';
                        $reasonCheck = rh_cancel_reason_check($_POST['cancellation_reason'] ?? '');
                        if (!$reasonCheck['ok']) {
                            throw new RuntimeException($reasonCheck['error']);
                        }
                        $cancellation_reason = $reasonCheck['reason'];
                        $cancelReasonLine = rh_cancel_reason_history_line($cancellation_reason);
                        // Edited email wording (owner 2026-11-26): checked before anything changes, only when the
                        // guest will be emailed; a refusal cancels nothing (never the default wording instead).
                        require_once __DIR__ . '/../includes/email-send-log.php';
                        $cancelWording = null;
                        if (rh_cancel_email_choice($_POST, rh_cancel_email_default_ticked('details', (string)$previous_status))) {
                            $cancelWording = rh_email_wording_from_post('booking_cancelled', $_POST);
                            if ($cancelWording !== null && empty($cancelWording['ok'])) {
                                throw new RuntimeException('Nothing was cancelled. ' . $cancelWording['error']);
                            }
                        }

                        // Group booking (owner 2026-10-20): the page offers "whole group" and "only this room"
                        // as separate buttons. scope=group cancels every live room of the group in ONE
                        // transaction (all go or none); anything else is today's single-room cancel.
                        $cancelGroupIds = ($_POST['scope'] ?? '') === 'group' ? rh_booking_group_ids($pdo, (int)$booking_id) : [];
                        if (count($cancelGroupIds) > 1) {
                            // Cancellation policy: the fee shown on the form (none posted for bookings without a policy).
                            $grpRes = rh_cancel_booking_group($pdo, $cancelGroupIds, (int)($user['id'] ?? 0), (string)$cancellation_reason, 'completed', rh_cancel_fee_choice_from_post($_POST, true));
                            if (!$grpRes['success']) {
                                throw new RuntimeException('Cancellation failed - nothing was changed. ' . $grpRes['error']);
                            }
                            require_once '../config/email.php';
                            $emailsSent = 0;
                            $emailsFailed = 0;
                            // Owner 2026-11-12: "Email the guest" unticked = cancel quietly (no email or WhatsApp to the guest;
                            // the hotel's own WhatsApp alert still goes).
                            $cancelEmailGuest = rh_cancel_email_choice($_POST, rh_cancel_email_default_ticked('details', (string)$previous_status));
                            foreach ($grpRes['cancelled'] as $gc) {
                                logBookingStatusChange($gc['id'], $gc['reference'], $gc['previous_status'], 'cancelled', 'admin', $user['id'], $user['full_name'], $cancellation_reason);
                                logBookingAudit((int)$gc['id'], 'cancelled', ['status' => $gc['previous_status']], ['status' => 'cancelled'], 'Cancelled with its group (' . count($cancelGroupIds) . " rooms)\n" . $cancelReasonLine, (string)$gc['reference']);
                                if (function_exists('rh_log_event')) {
                                    rh_log_event('bookings', 'info', 'Booking status changed (group cancel)', ['booking_id' => $gc['id'], 'ref' => $gc['reference'], 'from' => $gc['previous_status'], 'to' => 'cancelled', 'group' => $cancelGroupIds, 'reason' => $cancellation_reason, 'by' => $user['username'] ?? null]);
                                }
                                $gcStmt = $pdo->prepare("SELECT b.*, r.name AS room_name FROM bookings b LEFT JOIN rooms r ON b.room_id = r.id WHERE b.id = ?");
                                $gcStmt->execute([$gc['id']]);
                                $gcRow = $gcStmt->fetch(PDO::FETCH_ASSOC);
                                $gcMail = ['success' => false, 'message' => 'Booking not found'];
                                if ($gcRow && !$cancelEmailGuest) {
                                    $gcMail = ['success' => false, 'message' => rh_cancel_email_skipped_reason()];
                                    rh_email_send_log_not_sent('booking_cancelled', (string)$gcRow['guest_email'], (string)$gcRow['guest_name'],
                                        rh_email_ctx_account('room', $gcRow['id'], $gcRow['booking_reference']), 'Staff chose not to email the guest');
                                    sendBookingCancelledHotelAlert($gcRow);
                                } elseif ($gcRow) {
                                    $gcMail = rh_email_wording_send($cancelWording, static function () use ($gcRow) {
                                        return sendBookingCancelledEmail($gcRow, rh_cancel_guest_email_reason()); // the reason stays internal (owner 2026-11-25)
                                    }, (int)$gc['id'], (string)$gc['reference'], $user);
                                    if (!empty($gcMail['success'])) {
                                        $emailsSent++;
                                    } else {
                                        $emailsFailed++;
                                    }
                                }
                                // cancellation_log, one row per cancelled booking (as All Bookings does).
                                logCancellationToDatabase((int)$gc['id'], (string)$gc['reference'], 'room', (string)($gcRow['guest_email'] ?? ''), $user['id'],
                                    (string)$cancellation_reason, !empty($gcMail['success']), (string)($gcMail['message'] ?? ''));
                            }
                            $_SESSION['success_message'] = $grpRes['message']
                                . (!$cancelEmailGuest ? ' No email sent (you chose not to).' : '')
                                . ($emailsSent > 0 ? ' Cancellation email sent for ' . $emailsSent . ' booking(s).' : '')
                                . ($emailsFailed > 0 ? ' (Email failed for ' . $emailsFailed . ' booking(s).)' : '');
                        } else {
                            // One transaction: status + room/stock release + bill treatment +
                            // refund, booking row locked. Any failure rolls everything back.
                            $cancelRes = cancelRoomBookingSettled($pdo, (int)$booking_id, (int)($user['id'] ?? 0), (string)$cancellation_reason, 'completed', rh_cancel_fee_choice_from_post($_POST, false));
                            if (!$cancelRes['success']) {
                                throw new RuntimeException('Cancellation failed - nothing was changed. ' . $cancelRes['error']);
                            }

                            logBookingStatusChange($booking_id, $booking_to_cancel['booking_reference'], $previous_status, 'cancelled', 'admin', $user['id'], $user['full_name'], $cancellation_reason);
                            logBookingAudit((int)$booking_id, 'cancelled', ['status' => $previous_status], ['status' => 'cancelled'], $cancelReasonLine, (string)$booking_to_cancel['booking_reference']);
                            if (function_exists('rh_log_event')) {
                                rh_log_event('bookings', 'info', 'Booking status changed', ['booking_id' => $booking_id, 'from' => $previous_status, 'to' => 'cancelled', 'mode' => $cancelRes['mode'] ?? null, 'refund' => $cancelRes['refund_total'] ?? null, 'reason' => $cancellation_reason, 'by' => $user['username'] ?? null]);
                            }
                            $cancel_refund_msg = ' ' . $cancelRes['summary'];

                            require_once '../config/email.php';
                            // Owner 2026-11-12: "Email the guest" unticked = cancel quietly (no email or WhatsApp to the guest;
                            // the hotel's own WhatsApp alert still goes).
                            if (!rh_cancel_email_choice($_POST, rh_cancel_email_default_ticked('details', (string)$previous_status))) {
                                $email_result = ['success' => false, 'message' => rh_cancel_email_skipped_reason()];
                                rh_email_send_log_not_sent('booking_cancelled', (string)$booking_to_cancel['guest_email'], (string)$booking_to_cancel['guest_name'],
                                    rh_email_ctx_account('room', $booking_to_cancel['id'], $booking_to_cancel['booking_reference']), 'Staff chose not to email the guest');
                                sendBookingCancelledHotelAlert($booking_to_cancel);
                                $_SESSION['success_message'] = 'Booking cancelled.' . $cancel_refund_msg . ' No email sent (you chose not to).';
                            } else {
                                $email_result = rh_email_wording_send($cancelWording, static function () use ($booking_to_cancel) {
                                    return sendBookingCancelledEmail($booking_to_cancel, rh_cancel_guest_email_reason()); // the reason stays internal (owner 2026-11-25)
                                }, (int)$booking_id, (string)$booking_to_cancel['booking_reference'], $user);

                                $_SESSION['success_message'] = 'Booking cancelled.' . $cancel_refund_msg .
                                    ($email_result['success'] ? ' Cancellation email sent.' : ' (Email failed)');
                            }
                            // cancellation_log (as All Bookings does): whether the guest was emailed and why not.
                            logCancellationToDatabase((int)$booking_id, (string)$booking_to_cancel['booking_reference'], 'room', (string)($booking_to_cancel['guest_email'] ?? ''),
                                $user['id'], (string)$cancellation_reason, !empty($email_result['success']), (string)($email_result['message'] ?? ''));
                        }
                    }
                }
                break;
        }
    } catch (\Throwable $e) {
        // RuntimeException carries a deliberate, staff-safe message (e.g. a failed
        // cancellation that was rolled back); anything else stays generic.
        $_SESSION['error_message'] = ($e instanceof RuntimeException && $e->getMessage() !== '')
            ? $e->getMessage()
            : 'Action failed. Please try again.';
        error_log("Booking action error: " . $e->getMessage());
    }

    header('Location: booking-details.php?id=' . $booking_id);
    exit;
}

// Fetch booking details
try {
    $stmt = $pdo->prepare("
        SELECT b.*,
               COALESCE(r.name, 'Unknown room type') as room_name,
               COALESCE(r.price_per_night, (b.total_amount / NULLIF(b.number_of_nights, 0)), 0) as price_per_night,
               COALESCE(p.payment_status, b.payment_status) as actual_payment_status,
               p.payment_reference,
               p.payment_date as last_payment_date,
               p.payment_amount,
               p.vat_rate,
               p.vat_amount,
               p.total_amount as payment_total_with_vat,
               ir.room_number as individual_room_number,
               ir.room_name as individual_room_name,
               ir.floor as individual_room_floor,
               ir.status as individual_room_status,
               rt.name as room_type_name
        FROM bookings b
        LEFT JOIN rooms r ON b.room_id = r.id
        LEFT JOIN payments p ON b.id = p.booking_id AND p.booking_type = 'room' AND p.status = 'completed'
        LEFT JOIN individual_rooms ir ON b.individual_room_id = ir.id
        LEFT JOIN rooms rt ON ir.room_type_id = rt.id
        WHERE b.id = ?
    ");
    $stmt->execute([$booking_id]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$booking) {
        $_SESSION['error_message'] = 'Booking not found.';
        header('Location: bookings.php');
        exit;
    }

    // ── Guest history (one rule with the Create Booking lookup: includes/guest-history.php) ──
    // Money: shown to whoever can open this page, the same people who see this booking's Paid figure (page
    // permission 'bookings'); checked explicitly so it stays tied to that rule.
    require_once __DIR__ . '/../includes/guest-history.php';
    $guest_history = rh_guest_history(
        $pdo,
        (string)($booking['guest_email'] ?? ''),
        (int)$booking_id,
        hasPermission((int)($user['id'] ?? 0), 'bookings'),
        6
    );

    // Derive room status from booking status if no individual room assigned
    if (empty($booking['individual_room_status'])) {
        $booking_status = $booking['status'];
        $status_mapping = [
            'pending' => 'available',
            'confirmed' => 'available',
            'checked-in' => 'occupied',
            'checked-out' => 'cleaning',
            'cancelled' => 'available',
            'no-show' => 'available'
        ];
        $booking['derived_room_status'] = $status_mapping[$booking_status] ?? 'available';
    } else {
        $booking['derived_room_status'] = $booking['individual_room_status'];
    }

    // ── Group booking siblings ───────────────────────────────────────
    $group_bookings = [];
    $primary_id_for_group = !empty($booking['primary_booking_id'])
        ? (int)$booking['primary_booking_id']
        : (int)$booking['id'];
    $sib_stmt = $pdo->prepare("
        SELECT b.id, b.booking_reference, b.status, b.number_of_guests, b.room_guest_name,
               b.total_with_vat, b.total_amount, b.vat_amount, b.primary_booking_id,
               b.number_of_nights, b.tourism_levy_amount, b.tourism_levy_percent, b.vat_rate, b.child_supplement_total, b.child_guests,
               b.child_price_multiplier, b.child_charge_mode, b.child_charge_amount, b.free_children, b.package_total,
               b.rate_plan_label, b.rate_plan_discount,
               COALESCE(r.name, 'Unknown') AS room_name
        FROM bookings b
        LEFT JOIN rooms r ON b.room_id = r.id
        WHERE (b.id = :pid OR b.primary_booking_id = :pid2)
          AND b.id != :current
          AND b.deleted_at IS NULL
        ORDER BY b.id ASC
    ");
    $sib_stmt->execute([':pid' => $primary_id_for_group, ':pid2' => $primary_id_for_group, ':current' => $booking_id]);
    $group_bookings = $sib_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Add Charge "This room / Whole group" (owner 2026-11-14): only rooms of a group (2+ rooms) see the choice.
    $bd_gc = ['n' => 1, 'lead' => null, 'can' => 0];
    if ($group_bookings) {
        require_once __DIR__ . '/includes/group-charge.php';
        $bd_gc_rooms = rh_group_charge_rooms($pdo, (int)$booking_id);
        $bd_gc['n'] = count($bd_gc_rooms['rooms']);
        foreach ($bd_gc_rooms['rooms'] as $bd_gc_r) {
            if ($bd_gc_r['id'] === (int)$bd_gc_rooms['lead']) {
                $bd_gc['lead'] = $bd_gc_r;
            }
            $bd_gc['can'] += $bd_gc_r['can'] ? 1 : 0;
        }
    }

    // Fetch booking notes
    $notes_stmt = $pdo->prepare("
        SELECT n.*, u.full_name as created_by_name
        FROM booking_notes n
        LEFT JOIN admin_users u ON n.created_by = u.id
        WHERE n.booking_id = ?
        ORDER BY n.created_at DESC
    ");
    $notes_stmt->execute([$booking_id]);
    $notes = $notes_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Activity timeline: the same step-by-step history as the History panel (includes/booking-history.php), newest first.
    require_once __DIR__ . '/../includes/booking-history.php';
    $timeline = array_reverse(rh_booking_history($pdo, (int)$booking_id, ['light' => true]));

    // Check-in block (owner 2026-11-27): every check-in, cancelled check-in and check-out, who and when (read only).
    require_once __DIR__ . '/includes/booking-status-info.php';
    $bd_checkin_log = rh_checkin_log_load($pdo, $booking);

    // Fetch existing invoices for this booking
    $invoices_stmt = $pdo->prepare("
        SELECT id, invoice_number, invoice_path, invoice_generated, created_at
        FROM payments
        WHERE booking_type = 'room' AND booking_id = ? AND invoice_generated = 1
        ORDER BY created_at DESC
    ");
    $invoices_stmt->execute([$booking_id]);
    $existing_invoices = $invoices_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fallback: also surface invoice stored directly on the booking (generated without a payment)
    if (empty($existing_invoices) && !empty($booking['final_invoice_path'])) {
        $existing_invoices[] = [
            'id'               => null,
            'invoice_number'   => $booking['final_invoice_number'] ?? 'INV',
            'invoice_path'     => $booking['final_invoice_path'],
            'invoice_generated' => 1,
            'created_at'       => $booking['updated_at'] ?? date('Y-m-d H:i:s'),
        ];
    }

    // Invoices made from a quotation (Quotations > Convert to invoice): tag the listed invoice with its quotation, and
    // list a converted invoice that is not shown yet (e.g. its number was already on the booking without a file).
    $bd_quote_invoices = [];
    if (rh_qc_columns_present($pdo)) {
        $bdQiSt = $pdo->prepare("SELECT id, quote_reference, converted_invoice_number, converted_invoice_path, converted_at FROM quotations
            WHERE booking_type = 'room' AND booking_id = ? AND converted_at IS NOT NULL ORDER BY converted_at ASC");
        $bdQiSt->execute([$booking_id]);
        $bdCanOpenQuoteInv = hasPermission((int)($user['id'] ?? 0), 'create_booking') && hasPermission((int)($user['id'] ?? 0), 'invoices');
        foreach ($bdQiSt->fetchAll(PDO::FETCH_ASSOC) as $bdQi) {
            $bdNum = trim((string)$bdQi['converted_invoice_number']);
            if ($bdNum === '') {
                continue;
            }
            $bd_quote_invoices[$bdNum] = (string)$bdQi['quote_reference'];
            $bdListed = false;
            foreach ($existing_invoices as $bdInv) {
                if (trim((string)($bdInv['invoice_number'] ?? '')) === $bdNum) {
                    $bdListed = true;
                    break;
                }
            }
            if (!$bdListed) {
                $existing_invoices[] = [
                    'id'                => null,
                    'invoice_number'    => $bdNum,
                    'invoice_path'      => null,
                    'invoice_generated' => 1,
                    'created_at'        => (string)$bdQi['converted_at'],
                    'quote_download'    => $bdCanOpenQuoteInv ? 'quotations.php?invoice=' . (int)$bdQi['id'] : '',
                ];
            }
        }
    }

    // Fetch booked packages for this booking
    $booking_packages = [];
    try {
        $bp_stmt = $pdo->prepare("SELECT * FROM booking_packages WHERE booking_id = ? ORDER BY id ASC");
        $bp_stmt->execute([$booking_id]);
        $booking_packages = $bp_stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("booking_packages fetch error: " . $e->getMessage());
    }
} catch (PDOException $e) {
    $_SESSION['error_message'] = 'Unable to load booking details.';
    header('Location: bookings.php');
    exit;
}

// Build permission map used throughout the template
$bPerms = getBookingPermissions($booking);
// Guest-bill charges and confirming need Edit Booking (owner 2026-10-19); the server enforces it above.
$bdCanEditBooking = hasPermission((int)($user['id'] ?? 0), 'edit_booking');
if (!$bdCanEditBooking) {
    foreach (['can_add_charge', 'can_void_charge'] as $_bdFlag) {
        if (!empty($bPerms[$_bdFlag])) {
            $bPerms[$_bdFlag] = false;
            $bPerms[$_bdFlag . '_reason'] = 'Needs the Edit Booking permission.';
        }
    }
}

// Handle note submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_note'])) {
    $note_text = trim($_POST['note_text'] ?? '');

    if ($note_text) {
        try {
            $insert_stmt = $pdo->prepare("INSERT INTO booking_notes (booking_id, note_text, created_by) VALUES (?, ?, ?)");
            $insert_stmt->execute([$booking_id, $note_text, $user['id']]);

            logBookingNote($booking_id, $booking['booking_reference'], $note_text, $user['id'], $user['full_name']);

            $_SESSION['success_message'] = 'Note added successfully.';
            header('Location: booking-details.php?id=' . $booking_id);
            exit;
        } catch (PDOException $e) {
            $error_message = 'Failed to add note.';
        }
    }
}

// G3 (owner 2026-11-18): "Who's staying" on any room of this group from the group table (includes/group-row-actions.php).
// edit_booking is checked above and again in the helper; the room must be in this group and not deleted. JSON only.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'group_room_guest_save') {
    require_once __DIR__ . '/../includes/group-row-actions.php';
    header('Content-Type: application/json; charset=utf-8');
    $rgRes = rh_group_room_guest_save($pdo, (int)$booking_id, (int)($_POST['target_id'] ?? 0), $_POST['room_guest_name'] ?? '', [
        'user_id' => (int)($user['id'] ?? 0), 'user_name' => (string)($user['full_name'] ?? ($user['username'] ?? '')),
    ]);
    if (!$rgRes['success']) {
        http_response_code((int)$rgRes['status']);
    }
    echo json_encode(['success' => $rgRes['success'], 'message' => $rgRes['message'], 'value' => $rgRes['value'], 'display' => $rgRes['display'],
        'changed' => $rgRes['changed']], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Group table actions (group bookings plan R3 "Make primary room", R6 "Remove from group"; rule A6): review
// (group_op_preview, read only) then confirm (group_op_apply, re-checked under the row locks against the reviewed state).
// edit_booking is checked above. Money moves only on Remove with an amount (D-R6, needs refund_payment too). JSON only.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string)($_POST['action'] ?? ''), ['group_op_preview', 'group_op_apply'], true)) {
    require_once __DIR__ . '/../includes/booking-group-ops.php';
    header('Content-Type: application/json; charset=utf-8');
    $goApply = (string)$_POST['action'] === 'group_op_apply';
    $goOp = (string)($_POST['op'] ?? '');
    $goTarget = (int)($_POST['target_id'] ?? 0);
    $goRoot = rh_group_ops_root($pdo, (int)$booking_id);
    if (!in_array($goOp, ['make_primary', 'remove'], true) || $goTarget <= 0 || $goRoot <= 0 || rh_group_ops_root($pdo, $goTarget) !== $goRoot) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'That room is not in this group. Reload the page.']);
        exit;
    }
    if ($goApply && trim((string)($_POST['state'] ?? '')) === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Review the change first.']);
        exit;
    }
    $goOpts = ['user_id' => (int)($user['id'] ?? 0), 'user_name' => (string)($user['full_name'] ?? ($user['username'] ?? '')),
        'dry_run' => !$goApply, 'expect_state' => $goApply ? (string)$_POST['state'] : ''];
    // Ship Q1 (owner 2026-11-18): keep / drop the group's "check in now, pay later" for a room that inherits it. Only
    // the two known values pass; rh_group_remove refuses a missing one when the room needs the choice.
    if ($goOp === 'remove' && in_array((string)($_POST['pay_later'] ?? ''), ['keep', 'drop'], true)) {
        $goOpts['pay_later'] = (string)$_POST['pay_later'];
    }
    // D-R6 (accounting lead): optional "move part of the group payment to this room" on Remove. The amount is reviewed
    // first (rh_group_lump_quote) and moved inside the removal's own transaction (after_detach -> rh_group_lump_apply),
    // so the room leaves with the money or nothing changes at all. Moving money also needs refund_payment.
    $goMove = null;
    $goMoveAmt = 0.0;
    $goCanMove = hasPermission((int)($user['id'] ?? 0), 'refund_payment');
    if ($goOp === 'remove') {
        require_once __DIR__ . '/../includes/group-credit-move.php';
        $goMoveRaw = trim(str_replace([',', ' '], '', (string)($_POST['move_amount'] ?? '')));
        if ($goMoveRaw !== '' && (!is_numeric($goMoveRaw) || (float)$goMoveRaw < 0)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Enter the amount to move as a number, 0 or more.']);
            exit;
        }
        $goMoveAmt = $goMoveRaw === '' ? 0.0 : round((float)$goMoveRaw, 2);
        if ($goMoveAmt > BALANCE_TOLERANCE && !$goCanMove) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Moving group money needs the "Issue & settle refunds" permission. Set the amount to 0 to remove the room only.']);
            exit;
        }
        if (!$goApply) {
            $goMove = rh_group_lump_quote($pdo, $goTarget, $goRoot, $goMoveAmt);
            if (!$goMove['ok']) {
                echo json_encode(['success' => false, 'message' => (string)$goMove['error']]);
                exit;
            }
        } elseif ($goMoveAmt > BALANCE_TOLERANCE) {
            $goMoveState = trim((string)($_POST['move_state'] ?? ''));
            $goOpts['after_detach'] = static function (PDO $pdo, array $r) use ($goTarget, $goMoveAmt, $goMoveState, $goOpts, &$goMove): void {
                $goMove = rh_group_lump_apply($pdo, $goTarget, (int)$r['new_root'], $goMoveAmt, $goMoveState, $goOpts);
            };
        }
    }
    try {
        $goRes = $goOp === 'make_primary' ? rh_group_repoint($pdo, $goRoot, $goTarget, $goOpts) : rh_group_remove($pdo, $goTarget, $goOpts);
        if ($goApply && function_exists('rh_payment_audit_flush')) {
            rh_payment_audit_flush($pdo); // payment History of a D-R6 move, written once the removal is committed
        }
    } catch (Throwable $goE) {
        error_log('group_op ' . $goOp . ' booking ' . $goTarget . ': ' . $goE->getMessage());
        http_response_code(409);
        $goErr = (class_exists('RhGroupMoneyRefused', false) && $goE instanceof RhGroupMoneyRefused)
            ? $goE->getMessage()
            : 'Nothing was changed: the change could not be saved. Reload the page and try again.';
        echo json_encode(['success' => false, 'message' => $goErr]);
        exit;
    }
    if (empty($goRes['success'])) {
        if ($goApply) {
            http_response_code(409);
        }
        echo json_encode(['success' => false, 'message' => (string)$goRes['error']]);
        exit;
    }
    $goMoney = static fn(float $v): string => (string)$currency_symbol . ' ' . number_format($v, 2);
    $goPayer = static function (string $billing, string $company, string $who): string {
        if ($billing === 'copied') {
            return $company . ' (copied onto ' . $who . ', so the payer does not change)';
        }
        return $billing === 'none' ? 'The guest (unchanged)' : $company . ' (unchanged)';
    };
    if ($goApply) {
        $goMsg = $goOp === 'make_primary'
            ? 'Primary room is now ' . $goRes['new_label'] . '. No money moved.'
            : $goRes['label'] . ' is now an individual booking. ' . (is_array($goMove) && !empty($goMove['credit_notes'])
                ? $goMoney((float)$goMove['amount']) . ' of the group payment moved to it (credit note ' . implode(', ', $goMove['credit_notes']) . ').'
                : 'No money moved.')
            . (($goRes['pay_later'] ?? '') === 'keep' ? ' It keeps check in now, pay later.' : (($goRes['pay_later'] ?? '') === 'drop' ? ' Pay later dropped: it pays on its own.' : ''));
        echo json_encode(['success' => true, 'message' => $goMsg, 'reload' => 'booking-details.php?id=' . ($goOp === 'remove' ? $goTarget : (int)$booking_id)]);
        exit;
    }
    $goLines = [];
    if ($goOp === 'make_primary') {
        $goC = $pdo->prepare('SELECT guest_name, guest_email, guest_phone FROM bookings WHERE id = ?');
        $goC->execute([$goTarget]);
        $goCt = $goC->fetch(PDO::FETCH_ASSOC) ?: [];
        $goLines = [
            ['Primary room now', $goRes['old_label']],
            ['New primary room', $goRes['new_label']],
            ['Group contact', trim((string)($goCt['guest_name'] ?? '') . ' ' . implode(' ', array_filter([(string)($goCt['guest_email'] ?? ''), (string)($goCt['guest_phone'] ?? '')])))],
            ['Group invoice number', $goRes['invoice_number'] !== '' ? $goRes['invoice_number'] . ' (kept, never changes)' : 'None issued yet'],
            ['Who pays', $goPayer($goRes['billing'], $goRes['company'], 'the new primary room')],
            ['Money', 'No money moves. Every room keeps its own payments, balance and cancellation policy.'],
        ];
        $goTitle = 'Make primary room';
        $goBtn = 'Confirm: make primary';
    } else {
        $goLines = [
            ['Room leaving', $goRes['label']],
            ['Its figures', 'Billed ' . $goMoney((float)$goRes['room']['billed']) . ', paid ' . $goMoney((float)$goRes['room']['paid']) . ', owed ' . $goMoney((float)$goRes['room']['owed']) . ' (stay on this room)'],
        ];
        if ($goRes['repointed']) {
            $goLines[] = ['Group primary room', 'This is the primary room: ' . $goRes['new_label'] . ' becomes the primary room first (contact, documents and the group invoice number move to it).'];
        }
        $goLines[] = ['Rooms left in the group', (string)(int)$goRes['remaining'] . ' not cancelled' . ($goRes['remaining'] < 2 ? ' (that room then stands on its own with its own bill)' : '')];
        $goLines[] = ['Who pays this room', $goPayer($goRes['billing'] === 'own' ? 'same' : $goRes['billing'], $goRes['company'], 'this room')];
        $goLines[] = ['Invoice', $goRes['invoice_cleared']
            ? 'The group invoice number ' . $goRes['invoice_number'] . ' stays with the group; this room gets its own number when its invoice is made.'
            : 'This room gets its own invoice for its own stay.'];
        $goLines[] = ['Cancellation policy', 'Kept as booked.'];
        if (!empty($goRes['pay_later_needed'])) {
            $goLines[] = ['Check in now, pay later', 'This room has it from its group' . ($goRes['pay_later_note'] !== '' ? ' (note: ' . $goRes['pay_later_note'] . ')' : '')
                . '. Choose below whether it keeps it.'];
        }
        $goLines[] = ['Money', 'Payments stay on the room they were recorded on.'];
        if (is_array($goMove) && $goMove['amount'] > BALANCE_TOLERANCE) {
            $goLines[] = ['Group payment moved to this room', $goMoney((float)$goMove['amount']) . ' (at most ' . $goMoney((float)$goMove['max']) . '), by a credit note from each room below. No payment row or receipt is changed.'];
            if (($goMove['payer']['mode'] ?? '') === 'company') {
                $goLines[] = ['Whose money', 'Company money of ' . $goMove['payer']['name'] . ' only: each credit note is made out to ' . $goMove['payer']['name']
                    . ', and this room gets at most what ' . $goMove['payer']['name'] . ' owes on it (' . $goMoney((float)($goMove['leaving']['company_due'] ?? 0)) . '). Guests\' own payments stay where they are.'];
            } else {
                $goLines[] = ['Whose money', 'The guests\' own payments (no room here is billed to a company).'];
            }
            foreach ($goMove['sources'] as $goS) {
                if ($goS['take'] > BALANCE_TOLERANCE) {
                    $goLines[] = [$goS['label'] . ' gives ' . $goMoney((float)$goS['take']), 'Paid ' . $goMoney((float)$goS['paid']) . ' -> ' . $goMoney((float)$goS['paid_after'])
                        . ', owed ' . $goMoney((float)$goS['owed']) . ' -> ' . $goMoney((float)$goS['owed_after'])];
                }
            }
            $goLines[] = [$goMove['leaving']['label'] . ' (leaving)', 'Paid ' . $goMoney((float)$goMove['leaving']['paid']) . ' -> ' . $goMoney((float)$goMove['leaving']['paid_after'])
                . ', owed ' . $goMoney((float)$goMove['leaving']['owed']) . ' -> ' . $goMoney((float)$goMove['leaving']['owed_after'])];
            $goLines[] = ['All these rooms together', 'Paid ' . $goMoney(round((float)$goMove['group_paid_before'] + (float)$goMove['leaving']['paid'], 2)) . ' before and after: the money only moves between them.'];
        } else {
            $goLines[] = ['Group payment moved to this room', 'None.' . (is_array($goMove) && $goMove['note'] !== '' ? ' ' . $goMove['note'] : '')];
        }
        $goTitle = 'Remove from group';
        $goBtn = 'Confirm: remove from group';
    }
    $goMoveOut = is_array($goMove) ? ['can' => $goCanMove && $goMove['max'] > BALANCE_TOLERANCE, 'max' => (float)$goMove['max'],
        'amount' => (float)$goMove['amount'], 'state' => (string)$goMove['state']] : null;
    echo json_encode(['success' => true, 'state' => $goRes['state'], 'title' => $goTitle, 'button' => $goBtn, 'lines' => $goLines, 'move' => $goMoveOut,
        'pay_later' => !empty($goRes['pay_later_needed'])], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// A5 "Use this credit for the rooms that owe" (group bookings plan A5, accounting lead 2026-11-18): review
// (group_credit_preview, read only) then confirm (group_credit_apply: re-read under the row locks, refused when any
// figure changed). One credit note on the room with the credit, used on each room that owes. refund_payment is checked
// above. JSON only.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string)($_POST['action'] ?? ''), ['group_credit_preview', 'group_credit_apply'], true)) {
    require_once __DIR__ . '/../includes/group-credit-move.php';
    header('Content-Type: application/json; charset=utf-8');
    $gcApply = (string)$_POST['action'] === 'group_credit_apply';
    $gcSource = (int)($_POST['source_id'] ?? 0);
    $gcRoot = rh_group_ops_root($pdo, (int)$booking_id);
    if ($gcSource <= 0 || $gcRoot <= 0 || rh_group_ops_root($pdo, $gcSource) !== $gcRoot) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'That room is not in this group. Reload the page.']);
        exit;
    }
    if ($gcApply && trim((string)($_POST['state'] ?? '')) === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Review the move first.']);
        exit;
    }
    $gcOpts = ['user_id' => (int)($user['id'] ?? 0), 'user_name' => (string)($user['full_name'] ?? ($user['username'] ?? '')),
        'dry_run' => !$gcApply, 'expect_state' => $gcApply ? trim((string)$_POST['state']) : ''];
    try {
        $gcRes = rh_group_credit_move($pdo, $gcSource, $gcOpts);
    } catch (Throwable $gcE) {
        error_log('group_credit_move booking ' . $gcSource . ': ' . $gcE->getMessage());
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => ($gcE instanceof RhGroupMoneyRefused) ? $gcE->getMessage() : 'Nothing was changed: the move could not be saved. Reload the page and try again.']);
        exit;
    }
    if (empty($gcRes['success'])) {
        if ($gcApply) {
            http_response_code(409);
        }
        echo json_encode(['success' => false, 'message' => (string)$gcRes['error']]);
        exit;
    }
    $gcM = static fn(float $v): string => (string)$currency_symbol . ' ' . number_format($v, 2);
    if ($gcApply) {
        echo json_encode(['success' => true, 'message' => $gcM((float)$gcRes['moved']) . ' of the credit on ' . $gcRes['source']['ref'] . ' now pays the rooms that owe (credit note ' . $gcRes['credit_note'] . ').',
            'reload' => 'booking-details.php?id=' . (int)$booking_id]);
        exit;
    }
    $gcNet = static fn(float $v): string => $v < -BALANCE_TOLERANCE ? $gcM(abs($v)) . ' in credit' : $gcM(max(0.0, $v)) . ' owed';
    $gcLines = [['Room with the credit', $gcRes['source']['label'] . ': credit ' . $gcM((float)$gcRes['source']['credit']) . ' -> ' . $gcM((float)$gcRes['source']['credit_after'])
        . ' (paid ' . $gcM((float)$gcRes['source']['paid']) . ' -> ' . $gcM((float)$gcRes['source']['paid_after']) . ')']];
    $gcCo = ($gcRes['payer']['mode'] ?? '') === 'company';
    $gcCoName = $gcCo ? (string)$gcRes['payer']['name'] : '';
    $gcLines[] = ['Whose money', $gcCo
        ? 'Company money of ' . $gcCoName . ' only: the credit note is made out to ' . $gcCoName . ', and each room gets at most what ' . $gcCoName . ' owes on it.'
        : 'The guests\' own money (no room here is billed to a company).'];
    foreach ($gcRes['rooms'] as $gcR) {
        $gcLines[] = [$gcR['label'], 'Owed ' . $gcM((float)$gcR['owed']) . ' -> ' . $gcM((float)$gcR['owed_after']) . ' (gets ' . $gcM((float)$gcR['apply']) . ')'
            . ($gcCo ? '; ' . $gcCoName . ' owes ' . $gcM((float)$gcR['company_due']) . ' of it' : '')];
    }
    $gcLines[] = ['Moved', $gcM((float)$gcRes['moved']) . ' by one credit note issued on ' . $gcRes['source']['ref'] . ' and used on the rooms above, split by what each room owes'
        . ($gcCo ? ' ' . $gcCoName : '') . '.'];
    if ($gcRes['left_over'] > BALANCE_TOLERANCE) {
        $gcGuest = $gcCo ? (float)$gcRes['guest_credit'] : 0.0;
        $gcLines[] = ['Left as credit', $gcM((float)$gcRes['left_over']) . ' stays as credit on ' . $gcRes['source']['ref']
            . ($gcGuest > BALANCE_TOLERANCE ? ' (' . $gcM($gcGuest) . ' of it is the guest\'s own money, which cannot pay ' . $gcCoName . '\'s bill)' : ' (more than the other rooms owe)')
            . '. Refund it or issue a credit note as usual.'];
    }
    $gcLines[] = ['Group net position', $gcNet((float)$gcRes['net_before']) . ' -> ' . $gcNet((float)$gcRes['net_after']) . ' (unchanged: the money only moves between rooms)'];
    $gcLines[] = ['Payments and receipts', 'No payment is moved or changed; every receipt stays as it is. Cancelled and no-show rooms are not paid from credit here.'];
    echo json_encode(['success' => true, 'state' => $gcRes['state'], 'title' => 'Use this credit for the rooms that owe', 'button' => 'Confirm: move ' . $gcM((float)$gcRes['moved']), 'lines' => $gcLines], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Correct a CHECKED-OUT room's dates (group bookings plan A8, owner 2026-11-17): review (preview_stay_correction, read
// only) then save (stay_correction_apply, re-quoted under the row lock). Permission correct_stay_after_checkout is checked
// above; a refund leg also needs refund_payment. JSON only; a refused save answers 4xx so it is never logged as done.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string)($_POST['action'] ?? ''), ['preview_stay_correction', 'stay_correction_apply'], true)) {
    require_once __DIR__ . '/../includes/stay-correction.php';
    header('Content-Type: application/json; charset=utf-8');
    $scUid = (int)($user['id'] ?? 0);
    $scCanRefund = hasPermission($scUid, 'refund_payment');
    $scIn = trim((string)($_POST['new_check_in'] ?? ''));
    $scOut = trim((string)($_POST['new_check_out'] ?? ''));
    $scRateRaw = trim(str_replace([',', ' '], '', (string)($_POST['extra_rate'] ?? '')));
    if ($scRateRaw !== '' && !is_numeric($scRateRaw)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Enter the rate a night as a number.']);
        exit;
    }
    $scRate = $scRateRaw === '' ? null : (float)$scRateRaw;
    if ((string)$_POST['action'] === 'preview_stay_correction') {
        $scSt = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
        $scSt->execute([$booking_id]);
        $scB = $scSt->fetch(PDO::FETCH_ASSOC);
        $scQ = $scB ? rh_stay_correction_quote($pdo, $scB, $scIn, $scOut, $scRate, null, (string)$currency_symbol,
                (string)($_POST['un_fee_override'] ?? ''), (string)($_POST['un_fee_reason'] ?? ''))
            : ['ok' => false, 'error' => 'Booking not found.'];
        if (empty($scQ['ok'])) {
            echo json_encode(['success' => false, 'message' => (string)$scQ['error']]);
            exit;
        }
        if ((string)$scQ['fee_error'] !== '') {
            echo json_encode(['success' => false, 'message' => (string)$scQ['fee_error']]);
            exit;
        }
        echo json_encode(['success' => true, 'quote' => rh_stay_correction_public($scQ), 'can_refund' => $scCanRefund], JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    try {
        $scRes = rh_stay_correction_apply($pdo, (int)$booking_id, [
            'new_check_in' => $scIn, 'new_check_out' => $scOut, 'extra_rate' => $scRateRaw,
            'rate_reason' => (string)($_POST['rate_reason'] ?? ''), 'reason' => (string)($_POST['reason'] ?? ''),
            'expected_new_bill' => $_POST['expected_new_bill'] ?? null, 'expected_money_back' => $_POST['expected_money_back'] ?? null,
            'clash_ack' => !empty($_POST['clash_ack']), 'money_back_mode' => (string)($_POST['money_back_mode'] ?? ''),
            'money_back_typed' => (string)($_POST['money_back_typed'] ?? ''),
            'un_fee_override' => (string)($_POST['un_fee_override'] ?? ''), 'un_fee_reason' => (string)($_POST['un_fee_reason'] ?? ''),
            'can_correct' => hasPermission($scUid, 'correct_stay_after_checkout'), 'can_refund' => $scCanRefund,

        ], $user);
    } catch (Throwable $scE) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => $scE->getMessage()]);
        exit;
    }
    $scQ = $scRes['quote'];
    $scMsg = 'Stay corrected: ' . date('j M Y', strtotime($scQ['new_check_in'])) . ' to ' . date('j M Y', strtotime($scQ['new_check_out']))
        . ' (' . (int)$scQ['new_nights'] . ' night' . ((int)$scQ['new_nights'] === 1 ? '' : 's') . '). Bill now '
        . rh_stay_correction_money((float)$scRes['after']['bill'], (string)$currency_symbol) . ', owed '
        . rh_stay_correction_money((float)$scRes['after']['amount_due'], (string)$currency_symbol) . '.';
    if ($scRes['refund_total'] > BALANCE_TOLERANCE) {
        $scMsg .= ' Refunded ' . rh_stay_correction_money((float)$scRes['refund_total'], (string)$currency_symbol) . ' to the original payment(s).';
    }
    // Nothing is emailed from an after-checkout correction (the payer may be a company that paid one lump sum for the
    // group); staff send a credit note or refund notice from the document itself if wanted.
    foreach ($scRes['credit_notes'] as $scCn) {
        $scMsg .= ' Credit note ' . $scCn['number'] . ' for ' . rh_stay_correction_money((float)$scCn['amount'], (string)$currency_symbol) . ' issued (not emailed).';
    }
    $scMsg .= rh_stay_correction_refresh_invoices($pdo, (int)$booking_id);
    if ((string)$scQ['new_check_in'] < date('Y-m-d')) {
        $scMsg .= ' End of Day reports for the past days concerned now show the corrected nights; copies already sent are out of date.';
    }
    $_SESSION['success_message'] = $scMsg;
    echo json_encode(['success' => true, 'message' => $scMsg]);
    exit;
}

// Reactivate an EXPIRED booking (owner 2026-11-29, migration 093): review (reactivate_preview, read only) then save
// (reactivate_apply, re-checked and re-priced under the locks; a different price is refused). Permission
// reactivate_booking is checked above and again in includes/booking-reactivate.php. JSON only; a refusal answers 409.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string)($_POST['action'] ?? ''), ['reactivate_preview', 'reactivate_apply'], true)) {
    require_once __DIR__ . '/../includes/booking-reactivate.php';
    header('Content-Type: application/json; charset=utf-8');
    if ((string)$_POST['action'] === 'reactivate_preview') {
        $raQ = rh_reactivate_quote($pdo, (int)$booking_id);
        if (empty($raQ['ok'])) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => (string)$raQ['error']]);
            exit;
        }
        unset($raQ['ok'], $raQ['error']);
        echo json_encode(['success' => true, 'quote' => $raQ], JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    try {
        $raRes = rh_reactivate_apply($pdo, (int)$booking_id, $_POST['expected_total'] ?? null, $user);
    } catch (Throwable $raE) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => $raE instanceof RuntimeException ? $raE->getMessage() : 'Nothing was changed. Reload the page and try again.']);
        exit;
    }
    $raMsg = (count($raRes['rows']) > 1 ? count($raRes['rows']) . ' rooms reactivated' : 'Booking reactivated') . ": pending again at today's rate, total "
        . $currency_symbol . ' ' . number_format((float)$raRes['new_total'], 2) . ' (was ' . $currency_symbol . ' ' . number_format((float)$raRes['old_total'], 2) . '). '
        . implode(' ', $raRes['room_notes']) . ' No email was sent.';
    $_SESSION['success_message'] = $raMsg;
    echo json_encode(['success' => true, 'message' => $raMsg], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Handle date adjustment
// Adjust Stay Dates: what would be kept for unused nights (read-only JSON, D-R1a). Notice date = today.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adjust_dates_preview'])) {
    header('Content-Type: application/json');
    $adpSt = $pdo->prepare('SELECT * FROM bookings WHERE id = ? AND deleted_at IS NULL');
    $adpSt->execute([$booking_id]);
    $adpB = $adpSt->fetch(PDO::FETCH_ASSOC);
    $adpIn = trim((string)($_POST['new_check_in'] ?? ''));
    $adpOut = trim((string)($_POST['new_check_out'] ?? ''));
    if (!$adpB) {
        echo json_encode(['success' => false, 'message' => 'Booking not found.']);
        exit;
    }
    $adpCalc = calculateDateAdjustmentAmount($adpB, $adpIn, $adpOut);
    $adpInD = DateTime::createFromFormat('!Y-m-d', $adpIn);
    $adpOutD = DateTime::createFromFormat('!Y-m-d', $adpOut);
    if ($adpInD && $adpOutD && $adpOutD > $adpInD && empty($adpCalc['error'])) {
        if (!function_exists('rh_rate_plan_dropped')) {
            require_once __DIR__ . '/../includes/pricing.php';
        }
        $adpDrop = rh_rate_plan_dropped($pdo, $adpB, $adpIn, $adpOut, (int)$adpInD->diff($adpOutD)->days, (int)$adpB['room_id']);
        $adpCalc = calculateDateAdjustmentAmount($adpB, $adpIn, $adpOut, (float)$adpDrop['per_night']);
    }
    if (!empty($adpCalc['error'])) {
        echo json_encode(['success' => false, 'message' => (string)$adpCalc['error']]);
        exit;
    }
    $adpQ = rh_unused_nights_quote($pdo, $adpB, $adpIn, $adpOut, date('Y-m-d'), ['new_gross' => (float)$adpCalc['new_total_amount'], 'cur' => (string)$currency_symbol]);
    echo json_encode(['success' => true, 'unused' => rh_unused_nights_public($adpQ)], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adjust_dates'])) {
    $new_check_in = trim($_POST['new_check_in'] ?? '');
    $new_check_out = trim($_POST['new_check_out'] ?? '');
    $adjustment_reason = trim($_POST['adjustment_reason'] ?? '');

    if (($_early_booking['status'] ?? '') === 'checked-out') {
        // A checked-out room goes through Correct Stay Dates (review, money back, permission correct_stay_after_checkout).
        $_SESSION['error_message'] = 'This guest has checked out. Use Correct Stay Dates to change the dates of a checked-out stay.';
    } elseif (empty($new_check_in) || empty($new_check_out)) {
        $_SESSION['error_message'] = 'Please provide both check-in and check-out dates.';
    } elseif (empty($adjustment_reason)) {
        $_SESSION['error_message'] = 'Please provide a reason for the date adjustment.';
    } else {
        // Capture old checkout for email before adjustment overwrites it
        $old_checkout_for_email = '';
        $pre_adj_stmt = $pdo->prepare("SELECT check_out_date, guest_email, guest_name, booking_reference, room_id, amount_paid FROM bookings WHERE id = ?");
        $pre_adj_stmt->execute([$booking_id]);
        $pre_adj_row = $pre_adj_stmt->fetch(PDO::FETCH_ASSOC);
        if ($pre_adj_row) {
            $old_checkout_for_email = $pre_adj_row['check_out_date'];
        }

        $result = processBookingDateAdjustment(
            $booking_id,
            $new_check_in,
            $new_check_out,
            $adjustment_reason,
            $user['id'],
            $user['full_name'],
            ['override' => (string)($_POST['un_fee_override'] ?? ''), 'reason' => (string)($_POST['un_fee_reason'] ?? ''),
             'quoted' => (string)($_POST['un_fee_quoted'] ?? '')]
        );

        if ($result['success']) {
            $delta = $result['calculation']['amount_delta'];
            $delta_text = $delta >= 0
                ? "+{$currency_symbol}" . number_format(abs($delta), 2) . " additional amount due"
                : "-{$currency_symbol}" . number_format(abs($delta), 2) . " refund/credit";

            $message = "Stay dates adjusted successfully. {$delta_text}";
            if (!empty($result['rate_plan_removed']['removed'])) {
                $message .= ' ' . rh_rate_plan_drop_sentence($result['rate_plan_removed']);
            }

            // Any extra amount is carried by the recalculated booking balance (amount_due);
            // no placeholder payment row is created.
            if ($delta > 0.01) {
                $message .= ' The additional amount now shows as balance due - collect before check-out.';
            }

            // Add credit balance notification if applicable
            if (isset($result['credit_balance']) && $result['credit_balance'] > 0) {
                $message .= " Guest has a credit balance of {$currency_symbol}" . number_format($result['credit_balance'], 2) . ".";
            }

            // Email guest about the date change
            if (!empty($pre_adj_row['guest_email'])) {
                // Re-fetch the booking after the update so email reflects new dates
                $upd_stmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ?");
                $upd_stmt->execute([$booking_id]);
                $updated_bk = $upd_stmt->fetch(PDO::FETCH_ASSOC);
                if ($updated_bk) {
                    require_once '../config/email.php';
                    $email_result = sendExtendStayEmail($updated_bk, $delta, $old_checkout_for_email);
                    $message .= $email_result['success'] ? ' Guest notified by email.' : ' (Guest email could not be sent.)';
                }
            }

            $_SESSION['success_message'] = $message;
        } else {
            $_SESSION['error_message'] = $result['message'];
        }
    }

    if ($isAjax) {
        $ajaxMsg = $_SESSION['success_message'] ?? ($_SESSION['error_message'] ?? 'Unknown error');
        $ajaxOk  = isset($_SESSION['success_message']);
        unset($_SESSION['success_message'], $_SESSION['error_message']);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => $ajaxOk, 'message' => $ajaxMsg]);
        exit;
    }
    header('Location: booking-details.php?id=' . $booking_id);
    exit;
}

// Handle payment status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_payment'])) {
    // payment_status is DERIVED from real payments, never taken from the form.
    // The form value is only a request: 'paid' means "settle the outstanding
    // balance now"; anything else just re-derives the status from the ledger.
    $requested_status = (string)($_POST['payment_status'] ?? '');
    if (!in_array($requested_status, ['unpaid', 'partial', 'paid'], true)) {
        $requested_status = '';
    }
    // Owner 2026-11-12: no one-click "mark paid" (it booked the whole balance as cash). A payment is recorded with its
    // amount and method on Record payment (payment-add.php), the one path with the limits, VAT split and receipt.
    if ($requested_status === 'paid') {
        $_SESSION['error_message'] = 'Nothing was recorded. Use Record payment to enter the amount the guest paid and how.';
        header('Location: booking-details.php?id=' . (int)$booking_id);
        exit;
    }
    $previous_status = $booking['payment_status'];

    try {
        $vatEnabled = in_array(getSetting('vat_enabled'), ['1', 1, true, 'true', 'on'], true);
        $configuredVatRate = $vatEnabled ? (float) getSetting('vat_rate') : 0;

        $levyAmount = (float)($booking['tourism_levy_amount'] ?? 0);
        $levyPercent = (float)($booking['tourism_levy_percent'] ?? 0);
        $paymentNotes = 'Full settlement from booking details page.';
        if ($levyAmount > 0) {
            $paymentNotes .= ' Tourism levy included' . ($levyPercent > 0 ? ' (' . number_format($levyPercent, 2) . '%).' : '.');
        }

        $new_payment_id = 0;
        $paymentAlreadyRecorded = false;
        $settleRequested = ($requested_status === 'paid');

        $pdo->beginTransaction();
        // Lock the booking row, then size the settlement from the live folio balance.
        $lockStmt = $pdo->prepare("SELECT id FROM bookings WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$booking_id]);
        if (!recalculateBookingFinancials($booking_id)) {
            throw new RuntimeException('Could not recalculate the booking balance.');
        }

        if ($settleRequested) {
            $summaryForPayment = getBookingFolioSummary($booking_id);
            $settleAmount = round((float)($summaryForPayment['balance_due'] ?? 0), 2);

            if ($settleAmount > BALANCE_TOLERANCE) {
                // Same split as admin/payment-add.php: the amount received is GROSS,
                // payment_amount is the NET portion, vat_amount the extracted VAT.
                $paymentVatRate = $configuredVatRate;
                $paymentVatAmount = $paymentVatRate > 0 ? round($settleAmount * ($paymentVatRate / (100 + $paymentVatRate)), 2) : 0.0;
                $paymentTotalWithVat = $settleAmount;
                $paymentSubtotal = round($settleAmount - $paymentVatAmount, 2);
                // Prefer the account's own VAT ratio (levy / zero-rated lines carry no VAT).
                if (!function_exists('rh_account_vat_split') && is_file(__DIR__ . '/includes/finance-account-sync.php')) {
                    require_once __DIR__ . '/includes/finance-account-sync.php';
                }
                if (function_exists('rh_account_vat_split')) {
                    $acctSplit = rh_account_vat_split($pdo, 'room', (int)$booking_id, $settleAmount, $paymentVatRate);
                    $paymentVatRate = $acctSplit['rate'];
                    $paymentVatAmount = $acctSplit['vat'];
                    $paymentSubtotal = $acctSplit['net'];
                }

                $payment_reference = 'PAY-' . date('Y') . '-' . str_pad($booking_id, 6, '0', STR_PAD_LEFT) . '-' . strtoupper(substr(uniqid(), -4));
                $receipt_number = finance_next_receipt_number($pdo, date('Y-m-d'));

                $insert_payment = $pdo->prepare("
                    INSERT INTO payments (
                        payment_reference, booking_type, booking_id, booking_reference,
                        payment_date, payment_amount, vat_rate, vat_amount, total_amount,
                        payment_method, payment_type, payment_status, invoice_generated,
                        receipt_number, status, notes, recorded_by
                    ) VALUES (?, 'room', ?, ?, CURDATE(), ?, ?, ?, ?, 'cash', 'full_payment', 'completed', 1, ?, 'completed', ?, ?)
                ");
                $insert_payment->execute([
                    $payment_reference,
                    $booking_id,
                    $booking['booking_reference'],
                    $paymentSubtotal,
                    $paymentVatRate,
                    $paymentVatAmount,
                    $paymentTotalWithVat,
                    $receipt_number,
                    $paymentNotes,
                    $user['id']
                ]);
                $new_payment_id = (int)$pdo->lastInsertId();

                logBookingPayment($booking_id, $booking['booking_reference'], $paymentTotalWithVat, 'full', 'cash', 'completed', $user['id'], $payment_reference);
                // Status, amount_paid and amount_due are re-derived from the ledger;
                // total_with_vat (the bill) is never written from here.
                if (!recalculateBookingFinancials($booking_id)) {
                    throw new RuntimeException('Could not recalculate the booking balance after the payment.');
                }
            } else {
                // Nothing outstanding — no second payment is created.
                $paymentAlreadyRecorded = true;
            }
        }

        $pdo->commit();

        if ($settleRequested) {
            $auto_assign_msg = '';
            if (($booking['status'] ?? '') === 'confirmed' && empty($booking['individual_room_id'])) {
                $autoAssignResult = autoAssignConfirmedPaidBooking($booking_id);
                if ($autoAssignResult['success'] && !empty($autoAssignResult['assigned_room_number'])) {
                    $auto_assign_msg = ' Room ' . htmlspecialchars($autoAssignResult['assigned_room_number']) . ' auto-assigned.';
                } elseif (!$autoAssignResult['success']) {
                    $auto_assign_msg = ' (Room auto-assignment skipped: ' . htmlspecialchars($autoAssignResult['message']) . ')';
                }
            }

            if ($paymentAlreadyRecorded) {
                // No new payment was taken, so no invoice or receipt is due — emailing
                // one here would tell the guest they had paid a second time.
                $_SESSION['success_message'] = 'Nothing is owed on this booking. No payment was recorded.' . $auto_assign_msg;
            } else {
                // Money received -> RECEIPT (not an invoice: an invoice requests payment).
                require_once '../config/receipts.php';
                $receipt_after = receipt_after_payment($pdo, $new_payment_id, $user);

                $_SESSION['success_message'] = 'Payment status updated. Payment recorded.' . $auto_assign_msg . $receipt_after['notice'];
            }
        } else {
            $_SESSION['success_message'] = 'Payment status updated.';
        }

        header('Location: booking-details.php?id=' . $booking_id);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error_message = 'Failed to update payment status - nothing was saved: ' . $e->getMessage();
    }
}

$site_name = getSetting('site_name');
$currency_symbol = getSetting('currency_symbol');

// Status styling
$status_colors = [
    'pending' => ['bg' => '#fef9ec', 'color' => '#92690a', 'icon' => 'fa-clock'],
    'tentative' => ['bg' => '#fff8e1', 'color' => '#7E684B', 'icon' => 'fa-hourglass-half'],
    'confirmed' => ['bg' => '#ecf8fd', 'color' => '#1a7a96', 'icon' => 'fa-check-circle'],
    'checked-in' => ['bg' => '#edf7f0', 'color' => '#1f7a42', 'icon' => 'fa-sign-in-alt'],
    'checked-out' => ['bg' => '#f3f4f5', 'color' => '#555c66', 'icon' => 'fa-sign-out-alt'],
    'cancelled' => ['bg' => '#fef2f2', 'color' => '#a03030', 'icon' => 'fa-times-circle'],
    'no-show' => ['bg' => '#f3e8e8', 'color' => '#6b4423', 'icon' => 'fa-user-slash'],
];
$current_status = $status_colors[$booking['status']] ?? ['bg' => '#f5f5f5', 'color' => '#666', 'icon' => 'fa-question'];

$vat_enabled = in_array(getSetting('vat_enabled'), ['1', 1, true, 'true', 'on'], true);
$configured_vat_rate = $vat_enabled ? (float)getSetting('vat_rate') : 0.0;

$folio_extras_subtotal = (float)($folio_summary['extras_subtotal'] ?? 0);
$folio_extras_vat = (float)($folio_summary['extras_vat'] ?? 0);
$booking_base_subtotal = (float)($booking['total_amount'] ?? 0);
$booking_base_vat = (float)($booking['vat_amount'] ?? 0);
if ($booking_base_vat <= 0.0 && $configured_vat_rate > 0.0) {
    $booking_base_vat = vat_components($booking_base_subtotal)['vat'];
}

$vat_is_inclusive = function_exists('vat_mode') && vat_mode() === 'inclusive';
// One source of truth: getBookingFolioSummary() — grand total, VAT and balance
// due are shown exactly as the finance layer computes them (no page-local third
// balance). Subtotal before VAT is derived from those same figures.
$folio_total_amount = (float)($folio_summary['grand_total'] ?? 0);
$folio_total_vat = (float)($folio_summary['total_vat'] ?? 0);
$folio_subtotal_before_vat = max(0.0, $folio_total_amount - $folio_total_vat);
// Payment breakdown rows, all excl. VAT and levy: Room base + packages + Extras = Subtotal, and
// Subtotal + Tourism levy + VAT = Total (folio grand total, unchanged). Package costs are stored all-in (VAT inside,
// no levy), so each package shows its net; extras show net of their VAT; the room base is what remains (room net).
// A cancelled stay bills only the kept amount, taxed like a room night (owner 2026-11-14): its levy and VAT shares come
// from the folio summary (total_levy / total_vat), as does the levy share of a group no-show / expiry charge. Display only.
if (!function_exists('rh_stay_totals')) {
    require_once __DIR__ . '/../includes/pricing.php';
}
$bd_is_cancelled = (($booking['status'] ?? '') === 'cancelled');
// A no-show / expired stay no longer billed (folio summary base 0): its packages are not billed either.
$bd_base_unbilled = $bd_is_cancelled || (in_array((string)($booking['status'] ?? ''), ['no-show', 'expired'], true)
    && isset($folio_summary['booking_base_amount']) && (float)$folio_summary['booking_base_amount'] <= BALANCE_TOLERANCE);
$bd_pkg_rows = [];
$bd_pkg_net_sum = 0.0;
if (!$bd_base_unbilled) {
    foreach (($booking_packages ?? []) as $bp) {
        $bd_pn = round((float) rh_stay_totals((float)($bp['total_cost'] ?? 0), 'price', false)['net'], 2);
        $bd_pkg_rows[] = ['name' => (string)($bp['package_name'] ?? ''), 'net' => $bd_pn];
        $bd_pkg_net_sum += $bd_pn;
    }
}
$bd_levy_row = isset($folio_summary['total_levy'])
    ? round(max(0.0, (float)$folio_summary['total_levy']), 2)
    : ($bd_is_cancelled ? 0.0 : round(max(0.0, (float)($booking['tourism_levy_amount'] ?? 0)), 2));
$bd_subtotal = round($folio_subtotal_before_vat - $bd_levy_row, 2);
// Extras net of VAT and of the levy inside a group no-show / expiry charge (that levy is on the levy row).
$bd_extras_levy = round(max(0.0, (float)($folio_summary['extras_levy'] ?? 0)), 2);
$bd_extras_net =round((float)($folio_summary['extras_total'] ?? 0) - (float)($folio_summary['extras_vat'] ?? 0) - (float)($folio_summary['extras_levy'] ?? 0), 2);
$bd_room_base = isset($folio_summary['grand_total'])
    ? round($bd_subtotal - $bd_extras_net - $bd_pkg_net_sum, 2)
    : round((float)($booking['total_amount'] ?? 0) - $bd_levy_row - $bd_pkg_net_sum, 2);
$bd_plan_pd = (float)($booking['rate_plan_discount'] ?? 0);
$bd_plan_label = trim((string)($booking['rate_plan_label'] ?? ''));
$bd_plan_total = round(abs($bd_plan_pd) * max(1, (int)($booking['number_of_nights'] ?? 1)), 2);
$folio_amount_paid = (float)($folio_summary['amount_paid'] ?? $booking['amount_paid'] ?? 0);
$folio_balance_due = (float)($folio_summary['balance_due'] ?? max(0.0, $folio_total_amount - $folio_amount_paid));
// Money owed BACK to the guest (overpayment, or a stay shortened after payment).
// Balance Due is clamped at zero, so without this the credit is invisible here.
$folio_credit_balance = max(0.0, $folio_amount_paid - $folio_total_amount);
if ($folio_credit_balance <= BALANCE_TOLERANCE) {
    $folio_credit_balance = (float)($booking['credit_balance'] ?? 0);
}
$booking_levy_amount = (float)($booking['tourism_levy_amount'] ?? 0);
$booking_levy_percent = (float)($booking['tourism_levy_percent'] ?? 0);
$booking_room_total_with_tax = $vat_is_inclusive
    ? $booking_base_subtotal
    : $booking_base_subtotal + $booking_base_vat;
$room_status_label = ucfirst(str_replace('_', ' ', (string)($booking['derived_room_status'] ?? 'available')));

$today_status_date = new DateTime('today');
$checkin_due_date = new DateTime((string) $booking['check_in_date']);
$checkin_due_date->setTime(0, 0, 0);
$checkout_due_date = new DateTime((string) $booking['check_out_date']);
$checkout_due_date->setTime(0, 0, 0);

$checkin_overdue_days = 0;
if (in_array((string) $booking['status'], ['confirmed', 'pending'], true) && $checkin_due_date < $today_status_date) {
    $checkin_overdue_days = (int) $checkin_due_date->diff($today_status_date)->days;
}

$checkout_overdue_days = 0;
$checkout_overdue_state = rh_checkout_overdue_state($booking); // '' | 'late' (due today, past check-out time) | 'overdue'
if ($checkout_overdue_state === 'overdue') {
    $checkout_overdue_days = (int) $checkout_due_date->diff($today_status_date)->days;
}

$booking_alert_message = '';
$booking_alert_tone = 'info';
if ($checkin_overdue_days > 0) {
    $booking_alert_tone = 'warning';
    $booking_alert_message = 'Late check-in pending for ' . $checkin_overdue_days . ' day(s). Action required: check in or mark no-show.';
} elseif ($checkout_overdue_days > 0) {
    $booking_alert_tone = 'danger';
    $booking_alert_message = 'Checkout overdue by ' . $checkout_overdue_days . ' day(s). Check the guest out, or extend the stay (extra nights are charged at the booked rate).';
} elseif ($checkout_overdue_state === 'late') {
    $booking_alert_tone = 'warning';
    $booking_alert_message = 'Due to check out today by ' . getSetting('check_out_time', '11:00 AM') . ' and still in-house. Check out, or extend the stay if they are staying another night.';
} elseif ((string) $booking['status'] === 'tentative' || (int)($booking['is_tentative'] ?? 0) === 1) {
    $booking_alert_tone = 'info';
    $booking_alert_message = 'Tentative booking is awaiting conversion to confirmed status.';
} elseif (($pay_by = rh_unpaid_confirmed_deadline($booking)) !== null) {
    $booking_alert_tone = 'info';
    $booking_alert_message = 'Awaiting payment: unless paid by ' . date('j M Y, g:i A', strtotime($pay_by))
        . ' this booking is automatically cancelled and the room released.';
}

// "Back" returns to the page this booking was opened from (bookings list with its filters, calendar,
// dashboard, ...). Remembered per booking so an edit round-trip (details -> edit -> details) does not
// turn Back into "back to the edit form". Falls back to the last bookings-list view, then the list.
$bd_back_pages = [
    'bookings.php' => 'Bookings', 'calendar.php' => 'Calendar', 'dashboard.php' => 'Dashboard',
    'room-dashboard.php' => 'Room Dashboard', 'tentative-bookings.php' => 'Tentative Bookings',
    'payments.php' => 'Payments', 'invoices.php' => 'Invoices', 'housekeeping.php' => 'Housekeeping',
    'reports.php' => 'Reports', 'end-of-day-report.php' => 'End of Day', 'individual-rooms.php' => 'Rooms',
];
$bdRef = parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''));
if (!empty($bdRef['path']) && (empty($bdRef['host']) || $bdRef['host'] === ($_SERVER['HTTP_HOST'] ?? '') || strpos((string)($_SERVER['HTTP_HOST'] ?? ''), (string)$bdRef['host']) === 0)) {
    $bdRefPage = basename((string)$bdRef['path']);
    parse_str((string)($bdRef['query'] ?? ''), $bdRefQuery);
    // Coming back from a deep link this booking opened (bookings.php?action=assign-room&booking_id=N)
    // is a round trip, not a new origin: keep the original Back target.
    $bdRefIsDeepLink = !empty($bdRefQuery['action']) && (int)($bdRefQuery['booking_id'] ?? 0) === (int)$booking_id;
    if (isset($bd_back_pages[$bdRefPage]) && !$bdRefIsDeepLink) {
        unset($bdRefQuery['action'], $bdRefQuery['booking_id'], $bdRefQuery['export']); // never replay a deep link / export
        $_SESSION['bd_back'][(int)$booking_id] = $bdRefPage . ($bdRefQuery ? '?' . http_build_query($bdRefQuery) : '');
        $_SESSION['bd_back'] = array_slice($_SESSION['bd_back'], -20, null, true);
    }
}
$bd_back_url = (string)($_SESSION['bd_back'][(int)$booking_id] ?? ($_SESSION['bookings_list_return'] ?? 'bookings.php'));
$bd_back_label = $bd_back_pages[basename((string)parse_url($bd_back_url, PHP_URL_PATH))] ?? 'Bookings';

$flash_success_message = (string)($_SESSION['success_message'] ?? '');
$flash_error_message = (string)($_SESSION['error_message'] ?? '');
if ($flash_error_message === '' && isset($error_message) && (string)$error_message !== '') {
    $flash_error_message = (string)$error_message;
}
// New Booking's "Booking ... created" message (admin/create-booking.php keeps it under flash_message, with parts
// already HTML-escaped): shown once as plain text; the toast below escapes it.
if ($flash_success_message === '' && is_array($_SESSION['flash_message'] ?? null) && ($_SESSION['flash_message']['type'] ?? '') === 'success') {
    $flash_success_message = trim(strip_tags(html_entity_decode((string)($_SESSION['flash_message']['text'] ?? ''), ENT_QUOTES, 'UTF-8')));
}
unset($_SESSION['success_message'], $_SESSION['error_message'], $_SESSION['flash_message']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrf_token, ENT_QUOTES) ?>">
    <title>Booking Details | <?php echo htmlspecialchars($site_name); ?> Admin</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,500;0,600;1,300;1,400;1,500&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-styles.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-styles.css'); ?>">
    <link rel="stylesheet" href="css/admin-components.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-components.css'); ?>">
    <link rel="stylesheet" href="css/booking-details.css?v=<?php echo @filemtime(__DIR__ . '/css/booking-details.css'); ?>">
    <link rel="stylesheet" href="css/email-wording.css?v=<?php echo @filemtime(__DIR__ . '/css/email-wording.css'); ?>">
    <script src="js/email-wording.js?v=<?php echo @filemtime(__DIR__ . '/js/email-wording.js'); ?>" defer></script>
    <style>
        :root {
            --bd-status-bg: <?php echo htmlspecialchars($current_status['bg']); ?>;
            --bd-status-color: <?php echo htmlspecialchars($current_status['color']); ?>;
        }
    </style>
</head>

<body>

    <?php require_once 'includes/admin-header.php'; ?>

    <div class="booking-details-page">

        <?php
        $bd_deleted = !empty($booking['deleted_at']);
        $bd_closed = in_array($booking['status'], ['checked-out', 'cancelled', 'no-show', 'expired'], true);
        $can_cancel = !$bd_deleted && !in_array($booking['status'], ['checked-in', 'checked-out', 'cancelled', 'no-show', 'expired'], true);
        $can_adjust_dates = !$bd_deleted && !$bd_closed;
        // A checked-out room's dates can be corrected after the guest left (group bookings plan A8): its own permission.
        // Never cancelled, expired or no-show (no-show uses the no-show / arrival path).
        $bd_can_correct_stay = !$bd_deleted && ($booking['status'] ?? '') === 'checked-out'
            && hasPermission((int)($user['id'] ?? 0), 'correct_stay_after_checkout');
        $bd_perm_delete = hasPermission((int)($user['id'] ?? 0), 'delete_booking');
        $bd_perm_edit = hasPermission((int)($user['id'] ?? 0), 'edit_booking');
        $bd_perm_checkin = hasPermission((int)($user['id'] ?? 0), 'checkin_guest');
        $bd_perm_checkout = hasPermission((int)($user['id'] ?? 0), 'checkout_guest');
        $bd_perm_cancel = hasPermission((int)($user['id'] ?? 0), 'cancel_booking');
        $bd_perm_pay = hasPermission((int)($user['id'] ?? 0), 'payment_add');
        $bd_perm_correct = hasPermission((int)($user['id'] ?? 0), 'correct_stay_after_checkout');
        // Reactivate (owner 2026-11-29): an expired booking that is still eligible, with the permission, once migration 093 ran.
        $bd_can_reactivate = false;
        if (!$bd_deleted && ($booking['status'] ?? '') === 'expired' && rh_reactivated_at_present($pdo)
            && hasPermission((int)($user['id'] ?? 0), 'reactivate_booking')) {
            require_once __DIR__ . '/../includes/booking-reactivate.php';
            $bd_can_reactivate = rh_reactivate_row_error($pdo, $booking) === '';
        }
        // G2 (owner 2026-11-18): "Change dates" in another group room's row lands here with ?open=dates&from=<that page>.
        // The dialog is picked from this page's own button flags (no new date rule); otherwise the plain reason shows.
        require_once __DIR__ . '/../includes/group-row-actions.php';
        $bd_open_dates = '';
        $bd_open_dates_reason = '';
        $bd_jump_from = 0;
        $bd_jump_from_ref = '';
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && (string)($_GET['open'] ?? '') === 'dates') {
            $bd_open_dates = $bd_can_correct_stay ? 'correct' : (($can_adjust_dates && $bd_perm_edit) ? 'adjust' : '');
            if ($bd_open_dates === '') {
                $bd_open_dates_reason = rh_group_row_date_path((string)$booking['status'], $bd_deleted, $bd_perm_edit, $bd_perm_correct)['reason']
                    ?: 'This room\'s dates cannot be changed here.';
            }
            $bd_jump_try = filter_var($_GET['from'] ?? 0, FILTER_VALIDATE_INT);
            if ($bd_jump_try && (int)$bd_jump_try !== (int)$booking_id) {
                require_once __DIR__ . '/../includes/booking-group-ops.php';
                $bd_jump_root = rh_group_ops_root($pdo, (int)$booking_id);
                if ($bd_jump_root > 0 && rh_group_ops_root($pdo, (int)$bd_jump_try) === $bd_jump_root) {
                    $bd_jump_from = (int)$bd_jump_try;
                    $bd_jump_st = $pdo->prepare('SELECT booking_reference FROM bookings WHERE id = ?');
                    $bd_jump_st->execute([$bd_jump_from]);
                    $bd_jump_from_ref = (string)($bd_jump_st->fetchColumn() ?: '');
                }
            }
        }
        // Room-type change (upgrade / downgrade): before departure, never on a missed arrival.
        $bd_can_change_type = !$bd_deleted && $bd_perm_edit
            && (in_array($booking['status'], ['pending', 'tentative', 'confirmed'], true) && (string)$booking['check_in_date'] >= date('Y-m-d')
                || ($booking['status'] === 'checked-in' && (string)$booking['check_out_date'] > date('Y-m-d')));
        // Delete: not in-house, no money on the booking (refund/void first).
        $bd_can_delete = !$bd_deleted && $bd_perm_delete && $booking['status'] !== 'checked-in'
            && (float)($booking['amount_paid'] ?? 0) <= BALANCE_TOLERANCE && (float)($booking['folio_charges_total'] ?? 0) <= BALANCE_TOLERANCE;
        $bd_deleted_by = '';
        if ($bd_deleted && !empty($booking['deleted_by'])) {
            $dbSt = $pdo->prepare("SELECT COALESCE(NULLIF(full_name, ''), username) FROM admin_users WHERE id = ?");
            $dbSt->execute([(int)$booking['deleted_by']]);
            $bd_deleted_by = (string)($dbSt->fetchColumn() ?: '');
        }
        $child_guests = (int)($booking['child_guests'] ?? 0);
        $adult_guests = (int)($booking['adult_guests'] ?? max(1, ((int) $booking['number_of_guests']) - $child_guests));
        // No individual room yet: empty fallback, so the page says "not assigned" instead of a bare "Room".
        $bookingRoomFallback = !empty($booking['individual_room_id'])
            ? (string)($booking['individual_room_name'] ?: trim(($booking['room_type_name'] ?: 'Room') . ' ' . $booking['individual_room_number']))
            : '';
        $bookingRoomLabel = trim((string) getBookingRoomLabel((int) $booking['id'], $bookingRoomFallback));
        ?>

        <a href="<?php echo htmlspecialchars($bd_back_url, ENT_QUOTES); ?>" class="bd-back"><i class="fas fa-arrow-left"></i> Back to <?php echo htmlspecialchars($bd_back_label); ?></a>
        <?php if ($bd_jump_from > 0 || $bd_open_dates_reason !== ''): ?>
        <div class="bd-group-jump" role="status">
            <?php if ($bd_open_dates_reason !== ''): ?>
            <p class="bd-group-jump__reason"><i class="fas fa-circle-info" aria-hidden="true"></i> <?php echo htmlspecialchars($bd_open_dates_reason); ?></p>
            <?php endif; ?>
            <?php if ($bd_jump_from > 0): ?>
            <a class="btn-secondary btn-sm bd-group-jump__back" href="booking-details.php?id=<?php echo (int)$bd_jump_from; ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to the group<?php echo $bd_jump_from_ref !== '' ? ' (' . htmlspecialchars($bd_jump_from_ref) . ')' : ''; ?></a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Header: identity on the left, actions on the right -->
        <header class="rh-page-head">
            <div class="rh-page-head__main">
                <div class="rh-page-head__title">
                    <?php if (is_file(__DIR__ . '/includes/group-icon.php')) { require_once __DIR__ . '/includes/group-icon.php'; } /* group booking icon (owner 2026-12-06) */ ?>
                    <h1>Booking <?php echo htmlspecialchars($booking['booking_reference']); ?><?php echo (function_exists('rh_group_icon_for') ? rh_group_icon_for((function_exists('rh_group_info_batch') ? rh_group_info_batch($pdo, [(int)$booking['id']]) : []), $booking['id']) : ''); ?></h1>
                    <span class="hero-status-badge">
                        <i class="fas <?php echo htmlspecialchars($current_status['icon']); ?>"></i>
                        <?php echo htmlspecialchars(rh_cancelled_fee_owed_label($booking['status'], $folio_summary['balance_due'] ?? ($booking['amount_due'] ?? 0)) ?: ucfirst(str_replace('-', ' ', $booking['status']))); ?>
                    </span>
                </div>
                <p class="bd-header__sub">
                    <strong><?php echo htmlspecialchars($booking['guest_name']); ?></strong>
                    <span class="bd-sep" aria-hidden="true">&middot;</span>
                    <?php echo date('D j M', strtotime($booking['check_in_date'])); ?> &ndash; <?php echo date('D j M Y', strtotime($booking['check_out_date'])); ?>
                    <span class="bd-sep" aria-hidden="true">&middot;</span>
                    <?php echo (int) $booking['number_of_nights']; ?> night<?php echo ((int) $booking['number_of_nights']) === 1 ? '' : 's'; ?>
                    <?php if (trim((string)($booking['room_guest_name'] ?? '')) !== ''): ?>
                    <span class="bd-sep" aria-hidden="true">&middot;</span>
                    Room guest: <strong><?php echo htmlspecialchars((string)$booking['room_guest_name']); ?></strong>
                    <?php endif; ?>
                </p>
                <p class="rh-page-head__meta">
                    Created <?php echo htmlspecialchars(rhToUserTime($booking['created_at'], 'M j, Y \a\t g:i A')); ?>
                    <?php if ($booking['updated_at'] && $booking['updated_at'] != $booking['created_at']): ?>
                        &middot; Updated <?php echo htmlspecialchars(rhToUserTime($booking['updated_at'], 'M j, Y \a\t g:i A')); ?>
                    <?php endif; ?>
                </p>
            </div>

            <div class="rh-page-head__actions booking-actions-flow">
                <button type="button" class="action-btn history" data-rh-history="booking:<?php echo (int)$booking_id; ?>" data-help="History|Every step for this booking, oldest first: who made it and at what price, every status change, payment, refund, credit note and email. Print it from the panel."><i class="fas fa-list-ol"></i> History</button>
                <?php if ($bd_deleted): ?>
                    <?php if ($bd_perm_delete): ?>
                        <button type="button" class="action-btn confirm" onclick="bdRestoreBooking()"><i class="fas fa-trash-arrow-up"></i> Restore Booking</button>
                    <?php endif; ?>
                <?php else: ?>
                <?php if ($bdCanEditBooking && ($booking['status'] == 'tentative' || $booking['is_tentative'] == 1)): ?>
                    <form method="POST" class="booking-action-form" data-admin-email-wording="tentative_booking_converted" data-booking-id="<?php echo (int)$booking_id; ?>" data-admin-confirm="Convert this tentative booking to confirmed and send the conversion email?" data-admin-confirm-title="Convert tentative booking" data-admin-confirm-ok="Convert" data-admin-confirm-icon="fa-circle-check" data-admin-submit-text="Converting...">
                        <input type="hidden" name="booking_action" value="convert">
                        <button type="submit" class="action-btn convert" aria-label="Convert to confirmed"><i class="fas fa-circle-check"></i> Convert to Confirmed</button>
                    </form>
                <?php endif; ?>

                <?php if ($bdCanEditBooking && ($booking['status'] == 'pending')): ?>
                    <form method="POST" class="booking-action-form" data-admin-email-wording="booking_confirmed" data-booking-id="<?php echo (int)$booking_id; ?>" data-admin-confirm="Confirm this booking and send the guest confirmation email?" data-admin-confirm-title="Confirm booking" data-admin-confirm-ok="Confirm" data-admin-confirm-icon="fa-circle-check" data-admin-submit-text="Confirming...">
                        <input type="hidden" name="booking_action" value="confirm">
                        <button type="submit" class="action-btn confirm" aria-label="Confirm booking"><i class="fas fa-circle-check"></i> Confirm Booking</button>
                    </form>
                <?php endif; ?>

                <?php if ($booking['status'] == 'confirmed'): ?>
                    <?php
                    // Same payment rule as the check-in itself (validateCheckIn): a payment recorded, nothing owed,
                    // or the booking's pay-later arrangement switched on.
                    $ci_pay_gate = rh_checkin_payment_gate($booking);
                    $can_checkin = $ci_pay_gate !== 'blocked';
                    $room_assigned = !empty($booking['individual_room_id']);
                    $check_in_date = new DateTime($booking['check_in_date']);
                    $check_in_date->setTime(0, 0, 0);
                    $today = new DateTime('today');
                    $checkin_date_reached = $check_in_date <= $today;
                    $checkin_disabled_reason = '';
                    if (!$can_checkin) {
                        $checkin_disabled_reason = 'At least a partial payment must be recorded before check-in'
                            . ($bdCanEditBooking && rh_checkin_arrangement_columns_present($pdo) ? ' (or switch on "Check in before payment" below for an agreed pay-later arrangement)' : '');
                    } elseif (!$room_assigned) {
                        $checkin_disabled_reason = 'Room must be assigned before check-in';
                    } elseif (!$checkin_date_reached) {
                        $checkin_disabled_reason = 'Check-in date has not been reached yet (' . htmlspecialchars($booking['check_in_date']) . ')';
                    }
                    $ci_room_gate = ($checkin_disabled_reason === '') ? evaluateCheckInRoomReady((int)$booking['id'], (int)($user['id'] ?? 0), false) : null;
                    $ci_room_override = $ci_room_gate && $ci_room_gate['needs_confirm'];
                    if ($ci_room_gate && !$ci_room_gate['allowed'] && !$ci_room_override) {
                        $checkin_disabled_reason = $ci_room_gate['message'];
                    }
                    ?>

                    <?php if (!$room_assigned): ?>
                        <a href="bookings.php?action=assign-room&booking_id=<?php echo $booking_id; ?>" class="action-btn assign-room" data-help="Assign Room|Pick a specific physical room for this confirmed booking. Required before check-in can proceed.">
                            <i class="fas fa-key"></i> Assign Room
                        </a>
                    <?php else: ?>
                        <a href="bookings.php?action=assign-room&booking_id=<?php echo $booking_id; ?>" class="action-btn change-room">
                            <i class="fas fa-right-left"></i> Change Room
                        </a>
                    <?php endif; ?>

                    <?php $ci_late = $checkin_date_reached && $check_in_date < $today; /* late arrival: the bookings-list dialog asks what happened */ ?>
                    <?php if ($bd_perm_checkin && $ci_late): ?>
                        <a href="bookings.php?action=checkin&amp;booking_id=<?php echo (int)$booking_id; ?>" class="action-btn checkin<?php echo ($can_checkin && $room_assigned) ? '' : ' is-disabled'; ?>"<?php echo ($can_checkin && $room_assigned) ? '' : ' aria-disabled="true" onclick="return false;" title="' . htmlspecialchars($checkin_disabled_reason, ENT_QUOTES) . '"'; ?> data-help="Late Check-In|The booked arrival date has passed. This opens the check-in dialog, which asks what happened: arrived on the booked date, arriving today, or (if the stay is over) already stayed and left.">
                            <i class="fas fa-right-to-bracket"></i> Late Check-In
                        </a>
                    <?php elseif ($bd_perm_checkin): ?><form method="POST" class="booking-action-form" data-admin-confirm="<?php echo $ci_room_override ? htmlspecialchars($ci_room_gate['message'], ENT_QUOTES) : 'Check in this guest and mark the assigned room occupied?'; ?>" data-admin-confirm-title="<?php echo $ci_room_override ? 'Room not marked clean' : 'Check in guest'; ?>" data-admin-confirm-ok="<?php echo $ci_room_override ? 'Check in anyway' : 'Check in'; ?>" data-admin-confirm-icon="fa-right-to-bracket" data-admin-submit-text="Checking in..." data-admin-confirm-check="email_guest" data-admin-confirm-check-label="Email the guest a check-in confirmation" data-admin-confirm-check-help="Untick to check in quietly: no check-in email goes to the guest.">
                        <input type="hidden" name="booking_action" value="checkin">
                        <input type="hidden" name="email_guest" value="1">
                        <?php if ($ci_room_override): ?><input type="hidden" name="confirm_checkin_room_not_ready" value="1"><?php endif; ?>
                        <button type="submit" class="action-btn checkin" data-help="Check In|Check the guest into their assigned room and mark the room occupied. Requires a payment recorded (or nothing owed, or Check in before payment switched on), a room assigned, and the check-in date to have arrived." <?php echo ($can_checkin && $room_assigned && $checkin_date_reached) ? '' : 'disabled title="' . htmlspecialchars($checkin_disabled_reason) . '"'; ?>>
                            <i class="fas fa-right-to-bracket"></i> Check In
                        </button>
                    </form><?php endif; ?>
                    <?php if ($checkin_disabled_reason): ?>
                        <p class="booking-action-inline-hint booking-action-inline-hint--error">
                            <i class="fas fa-info-circle"></i> <?php echo htmlspecialchars($checkin_disabled_reason); ?>
                        </p>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($booking['status'] == 'checked-in' && rh_checkout_settlement_reason($booking) !== null): ?>
                    <a href="bookings.php?action=checkout&amp;booking_id=<?php echo (int)$booking_id; ?>" class="action-btn checkout" data-help="Check Out (settle)|The guest is leaving on a different day than booked. This opens the checkout settlement: charge or waive extra nights, refund or keep unused nights.">
                        <i class="fas fa-right-from-bracket"></i> Check Out &amp; Settle
                    </a>
                    <p class="booking-action-inline-hint">
                        <i class="fas fa-info-circle"></i> <?php echo htmlspecialchars(rh_checkout_settlement_reason($booking)); ?>
                    </p>
                <?php elseif ($booking['status'] == 'checked-in'):
                    $co_balance = round(max(0.0, (float)($folio_summary['balance_due'] ?? ($booking['amount_due'] ?? 0))), 2);
                    // On a company account (owner D2 2026-11-13): only the guest's own share gates checkout.
                    require_once __DIR__ . '/../includes/billing-accounts.php';
                    if (rh_billing_ready($pdo) && $co_balance > BALANCE_TOLERANCE) {
                        $co_split = rh_booking_bill_split($pdo, (int)$booking_id);
                        if (!empty($co_split['on_account'])) {
                            $co_balance = round(max(0.0, $co_balance - (float)$co_split['company_due']), 2);
                        }
                    }
                    $co_has_balance = $co_balance > BALANCE_TOLERANCE;
                    $co_can_override = $co_has_balance && hasPermission((int)($user['id'] ?? 0), 'checkout_with_balance');
                    $co_confirm_text = $co_can_override
                        ? 'This guest still owes ' . $currency_symbol . ' ' . number_format($co_balance, 2) . '. Check out anyway with the outstanding balance? This will be recorded in the booking timeline.'
                        : 'Check out this guest and generate the final invoice where applicable?';
                    // The rate the stay was booked at × its nights, so the checkout confirm never reads as today's price.
                    $co_rate = rh_booked_rate_for_booking($pdo, (int)$booking_id, false);
                    if ($co_rate['ok']) {
                        $co_confirm_text .= ' Room at the booked rate: ' . $co_rate['text'] . '.';
                    }
                ?>
                    <?php $co_pay_later_email = !empty($booking['checkin_without_payment']) && trim((string)($booking['guest_email'] ?? '')) !== ''; // owner 2026-11-13: unticked by default ?>
                    <?php if ($bd_perm_checkout): ?><form method="POST" class="booking-action-form" data-admin-confirm="<?php echo htmlspecialchars($co_confirm_text, ENT_QUOTES); ?>" data-admin-confirm-title="Check out guest" data-admin-confirm-ok="<?php echo $co_can_override ? 'Check out with balance' : 'Check out'; ?>" data-admin-confirm-icon="fa-right-from-bracket" data-admin-submit-text="Checking out..."<?php echo $co_pay_later_email ? ' data-admin-confirm-check="email_final_invoice" data-admin-confirm-check-label="Email the final invoice to the guest" data-admin-confirm-check-help="Pay-later booking (Check in before payment): the invoice is kept on the booking and is not emailed unless you tick this."' : ''; ?>>
                        <input type="hidden" name="booking_action" value="checkout">
                        <?php if ($co_can_override): ?><input type="hidden" name="confirm_checkout_with_balance" value="1"><?php endif; ?>
                        <?php if ($co_pay_later_email): ?><input type="hidden" name="email_final_invoice" value="0"><?php endif; ?>
                        <button type="submit" class="action-btn checkout" data-help="Check Out|Check the guest out, release the room, and generate the final invoice where applicable."<?php echo ($co_has_balance && !$co_can_override) ? ' disabled title="Outstanding balance ' . htmlspecialchars($currency_symbol . ' ' . number_format($co_balance, 2), ENT_QUOTES) . ' - record payment before checkout"' : ''; ?>>
                            <i class="fas fa-right-from-bracket"></i> Check Out
                        </button>
                    </form><?php endif; ?>
                    <?php if ($co_has_balance): ?>
                        <p class="booking-action-inline-hint booking-action-inline-hint--error">
                            <i class="fas fa-info-circle"></i> Outstanding balance: <?php echo htmlspecialchars($currency_symbol . ' ' . number_format($co_balance, 2)); ?><?php echo $co_can_override ? ' - you may check out with the balance after confirming.' : ' - payment must be recorded before checkout.'; ?>
                        </p>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if (in_array($booking['status'], ['confirmed', 'pending'], true) && strtotime($booking['check_in_date']) < strtotime('today')): ?>
                    <?php if ($bd_perm_cancel): ?><form method="POST" class="booking-action-form" data-admin-confirm="Mark this booking as no-show and release the assigned room?" data-admin-confirm-input="noshow_note" data-admin-confirm-input-label="Why is this booking a no-show? (required)" data-admin-confirm-input-placeholder="e.g. Guest did not arrive and did not answer the phone" data-admin-confirm-input-min="5" data-admin-confirm-input-max="500" data-admin-confirm-input-presets="<?php echo htmlspecialchars(rh_cancel_reason_presets_json('noshow'), ENT_QUOTES); ?>" data-admin-confirm-details="The note is kept in the booking History and the System Logs." data-admin-confirm-title="Mark no-show" data-admin-confirm-ok="Mark no-show" data-admin-confirm-tone="danger" data-admin-confirm-icon="fa-user-slash" data-admin-submit-text="Updating...">
                        <input type="hidden" name="booking_action" value="noshow">
                        <input type="hidden" name="noshow_note" value="">
                        <button type="submit" class="action-btn noshow"><i class="fas fa-user-slash"></i> Mark No-Show</button>
                    </form><?php endif; ?>
                <?php endif; ?>

                <?php if ($bd_perm_edit): ?>
                    <a href="edit-booking.php?id=<?php echo $booking_id; ?>" class="action-btn edit"><i class="fas fa-edit"></i> <?php echo $bd_closed ? 'Correct Guest Details' : 'Edit Booking'; ?></a>
                <?php endif; ?>
                <?php if ($bd_can_change_type): ?>
                    <a href="bookings.php?action=room-change&amp;booking_id=<?php echo $booking_id; ?>" class="action-btn change-room" data-help="Upgrade / Change Room Type|Move the booking to another room type: paid upgrade, complimentary upgrade, or downgrade. The bill and audit trail are updated for you."><i class="fas fa-arrow-up-right-dots"></i> Upgrade / Change Type</a>
                <?php endif; ?>
                <?php if ($can_adjust_dates && $bd_perm_edit): ?>
                    <button type="button" class="action-btn adjust-dates" onclick="openDateAdjustModal()">
                        <i class="fas fa-calendar-alt"></i> Adjust Stay Dates
                    </button>
                <?php endif; ?>
                <?php if ($bd_can_correct_stay): ?>
                    <button type="button" class="action-btn adjust-dates" onclick="openStayCorrectModal()" data-help="Correct Stay Dates|The guest has checked out. Put in the dates they really stayed (late arrival, early or late departure). You see the new bill, what was paid and what is owed or goes back before anything is saved.">
                        <i class="fas fa-calendar-check"></i> Correct Stay Dates
                    </button>
                <?php endif; ?>
                <?php if ($bd_can_reactivate): ?>
                    <button type="button" class="action-btn adjust-dates" id="bdReactivateBtn" onclick="openReactivateModal()" data-help="Reactivate|Put this expired booking back to pending when its room type still has rooms free for those dates. It keeps its old room when that is still free, or gets another free room of the same type. It is priced again at today's rate: you see the old and new total before anything is saved. For a group, every room is listed, and any room that cannot come back says why. No email goes to the guest.">
                        <i class="fas fa-rotate-left"></i> Reactivate
                    </button>
                <?php endif; ?>
                <?php
                // Right document for the state (owner rule): nothing paid = quotation; balance owed = invoice; paid = receipt.
                $bd_paid_now = (float)($booking['amount_paid'] ?? 0);
                $bd_doc = rh_doc_state($bd_paid_now, (float)($booking['amount_due'] ?? 0), (string)$booking['status']);
                ?>
                <?php if ($bd_doc === 'receipt'): ?>
                    <button type="button" class="action-btn quote" onclick="rhSendAccountReceipt('room', <?php echo (int) $booking_id; ?>, <?php echo htmlspecialchars(json_encode((string)$booking['booking_reference']), ENT_QUOTES); ?>)">
                        <i class="fas fa-receipt"></i> Send Receipt
                    </button>
                <?php endif; ?>
                <?php /* same rule as the bookings list: before the stay (not yet arrived) and nothing paid */ if ($bPerms['can_send_quotation'] && $bd_paid_now <= BALANCE_TOLERANCE && in_array((string)$booking['status'], ['pending', 'tentative', 'confirmed'], true)):  ?>
                    <button type="button" class="action-btn quote" onclick="openBookingQuoteModal(<?php echo (int) $booking_id; ?>, '<?php echo htmlspecialchars($booking['booking_reference'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars($booking['guest_name'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars($booking['guest_email'], ENT_QUOTES); ?>')">
                        <i class="fas fa-file-invoice"></i> Send Quotation
                    </button>
                <?php endif; /* quotation is offered only while it is relevant */ ?>

                <?php
                // Group booking (owner 2026-10-20): when other live rooms were booked together with this one, ask
                // each time - "whole group" is offered first, "only this room" second.
                $bd_group_live = ($can_cancel && $bd_perm_cancel) || $bd_can_delete ? rh_booking_group_members($pdo, (int)$booking_id) : [];
                $bd_group_n = count($bd_group_live);
                $bd_group_refs = implode(', ', array_column($bd_group_live, 'booking_reference'));
                // Cancellation policy (bookings made under one): the fee each form would charge. A booking without a
                // policy gets policy=false, so its forms and confirm texts stay exactly as they were.
                $bd_cp = ($can_cancel && $bd_perm_cancel) ? rh_cancel_policy_dialog_quote($pdo, (int)$booking_id) : ['policy' => false, 'single' => null, 'group' => null];
                $bd_cp_on = !empty($bd_cp['policy']) && $bd_cp['single'] !== null;
                $bd_cp_cur = (string)getSetting('currency_symbol', 'MWK');
                $bd_cp_single_fee = $bd_cp_on ? (float)$bd_cp['single']['amount'] : 0.0;
                $bd_cp_group_fee = ($bd_cp_on && !empty($bd_cp['group'])) ? (float)$bd_cp['group']['fee'] : 0.0;
                $bd_cp_single_msg = $bd_cp_on ? ' Cancellation fee: ' . ($bd_cp_single_fee > BALANCE_TOLERANCE ? $bd_cp['single']['fee_text'] : 'none') . '.' : '';
                $bd_cp_group_msg = ($bd_cp_on && !empty($bd_cp['group'])) ? ' Cancellation fee for the group: ' . ($bd_cp_group_fee > BALANCE_TOLERANCE ? $bd_cp_cur . ' ' . number_format($bd_cp_group_fee, 2) : 'none') . '.' : '';
                ?>
                <?php if ($can_cancel): ?>
                    <?php if ($bd_perm_cancel && $bd_group_n > 1): ?><form method="POST" class="booking-action-form" id="bdCancelGroupForm" data-admin-email-wording="booking_cancelled" data-booking-id="<?php echo (int)$booking_id; ?>" data-admin-confirm="<?php echo htmlspecialchars('Cancel the WHOLE GROUP (' . $bd_group_n . ' rooms: ' . $bd_group_refs . ') and release every room? If any room cannot be cancelled, none is. Cancellation handling: ' . getCancellationRefundModeLabel() . '.' . $bd_cp_group_msg, ENT_QUOTES); ?>" data-admin-confirm-input="cancellation_reason" data-admin-confirm-input-label="Why is this booking being cancelled? (required)" data-admin-confirm-input-placeholder="e.g. Guest asked to cancel, double booking, no payment" data-admin-confirm-input-min="5" data-admin-confirm-input-max="500" data-admin-confirm-input-presets="<?php echo htmlspecialchars(rh_cancel_reason_presets_json('room'), ENT_QUOTES); ?>" data-admin-confirm-details="The reason is kept in each room's History and logs for staff only. It is not sent to the guest." data-admin-confirm-check="email_guest" data-admin-confirm-check-label="Email the guest that this booking is cancelled" data-admin-confirm-check-help="Untick to cancel quietly: no email or WhatsApp goes to the guest." data-admin-confirm-title="Cancel whole group" data-admin-confirm-ok="Cancel whole group" data-admin-confirm-tone="danger" data-admin-confirm-icon="fa-ban" data-admin-submit-text="Cancelling...">
                        <input type="hidden" name="booking_action" value="cancel">
                        <input type="hidden" name="scope" value="group">
                        <?php if ($bd_cp_on && !empty($bd_cp['group'])): ?><input type="hidden" name="fee_quoted" value="<?php echo htmlspecialchars(number_format($bd_cp_group_fee, 2, '.', ''), ENT_QUOTES); ?>"><?php endif; ?>
                        <input type="hidden" name="email_guest" value="1">
                        <input type="hidden" name="cancellation_reason" value="">
                        <button type="submit" class="action-btn cancel" aria-label="Cancel whole group"><i class="fas fa-ban"></i> Cancel Whole Group (<?php echo (int)$bd_group_n; ?> rooms)</button>
                    </form><?php endif; ?>
                    <?php if ($bd_perm_cancel): ?><form method="POST" class="booking-action-form" id="bdCancelSingleForm" data-admin-email-wording="booking_cancelled" data-booking-id="<?php echo (int)$booking_id; ?>" data-admin-confirm="<?php echo htmlspecialchars('Cancel this booking and release the room?' . ($bd_group_n > 1 ? ' The other rooms of the group stay booked.' : '') . ' Cancellation handling: ' . getCancellationRefundModeLabel() . '.' . $bd_cp_single_msg, ENT_QUOTES); ?>" data-admin-confirm-input="cancellation_reason" data-admin-confirm-input-label="Why is this booking being cancelled? (required)" data-admin-confirm-input-placeholder="e.g. Guest asked to cancel, double booking, no payment" data-admin-confirm-input-min="5" data-admin-confirm-input-max="500" data-admin-confirm-input-presets="<?php echo htmlspecialchars(rh_cancel_reason_presets_json('room'), ENT_QUOTES); ?>" data-admin-confirm-details="The reason is kept in the booking History and logs for staff only. It is not sent to the guest." data-admin-confirm-check="email_guest" data-admin-confirm-check-label="Email the guest that this booking is cancelled" data-admin-confirm-check-help="Untick to cancel quietly: no email or WhatsApp goes to the guest." data-admin-confirm-title="Cancel booking" data-admin-confirm-ok="Cancel booking" data-admin-confirm-tone="danger" data-admin-confirm-icon="fa-ban" data-admin-submit-text="Cancelling...">
                        <input type="hidden" name="booking_action" value="cancel">
                        <?php if ($bd_group_n > 1): ?><input type="hidden" name="scope" value="single"><?php endif; ?>
                        <?php if ($bd_cp_on): ?><input type="hidden" name="fee_quoted" value="<?php echo htmlspecialchars(number_format($bd_cp_single_fee, 2, '.', ''), ENT_QUOTES); ?>"><?php endif; ?>
                        <input type="hidden" name="email_guest" value="1">
                        <input type="hidden" name="cancellation_reason" value="">
                        <button type="submit" class="action-btn cancel" aria-label="Cancel booking"><i class="fas fa-ban"></i> <?php echo $bd_group_n > 1 ? 'Cancel This Room Only' : 'Cancel Booking'; ?></button>
                    </form><?php endif; ?>
                <?php endif; ?>

                <?php if ($bd_can_delete): ?>
                    <?php if ($bd_group_n > 1): ?>
                        <button type="button" class="action-btn cancel" onclick="bdDeleteBooking('group', <?php echo (int)$bd_group_n; ?>)" data-help="Delete Whole Group|Remove all <?php echo (int)$bd_group_n; ?> rooms booked together from the lists (kept under the Deleted filter; can be restored). If any room cannot be deleted, none is."><i class="fas fa-trash-can"></i> Delete Whole Group (<?php echo (int)$bd_group_n; ?> rooms)</button>
                    <?php endif; ?>
                    <button type="button" class="action-btn cancel" onclick="bdDeleteBooking('single', 1)" data-help="Delete Booking|Remove this booking from the lists (kept under the Deleted filter with who, when and why; it can be restored)."><i class="fas fa-trash-can"></i> <?php echo $bd_group_n > 1 ? 'Delete This Room Only' : 'Delete Booking'; ?></button>
                <?php endif; ?>
                <?php endif; /* not deleted */ ?>

                <?php if (!empty($booking['last_quotation_sent_at'])): ?>
                    <p class="booking-actions-meta">
                        <i class="fas fa-paper-plane"></i>
                        Quotation last sent <?php echo htmlspecialchars(rhToUserTime($booking['last_quotation_sent_at'], 'M j, Y \a\t g:i A')); ?>
                    </p>
                <?php endif; ?>
            </div>
        </header>

        <?php
        // Status banner for terminal and restricted states
        $statusBanner = null;
        switch ($booking['status']) {
            case 'cancelled':
                $statusBanner = ['class' => 'booking-status-banner--cancelled', 'icon' => 'fa-ban', 'text' => 'This booking is <strong>cancelled</strong>. Invoice sending, folio changes, and new payments are locked.'];
                break;
            case 'no-show':
                $statusBanner = ['class' => 'booking-status-banner--noshow', 'icon' => 'fa-user-slash', 'text' => 'This booking is marked as <strong>no-show</strong>. Folio changes and new payments are locked.'];
                break;
            case 'tentative':
                $statusBanner = ['class' => 'booking-status-banner--tentative', 'icon' => 'fa-hourglass-half', 'text' => '<strong>Tentative booking</strong> — invoices cannot be sent until this booking is confirmed.'];
                break;
            case 'checked-out':
                if ($folio_balance_due > BALANCE_TOLERANCE) {
                    $statusBanner = ['class' => 'booking-status-banner--balance', 'icon' => 'fa-exclamation-triangle', 'text' => 'Guest has <strong>checked out</strong> with an outstanding balance of <strong>' . htmlspecialchars($currency_symbol) . number_format($folio_balance_due, 2) . '</strong>. A payment can still be recorded.'];
                }
                break;
        }
        if ($bd_deleted) {
            $statusBanner = ['class' => 'booking-status-banner--cancelled', 'icon' => 'fa-trash-can', 'text' => 'This booking was <strong>deleted</strong>'
                . ($bd_deleted_by !== '' ? ' by <strong>' . htmlspecialchars($bd_deleted_by) . '</strong>' : '')
                . ' on <strong>' . htmlspecialchars(date('j M Y, H:i', strtotime((string)$booking['deleted_at']))) . '</strong>.'
                . ' Reason: <em>' . htmlspecialchars((string)$booking['deleted_reason']) . '</em>. It is read-only until restored.'];
        }
        if ($statusBanner):
        ?>
            <div class="booking-status-banner <?php echo $statusBanner['class']; ?>">
                <i class="fas <?php echo $statusBanner['icon']; ?>"></i>
                <span><?php echo $statusBanner['text']; ?></span>
            </div>
        <?php endif; ?>

        <?php if ($booking_alert_message !== ''): ?>
            <div class="booking-status-alert booking-status-alert--<?php echo htmlspecialchars($booking_alert_tone); ?>">
                <i class="fas <?php echo $booking_alert_tone === 'danger' ? 'fa-triangle-exclamation' : ($booking_alert_tone === 'warning' ? 'fa-clock' : 'fa-circle-info'); ?>"></i>
                <span><?php echo htmlspecialchars($booking_alert_message); ?></span>
            </div>
        <?php endif; ?>

        <?php
        // Pay-later check-in arrangement (owner 2026-11-12): Edit Booking holders switch it on/off before arrival;
        // everyone else sees it read-only. Hidden until database update 083 has run.
        $bd_arr_ready = rh_checkin_arrangement_columns_present($pdo);
        $bd_arr_on = $bd_arr_ready && !empty($booking['checkin_without_payment']);
        $bd_arr_note = $bd_arr_on ? trim((string)($booking['checkin_arrangement_note'] ?? '')) : '';
        $bd_arr_editable = $bd_arr_ready && $bdCanEditBooking && !$bd_deleted
            && in_array((string)$booking['status'], ['pending', 'tentative', 'confirmed'], true);
        // Group / company context (owner 2026-11-18, "make sure they make sense"): the check-in gate also lets a room in
        // before payment when it is on a company account, or when its group's lead room has the switch on or a company
        // (rh_checkin_arrangement_inherited). Say so here, and on a lead say which rooms its switch covers.
        $bd_arr_from = '';   // why this room may already check in before payment without its own switch (plain text)
        $bd_arr_covers = ''; // lead room: the other rooms its switch covers (plain text)
        if ($bd_arr_ready && !$bd_deleted) {
            try {
                $bdArrSt = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
                $bdArrSt->execute([(int)$booking['id']]);
                $bdArrRow = $bdArrSt->fetch(PDO::FETCH_ASSOC) ?: [];
                $bdArrLead = (int)($bdArrRow['primary_booking_id'] ?? 0);
                if ($bdArrLead === (int)$booking['id']) {
                    $bdArrLead = 0;
                }
                if (!$bd_arr_on && $bdArrRow && rh_checkin_arrangement_inherited($bdArrRow)) {
                    if ((int)($bdArrRow['billing_account_id'] ?? 0) > 0) {
                        $bd_arr_from = 'this booking is on a company account (see Who pays)';
                    } else {
                        $bdArrP = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
                        $bdArrP->execute([$bdArrLead]);
                        $bdArrPRow = $bdArrP->fetch(PDO::FETCH_ASSOC) ?: [];
                        $bdArrRef = (string)($bdArrPRow['booking_reference'] ?? '');
                        $bdArrRef = $bdArrRef !== '' ? 'the group\'s lead room ' . $bdArrRef : 'the group\'s lead room';
                        $bd_arr_from = !empty($bdArrPRow['checkin_without_payment'])
                            ? $bdArrRef . ' has Check in before payment on, and that covers this room'
                            : $bdArrRef . ' is on a company account, and that covers this room';
                    }
                }
                if ($bdArrLead <= 0) {
                    $bdArrM = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE primary_booking_id = ? AND id <> ? AND deleted_at IS NULL'
                        . " AND status IN ('pending', 'tentative', 'confirmed')");
                    $bdArrM->execute([(int)$booking['id'], (int)$booking['id']]);
                    $bdArrN = (int)$bdArrM->fetchColumn();
                    if ($bdArrN > 0) {
                        $bd_arr_covers = 'Group: when this is on, ' . ($bdArrN === 1 ? 'the other room' : 'the ' . $bdArrN . ' other rooms') . ' of this group not yet checked in can also be checked in before payment.';
                    }
                }
            } catch (Throwable $bdArrEx) {
                error_log('booking-details arrangement context: ' . $bdArrEx->getMessage());
            }
        }
        ?>
        <?php if ($bd_arr_editable): ?>
            <form method="POST" class="booking-status-alert booking-status-alert--info bd-arrangement" id="bd-checkin-arrangement">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES); ?>">
                <input type="hidden" name="checkin_arrangement_save" value="1">
                <label class="bd-arrangement__switch">
                    <input type="checkbox" name="checkin_without_payment" value="1" id="bd-arr-on"<?php echo $bd_arr_on ? ' checked' : ''; ?>>
                    <strong>Check in before payment</strong>
                </label>
                <span class="bd-arrangement__help">For an agreed pay-later arrangement (a company invoiced later, the owner's stay). The guest can be checked in with nothing paid; the balance stays owed.</span>
                <?php if ($bd_arr_from !== ''): ?>
                <span class="bd-arrangement__help"><strong>Already allowed:</strong> <?php echo htmlspecialchars($bd_arr_from); ?>. This room can be checked in before payment even with this switch off.</span>
                <?php endif; ?>
                <?php if ($bd_arr_covers !== ''): ?>
                <span class="bd-arrangement__help"><?php echo htmlspecialchars($bd_arr_covers); ?></span>
                <?php endif; ?>
                <label class="bd-arrangement__note">
                    <span>Why (required when on)</span>
                    <input type="text" name="checkin_arrangement_note" maxlength="255" placeholder="e.g. ICTAM - invoiced monthly" value="<?php echo htmlspecialchars($bd_arr_note, ENT_QUOTES); ?>">
                </label>
                <button type="submit" class="action-btn confirm"><i class="fas fa-floppy-disk"></i> Save</button>
            </form>
        <?php elseif ($bd_arr_on): ?>
            <div class="booking-status-alert booking-status-alert--info">
                <i class="fas fa-handshake"></i>
                <span><strong>Pay-later arrangement:</strong> this guest may be checked in before paying<?php echo $bd_arr_note !== '' ? ' (' . htmlspecialchars($bd_arr_note) . ')' : ''; ?>. The balance stays owed.<?php echo $bd_arr_covers !== '' ? ' ' . htmlspecialchars($bd_arr_covers) : ''; ?></span>
            </div>
        <?php elseif ($bd_arr_from !== '' && in_array((string)$booking['status'], ['pending', 'tentative', 'confirmed'], true)): ?>
            <div class="booking-status-alert booking-status-alert--info">
                <i class="fas fa-handshake"></i>
                <span><strong>Pay-later arrangement:</strong> this guest may be checked in before paying because <?php echo htmlspecialchars($bd_arr_from); ?>. The balance stays owed.</span>
            </div>
        <?php endif; ?>

        <?php // Who pays (company account, migration 084): hidden until the update has run.
        require_once __DIR__ . '/includes/billing-panel.php';
        rh_billing_panel_render($pdo, $booking, $user, (string)$csrf_token); ?>

        <?php
        // Cancellation policy locked at booking (only for bookings made under one; NULL = nothing shown, today's rules).
        $bd_cp_snap = rh_cancel_policy_snapshot($booking);
        if ($bd_cp_snap !== null):
            // (Set in the actions header; not there for a deleted booking.)
            $bd_cp_on = !empty($bd_cp_on);
            $bd_cp = $bd_cp ?? ['policy' => false, 'single' => null, 'group' => null];
            $bd_cp_cur = $bd_cp_cur ?? (string)getSetting('currency_symbol', 'MWK');
            $bd_cp_single_fee = $bd_cp_single_fee ?? 0.0;
            $bd_cp_group_fee = $bd_cp_group_fee ?? 0.0;
            $bd_cp_canov = hasPermission((int)($user['id'] ?? 0), 'waive_cancellation_fee');
            $bd_cp_m = static fn ($v): string => $bd_cp_cur . ' ' . number_format((float)$v, 2);
            $bd_cp_kept = round((float)($booking['cancellation_retained_amount'] ?? 0), 2);
        ?>
            <div class="booking-status-alert booking-status-alert--info bd-arrangement" id="bd-cancel-policy">
                <strong><i class="fas fa-file-contract"></i> Cancellation policy (locked at booking, v<?php echo (int)$bd_cp_snap['policy_version']; ?>)</strong>
                <span class="bd-arrangement__help"><?php echo nl2br(htmlspecialchars($bd_cp_snap['text'], ENT_QUOTES)); ?></span>
                <span class="bd-arrangement__help">This booking keeps the policy it was made under, even if the hotel's policy changes later. Fees are a % of the whole stay as it stands when cancelled (booked rate x nights, incl. VAT and tourism levy).</span>
                <?php if ($bd_cp_on): ?>
                    <span class="bd-arrangement__help"><strong>If cancelled now<?php echo !empty($bd_cp['group']) ? ' (this room only)' : ''; ?>:</strong>
                        <?php echo htmlspecialchars($bd_cp['single']['tier_label'] . '. Fee: ' . ($bd_cp_single_fee > BALANCE_TOLERANCE ? $bd_cp['single']['fee_text'] : 'none')
                            . '. Paid ' . $bd_cp_m($bd_cp['single']['paid']) . '; ' . ((float)$bd_cp['single']['credit'] > BALANCE_TOLERANCE ? 'kept as guest credit ' . $bd_cp_m($bd_cp['single']['credit']) : 'refund ' . $bd_cp_m($bd_cp['single']['refund'])) . '.', ENT_QUOTES); ?></span>
                    <?php if (!empty($bd_cp['group'])): ?>
                        <span class="bd-arrangement__help"><strong>If the whole group (<?php echo (int)$bd_cp['group']['count']; ?> rooms) is cancelled now:</strong>
                            <?php echo htmlspecialchars('fee ' . $bd_cp_m($bd_cp_group_fee) . ' in total; paid ' . $bd_cp_m($bd_cp['group']['paid']) . '; '
                                . ((float)$bd_cp['group']['credit'] > BALANCE_TOLERANCE ? 'kept as guest credit ' . $bd_cp_m($bd_cp['group']['credit']) : 'refund ' . $bd_cp_m($bd_cp['group']['refund'])) . '.', ENT_QUOTES); ?></span>
                    <?php endif; ?>
                    <?php if ($bd_cp_canov && $bd_cp_single_fee > BALANCE_TOLERANCE): ?>
                        <label class="bd-arrangement__note">
                            <span>Lower the fee for "<?php echo !empty($bd_cp['group']) ? 'Cancel This Room Only' : 'Cancel Booking'; ?>" to (optional, 0 to <?php echo htmlspecialchars($bd_cp_m($bd_cp_single_fee)); ?>)</span>
                            <input type="number" name="fee_override" form="bdCancelSingleForm" min="0" max="<?php echo htmlspecialchars(number_format($bd_cp_single_fee, 2, '.', ''), ENT_QUOTES); ?>" step="0.01" placeholder="Leave empty to charge the fee">
                        </label>
                        <label class="bd-arrangement__note">
                            <span>Reason for lowering it (required when lowered; kept in the booking history)</span>
                            <input type="text" name="fee_override_reason" form="bdCancelSingleForm" maxlength="300" placeholder="e.g. Manager agreed - regular guest">
                        </label>
                    <?php endif; ?>
                    <?php if ($bd_cp_canov && !empty($bd_cp['group']) && $bd_cp_group_fee > BALANCE_TOLERANCE): ?>
                        <label class="bd-arrangement__note">
                            <span>Lower the fee for "Cancel Whole Group" to (optional, % of each room's own stay, 0 to <?php echo htmlspecialchars(rh_cancel_policy_pct_label($bd_cp['group']['max_pct'])); ?>; never more than a room's fee)</span>
                            <input type="number" name="fee_override_pct" form="bdCancelGroupForm" min="0" max="<?php echo htmlspecialchars((string)$bd_cp['group']['max_pct'], ENT_QUOTES); ?>" step="0.01" placeholder="Leave empty to charge the fees">
                        </label>
                        <label class="bd-arrangement__note">
                            <span>Reason for lowering the group fee (required when lowered; kept in the booking history)</span>
                            <input type="text" name="fee_override_reason" form="bdCancelGroupForm" maxlength="300" placeholder="e.g. Manager agreed - event moved">
                        </label>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ((string)$booking['status'] === 'cancelled' && $bd_cp_kept > BALANCE_TOLERANCE && !$bd_deleted): ?>
                    <span class="bd-arrangement__help"><strong>Cancellation fee kept:</strong> <?php echo htmlspecialchars($bd_cp_m($bd_cp_kept)); ?></span>
                    <?php if ($bd_cp_canov): ?>
                        <form method="POST" class="bd-arrangement" style="margin:0;padding:0;border:0;background:none;">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES); ?>">
                            <input type="hidden" name="lower_cancel_fee" value="1">
                            <label class="bd-arrangement__note">
                                <span>New fee (0 waives it; at most <?php echo htmlspecialchars($bd_cp_m($bd_cp_kept)); ?>). The difference becomes credit owed back to the guest: refund it or issue a credit note.</span>
                                <input type="number" name="new_fee" min="0" max="<?php echo htmlspecialchars(number_format($bd_cp_kept, 2, '.', ''), ENT_QUOTES); ?>" step="0.01" required>
                            </label>
                            <label class="bd-arrangement__note">
                                <span>Reason (required; kept in the booking history)</span>
                                <input type="text" name="fee_reason" maxlength="300" required placeholder="e.g. Guest rebooked for next month">
                            </label>
                            <button type="submit" class="action-btn confirm"><i class="fas fa-hand-holding-dollar"></i> Lower the fee</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php
        // A clean bookings row for the "how this total is worked out" popup: the page query above joins payments, whose
        // vat_rate / vat_amount columns would otherwise replace the booking's own.
        $bd_row_fresh = $booking;
        try {
            $bdFresh = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
            $bdFresh->execute([(int)$booking['id']]);
            $bd_row_fresh = $bdFresh->fetch(PDO::FETCH_ASSOC) ?: $booking;
        } catch (Throwable $e) {
            $bd_row_fresh = $booking;
        }
        // The rate this room was BOOKED at × its nights (never today's room price), from the clean row above.
        // today_text (staff only) is set when today's price for this room differs from the booked rate.
        $bd_rate = rh_booked_rate_line(
            $bd_row_fresh,
            rh_room_today_price_lookup($pdo, $bd_row_fresh)['price'],
            ['currency' => $currency_symbol, 'room_name' => (string)($booking['room_name'] ?? '')]
        );
        // A cancelled / no-show / expired booking: the rate is shown for reference only, never as money owed.
        $bd_rate_closed = in_array((string)($booking['status'] ?? ''), ['cancelled', 'no-show', 'expired'], true);
        $bd_rate_label = $bd_rate_closed ? 'Was booked at' : 'Room booked at';
        // Room base line (owner 2026-11-26): nights x the room's own rate a night, without VAT or levy, from the same
        // stored figures. Shown only when they give the room base this panel shows (to the cent per night), so the
        // words never disagree with the amount.
        $bd_base_nights_text = '';
        if (!$bd_is_cancelled) {
            $bd_net = rh_booking_room_net($bd_row_fresh);
            $bd_net_n = $bd_net['nights'];
            if ($bd_net_n > 0 && $bd_net['room'] > BALANCE_TOLERANCE
                && abs(($bd_net['room'] + $bd_net['child']) - $bd_room_base) <= BALANCE_TOLERANCE * max(1, $bd_net_n)) {
                $bd_base_nights_text = $bd_net_n . ' night' . ($bd_net_n === 1 ? '' : 's') . ' × ' . $currency_symbol . number_format($bd_net['room'] / $bd_net_n, 2)
                    . ($bd_net['child'] > BALANCE_TOLERANCE ? ' + child charge ' . $currency_symbol . number_format($bd_net['child'], 2) : '');
            }
        }
        ?>
        <!-- Group booking notice -->
        <?php if (!empty($group_bookings)): ?>
        <div class="bd-group-notice">
            <i class="fas fa-layer-group"></i>
            <span class="bd-group-notice__title">
                <?php
                // A cancelled lead hands the group's documents to the next active room (rh_booking_group_doc_lead).
                $bd_grp_lead = rh_booking_group_effective_lead($pdo, (int)$booking['id']);
                $bd_grp_refs = [(int)$booking['id'] => (string)($booking['booking_reference'] ?? '')];
                foreach ($group_bookings as $gb) {
                    $bd_grp_refs[(int)$gb['id']] = (string)($gb['booking_reference'] ?? '');
                }
                if ($bd_grp_lead !== $primary_id_for_group && isset($bd_grp_refs[$bd_grp_lead], $bd_grp_refs[$primary_id_for_group])) {
                    if ((int)$booking['id'] === $primary_id_for_group) {
                        echo htmlspecialchars('Cancelled lead room — the group is now led by ' . $bd_grp_refs[$bd_grp_lead] . ' (its invoice is built from that room)');
                    } elseif ((int)$booking['id'] === $bd_grp_lead) {
                        echo htmlspecialchars('Group lead — group of ' . (count($group_bookings) + 1) . ' rooms (took over from the cancelled lead ' . $bd_grp_refs[$primary_id_for_group] . ')');
                    } else {
                        echo htmlspecialchars('Secondary room in a group booking led by ' . $bd_grp_refs[$bd_grp_lead]);
                    }
                } else {
                    echo !empty($booking['primary_booking_id']) ? 'Secondary room in a group booking' : 'Primary booking — group of ' . (count($group_bookings) + 1) . ' rooms';
                }
                ?>
            </span>
            <span class="bd-group-notice__label">Linked rooms:</span>
            <?php foreach ($group_bookings as $gb): ?>
            <a href="booking-details.php?id=<?php echo (int)$gb['id']; ?>" class="bd-group-notice__link">
                <i class="fas fa-door-open"></i>
                <?php echo htmlspecialchars($gb['room_name']); ?><span data-who-notice="<?php echo (int)$gb['id']; ?>"><?php echo trim((string)($gb['room_guest_name'] ?? '')) !== '' ? ' (' . htmlspecialchars((string)$gb['room_guest_name']) . ')' : ''; ?></span> &mdash; <strong><?php echo htmlspecialchars($gb['booking_reference']); ?></strong>
            </a>
            <?php endforeach; ?>
        </div>
        <?php
        // Group rooms table (group bookings plan A4, owner 2026-11-17): every room of the group, every status (a deleted
        // room is left out), each room's figures exactly as its own page shows them (getBookingFolioSummary). The group
        // totals are the sum over ALL rooms, never only the rows on this page of the table. This is the page's only
        // group total (the old "Group total" line is replaced by Billed here).
        require_once __DIR__ . '/../includes/group-room-table.php';
        require_once __DIR__ . '/../includes/booking-group-ops.php'; // G4: rh_group_can_join (who may be the primary room)
        $bd_grp = rh_group_room_table($pdo, (int)$booking['id'], (string)$currency_symbol);
        $bd_go_on = !empty($bd_perm_edit) && !empty($bd_grp['rows']) && count($bd_grp['rows']) > 1; // R3 / R6 group actions
        $bd_grp_t = $bd_grp['totals'];
        // A5: "Use this credit for the rooms that owe" on a room in credit while another open room owes (refund_payment).
        $bd_gc_owing = [];
        foreach ($bd_grp['rows'] as $gr) {
            if ($gr['owed'] > BALANCE_TOLERANCE && !in_array(strtolower((string)$gr['status']), ['cancelled', 'no-show', 'expired'], true)) {
                $bd_gc_owing[] = (int)$gr['id'];
            }
        }
        $bd_gc_on = !empty($bd_gc_owing) && count($bd_grp['rows']) > 1 && hasPermission((int)($user['id'] ?? 0), 'refund_payment');
        $bd_m = static function (float $v) use ($currency_symbol): string {
            return htmlspecialchars((string)$currency_symbol) . ' ' . number_format($v, 2);
        };
        // Group tables show the currency once, in the column header; the cells hold the plain figure (display only).
        $bd_cur = htmlspecialchars((string)$currency_symbol);
        $bd_n = static function (float $v): string {
            return number_format($v, 2);
        };
        $bd_d = static function (string $ymd): string {
            return $ymd !== '' ? htmlspecialchars(date('j M Y', strtotime($ymd))) : '&mdash;';
        };
        $bd_grp_help = [
            'billed' => "What the room is billed: the stay at its booked rate plus any extras on its bill (VAT and levy included). A cancelled room bills only what it kept. The same figure as Total on that room's own page.",
            'paid' => "Money received for the room, less any money paid back or moved to a credit note. The same figure as Paid on that room's own page.",
            'refunds' => 'Money paid back out to the payer for this room (completed or in progress). Money moved to a credit note is not counted here: it is already taken off Paid.',
            'credit' => 'Paid above what the room is billed, held for the payer. Empty when the room is not in credit.',
            'owed' => "What is still to be paid on the room: Billed less Paid, never below zero. The same figure as Balance due on that room's own page.",
            'rate' => 'The nightly rate the room was booked at (VAT and levy included) times its nights. Never today\'s price.',
            'net' => 'Owed by all rooms less the credit held on any room. "Use this credit for the rooms that owe" moves a room\'s credit to the rooms that owe by a credit note; this figure stays the same.',
        ];
        ?>
        <?php
        $bd_grp_net_txt = $bd_grp_t['net'] < -BALANCE_TOLERANCE
            ? $bd_m(abs($bd_grp_t['net'])) . ' in credit'
            : $bd_m(max(0.0, $bd_grp_t['net'])) . ' owed';
        ?>
        <?php /* Foldable (owner 2026-11-18): open by default; each viewer's last choice is remembered in this browser. */ ?>
        <details class="bd-group-rooms" id="bdGroupRooms" open>
            <summary class="bd-group-rooms__summary">
                <h3 id="bdGroupRoomsTitle" class="bd-group-rooms__title">
                    <i class="fas fa-layer-group" aria-hidden="true"></i> Rooms in this group (<?php echo (int)$bd_grp_t['rooms']; ?>)
                    <i class="help" data-tip="Every room booked together under this group, whatever its status (checked out, no-show, cancelled). Each row shows that room's own figures; open a row to see its booking. Click the title to fold or unfold this section.">?</i>
                </h3>
                <span class="bd-group-rooms__peek">Group: <?php echo $bd_grp_net_txt; ?></span>
                <i class="fas fa-chevron-down bd-group-rooms__chev" aria-hidden="true"></i>
            </summary>
            <p class="rh-group-split-help">Each row is one room. Billed, Paid, Refunds, Credit and Owed are that room's own figures, the same as on its page. The last row adds up every room.</p>
            <div class="rh-group-split-wrap bd-group-rooms__wrap">
                <table class="rh-group-split bd-group-rooms__table">
                    <thead>
                        <tr>
                            <th scope="col">Room <i class="help" data-tip="The room type and room number, the guest staying in it and its booking reference. Who's staying: set or clear the name of who sleeps in that room (empty shows the lead booker).">?</i></th>
                            <th scope="col">Dates <i class="help" data-tip="Check-in to check-out. The check-out day is not a night. Change dates opens that room's own Adjust Stay Dates (before check-out) or Correct Stay Dates (after check-out); you see the new bill before anything is saved.">?</i></th>
                            <th scope="col" class="bd-group-rooms__th-wrap">Rate &times; <span class="bd-group-rooms__nw">nights <i class="help" data-tip="<?php echo htmlspecialchars($bd_grp_help['rate']); ?>">?</i></span></th>
                            <th scope="col">Status <i class="help" data-tip="Where the room's booking is now.">?</i></th>
                            <th scope="col" class="num">Billed <span class="bd-group-rooms__nw">(<?php echo $bd_cur; ?>) <i class="help" data-tip="<?php echo htmlspecialchars($bd_grp_help['billed']); ?>">?</i></span></th>
                            <th scope="col" class="num">Paid <span class="bd-group-rooms__nw">(<?php echo $bd_cur; ?>) <i class="help" data-tip="<?php echo htmlspecialchars($bd_grp_help['paid']); ?>">?</i></span></th>
                            <th scope="col" class="num">Refunds <span class="bd-group-rooms__nw">(<?php echo $bd_cur; ?>) <i class="help" data-tip="<?php echo htmlspecialchars($bd_grp_help['refunds']); ?>">?</i></span></th>
                            <th scope="col" class="num">Credit <span class="bd-group-rooms__nw">(<?php echo $bd_cur; ?>) <i class="help" data-tip="<?php echo htmlspecialchars($bd_grp_help['credit']); ?>">?</i></span></th>
                            <th scope="col" class="num">Owed <span class="bd-group-rooms__nw">(<?php echo $bd_cur; ?>) <i class="help" data-tip="<?php echo htmlspecialchars($bd_grp_help['owed']); ?>">?</i></span></th>
                            <?php if ($bd_go_on): ?>
                            <th scope="col">Group <i class="help" data-tip="Make primary: that room becomes the group's lead (contact, documents, folio); the group invoice number stays the same. Remove: the room becomes an individual booking with its own payments, balance and invoice; you can also move part of the group payment to it. You see what changes before anything is saved.">?</i></th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bd_grp['rows'] as $gr):
                            $gr_cur = (int)$gr['id'] === (int)$booking['id'];
                            // G2: the date path this room's own page would offer this user (rows never include a deleted room).
                            $gr_dates = rh_group_row_date_path((string)$gr['status'], false, $bd_perm_edit, $bd_perm_correct);
                        ?>
                        <tr<?php echo $gr_cur ? ' class="is-current" aria-current="true"' : ''; ?>>
                            <td data-label="Room" class="bd-group-rooms__td-act">
                                <div class="bd-group-rooms__cell">
                                <a class="bd-group-rooms__link" href="booking-details.php?id=<?php echo (int)$gr['id']; ?>">
                                    <span class="rh-group-split-room"><?php echo htmlspecialchars($gr['room']); ?><?php echo $gr['room_number'] !== '' ? ' ' . htmlspecialchars($gr['room_number']) : ''; ?></span>
                                    <small data-who-name="<?php echo (int)$gr['id']; ?>"<?php echo $gr['guest'] === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($gr['guest']); ?></small>
                                    <small class="bd-group-rooms__ref"><?php echo htmlspecialchars($gr['ref']); ?><?php echo $gr['is_root'] ? ' <span class="bd-group-rooms__badge">Lead</span>' : ''; ?></small>
                                </a>
                                <?php if ($bd_perm_edit): /* G3: "Who's staying" (optional name on this room), any status, never a deleted room */ ?>
                                <div class="bd-group-rooms__who" data-who="<?php echo (int)$gr['id']; ?>">
                                    <button type="button" class="btn-secondary btn-sm bd-group-rooms__act" data-who-edit aria-expanded="false" aria-controls="bdWho<?php echo (int)$gr['id']; ?>" aria-label="<?php echo htmlspecialchars("Who's staying in " . $gr['ref']); ?>"><i class="fas fa-user-pen" aria-hidden="true"></i> Who's staying</button>
                                    <div class="bd-group-rooms__who-panel" id="bdWho<?php echo (int)$gr['id']; ?>" data-who-panel hidden>
                                        <label for="bdWhoIn<?php echo (int)$gr['id']; ?>">Who's staying in this room <small>(optional)</small>
                                            <i class="help" data-tip="The name(s) of the guest(s) sleeping in this room, for example &quot;Mr &amp; Mrs Banda&quot;. Shown in this table, on housekeeping, the calendar and the room's invoice lines. Leave it empty to show the lead booker's name. At most 150 characters. Saved in the room's History.">?</i>
                                        </label>
                                        <input type="text" id="bdWhoIn<?php echo (int)$gr['id']; ?>" maxlength="150" autocomplete="off" value="<?php echo htmlspecialchars((string)$gr['room_guest_name']); ?>" placeholder="Not set: the lead booker's name shows">
                                        <div class="bd-group-rooms__who-row">
                                            <button type="button" class="btn-primary btn-sm" data-who-save>Save</button>
                                            <button type="button" class="btn-secondary btn-sm" data-who-cancel>Cancel</button>
                                        </div>
                                    </div>
                                    <small class="bd-group-rooms__who-msg" data-who-msg role="status" aria-live="polite"></small>
                                </div>
                                <?php endif; ?>
                                </div>
                            </td>
                            <td data-label="Dates" class="bd-group-rooms__td-act"><div class="bd-group-rooms__cell"><span class="bd-group-rooms__cell-info"><span class="bd-group-rooms__nw"><?php echo $bd_d($gr['check_in']); ?> &ndash;</span> <span class="bd-group-rooms__nw"><?php echo $bd_d($gr['check_out']); ?></span></span>
                                <?php if ($gr_dates['path'] !== ''): /* G2: that room's own existing path (Adjust / Correct Stay Dates) */ ?>
                                <div class="bd-group-rooms__dates-act">
                                    <?php if ($gr_cur): ?>
                                    <button type="button" class="btn-secondary btn-sm bd-group-rooms__act" onclick="<?php echo $gr_dates['path'] === 'correct' ? 'openStayCorrectModal()' : 'openDateAdjustModal()'; ?>" title="<?php echo htmlspecialchars($gr_dates['label']); ?>"><i class="fas fa-calendar-alt" aria-hidden="true"></i> Change dates</button>
                                    <?php else: ?>
                                    <a class="btn-secondary btn-sm bd-group-rooms__act" href="booking-details.php?id=<?php echo (int)$gr['id']; ?>&amp;open=dates&amp;from=<?php echo (int)$booking['id']; ?>" title="<?php echo htmlspecialchars('Opens ' . $gr['ref'] . ' with ' . $gr_dates['label']); ?>" aria-label="<?php echo htmlspecialchars('Change dates for ' . $gr['ref']); ?>"><i class="fas fa-calendar-alt" aria-hidden="true"></i> Change dates</a>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                            </div></td>
                            <td data-label="Rate x nights"><?php
                                if ($gr['rate_compact'] === '') { echo '&mdash;'; }
                                else {
                                    // Display only: the rate on one line, "x N nights" on the next (never more than two lines).
                                    $gr_rate_txt = (string)$gr['rate_compact'];
                                    if ((string)$currency_symbol !== '' && strpos($gr_rate_txt, (string)$currency_symbol) === 0) { $gr_rate_txt = ltrim(substr($gr_rate_txt, strlen((string)$currency_symbol))); }
                                    $gr_rate_parts = explode(' × ', $gr_rate_txt, 2);
                                    $gr_rate_tail = ($gr['nights'] === 1 ? ' night' : ' nights');
                                    if (count($gr_rate_parts) === 2) {
                                        echo '<span><span class="bd-group-rooms__nw">' . htmlspecialchars($gr_rate_parts[0]) . '</span> <span class="bd-group-rooms__nw">&times; ' . htmlspecialchars($gr_rate_parts[1]) . $gr_rate_tail . '</span></span>';
                                    } else {
                                        echo '<span class="bd-group-rooms__nw">' . htmlspecialchars($gr_rate_txt) . $gr_rate_tail . '</span>';
                                    }
                                }
                            ?></td>
                            <td data-label="Status"><?php echo htmlspecialchars(ucwords(str_replace(['-', '_'], ' ', $gr['status']))); ?></td>
                            <td data-label="Billed (<?php echo $bd_cur; ?>)" class="num"><?php echo $bd_n($gr['billed']); ?></td>
                            <td data-label="Paid (<?php echo $bd_cur; ?>)" class="num"><?php echo $bd_n($gr['paid']); ?></td>
                            <td data-label="Refunds (<?php echo $bd_cur; ?>)" class="num"><?php echo $gr['refunds'] > BALANCE_TOLERANCE ? $bd_n($gr['refunds']) : '&mdash;'; ?><?php if ($gr['credit_note_refunds'] > BALANCE_TOLERANCE): ?> <i class="help" data-tip="<?php echo htmlspecialchars($bd_m($gr['credit_note_refunds']) . ' of this room\'s payments was moved to a credit note (not paid out, so not counted here).'); ?>">?</i><?php endif; ?></td>
                            <td data-label="Credit (<?php echo $bd_cur; ?>)" class="num"><?php echo $gr['credit'] > BALANCE_TOLERANCE ? $bd_n($gr['credit']) : '&mdash;'; ?><?php
                                if ($bd_gc_on && $gr['credit'] > BALANCE_TOLERANCE && array_diff($bd_gc_owing, [(int)$gr['id']])): ?>
                                <span class="bd-group-rooms__credit-use"><button type="button" class="btn-secondary btn-sm" data-group-credit="<?php echo (int)$gr['id']; ?>">Use this credit for the rooms that owe</button>
                                <i class="help" data-tip="Pays the other rooms that still owe from this room's credit, split by what each owes. One credit note is issued on this room and used on those rooms; no payment or receipt changes. Cancelled and no-show rooms are left out. You see every room's figures before anything is saved.">?</i></span>
                                <?php endif; ?></td>
                            <td data-label="Owed (<?php echo $bd_cur; ?>)" class="num"><?php echo $bd_n($gr['owed']); ?></td>
                            <?php if ($bd_go_on): ?>
                            <td data-label="Group" class="bd-group-rooms__ops"><div class="bd-group-rooms__ops-stack">
                                <?php if (!$gr['is_root'] && rh_group_can_join(['status' => (string)$gr['status'], 'amount_due' => 0], true)['ok']): /* G4: never a no-show / cancelled / expired room */ ?>
                                <button type="button" class="btn-secondary btn-sm bd-group-rooms__act" data-group-op="make_primary" data-target="<?php echo (int)$gr['id']; ?>">Make primary</button>
                                <?php endif; ?>
                                <button type="button" class="btn-secondary btn-sm bd-group-rooms__act" data-group-op="remove" data-target="<?php echo (int)$gr['id']; ?>">Remove</button>
                            </div></td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <?php /* Group totals: every room of the group added together (rh_group_room_table totals, never only the rows shown). */ ?>
                        <tr class="bd-group-rooms__total">
                            <th scope="row" colspan="4" data-label="Group total">All <?php echo (int)$bd_grp_t['rooms']; ?> rooms <i class="help" data-tip="Every room of the group added together, whatever its status.">?</i></th>
                            <td data-label="Billed (<?php echo $bd_cur; ?>)" class="num"><?php echo $bd_n($bd_grp_t['billed']); ?></td>
                            <td data-label="Paid (<?php echo $bd_cur; ?>)" class="num"><?php echo $bd_n($bd_grp_t['paid']); ?></td>
                            <td data-label="Refunds (<?php echo $bd_cur; ?>)" class="num"><?php echo $bd_n($bd_grp_t['refunds']); ?></td>
                            <td data-label="Credit (<?php echo $bd_cur; ?>)" class="num"><?php echo $bd_n($bd_grp_t['credit']); ?></td>
                            <td data-label="Owed (<?php echo $bd_cur; ?>)" class="num"><?php echo $bd_n($bd_grp_t['owed']); ?></td>
                            <?php if ($bd_go_on): ?><td class="bd-group-rooms__total-pad" aria-hidden="true"></td><?php endif; ?>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="bd-group-rooms__net">Net position: <strong><?php echo $bd_grp_net_txt; ?></strong> <i class="help" data-tip="<?php echo htmlspecialchars($bd_grp_help['net']); ?>">?</i></p>
            <?php
            // Group payments (owner 2026-12-04, display only): one row per payment as it was taken, split per room, with
            // its receipts; rows that do not count toward Paid are shown greyed. Read-only (includes/group-payments-list.php).
            require_once __DIR__ . '/../includes/group-payments-list.php';
            $bd_gpl = rh_group_payments_list($pdo, (int)$booking['id'], (string)$currency_symbol, $bd_grp['rows']);
            $bd_gpl_back = 0.0; // paid back out or moved to a credit note: already taken off the table's Paid
            $bd_gpl_ids = [];
            foreach ($bd_grp['rows'] as $bd_gpl_r) {
                $bd_gpl_back += (float)$bd_gpl_r['refunds'] + (float)$bd_gpl_r['credit_note_refunds'];
                $bd_gpl_ids[] = (int)$bd_gpl_r['id'];
            }
            // Refunds or credit notes on the group (paid back, moved to credit, an overpay note, credit used): the total
            // below is then not the same as the rooms table's Paid, so its "?" says where that money is.
            $bd_gpl_cn = false;
            foreach ($bd_gpl['rows'] as $bd_gpl_x) {
                if ($bd_gpl_x['kind'] === 'credit_note') { $bd_gpl_cn = true; }
            }
            if (!$bd_gpl_cn && $bd_gpl_ids) {
                try {
                    $bd_gpl_q = $pdo->prepare("SELECT 1 FROM credit_notes WHERE booking_type = 'room' AND booking_id IN ("
                        . implode(',', array_fill(0, count($bd_gpl_ids), '?')) . ') LIMIT 1');
                    $bd_gpl_q->execute($bd_gpl_ids);
                    $bd_gpl_cn = (bool)$bd_gpl_q->fetchColumn();
                } catch (Throwable $e) { $bd_gpl_cn = false; }
            }
            $bd_gpl_refund_note = $bd_gpl_back > BALANCE_TOLERANCE || $bd_gpl_cn;
            $bd_gpl_rcpt_total = 0.0; // money on the counted lines that carry a receipt
            foreach ($bd_gpl['rows'] as $bd_gpl_x) {
                if (!$bd_gpl_x['counted']) continue;
                foreach ($bd_gpl_x['legs'] as $bd_gpl_l) {
                    if ($bd_gpl_l['receipt'] !== '') { $bd_gpl_rcpt_total += (float)$bd_gpl_l['amount']; }
                }
            }
            $bd_gpl_room = static function (array $l): string {
                return htmlspecialchars(trim($l['room'] . ($l['ref'] !== '' ? ' (' . $l['ref'] . ')' : '')));
            };
            ?>
            <p class="bd-group-rooms__receipts">Receipts issued:
                <?php if ($bd_gpl['receipts']): ?>
                <?php $bd_gpl_rn = count($bd_gpl['receipts']); echo htmlspecialchars(implode(', ', $bd_gpl['receipts'])); ?> (<?php echo $bd_gpl_rn; ?> receipt<?php echo $bd_gpl_rn === 1 ? '' : 's'; ?>, <?php echo $bd_m($bd_gpl_rcpt_total); ?>)
                <?php else: ?>none<?php endif; ?>
                <i class="help" data-tip="The receipt numbers of every counted payment of this group, all rooms: how many there are and the money they cover. A whole-group payment has one receipt per room.">?</i>
            </p>
            <?php if ($bd_gpl['uncounted_open']):
                $bd_gpl_n = count($bd_gpl['uncounted_open']);
                $bd_gpl_parts = [];
                foreach ($bd_gpl['uncounted_open'] as $u) {
                    $bd_gpl_parts[] = $bd_m($u['amount']) . ' ' . htmlspecialchars($u['status']) . ' on ' . $bd_gpl_room($u['legs'][0]);
                }
            ?>
            <p class="bd-group-rooms__warn" role="status"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                <?php echo $bd_gpl_n; ?> entr<?php echo $bd_gpl_n === 1 ? 'y' : 'ies'; ?> not counted: <?php echo implode('; ', $bd_gpl_parts); ?>
                <i class="help" data-tip="A payment entered on a room of this group that is not part of what has been paid (for example still pending). It is not in Paid, Owed or the total below. Confirm it or cancel it from the room's payments.">?</i>
            </p>
            <?php endif; ?>

            <h4 class="bd-group-pays__title" id="bdGroupPaysTitle">Group payments (<?php echo count($bd_gpl['rows']); ?>)
                <i class="help" data-tip="Every payment for the rooms of this group, one row per payment as it was taken. A whole-group payment is one row, with how it was split per room and each room's receipt. A payment taken for one room only is its own row. Greyed rows are not counted.">?</i>
            </h4>
            <?php if (!$bd_gpl['rows']): ?>
            <p class="rh-group-split-help">No payments recorded for this group yet.</p>
            <?php else: ?>
            <div class="rh-group-split-wrap bd-group-rooms__wrap">
                <table class="rh-group-split bd-group-rooms__table bd-group-pays__table" aria-labelledby="bdGroupPaysTitle">
                    <thead>
                        <tr>
                            <th scope="col">Date <i class="help" data-tip="The payment date entered on the payment.">?</i></th>
                            <th scope="col">Method <i class="help" data-tip="How the money was paid. Credit note: credit already held was used, no new money came in.">?</i></th>
                            <th scope="col" class="num">Amount <span class="bd-group-rooms__nw">(<?php echo $bd_cur; ?>) <i class="help" data-tip="The whole payment: for a whole-group payment, all the rooms' shares added together (VAT and levy included).">?</i></span></th>
                            <th scope="col">Split per room <span class="bd-group-rooms__nw">(<?php echo $bd_cur; ?>) <i class="help" data-tip="Which rooms the payment went to and how much each room got. Each share is that room's own payment line.">?</i></span></th>
                            <th scope="col">Receipts <i class="help" data-tip="The receipt number of each room's share. A payment that is not counted has no receipt.">?</i></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bd_gpl['rows'] as $gp): ?>
                        <tr<?php echo $gp['counted'] ? '' : ' class="is-not-counted"'; ?>>
                            <td data-label="Date"><?php echo $bd_d($gp['date']); ?></td>
                            <td data-label="Method"><?php echo htmlspecialchars($gp['method']); ?><?php if ($gp['kind'] === 'credit_note' && $gp['credit_note_number'] !== ''): ?> <small><?php echo htmlspecialchars($gp['credit_note_number']); ?> used</small><?php endif; ?></td>
                            <td data-label="Amount (<?php echo $bd_cur; ?>)" class="num"><span class="bd-group-pays__amt"><?php echo $bd_n((float)$gp['amount']); ?></span></td>
                            <td data-label="Split per room (<?php echo $bd_cur; ?>)" class="bd-group-pays__split-td"><div class="bd-group-pays__split">
                                <?php if (!$gp['counted']): ?>
                                <span class="bd-group-pays__nc"><?php echo htmlspecialchars($gp['not_counted_text']); ?></span>
                                <small><?php echo $bd_gpl_room($gp['legs'][0]); ?></small>
                                <?php else: ?>
                                <ul class="bd-group-pays__legs">
                                    <?php foreach ($gp['legs'] as $l): ?>
                                    <li class="bd-group-pays__leg"><span class="bd-group-pays__leg-room"><?php echo $bd_gpl_room($l); ?></span><strong class="bd-group-pays__leg-amt"><?php echo $bd_n((float)$l['amount']); ?></strong></li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php if ($gp['kind'] === 'group' && $gp['note_amount'] !== null && abs($gp['note_amount'] - $gp['amount']) > BALANCE_TOLERANCE): ?>
                                <small>Recorded as <?php echo $bd_m((float)$gp['note_amount']); ?> for the whole group; the shares above are what is on this group's rooms now.</small>
                                <?php endif; ?>
                                <?php endif; ?>
                            </div></td>
                            <td data-label="Receipts"><?php echo $gp['receipts'] ? htmlspecialchars(implode(', ', $gp['receipts'])) : '&mdash;'; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="bd-group-rooms__total">
                            <th scope="row" colspan="2" data-label="Total received">Total received <i class="help" data-tip="<?php echo htmlspecialchars($bd_gpl_refund_note
                                ? 'All counted payments above added together. Refunds and credit notes are not taken off here: they are in the Refunds and Credit columns of the rooms table above, whose Paid is what is left.'
                                : 'All counted payments above added together. The same as Paid for all rooms in the table above. Not-counted rows are left out.'); ?>">?</i></th>
                            <td data-label="Amount (<?php echo $bd_cur; ?>)" class="num"><?php echo $bd_n((float)$bd_gpl['total_received']); ?></td>
                            <td colspan="2" class="bd-group-rooms__total-pad" aria-hidden="true"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <?php endif; ?>
        </details>
        <script>
        // Remember this viewer's fold choice for the group rooms section (browser only; the page works without it).
        (function () {
            var d = document.getElementById('bdGroupRooms');
            if (!d) return;
            var key = 'rh.bd.groupRoomsOpen';
            // A help "?" in the title shows its tip; it never folds the section.
            d.querySelector('summary').addEventListener('click', function (e) { if (e.target.closest('.help')) e.preventDefault(); });
            try { if (window.localStorage.getItem(key) === '0') d.open = false; } catch (e) {}
            d.addEventListener('toggle', function () {
                try { window.localStorage.setItem(key, d.open ? '1' : '0'); } catch (e) {}
            });
        })();
        </script>
        <?php if ($bd_perm_edit): ?>
        <script>
        // G3 "Who's staying": save one room's optional name from the group table (JSON, CSRF, edit_booking).
        (function () {
            var bookingId = <?php echo (int)$booking_id; ?>;
            var csrf = <?php echo json_encode((string)$csrf_token); ?>;
            document.querySelectorAll('[data-who]').forEach(function (box) {
                var id = parseInt(box.getAttribute('data-who'), 10);
                var btn = box.querySelector('[data-who-edit]');
                var panel = box.querySelector('[data-who-panel]');
                var input = panel.querySelector('input');
                var saveBtn = panel.querySelector('[data-who-save]');
                var msg = box.querySelector('[data-who-msg]');
                var saved = input.value;
                function say(text, isError) { msg.textContent = text || ''; msg.classList.toggle('is-error', !!isError); }
                function toggle(open) {
                    panel.hidden = !open;
                    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
                    if (open) { input.value = saved; say(''); input.focus(); }
                }
                function save() {
                    if (saveBtn.disabled) return;
                    saveBtn.disabled = true;
                    say('Saving...');
                    var fd = new FormData();
                    fd.append('action', 'group_room_guest_save');
                    fd.append('csrf_token', csrf);
                    fd.append('target_id', String(id));
                    fd.append('room_guest_name', input.value);
                    fetch('booking-details.php?id=' + bookingId, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                        .then(function (r) { return r.json().catch(function () { return { success: false, message: 'Unexpected reply (' + r.status + '). Reload the page and try again.' }; }); })
                        .catch(function () { return { success: false, message: 'No connection. Nothing was changed.' }; })
                        .then(function (res) {
                            saveBtn.disabled = false;
                            if (!res || !res.success) { say((res && res.message) || 'Nothing was changed.', true); return; }
                            saved = res.value || '';
                            input.value = saved;
                            document.querySelectorAll('[data-who-name="' + id + '"]').forEach(function (el) { el.textContent = res.display || ''; el.hidden = !res.display; });
                            document.querySelectorAll('[data-who-notice="' + id + '"]').forEach(function (el) { el.textContent = saved ? ' (' + saved + ')' : ''; });
                            toggle(false);
                            say(res.message || 'Saved.');
                            // This page's own header shows the name too: load it again so it matches.
                            if (res.changed && id === bookingId) { window.location.href = 'booking-details.php?id=' + bookingId; }
                        });
                }
                btn.addEventListener('click', function () { toggle(panel.hidden); });
                panel.querySelector('[data-who-cancel]').addEventListener('click', function () { toggle(false); btn.focus(); });
                saveBtn.addEventListener('click', save);
                input.addEventListener('keydown', function (e) {
                    if (e.key === 'Enter') { e.preventDefault(); save(); }
                    if (e.key === 'Escape') { toggle(false); btn.focus(); }
                });
            });
        })();
        </script>
        <?php endif; ?>
        <?php if ($bd_go_on || $bd_gc_on): ?>
        <!-- Group table actions (R3 / R6, A5 credit move, D-R6 move on remove): review, then confirm. Inside the page
             container so in-place navigation keeps it. -->
        <div class="modal-overlay" id="groupOpModal" role="dialog" aria-modal="true" aria-labelledby="groupOpTitle">
            <div class="modal-content">
                <div class="modal-header">
                    <h3 id="groupOpTitle">Group</h3>
                    <button type="button" class="modal-close" aria-label="Close" data-group-op-close>&times;</button>
                </div>
                <div class="modal-body">
                    <p class="bd-sc-note" style="margin-top:0;">Check what changes. Nothing is saved until you confirm.</p>
                    <div class="bd-sc-review"><dl id="groupOpLines"></dl></div>
                    <div id="groupOpMove" class="bd-group-op-move" hidden>
                        <label for="groupOpMoveAmt">Move part of the group payment to this room
                            <i class="help" data-tip="Optional. Money the other rooms have paid moves to this room, so it leaves with its share paid. It is taken first from any room's credit, then in proportion to what each room paid, by a credit note from each room that gives. No payment or receipt changes. At most what this room owes and what the other rooms paid. Leave 0 to move nothing.">?</i>
                        </label>
                        <div class="bd-group-op-move__row">
                            <input type="number" id="groupOpMoveAmt" min="0" step="0.01" value="0" inputmode="decimal">
                            <button type="button" class="btn-secondary btn-sm" id="groupOpMoveReview">Review with this amount</button>
                        </div>
                        <small id="groupOpMoveMax" class="bd-group-op-move__max"></small>
                    </div>
                    <fieldset id="groupOpPayLater" class="rh-choices" hidden>
                        <legend>Check in now, pay later
                            <i class="help" data-tip="This room checks in now and pays later because its group does. Once it leaves the group it no longer gets that from the group. Choose one.">?</i>
                        </legend>
                        <label class="rh-choice"><input type="radio" name="group_op_pay_later" value="keep"> <span>Keep pay later for this room<small>The group's pay-later switch and note are copied onto this room.</small></span></label>
                        <label class="rh-choice"><input type="radio" name="group_op_pay_later" value="drop"> <span>Drop it - this room pays on its own<small>Normal check-in payment rules apply to this room.</small></span></label>
                    </fieldset>
                    <p id="groupOpError" class="bd-group-op-error" role="alert" style="color:#b42318;font-weight:600;" hidden></p>
                </div>
                <div class="modal-actions modal-footer">
                    <button type="button" class="btn-secondary" data-group-op-close>Close</button>
                    <button type="button" class="btn-primary" id="groupOpConfirm" disabled>Confirm</button>
                </div>
            </div>
        </div>
        <script>
        (function () {
            var modal = document.getElementById('groupOpModal');
            if (!modal) return;
            var bookingId = <?php echo (int)$booking_id; ?>;
            var csrf = <?php echo json_encode((string)$csrf_token); ?>;
            var current = null;
            var lines = document.getElementById('groupOpLines');
            var err = document.getElementById('groupOpError');
            var confirmBtn = document.getElementById('groupOpConfirm');
            var moveBox = document.getElementById('groupOpMove');
            var moveAmt = document.getElementById('groupOpMoveAmt');
            var moveMax = document.getElementById('groupOpMoveMax');
            var titleEl = document.getElementById('groupOpTitle');
            var payLaterBox = document.getElementById('groupOpPayLater');
            function payLaterPick() {
                var c = payLaterBox.querySelector('input[name="group_op_pay_later"]:checked');
                return c ? c.value : '';
            }
            function showError(m) { err.textContent = m || ''; err.hidden = !m; }
            function post(action, data) {
                var fd = new FormData();
                fd.append('action', action);
                fd.append('csrf_token', csrf);
                Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
                return fetch('booking-details.php?id=' + bookingId, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(function (r) { return r.json().catch(function () { return { success: false, message: 'Unexpected reply (' + r.status + '). Reload the page and try again.' }; }); })
                    .catch(function () { return { success: false, message: 'No connection. Nothing was changed.' }; });
            }
            function payload() {
                if (current.kind === 'credit') return { source_id: String(current.target) };
                var d = { op: current.op, target_id: String(current.target) };
                if (current.op === 'remove') {
                    d.move_amount = current.moveAmount;
                    if (current.moveState) d.move_state = current.moveState;
                    if (!payLaterBox.hidden && payLaterPick()) d.pay_later = payLaterPick();
                }
                return d;
            }
            function close() { modal.classList.remove('active'); current = null; }
            function review() {
                var ref = current;
                lines.innerHTML = '';
                showError('');
                confirmBtn.disabled = true;
                ref.state = '';
                ref.moveState = '';
                payLaterBox.hidden = true;
                post(ref.kind === 'credit' ? 'group_credit_preview' : 'group_op_preview', payload()).then(function (res) {
                    if (current !== ref) return;
                    if (!res || !res.success) { showError((res && res.message) || 'Could not check this change.'); return; }
                    ref.state = res.state;
                    titleEl.textContent = res.title;
                    (res.lines || []).forEach(function (l) {
                        var dt = document.createElement('dt'); dt.textContent = l[0];
                        var dd = document.createElement('dd'); dd.textContent = l[1];
                        lines.appendChild(dt); lines.appendChild(dd);
                    });
                    if (ref.op === 'remove' && res.move) {
                        ref.moveState = res.move.state;
                        if (res.move.can || res.move.amount > 0) {
                            moveBox.hidden = false;
                            moveAmt.max = String(res.move.max);
                            moveMax.textContent = 'At most ' + Number(res.move.max).toFixed(2) + '. Change the amount, then review again before you confirm.';
                        }
                    }
                    if (ref.op === 'remove' && res.pay_later) payLaterBox.hidden = false;
                    confirmBtn.textContent = res.button || 'Confirm';
                    confirmBtn.disabled = false;
                });
            }
            function open(next, title) {
                current = next;
                moveBox.hidden = true;
                moveAmt.value = '0';
                moveMax.textContent = '';
                payLaterBox.hidden = true;
                payLaterBox.querySelectorAll('input[type="radio"]').forEach(function (r) { r.checked = false; });
                confirmBtn.textContent = 'Confirm';
                titleEl.textContent = title;
                modal.classList.add('active');
                review();
            }
            modal.querySelectorAll('[data-group-op-close]').forEach(function (b) { b.addEventListener('click', close); });
            document.querySelectorAll('[data-group-op]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var op = btn.getAttribute('data-group-op');
                    open({ kind: 'op', op: op, target: parseInt(btn.getAttribute('data-target'), 10), state: '', moveAmount: '0', moveState: '' },
                        op === 'remove' ? 'Remove from group' : 'Make primary room');
                });
            });
            document.querySelectorAll('[data-group-credit]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    open({ kind: 'credit', op: '', target: parseInt(btn.getAttribute('data-group-credit'), 10), state: '' }, 'Use this credit for the rooms that owe');
                });
            });
            // A changed amount must be reviewed again before it can be confirmed.
            moveAmt.addEventListener('input', function () { if (current) { confirmBtn.disabled = true; showError(''); } });
            payLaterBox.addEventListener('change', function () { showError(''); });
            document.getElementById('groupOpMoveReview').addEventListener('click', function () {
                if (!current || current.op !== 'remove') return;
                current.moveAmount = (moveAmt.value || '0').trim();
                review();
            });
            confirmBtn.addEventListener('click', function () {
                if (!current || !current.state) return;
                if (current.op === 'remove' && !payLaterBox.hidden && !payLaterPick()) {
                    showError('Choose whether this room keeps pay later or pays on its own.');
                    return;
                }
                confirmBtn.disabled = true;
                var data = payload();
                data.state = current.state;
                post(current.kind === 'credit' ? 'group_credit_apply' : 'group_op_apply', data).then(function (res) {
                    if (!res || !res.success) { showError((res && res.message) || 'Nothing was changed.'); return; }
                    window.location.href = res.reload || ('booking-details.php?id=' + bookingId);
                });
            });
        })();
        </script>
        <?php endif; ?>
        <?php endif; ?>

        <?php
        // Payment status from the same Paid / Balance due / Credit figures as the strip beside it (step 8i,
        // includes/booking-pay-state.php): never "Paid" while a balance is owed.
        $bd_pay_state = rh_booking_pay_state([
            'amount_paid' => $folio_amount_paid,
            'amount_due' => $folio_balance_due,
            'credit_balance' => $folio_credit_balance,
            'status' => $booking['status'] ?? '',
            'payment_status' => $booking['payment_status'] ?? '',
        ], ['currency' => $currency_symbol]);
        $bd_pay_class = $bd_pay_state['class'];
        $bd_pay_label = $bd_pay_state['label'];
        $bd_has_credit = $folio_credit_balance > BALANCE_TOLERANCE;
        $bd_has_due = !$bd_has_credit && $folio_balance_due > BALANCE_TOLERANCE;
        $bd_info_btn = rh_booking_total_info_btn($bd_row_fresh, [
            'currency' => $currency_symbol,
            'folio' => is_array($folio_summary) && !isset($folio_summary['error'])
                ? array_merge($folio_summary, ['credit' => $folio_credit_balance])
                : null,
        ]);
        // Paid "i" (owner 2026-11-25): when the guest paid, each payment / refund with its date and amount. Only when
        // the Paid figure comes from the folio summary, so the list reads the same rows and adds up to it.
        $bd_paid_btn = '';
        if (is_array($folio_summary) && !isset($folio_summary['error']) && isset($folio_summary['amount_paid'])) {
            require_once __DIR__ . '/includes/booking-paid-breakdown.php';
            $bd_paid_btn = rh_booking_paid_info_btn($pdo, (int)$booking_id, (float)$folio_amount_paid, (string)$currency_symbol);
        }
        ?>

        <!-- Summary strip -->
        <div class="rh-strip" role="group" aria-label="Booking financial summary">
            <div class="rh-strip__cell">
                <span class="rh-strip__label">Folio total</span>
                <strong class="rh-strip__value"><?php echo $currency_symbol; ?><?php echo number_format($folio_total_amount, 2); ?></strong><?php echo $bd_info_btn; ?>
            </div>
            <?php if ($bd_rate['ok']): ?>
            <div class="rh-strip__cell" title="<?php echo htmlspecialchars($bd_rate_label . ' ' . $bd_rate['text'] . ($bd_rate['today_text'] !== '' && !$bd_rate_closed ? '. ' . $bd_rate['today_text'] : ''), ENT_QUOTES); ?>">
                <span class="rh-strip__label"><?php echo htmlspecialchars($bd_rate_label); ?></span>
                <strong class="rh-strip__value"><?php echo htmlspecialchars($bd_rate['compact']); ?></strong>
                <small class="bd-muted">room rate a night &times; nights<?php echo $bd_rate_closed ? ', for reference' : ''; ?></small>
            </div>
            <?php endif; ?>
            <div class="rh-strip__cell">
                <span class="rh-strip__label">Paid</span>
                <strong class="rh-strip__value"><?php echo $currency_symbol; ?><?php echo number_format($folio_amount_paid, 2); ?></strong><?php echo $bd_paid_btn; ?>
            </div>
            <?php if ($bd_has_credit): ?>
            <div class="rh-strip__cell bd-strip__cell--balance is-credit">
                <span class="rh-strip__label">Credit owed to guest</span>
                <strong class="rh-strip__value"><?php echo $currency_symbol; ?><?php echo number_format($folio_credit_balance, 2); ?></strong>
            </div>
            <?php else: ?>
            <div class="rh-strip__cell bd-strip__cell--balance <?php echo $bd_has_due ? 'is-due' : 'is-settled'; ?>">
                <span class="rh-strip__label">Balance due</span>
                <strong class="rh-strip__value <?php echo $bd_has_due ? 'rh-strip__value--alert' : 'rh-strip__value--ok'; ?>"><?php echo $currency_symbol; ?><?php echo number_format($folio_balance_due, 2); ?></strong>
            </div>
            <?php endif; ?>
            <div class="rh-strip__cell">
                <span class="rh-strip__label">Payment status</span>
                <span class="rh-pill rh-pill--<?php echo $bd_pay_class; ?>" title="<?php echo htmlspecialchars($bd_pay_state['help'], ENT_QUOTES); ?>"><?php echo htmlspecialchars($bd_pay_label); ?></span>
            </div>
            <div class="rh-strip__cell">
                <span class="rh-strip__label">Room status</span>
                <strong class="rh-strip__value bd-strip__value--text"><?php echo htmlspecialchars($room_status_label); ?></strong>
            </div>
        </div>

        <div class="rh-layout">

            <!-- LEFT: check-in, stay, folio, payment, invoices -->
            <div>

                <?php
                // Check-in (owner 2026-11-27): where the guest is now, then every check-in, cancelled check-in and check-out
                // with when and who (admin/includes/booking-status-info.php, loaded with the activity timeline above).
                $bd_ci_state = rh_checkin_state((string)$booking['status']);
                $bd_ci_steps = $bd_checkin_log ?? [];
                $bd_ci_no_in = in_array((string)$booking['status'], ['checked-in', 'checked-out'], true) && rh_checkin_last_in($bd_ci_steps) === null;
                ?>
                <section class="rh-panel bd-checkin" id="check-in" aria-labelledby="bdCheckinTitle">
                    <div class="rh-panel__head">
                        <h2 class="rh-panel__title" id="bdCheckinTitle">Check-in
                            <i class="help" data-tip="Where the guest is now (from the booking status), then every check-in, cancelled check-in and check-out of this booking, oldest first. The time is when staff recorded the step in the system (hotel time); the name is the staff member signed in at the time. From the booking's activity log and audit log.">?</i>
                        </h2>
                        <span class="rh-pill rh-pill--<?php echo htmlspecialchars($bd_ci_state['class']); ?>"><?php echo htmlspecialchars($bd_ci_state['label']); ?></span>
                    </div>
                    <?php if ($bd_ci_no_in): ?>
                        <p class="rh-empty">Check-in time not recorded: no check-in log entry for this booking.</p>
                    <?php endif; ?>
                    <?php if ($bd_ci_steps): ?>
                        <ol class="bd-checkin__log">
                            <?php foreach ($bd_ci_steps as $bd_ci_step): $bd_ci_words = rh_checkin_step_words($bd_ci_step); ?>
                                <li class="bd-checkin__step bd-checkin__step--<?php echo htmlspecialchars((string)$bd_ci_step['kind']); ?>">
                                    <strong class="bd-checkin__what"><?php echo htmlspecialchars($bd_ci_words['what']); ?></strong>
                                    <span class="bd-checkin__when"><?php echo htmlspecialchars($bd_ci_words['when']); ?></span>
                                    <span class="bd-checkin__who"><?php echo htmlspecialchars($bd_ci_words['who']); ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    <?php elseif (!$bd_ci_no_in): ?>
                        <p class="rh-empty">No check-in recorded.</p>
                    <?php endif; ?>
                </section>

                <section class="rh-panel" id="stay-details">
                    <div class="rh-panel__head">
                        <h2 class="rh-panel__title">Stay details</h2>
                    </div>
                    <table class="rh-kv no-auto-pagination">
                        <tbody>
                            <tr>
                                <th scope="row">Guest name</th>
                                <td><?php echo htmlspecialchars($booking['guest_name']); ?></td>
                            </tr>
                            <?php if (trim((string)($booking['room_guest_name'] ?? '')) !== ''): ?>
                            <tr>
                                <th scope="row">Guest name for this room</th>
                                <td><?php echo htmlspecialchars((string)$booking['room_guest_name']); ?></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <th scope="row">Email</th>
                                <td>
                                    <span class="bd-kv__text"><?php echo htmlspecialchars($booking['guest_email']); ?></span>
                                    <a href="mailto:<?php echo htmlspecialchars($booking['guest_email']); ?>" class="rh-mini-link email"><i class="fas fa-envelope"></i> Email</a>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">Phone</th>
                                <td>
                                    <span class="bd-kv__text"><?php echo htmlspecialchars($booking['guest_phone']); ?></span>
                                    <a href="tel:<?php echo htmlspecialchars($booking['guest_phone']); ?>" class="rh-mini-link phone"><i class="fas fa-phone"></i> Call</a>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">Country</th>
                                <td><?php echo htmlspecialchars($booking['guest_country'] ?: 'N/A'); ?></td>
                            </tr>
                            <tr>
                                <th scope="row">Guests</th>
                                <td>
                                    <?php echo $adult_guests; ?> adult<?php echo $adult_guests === 1 ? '' : 's'; ?><?php if ($child_guests > 0): ?>, <?php echo $child_guests; ?> child<?php echo $child_guests === 1 ? '' : 'ren'; ?><?php endif; ?>
                                    <span class="bd-muted">(<?php echo (int) $booking['number_of_guests']; ?> total)</span>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">Check-in</th>
                                <td><?php echo date('D, M j, Y', strtotime($booking['check_in_date'])); ?></td>
                            </tr>
                            <tr>
                                <th scope="row">Check-out</th>
                                <td><?php echo date('D, M j, Y', strtotime($booking['check_out_date'])); ?></td>
                            </tr>
                            <tr>
                                <th scope="row">Nights</th>
                                <td><?php echo (int) $booking['number_of_nights']; ?></td>
                            </tr>
                            <tr>
                                <th scope="row">Room type</th>
                                <td><?php echo htmlspecialchars($booking['room_name']); ?></td>
                            </tr>
                            <?php if (!empty($booking['rate_plan_label'])): ?>
                            <tr>
                                <th scope="row">Rate plan</th>
                                <td><?php echo htmlspecialchars($booking['rate_plan_label']); ?><?php if ((float)($booking['rate_plan_discount'] ?? 0) > 0): ?> &mdash; -<?php echo $currency_symbol; ?><?php echo number_format((float) $booking['rate_plan_discount'], 2); ?>/night<?php elseif ((float)($booking['rate_plan_discount'] ?? 0) < -BALANCE_TOLERANCE): ?> &mdash; surcharge +<?php echo $currency_symbol; ?><?php echo number_format(-(float) $booking['rate_plan_discount'], 2); ?>/night (already in the room rate)<?php endif; ?></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <th scope="row"><?php echo $bd_rate['ok'] ? 'Booked rate' : 'Rate / night'; ?></th>
                                <td>
                                    <?php if ($bd_rate['ok']): ?>
                                        <?php echo htmlspecialchars($bd_rate['text']); ?>
                                        <br><small class="bd-muted">The room rate a night when this booking was made &times; its nights<?php echo $bd_rate_closed ? ' (booking ' . htmlspecialchars(str_replace('-', ' ', (string)$booking['status'])) . ': for reference, not an amount owed)' : ''; ?>.</small>
                                        <?php if ($bd_rate['today_text'] !== '' && !$bd_rate_closed): ?>
                                            <br><small class="bd-muted"><?php echo htmlspecialchars($bd_rate['today_text']); ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <?php echo $currency_symbol; ?><?php echo number_format((float) $booking['price_per_night'], 0); ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">Assigned room</th>
                                <td>
                                    <?php if ($bookingRoomLabel !== ''): ?>
                                        <span class="bd-kv__text"><i class="fas fa-door-open bd-kv__icon"></i> <?php echo htmlspecialchars($bookingRoomLabel); ?><?php if ($booking['individual_room_floor']): ?> <span class="bd-muted">(floor <?php echo htmlspecialchars($booking['individual_room_floor']); ?>)</span><?php endif; ?></span>
                                    <?php else: ?>
                                        <span class="bd-muted">No specific room assigned yet</span>
                                    <?php endif; ?>
                                    <?php if ($booking['status'] == 'confirmed'): ?>
                                        <a href="bookings.php?action=assign-room&booking_id=<?php echo $booking_id; ?>" class="rh-mini-link"><i class="fas fa-key"></i> <?php echo $bookingRoomLabel !== '' ? 'Change' : 'Assign'; ?></a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">Special requests</th>
                                <td>
                                    <?php if ($booking['special_requests']): ?>
                                        <span class="bd-kv__requests"><?php echo nl2br(htmlspecialchars($booking['special_requests'])); ?></span>
                                    <?php else: ?>
                                        <span class="bd-muted">None</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </section>

                <!-- Folio + payment breakdown (refreshed in place after charges are added or voided) -->
                <div id="folio" class="bd-folio-wrap">
                    <section class="rh-panel folio-card">
                        <div class="rh-panel__head">
                            <h2 class="rh-panel__title">Folio / Charges</h2>
                            <div class="rh-panel__actions folio-actions">
                                <?php if ($bPerms['can_add_charge']): ?>
                                    <button class="folio-btn primary" onclick="openAddChargeModal()" data-help="Add Charge|Add a manual line item to this guest's folio — e.g. minibar, damages, or a service fee — with a custom description and amount.">
                                        <i class="fas fa-plus"></i> Add Charge
                                    </button>
                                    <button class="folio-btn secondary" onclick="openMenuModal()">
                                        <i class="fas fa-utensils"></i> Add Menu Item
                                    </button>
                                <?php else: ?>
                                    <span class="folio-locked-msg">
                                        <i class="fas fa-lock"></i>
                                        <?php echo htmlspecialchars($bPerms['can_add_charge_reason']); ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php
                        // Filter out voided charges for active display
                        $active_charges = array_filter($folio_charges, function ($c) {
                            return !$c['voided'];
                        });
                        ?>

                        <?php if (!empty($active_charges)): ?>
                            <div class="bd-table-wrap">
                            <table class="folio-table">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Type</th>
                                        <th>Description</th>
                                        <th class="num">Qty</th>
                                        <th class="num">Unit Price</th>
                                        <th class="num">VAT</th>
                                        <th class="num">Line Total</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($folio_charges as $charge): ?>
                                        <tr class="<?php echo $charge['voided'] ? 'voided' : ''; ?>">
                                            <td class="nowrap">
                                                <?php echo date('M j, Y', strtotime($charge['posted_at'])); ?>
                                            </td>
                                            <td>
                                                <span class="charge-type <?php echo $charge['charge_type']; ?>">
                                                    <?php echo htmlspecialchars($charge['charge_type']); ?>
                                                </span>
                                                <?php if ($charge['voided']): ?>
                                                    <span class="void-badge"><i class="fas fa-ban"></i> Voided</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php echo htmlspecialchars(rh_charge_display_desc($charge['description'] ?? '')); ?>
                                                <?php if ($charge['voided'] && $charge['void_reason']): ?>
                                                    <br><small class="void-reason">Reason: <?php echo htmlspecialchars($charge['void_reason']); ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td class="num"><?php echo number_format($charge['quantity'], 0); ?></td>
                                            <td class="num"><?php echo $currency_symbol; ?><?php echo number_format($charge['unit_price'], 2); ?></td>
                                            <td class="num"><?php echo $charge['vat_rate'] > 0 ? number_format($charge['vat_amount'], 2) : '-'; ?></td>
                                            <td class="num strong"><?php echo $currency_symbol; ?><?php echo number_format($charge['line_total'], 2); ?></td>
                                            <td>
                                                <?php if (!$charge['voided'] && $bPerms['can_void_charge']): ?>
                                                    <button class="void-charge-btn" onclick="openVoidChargeModal(<?php echo $charge['id']; ?>, '<?php echo htmlspecialchars(rh_charge_display_desc($charge['description'] ?? ''), ENT_QUOTES); ?>')">
                                                        <i class="fas fa-ban"></i> Void
                                                    </button>
                                                <?php elseif (!$charge['voided']): ?>
                                                    <span class="void-charge-btn void-charge-btn--locked" title="<?php echo htmlspecialchars($bPerms['can_void_charge_reason']); ?>">
                                                        <i class="fas fa-lock"></i> Locked
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            </div>
                        <?php else: ?>
                            <p class="rh-empty">No folio charges yet. Use Add Charge or Add Menu Item.</p>
                        <?php endif; ?>
                    </section>

                    <section class="rh-panel bd-payment">
                        <div class="rh-panel__head">
                            <h2 class="rh-panel__title">Payment breakdown</h2>
                            <span class="rh-pill rh-pill--<?php echo $bd_pay_class; ?>" title="<?php echo htmlspecialchars($bd_pay_state['help'], ENT_QUOTES); ?>"><?php echo htmlspecialchars($bd_pay_label); ?></span>
                        </div>

                        <div class="payment-tax-breakdown">
                            <div class="payment-tax-row payment-tax-row--sub">
                                <?php if ($bd_is_cancelled): ?>
                                <span>Room (amount kept on cancellation, excl. VAT and levy)<br><small class="bd-muted">only this part of the stay is billed; taxed like a room night</small></span>
                                <?php else: ?>
                                <span>Room base (excl. VAT and levy)<br><?php if ($bd_base_nights_text !== ''): ?><small class="bd-muted bd-base-nights"><?php echo htmlspecialchars($bd_base_nights_text); ?></small><br><?php endif; ?><small class="bd-muted">the stay (and any child charge) without VAT or levy<?php echo $bd_pkg_rows ? '; packages listed below' : ''; ?></small></span>
                                <?php endif; ?>
                                <strong class="bd-amt"><?php echo $currency_symbol; ?><?php echo number_format($bd_room_base, 2); ?></strong>
                            </div>
                            <?php if (!$bd_is_cancelled && $bd_plan_label !== '' && $bd_plan_pd > 0): ?>
                                <div class="payment-tax-row payment-tax-row--sub">
                                    <span><?php echo htmlspecialchars($bd_plan_label); ?> discount<br><small class="bd-muted">already taken off the room base above, not subtracted again</small></span>
                                    <strong class="bd-muted bd-amt">-<?php echo $currency_symbol; ?><?php echo number_format($bd_plan_total, 2); ?></strong>
                                </div>
                            <?php elseif (!$bd_is_cancelled && $bd_plan_label !== '' && $bd_plan_pd < -BALANCE_TOLERANCE): ?>
                                <div class="payment-tax-row payment-tax-row--sub">
                                    <span><?php echo htmlspecialchars($bd_plan_label); ?> surcharge<br><small class="bd-muted">already in the room base above, not added again</small></span>
                                    <strong class="bd-muted bd-amt">+<?php echo $currency_symbol; ?><?php echo number_format($bd_plan_total, 2); ?></strong>
                                </div>
                            <?php endif; ?>
                            <?php foreach ($bd_pkg_rows as $bp_row): ?>
                                <div class="payment-tax-row payment-tax-row--sub">
                                    <span><?php echo htmlspecialchars($bp_row['name']); ?> (excl. VAT)</span>
                                    <strong class="bd-amt"><?php echo $currency_symbol; ?><?php echo number_format($bp_row['net'], 2); ?></strong>
                                </div>
                            <?php endforeach; ?>
                            <div class="payment-tax-row payment-tax-row--sub">
                                <span>Extras (excl. VAT<?php echo $bd_extras_levy > 0 ? ' and levy' : ''; ?>)<br><small class="bd-muted">folio charges; their VAT is in the VAT row<?php echo $bd_extras_levy > 0 ? ', the levy of a no-show or unused-nights charge in the levy row' : ''; ?></small></span>
                                <strong class="bd-amt"><?php echo $currency_symbol; ?><?php echo number_format($bd_extras_net, 2); ?></strong>
                            </div>
                            <div class="payment-tax-row">
                                <span>Subtotal (excl. VAT and levy)<br><small class="bd-muted">the rows above added up</small></span>
                                <strong class="bd-amt"><?php echo $currency_symbol; ?><?php echo number_format($bd_subtotal, 2); ?></strong>
                            </div>
                            <?php if ($bd_levy_row > 0): ?>
                                <div class="payment-tax-row">
                                    <span>+ Tourism Levy<?php echo $booking_levy_percent > 0 ? ' (' . number_format($booking_levy_percent, 2) . '%)' : ''; ?><br><small class="bd-muted"><?php echo $bd_extras_levy > 0 ? 'on the room and on no-show / unused-nights charges (taxed like a room night)' : 'on the room, not on packages or extras'; ?></small></span>
                                    <strong class="bd-amt"><?php echo $currency_symbol; ?><?php echo number_format($bd_levy_row, 2); ?></strong>
                                </div>
                            <?php endif; ?>
                            <div class="payment-tax-row">
                                <span>+ VAT<br><small class="bd-muted">room, packages and extras</small></span>
                                <strong><?php echo $currency_symbol; ?><?php echo number_format($folio_total_vat, 2); ?></strong>
                            </div>
                            <div class="payment-tax-row payment-tax-row--total">
                                <span>Total</span>
                                <strong><?php echo $currency_symbol; ?><?php echo number_format($folio_total_amount, 2); ?><?php echo $bd_info_btn; ?></strong>
                            </div>
                            <?php if ($bd_rate['ok']): ?>
                                <div class="payment-tax-row payment-tax-row--sub">
                                    <span><?php echo htmlspecialchars($bd_rate_label); ?><br><small class="bd-muted">room rate a night &times; nights<?php echo $bd_rate_closed ? ', for reference only' : '; folio extras are added on top'; ?></small></span>
                                    <strong><?php echo htmlspecialchars($bd_rate['text']); ?></strong>
                                </div>
                                <?php if ($bd_rate['today_text'] !== '' && !$bd_rate_closed): ?>
                                    <p class="bd-muted" style="margin:0 0 6px;font-size:12px;"><?php echo htmlspecialchars($bd_rate['today_text']); ?></p>
                                <?php endif; ?>
                            <?php endif; ?>
                            <div class="payment-tax-row">
                                <span>Paid</span>
                                <strong><?php echo $currency_symbol; ?><?php echo number_format($folio_amount_paid, 2); ?><?php echo $bd_paid_btn; ?></strong>
                            </div>
                            <div class="payment-tax-row payment-tax-row--balance <?php echo $bd_has_due ? 'is-due' : 'is-settled'; ?>">
                                <span><?php echo $bd_has_credit ? 'Credit owed to guest' : 'Balance'; ?></span>
                                <strong><?php echo $currency_symbol; ?><?php echo number_format($bd_has_credit ? $folio_credit_balance : $folio_balance_due, 2); ?></strong>
                            </div>
                        </div>

                        <?php if (!$bd_has_due && $folio_amount_paid > $folio_total_amount + BALANCE_TOLERANCE): ?>
                            <?php $overpaid_amount = $folio_amount_paid - $folio_total_amount; ?>
                            <p class="folio-overpay-hint">
                                <i class="fas fa-info-circle"></i>
                                Guest has overpaid by <?php echo $currency_symbol . number_format($overpaid_amount, 2); ?>.
                                <a href="credit-notes.php?booking_id=<?php echo $booking_id; ?>">Issue a credit note</a> to apply the excess.
                            </p>
                        <?php endif; ?>

                        <?php if ($booking['payment_reference']): ?>
                            <p class="payment-reference">
                                <i class="fas fa-receipt"></i> Reference: <?php echo htmlspecialchars($booking['payment_reference']); ?>
                            </p>
                        <?php endif; ?>

                        <?php $bd_expired_hold = (($booking['status'] ?? '') === 'expired') && !bookingLifecycleNoshowFeeTagged($booking); ?>
                        <?php if ($bd_expired_hold && !$bd_has_due): ?>
                            <p class="bd-paid-note"><i class="fas fa-check-circle"></i> Expired before it was confirmed: nothing is owed.</p>
                        <?php elseif ($booking['payment_status'] !== 'paid' && !$bd_has_due): ?>
                            <p class="bd-paid-note"><i class="fas fa-check-circle"></i> Nothing is owed on this booking.</p>
                        <?php elseif ($booking['payment_status'] !== 'paid' && empty($bPerms['can_record_payment'])): /* the save would refuse: say why, no button */ ?>
                            <p class="bd-paid-note"><i class="fas fa-info-circle"></i> <?php echo htmlspecialchars((string)($bPerms['can_record_payment_reason'] ?? '')); ?></p>
                        <?php elseif ($booking['payment_status'] !== 'paid'): ?>
                            <div class="payment-form">
                                <?php if ($bd_perm_pay): /* owner 2026-11-12: full or part payment, never one click */ ?>
                                    <a href="payment-add.php?booking_type=room&amp;booking_id=<?php echo (int)$booking_id; ?>" class="payment-mark-paid-btn" style="text-decoration:none;" title="Enter the amount the guest paid (all or part of the balance) and how they paid">
                                        <i class="fas fa-money-bill-wave"></i> Record payment
                                    </a>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <p class="bd-paid-note"><i class="fas fa-check-circle"></i> Payment received.</p>
                        <?php endif; ?>
                    </section>
                </div><!-- /#folio -->

                <section class="rh-panel invoices-card" id="invoices">
                    <div class="rh-panel__head">
                        <h2 class="rh-panel__title">Invoices</h2>
                        <div class="rh-panel__actions folio-actions">
                            <?php if (!$bPerms['can_generate_invoice'] || !$bPerms['can_send_invoice']): ?>
                                <div class="folio-locked-msg">
                                    <i class="fas fa-lock"></i>
                                    <?php echo htmlspecialchars($bPerms['can_generate_invoice_reason'] ?: $bPerms['can_send_invoice_reason']); ?>
                                </div>
                            <?php else: ?>
                                <form method="POST" data-admin-confirm="Generate an invoice PDF for this booking without sending it?" data-admin-confirm-title="Generate invoice" data-admin-confirm-ok="Generate" data-admin-confirm-icon="fa-file-pdf" data-admin-submit-text="Generating...">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <input type="hidden" name="invoice_action" value="generate_invoice">
                                    <button type="submit" class="folio-btn primary">
                                        <i class="fas fa-file-pdf"></i> Generate Invoice
                                    </button>
                                </form>
                                <?php if ($bd_doc !== 'receipt'): ?>
                                <form method="POST" data-admin-confirm="Send this booking invoice to the guest by email?" data-admin-confirm-title="Send invoice email" data-admin-confirm-ok="Send email" data-admin-confirm-icon="fa-envelope-circle-check" data-admin-submit-text="Sending invoice...">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <input type="hidden" name="invoice_action" value="send_invoice">
                                    <button type="submit" class="folio-btn success">
                                        <i class="fas fa-envelope-circle-check"></i> Send Invoice (balance due)
                                    </button>
                                </form>
                                <?php else: ?>
                                    <button type="button" class="folio-btn success" onclick="rhSendAccountReceipt('room', <?php echo (int) $booking_id; ?>, <?php echo htmlspecialchars(json_encode((string)$booking['booking_reference']), ENT_QUOTES); ?>)">
                                        <i class="fas fa-receipt"></i> Send Receipt
                                    </button>
                                <?php endif; ?>
                                <?php if ($bd_doc !== 'receipt' && function_exists('isWhatsAppEnabled') && isWhatsAppEnabled()): ?>
                                    <form method="POST" data-admin-confirm="Send the invoice link to the guest on WhatsApp? This can use the configured WhatsApp provider." data-admin-confirm-title="Send invoice via WhatsApp" data-admin-confirm-ok="Send WhatsApp" data-admin-confirm-icon="fa-whatsapp" data-admin-submit-text="Sending WhatsApp...">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                        <input type="hidden" name="invoice_action" value="send_invoice_whatsapp">
                                        <button type="submit" class="folio-btn whatsapp">
                                            <i class="fab fa-whatsapp"></i> Send via WhatsApp
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (!empty($existing_invoices)): ?>
                        <ul class="invoice-list">
                            <?php foreach ($existing_invoices as $invoice): ?>
                                <li class="invoice-item">
                                    <div class="invoice-info">
                                        <span class="invoice-number"><i class="fas fa-file-invoice"></i> <?php echo htmlspecialchars($invoice['invoice_number']); ?></span>
                                        <span class="invoice-date">Generated <?php echo htmlspecialchars(rhToUserTime($invoice['created_at'], 'M j, Y \a\t g:i A')); ?></span>
                                        <?php $bdFromQuote = $bd_quote_invoices[trim((string)($invoice['invoice_number'] ?? ''))] ?? ''; ?>
                                        <?php if ($bdFromQuote !== ''): ?>
                                            <span class="invoice-date" title="Converted from this quotation with Convert to invoice on the Quotations page.">Made from quotation <?php echo htmlspecialchars($bdFromQuote); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="invoice-actions">
                                        <?php if (empty($invoice['invoice_path']) && !empty($invoice['quote_download'])): ?>
                                            <a href="<?php echo htmlspecialchars($invoice['quote_download']); ?>" class="invoice-btn view" data-no-spa="1" data-no-admin-loader="1">
                                                <i class="fas fa-download"></i> Download
                                            </a>
                                        <?php endif; ?>
                                        <?php if ($invoice['invoice_path']): ?>
                                            <a href="document-download.php?type=<?php echo !empty($invoice['id']) ? 'invoice&amp;id=' . (int)$invoice['id'] : 'booking_invoice&amp;id=' . (int)$booking_id; ?>" target="_blank" class="invoice-btn view">
                                                <i class="fas fa-eye"></i> View
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="rh-empty">No invoices generated yet.</p>
                    <?php endif; ?>
                </section>
            </div><!-- /.main column -->

            <!-- RIGHT: guest history, notes, activity -->
            <aside class="rh-layout__side">

                <?php if (trim((string)($booking['guest_email'] ?? '')) !== ''): ?>
                <?php $gh_ok = !empty($guest_history['ok']); ?>
                <section class="rh-panel">
                    <div class="rh-panel__head">
                        <h2 class="rh-panel__title">Guest history</h2>
                        <?php if (!$gh_ok): ?>
                            <span class="gh-badge gh-badge--new"><i class="fas fa-circle-exclamation"></i> Could not load</span>
                        <?php elseif ($guest_history['is_returning']): ?>
                            <span class="gh-badge gh-badge--returning" title="Has a checked-out stay before or after this booking"><i class="fas fa-redo-alt"></i> Returning guest</span>
                        <?php else: ?>
                            <span class="gh-badge gh-badge--new" title="No other checked-out stay under this email"><i class="fas fa-star"></i> First stay</span>
                        <?php endif; ?>
                    </div>
                    <dl class="bd-stats">
                        <div><dt>Completed stays<br><small class="bd-muted">checked-out stays under this email, this one included; rooms booked together count once; in-house and upcoming not counted</small></dt><dd><?php echo $gh_ok ? (int) $guest_history['completed_stays'] : '&ndash;'; ?></dd></div>
                        <div><dt>Other bookings<br><small class="bd-muted">every other booking under this email, any status</small></dt><dd><?php echo $gh_ok ? (int) $guest_history['other_bookings'] : '&ndash;'; ?></dd></div>
                        <?php if (is_array($guest_history['money'])): ?>
                        <div><dt>Received<br><small class="bd-muted">money paid in across all their bookings, this one included, less refunds and less money moved to guest credit</small></dt><dd><?php echo htmlspecialchars((string)$currency_symbol) . number_format((float)$guest_history['money']['received'], 0); ?></dd></div>
                        <?php /* Ship M2: Refunded = real payouts only; money moved onto a credit note is its own line (guest credit, not a refund). Received is unchanged. */ ?>
                        <?php if ((float)$guest_history['money']['refunded'] > BALANCE_TOLERANCE): ?>
                        <div><dt>Refunded<br><small class="bd-muted">paid back in cash, bank or mobile money; already taken off Received</small></dt><dd><?php echo htmlspecialchars((string)$currency_symbol) . number_format((float)$guest_history['money']['refunded'], 0); ?></dd></div>
                        <?php endif; ?>
                        <?php if ((float)($guest_history['money']['to_credit'] ?? 0) > BALANCE_TOLERANCE): ?>
                        <div><dt>Moved to guest credit<br><small class="bd-muted">overpayments or store credit moved onto a credit note; not a refund, held for the guest; already taken off Received</small></dt><dd><?php echo htmlspecialchars((string)$currency_symbol) . number_format((float)$guest_history['money']['to_credit'], 0); ?></dd></div>
                        <?php endif; ?>
                        <?php endif; ?>
                    </dl>
                    <?php if (!empty($guest_history['recent_other'])): ?>
                    <div class="gh-past-list">
                        <small class="bd-muted">Latest other bookings (up to 6, newest arrival first)</small>
                        <?php $bd_past_grp = (function_exists('rh_group_info_batch') ? rh_group_info_batch($pdo, array_column($guest_history['recent_other'], 'id')) : []); ?>
                        <?php foreach ($guest_history['recent_other'] as $pb): ?>
                        <div class="gh-past-item">
                            <div>
                                <a href="booking-details.php?id=<?php echo (int)$pb['id']; ?>" class="gh-past-ref"><?php echo htmlspecialchars($pb['booking_reference']); ?></a><?php echo (function_exists('rh_group_icon_for') ? rh_group_icon_for($bd_past_grp, $pb['id']) : ''); ?>
                                <div class="gh-past-dates"><?php echo date('M j, Y', strtotime($pb['check_in_date'])); ?> → <?php echo date('M j, Y', strtotime($pb['check_out_date'])); ?></div>
                            </div>
                            <span class="gh-past-status <?php echo htmlspecialchars(str_replace('-', '_', $pb['status'])); ?>"><?php echo htmlspecialchars(ucfirst(str_replace(['-','_'], ' ', $pb['status']))); ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </section>
                <?php endif; ?>

                <section class="rh-panel notes-card">
                    <div class="rh-panel__head">
                        <h2 class="rh-panel__title">Internal notes</h2>
                    </div>
                    <div class="notes-form">
                        <form method="POST">
                            <textarea name="note_text" placeholder="Add a note about this booking..." required></textarea>
                            <button type="submit" name="add_note">
                                <i class="fas fa-plus"></i> Add Note
                            </button>
                        </form>
                    </div>
                    <div class="notes-list">
                        <?php if (empty($notes)): ?>
                            <p class="rh-empty">No notes yet.</p>
                        <?php else: ?>
                            <?php foreach ($notes as $note): ?>
                                <div class="note-item">
                                    <div class="note-header">
                                        <span class="note-author"><?php echo htmlspecialchars($note['created_by_name'] ?? 'Unknown'); ?></span>
                                        <span class="note-time"><?php echo htmlspecialchars(rhToUserTime($note['created_at'], 'M j, H:i')); ?></span>
                                    </div>
                                    <div class="note-text"><?php echo nl2br(htmlspecialchars($note['note_text'])); ?></div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="rh-panel timeline-card">
                    <div class="rh-panel__head">
                        <h2 class="rh-panel__title">Activity timeline</h2>
                        <button type="button" class="btn btn-secondary btn-sm" data-rh-history="booking:<?php echo (int)$booking_id; ?>" title="Open every step, oldest first, with a Print button">Full history</button>
                    </div>
                    <p class="rh-empty" style="margin:0 0 6px;font-size:0.8rem;">The latest 10 steps, newest first: what happened, who did it and when (hotel time).</p>
                    <div class="timeline-list">
                        <?php if (empty($timeline)): ?>
                            <p class="rh-empty">No activity recorded yet.</p>
                        <?php else: ?>
                            <?php
                            $bd_tl_types = ['created' => 'create', 'payment' => 'payment', 'refund' => 'payment', 'credit_note' => 'payment', 'status' => 'status_change',
                                'cancel' => 'cancellation', 'email' => 'email', 'check_in' => 'check_in', 'check_out' => 'check_out', 'note' => 'note',
                                'price' => 'update', 'room' => 'update', 'edit' => 'update'];
                            foreach (array_slice($timeline, 0, 10) as $event):
                                $bd_tl_type = $bd_tl_types[$event['kind']] ?? 'update';
                                $type_info = formatActionType($bd_tl_type);
                            ?>
                                <div class="timeline-item">
                                    <div class="timeline-icon <?php echo htmlspecialchars($bd_tl_type); ?>">
                                        <i class="fas <?php echo htmlspecialchars($type_info['icon']); ?>"></i>
                                    </div>
                                    <div class="timeline-content">
                                        <div class="timeline-title"><?php echo htmlspecialchars($event['what']); ?></div>
                                        <div class="timeline-meta">
                                            <?php echo htmlspecialchars($event['who']); ?> &middot; <?php echo htmlspecialchars(date('M j, H:i', strtotime($event['at']))); ?>
                                        </div>
                                        <?php if ($event['detail'] !== ''): ?>
                                            <div class="timeline-adjustment-reason" style="white-space:pre-line;"><?php echo htmlspecialchars($event['detail']); ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>
            </aside>
        </div><!-- /.rh-layout -->
    </div>

    <!-- Add Charge Modal -->
    <div class="modal-overlay" id="addChargeModal">
        <div class="modal-content">
            <form method="POST" id="addChargeForm">
                <input type="hidden" name="charge_action" value="add_charge">
            <div class="modal-header">
                <h3><i class="fas fa-plus" style="color: var(--gold, #7E684B);"></i> Add Custom Charge</h3>
                <button type="button" class="modal-close" aria-label="Close" onclick="closeAddChargeModal()">&times;</button>
            </div>
                <div class="modal-body">
                <div class="form-group">
                    <label>Charge Type</label>
                    <select name="charge_type" required>
                        <option value="custom">Custom</option>
                        <option value="service">Service</option>
                        <option value="minibar">Minibar</option>
                        <option value="laundry">Laundry</option>
                        <option value="room_service">Room Service</option>
                        <option value="breakfast">Breakfast</option>
                        <option value="other">Other</option>
                    </select>
                    <small style="display:block; margin-top:6px; color:#856404; font-size:12px;">
                        <i class="fas fa-info-circle"></i> For food/drink items, use the <strong>Add Menu Item</strong> tab instead - that path automatically deducts ingredient stock.
                    </small>
                </div>
                <div class="form-group">
                    <label>Description</label>
                    <input type="text" name="description" placeholder="e.g., Late checkout fee, Airport transfer" required>
                </div>
                <div class="form-group">
                    <label>Quantity</label>
                    <input type="number" name="quantity" value="1" min="0.01" step="0.01" required>
                </div>
                <div class="form-group">
                    <label>Unit Price</label>
                    <input type="number" name="unit_price" placeholder="0.00" min="0" step="0.01" required data-currency="<?php echo htmlspecialchars($currency_symbol, ENT_QUOTES); ?>">
                </div>
                <?php if ($bd_gc['n'] >= 2): ?>
                <!-- Room in a group (owner 2026-11-14): this room, or the whole group (one line on the lead, or split evenly). -->
                <fieldset class="rh-choices" id="gcScope">
                    <legend>Who is this charge for? <small>This room is in a group of <?php echo (int)$bd_gc['n']; ?> rooms.</small></legend>
                    <label class="rh-choice"><input type="radio" name="charge_scope" value="room" checked> <span>This room<small>One line on this room's bill, as usual.</small></span></label>
                    <label class="rh-choice"><input type="radio" name="charge_scope" value="group_line"> <span>Whole group: one line for the group<small>One "Group:" line on the lead room<?php
                        if ($bd_gc['lead']) {
                            echo ' (' . htmlspecialchars(trim(($bd_gc['lead']['room'] !== '' ? $bd_gc['lead']['room'] . ', ' : '') . $bd_gc['lead']['booking_reference']), ENT_QUOTES, 'UTF-8') . ')';
                        }
                    ?>. It prints under the lead on the group invoice and counts in what the group owes.</small></span></label>
                    <label class="rh-choice"><input type="radio" name="charge_scope" value="group_split"> <span>Whole group: split evenly across the rooms<small>One line on each room that can take charges now (<?php echo (int)$bd_gc['can']; ?> of <?php echo (int)$bd_gc['n']; ?>). Cancelled, no-show and checked-out rooms are skipped. Any cent left over goes on the lead room.</small></span></label>
                    <input type="hidden" name="group_sig" id="gcSig" value="">
                    <input type="hidden" name="group_nonce" id="gcNonce" value="">
                </fieldset>
                <div id="gcPreview" class="rh-review-card" hidden aria-live="polite"></div>
                <?php endif; ?>
                </div>
                <div class="modal-actions modal-footer">
                    <div id="addChargeFeedback" class="admin-modal-feedback" style="width:100%;margin-bottom:8px;"></div>
                    <button type="button" class="btn-secondary" onclick="closeAddChargeModal()">Close</button>
                    <button type="submit" id="addChargeSaveBtn" class="btn-primary">Add Charge</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Menu Quick Add Modal -->
    <div class="modal-overlay" id="menuModal">
        <div class="modal-content wide">
            <form method="POST" id="menuForm">
                <input type="hidden" name="charge_action" value="add_menu_item">
                <input type="hidden" name="menu_type" id="menuType" value="food">
                <input type="hidden" name="menu_item_id" id="menuItemId" value="">
                <input type="hidden" name="quantity" id="menuQuantity" value="1">
            <div class="modal-header">
                <h3><i class="fas fa-utensils" style="color: var(--gold, #7E684B);"></i> Add Menu Item to Folio</h3>
                <button type="button" class="modal-close" aria-label="Close" onclick="closeMenuModal()">&times;</button>
            </div>
                <div class="modal-body">
                <div class="tab-nav">
                    <button type="button" class="tab-btn active" onclick="switchMenuTab('food')">Food Menu</button>
                    <button type="button" class="tab-btn" onclick="switchMenuTab('drink')">Drinks</button>
                </div>

                <div id="foodMenuTab" class="tab-content active">
                    <?php if (!empty($food_menu_items)): ?>
                        <?php foreach ($food_menu_items as $category => $items): ?>
                            <div class="menu-category-section">
                                <div class="menu-category-title"><?php echo htmlspecialchars($category); ?></div>
                                <div class="menu-items-grid">
                                    <?php foreach ($items as $item): ?>
                                        <div class="menu-item-card" data-item-id="<?php echo $item['id']; ?>" data-item-price="<?php echo $item['price']; ?>" data-item-name="<?php echo htmlspecialchars($item['item_name'], ENT_QUOTES); ?>" data-menu-type="food" onclick="selectMenuItem(this)">
                                            <div class="menu-item-name"><?php echo htmlspecialchars($item['item_name']); ?></div>
                                            <div class="menu-item-price"><?php echo $currency_symbol; ?><?php echo number_format($item['price'], 2); ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="empty-state" style="padding: 20px;">
                            <i class="fas fa-utensils"></i>
                            <p>No food menu items available</p>
                        </div>
                    <?php endif; ?>
                </div>

                <div id="drinkMenuTab" class="tab-content">
                    <?php if (!empty($drink_menu_items)): ?>
                        <?php foreach ($drink_menu_items as $category => $items): ?>
                            <div class="menu-category-section">
                                <div class="menu-category-title"><?php echo htmlspecialchars($category); ?></div>
                                <div class="menu-items-grid">
                                    <?php foreach ($items as $item): ?>
                                        <div class="menu-item-card" data-item-id="<?php echo $item['id']; ?>" data-item-price="<?php echo $item['price']; ?>" data-item-name="<?php echo htmlspecialchars($item['item_name'], ENT_QUOTES); ?>" data-menu-type="drink" onclick="selectMenuItem(this)">
                                            <div class="menu-item-name"><?php echo htmlspecialchars($item['item_name']); ?></div>
                                            <div class="menu-item-price"><?php echo $currency_symbol; ?><?php echo number_format($item['price'], 2); ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="empty-state" style="padding: 20px;">
                            <i class="fas fa-cocktail"></i>
                            <p>No drink menu items available</p>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="form-group" style="margin-top: 20px;">
                    <label>Quantity</label>
                    <input type="number" id="menuQuantityInput" value="1" min="1" step="1" onchange="updateMenuQuantity()">
                </div>
                </div>
                <div class="modal-actions modal-footer">
                    <div id="menuFolioFeedback" class="admin-modal-feedback" style="width:100%;margin-bottom:8px;"></div>
                    <button type="button" class="btn-secondary" onclick="closeMenuModal()">Close</button>
                    <button type="submit" class="btn-primary" id="menuAddBtn" disabled>Add to Folio</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Void Charge Modal -->
    <div class="modal-overlay" id="voidChargeModal">
        <div class="modal-content">
            <form method="POST" id="voidChargeForm">
                <input type="hidden" name="charge_action" value="void_charge">
                <input type="hidden" name="charge_id" id="voidChargeId" value="">
            <div class="modal-header">
                <h3><i class="fas fa-ban" style="color: #a03030;"></i> Void Charge</h3>
                <button type="button" class="modal-close" aria-label="Close" onclick="closeVoidChargeModal()">&times;</button>
            </div>
                <div class="modal-body">
                <div class="form-group">
                    <label>Charge to Void</label>
                    <input type="text" id="voidChargeDescription" readonly style="background: #f5f5f5;">
                </div>
                <div class="form-group">
                    <label>Reason for Voiding</label>
                    <textarea name="void_reason" placeholder="e.g., Item not consumed, Error in charging, Guest complaint" required></textarea>
                </div>
                </div>
                <div class="modal-actions modal-footer">
                    <div id="voidChargeFeedback" class="admin-modal-feedback" style="width:100%;margin-bottom:8px;"></div>
                    <button type="button" class="btn-secondary" onclick="closeVoidChargeModal()">Close</button>
                    <button type="submit" id="voidChargeSaveBtn" class="btn-danger">Void Charge</button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($bd_can_correct_stay): ?>
    <!-- Correct Stay Dates (checked-out room, group bookings plan A8): review, then confirm -->
    <?php $bd_sc_line = rh_booked_rate_line($booking, null, ['currency' => (string)$currency_symbol]); ?>
    <div class="modal-overlay" id="stayCorrectModal" role="dialog" aria-modal="true" aria-labelledby="stayCorrectTitle">
        <div class="modal-content">
            <form id="stayCorrectForm" novalidate>
            <div class="modal-header">
                <h3 id="stayCorrectTitle"><i class="fas fa-calendar-check" style="color: var(--color-lux-gold, #8F6A35);"></i> Correct Stay Dates</h3>
                <button type="button" class="modal-close" aria-label="Close" onclick="closeStayCorrectModal()">&times;</button>
            </div>
            <div class="modal-body">
                <p class="bd-sc-note" style="margin-top:0;">The guest has checked out. Put in the dates they really stayed. Nothing is saved until you review the figures and confirm.</p>
                <div class="bd-sc-review">
                    <dl>
                        <dt>Booked dates</dt>
                        <dd><?php echo htmlspecialchars(date('j M Y', strtotime((string)$booking['check_in_date'])) . ' – ' . date('j M Y', strtotime((string)$booking['check_out_date']))); ?></dd>
                        <dt>Nights</dt>
                        <dd><?php echo (int)$booking['number_of_nights']; ?></dd>
                        <dt>Booked rate</dt>
                        <dd><?php echo !empty($bd_sc_line['ok']) ? htmlspecialchars((string)$bd_sc_line['text']) : '&mdash;'; ?></dd>
                    </dl>
                </div>
                <div class="form-group">
                    <label for="scNewIn">Check-in date they really arrived *</label>
                    <input type="date" id="scNewIn" name="new_check_in" value="<?php echo htmlspecialchars(substr((string)$booking['check_in_date'], 0, 10)); ?>" max="<?php echo date('Y-m-d'); ?>" required>
                </div>
                <div class="form-group">
                    <label for="scNewOut">Check-out date they really left *</label>
                    <input type="date" id="scNewOut" name="new_check_out" value="<?php echo htmlspecialchars(substr((string)$booking['check_out_date'], 0, 10)); ?>" max="<?php echo date('Y-m-d'); ?>" required>
                </div>
                <div class="form-group" id="scRateGroup" hidden>
                    <label for="scRate">Rate a night for the extra night(s) <i class="help" data-tip="Starts at the rate the room was booked at (VAT and levy included). Change it only if a different rate was agreed; a reason is then required.">?</i></label>
                    <input type="text" inputmode="decimal" id="scRate" name="extra_rate" autocomplete="off">
                </div>
                <div class="form-group" id="scRateReasonGroup" hidden>
                    <label for="scRateReason">Why a different rate? *</label>
                    <input type="text" id="scRateReason" name="rate_reason" maxlength="300" autocomplete="off">
                </div>
                <div class="form-group">
                    <label for="scReason">Reason for the correction *</label>
                    <textarea id="scReason" name="reason" maxlength="300" placeholder="e.g. Guest arrived a day late; guest left a day early" required></textarea>
                </div>

                <div id="scReview" class="bd-sc-review" hidden aria-live="polite">
                    <dl>
                        <dt>Dates</dt><dd id="scRvDates">-</dd>
                        <dt>Nights</dt><dd id="scRvNights">-</dd>
                        <dt>Rate &times; nights</dt><dd id="scRvRate">-</dd>
                        <dt>Bill</dt><dd id="scRvBill">-</dd>
                        <dt>Paid</dt><dd id="scRvPaid">-</dd>
                        <dt class="bd-sc-strong" id="scRvResultLabel">Owed</dt><dd class="bd-sc-strong" id="scRvResult">-</dd>
                        <dt>Invoice</dt><dd id="scRvInvoice">-</dd>
                    </dl>
                    <p class="bd-sc-note" id="scRvPlan" hidden></p>
                    <p class="bd-sc-note">Receipts do not change. End of Day reports for the days concerned will show the corrected nights; copies already sent will be out of date.</p>
                </div>

                <div id="scFee" class="bd-sc-warn" hidden>
                    <p id="scFeeText" style="margin:0 0 0.4rem;"></p>
                    <div id="scFeeEdit" hidden>
                        <div class="form-group" style="margin:0 0 0.4rem;">
                            <label for="scFeeOverride" id="scFeeOverrideLabel">Amount kept (leave empty for the policy amount)</label>
                            <input type="number" min="0" step="0.01" inputmode="decimal" id="scFeeOverride" name="un_fee_override" autocomplete="off">
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label for="scFeeReason">Reason (needed when the amount differs from the policy)</label>
                            <input type="text" id="scFeeReason" name="un_fee_reason" maxlength="300" autocomplete="off">
                        </div>
                    </div>
                </div>

                <div id="scClash" class="bd-sc-warn" hidden>
                    <p id="scClashText" style="margin:0 0 0.4rem;"></p>
                    <label class="bd-sc-choice"><input type="checkbox" id="scClashAck" name="clash_ack" value="1"> I understand, save anyway</label>
                </div>

                <div id="scMoneyBack" class="bd-sc-warn" hidden>
                    <p id="scMoneyBackText" style="margin:0 0 0.4rem;"></p>
                    <label class="bd-sc-choice"><input type="radio" name="money_back_mode" value="refund" id="scModeRefund"> Refund to the original payment(s)</label>
                    <p class="bd-sc-note" id="scRefundNoPerm" hidden style="margin:0 0 0.4rem;">You do not have the refund permission: choose a credit note, or ask someone who can refund.</p>
                    <label class="bd-sc-choice"><input type="radio" name="money_back_mode" value="credit_note" id="scModeCredit"> Credit note</label>
                    <div class="form-group" style="margin:0.4rem 0 0;">
                        <label for="scTyped">Type the amount going back to confirm *</label>
                        <input type="text" inputmode="decimal" id="scTyped" name="money_back_typed" autocomplete="off">
                    </div>
                </div>

                <div id="scError" role="alert" class="bd-sc-warn" style="background:#fef2f2;color:#a03030;" hidden></div>
            </div>
            <div class="modal-actions modal-footer">
                <button type="button" class="btn-secondary" onclick="closeStayCorrectModal()">Close</button>
                <button type="button" class="btn-secondary" id="scReviewBtn">Review</button>
                <button type="submit" class="btn-primary" id="scConfirmBtn" disabled>Confirm Correction</button>
            </div>
            </form>
        </div>
    </div>
    <script>
    (function () {
        var form = document.getElementById('stayCorrectForm');
        if (!form) return;
        var bookingId = <?php echo (int)$booking_id; ?>;
        var csrf = <?php echo json_encode((string)$csrf_token); ?>;
        var cur = <?php echo json_encode((string)$currency_symbol); ?>;
        var reviewed = null;
        function el(id) { return document.getElementById(id); }
        function money(v) {
            var n = Number(v) || 0;
            return cur + ' ' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        function day(s) {
            var p = String(s || '').split('-').map(Number);
            if (p.length !== 3) return s;
            var d = new Date(Date.UTC(p[0], p[1] - 1, p[2]));
            return d.getUTCDate() + ' ' + ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][d.getUTCMonth()] + ' ' + d.getUTCFullYear();
        }
        function showError(msg) {
            var e = el('scError');
            e.textContent = msg || '';
            e.hidden = !msg;
        }
        function invalidate() {
            reviewed = null;
            el('scConfirmBtn').disabled = true;
            el('scReview').hidden = true;
            el('scClash').hidden = true;
            el('scMoneyBack').hidden = true;
        }
        function post(action) {
            var fd = new FormData(form);
            fd.append('action', action);
            fd.append('csrf_token', csrf);
            fd.append('id', String(bookingId));
            if (reviewed && action === 'stay_correction_apply') {
                fd.append('expected_new_bill', String(reviewed.new_bill));
                fd.append('expected_money_back', String(reviewed.money_back));
            }
            return fetch('booking-details.php?id=' + bookingId, {
                method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (r) {
                return r.json().catch(function () { return { success: false, message: 'Unexpected reply (' + r.status + '). Reload the page and try again.' }; });
            });
        }
        function review() {
            showError('');
            invalidate();
            var btn = el('scReviewBtn');
            btn.disabled = true;
            post('preview_stay_correction').then(function (res) {
                btn.disabled = false;
                if (!res || !res.success) { showError((res && res.message) || 'Could not work out the figures.'); return; }
                var q = res.quote;
                reviewed = q;
                el('scRvDates').textContent = day(q.check_in) + ' – ' + day(q.check_out) + '  →  ' + day(q.new_check_in) + ' – ' + day(q.new_check_out);
                el('scRvNights').textContent = q.old_nights + ' → ' + q.new_nights;
                el('scRvRate').textContent = q.rate_line_new;
                el('scRvBill').textContent = money(q.old_bill) + ' → ' + money(q.new_bill);
                el('scRvPaid').textContent = money(q.paid);
                if (q.money_back > 0) {
                    el('scRvResultLabel').textContent = 'Goes back to the payer';
                    el('scRvResult').textContent = money(q.money_back) + ' (owed ' + money(q.old_due) + ' → ' + money(q.new_due) + ')';
                } else {
                    el('scRvResultLabel').textContent = 'Owed';
                    el('scRvResult').textContent = money(q.old_due) + ' → ' + money(q.new_due);
                }
                el('scRvInvoice').textContent = q.invoices && q.invoices.length ? q.invoices.join(', ') + ' (same number, new figures)' : 'None issued';
                el('scRvPlan').textContent = q.plan_note || '';
                el('scRvPlan').hidden = !q.plan_note;
                var un = q.unused || null;
                if (un && un.unused > 0 && un.text) {
                    el('scFeeText').textContent = un.text;
                    el('scFeeEdit').hidden = !un.overridable;
                    if (un.overridable) {
                        el('scFeeOverride').max = Number(un.cap).toFixed(2);
                        el('scFeeOverrideLabel').textContent = 'Amount kept (leave empty for ' + money(un.amount) + '; 0 to ' + money(un.cap) + ')';
                    }
                    el('scFee').hidden = false;
                } else {
                    el('scFee').hidden = true;
                }
                var rateGroup = el('scRateGroup');
                rateGroup.hidden = !(q.extra_nights > 0);
                if (q.extra_nights > 0 && el('scRate').value.trim() === '') el('scRate').value = Number(q.per_night).toFixed(2);
                el('scRateReasonGroup').hidden = !q.rate_changed;
                if (q.clashes && q.clashes.length) {
                    el('scClashText').textContent = 'This room had another booking on the added night(s): ' + q.clashes.map(function (c) {
                        return c.ref + ' (' + (c.guest || 'guest') + ', ' + day(c.check_in) + ' – ' + day(c.check_out) + ')';
                    }).join('; ') + '. Check the room really was free before saving.';
                    el('scClashAck').checked = false;
                    el('scClash').hidden = false;
                }
                if (q.money_back > 0) {
                    el('scMoneyBackText').textContent = money(q.money_back) + ' was paid that the guest no longer owes. Choose how it goes back. It is never left on the booking as credit.';
                    el('scModeRefund').disabled = !res.can_refund;
                    el('scRefundNoPerm').hidden = !!res.can_refund;
                    el('scModeRefund').checked = false;
                    el('scModeCredit').checked = false;
                    el('scTyped').value = '';
                    el('scMoneyBack').hidden = false;
                }
                el('scReview').hidden = false;
                el('scConfirmBtn').disabled = false;
            }).catch(function () { btn.disabled = false; showError('Could not reach the server. Try again.'); });
        }
        ['scNewIn', 'scNewOut', 'scRate', 'scFeeOverride', 'scFeeReason'].forEach(function (id) {

            el(id).addEventListener('change', invalidate);
            el(id).addEventListener('input', invalidate);
        });
        el('scReviewBtn').addEventListener('click', review);
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (!reviewed) { review(); return; }
            showError('');
            var btn = el('scConfirmBtn');
            btn.disabled = true;
            btn.textContent = 'Saving...';
            post('stay_correction_apply').then(function (res) {
                if (res && res.success) {
                    window.location.href = 'booking-details.php?id=' + bookingId;
                    return;
                }
                btn.disabled = false;
                btn.textContent = 'Confirm Correction';
                showError((res && res.message) || 'Nothing was saved.');
            }).catch(function () {
                btn.disabled = false;
                btn.textContent = 'Confirm Correction';
                showError('Could not reach the server. Nothing was saved.');
            });
        });
        window.openStayCorrectModal = function () {
            showError('');
            invalidate();
            el('stayCorrectModal').classList.add('active');
        };
        window.closeStayCorrectModal = function () {
            el('stayCorrectModal').classList.remove('active');
        };
    })();
    </script>
    <?php endif; ?>

    <?php if ($bd_can_reactivate): ?>
    <!-- Reactivate an expired booking (owner 2026-11-29): review old vs new price, then confirm -->
    <div class="modal-overlay" id="reactivateModal" role="dialog" aria-modal="true" aria-labelledby="reactivateTitle">
        <div class="modal-content">
            <div class="modal-header">
                <h3 id="reactivateTitle"><i class="fas fa-rotate-left" aria-hidden="true"></i> Reactivate booking</h3>
                <button type="button" class="modal-close" aria-label="Close" onclick="closeReactivateModal()">&times;</button>
            </div>
            <div class="modal-body">
                <p class="bd-sc-note" style="margin-top:0;">The booking goes back to pending with the same reference and history, priced again at today's rate. Its hold time starts again now. It keeps its old room when that is still free; if not, it is given another free room of the same type. Every room of a group is listed below: if any one cannot come back, it says why and nothing can be confirmed until that is sorted. Nothing is saved until you confirm, and no email goes to the guest.</p>
                <p id="reactivateLoading" class="bd-sc-note">Checking the rooms and today's price...</p>
                <p id="reactivateSummary" class="bd-ra-summary" aria-live="polite" hidden></p>
                <ul id="reactivateRows" class="bd-ra-rows" hidden></ul>
                <div class="bd-sc-review" id="reactivateTotals" hidden><dl id="reactivateLines"></dl></div>
                <p id="reactivateError" role="alert" style="color:#b42318;font-weight:600;" hidden></p>
                <p id="reactivateWhy" class="bd-sc-note" hidden></p>
            </div>
            <div class="modal-actions modal-footer">
                <button type="button" class="btn-secondary" onclick="closeReactivateModal()">Close</button>
                <button type="button" class="btn-primary" id="reactivateConfirm" disabled aria-describedby="reactivateWhy">Confirm reactivation</button>
            </div>
        </div>
    </div>
    <script>
    (function () {
        var modal = document.getElementById('reactivateModal');
        if (!modal) return;
        var bookingId = <?php echo (int)$booking_id; ?>;
        var csrf = <?php echo json_encode((string)$csrf_token); ?>;
        var cur = <?php echo json_encode((string)$currency_symbol . ' '); ?>;
        var lines = document.getElementById('reactivateLines');
        var totals = document.getElementById('reactivateTotals');
        var rowsEl = document.getElementById('reactivateRows');
        var summary = document.getElementById('reactivateSummary');
        var why = document.getElementById('reactivateWhy');
        var err = document.getElementById('reactivateError');
        var loading = document.getElementById('reactivateLoading');
        var confirmBtn = document.getElementById('reactivateConfirm');
        var expected = null;
        function money(v) { return cur + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
        function day(s) {
            var p = String(s || '').split('-');
            if (p.length !== 3) return String(s || '');
            return new Date(+p[0], +p[1] - 1, +p[2]).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
        }
        function showError(m) { err.textContent = m || ''; err.hidden = !m; }
        function pair(dl, k, v) {
            var dt = document.createElement('dt'); dt.textContent = k;
            var dd = document.createElement('dd'); dd.textContent = v;
            dl.appendChild(dt); dl.appendChild(dd);
        }
        function line(k, v) { pair(lines, k, v); }
        function div(cls, text) { var d = document.createElement('div'); d.className = cls; d.textContent = text; return d; }
        // One entry per room of the group: ref, room type, dates, then "Comes back" (room + price) or "Cannot come back: why".
        function rowItem(r) {
            var li = document.createElement('li');
            li.className = 'bd-ra-row' + (r.ok ? '' : ' bd-ra-row--blocked');
            var head = document.createElement('div'); head.className = 'bd-ra-row__head';
            var ref = document.createElement('strong'); ref.textContent = r.ref;
            head.appendChild(ref); head.appendChild(document.createTextNode(' - ' + r.room_type));
            li.appendChild(head);
            li.appendChild(div('bd-ra-row__dates', day(r.check_in) + ' to ' + day(r.check_out) + ' (' + r.nights + (Number(r.nights) === 1 ? ' night)' : ' nights)')));
            if (!r.ok) {
                li.appendChild(div('bd-ra-row__outcome bd-ra-row__outcome--no', 'Cannot come back: ' + r.reason));
                return li;
            }
            li.appendChild(div('bd-ra-row__outcome', 'Comes back: ' + r.room));
            var dl = document.createElement('dl');
            pair(dl, 'Price', money(r.old_total) + ' -> ' + money(r.new_total));
            pair(dl, 'Rate plan', (r.old_plan || 'None') + ' -> ' + (r.new_plan || 'None'));
            (r.packages || []).forEach(function (k) { pair(dl, 'Package', k.name + ': ' + money(k.old) + ' -> ' + money(k.new)); });
            li.appendChild(dl);
            return li;
        }
        function post(action, data) {
            var fd = new FormData();
            fd.append('action', action);
            fd.append('csrf_token', csrf);
            Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
            return fetch('booking-details.php?id=' + bookingId, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.json().catch(function () { return { success: false, message: 'Unexpected reply (' + r.status + '). Reload the page and try again.' }; }); })
                .catch(function () { return { success: false, message: 'No connection. Nothing was changed.' }; });
        }
        function review() {
            lines.innerHTML = '';
            rowsEl.innerHTML = '';
            rowsEl.hidden = true;
            totals.hidden = true;
            summary.hidden = true;
            summary.classList.remove('bd-ra-summary--blocked');
            why.hidden = true;
            why.textContent = '';
            showError('');
            expected = null;
            confirmBtn.disabled = true;
            confirmBtn.textContent = 'Confirm reactivation';
            loading.hidden = false;
            return post('reactivate_preview').then(function (res) {
                loading.hidden = true;
                if (!res || !res.success) { showError((res && res.message) || 'Could not check this booking.'); return; }
                var q = res.quote;
                summary.textContent = q.summary || '';
                summary.classList.toggle('bd-ra-summary--blocked', !!q.blocked);
                summary.hidden = !q.summary;
                (q.rows || []).forEach(function (r) { rowsEl.appendChild(rowItem(r)); });
                rowsEl.hidden = !(q.rows || []).length;
                line('Total before', money(q.old_total));
                line("Total at today's rate", q.blocked ? 'Shown once every room can come back' : money(q.new_total));
                totals.hidden = false;
                if (q.blocked) {
                    why.textContent = 'Confirm is off: ' + (q.count > 1 ? 'the rooms of a group come back together or not at all.' : 'this booking cannot come back yet.')
                        + ' Sort out the room' + (q.blocked_count > 1 ? 's' : '') + ' marked "Cannot come back", then open Reactivate again.';
                    why.hidden = false;
                    confirmBtn.textContent = 'Cannot confirm: ' + q.blocked_count + (q.blocked_count === 1 ? ' room cannot' : ' rooms cannot') + ' come back';
                    return;
                }
                expected = q.new_total;
                confirmBtn.disabled = false;
            });
        }
        confirmBtn.addEventListener('click', function () {
            if (expected === null) return;
            confirmBtn.disabled = true;
            confirmBtn.textContent = 'Reactivating...';
            post('reactivate_apply', { expected_total: String(expected) }).then(function (res) {
                if (res && res.success) { window.location.href = 'booking-details.php?id=' + bookingId; return; }
                confirmBtn.textContent = 'Confirm reactivation';
                var msg = (res && res.message) || 'Nothing was changed.';
                showError(msg);
                if (/price changed/i.test(msg)) { review().then(function () { if (expected !== null) showError('The price changed since you opened this. Check the new figures, then confirm again.'); }); }
                else if (/^Cannot reactivate/.test(msg)) { review().then(function () { showError(msg); }); } // a room was taken meanwhile: show the fresh list
            });
        });
        window.openReactivateModal = function () { modal.classList.add('active'); review(); };
        window.closeReactivateModal = function () { modal.classList.remove('active'); };
    })();
    </script>
    <?php endif; ?>

    <!-- Date Adjustment Modal -->
    <div class="modal-overlay" id="dateAdjustModal">
        <div class="modal-content">
            <form method="POST" id="dateAdjustForm">
                <input type="hidden" name="adjust_dates" value="1">
            <div class="modal-header">
                <h3><i class="fas fa-calendar-alt" style="color: var(--color-lux-gold, #8F6A35);"></i> Adjust Stay Dates</h3>
                <button type="button" class="modal-close" aria-label="Close" onclick="closeDateAdjustModal()">&times;</button>
            </div>
                <div class="modal-body">
                <div style="background: #f8f9fb; padding: 16px; border-radius: 12px; margin-bottom: 20px;">
                    <div style="display: flex; justify-content: space-between; margin-bottom: 8px;">
                        <span style="font-size: 12px; color: #888;">Current Check-in:</span>
                        <span style="font-size: 14px; font-weight: 600;"><?php echo htmlspecialchars($booking['check_in_date']); ?></span>
                    </div>
                    <div style="display: flex; justify-content: space-between; margin-bottom: 8px;">
                        <span style="font-size: 12px; color: #888;">Current Check-out:</span>
                        <span style="font-size: 14px; font-weight: 600;"><?php echo htmlspecialchars($booking['check_out_date']); ?></span>
                    </div>
                    <div style="display: flex; justify-content: space-between;">
                        <span style="font-size: 12px; color: #888;">Current Nights:</span>
                        <span style="font-size: 14px; font-weight: 600;"><?php echo (int) $booking['number_of_nights']; ?> nights</span>
                    </div>
                </div>

                <div class="form-group">
                    <label>New Check-in Date *</label>
                    <input type="date" name="new_check_in" id="newCheckIn" value="<?php echo htmlspecialchars($booking['check_in_date']); ?>" required onchange="previewDateAdjustment()">
                </div>

                <div class="form-group">
                    <label>New Check-out Date *</label>
                    <input type="date" name="new_check_out" id="newCheckOut" value="<?php echo htmlspecialchars($booking['check_out_date']); ?>" required onchange="previewDateAdjustment()">
                </div>

                <div id="dateAdjustPreview" style="background: #f0f8ff; padding: 16px; border-radius: 12px; margin-bottom: 16px; display: none;">
                    <div style="font-size: 13px; font-weight: 600; color: #1a7a96; margin-bottom: 12px;">
                        <i class="fas fa-calculator"></i> Adjustment Preview
                    </div>
                    <div style="display: flex; justify-content: space-between; margin-bottom: 8px;">
                        <span style="font-size: 12px; color: #666;">New Nights:</span>
                        <span id="previewNights" style="font-size: 13px; font-weight: 600;">-</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; margin-bottom: 8px;">
                        <span style="font-size: 12px; color: #666;">Nights Change:</span>
                        <span id="previewNightsDelta" style="font-size: 13px; font-weight: 600;">-</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; gap: 12px; margin-bottom: 8px;">
                        <span style="font-size: 12px; color: #666;">At the booked rate:<br><small>room rate a night &times; new nights</small></span>
                        <span id="previewRateLine" style="font-size: 13px; font-weight: 600; text-align: right;">-</span>
                    </div>
                    <div id="previewPlanDrop" role="status" style="font-size: 12px; color: #b42318; margin-bottom: 8px;" hidden></div>
                    <div style="display: flex; justify-content: space-between; margin-bottom: 8px;">
                        <span style="font-size: 12px; color: #666;">New Total:</span>
                        <span id="previewNewTotal" style="font-size: 13px; font-weight: 600;">-</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; padding-top: 8px; border-top: 1px solid #d0e8ff;">
                        <span style="font-size: 12px; font-weight: 600; color: #1a7a96;">Room charge change (room only):</span>
                        <span id="previewDelta" style="font-size: 14px; font-weight: 700; color: var(--color-lux-ink, #231F1C);">-</span>
                    </div>
                </div>

                <div id="dateAdjustFee" style="background: #fbf8f2; border: 1px solid #e3d9c6; padding: 12px; border-radius: 8px; margin-bottom: 16px;" hidden>
                    <p id="dateAdjustFeeText" style="margin: 0 0 8px; font-size: 13px;"></p>
                    <input type="hidden" name="un_fee_quoted" id="dateAdjustFeeQuoted" value="">
                    <div id="dateAdjustFeeEdit" hidden>
                        <div class="form-group">
                            <label for="dateAdjustFeeOverride" id="dateAdjustFeeOverrideLabel">Amount kept (leave empty for the policy amount)</label>
                            <input type="number" min="0" step="0.01" inputmode="decimal" name="un_fee_override" id="dateAdjustFeeOverride" autocomplete="off">
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label for="dateAdjustFeeReason">Reason (needed when the amount differs from the policy)</label>
                            <input type="text" name="un_fee_reason" id="dateAdjustFeeReason" maxlength="300" autocomplete="off">
                        </div>
                    </div>
                </div>

                <div id="dateAdjustError" style="background: #fef2f2; color: #a03030; padding: 12px; border-radius: 8px; margin-bottom: 16px; display: none;"></div>

                <div id="dateAdjustWarning" style="background: #fff7ed; color: #c2410c; padding: 12px; border-radius: 8px; margin-bottom: 16px; display: none;"></div>

                <div class="form-group">
                    <label>Reason for Adjustment *</label>
                    <textarea name="adjustment_reason" placeholder="e.g., Guest requested early check-in, Extended stay due to flight delay, Guest checked out early" required></textarea>
                </div>
                </div>
                <div class="modal-actions modal-footer">
                    <div id="dateAdjustFeedback" class="admin-modal-feedback" style="width:100%;margin-bottom:8px;"></div>
                    <button type="button" class="btn-secondary" onclick="closeDateAdjustModal()">Close</button>
                    <button type="submit" class="btn-primary" id="dateAdjustSubmitBtn">Confirm Adjustment</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        const currencySymbol = '<?php echo $currency_symbol; ?>';

        // Inject CSRF token into all POST forms on this page (anti-CSRF protection)
        const _bkDetailsCsrf = <?php echo json_encode($csrf_token); ?>;
        document.querySelectorAll('form[method="POST"], form[method="post"]').forEach(function(f) {
            if (!f.querySelector('[name="csrf_token"]')) {
                var inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'csrf_token';
                inp.value = _bkDetailsCsrf;
                f.appendChild(inp);
            }
        });

        const bookingFlash = {
            success: <?php echo json_encode($flash_success_message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            error: <?php echo json_encode($flash_error_message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
        };

        var _bookingToastTitles = [
            [/invoice sent.*whatsapp/i,       'Sent via WhatsApp'],
            [/invoice sent/i,                 'Invoice Sent'],
            [/invoice generated/i,            'Invoice Generated'],
            [/invoice regenerated/i,          'Invoice Regenerated'],
            [/checked.?in/i,                  'Guest Checked In'],
            [/checked.?out/i,                 'Guest Checked Out'],
            [/no.?show/i,                     'Marked No-Show'],
            [/booking cancelled/i,            'Booking Cancelled'],
            [/booking confirmed/i,            'Booking Confirmed'],
            [/tentative.*converted/i,         'Booking Confirmed'],
            [/converted.*confirmed/i,         'Booking Confirmed'],
            [/payment.*recorded/i,            'Payment Recorded'],
            [/payment status updated/i,       'Payment Updated'],
            [/date.*adjust/i,                 'Dates Updated'],
            [/note added/i,                   'Note Added'],
            [/charge.*added/i,                'Charge Added'],
            [/charge.*voided/i,               'Charge Voided'],
            [/menu item added/i,              'Item Added to Folio'],
        ];

        function _bookingToastTitle(msg) {
            for (var i = 0; i < _bookingToastTitles.length; i++) {
                if (_bookingToastTitles[i][0].test(msg)) return _bookingToastTitles[i][1];
            }
            return null;
        }

        function showBookingActionMessage(message, type) {
            var text = String(message || '').trim();
            if (!text) return;
            // Alert.show renders HTML; these messages are plain text and can carry staff notes / guest names.
            var safe = text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            if (window.Alert && typeof window.Alert.show === 'function') {
                Alert.show(safe, type || 'info', {
                    title:   type === 'error' ? 'Action Failed' : _bookingToastTitle(text),
                    timeout: 5500,
                    position: 'top-right'
                });
                return;
            }
            (window.__rhToastQueue = window.__rhToastQueue || []).push({
                msg: safe, type: type || 'info',
                opts: { title: type === 'error' ? 'Action Failed' : _bookingToastTitle(text), timeout: 5500 }
            });
        }

        if (bookingFlash.success) {
            showBookingActionMessage(bookingFlash.success, 'success');
        }
        if (bookingFlash.error) {
            showBookingActionMessage(bookingFlash.error, 'error');
        }
        // Result of an action finished on the bookings list (assign room, change room type,
        // checkout) that was opened from this booking.
        try {
            var _bkQueued = sessionStorage.getItem('rh_booking_action_message');
            if (_bkQueued) {
                sessionStorage.removeItem('rh_booking_action_message');
                var _bkQueuedMsg = JSON.parse(_bkQueued);
                if (_bkQueuedMsg && _bkQueuedMsg.message) {
                    showBookingActionMessage(_bkQueuedMsg.message, _bkQueuedMsg.type || 'success');
                }
            }
        } catch (e) {
            try { sessionStorage.removeItem('rh_booking_action_message'); } catch (e2) {}
        }

        function openAddChargeModal() {
            document.getElementById('addChargeModal').classList.add('active');
        }

        function closeAddChargeModal() {
            document.getElementById('addChargeModal').classList.remove('active');
            document.getElementById('addChargeForm').reset();
            gcReset();
            var fb = document.getElementById('addChargeFeedback');
            fb.className = 'admin-modal-feedback';
            fb.innerHTML = '';
        }

        function openMenuModal() {
            document.getElementById('menuModal').classList.add('active');
        }

        function closeMenuModal() {
            document.getElementById('menuModal').classList.remove('active');
            document.getElementById('menuForm').reset();
            document.getElementById('menuAddBtn').disabled = true;
            document.querySelectorAll('.menu-item-card').forEach(card => {
                card.classList.remove('selected');
            });
            var fb = document.getElementById('menuFolioFeedback');
            fb.className = 'admin-modal-feedback';
            fb.innerHTML = '';
        }

        function switchMenuTab(type) {
            // Update tab buttons
            document.querySelectorAll('.tab-btn').forEach(btn => btn.classList.remove('active'));
            event.target.classList.add('active');

            // Update tab content
            document.querySelectorAll('.tab-content').forEach(content => content.classList.remove('active'));
            document.getElementById(type + 'MenuTab').classList.add('active');

            // Update hidden field
            document.getElementById('menuType').value = type;

            // Clear selection
            document.querySelectorAll('.menu-item-card').forEach(card => {
                card.classList.remove('selected');
            });
            document.getElementById('menuItemId').value = '';
            document.getElementById('menuAddBtn').disabled = true;
        }

        function selectMenuItem(card) {
            // Clear previous selection
            document.querySelectorAll('.menu-item-card').forEach(c => {
                c.classList.remove('selected');
            });

            // Select this card
            card.classList.add('selected');

            // Update form
            document.getElementById('menuItemId').value = card.dataset.itemId;
            document.getElementById('menuType').value = card.dataset.menuType;
            document.getElementById('menuAddBtn').disabled = false;
        }

        function updateMenuQuantity() {
            const qty = document.getElementById('menuQuantityInput').value || 1;
            document.getElementById('menuQuantity').value = qty;
        }

        function openVoidChargeModal(chargeId, description) {
            document.getElementById('voidChargeId').value = chargeId;
            document.getElementById('voidChargeDescription').value = description;
            document.getElementById('voidChargeModal').classList.add('active');
        }

        function closeVoidChargeModal() {
            document.getElementById('voidChargeModal').classList.remove('active');
            document.getElementById('voidChargeForm').reset();
            var fb = document.getElementById('voidChargeFeedback');
            fb.className = 'admin-modal-feedback';
            fb.innerHTML = '';
        }

        // Close modals when clicking outside
        document.querySelectorAll('.modal-overlay').forEach(modal => {
            modal.addEventListener('click', function(e) {
                if (e.target === this) {
                    this.classList.remove('active');
                }
            });
        });

        // AJAX saves for folio modals
        function handleFolioFormSubmit(formId, saveBtnId, feedbackId, preFn) {
            if (preFn) preFn();
            var form = document.getElementById(formId);
            var saveBtn = document.getElementById(saveBtnId);
            var fb = document.getElementById(feedbackId);
            var origHtml = saveBtn.innerHTML;
            saveBtn.disabled = true;
            saveBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
            fb.className = 'admin-modal-feedback';
            fb.innerHTML = '';
            fetch(window.location.pathname + window.location.search, {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: new FormData(form)
                })
                .then(function(r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                })
                .then(function(res) {
                    saveBtn.disabled = false;
                    saveBtn.innerHTML = origHtml;
                    fb.style.width = '100%';
                    fb.className = 'admin-modal-feedback ' + (res.success ? 'admin-modal-feedback--success' : 'admin-modal-feedback--error') + ' visible';
                    fb.innerHTML = '<i class="fas fa-' + (res.success ? 'check-circle' : 'exclamation-circle') + '"></i> ' + _bdEsc(res.message);
                    if (formId === 'addChargeForm') gcReset(); // the next group charge (or a retry after a refusal) needs a new preview
                    if (res.success) refreshFolioSection();
                })
                .catch(function() {
                    saveBtn.disabled = false;
                    saveBtn.innerHTML = origHtml;
                    fb.className = 'admin-modal-feedback admin-modal-feedback--error visible';
                    fb.innerHTML = '<i class="fas fa-exclamation-circle"></i> Network error - please try again.';
                });
        }
        // Messages and guest names are plain text: escape before they go into HTML.
        function _bdEsc(v) {
            return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
        /* Add Charge on a room in a group (owner 2026-11-14): "Whole group" shows a per-room preview first; the
           confirm posts the preview's signature back, and the server refuses if the group changed in between. */
        function gcScopeValue() {
            var c = document.querySelector('#gcScope input[name="charge_scope"]:checked');
            return c ? c.value : 'room';
        }
        var _gcSeq = 0; // a preview answer that arrives after the form changed is ignored
        function gcReset() {
            var sig = document.getElementById('gcSig');
            if (!sig) return;
            _gcSeq++;
            sig.value = '';
            var nonce = document.getElementById('gcNonce'); if (nonce) nonce.value = '';
            var box = document.getElementById('gcPreview');
            if (box) { box.hidden = true; box.innerHTML = ''; }
            var btn = document.getElementById('addChargeSaveBtn');
            if (btn && !btn.disabled) btn.innerHTML = gcScopeValue() === 'room' ? 'Add Charge' : 'Preview group charge';
        }
        function gcRenderPreview(d) {
            var box = document.getElementById('gcPreview');
            var rows = '';
            d.lines.forEach(function (l) {
                rows += '<tr><td data-label="Room"><span class="rh-group-split-room">' + _bdEsc(l.room || l.ref) + '<br><small>' + _bdEsc(l.ref) + '</small></span></td>'
                    + '<td data-label="Guest">' + _bdEsc(l.guest) + '</td><td data-label="Line">' + _bdEsc(l.description) + '</td>'
                    + '<td class="num" data-label="Amount"><strong>' + _bdEsc(l.amount_text) + '</strong></td></tr>';
            });
            var foot = '<p class="rh-group-split-note">' + (d.mode === 'line'
                ? 'One line of ' + _bdEsc(d.total_text) + ' on the lead room.'
                : _bdEsc(d.total_text) + ' split across ' + d.lines.length + ' room' + (d.lines.length === 1 ? '' : 's') + ', one line each. The lines add up to the amount exactly.') + '</p>';
            if (d.skipped && d.skipped.length) {
                foot += '<p class="rh-group-split-note">Not charged (cannot take charges now): ' + d.skipped.map(function (s) {
                    return _bdEsc((s.room ? s.room + ', ' : '') + s.ref + ' - ' + s.guest + ' (' + s.status + ')');
                }).join('; ') + '.</p>';
            }
            box.innerHTML = '<strong>Check before adding</strong>'
                + '<p class="rh-group-split-help">Each row is one line on that room\'s bill. Prices include VAT, as for any charge.</p>'
                + '<div class="rh-group-split-wrap"><table class="rh-group-split"><thead><tr><th>Room<small>Room and booking reference</small></th><th>Guest<small>Who the room is booked for</small></th><th>Line<small>What the bill will show</small></th><th class="num">Amount<small>This room\'s line, VAT included</small></th></tr></thead><tbody>'
                + rows + '</tbody></table></div>' + foot;
            box.hidden = false;
            if (box.scrollIntoView) box.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); // the preview lands in view (it sits below the form)
        }
        (function () {
            var form = document.getElementById('addChargeForm');
            if (!document.getElementById('gcScope')) return;
            form.addEventListener('change', gcReset);
            form.addEventListener('input', gcReset);
        })();
        document.getElementById('addChargeForm').addEventListener('submit', function(e) {
            e.preventDefault();
            var sig = document.getElementById('gcSig');
            if (gcScopeValue() !== 'room' && sig && sig.value === '') {
                var form = this;
                var btn = document.getElementById('addChargeSaveBtn');
                var fb = document.getElementById('addChargeFeedback');
                var fd = new FormData(form);
                fd.append('group_preview', '1');
                var seq = ++_gcSeq;
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Checking...';
                fb.className = 'admin-modal-feedback';
                fb.innerHTML = '';
                fetch(window.location.pathname + window.location.search, { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd })
                    .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                    .then(function (d) {
                        btn.disabled = false;
                        if (seq !== _gcSeq) { gcReset(); return; } // the form changed while this preview was on its way
                        btn.innerHTML = 'Preview group charge';
                        if (!d.success || !d.preview) {
                            fb.className = 'admin-modal-feedback admin-modal-feedback--error visible';
                            fb.innerHTML = '<i class="fas fa-exclamation-circle"></i> ' + _bdEsc(d.message || 'Could not work out the group charge.');
                            return;
                        }
                        gcRenderPreview(d);
                        sig.value = d.sig;
                        document.getElementById('gcNonce').value = d.nonce || '';
                        btn.innerHTML = 'Confirm: add ' + d.lines.length + ' line' + (d.lines.length === 1 ? '' : 's');
                    })
                    .catch(function () {
                        btn.disabled = false;
                        btn.innerHTML = 'Preview group charge';
                        fb.className = 'admin-modal-feedback admin-modal-feedback--error visible';
                        fb.innerHTML = '<i class="fas fa-exclamation-circle"></i> Network error - please try again.';
                    });
                return;
            }
            handleFolioFormSubmit('addChargeForm', 'addChargeSaveBtn', 'addChargeFeedback', null);
        });
        document.getElementById('menuForm').addEventListener('submit', function(e) {
            e.preventDefault();
            handleFolioFormSubmit('menuForm', 'menuAddBtn', 'menuFolioFeedback', updateMenuQuantity);
        });
        document.getElementById('voidChargeForm').addEventListener('submit', function(e) {
            e.preventDefault();
            handleFolioFormSubmit('voidChargeForm', 'voidChargeSaveBtn', 'voidChargeFeedback', null);
        });
        document.getElementById('dateAdjustForm').addEventListener('submit', function() {
            var submitBtn = document.getElementById('dateAdjustSubmitBtn');
            var fb = document.getElementById('dateAdjustFeedback');
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
            fb.className = 'admin-modal-feedback';
            fb.innerHTML = '';
            // Allow normal POST+redirect for date adjustments so the full booking state refreshes.
        });

        function refreshFolioSection() {
            fetch(window.location.href)
                .then(function(r) {
                    return r.text();
                })
                .then(function(html) {
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    var next = doc.getElementById('folio');
                    var cur = document.getElementById('folio');
                    if (next && cur) cur.innerHTML = next.innerHTML;
                }).catch(function() {});
        }

        // Date Adjustment Functions
        const currentCheckIn = '<?php echo htmlspecialchars($booking['check_in_date']); ?>';
        const currentCheckOut = '<?php echo htmlspecialchars($booking['check_out_date']); ?>';
        const currentNights = <?php echo (int) $booking['number_of_nights']; ?>;
        const _bookedSplit = <?php echo json_encode(rh_booked_stay_split($booking)); ?>;
        const bookedRoomGrossPerNight = Number(_bookedSplit.per_night) || 0;
        const bookedPackageGross = Number(_bookedSplit.package_gross) || 0;
        const currentTotal = Number(_bookedSplit.total_with_vat) || 0;
        // Room packages for the new nights (owner 2026-11-26), same rule as rh_booking_package_requote() on save:
        // per-night / per-person-per-night packages on this (lead) booking follow the new nights; per-stay are kept.
        <?php
        $bdPkQ = ($bd_closed ?? false) ? null : rh_booking_package_requote($pdo, $booking, max(1, (int)$booking['number_of_nights']));
        $bdPkJs = null;
        if ($bdPkQ !== null && $bdPkQ['self'] && !$bdPkQ['unverified']) {
            $bdPkJs = ['persons' => (int)$bdPkQ['persons'], 'oldTotal' => round((float)$bdPkQ['old_total'], 2),
                'grossFactor' => round((float)rh_stay_totals(1000000, 'price', false)['total_with_vat'] / 1000000, 6), 'rows' => []];
            foreach ($bdPkQ['rows'] as $r) {
                $bdPkJs['rows'][] = ['type' => (string)$r['price_type'], 'price' => round((float)$r['price_amount'], 2), 'total' => round((float)$r['old_total'], 2)];
            }
        }
        ?>
        const _bdPkg = <?php echo json_encode($bdPkJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const _bdPkgNote = <?php echo json_encode(($bdPkQ !== null && $bdPkQ['unverified']) ? (string)$bdPkQ['note'] : '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        function bdPackageGross(newNights) {
            if (!_bdPkg) return bookedPackageGross;
            const n = Math.max(1, newNights);
            let total = 0;
            _bdPkg.rows.forEach(function(r) {
                let t = r.total;
                if ((r.type === 'per_night' || r.type === 'per_person_per_night') && r.price > 0.01) {
                    const nt = Math.round(r.price * (r.type === 'per_night' ? n : Math.max(1, _bdPkg.persons) * n) * 100) / 100;
                    if (Math.abs(nt - r.total) > 0.01) t = nt;
                }
                total += t;
            });
            total = Math.round(total * 100) / 100;
            return Math.abs(total - _bdPkg.oldTotal) <= 0.01 ? bookedPackageGross : Math.round(total * _bdPkg.grossFactor * 100) / 100;
        }
        const currentChildSupplement = <?php echo (float)($booking['child_supplement_total'] ?? 0); ?>;
        // RP-3: the discount a date change would remove (same rule as rh_rate_plan_dropped() on save), or null.
        const _planDrop = <?php echo json_encode(($bd_closed ?? false) ? null : rh_rate_plan_drop_js($pdo, $booking, (int)$booking['room_id']), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const _ymdUtc = s => {
            const p = String(s || '').split('-').map(Number);
            return p.length === 3 ? Date.UTC(p[0], p[1] - 1, p[2]) : NaN;
        };
        const _dayMonYear = s => {
            const d = new Date(_ymdUtc(s));
            return d.getUTCDate() + ' ' + ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][d.getUTCMonth()] + ' ' + d.getUTCFullYear();
        };
        // '' while the booking's length-of-stay / weekend / seasonal discount still fits the new dates, else the reason.
        function bdPlanDropReason(ci, co, nights) {
            const D = _planDrop;
            if (!D || (ci === currentCheckIn && co === currentCheckOut)) return '';
            if (!D.appliesToRoom) return 'the plan no longer covers this room type';
            const nWord = nights + ' night' + (nights === 1 ? '' : 's');
            if (D.rule === 'los_discount') {
                const max = D.maxNights > 0 ? D.maxNights : Infinity;
                if (nights >= D.minNights && nights <= max) return '';
                return nights < D.minNights
                    ? 'the stay is now ' + nWord + ' and the plan needs at least ' + D.minNights + ' night' + (D.minNights === 1 ? '' : 's')
                    : 'the stay is now ' + nWord + ' and the plan allows at most ' + D.maxNights + ' night' + (D.maxNights === 1 ? '' : 's');
            }
            if (D.rule === 'weekend') {
                const names = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
                for (let t = _ymdUtc(ci), end = _ymdUtc(co); t < end; t += 86400000) {
                    if (D.days.indexOf(new Date(t).getUTCDay()) !== -1) return '';
                }
                const list = D.days.filter(d => names[d]).map(d => names[d]);
                return 'no night of the new stay falls on ' + (list.length ? list.join(', ') : "the plan's days");
            }
            if (D.start && D.end && ci >= D.start && ci <= D.end) return ''; // seasonal: check-in date only
            return "the new check-in date (" + _dayMonYear(ci) + ") is outside the plan's dates"
                + (D.start && D.end ? ' (' + _dayMonYear(D.start) + ' to ' + _dayMonYear(D.end) + ')' : '');
        }
        // The booked room rate a night WITHOUT the children charge, and the children charge it shows separately
        // (includes/booked-rate.php), so "rate x nights + children + package = total" adds up.
        const _bookedRate = <?php echo json_encode(['ok' => (bool)$bd_rate['ok'], 'per_night' => (float)$bd_rate['per_night'], 'child' => (float)$bd_rate['child'], 'currency' => (string)$bd_rate['currency']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        // "K356,000" / "MWK 356,000.50": decimals only when there are tambala (same as rh_hist_money()).
        function bdRateMoney(v) {
            const a = Math.round(Math.abs(Number(v) || 0) * 100) / 100;
            const cur = String(_bookedRate.currency || currencySymbol || '');
            const hasCents = Math.abs(a - Math.round(a)) > 0.004;
            const num = a.toLocaleString('en-US', { minimumFractionDigits: hasCents ? 2 : 0, maximumFractionDigits: hasCents ? 2 : 0 });
            return ((Number(v) || 0) < 0 ? '-' : '') + cur + (cur.length > 1 && /^[A-Za-z]+$/.test(cur) ? ' ' : '') + num;
        }

        // "K356,000 x 4 nights = K1,424,000 (+ children / + package = total)" for the new nights.
        function bdRateLine(newNights, newTotal, addBack) {
            if (!_bookedRate.ok || !(newNights > 0)) return '';
            const nightWord = newNights === 1 ? '1 night' : newNights + ' nights';
            const pkgNow = bdPackageGross(newNights);
            const pkg = pkgNow > 0.005 ? pkgNow : 0;
            const child = _bookedRate.child > 0.005 && currentNights > 0 ? Math.round(_bookedRate.child * newNights / currentNights * 100) / 100 : 0;
            const roomOnly = Math.round((newTotal - pkg - child) * 100) / 100;
            let text = bdRateMoney(_bookedRate.per_night + (addBack || 0)) + ' \u00d7 ' + nightWord + ' = ' + bdRateMoney(roomOnly);
            let extras = '';
            if (child > 0) extras += ' + children ' + bdRateMoney(child);
            if (pkg > 0) extras += ' + package ' + bdRateMoney(pkg);
            if (extras !== '') text += extras + ' = ' + bdRateMoney(newTotal);
            return text;
        }
        const pricePerNight = <?php echo (float)($booking['price_per_night'] ?? 0); ?>;
        const vatRate = <?php echo $vat_enabled ? (float) getSetting('vat_rate') : 0; ?>;
        const vatMode = <?php echo json_encode(vat_mode()); ?>; // 'off' | 'inclusive' | 'exclusive'
        const levyRate = <?php echo $booking_levy_percent; ?>;

        function openDateAdjustModal() {
            document.getElementById('dateAdjustModal').classList.add('active');
            document.getElementById('newCheckIn').value = currentCheckIn;
            document.getElementById('newCheckOut').value = currentCheckOut;
            previewDateAdjustment();
        }

        function closeDateAdjustModal() {
            document.getElementById('dateAdjustModal').classList.remove('active');
            document.getElementById('dateAdjustForm').reset();
            document.getElementById('dateAdjustPreview').style.display = 'none';
            document.getElementById('dateAdjustError').style.display = 'none';
            const warningDiv = document.getElementById('dateAdjustWarning');
            if (warningDiv) {
                warningDiv.style.display = 'none';
            }
            var fb = document.getElementById('dateAdjustFeedback');
            fb.className = 'admin-modal-feedback';
            fb.innerHTML = '';
        }

        // Kept for unused nights (D-R1a): the server quotes it (the same helper the save runs under the lock).
        var _bdFeeSeq = 0;
        function bdUnusedNightsPreview(newIn, newOut) {
            var box = document.getElementById('dateAdjustFee');
            if (!box) return;
            var seq = ++_bdFeeSeq;
            box.hidden = true;
            document.getElementById('dateAdjustFeeQuoted').value = '';
            if (!newIn || !newOut) return;
            var fd = new FormData();
            fd.append('adjust_dates_preview', '1');
            fd.append('csrf_token', _bkDetailsCsrf);
            fd.append('new_check_in', newIn);
            fd.append('new_check_out', newOut);
            fetch('booking-details.php?id=' + encodeURIComponent(String(<?php echo (int)$booking_id; ?>)), { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (seq !== _bdFeeSeq || !res || !res.success || !res.unused || !(res.unused.unused > 0) || !res.unused.text) return;
                    var un = res.unused;
                    document.getElementById('dateAdjustFeeText').textContent = un.text;
                    document.getElementById('dateAdjustFeeEdit').hidden = !un.overridable;
                    if (un.overridable) {
                        document.getElementById('dateAdjustFeeQuoted').value = Number(un.amount).toFixed(2);
                        document.getElementById('dateAdjustFeeOverride').max = Number(un.cap).toFixed(2);
                        document.getElementById('dateAdjustFeeOverrideLabel').textContent = 'Amount kept (leave empty for ' + currencySymbol + ' ' + Number(un.amount).toFixed(2) + '; 0 to ' + currencySymbol + ' ' + Number(un.cap).toFixed(2) + ')';
                    }
                    box.hidden = false;
                }).catch(function () {});
        }
        function previewDateAdjustment() {
            const newCheckIn = document.getElementById('newCheckIn').value;
            const newCheckOut = document.getElementById('newCheckOut').value;
            bdUnusedNightsPreview(newCheckIn, newCheckOut);

            const preview = document.getElementById('dateAdjustPreview');
            const error = document.getElementById('dateAdjustError');
            const submitBtn = document.getElementById('dateAdjustSubmitBtn');

            // Reset
            error.style.display = 'none';
            submitBtn.disabled = false;

            // Validate dates
            if (!newCheckIn || !newCheckOut) {
                preview.style.display = 'none';
                return;
            }

            const checkInDate = new Date(newCheckIn);
            const checkOutDate = new Date(newCheckOut);
            const today = new Date();
            today.setHours(0, 0, 0, 0);

            // Check for past dates (only if original check-in is today or future)
            const originalCheckIn = new Date(currentCheckIn);
            if (originalCheckIn >= today && checkInDate < today) {
                error.textContent = 'Cannot adjust dates to the past. The new check-in date must be today or in the future.';
                error.style.display = 'block';
                preview.style.display = 'none';
                submitBtn.disabled = true;
                return;
            }

            if (checkInDate >= checkOutDate) {
                error.textContent = 'Check-out date must be after check-in date.';
                error.style.display = 'block';
                preview.style.display = 'none';
                submitBtn.disabled = true;
                return;
            }

            // Calculate nights
            const newNights = Math.round((checkOutDate - checkInDate) / (1000 * 60 * 60 * 24));

            if (newNights <= 0) {
                error.textContent = 'Booking must be for at least one night.';
                error.style.display = 'block';
                preview.style.display = 'none';
                submitBtn.disabled = true;
                return;
            }

            // Maximum stay validation (30 nights)
            const maxStayNights = 30;
            if (newNights > maxStayNights) {
                error.textContent = 'Booking cannot exceed ' + maxStayNights + ' nights. Please contact management for extended stays.';
                error.style.display = 'block';
                preview.style.display = 'none';
                submitBtn.disabled = true;
                return;
            }

            // Repriced at the guest's BOOKED nightly rate (server-computed gross per night:
            // VAT, levy and child supplement already inside; packages kept as-is).
            const dropReason = bdPlanDropReason(newCheckIn, newCheckOut, newNights);
            const addBack = dropReason ? Number(_planDrop.perNight || 0) : 0;
            const dropEl = document.getElementById('previewPlanDrop');
            if (dropEl) {
                dropEl.textContent = dropReason ? 'The ' + _planDrop.name + ' discount will be removed: ' + dropReason + '. ' + bdRateMoney(addBack) + ' a night is added back to the rate.' : '';
                dropEl.hidden = !dropReason;
            }
            const pkgNew = bdPackageGross(newNights);
            const newTotal = Math.round(((bookedRoomGrossPerNight + addBack) * newNights + pkgNew) * 100) / 100;
            const amountDelta = newTotal - currentTotal;
            let pkgNote = '';
            if (Math.abs(pkgNew - bookedPackageGross) > 0.01) {
                pkgNote = 'Package recalculated for ' + newNights + ' night' + (newNights !== 1 ? 's' : '') + ': ' + bdRateMoney(bookedPackageGross) + ' → ' + bdRateMoney(pkgNew) + '.';
            } else if (_bdPkgNote && newNights !== currentNights) {
                pkgNote = _bdPkgNote;
            }
            const nightsDelta = newNights - currentNights;

            // Update preview
            document.getElementById('previewNights').textContent = newNights + ' night' + (newNights !== 1 ? 's' : '');

            const nightsDeltaEl = document.getElementById('previewNightsDelta');
            if (nightsDelta > 0) {
                nightsDeltaEl.textContent = '+' + nightsDelta + ' night' + (nightsDelta !== 1 ? 's' : '');
                nightsDeltaEl.style.color = '#1f7a42';
            } else if (nightsDelta < 0) {
                nightsDeltaEl.textContent = nightsDelta + ' night' + (nightsDelta !== -1 ? 's' : '');
                nightsDeltaEl.style.color = '#a03030';
            } else {
                nightsDeltaEl.textContent = 'No change';
                nightsDeltaEl.style.color = '#666';
            }

            document.getElementById('previewRateLine').textContent = (bdRateLine(newNights, newTotal, addBack) || '-') + (pkgNote ? ' ' + pkgNote : '');

            document.getElementById('previewNewTotal').textContent = currencySymbol + Number(newTotal).toLocaleString('en-US', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });

            const deltaEl = document.getElementById('previewDelta');
            if (amountDelta > 0) {
                deltaEl.textContent = '+' + currencySymbol + Number(Math.abs(amountDelta)).toLocaleString('en-US', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                }) + ' additional charge';
                deltaEl.style.color = '#a03030';
            } else if (amountDelta < 0) {
                deltaEl.textContent = '-' + currencySymbol + Number(Math.abs(amountDelta)).toLocaleString('en-US', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                }) + ' refund/credit';
                deltaEl.style.color = '#1f7a42';
            } else {
                deltaEl.textContent = 'No change';
                deltaEl.style.color = '#666';
            }

            // Warning for significant changes (more than 50% increase or decrease)
            const changePercent = Math.abs(amountDelta / currentTotal * 100);
            if (changePercent > 50 && amountDelta !== 0) {
                const warningDiv = document.getElementById('dateAdjustWarning');
                if (warningDiv) {
                    warningDiv.style.display = 'block';
                    warningDiv.textContent = 'Warning: This adjustment represents a ' + changePercent.toFixed(0) + '% change in the booking total.';
                }
            }

            preview.style.display = 'block';
        }
    </script>

    <script src="js/admin-components.js"></script>

    <!-- Quotation Modal -->
    <div id="bk-quotation-modal" class="admin-modal-overlay" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="bk-quotation-modal-title">
        <div class="admin-modal admin-modal--md">
            <div class="admin-modal__header">
                <h3 id="bk-quotation-modal-title" class="admin-modal__title">
                    <i class="fas fa-file-invoice"></i> Send Quotation
                </h3>
                <button type="button" class="admin-modal__close" onclick="closeBookingQuoteModal()" aria-label="Close">&times;</button>
            </div>
            <div class="admin-modal__body">
                <div id="bk-quotation-summary" style="background:#FAF6F0;border-radius:6px;padding:14px 16px;margin-bottom:18px;font-size:14px;"></div>
                <div class="form-group">
                    <label for="bk-quotation-valid-days" style="font-size:14px;font-weight:500;color:#333;">Quotation valid for</label>
                    <select id="bk-quotation-valid-days" class="form-control" style="width:100%;padding:9px 12px;border:1px solid #DDD;border-radius:4px;font-size:14px;margin-top:6px;">
                        <option value="1">1 day</option>
                        <option value="2">2 days</option>
                        <option value="3">3 days</option>
                        <option value="5">5 days</option>
                        <option value="7" selected>7 days</option>
                        <option value="14">14 days</option>
                        <option value="21">21 days</option>
                        <option value="30">30 days</option>
                    </select>
                </div>
                <div class="form-group" style="margin-top:14px;">
                    <label for="bk-quotation-notes" style="font-size:14px;font-weight:500;color:#333;">Note to guest <span style="color:#999;font-weight:400;">(optional)</span></label>
                    <textarea id="bk-quotation-notes" class="form-control" rows="3" placeholder="e.g. Rates include complimentary breakfast. Call us to discuss group discounts." style="width:100%;padding:9px 12px;border:1px solid #DDD;border-radius:4px;font-size:14px;margin-top:6px;resize:vertical;box-sizing:border-box;"></textarea>
                </div>
                <div id="bk-quotation-feedback" style="display:none;margin-top:14px;"></div>
            </div>
            <div class="admin-modal__footer">
                <button type="button" class="btn btn-secondary" onclick="closeBookingQuoteModal()">Cancel</button>
                <button type="button" id="bk-quotation-send-btn" class="btn" style="background:#2F4F78;color:#fff;border-color:#2F4F78;" onclick="sendBookingQuotation()">
                    <i class="fas fa-paper-plane"></i> Send Quotation
                </button>
            </div>
        </div>
    </div>

    <script>
        var _bkQuotationBookingId = 0;

        function openBookingQuoteModal(bookingId, ref, guestName, guestEmail) {
            _bkQuotationBookingId = bookingId;
            var sumEl = document.getElementById('bk-quotation-summary');
            sumEl.innerHTML = '<strong>' + _bkQuoteEsc(guestName) + '</strong>' +
                ' &mdash; <span style="color:#555;">' + _bkQuoteEsc(guestEmail) + '</span>' +
                '<br><small style="color:#999;">Ref: ' + _bkQuoteEsc(ref) + '</small>';
            document.getElementById('bk-quotation-valid-days').value = '7';
            document.getElementById('bk-quotation-notes').value = '';
            var fb = document.getElementById('bk-quotation-feedback');
            fb.style.display = 'none';
            fb.innerHTML = '';
            var btn = document.getElementById('bk-quotation-send-btn');
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-paper-plane"></i> Send Quotation';
            document.getElementById('bk-quotation-modal').style.display = 'flex';
        }

        function closeBookingQuoteModal() {
            document.getElementById('bk-quotation-modal').style.display = 'none';
            _bkQuotationBookingId = 0;
        }

        function _bkQuoteEsc(str) {
            var d = document.createElement('div');
            d.appendChild(document.createTextNode(String(str)));
            return d.innerHTML;
        }

        function sendBookingQuotation() {
            if (!_bkQuotationBookingId) {
                return;
            }
            var btn = document.getElementById('bk-quotation-send-btn');
            var fb = document.getElementById('bk-quotation-feedback');
            var validDays = parseInt(document.getElementById('bk-quotation-valid-days').value, 10);
            var notes = document.getElementById('bk-quotation-notes').value.trim();
            var csrfMeta = document.querySelector('meta[name="csrf-token"]');
            var csrf = window._rhCsrf || (csrfMeta ? csrfMeta.getAttribute('content') : '');

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending\u2026';
            fb.style.display = 'none';

            fetch('api/send-quotation.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: JSON.stringify({
                        csrf: csrf,
                        booking_id: _bkQuotationBookingId,
                        valid_days: validDays,
                        quotation_notes: notes
                    })
                })
                .then(async function(res) {
                    var contentType = (res.headers.get('content-type') || '').toLowerCase();
                    if (!contentType.includes('application/json')) {
                        throw new Error('We could not confirm the quotation send result. Please sign in again and retry.');
                    }
                    var data = await res.json();
                    if (!res.ok || !data.success) {
                        throw new Error(data.error || data.message || 'We could not send the quotation right now.');
                    }
                    return data;
                })
                .then(function(data) {
                    var successMessage = data.message || 'Quotation email sent successfully.';
                    fb.style.cssText = 'display:block;background:#D4EDDA;color:#155724;padding:12px 14px;border-radius:4px;font-size:14px;';
                    fb.innerHTML = '<i class="fas fa-check-circle"></i> ' + _bkQuoteEsc(successMessage);
                    showBookingActionMessage(successMessage, 'success');
                    btn.innerHTML = '<i class="fas fa-check"></i> Sent';
                    setTimeout(function() {
                        closeBookingQuoteModal();
                        location.reload();
                    }, 1800);
                })
                .catch(function(err) {
                    var friendlyMessage = (err && err.message) ? err.message : 'Network error. Please try again.';
                    fb.style.cssText = 'display:block;background:#F8D7DA;color:#721C24;padding:12px 14px;border-radius:4px;font-size:14px;';
                    fb.innerHTML = '<i class="fas fa-exclamation-circle"></i> ' + _bkQuoteEsc(friendlyMessage);
                    showBookingActionMessage(friendlyMessage, 'error');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-paper-plane"></i> Retry';
                });
        }

        document.getElementById('bk-quotation-modal').addEventListener('click', function(e) {
            if (e.target === this) {
                closeBookingQuoteModal();
            }
        });

        // Delete / restore run through bookings.php (one implementation: includes/booking-soft-delete.php).
        function bdBookingPost(action, extra) {
            var fd = new FormData();
            fd.append('action', action);
            fd.append('booking_id', '<?php echo (int)$booking_id; ?>');
            fd.append('csrf_token', window._rhCsrf || (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
            Object.keys(extra || {}).forEach(function(k) { fd.append(k, extra[k]); });
            return fetch('bookings.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function(r) { return r.json(); })
                .then(function(d) {
                    if (!d || !d.success) throw new Error((d && d.message) || 'Action failed.');
                    return d;
                });
        }

        function bdDeleteBooking(scope, rooms) {
            if (!window.AdminConfirm) return;
            var wholeGroup = scope === 'group' && rooms > 1;
            AdminConfirm.prompt({
                title: (wholeGroup ? 'Delete whole group (' + rooms + ' rooms) - ' : 'Delete booking ') + <?php echo json_encode((string)$booking['booking_reference'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
                message: wholeGroup ? 'All rooms booked together move to the Deleted filter. If any room cannot be deleted, none is.' : 'The booking moves to the Deleted filter on the bookings list. It can be restored later.',
                details: ['Any room it holds is released. Nothing is sent to the guest.', 'Your name, the exact time and the reason are recorded.'],
                inputLabel: 'Why is this booking being deleted? (required)',
                inputPlaceholder: 'e.g. Duplicate booking, test booking, created in error',
                confirmText: 'Delete booking',
                tone: 'danger',
                icon: 'fa-trash-can'
            }).then(function(reason) {
                if (reason === null) return;
                if (reason.trim().length < 5) {
                    Alert.show('A reason of at least 5 characters is required.', 'error');
                    return;
                }
                bdBookingPost('delete_booking', { reason: reason.trim(), scope: wholeGroup ? 'group' : 'single' })
                    .then(function(d) { Alert.show(d.message, 'success'); setTimeout(function() { location.reload(); }, 900); })
                    .catch(function(err) { Alert.show(err.message, 'error'); });
            });
        }

        function bdRestoreBooking() {
            if (!window.AdminConfirm) return;
            AdminConfirm.prompt({
                title: 'Restore booking',
                message: 'The booking gets back the status it had before it was deleted.',
                details: ['If it held a room, the room type must still be free for its dates.'],
                inputLabel: 'Note (optional)',
                confirmText: 'Restore booking',
                tone: 'success',
                icon: 'fa-trash-arrow-up'
            }).then(function(note) {
                if (note === null) return;
                bdBookingPost('restore_booking', { note: note.trim() })
                    .then(function(d) { Alert.show(d.message, 'success'); setTimeout(function() { location.reload(); }, 900); })
                    .catch(function(err) { Alert.show(err.message, 'error'); });
            });
        }
    </script>

    <?php if ($bd_open_dates !== ''): ?>
    <script>
    // G2: arrived from "Change dates" in a group table row: open this room's own date dialog (picked on the server).
    // Calendar drag (GRID_UNIFY_PLAN Phase 3): &ci=&co= prefill the new dates; the dialog shows the price, nothing is saved.
    <?php
    $bd_prefill = null;
    if ($bd_open_dates === 'adjust') {
        $bd_pci = (string)($_GET['ci'] ?? '');
        $bd_pco = (string)($_GET['co'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $bd_pci) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $bd_pco) && $bd_pci < $bd_pco
            && checkdate((int)substr($bd_pci, 5, 2), (int)substr($bd_pci, 8, 2), (int)substr($bd_pci, 0, 4))
            && checkdate((int)substr($bd_pco, 5, 2), (int)substr($bd_pco, 8, 2), (int)substr($bd_pco, 0, 4))) {
            $bd_prefill = ['ci' => $bd_pci, 'co' => $bd_pco];
        }
    }
    ?>
    (function () {
        var prefill = <?php echo json_encode($bd_prefill); ?>;
        function go() {
            var fn = window[<?php echo json_encode($bd_open_dates === 'correct' ? 'openStayCorrectModal' : 'openDateAdjustModal'); ?>];
            if (typeof fn === 'function') fn();
            if (prefill && typeof window.previewDateAdjustment === 'function') {
                var ci = document.getElementById('newCheckIn'), co = document.getElementById('newCheckOut');
                if (ci && co) {
                    ci.value = prefill.ci;
                    co.value = prefill.co;
                    window.previewDateAdjustment();
                }
            }
        }
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', go); } else { setTimeout(go, 0); }
    })();
    </script>
    <?php endif; ?>

    <?php rh_render_send_receipt_script($csrf_token ?? ''); ?>
    <?php require_once __DIR__ . '/includes/history-panel.php'; ?>
    <?php require_once 'includes/admin-footer.php'; ?>
</body>

</html>

