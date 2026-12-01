<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/email.php';
require_once __DIR__ . '/../includes/finance-sequences.php';

use PHPMailer\PHPMailer\PHPMailer;

if (!function_exists('receipt_table_columns')) {
    function receipt_table_columns(PDO $pdo, string $table): array
    {
        static $cache = [];
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
            throw new InvalidArgumentException('Unsafe table name.');
        }
        if (isset($cache[$table])) {
            return $cache[$table];
        }
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $columns = [];
        foreach ($rows as $row) {
            $field = (string)($row['Field'] ?? '');
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field)) {
                $columns[$field] = true;
            }
        }
        $cache[$table] = $columns;
        return $columns;
    }
}

if (!function_exists('receipt_ensure_schema')) {
    function receipt_ensure_schema(PDO $pdo): void
    {
        // Once per request: the CREATE TABLE IF NOT EXISTS below commits any open transaction in MySQL,
        // so repeated calls (every receipt send) must not run it again.
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $columns = receipt_table_columns($pdo, 'payments');
        $ddl = [];
        if (!isset($columns['receipt_path'])) {
            $ddl[] = 'ADD COLUMN receipt_path VARCHAR(255) NULL AFTER receipt_number';
        }
        if (!isset($columns['receipt_generated'])) {
            $ddl[] = 'ADD COLUMN receipt_generated TINYINT(1) NOT NULL DEFAULT 0 AFTER receipt_path';
        }
        if (!isset($columns['receipt_generated_at'])) {
            $ddl[] = 'ADD COLUMN receipt_generated_at DATETIME NULL AFTER receipt_generated';
        }
        if (!isset($columns['receipt_emailed_at'])) {
            $ddl[] = 'ADD COLUMN receipt_emailed_at DATETIME NULL AFTER receipt_generated_at';
        }
        if (!isset($columns['receipt_email_count'])) {
            $ddl[] = 'ADD COLUMN receipt_email_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER receipt_emailed_at';
        }
        if ($ddl !== []) {
            $pdo->exec('ALTER TABLE payments ' . implode(', ', $ddl));
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS receipt_events (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            payment_id INT UNSIGNED NOT NULL,
            receipt_number VARCHAR(80) DEFAULT NULL,
            event_type VARCHAR(40) NOT NULL,
            recipient VARCHAR(255) DEFAULT NULL,
            channel VARCHAR(40) DEFAULT NULL,
            event_note TEXT NULL,
            performed_by INT UNSIGNED DEFAULT NULL,
            performed_by_name VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_receipt_events_payment (payment_id),
            KEY idx_receipt_events_receipt (receipt_number),
            KEY idx_receipt_events_type (event_type),
            KEY idx_receipt_events_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        receipt_ensure_template_settings($pdo);
    }
}

if (!function_exists('receipt_ensure_template_settings')) {
    function receipt_ensure_template_settings(PDO $pdo): void
    {
        $defaults = [
            'receipt_email_subject' => 'Receipt {{receipt_number}} - {{site_name}}',
            'receipt_email_template' => '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="font-family:Arial,sans-serif;background:#F7F3EE;margin:0;padding:20px;"><div style="max-width:640px;margin:0 auto;background:#fff;border-radius:10px;overflow:hidden;"><div style="background:#231F1C;color:#B18247;text-align:center;padding:28px 34px;"><h1 style="margin:0;font-family:Georgia,serif;font-size:28px;">{{site_name}}</h1><p style="color:#F3ECE4;letter-spacing:.08em;text-transform:uppercase;margin:8px 0 0;font-size:12px;">Payment Receipt</p></div><div style="padding:28px 34px;color:#2A2723;"><p>Dear {{guest_name}},</p><p>Thank you for your payment. Your receipt is attached for your records.</p><table style="width:100%;border-collapse:collapse;background:#F7F3EE;border-radius:8px;overflow:hidden;"><tr><td style="padding:9px 12px;color:#5E554D;">Receipt No.</td><td style="padding:9px 12px;text-align:right;font-weight:700;">{{receipt_number}}</td></tr><tr><td style="padding:9px 12px;color:#5E554D;">Reference</td><td style="padding:9px 12px;text-align:right;">{{payment_reference}}</td></tr><tr><td style="padding:9px 12px;color:#5E554D;">Date</td><td style="padding:9px 12px;text-align:right;">{{payment_date}}</td></tr><tr><td style="padding:9px 12px;color:#5E554D;">Amount</td><td style="padding:9px 12px;text-align:right;font-weight:700;">{{total_amount}}</td></tr></table><p style="margin-top:22px;color:#5E554D;">Questions? Contact us at {{contact_email}}.</p></div></div></body></html>',
            'receipt_whatsapp_template' => 'Hello {{guest_name}}, your payment receipt {{receipt_number}} for {{total_amount}} at {{site_name}} is ready. Reference: {{payment_reference}}. Thank you.',
        ];

        $stmt = $pdo->prepare("INSERT INTO site_settings (setting_key, setting_value, setting_group) VALUES (?, ?, 'finance') ON DUPLICATE KEY UPDATE setting_key = setting_key");
        foreach ($defaults as $key => $value) {
            $stmt->execute([$key, $value]);
        }
    }
}

if (!function_exists('receipt_format_money')) {
    function receipt_format_money(float $amount, string $currencySymbol): string
    {
        return trim($currencySymbol) . ' ' . number_format($amount, 2);
    }
}

if (!function_exists('receipt_get_payment')) {
    function receipt_get_payment(PDO $pdo, int $paymentId): ?array
    {
        $stmt = $pdo->prepare("SELECT p.*, COALESCE(au.full_name, au.username, p.processed_by) AS recorded_by_name
            FROM payments p
            LEFT JOIN admin_users au ON au.id = p.recorded_by
            WHERE p.id = ? AND p.deleted_at IS NULL
            LIMIT 1");
        $stmt->execute([$paymentId]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        return $payment ?: null;
    }
}

if (!function_exists('rh_group_pay_siblings_cache')) {
    /** The per-request sibling cache (payment id => that payment's legs), by reference. */
    function &rh_group_pay_siblings_cache(): array
    {
        static $cache = [];
        return $cache;
    }
}

if (!function_exists('rh_group_pay_siblings_reset')) {
    /** Forget every cached sibling set (call after writing payments in the same request). */
    function rh_group_pay_siblings_reset(): void
    {
        $cache = &rh_group_pay_siblings_cache();
        $cache = [];
    }
}

if (!function_exists('rh_group_pay_siblings')) {
    /**
     * Every leg of the whole-group payment that $paymentId belongs to (admin/includes/group-payment.php
     * rh_group_pay_record writes one payments row per room). Read-only, no migration: legs are matched on what the
     * recorder writes to every leg in the same transaction: room payment, not deleted, not a refund, same payment
     * date, method and processed_by, the "Part of a whole-group payment of" note, created within 10 seconds, and a
     * booking of the same group (same root: primary_booking_id or itself). Only collected legs count (completed, paid,
     * refunded, partially_refunded: the statuses that have a receipt). Ordered by payment id.
     * A payment that is not a group leg returns [] (no query is run unless the note is on the row) or one row.
     * Per-request cache: one lookup serves every leg of the group (the Receipts list hydrates each row), stored under
     * every leg id it returned. $fresh = true, or rh_group_pay_siblings_reset(), bypasses it; a hit whose own leg no
     * longer matches the row passed in (amount or receipt number edited this request) is re-read.
     *
     * @return array<int,array{payment_id:int,booking_id:int,booking_reference:string,room:string,receipt_number:string,
     *     total_amount:float,cc_emails:string}>
     */
    function rh_group_pay_siblings(PDO $pdo, int $paymentId, ?array $payment = null, bool $fresh = false): array
    {
        $marker = 'Part of a whole-group payment of';
        if ($paymentId <= 0) {
            return [];
        }
        $cache = &rh_group_pay_siblings_cache();
        if (!$fresh && array_key_exists($paymentId, $cache)) {
            $hit = $cache[$paymentId];
            $own = null;
            foreach ($hit as $leg) {
                if ($leg['payment_id'] === $paymentId) { $own = $leg; break; }
            }
            $stale = $payment !== null && (int)($payment['id'] ?? 0) === $paymentId && (
                strpos((string)($payment['notes'] ?? ''), $marker) === false
                || ($own !== null && (abs($own['total_amount'] - round((float)($payment['total_amount'] ?? 0), 2)) > (float)BALANCE_TOLERANCE
                    || $own['receipt_number'] !== trim((string)($payment['receipt_number'] ?? '')))));
            if (!$stale) {
                return $hit;
            }
        }
        if ($payment === null || (int)($payment['id'] ?? 0) !== $paymentId || !array_key_exists('notes', $payment) || !array_key_exists('created_at', $payment)) {
            $ps = $pdo->prepare('SELECT * FROM payments WHERE id = ? AND deleted_at IS NULL');
            $ps->execute([$paymentId]);
            $payment = $ps->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$payment || (string)($payment['booking_type'] ?? '') !== 'room' || (int)($payment['booking_id'] ?? 0) <= 0
            || (string)($payment['payment_type'] ?? '') === 'refund' || !empty($payment['deleted_at'])
            || strpos((string)($payment['notes'] ?? ''), $marker) === false || (string)($payment['created_at'] ?? '') === '') {
            return [];
        }
        try {
            $rs = $pdo->prepare('SELECT COALESCE(NULLIF(primary_booking_id, 0), id) FROM bookings WHERE id = ?');
            $rs->execute([(int)$payment['booking_id']]);
            $root = (int)$rs->fetchColumn();
            if ($root <= 0) {
                return [];
            }
            // Room numbers in the same query, resolved like getBookingRoomLabel()/getBookingRooms(): the active
            // booking_rooms set, else the last released set, else bookings.individual_room_id; number else name.
            $lbl = "COALESCE(NULLIF(TRIM(ir.room_number), ''), ir.room_name, '')";
            $ord = "ORDER BY br.is_primary DESC, ir.room_number ASC, br.id ASC SEPARATOR '|~|'";
            $hasBr = !function_exists('bookingAvailabilityTableExists') || bookingAvailabilityTableExists('booking_rooms');
            $roomCols = ($hasBr
                ? ", (SELECT GROUP_CONCAT($lbl $ord) FROM booking_rooms br JOIN individual_rooms ir ON ir.id = br.individual_room_id
                        WHERE br.booking_id = b.id AND br.released_at IS NULL) AS rooms_active
                   , (SELECT GROUP_CONCAT($lbl $ord) FROM booking_rooms br JOIN individual_rooms ir ON ir.id = br.individual_room_id
                        WHERE br.booking_id = b.id AND br.released_at = (SELECT MAX(x.released_at) FROM booking_rooms x WHERE x.booking_id = b.id)) AS rooms_released"
                : ", NULL AS rooms_active, NULL AS rooms_released")
                . ", (SELECT $lbl FROM individual_rooms ir WHERE ir.id = b.individual_room_id) AS room_single";
            $st = $pdo->prepare("SELECT p.id, p.booking_id, p.booking_reference, p.receipt_number, p.total_amount, p.cc_emails,
                    b.booking_reference AS b_ref, r.name AS room_name $roomCols
                FROM payments p
                JOIN bookings b ON b.id = p.booking_id
                LEFT JOIN rooms r ON r.id = b.room_id
                WHERE p.booking_type = 'room' AND p.deleted_at IS NULL
                  AND COALESCE(p.payment_type, '') <> 'refund'
                  AND p.payment_status IN ('completed', 'paid', 'refunded', 'partially_refunded')
                  AND p.payment_date = ? AND p.payment_method = ? AND COALESCE(p.processed_by, '') = ?
                  AND p.notes LIKE ?
                  AND ABS(TIMESTAMPDIFF(SECOND, p.created_at, ?)) <= 10
                  AND COALESCE(NULLIF(b.primary_booking_id, 0), b.id) = ?
                ORDER BY p.id");
            $st->execute([
                (string)$payment['payment_date'], (string)$payment['payment_method'], (string)($payment['processed_by'] ?? ''),
                '%' . $marker . '%', (string)$payment['created_at'], $root,
            ]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $bid = (int)$row['booking_id'];
                $type = trim((string)($row['room_name'] ?? ''));
                $set = $row['rooms_active'] ?? null;
                if ($set === null) { $set = $row['rooms_released'] ?? null; }
                if ($set === null) { $set = $row['room_single'] ?? null; }
                $labels = array_values(array_unique(array_filter(array_map('trim', explode('|~|', (string)$set)), 'strlen')));
                $no = implode(' + ', $labels);
                $room = $no !== '' && stripos($type, $no) === false ? trim($type . ' - ' . $no, ' -') : $type;
                $out[] = [
                    'payment_id' => (int)$row['id'],
                    'booking_id' => $bid,
                    'booking_reference' => (string)($row['booking_reference'] ?: $row['b_ref']),
                    'room' => $room,
                    'receipt_number' => trim((string)($row['receipt_number'] ?? '')),
                    'total_amount' => round((float)$row['total_amount'], 2),
                    'cc_emails' => (string)($row['cc_emails'] ?? ''),
                ];
            }
            // The payment asked about must be one of its own legs; anything else is not a group leg.
            if (!in_array($paymentId, array_column($out, 'payment_id'), true)) {
                $cache[$paymentId] = [];
                return [];
            }
            foreach ($out as $leg) {
                $cache[$leg['payment_id']] = $out;
            }
            return $out;
        } catch (Throwable $e) {
            error_log('rh_group_pay_siblings failed for payment ' . $paymentId . ': ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('receipt_group_payment_context')) {
    /**
     * The 'group_payment' receipt context key: null for anything that is not a leg of a whole-group payment with at
     * least two legs; else the live total (sum of the legs' current total_amount, never the figure in the note, which
     * goes stale after Edit payment), the number of legs and one line per leg.
     */
    function receipt_group_payment_context(PDO $pdo, array $payment): ?array
    {
        if ((string)($payment['booking_type'] ?? '') !== 'room' || (string)($payment['payment_type'] ?? '') === 'refund'
            || strpos((string)($payment['notes'] ?? ''), 'Part of a whole-group payment of') === false) {
            return null;
        }
        $legs = rh_group_pay_siblings($pdo, (int)($payment['id'] ?? 0), $payment);
        if (count($legs) < 2) {
            return null;
        }
        return [
            'total' => round(array_sum(array_column($legs, 'total_amount')), 2),
            'count' => count($legs),
            'this_payment_id' => (int)$payment['id'],
            'legs' => $legs,
        ];
    }
}

if (!function_exists('receipt_shop_mode')) {
    /**
     * Shop / supermarket / retail till = the restaurant module is off (same test as isRestaurantEnabled(),
     * read straight from the setting so CLI scripts need no extra includes). Customer documents for till
     * sales then use neutral wording; a hotel with the restaurant on keeps the dining wording exactly.
     */
    function receipt_shop_mode(): bool
    {
        return (string)getSetting('restaurant_system_enabled', '1') !== '1';
    }
}

if (!function_exists('receipt_till_footer')) {
    /** Footer line of a till receipt: the hotel's own text wins; the default depends on restaurant vs shop. */
    function receipt_till_footer(): string
    {
        $dining = 'Thank you for dining with us!';
        $custom = trim((string)getSetting('restaurant_receipt_footer', ''));
        if (receipt_shop_mode()) {
            // The stock dining default (never customised) reads wrongly on a shop receipt.
            return ($custom === '' || $custom === $dining) ? 'Thank you for shopping with us!' : $custom;
        }
        return $custom !== '' ? $custom : $dining;
    }
}

if (!function_exists('receipt_hydrate_context')) {
    function receipt_hydrate_context(PDO $pdo, array $payment): array
    {
        $guestName = 'Guest';
        $guestEmail = '';
        $guestPhone = '';
        $description = ucfirst(str_replace('_', ' ', (string)($payment['booking_type'] ?? 'payment')));
        $orderItems = [];
        $orderTotals = [];
        $bookedRate = '';

        if (($payment['booking_type'] ?? '') === 'room' && !empty($payment['booking_id'])) {
            $stmt = $pdo->prepare("SELECT b.guest_name, b.guest_email, b.guest_phone, b.booking_reference, r.name AS room_name
                FROM bookings b
                LEFT JOIN rooms r ON r.id = b.room_id
                WHERE b.id = ?");
            $stmt->execute([(int)$payment['booking_id']]);
            $booking = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $guestName = (string)($booking['guest_name'] ?? $guestName);
            $guestEmail = (string)($booking['guest_email'] ?? '');
            $guestPhone = (string)($booking['guest_phone'] ?? '');
            $description = trim('Room booking ' . (string)($booking['booking_reference'] ?? $payment['booking_reference'] ?? '') . ' ' . (string)($booking['room_name'] ?? ''));
            // "Room: Superior Suite — K356,000 × 3 nights": the nightly price the booking was made at (owner 2026-11-09).
            // Guest document: no today's-price note.
            if (!function_exists('rh_booked_rate_for_booking')) {
                require_once __DIR__ . '/../includes/booked-rate.php';
            }
            // One receipt per room (owner 2026-11-13): a room of a group prints only its own room, guest, dates and
            // nights x booked rate, plus "Part of group REF (N rooms)"; a single booking prints as before (lines joined with "\n").
            $bookedRate = implode("\n", rh_booked_rate_room_receipt_lines($pdo, (int)$payment['booking_id']));
        } elseif (($payment['booking_type'] ?? '') === 'conference' && !empty($payment['booking_id'])) {
            try {
                // Column names differ between installs: pick what exists (a missing column used to fail the
                // whole query, leaving the receipt with no recipient so it was never emailed).
                $cols = receipt_table_columns($pdo, 'conference_inquiries');
                $pick = static function (array $names) use ($cols): string {
                    foreach ($names as $n) {
                        if (isset($cols[$n])) {
                            return $n;
                        }
                    }
                    return '';
                };
                $nameCol  = $pick(['contact_person', 'contact_name', 'company_name', 'organization_name']);
                $emailCol = $pick(['email', 'contact_email']);
                $phoneCol = $pick(['phone', 'contact_phone']);
                $refCol   = $pick(['inquiry_reference', 'enquiry_reference']);
                $stmt = $pdo->prepare('SELECT '
                    . ($nameCol !== '' ? "`{$nameCol}`" : "''") . ' AS guest_name, '
                    . ($emailCol !== '' ? "`{$emailCol}`" : "''") . ' AS guest_email, '
                    . ($phoneCol !== '' ? "`{$phoneCol}`" : "''") . ' AS guest_phone, '
                    . ($refCol !== '' ? "`{$refCol}`" : 'id') . ' AS ref FROM conference_inquiries WHERE id = ?');
                $stmt->execute([(int)$payment['booking_id']]);
                $booking = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $guestName = (string)($booking['guest_name'] ?? $guestName);
                $guestEmail = (string)($booking['guest_email'] ?? '');
                $guestPhone = (string)($booking['guest_phone'] ?? '');
                $description = 'Conference booking ' . (string)($booking['ref'] ?? $payment['booking_reference'] ?? '');
            } catch (Throwable $e) {
                $description = 'Conference payment ' . (string)($payment['booking_reference'] ?? '');
            }
        } elseif (in_array(($payment['booking_type'] ?? ''), ['gym', 'event'], true) && !empty($payment['booking_id'])) {
            try {
                $tbl = $payment['booking_type'] === 'gym' ? 'gym_inquiries' : 'event_inquiries';
                $stmt = $pdo->prepare("SELECT name, email, phone, reference_number FROM {$tbl} WHERE id = ?");
                $stmt->execute([(int)$payment['booking_id']]);
                $booking = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $guestName = (string)($booking['name'] ?? $guestName);
                $guestEmail = (string)($booking['email'] ?? '');
                $guestPhone = (string)($booking['phone'] ?? '');
                $description = ($payment['booking_type'] === 'gym' ? 'Gym booking ' : 'Event booking ')
                    . (string)($booking['reference_number'] ?? $payment['booking_reference'] ?? '');
            } catch (Throwable $e) {
                $description = ucfirst((string)$payment['booking_type']) . ' payment ' . (string)($payment['booking_reference'] ?? '');
            }
        } elseif (($payment['booking_type'] ?? '') === 'restaurant' && !empty($payment['booking_id'])) {
            try {
                $stmt = $pdo->prepare("SELECT id, reference, customer_name, customer_email, customer_phone, order_type, subtotal, discount_amount, service_charge, total_amount, split_count FROM stock_orders WHERE id = ?");
                $stmt->execute([(int)$payment['booking_id']]);
                $order = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $guestName = (string)($order['customer_name'] ?? $guestName);
                $guestEmail = (string)($order['customer_email'] ?? '');
                $guestPhone = (string)($order['customer_phone'] ?? '');
                $description = (receipt_shop_mode() ? 'Sale ' : 'Restaurant order ') . (string)($order['reference'] ?? $payment['booking_reference'] ?? '');
                // The till sale's lines, so the payment receipt PDF can list what was bought.
                if ($order) {
                    $itemStmt = $pdo->prepare("SELECT item_name, quantity, unit_price, line_total FROM stock_order_items WHERE order_id = ? AND kds_status <> 'void' ORDER BY id");
                    $itemStmt->execute([(int)$order['id']]);
                    $orderItems = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
                    $orderTotals = $order;
                }
            } catch (Throwable $e) {
                $description = (receipt_shop_mode() ? 'Sale' : 'Restaurant') . ' payment ' . (string)($payment['booking_reference'] ?? '');
            }
        }

        if ($guestName === '') {
            $guestName = 'Guest';
        }

        // Net without VAT and levy, levy share and true VAT rate for this row (room levy sits outside the VAT base)
        $syncLib = __DIR__ . '/../admin/includes/finance-account-sync.php';
        if (!function_exists('rh_payment_vat_lines') && is_file($syncLib)) {
            require_once $syncLib;
        }
        $vatSplit = function_exists('rh_payment_vat_lines') ? rh_payment_vat_lines($pdo, $payment) : null;

        // A payment corrected with "Edit payment" (admin/includes/payment-edit.php) keeps its receipt number; every copy
        // printed or emailed afterwards says "Corrected receipt". The marker is the receipt_events row, so it survives
        // every later regeneration of the PDF.
        $correctedAt = '';
        if ((string)($payment['payment_type'] ?? '') !== 'refund' && !empty($payment['id'])) {
            try {
                $cst = $pdo->prepare("SELECT MAX(created_at) FROM receipt_events WHERE payment_id = ? AND event_type = 'corrected'");
                $cst->execute([(int)$payment['id']]);
                $correctedAt = (string)($cst->fetchColumn() ?: '');
            } catch (Throwable $e) {
                $correctedAt = '';
            }
        }

        return [
            'corrected_at' => $correctedAt,
            'vat_split' => $vatSplit,
            'guest_name' => $guestName,
            'guest_email' => $guestEmail,
            'guest_phone' => $guestPhone,
            'description' => trim($description),
            'booked_rate' => $bookedRate,
            'order_items' => $orderItems,
            'order_totals' => $orderTotals,
            // Leg of a whole-group payment (owner 2026-11-20): the whole amount and every room's receipt; null otherwise.
            'group_payment' => receipt_group_payment_context($pdo, $payment),
        ];
    }
}

if (!function_exists('receipt_group_payment_lines')) {
    /**
     * Plain-text lines of the whole-group section shared by the receipt PDF and email body: the headline, then one
     * line per leg (booking ref - room - receipt number - amount, "(this receipt)" on the current leg).
     * [] when the context has no group payment.
     * @return string[]
     */
    function receipt_group_payment_lines(array $context, string $currency): array
    {
        $g = is_array($context['group_payment'] ?? null) ? $context['group_payment'] : null;
        if (!$g || (int)($g['count'] ?? 0) < 2) {
            return [];
        }
        $lines = ['Whole-group payment: ' . trim($currency) . ' ' . number_format((float)$g['total'], 2) . ' split across ' . (int)$g['count'] . ' rooms'];
        foreach ((array)$g['legs'] as $leg) {
            $parts = array_values(array_filter([
                (string)$leg['booking_reference'],
                (string)$leg['room'],
                'receipt ' . ((string)$leg['receipt_number'] !== '' ? (string)$leg['receipt_number'] : '-'),
                trim($currency) . ' ' . number_format((float)$leg['total_amount'], 2),
            ], static fn ($p) => trim($p) !== ''));
            $lines[] = implode(' - ', $parts) . ((int)$leg['payment_id'] === (int)($g['this_payment_id'] ?? 0) ? ' (this receipt)' : '');
        }
        return $lines;
    }
}

if (!function_exists('receipt_placeholders')) {
    function receipt_placeholders(PDO $pdo, array $payment, array $context): array
    {
        $currency = getSetting('currency_symbol', 'MWK');
        $siteName = getSetting('site_name', 'Hotel');
        $contactEmail = rh_guest_contact_email(); // never the sending mailbox
        $receiptNumber = (string)($payment['receipt_number'] ?? '');

        $vatEnabled  = in_array(getSetting('vat_enabled'), ['1', 1, true, 'true', 'on'], true);
        // Rate stored on this payment wins — a receipt re-sent after a rate
        // change must keep its original rate label.
        $vatRateNum  = (float)($payment['vat_rate'] ?? 0) > 0
            ? (float)$payment['vat_rate']
            : ($vatEnabled ? (float)getSetting('vat_rate') : 0.0);
        // Room rows: true VAT rate on the net without the tourism levy (the stored rate may be levy-diluted)
        $vatSplit    = is_array($context['vat_split'] ?? null) ? $context['vat_split'] : null;
        if ($vatSplit && (float)$vatSplit['levy'] > BALANCE_TOLERANCE && (float)$vatSplit['rate'] > 0) {
            $vatRateNum = (float)$vatSplit['rate'];
        }
        $vatNumStr   = (string)getSetting('vat_number', '');
        $vatNumHtml  = $vatNumStr !== ''
            ? '<p style="margin:8px 0 0;font-size:11px;color:#9b8f7e;text-align:center;">VAT Reg. No.: ' . htmlspecialchars($vatNumStr, ENT_QUOTES, 'UTF-8') . '</p>'
            : '';
        // Use public HTTPS URL — email clients (Gmail/Outlook) block data: URIs
        $logoSrc  = function_exists('hotel_email_logo_url') ? hotel_email_logo_url() : '';
        $logoHtml = $logoSrc !== ''
            ? '<img src="' . htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . '" style="max-width:110px;height:auto;display:block;margin:0 auto;">'
            : '';

        return [
            '{{site_name}}' => htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'),
            '{{guest_name}}' => htmlspecialchars((string)$context['guest_name'], ENT_QUOTES, 'UTF-8'),
            '{{guest_email}}' => htmlspecialchars((string)$context['guest_email'], ENT_QUOTES, 'UTF-8'),
            '{{guest_phone}}' => htmlspecialchars((string)$context['guest_phone'], ENT_QUOTES, 'UTF-8'),
            '{{receipt_number}}' => htmlspecialchars($receiptNumber, ENT_QUOTES, 'UTF-8'),
            '{{booking_type}}' => htmlspecialchars(ucwords(str_replace('_', ' ', (string)($payment['booking_type'] ?? ''))), ENT_QUOTES, 'UTF-8'),
            '{{payment_reference}}' => htmlspecialchars((string)($payment['payment_reference'] ?? ''), ENT_QUOTES, 'UTF-8'),
            '{{booking_reference}}' => htmlspecialchars((string)($payment['booking_reference'] ?? ''), ENT_QUOTES, 'UTF-8'),
            '{{payment_date}}' => !empty($payment['payment_date']) ? date('d M Y', strtotime((string)$payment['payment_date'])) : '',
            '{{payment_method}}' => htmlspecialchars(ucwords(str_replace('_', ' ', (string)($payment['payment_method'] ?? ''))), ENT_QUOTES, 'UTF-8'),
            '{{payment_type}}' => htmlspecialchars(ucwords(str_replace('_', ' ', (string)($payment['payment_type'] ?? ''))), ENT_QUOTES, 'UTF-8'),
            '{{payment_status}}' => htmlspecialchars(ucwords(str_replace('_', ' ', (string)($payment['payment_status'] ?? ''))), ENT_QUOTES, 'UTF-8'),
            '{{payment_amount}}' => htmlspecialchars(receipt_format_money((float)($payment['payment_amount'] ?? 0), $currency), ENT_QUOTES, 'UTF-8'),
            '{{vat_amount}}' => htmlspecialchars(vat_document_value(receipt_format_money((float)($payment['vat_amount'] ?? 0), $currency)), ENT_QUOTES, 'UTF-8'),
            '{{total_amount}}' => htmlspecialchars(receipt_format_money((float)($payment['total_amount'] ?? 0), $currency), ENT_QUOTES, 'UTF-8'),
            '{{description}}' => htmlspecialchars((string)$context['description'], ENT_QUOTES, 'UTF-8'),
            '{{contact_email}}' => htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'),
            '{{contact_phone}}' => htmlspecialchars((string)getSetting('phone_main', ''), ENT_QUOTES, 'UTF-8'),
            '{{address}}' => htmlspecialchars((string)getSetting('hotel_address', getSetting('address', '')), ENT_QUOTES, 'UTF-8'),
            '{{hotel_address}}' => htmlspecialchars((string)getSetting('hotel_address', getSetting('address', '')), ENT_QUOTES, 'UTF-8'),
            '{{vat_number}}'      => htmlspecialchars($vatNumStr, ENT_QUOTES, 'UTF-8'),
            '{{vat_rate}}'        => $vatRateNum > 0.0 ? rh_rate_label($vatRateNum) : '0',
            '{{vat_number_html}}' => $vatNumHtml,
            '{{logo_html}}'       => $logoHtml,
        ];
    }
}

if (!function_exists('receipt_log_event')) {
    function receipt_log_event(PDO $pdo, int $paymentId, ?string $receiptNumber, string $type, ?string $recipient, ?string $channel, ?string $note, ?array $user = null): void
    {
        try {
            $stmt = $pdo->prepare("INSERT INTO receipt_events (payment_id, receipt_number, event_type, recipient, channel, event_note, performed_by, performed_by_name)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $paymentId,
                $receiptNumber,
                $type,
                $recipient,
                $channel,
                $note,
                isset($user['id']) ? (int)$user['id'] : null,
                $user['full_name'] ?? ($user['username'] ?? null),
            ]);
        } catch (Throwable $e) {
            error_log('receipt_log_event failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('receipt_email_parts')) {
    /**
     * The pieces of the payment receipt email, worked out once: hotel header bits, the REFUND / CORRECTED banner,
     * detail rows, totals rows (VAT at the payment's own rate, levy split, tip), whole-group block and footer.
     * Shared by the POS-style body (template switched off) and {{receipt_details_html}} in the payment_receipt template.
     */
    function receipt_email_parts(array $payment, array $context): array
    {
        $currency    = getSetting('currency_symbol', 'MWK');
        $siteName    = getSetting('site_name', 'Hotel');
        $address     = trim((string)getSetting('hotel_address', getSetting('address', '')));
        $phone       = trim((string)getSetting('hotel_phone', getSetting('phone_main', '')));
        $email       = rh_guest_contact_email(); // never the sending mailbox
        $footer      = trim((string)getSetting('receipt_footer', getSetting('payment_terms', 'Thank you for your payment.')));
        $vatEnabled  = in_array(getSetting('vat_enabled'), ['1', 1, true, 'true', 'on'], true);
        $vatRate     = $vatEnabled ? (float)getSetting('vat_rate') : 0.0;
        $vatNumber   = trim((string)getSetting('vat_number', ''));

        $receiptNumber = htmlspecialchars((string)($payment['receipt_number'] ?? ''), ENT_QUOTES, 'UTF-8');
        $payRef        = htmlspecialchars((string)($payment['payment_reference'] ?? ''), ENT_QUOTES, 'UTF-8');
        $bookingRef    = htmlspecialchars((string)($payment['booking_reference'] ?? ''), ENT_QUOTES, 'UTF-8');
        $date          = !empty($payment['payment_date']) ? date('d M Y', strtotime((string)$payment['payment_date'])) : date('d M Y');
        $guestName     = htmlspecialchars((string)($context['guest_name'] ?? 'Guest'), ENT_QUOTES, 'UTF-8');
        $guestEmail    = htmlspecialchars((string)($context['guest_email'] ?? ''), ENT_QUOTES, 'UTF-8');
        $guestPhone    = htmlspecialchars((string)($context['guest_phone'] ?? ''), ENT_QUOTES, 'UTF-8');
        $method        = htmlspecialchars(ucwords(str_replace('_', ' ', (string)($payment['payment_method'] ?? ''))), ENT_QUOTES, 'UTF-8');
        $recordedBy    = htmlspecialchars((string)($payment['recorded_by_name'] ?? $payment['processed_by'] ?? ''), ENT_QUOTES, 'UTF-8');
        $description   = htmlspecialchars((string)($context['description'] ?? ''), ENT_QUOTES, 'UTF-8');
        $netAmount     = (float)($payment['payment_amount'] ?? 0);
        $vatAmount     = (float)($payment['vat_amount'] ?? 0);
        $totalAmount   = (float)($payment['total_amount'] ?? 0);
        // Label the VAT line with the rate stored on THIS payment, not the
        // current setting — old receipts must not re-label after a rate change.
        if ((float)($payment['vat_rate'] ?? 0) > 0) {
            $vatRate = (float)$payment['vat_rate'];
        }
        $tipAmount     = (float)($payment['tip_amount'] ?? 0);
        $isRefund      = (string)($payment['payment_type'] ?? '') === 'refund';
        // Room rows: payment_amount = net + tourism levy (levy is outside the VAT base). Show the levy on its
        // own line and the true VAT rate on the net without levy.
        $vatSplit      = is_array($context['vat_split'] ?? null) ? $context['vat_split'] : null;
        $levyShare     = $vatSplit ? (float)$vatSplit['levy'] : 0.0;
        $hasLevy       = $levyShare > BALANCE_TOLERANCE;
        if ($hasLevy) {
            $netAmount = (float)$vatSplit['net'];
            if ((float)$vatSplit['rate'] > 0) {
                $vatRate = (float)$vatSplit['rate'];
            }
        }

        // Logo: use public HTTPS URL only — CID/data-URI embedding causes PNG attachment artefact
        $logoUrl  = function_exists('hotel_email_logo_url') ? hotel_email_logo_url() : '';
        $logoHtml = $logoUrl !== ''
            ? '<img src="' . htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . '" style="max-height:64px;width:auto;display:block;margin:0 auto 10px;">'
            : '';

        $voidBanner = $isRefund
            ? '<div style="background:#fde7e9;border:2px solid #c82333;color:#721c24;padding:10px;text-align:center;font-weight:700;letter-spacing:2px;margin:0 0 12px;">REFUND</div>'
            : '';
        if (!$isRefund && (string)($context['corrected_at'] ?? '') !== '') {
            $voidBanner = '<div style="background:#F7F3EE;border:2px solid #8B7355;color:#5E554D;padding:10px;text-align:center;font-weight:700;letter-spacing:2px;margin:0 0 12px;">CORRECTED RECEIPT</div>'
                . '<p style="margin:0 0 12px;text-align:center;font-size:12px;color:#5E554D;">This replaces the earlier copy of receipt ' . $receiptNumber . '. The amount below is the correct one.</p>';
        }

        // Detail rows
        $details = '';
        $details .= '<tr><td style="padding:4px 0;"><strong>Receipt #</strong></td><td align="right" style="padding:4px 0;">' . $receiptNumber . '</td></tr>';
        $details .= '<tr><td style="padding:4px 0;"><strong>Date</strong></td><td align="right" style="padding:4px 0;">' . $date . '</td></tr>';
        if ($bookingRef !== '' && $bookingRef !== $payRef) {
            $details .= '<tr><td style="padding:4px 0;"><strong>' . ((string)($payment['booking_type'] ?? '') === 'restaurant' ? 'Order #' : 'Booking ref') . '</strong></td><td align="right" style="padding:4px 0;">' . $bookingRef . '</td></tr>';
        }
        $details .= '<tr><td style="padding:4px 0;"><strong>Payment ref</strong></td><td align="right" style="padding:4px 0;">' . $payRef . '</td></tr>';
        $details .= '<tr><td style="padding:4px 0;"><strong>Guest</strong></td><td align="right" style="padding:4px 0;">' . $guestName . '</td></tr>';
        if ($guestEmail !== '') {
            $details .= '<tr><td style="padding:4px 0;"><strong>Email</strong></td><td align="right" style="padding:4px 0;">' . $guestEmail . '</td></tr>';
        }
        if ($guestPhone !== '') {
            $details .= '<tr><td style="padding:4px 0;"><strong>Phone</strong></td><td align="right" style="padding:4px 0;">' . $guestPhone . '</td></tr>';
        }
        if ($description !== '') {
            $details .= '<tr><td style="padding:4px 0;"><strong>For</strong></td><td align="right" style="padding:4px 0;">' . $description . '</td></tr>';
        }
        if ($recordedBy !== '') {
            $details .= '<tr><td style="padding:4px 0;"><strong>Recorded by</strong></td><td align="right" style="padding:4px 0;">' . $recordedBy . '</td></tr>';
        }

        // Totals
        $grandTotal  = $totalAmount + $tipAmount;
        // Same VAT presentation as the receipt PDF (receipt_render_payment_pdf_html): exclusive itemises net +
        // VAT; inclusive prints only the "prices include VAT at x%" note (never a net/VAT split); off prints none.
        $vatDocMode  = function_exists('vat_mode') ? vat_mode() : 'off';
        $totalsHtml  = '';
        if ($vatDocMode === 'exclusive') {
            $totalsHtml .= '<tr><td style="padding:6px 10px;border-bottom:1px solid #e8e0d5;border-right:1px solid #d9cec1;">' . ($hasLevy ? 'Net (excl. VAT and levy)' : 'Sub-total (net)') . '</td>';
            $totalsHtml .= '<td align="right" style="padding:6px 10px;border-bottom:1px solid #e8e0d5;white-space:nowrap;">' . $currency . ' ' . number_format($netAmount, 2) . '</td></tr>';
        }
        if ($vatDocMode === 'exclusive' && $vatAmount > 0) {
            $vatLabel = 'VAT' . ($vatRate > 0 ? ' (' . rh_rate_label((float)$vatRate) . '%)' : '');
            $totalsHtml .= '<tr><td style="padding:6px 10px;border-bottom:1px solid #e8e0d5;border-right:1px solid #d9cec1;">' . htmlspecialchars($vatLabel, ENT_QUOTES, 'UTF-8') . '</td>';
            $totalsHtml .= '<td align="right" style="padding:6px 10px;border-bottom:1px solid #e8e0d5;white-space:nowrap;">' . $currency . ' ' . number_format($vatAmount, 2) . '</td></tr>';
        }
        if ($vatDocMode === 'exclusive' && $hasLevy) {
            $totalsHtml .= '<tr><td style="padding:6px 10px;border-bottom:1px solid #e8e0d5;border-right:1px solid #d9cec1;">Tourism levy</td>';
            $totalsHtml .= '<td align="right" style="padding:6px 10px;border-bottom:1px solid #e8e0d5;white-space:nowrap;">' . $currency . ' ' . number_format($levyShare, 2) . '</td></tr>';
        }
        if ($vatDocMode === 'inclusive') {
            $noteRate = $vatRate > 0 ? $vatRate : (float)getSetting('vat_rate', 0);
            if ($noteRate > 0) {
                $totalsHtml .= '<tr><td colspan="2" style="padding:6px 10px;border-bottom:1px solid #e8e0d5;font-size:11px;color:#7C6E5B;text-align:right;">All prices include VAT at ' . htmlspecialchars(rtrim(rtrim(number_format($noteRate, 2), '0'), '.'), ENT_QUOTES, 'UTF-8') . '%</td></tr>';
            }
        }
        if ($tipAmount > 0) {
            $totalsHtml .= '<tr><td style="padding:6px 10px;border-bottom:1px solid #e8e0d5;border-right:1px solid #d9cec1;color:#059669;font-weight:600;">Tip</td>';
            $totalsHtml .= '<td align="right" style="padding:6px 10px;border-bottom:1px solid #e8e0d5;color:#059669;font-weight:600;white-space:nowrap;">+ ' . $currency . ' ' . number_format($tipAmount, 2) . '</td></tr>';
        }
        $totalsHtml .= '<tr style="background:#3f3933;"><td style="padding:8px 10px;font-weight:700;color:#ffffff;border-right:1px solid #5a534c;">' . ($isRefund ? 'REFUNDED' : ($tipAmount > 0 ? 'GRAND TOTAL' : 'TOTAL RECEIVED')) . '</td>';
        $totalsHtml .= '<td align="right" style="padding:8px 10px;font-weight:700;font-size:15px;color:#D5B37C;white-space:nowrap;">' . $currency . ' ' . number_format($grandTotal, 2) . '</td></tr>';
        $totalsHtml .= '<tr><td colspan="2" style="padding:6px 10px;font-size:12px;color:#5a534c;border-top:1px solid #d9cec1;">Paid via: ' . $method . '</td></tr>';
        if ($vatNumber !== '') {
            $totalsHtml .= '<tr><td colspan="2" style="padding:4px 10px;font-size:11px;color:#7C6E5B;">VAT Reg. No.: ' . htmlspecialchars($vatNumber, ENT_QUOTES, 'UTF-8') . '</td></tr>';
        }

        $footerHtml = htmlspecialchars($footer, ENT_QUOTES, 'UTF-8');

        // Leg of a whole-group payment: the whole amount and every room's receipt, below the totals (never a totals row).
        $groupHtml = '';
        $groupLines = receipt_group_payment_lines($context, (string)$currency);
        if ($groupLines) {
            $groupHtml = '<tr><td style="padding:14px 24px 0;"><div style="clear:both;background:#F7F3EE;border:1px solid #e8e0d5;border-radius:8px;padding:10px 12px;font-size:12px;color:#3f3933;line-height:1.6;">'
                . '<strong>' . htmlspecialchars(array_shift($groupLines), ENT_QUOTES, 'UTF-8') . '</strong>';
            foreach ($groupLines as $gl) {
                $groupHtml .= '<br>' . htmlspecialchars($gl, ENT_QUOTES, 'UTF-8');
            }
            $groupHtml .= '</div></td></tr>';
        }

        return [
            'siteName' => $siteName, 'address' => $address, 'phone' => $phone, 'email' => $email, 'logoHtml' => $logoHtml,
            'voidBanner' => $voidBanner, 'details' => $details, 'totalsHtml' => $totalsHtml, 'groupHtml' => $groupHtml,
            'footerHtml' => $footerHtml, 'receiptNumber' => $receiptNumber,
        ];
    }
}

if (!function_exists('receipt_build_pos_style_html_raw')) {
    /**
     * Build a clean POS-receipt-style HTML document for a payment record.
     * Visual design mirrors buildReceiptHtml() in stock-receipt.php.
     * The receipt email body when the payment_receipt template is switched off.
     */
    function receipt_build_pos_style_html_raw(array $payment, array $context, PDO $pdo): string
    {
        $p = receipt_email_parts($payment, $context);
        $siteName = $p['siteName']; $address = $p['address']; $phone = $p['phone']; $email = $p['email'];
        $logoHtml = $p['logoHtml']; $voidBanner = $p['voidBanner']; $details = $p['details'];
        $totalsHtml = $p['totalsHtml']; $groupHtml = $p['groupHtml']; $footerHtml = $p['footerHtml'];
        $receiptNumber = $p['receiptNumber'];

        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Receipt ' . $receiptNumber . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f7f3ee;font-family:Arial,Helvetica,sans-serif;color:#1f1c18;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;background:#f7f3ee;padding:22px 10px;">'
            . '<tr><td align="center">'
            . '<table role="presentation" width="600" cellspacing="0" cellpadding="0" style="width:100%;max-width:600px;background:#ffffff;border:1px solid #ece3d9;border-radius:12px;overflow:hidden;">'
            . '<tr><td style="padding:18px 24px 16px;border-bottom:1px solid #ede7df;text-align:center;">'
            . $voidBanner
            . $logoHtml
            . '<h1 style="margin:0;color:#8B7355;font-size:22px;font-weight:600;">' . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . '</h1>'
            . ($address ? '<div style="margin-top:6px;font-size:12px;color:#5a534c;">' . htmlspecialchars($address, ENT_QUOTES, 'UTF-8') . '</div>' : '')
            . ($phone ? '<div style="margin-top:2px;font-size:12px;color:#5a534c;">Tel: ' . htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') . ($email ? ' · ' . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') : '') . '</div>' : '')
            . '<div style="margin-top:10px;font-size:11px;letter-spacing:0.12em;font-weight:700;color:#8B7355;">PAYMENT RECEIPT</div>'
            . '</td></tr>'
            . '<tr><td style="padding:16px 24px 10px;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:12px;color:#3f3933;">'
            . $details
            . '</table>'
            . '</td></tr>'
            . '<tr><td style="padding:8px 24px 0;">'
            . '<table role="presentation" align="right" cellspacing="0" cellpadding="0" style="font-size:13px;color:#3f3933;min-width:280px;border-collapse:collapse;border:1px solid #d9cec1;">'
            . $totalsHtml
            . '</table>'
            . '</td></tr>'
            . $groupHtml
            . '<tr><td style="padding:18px 24px 22px;">'
            . '<div style="border-top:1px dashed #d9cec1;padding-top:10px;text-align:center;font-size:12px;color:#6a645d;line-height:1.5;">' . $footerHtml . '</div>'
            . '</td></tr>'
            . '</table>'
            . '</td></tr>'
            . '</table>'
            . '</body></html>';
    }
}


/* ═══════════════════════════════════════════════════════════════════════
 * Restaurant order receipt (CLI-safe: no admin session needed)
 * Email/print body + PDF attachment built on the shared document theme.
 * ═══════════════════════════════════════════════════════════════════════ */

if (!function_exists('receipt_h')) {
    /** Null-safe htmlspecialchars (strict_types friendly). Extra args are accepted and ignored. */
    function receipt_h($value, $flags = null, $encoding = null): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('receipt_apply_theme')) {
    /**
     * Re-colour a legacy receipt HTML body with the shared brand tokens so the email body
     * and the PDF share one palette. Structure is untouched.
     */
    function receipt_apply_theme(string $html): string
    {
        $c = hotel_brand_tokens()['colors'];
        return strtr($html, [
            'background:#f7f3ee'  => 'background:' . $c['page'],
            'background:#ffffff;border:1px solid #ece3d9;border-radius:12px;overflow:hidden;' => 'background:' . $c['card'] . ';border:1px solid ' . $c['rule'] . ';',
            'background:#3f3933'  => 'background:' . $c['accent'],
            'background:#8B7355'  => 'background:' . $c['accent'],
            'background:#faf7f3'  => 'background:' . $c['panel'],
            'background:#f5f0ea'  => 'background:' . $c['panel'],
            'background:#fde7e9'  => 'background:' . $c['danger_bg'],
            '#D5B37C'             => '#ffffff',
            '#8B7355'             => $c['accent'],
            '#3f3933'             => $c['text'],
            '#1f1c18'             => $c['text'],
            '#374151'             => $c['text'],
            '#5a534c'             => $c['muted_dark'],
            '#6a645d'             => $c['muted_dark'],
            '#7a6f63'             => $c['muted_dark'],
            '#7C6E5B'             => $c['muted_dark'],
            '#9b8f7e'             => $c['muted'],
            '#d9cec1'             => $c['rule'],
            '#e8e0d5'             => $c['rule'],
            '#ede7df'             => $c['rule'],
            '#ece3d9'             => $c['rule'],
            '#e0d8ce'             => $c['rule'],
            '#9A8775'             => $c['rule'],
            '#6d5a44'             => $c['muted_dark'],
            '#c82333'             => $c['danger'],
            '#721c24'             => $c['danger'],
            '#b3261e'             => $c['danger'],
            '#059669'             => $c['success'],
        ]);
    }
}

if (!function_exists('receipt_build_restaurant_email_html_raw')) {
    function receipt_build_restaurant_email_html_raw(array $order, array $items, array $ctx): string
    {
        $cur = $ctx['currency'];
        $site = receipt_h($ctx['site']);
        $addr = receipt_h($ctx['address']);
        $phone = receipt_h($ctx['phone']);
        $email = receipt_h($ctx['email']);
        $footer = receipt_h($ctx['footer']);
        $invNum = receipt_h($order['invoice_number'] ?? '');
        $ref    = receipt_h($order['reference']);
        // The receipt number is the payment's RCP number; the order reference is printed separately as "Order #".
        $rcpNum = receipt_h($ctx['receipt_numbers'] ?? '');
        $date   = $order['paid_at'] ? date('Y-m-d H:i', strtotime($order['paid_at'])) : date('Y-m-d H:i', strtotime($order['created_at']));
        $cust   = receipt_h($order['customer_name'] ?: 'Walk-in customer');
        $custEm = receipt_h($order['customer_email'] ?: '');
        $custPh = receipt_h($order['customer_phone'] ?: '');
        $isRoomService = ($order['order_type'] ?? '') === 'room_service';
        $orderType = receipt_h(ucfirst(str_replace('_', ' ', $order['order_type'])));
        $rawTableNo = (string)($order['table_number'] ?: '');
        $roomNumber = trim((string)($order['room_number'] ?? ''));
        if ($isRoomService && $roomNumber === '' && $rawTableNo !== '') {
            $roomNumber = trim(preg_replace('/^Room\s+/i', '', $rawTableNo));
        }
        $tableNo = receipt_h($rawTableNo);
        $roomNo = receipt_h($roomNumber);
        $cashier    = receipt_h($ctx['cashier'] ?: '');
        $splitLegs  = $ctx['split_legs'] ?? [];
        $receiptByLeg = is_array($ctx['receipt_by_leg'] ?? null) ? $ctx['receipt_by_leg'] : [];
        $notes  = receipt_h($order['notes'] ?: '');
        $method = receipt_h(ucwords(str_replace('_', ' ', $order['payment_method'] ?: '—')));
        $statusLabel = receipt_h(ucfirst($order['status']));
        $isVoid = in_array($order['status'], ['voided', 'cancelled'], true);
    
        $rows = '';
        foreach ($items as $it) {
            $noteRow = !empty($it['notes']) ? '<div style="font-size:11px;color:#8B7355;font-style:italic;">→ ' . receipt_h($it['notes']) . '</div>' : '';
            $rows .= '<tr>'
                . '<td style="padding:6px 8px;border:1px solid #e0d8ce;">' . receipt_h($it['item_name']) . $noteRow . '</td>'
                . '<td style="padding:6px 8px;border:1px solid #e0d8ce;text-align:right;white-space:nowrap;">' . number_format((float)$it['quantity'], 2) . '</td>'
                . '<td style="padding:6px 8px;border:1px solid #e0d8ce;text-align:right;white-space:nowrap;">' . $cur . ' ' . number_format((float)$it['unit_price'], 2) . '</td>'
                . '<td style="padding:6px 8px;border:1px solid #e0d8ce;text-align:right;white-space:nowrap;">' . $cur . ' ' . number_format((float)$it['line_total'], 2) . '</td>'
                . '</tr>';
        }
    
        $subtotal   = (float)$order['subtotal'] ?: array_sum(array_map(fn($i) => (float)$i['line_total'], $items));
        $discount   = (float)$order['discount_amount'];
        $service    = (float)$order['service_charge'];
        $tax        = (float)$order['tax_amount'];
        $total      = (float)$order['total_amount'];
        $tip        = (float)($order['tip_amount'] ?? 0);
        $splitCount = max(1, (int)($order['split_count'] ?? 1));
        $grandTotal = $total + $tip;
        $tendered   = $order['tendered_amount'] !== null ? (float)$order['tendered_amount'] : null;
        $change     = $order['change_due'] !== null ? (float)$order['change_due'] : null;
    
        $extras = '';
        if ($order['payment_method'] === 'mobile_money' && $order['mobile_wallet_reference']) {
            $extras .= '<div>Mobile: ' . receipt_h($order['mobile_wallet_provider']) . ' · Ref ' . receipt_h($order['mobile_wallet_reference']) . '</div>';
        } elseif ($order['payment_method'] === 'card_manual' && ($order['card_last4'] || $order['card_auth_code'])) {     // last 4 optional since 2026-12-02
            $extras .= '<div>Card: ' . implode(' · ', array_filter([$order['card_last4'] ? '···· ' . receipt_h($order['card_last4']) : '', $order['card_auth_code'] ? 'Auth ' . receipt_h($order['card_auth_code']) : ''])) . '</div>';
        }
    
        $voidBanner = '';
        if ($isVoid) {
            $voidBanner = '<div style="background:#fde7e9;border:2px solid #c82333;color:#721c24;padding:10px;text-align:center;font-weight:700;letter-spacing:2px;margin:0 0 12px;">VOID / NOT VALID</div>';
        }
    
        // Logo via public HTTPS URL so hotel_embed_logo_cid() can reference it (prevents orphaned PNG attachment)
        $logoUrl  = function_exists('hotel_email_logo_url') ? hotel_email_logo_url() : '';
        $logoHtml = $logoUrl !== ''
            ? '<img src="' . receipt_h($logoUrl, ENT_QUOTES, 'UTF-8') . '" alt="' . $site . '" style="max-height:60px;width:auto;display:block;margin:0 auto 10px;">'
            : '';
    
        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Receipt ' . ($rcpNum !== '' ? $rcpNum : $ref) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f7f3ee;font-family:Arial,Helvetica,sans-serif;color:#1f1c18;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;background:#f7f3ee;padding:22px 10px;">'
            . '<tr><td align="center">'
            . '<table role="presentation" width="640" cellspacing="0" cellpadding="0" style="width:100%;max-width:640px;background:#ffffff;border:1px solid #ece3d9;border-radius:12px;overflow:hidden;">'
            . '<tr><td style="padding:18px 24px 16px;border-bottom:1px solid #ede7df;text-align:center;">'
            . $voidBanner
            . $logoHtml
            . '<h1 style="margin:0;color:#8B7355;font-size:24px;font-weight:600;">' . $site . '</h1>'
            . ($addr ? '<div style="margin-top:6px;font-size:12px;color:#5a534c;">' . $addr . '</div>' : '')
            . ($phone ? '<div style="margin-top:2px;font-size:12px;color:#5a534c;">Tel: ' . $phone . ($email ? ' · Email: ' . $email : '') . '</div>' : '')
            . '<div style="margin-top:10px;font-size:12px;letter-spacing:0.12em;font-weight:700;color:#8B7355;">' . (receipt_shop_mode() ? 'RECEIPT' : 'RESTAURANT RECEIPT') . '</div>'
            . '</td></tr>'
            . '<tr><td style="padding:16px 24px 10px;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:12px;color:#3f3933;">'
            . ($rcpNum !== '' ? '<tr><td style="padding:4px 0;"><strong>Receipt #</strong></td><td align="right" style="padding:4px 0;">' . $rcpNum . '</td></tr>' : '')
            . '<tr><td style="padding:4px 0;"><strong>Order #</strong></td><td align="right" style="padding:4px 0;">' . $ref . '</td></tr>'
            . ($invNum ? '<tr><td style="padding:4px 0;"><strong>Invoice #</strong></td><td align="right" style="padding:4px 0;">' . $invNum . '</td></tr>' : '')
            . '<tr><td style="padding:4px 0;"><strong>Date</strong></td><td align="right" style="padding:4px 0;">' . receipt_h($date) . '</td></tr>'
            . '<tr><td style="padding:4px 0;"><strong>Order type</strong></td><td align="right" style="padding:4px 0;">' . $orderType . (!$isRoomService && $tableNo ? ' · Table ' . $tableNo : '') . '</td></tr>'
            . ($isRoomService ? '<tr><td style="padding:4px 0;"><strong>Room</strong></td><td align="right" style="padding:4px 0;">' . ($roomNo ?: 'Not linked') . '</td></tr>' : '')
            . ($isRoomService && !empty($order['booking_reference']) ? '<tr><td style="padding:4px 0;"><strong>Booking</strong></td><td align="right" style="padding:4px 0;">' . receipt_h((string)$order['booking_reference']) . '</td></tr>' : '')
            . '<tr><td style="padding:4px 0;"><strong>Customer</strong></td><td align="right" style="padding:4px 0;">' . $cust . '</td></tr>'
            . ($custEm ? '<tr><td style="padding:4px 0;"><strong>Email</strong></td><td align="right" style="padding:4px 0;">' . $custEm . '</td></tr>' : '')
            . ($custPh ? '<tr><td style="padding:4px 0;"><strong>Phone</strong></td><td align="right" style="padding:4px 0;">' . $custPh . '</td></tr>' : '')
            . ($cashier ? '<tr><td style="padding:4px 0;"><strong>Cashier</strong></td><td align="right" style="padding:4px 0;">' . $cashier . '</td></tr>' : '')
            . '<tr><td style="padding:4px 0;"><strong>Status</strong></td><td align="right" style="padding:4px 0;">' . $statusLabel . '</td></tr>'
            . '</table>'
            . '</td></tr>'
            . '<tr><td style="padding:8px 24px 0;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;font-size:13px;border:1px solid #d9cec1;">'
            . '<thead><tr style="background:#8B7355;"><th style="padding:8px 8px 8px 8px;text-align:left;color:#ffffff;border-right:1px solid #9A8775;border-bottom:2px solid #6d5a44;">Item</th><th style="padding:8px;text-align:right;color:#ffffff;border-right:1px solid #9A8775;border-bottom:2px solid #6d5a44;white-space:nowrap;">Qty</th><th style="padding:8px;text-align:right;color:#ffffff;border-right:1px solid #9A8775;border-bottom:2px solid #6d5a44;white-space:nowrap;">Unit Price</th><th style="padding:8px;text-align:right;color:#ffffff;border-bottom:2px solid #6d5a44;white-space:nowrap;">Line Total</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '</table>'
            . '</td></tr>'
            . '<tr><td style="padding:14px 24px 0;">'
            . '<table role="presentation" align="right" cellspacing="0" cellpadding="0" style="font-size:13px;color:#3f3933;min-width:300px;border-collapse:collapse;border:1px solid #d9cec1;">'
            . '<tr><td style="padding:6px 10px;border-bottom:1px solid #e8e0d5;border-right:1px solid #d9cec1;">Subtotal</td><td align="right" style="padding:6px 10px;border-bottom:1px solid #e8e0d5;white-space:nowrap;">' . $cur . ' ' . number_format($subtotal, 2) . '</td></tr>'
            . ($discount > 0 ? '<tr><td style="padding:6px 10px;border-bottom:1px solid #e8e0d5;border-right:1px solid #d9cec1;">Discount' . ($order['discount_reason'] ? ' (' . receipt_h($order['discount_reason']) . ')' : '') . '</td><td align="right" style="padding:6px 10px;border-bottom:1px solid #e8e0d5;color:#b3261e;white-space:nowrap;">−' . $cur . ' ' . number_format($discount, 2) . '</td></tr>' : '')
            . ($service > 0 ? '<tr><td style="padding:6px 10px;border-bottom:1px solid #e8e0d5;border-right:1px solid #d9cec1;">Service charge</td><td align="right" style="padding:6px 10px;border-bottom:1px solid #e8e0d5;white-space:nowrap;">' . $cur . ' ' . number_format($service, 2) . '</td></tr>' : '')
            . ($tax > 0 ? '<tr><td style="padding:6px 10px;border-bottom:1px solid #e8e0d5;border-right:1px solid #d9cec1;">Tax</td><td align="right" style="padding:6px 10px;border-bottom:1px solid #e8e0d5;white-space:nowrap;">' . $cur . ' ' . number_format($tax, 2) . '</td></tr>' : '')
            . ($tip > 0 ? '<tr><td style="padding:6px 10px;border-bottom:1px solid #e8e0d5;border-right:1px solid #d9cec1;color:#059669;font-weight:600;">Tip</td><td align="right" style="padding:6px 10px;border-bottom:1px solid #e8e0d5;color:#059669;font-weight:600;white-space:nowrap;">+ ' . $cur . ' ' . number_format($tip, 2) . '</td></tr>' : '')
            . '<tr style="background:#3f3933;"><td style="padding:8px 10px;font-weight:700;color:#ffffff;border-right:1px solid #5a534c;">' . ($tip > 0 ? 'GRAND TOTAL' : 'TOTAL') . '</td><td align="right" style="padding:8px 10px;font-weight:700;font-size:15px;color:#D5B37C;white-space:nowrap;">' . $cur . ' ' . number_format($grandTotal, 2) . '</td></tr>'
            . (function_exists('vat_document_note') && vat_document_note() !== '' ? '<tr><td colspan="2" style="padding:6px 10px;font-size:11px;color:#7a6f63;text-align:center;">' . receipt_h(vat_document_note(), ENT_QUOTES, 'UTF-8') . '</td></tr>' : '')
            . ($splitCount > 1 ? '<tr><td colspan="2" style="padding:5px 10px;font-size:12px;color:#5a534c;background:#faf7f3;border-top:1px solid #e8e0d5;"><i class="fas fa-users"></i> Split ' . $splitCount . ' ways — ' . $cur . ' ' . number_format($total / $splitCount, 2) . ' each</td></tr>' : '')
            . '<tr><td colspan="2" style="padding:6px 10px;font-size:12px;color:#5a534c;border-top:1px solid #d9cec1;">Paid via: ' . $method . '</td></tr>'
            . ($tendered !== null ? '<tr><td style="padding:4px 10px;border-right:1px solid #d9cec1;">Tendered</td><td align="right" style="padding:4px 10px;white-space:nowrap;">' . $cur . ' ' . number_format($tendered, 2) . '</td></tr>' : '')
            . ($change !== null && $change > 0 ? '<tr><td style="padding:4px 10px;border-top:1px solid #e8e0d5;border-right:1px solid #d9cec1;">Change</td><td align="right" style="padding:4px 10px;border-top:1px solid #e8e0d5;white-space:nowrap;">' . $cur . ' ' . number_format($change, 2) . '</td></tr>' : '')
            . ($extras ? '<tr><td colspan="2" style="padding:4px 10px;font-size:11px;color:#5a534c;">' . $extras . '</td></tr>' : '')
            . '</table>'
            . '</td></tr>'
            . (!empty($splitLegs) ? (function() use ($splitLegs, $cur, $receiptByLeg): string {
                $rows = '';
                $methodNames = ['cash' => 'Cash', 'mobile_money' => 'Mobile Money', 'card_manual' => 'Card (manual)', 'card_pos' => 'Card POS', 'other' => 'Other'];
                foreach ($splitLegs as $leg) {
                    $legMethod = receipt_h($methodNames[$leg['payment_method']] ?? ucwords(str_replace('_', ' ', $leg['payment_method'])));
                    $legAmt = (float)$leg['split_amount'] + (float)$leg['tip_amount'];
                    $tipNote = (float)$leg['tip_amount'] > 0 ? ' <span style="color:#059669;">(+tip ' . $cur . ' ' . number_format((float)$leg['tip_amount'], 2) . ')</span>' : '';
                    $changeNote = ($leg['change_due'] !== null && (float)$leg['change_due'] > 0) ? ' · Chg ' . $cur . ' ' . number_format((float)$leg['change_due'], 2) : '';
                    $legRcp = (string)(($receiptByLeg[(int)$leg['split_number']] ?? ''));
                    $rows .= '<tr><td style="padding:5px 8px;border-bottom:1px solid #ede7df;">#' . (int)$leg['split_number'] . ($legRcp !== '' ? '<div style="font-size:10px;color:#7a6f63;">' . receipt_h($legRcp) . '</div>' : '') . '</td>'
                        . '<td style="padding:5px 8px;border-bottom:1px solid #ede7df;">' . $legMethod . '</td>'
                        . '<td align="right" style="padding:5px 8px;border-bottom:1px solid #ede7df;white-space:nowrap;">' . $cur . ' ' . number_format($legAmt, 2) . $tipNote . $changeNote . '</td></tr>';
                }
                return '<tr><td style="padding:10px 24px 0;">'
                    . '<div style="font-size:12px;color:#374151;font-weight:700;margin-bottom:4px;">Split payment breakdown</div>'
                    . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:12px;color:#3f3933;border-collapse:collapse;border:1px solid #d9cec1;">'
                    . '<thead><tr style="background:#f5f0ea;"><th style="padding:5px 8px;text-align:left;border-bottom:1px solid #d9cec1;">Leg</th><th style="padding:5px 8px;text-align:left;border-bottom:1px solid #d9cec1;">Method</th><th style="padding:5px 8px;text-align:right;border-bottom:1px solid #d9cec1;">Amount</th></tr></thead>'
                    . '<tbody>' . $rows . '</tbody></table>'
                    . '</td></tr>';
            })() : '')
            . ($notes ? '<tr><td style="padding:14px 24px 0;"><div style="font-size:12px;color:#5a534c;background:#faf7f3;border:1px solid #ece3d9;border-radius:8px;padding:9px 10px;"><strong>Notes:</strong> ' . $notes . '</div></td></tr>' : '')
            . '<tr><td style="padding:18px 24px 22px;">'
            . '<div style="border-top:1px dashed #d9cec1;padding-top:10px;text-align:center;font-size:12px;color:#6a645d;line-height:1.5;">' . $footer . '</div>'
            . '</td></tr>'
            . '</table>'
            . '</td></tr>'
            . '</table>'
            . '</body></html>';
    }
}

if (!function_exists('receipt_build_restaurant_email_html')) {
    /** Restaurant receipt HTML used for the email body, the admin preview and printing. */
    function receipt_build_restaurant_email_html(array $order, array $items, array $ctx): string
    {
        return receipt_apply_theme(receipt_build_restaurant_email_html_raw($order, $items, $ctx));
    }
}

if (!function_exists('receipt_restaurant_receipt_ctx')) {
    /**
     * The receipt number(s) of a till sale = the RCP number(s) on its payment row(s), never the order
     * reference. One sale paid in one go has ONE number; a split bill has one per leg (each leg is its
     * own payment). Returns ['receipt_numbers' => 'RCP-A, RCP-B' ('' while unpaid), 'receipt_by_leg' => [leg => number]].
     */
    function receipt_restaurant_receipt_ctx(PDO $pdo, int $orderId): array
    {
        $out = ['receipt_numbers' => '', 'receipt_by_leg' => []];
        if ($orderId <= 0) {
            return $out;
        }
        try {
            $st = $pdo->prepare("SELECT payment_reference, receipt_number FROM payments
                WHERE booking_type = 'restaurant' AND booking_id = ? AND deleted_at IS NULL
                  AND COALESCE(payment_type, '') <> 'refund'
                  AND payment_status IN ('completed','paid','refunded','partially_refunded')
                  AND receipt_number IS NOT NULL AND receipt_number <> ''
                ORDER BY id ASC");
            $st->execute([$orderId]);
            $numbers = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $numbers[] = (string)$row['receipt_number'];
                if (preg_match('/~L(\d+)$/', (string)$row['payment_reference'], $m)) {
                    $out['receipt_by_leg'][(int)$m[1]] = (string)$row['receipt_number'];
                }
            }
            $out['receipt_numbers'] = implode(', ', array_unique($numbers));
        } catch (Throwable $e) {
            error_log('receipt_restaurant_receipt_ctx: ' . $e->getMessage());
        }
        return $out;
    }
}

if (!function_exists('receipt_restaurant_context')) {
    /** Display context (hotel details, footer line, cashier) for a restaurant receipt. */
    function receipt_restaurant_context(PDO $pdo, array $order): array
    {
        $tok = hotel_brand_tokens();
        $cashier = (string)($order['cashier_name'] ?? '');
        if ($cashier === '' && !empty($order['created_by'])) {
            $st = $pdo->prepare('SELECT full_name FROM admin_users WHERE id = ?');
            $st->execute([(int)$order['created_by']]);
            $cashier = (string)($st->fetchColumn() ?: '');
        }
        $splitLegs = [];
        if ((int)($order['split_count'] ?? 1) > 1) {
            try {
                $st = $pdo->prepare('SELECT * FROM stock_order_splits WHERE order_id = ? ORDER BY split_number');
                $st->execute([(int)$order['id']]);
                $splitLegs = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { /* table may not exist pre-migration */ }
        }
        return [
            'currency'   => (string)getSetting('currency_symbol', 'MWK'),
            'site'       => $tok['hotel']['name'],
            'address'    => (string)(getSetting('hotel_address') ?: ''),
            'phone'      => (string)(getSetting('hotel_phone') ?: getSetting('phone_main', '')),
            'email'      => $tok['hotel']['email'],
            'footer'     => receipt_till_footer(),
            'cashier'    => $cashier,
            'split_legs' => $splitLegs,
        ] + receipt_restaurant_receipt_ctx($pdo, (int)($order['id'] ?? 0));
    }
}

if (!function_exists('receipt_load_restaurant_order')) {
    /** @return array{order:array,items:array,ctx:array}|null  Read-only. */
    function receipt_load_restaurant_order(PDO $pdo, int $orderId): ?array
    {
        $st = $pdo->prepare('SELECT so.*, au.full_name AS cashier_name, b.booking_reference
            FROM stock_orders so
            LEFT JOIN admin_users au ON au.id = so.created_by
            LEFT JOIN bookings b ON b.id = so.booking_id
            WHERE so.id = ?');
        $st->execute([$orderId]);
        $order = $st->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return null;
        }
        $st = $pdo->prepare('SELECT * FROM stock_order_items WHERE order_id = ? ORDER BY id');
        $st->execute([$orderId]);
        $items = $st->fetchAll(PDO::FETCH_ASSOC);
        return ['order' => $order, 'items' => $items, 'ctx' => receipt_restaurant_context($pdo, $order)];
    }
}

if (!function_exists('receipt_qty_text')) {
    function receipt_qty_text($qty): string
    {
        $t = rtrim(rtrim(number_format((float)$qty, 2), '0'), '.');
        return $t === '' ? '0' : $t;
    }
}

if (!function_exists('receipt_render_restaurant_pdf_html')) {
    /** Themed, TCPDF-safe HTML for a restaurant receipt PDF. */
    function receipt_render_restaurant_pdf_html(array $order, array $items, array $ctx): string
    {
        $t = hotel_brand_tokens()['colors'];
        $cur = (string)$ctx['currency'];
        $money = static function ($v) use ($cur): string {
            return rh_pdf_money((float)$v, $cur);
        };

        $isRoomService = ($order['order_type'] ?? '') === 'room_service';
        $isVoid = in_array((string)($order['status'] ?? ''), ['voided', 'cancelled'], true);
        $rawTable = (string)($order['table_number'] ?? '');
        $roomNumber = trim((string)($order['room_number'] ?? ''));
        if ($isRoomService && $roomNumber === '' && $rawTable !== '') {
            $roomNumber = trim((string)preg_replace('/^Room\s+/i', '', $rawTable));
        }
        $dateRaw = !empty($order['paid_at']) ? $order['paid_at'] : ($order['created_at'] ?? 'now');
        $orderType = ucfirst(str_replace('_', ' ', (string)($order['order_type'] ?? '')));
        if (!$isRoomService && $rawTable !== '') {
            $orderType .= ' - Table ' . $rawTable;
        }
        $methodRaw = (string)($order['payment_method'] ?? '');
        $method = $methodRaw !== '' ? ucwords(str_replace('_', ' ', $methodRaw)) : '';
        $customer = (string)($order['customer_name'] ?? '');

        $meta = [
            ['Receipt No.', (string)($ctx['receipt_numbers'] ?? '')],
            ['Order No.', (string)($order['reference'] ?? '')],
            ['Invoice No.', (string)($order['invoice_number'] ?? '')],
            ['Date', date('d M Y, H:i', strtotime((string)$dateRaw))],
            ['Order type', $orderType],
            ['Room', $isRoomService ? ($roomNumber !== '' ? $roomNumber : 'Not linked') : ''],
            ['Booking', $isRoomService ? (string)($order['booking_reference'] ?? '') : ''],
            ['Customer', $customer !== '' ? $customer : 'Walk-in customer'],
            ['Email', (string)($order['customer_email'] ?? '')],
            ['Phone', (string)($order['customer_phone'] ?? '')],
            ['Cashier', (string)($ctx['cashier'] ?? '')],
            ['Status', ucfirst((string)($order['status'] ?? ''))],
        ];

        $cols = [
            ['label' => 'Item', 'width' => 52, 'align' => 'left'],
            ['label' => 'Qty', 'width' => 10, 'align' => 'right'],
            ['label' => 'Unit', 'width' => 18, 'align' => 'right'],
            ['label' => 'Total', 'width' => 20, 'align' => 'right'],
        ];
        $rows = [];
        foreach ($items as $it) {
            $name = rh_pdf_e($it['item_name'] ?? '');
            if (!empty($it['notes'])) {
                $name .= '<br/><span style="color:' . $t['muted_dark'] . ';font-size:7.5pt;">Note: ' . rh_pdf_e($it['notes']) . '</span>';
            }
            $rows[] = [
                $name,
                rh_pdf_e(receipt_qty_text($it['quantity'] ?? 0)),
                rh_pdf_e($money($it['unit_price'] ?? 0)),
                rh_pdf_e($money($it['line_total'] ?? 0)),
            ];
        }

        $subtotal = (float)($order['subtotal'] ?? 0);
        if ($subtotal == 0.0) {
            $subtotal = array_sum(array_map(static function ($i) {
                return (float)$i['line_total'];
            }, $items));
        }
        $discount = (float)($order['discount_amount'] ?? 0);
        $service  = (float)($order['service_charge'] ?? 0);
        $tax      = (float)($order['tax_amount'] ?? 0);
        $total    = (float)($order['total_amount'] ?? 0);
        $tip      = (float)($order['tip_amount'] ?? 0);
        $splitCount = max(1, (int)($order['split_count'] ?? 1));
        $grand    = $total + $tip;

        $totals = [['label' => 'Subtotal', 'value' => $money($subtotal)]];
        if ($discount > 0) {
            $reason = trim((string)($order['discount_reason'] ?? ''));
            $totals[] = ['label' => 'Discount' . ($reason !== '' ? ' (' . $reason . ')' : ''), 'value' => '-' . $money($discount), 'type' => 'discount'];
        }
        if ($service > 0) {
            $totals[] = ['label' => 'Service charge', 'value' => $money($service)];
        }
        if ($tax > 0) {
            $totals[] = ['label' => 'Tax', 'value' => $money($tax)];
        }
        if ($tip > 0) {
            $totals[] = ['label' => 'Tip', 'value' => '+' . $money($tip), 'type' => 'success'];
        }
        $totals[] = ['label' => $tip > 0 ? 'Grand total' : 'Total', 'value' => $money($grand), 'type' => 'total'];

        // F&B prices are gross: VAT is contained in the total, never added on top.
        if (function_exists('vat_mode') && vat_mode() !== 'off' && $total > 0) {
            $rate = (float)getSetting('vat_rate', 0);
            $rateLabel = rtrim(rtrim(number_format($rate, 2), '0'), '.');
            // Only a stored tax figure is ever printed (as the "Tax" row above); never
            // derive a VAT amount from today's rate, which may differ from the sale's.
            if ($tax <= 0) {
                $totals[] = ['label' => 'All prices include VAT at ' . $rateLabel . '%', 'value' => '', 'type' => 'note'];
            }
        }
        if ($splitCount > 1) {
            $totals[] = ['label' => 'Split ' . $splitCount . ' ways: ' . $money($total / $splitCount) . ' each', 'value' => '', 'type' => 'note'];
        }
        if ($method !== '') {
            $totals[] = ['label' => 'Paid via', 'value' => $method, 'type' => 'strong'];
        }
        if (isset($order['tendered_amount']) && $order['tendered_amount'] !== null) {
            $totals[] = ['label' => 'Tendered', 'value' => $money($order['tendered_amount'])];
        }
        if (isset($order['change_due']) && $order['change_due'] !== null && (float)$order['change_due'] > 0) {
            $totals[] = ['label' => 'Change', 'value' => $money($order['change_due'])];
        }
        if ($methodRaw === 'mobile_money' && !empty($order['mobile_wallet_reference'])) {
            $totals[] = ['label' => 'Mobile: ' . trim((string)($order['mobile_wallet_provider'] ?? '')) . ' ref ' . $order['mobile_wallet_reference'], 'value' => '', 'type' => 'note'];
        } elseif ($methodRaw === 'card_manual' && (!empty($order['card_last4']) || !empty($order['card_auth_code']))) {     // last 4 optional since 2026-12-02
            $totals[] = ['label' => 'Card' . (!empty($order['card_last4']) ? ' **** ' . $order['card_last4'] : '') . (!empty($order['card_auth_code']) ? ' auth ' . $order['card_auth_code'] : ''), 'value' => '', 'type' => 'note'];
        }

        $body = rh_pdf_items_table($cols, $rows) . rh_pdf_spacer(3) . rh_pdf_totals_table($totals);

        if (!empty($ctx['split_legs'])) {
            $names = ['cash' => 'Cash', 'mobile_money' => 'Mobile Money', 'card_manual' => 'Card (manual)', 'card_pos' => 'Card POS', 'other' => 'Other'];
            $legRows = [];
            foreach ($ctx['split_legs'] as $leg) {
                $m = $names[$leg['payment_method'] ?? ''] ?? ucwords(str_replace('_', ' ', (string)($leg['payment_method'] ?? '')));
                $amt = (float)($leg['split_amount'] ?? 0) + (float)($leg['tip_amount'] ?? 0);
                $extra = '';
                if ((float)($leg['tip_amount'] ?? 0) > 0) {
                    $extra .= ' (incl. tip ' . $money($leg['tip_amount']) . ')';
                }
                if (isset($leg['change_due']) && (float)$leg['change_due'] > 0) {
                    $extra .= ' change ' . $money($leg['change_due']);
                }
                $legRcp = (string)(($ctx['receipt_by_leg'][(int)($leg['split_number'] ?? 0)] ?? ''));
                $legRows[] = ['#' . (int)($leg['split_number'] ?? 0), rh_pdf_e($m), rh_pdf_e(($legRcp !== '' ? $legRcp . ' - ' : '') . $money($amt) . $extra)];
            }
            $body .= rh_pdf_spacer(4) . rh_pdf_section_title('Split payment breakdown') . rh_pdf_spacer(1)
                . rh_pdf_items_table([
                    ['label' => 'Leg', 'width' => 14, 'align' => 'left'],
                    ['label' => 'Method', 'width' => 36, 'align' => 'left'],
                    ['label' => 'Amount', 'width' => 50, 'align' => 'right'],
                ], $legRows);
        }
        if (!empty($order['notes'])) {
            $body .= rh_pdf_spacer(4) . rh_pdf_note('Notes: ' . $order['notes']);
        }
        $terms = hotel_brand_tokens()['terms_text'];
        if ($terms !== '') {
            $body .= rh_pdf_spacer(3) . rh_pdf_note($terms);
        }
        $body .= rh_pdf_spacer(6) . '<table width="100%" cellpadding="4" cellspacing="0" border="0"><tr><td align="center" style="font-family:times;font-size:11pt;color:' . $t['muted_dark'] . ';">'
            . rh_pdf_e($ctx['footer'] ?? '') . '</td></tr></table>';

        return rh_pdf_document_shell(receipt_shop_mode() ? 'Receipt' : 'Restaurant Receipt', $meta, $body, [
            'banner' => $isVoid ? ['text' => 'Void / not valid', 'tone' => 'danger'] : null,
        ]);
    }
}

if (!function_exists('receipt_build_restaurant_pdf_html')) {
    /** Load an order read-only and return its receipt PDF HTML. */
    function receipt_build_restaurant_pdf_html(PDO $pdo, int $orderId): string
    {
        $data = receipt_load_restaurant_order($pdo, $orderId);
        if (!$data) {
            throw new RuntimeException('Order not found.');
        }
        return receipt_render_restaurant_pdf_html($data['order'], $data['items'], $data['ctx']);
    }
}

if (!function_exists('receipt_restaurant_pdf_bytes')) {
    function receipt_restaurant_pdf_bytes(array $order, array $items, array $ctx, array $opts = []): string
    {
        $ref = (string)($ctx['receipt_numbers'] ?? '');
        if ($ref === '') {
            $ref = (string)($order['reference'] ?? '');
        }
        return bookingRenderPdfFromHtml(receipt_render_restaurant_pdf_html($order, $items, $ctx), 'Receipt ' . $ref, $opts);
    }
}

if (!function_exists('receipt_render_payment_pdf_html')) {
    /** Themed, TCPDF-safe HTML for a payment receipt PDF (honours vat_mode()). */
    function receipt_render_payment_pdf_html(array $payment, array $context): string
    {
        $t = hotel_brand_tokens()['colors'];
        $cur = (string)getSetting('currency_symbol', 'MWK');
        $money = static function ($v) use ($cur): string {
            return rh_pdf_money((float)$v, $cur);
        };
        $isRefund = (string)($payment['payment_type'] ?? '') === 'refund';

        $net = (float)($payment['payment_amount'] ?? 0);
        $vat = (float)($payment['vat_amount'] ?? 0);
        $gross = (float)($payment['total_amount'] ?? 0);
        if ($gross <= 0) {
            $gross = $net + $vat;
        }
        $tip = (float)($payment['tip_amount'] ?? 0);
        $rate = (float)($payment['vat_rate'] ?? 0);
        $mode = function_exists('vat_mode') ? vat_mode() : 'off';
        $showVatAmount = function_exists('vat_shows_amount') ? vat_shows_amount() : ($vat > 0);
        // Room rows: payment_amount = net + tourism levy (levy is outside the VAT base). Show the levy on its
        // own line and the true VAT rate on the net without levy.
        $vatSplit = is_array($context['vat_split'] ?? null) ? $context['vat_split'] : null;
        $levyShare = $vatSplit ? (float)$vatSplit['levy'] : 0.0;
        $hasLevy = $levyShare > BALANCE_TOLERANCE;
        $netShown = $hasLevy ? (float)$vatSplit['net'] : $net;
        if ($hasLevy && (float)$vatSplit['rate'] > 0) {
            $rate = (float)$vatSplit['rate'];
        }

        $bookingRef = (string)($payment['booking_reference'] ?? '');
        $payRef = (string)($payment['payment_reference'] ?? '');
        $method = ucwords(str_replace('_', ' ', (string)($payment['payment_method'] ?? '')));
        $date = !empty($payment['payment_date']) ? date('d M Y', strtotime((string)$payment['payment_date'])) : date('d M Y');
        $meta = [
            ['Receipt No.', (string)($payment['receipt_number'] ?? '')],
            ['Date', $date],
            [(string)($payment['booking_type'] ?? '') === 'restaurant' ? 'Order No.' : 'Booking ref', $bookingRef !== $payRef ? $bookingRef : ''],
            ['Payment ref', $payRef],
            ['Received from', (string)($context['guest_name'] ?? 'Guest')],
            ['Email', (string)($context['guest_email'] ?? '')],
            ['Phone', (string)($context['guest_phone'] ?? '')],
            ['Recorded by', (string)($payment['recorded_by_name'] ?? $payment['processed_by'] ?? '')],
            ['Status', ucwords(str_replace('_', ' ', (string)($payment['payment_status'] ?? '')))],
        ];

        // Exclusive: the line is net and VAT is added below. Inclusive/off: the line is the amount paid.
        $lineAmount = ($mode === 'exclusive' && $showVatAmount) ? $netShown : $gross;
        // Plain "x" / "-" in the PDF: the core font (helvetica) has no multiplication sign, middle dot or dashes.
        $pdfTxt = static function (string $s): string {
            return rh_pdf_e(str_replace(['×', '·', '—', '–'], ['x', '-', '-', '-'], $s));
        };
        $brRaw = array_values(array_filter(array_map('trim', explode("\n", (string)($context['booked_rate'] ?? ''))), 'strlen'));
        $typeLabel = ucwords(str_replace('_', ' ', (string)($payment['payment_type'] ?? '')));
        if ((string)($payment['booking_type'] ?? '') === 'room' && $brRaw && strpos($brRaw[0], 'Room: ') === 0) {
            // One room of a group (rh_booked_rate_room_lines): the room as the heading, then small labelled lines
            // (Guest / Stay / Group / Payment) instead of one run of grey text. The booking ref is in the header grid.
            $head = substr($brRaw[0], 6);
            $guest = '';
            if (($gp = strpos($head, ' - Guest: ')) !== false) {
                $guest = substr($head, $gp + 10);
                $head = substr($head, 0, $gp);
            } elseif (strpos($head, 'Guest: ') === 0) {
                $guest = substr($head, 7);
                $head = '';
            }
            $label = static function (string $l) use ($t): string {
                return '<span style="color:' . $t['muted'] . ';font-size:6.5pt;font-weight:bold;letter-spacing:0.8pt;">' . strtoupper(rh_pdf_e($l)) . '</span>&nbsp;&nbsp;';
            };
            $sub = [];
            if (trim($guest) !== '') {
                $sub[] = $label('Guest') . $pdfTxt(trim($guest));
            }
            foreach (array_slice($brRaw, 1) as $l) {
                if (strpos($l, 'Part of group ') === 0) {
                    $sub[] = $label('Group') . $pdfTxt(substr($l, 14));
                } elseif (preg_match('/^(\d{2} \w{3} \d{4} to \d{2} \w{3} \d{4}) - (.+)$/u', $l, $m)) {
                    $sub[] = $label('Stay') . $pdfTxt($m[1]) . '&nbsp;&nbsp;|&nbsp;&nbsp;' . $pdfTxt($m[2]);
                } else {
                    $sub[] = $label('Stay') . $pdfTxt($l);
                }
            }
            if ($typeLabel !== '') {
                $sub[] = $label('Payment') . rh_pdf_e(ucfirst(strtolower($typeLabel)));
            }
            $title = trim($head) !== '' ? $pdfTxt(trim($head)) : rh_pdf_e((string)($context['description'] ?? 'Payment'));
            $desc = '<span style="font-size:10pt;font-weight:bold;">' . $title . '</span>'
                . ($sub ? '<br/><span style="color:' . $t['muted_dark'] . ';font-size:7.5pt;line-height:1.5;">' . implode('<br/>', $sub) . '</span>' : '');
        } else {
            $desc = rh_pdf_e((string)($context['description'] ?? 'Payment'));
            if ($brRaw) {
                // One line per room (group bookings), each escaped.
                $desc .= '<br/><span style="color:' . $t['muted_dark'] . ';font-size:7.5pt;">' . implode('<br/>', array_map($pdfTxt, $brRaw)) . '</span>';
            }
            if ($typeLabel !== '') {
                $desc .= '<br/><span style="color:' . $t['muted_dark'] . ';font-size:7.5pt;">' . rh_pdf_e($typeLabel) . '</span>';
            }
        }
        $itemCols = [
            ['label' => 'Item', 'width' => 52, 'align' => 'left'],
            ['label' => 'Qty', 'width' => 10, 'align' => 'right'],
            ['label' => 'Unit', 'width' => 18, 'align' => 'right'],
            ['label' => 'Total', 'width' => 20, 'align' => 'right'],
        ];
        $itemRows = [[$desc, '1', rh_pdf_e($money($lineAmount)), rh_pdf_e($money($lineAmount))]];
        $totals = [];
        $itemisedNet = false;

        // A till sale paid in one go lists what was bought (item, qty, price, line total) instead of one lump
        // line. Only when the lines reconcile with the payment (subtotal - discount + service = amount paid);
        // split legs, refunds and anything that does not add up keep the single summary line.
        $saleLines = is_array($context['order_items'] ?? null) ? $context['order_items'] : [];
        $saleOrder = is_array($context['order_totals'] ?? null) ? $context['order_totals'] : [];
        if ((string)($payment['booking_type'] ?? '') === 'restaurant' && !$isRefund && $saleLines && $saleOrder
            && (int)($saleOrder['split_count'] ?? 1) <= 1
            && strpos((string)($payment['payment_reference'] ?? ''), '~L') === false) {
            $linesSum = 0.0;
            foreach ($saleLines as $sl) {
                $linesSum += (float)$sl['line_total'];
            }
            $saleDiscount = (float)($saleOrder['discount_amount'] ?? 0);
            $saleService = (float)($saleOrder['service_charge'] ?? 0);
            $tol = defined('BALANCE_TOLERANCE') ? (float)BALANCE_TOLERANCE : 0.01;
            // The till's order lines are VAT-inclusive (gross). In exclusive mode the receipt shows net lines
            // (each scaled by net/gross, the last line takes any 1-tetri rounding) so lines + VAT = total.
            $netLines = ($mode === 'exclusive' && $showVatAmount);
            $reconciles = abs(round($linesSum - $saleDiscount + $saleService, 2) - round($gross, 2)) <= $tol;
            if ($netLines && (abs(round($net + $vat, 2) - round($gross, 2)) > $tol || $gross <= 0)) {
                $reconciles = false; // payment row's net + VAT does not equal the total: keep the summary line
            }
            if ($reconciles) {
                $f = $netLines ? ($net / $gross) : 1.0;
                $lineNets = [];
                foreach ($saleLines as $sl) {
                    $lineNets[] = round((float)($sl['line_total'] ?? 0) * $f, 2);
                }
                $discShown = $netLines ? round($saleDiscount * $f, 2) : $saleDiscount;
                $svcShown = $netLines ? round($saleService * $f, 2) : $saleService;
                if ($netLines && $lineNets) {
                    $residual = round($net - (array_sum($lineNets) - $discShown + $svcShown), 2);
                    $lineNets[count($lineNets) - 1] = round($lineNets[count($lineNets) - 1] + $residual, 2);
                }
                $itemRows = [];
                $i = 0;
                foreach ($saleLines as $sl) {
                    $qtyN = (float)($sl['quantity'] ?? 0);
                    $unitShown = $netLines ? ($qtyN > 0 ? round($lineNets[$i] / $qtyN, 2) : $lineNets[$i]) : ($sl['unit_price'] ?? 0);
                    $lineShown = $netLines ? $lineNets[$i] : ($sl['line_total'] ?? 0);
                    $itemRows[] = [
                        rh_pdf_e((string)$sl['item_name']),
                        rh_pdf_e(receipt_qty_text($sl['quantity'] ?? 0)),
                        rh_pdf_e($money($unitShown)),
                        rh_pdf_e($money($lineShown)),
                    ];
                    $i++;
                }
                if ($saleDiscount > 0 || $saleService > 0) {
                    $totals[] = ['label' => 'Subtotal', 'value' => $money($netLines ? array_sum($lineNets) : $linesSum)];
                    if ($saleDiscount > 0) {
                        $totals[] = ['label' => 'Discount', 'value' => '-' . $money($discShown), 'type' => 'discount'];
                    }
                    if ($saleService > 0) {
                        $totals[] = ['label' => 'Service charge', 'value' => $money($svcShown)];
                    }
                }
                $itemisedNet = $netLines;
            }
        }
        $items = rh_pdf_items_table($itemCols, $itemRows);

        // Itemised net lines (no discount/service) already add up to the net, so the subtotal row would repeat it.
        if ($mode === 'exclusive' && $showVatAmount && !($itemisedNet && !$totals)) {
            $totals[] = ['label' => $hasLevy ? 'Net (excl. VAT and levy)' : 'Subtotal (net)', 'value' => $money($netShown)];
        }
        foreach (rh_pdf_vat_rows($vat, $rate, $cur) as $row) {
            $totals[] = $row;
        }
        if ($hasLevy && $mode === 'exclusive' && $showVatAmount) {
            $totals[] = ['label' => 'Tourism levy', 'value' => $money($levyShare)];
        }
        if ($tip > 0) {
            $totals[] = ['label' => 'Tip', 'value' => '+' . $money($tip), 'type' => 'success'];
        }
        $totals[] = [
            'label' => $isRefund ? 'Refunded' : ($tip > 0 ? 'Grand total' : 'Total received'),
            'value' => $money($gross + $tip),
            'type' => 'total',
        ];
        if ($method !== '') {
            $totals[] = ['label' => 'Paid via', 'value' => $method, 'type' => 'strong'];
        }

        $body = $items . rh_pdf_spacer(3) . rh_pdf_totals_table($totals);
        // Leg of a whole-group payment (owner 2026-11-20): a note under the totals with the whole amount and every
        // room's receipt; "Total received" above stays this room's amount. Nothing for any other payment.
        $grp = is_array($context['group_payment'] ?? null) ? $context['group_payment'] : null;
        if ($grp && (int)($grp['count'] ?? 0) >= 2) {
            // Its own section: a headline with the whole amount, then one row per room's receipt (this one in bold)
            // and the group total, in the same table style as the item list.
            $headline = 'Whole-group payment: ' . trim($cur) . ' ' . number_format((float)$grp['total'], 2) . ' split across ' . (int)$grp['count'] . ' rooms';
            $gRows = [];
            foreach ((array)$grp['legs'] as $leg) {
                $isThis = (int)$leg['payment_id'] === (int)($grp['this_payment_id'] ?? 0);
                $b = static function (string $html) use ($isThis): string {
                    return $isThis ? '<b>' . $html . '</b>' : $html;
                };
                $gRows[] = [
                    $b($pdfTxt((string)$leg['booking_reference'])),
                    $b($pdfTxt((string)$leg['room'])),
                    $b($pdfTxt((string)$leg['receipt_number'] !== '' ? (string)$leg['receipt_number'] : '-'))
                        . ($isThis ? '<br/><span style="color:' . $t['muted'] . ';font-size:6.5pt;font-weight:bold;letter-spacing:0.8pt;">THIS RECEIPT</span>' : ''),
                    $b(rh_pdf_e($money((float)$leg['total_amount']))),
                ];
            }
            $body .= rh_pdf_spacer(6) . rh_pdf_section_title('Whole-group payment', 45) . rh_pdf_spacer(2)
                . '<table cellpadding="0" cellspacing="0" border="0" width="100%"><tr><td style="color:' . $t['text'] . ';font-size:9pt;">'
                . rh_pdf_e($headline) . '. Each room has its own receipt; together they make up the one payment.</td></tr></table>'
                . rh_pdf_spacer(2)
                . rh_pdf_items_table([
                    ['label' => 'Booking', 'width' => 22, 'align' => 'left'],
                    ['label' => 'Room', 'width' => 32, 'align' => 'left'],
                    ['label' => 'Receipt No.', 'width' => 26, 'align' => 'left'],
                    ['label' => 'Amount', 'width' => 20, 'align' => 'right'],
                ], $gRows)
                . rh_pdf_spacer(2)
                . rh_pdf_totals_table([['label' => 'Group total', 'value' => $money((float)$grp['total']), 'type' => 'strong']]);
        }
        // Room payment: the booking's (group lead's) stored cancellation policy text; '' without one = nothing printed.
        if (!$isRefund && (string)($payment['booking_type'] ?? '') === 'room' && function_exists('rh_booking_policy_text_by_id')
            && ($GLOBALS['pdo'] ?? null) instanceof PDO) {
            $cpTerms = rh_booking_policy_text_by_id($GLOBALS['pdo'], (int)($payment['booking_id'] ?? 0));
            if ($cpTerms !== '') {
                $body .= rh_pdf_spacer(4) . rh_pdf_section_title('Cancellation policy') . rh_pdf_spacer(1) . rh_pdf_note($cpTerms);
            }
        }
        $terms = hotel_brand_tokens()['terms_text'];
        if ($terms !== '') {
            $body .= rh_pdf_spacer(4) . rh_pdf_note($terms);
        }
        $footer = trim((string)getSetting('receipt_footer', ''));
        if ($footer === '') {
            $footer = 'Thank you for your payment.';
        }
        $body .= rh_pdf_spacer(6) . '<table width="100%" cellpadding="4" cellspacing="0" border="0"><tr><td align="center" style="font-family:times;font-size:11pt;color:' . $t['muted_dark'] . ';">'
            . rh_pdf_e($footer) . '</td></tr></table>';

        $isCorrected = !$isRefund && (string)($context['corrected_at'] ?? '') !== '';
        if ($isCorrected) {
            $body = rh_pdf_note('This corrected receipt replaces the earlier copy with the same number. The amount shown here is the correct one.') . rh_pdf_spacer(3) . $body;
        }
        return rh_pdf_document_shell($isRefund ? 'Refund Receipt' : 'Payment Receipt', $meta, $body, [
            'banner' => $isRefund ? ['text' => 'Refund', 'tone' => 'danger'] : ($isCorrected ? ['text' => 'Corrected receipt', 'tone' => 'info'] : null),
        ]);
    }
}

if (!function_exists('receipt_payment_pdf_bytes')) {
    function receipt_payment_pdf_bytes(array $payment, array $context, array $opts = []): string
    {
        return bookingRenderPdfFromHtml(
            receipt_render_payment_pdf_html($payment, $context),
            'Receipt ' . (string)($payment['receipt_number'] ?? ''),
            $opts
        );
    }
}

if (!function_exists('receipt_email_details_html')) {
    /**
     * {{receipt_details_html}} in the payment_receipt email template: the receipt itself (banner, details, totals with
     * VAT / levy / tip, whole-group block, footer) as ONE row of the template's email table. Same figures and escaping
     * as the POS-style body; the hotel header is left to the template.
     */
    function receipt_email_details_html(array $payment, array $context): string
    {
        $p = receipt_email_parts($payment, $context);
        return receipt_apply_theme(
            '<tr><td style="padding:0 48px 24px;">'
            . $p['voidBanner']
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:12px;color:#3f3933;">'
            . $p['details']
            . '</table>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top:10px;font-size:13px;color:#3f3933;border-collapse:collapse;border:1px solid #d9cec1;">'
            . $p['totalsHtml']
            . '</table>'
            . ($p['groupHtml'] !== '' ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0">'
                . str_replace('padding:14px 24px 0;', 'padding:14px 0 0;', $p['groupHtml']) . '</table>' : '')
            . ($p['footerHtml'] !== '' ? '<div style="margin-top:14px;border-top:1px dashed #d9cec1;padding-top:10px;text-align:center;font-size:12px;color:#6a645d;line-height:1.5;">' . $p['footerHtml'] . '</div>' : '')
            . '</td></tr>'
        );
    }
}

/**
 * The receipt email body from the payment_receipt template (owner 2026-11-26: the template IS the email). PURE.
 * {{receipt_details_html}} prints the receipt; a stored copy without it gets the block added at the end (stored
 * templates are never edited). With no phone set, "or {{contact_phone}}" joiners are dropped first. One strtr() pass:
 * a guest name or note that reads like a {{tag}} is never filled again.
 */
if (!function_exists('receipt_email_body_from_template')) {
    function receipt_email_body_from_template(string $templateHtml, array $placeholders, string $detailsHtml): string
    {
        if (function_exists('rh_email_drop_empty_phone')) {
            $templateHtml = rh_email_drop_empty_phone($templateHtml, (string)($placeholders['{{contact_phone}}'] ?? ''));
        }
        $templateHtml = receipt_email_template_ensure_block($templateHtml);
        return strtr($templateHtml, ['{{receipt_details_html}}' => $detailsHtml] + $placeholders);
    }
}

/** PURE. A payment_receipt template without {{receipt_details_html}} gets it at the end (before </body> when there is one). */
if (!function_exists('receipt_email_template_ensure_block')) {
    function receipt_email_template_ensure_block(string $templateHtml): string
    {
        if (strpos($templateHtml, '{{receipt_details_html}}') !== false) {
            return $templateHtml;
        }
        $block = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;">'
            . '{{receipt_details_html}}</table>';
        $at = stripos($templateHtml, '</body>');
        return $at !== false ? substr($templateHtml, 0, $at) . $block . substr($templateHtml, $at) : $templateHtml . $block;
    }
}

if (!function_exists('receipt_build_pos_style_html')) {
    /** Payment receipt email body (POS-style layout, shared brand palette). */
    function receipt_build_pos_style_html(array $payment, array $context, PDO $pdo): string
    {
        return receipt_apply_theme(receipt_build_pos_style_html_raw($payment, $context, $pdo));
    }
}

if (!function_exists('receipt_generate_pdf')) {
    function receipt_generate_pdf(PDO $pdo, int $paymentId, ?array $user = null): array
    {
        receipt_ensure_schema($pdo);
        $payment = receipt_get_payment($pdo, $paymentId);
        if (!$payment) {
            throw new RuntimeException('Payment not found.');
        }
        if (!in_array((string)$payment['payment_status'], ['completed', 'paid', 'refunded', 'partially_refunded'], true)) {
            throw new RuntimeException('Only completed, paid, or refunded payments can have receipts.');
        }

        $receiptNumber = trim((string)($payment['receipt_number'] ?? ''));
        if ($receiptNumber === '' && (string)($payment['payment_type'] ?? '') !== 'refund') {
            // Allocate under a row lock and write only if still empty: two concurrent
            // "send receipt" clicks must end with ONE number on the payment, not two.
            $ownReceiptTx = !$pdo->inTransaction();
            try {
                if ($ownReceiptTx) {
                    $pdo->beginTransaction();
                }
                $rcLock = $pdo->prepare('SELECT receipt_number FROM payments WHERE id = ? FOR UPDATE');
                $rcLock->execute([$paymentId]);
                $lockedNumber = trim((string)($rcLock->fetchColumn() ?: ''));
                if ($lockedNumber === '') {
                    $candidate = finance_next_receipt_number($pdo, (string)($payment['payment_date'] ?? date('Y-m-d')));
                    $rcUpd = $pdo->prepare("UPDATE payments SET receipt_number = ? WHERE id = ? AND (receipt_number IS NULL OR receipt_number = '')");
                    $rcUpd->execute([$candidate, $paymentId]);
                    if ($rcUpd->rowCount() > 0) {
                        $lockedNumber = $candidate;
                        rh_group_pay_siblings_reset(); // a cached group set may hold this leg without its number
                    } else {
                        $rcLock->execute([$paymentId]);
                        $lockedNumber = trim((string)($rcLock->fetchColumn() ?: ''));
                    }
                }
                if ($ownReceiptTx) {
                    $pdo->commit();
                }
            } catch (Throwable $rcEx) {
                if ($ownReceiptTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $rcEx;
            }
            $receiptNumber = $lockedNumber;
            $payment['receipt_number'] = $receiptNumber;
        } elseif ($receiptNumber === '') {
            $refundBase = (string)($payment['payment_reference'] ?? $paymentId);
            if (function_exists('finance_document_number_prefix') && ($docPrefix = finance_document_number_prefix()) !== '') {
                // Hotel letters lead the number (LSH-RFD-REF-2026-000001), never twice.
                if (strpos($refundBase, $docPrefix . '-') === 0) {
                    $refundBase = substr($refundBase, strlen($docPrefix) + 1);
                }
                $receiptNumber = $docPrefix . '-RFD-' . $refundBase;
            } else {
                $receiptNumber = 'RFD-' . $refundBase;
            }
            $payment['receipt_number'] = $receiptNumber;
        }

        $context = receipt_hydrate_context($pdo, $payment);
        $dir = dirname(__DIR__) . '/invoices/receipts';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $safeNumber = preg_replace('/[^A-Za-z0-9_-]+/', '-', $receiptNumber) ?: ('receipt-' . $paymentId);
        $filename = $safeNumber . '.pdf';
        $path = $dir . '/' . $filename;
        $relativePath = 'invoices/receipts/' . $filename;

        // Themed PDF on the shared document kit (see config/document-theme.php)
        $pdfBytes = receipt_payment_pdf_bytes($payment, $context);

        if ($pdfBytes !== '') {
            file_put_contents($path, $pdfBytes);
        }

        $pdo->prepare('UPDATE payments SET receipt_path = ?, receipt_generated = 1, receipt_generated_at = NOW(), updated_at = NOW() WHERE id = ?')
            ->execute([$relativePath, $paymentId]);
        receipt_log_event($pdo, $paymentId, $receiptNumber, 'generated', null, 'pdf', 'Receipt PDF generated', $user);
        rh_log_event('receipts', 'info', 'Receipt generated', ['payment_id' => $paymentId, 'receipt_number' => $receiptNumber]);

        return ['success' => true, 'receipt_number' => $receiptNumber, 'path' => $path, 'relative_path' => $relativePath, 'bytes' => $pdfBytes];
    }
}

if (!function_exists('receipt_send_email')) {
    function receipt_send_email(PDO $pdo, int $paymentId, ?string $recipient = null, ?array $user = null): array
    {
        receipt_ensure_schema($pdo);
        rh_group_pay_siblings_reset(); // the send (and the stamping of every leg) reads the group fresh, once
        $payment = receipt_get_payment($pdo, $paymentId);
        if (!$payment) {
            throw new RuntimeException('Payment not found.');
        }
        $pdf = receipt_generate_pdf($pdo, $paymentId, $user);
        $payment = receipt_get_payment($pdo, $paymentId) ?: $payment;
        $context = receipt_hydrate_context($pdo, $payment);
        $to = trim((string)($recipient ?: $context['guest_email']));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('A valid recipient email is required.');
        }

        $placeholders = receipt_placeholders($pdo, $payment, $context);
        // {{payment_policy}} in the receipt email's subject / plain text (decoded again when sent). Not in
        // receipt_placeholders(): that list also feeds the WhatsApp receipt.
        $placeholders['{{payment_policy}}'] = htmlspecialchars(trim((string)getSetting('payment_policy', '')), ENT_QUOTES, 'UTF-8');
        $receiptTemplate = function_exists('getBookingEmailTemplateConfig')
            ? getBookingEmailTemplateConfig('payment_receipt', [])
            : [];
        if (!empty($receiptTemplate['subject']) && !empty($receiptTemplate['html_body']) && (int)($receiptTemplate['is_active'] ?? 1) === 1) {
            $subject = rh_email_subject_fill((string)$receiptTemplate['subject'], $placeholders); // plain text: no entities
            $body = str_replace(array_keys($placeholders), array_values($placeholders), (string)$receiptTemplate['html_body']);
            $textBody = !empty($receiptTemplate['text_body'])
                ? str_replace(array_keys($placeholders), array_values($placeholders), (string)$receiptTemplate['text_body'])
                : '';
        } else {
            $subject = rh_email_subject_fill((string)getSetting('receipt_email_subject', 'Receipt {{receipt_number}}'), $placeholders); // plain text
            $body = str_replace(array_keys($placeholders), array_values($placeholders), getSetting('receipt_email_template', 'Your receipt is attached.'));
            $textBody = '';
        }

        if (getEmailSetting('smtp_host', '') === '') {
            throw new RuntimeException('SMTP host is not configured.');
        }

        // Shared sender (verified TLS, retries, dev-mode preview) instead of a private PHPMailer.
        $ccList = array_filter(array_map('trim', explode(',', (string)getEmailSetting('invoice_recipients', ''))));
        // Extra copy addresses typed on the payment form ("CC emails") get the receipt too.
        foreach (array_map('trim', explode(',', (string)($payment['cc_emails'] ?? ''))) as $extraCc) {
            if ($extraCc !== '' && filter_var($extraCc, FILTER_VALIDATE_EMAIL) && !in_array($extraCc, $ccList, true)) {
                $ccList[] = $extraCc;
            }
        }
        // Payment receipt email body (owner 2026-11-26): the payment_receipt template, switched on, IS the email; its
        // {{receipt_details_html}} prints the receipt (added at the end when a stored copy lacks the tag). Switched off
        // or empty: the POS-style layout in the shared brand palette, as before. The plain text never gets the block.
        if (!empty($receiptTemplate['subject']) && !empty($receiptTemplate['html_body']) && (int)($receiptTemplate['is_active'] ?? 1) === 1) {
            $emailBody = receipt_email_body_from_template((string)$receiptTemplate['html_body'], $placeholders, receipt_email_details_html($payment, $context));
            $textBody = str_replace('{{receipt_details_html}}', '', $textBody);
        } else {
            $emailBody = receipt_build_pos_style_html($payment, $context, $pdo);
        }
        $attachments = [];
        if ((string)($pdf['bytes'] ?? '') !== '') {
            $attachments[] = ['content' => $pdf['bytes'], 'name' => $pdf['receipt_number'] . '.pdf', 'mime' => 'application/pdf'];
        } elseif (!empty($pdf['path']) && is_file($pdf['path'])) {
            $attachments[] = ['path' => $pdf['path'], 'name' => $pdf['receipt_number'] . '.pdf', 'mime' => 'application/pdf'];
        }
        // Leg of a whole-group payment (owner 2026-11-20): ONE email carries every leg's receipt (same recipient as
        // this leg). Each other leg's PDF is generated fresh; one that fails is left out (logged), the rest still go.
        // The other legs' "CC emails" are added to the copies. Any other payment: exactly one PDF, as before.
        $sentLegs = [$paymentId => (string)$pdf['receipt_number']];
        $groupCtx = is_array($context['group_payment'] ?? null) ? $context['group_payment'] : null;
        if ($groupCtx) {
            $ordered = [];
            $sentLegs = [];
            foreach ((array)$groupCtx['legs'] as $leg) { // leg order (payment id) = the order printed on each receipt
                $legId = (int)$leg['payment_id'];
                foreach (array_map('trim', explode(',', (string)($leg['cc_emails'] ?? ''))) as $extraCc) {
                    if ($extraCc !== '' && filter_var($extraCc, FILTER_VALIDATE_EMAIL) && !in_array($extraCc, $ccList, true)) {
                        $ccList[] = $extraCc;
                    }
                }
                if ($legId === $paymentId) {
                    foreach ($attachments as $a) {
                        $ordered[] = $a;
                    }
                    $sentLegs[$legId] = (string)$pdf['receipt_number'];
                    continue;
                }
                try {
                    $legPdf = receipt_generate_pdf($pdo, $legId, $user);
                    if ((string)($legPdf['bytes'] ?? '') !== '') {
                        $ordered[] = ['content' => $legPdf['bytes'], 'name' => $legPdf['receipt_number'] . '.pdf', 'mime' => 'application/pdf'];
                    } elseif (!empty($legPdf['path']) && is_file($legPdf['path'])) {
                        $ordered[] = ['path' => $legPdf['path'], 'name' => $legPdf['receipt_number'] . '.pdf', 'mime' => 'application/pdf'];
                    } else {
                        throw new RuntimeException('no PDF produced');
                    }
                    $sentLegs[$legId] = (string)$legPdf['receipt_number'];
                } catch (Throwable $legEx) {
                    error_log('Group receipt email for payment ' . $paymentId . ': receipt of payment ' . $legId . ' left out: ' . $legEx->getMessage());
                }
            }
            $attachments = $ordered;
        }
        $emailCtx = function_exists('rh_email_context') // System Logs > Emails sent: what this email is about
            ? rh_email_context(['kind' => 'receipt'] + rh_email_ctx_account((string)($payment['booking_type'] ?? ''), $payment['booking_id'] ?? null, $payment['booking_reference'] ?? null))
            : null;
        $sendResult = sendEmailWithAttachments(
            $to,
            (string)$context['guest_name'],
            html_entity_decode($subject, ENT_QUOTES, 'UTF-8'),
            $emailBody,
            $attachments,
            $textBody !== '' ? html_entity_decode($textBody, ENT_QUOTES, 'UTF-8') : '',
            ['cc' => array_values($ccList)]
        );
        if (empty($sendResult['success'])) {
            throw new RuntimeException((string)($sendResult['message'] ?? 'Receipt email failed.'));
        }
        if (!empty($sendResult['preview']) || !empty($sendResult['preview_url'])) { // development mode: a preview file, nothing delivered
            return ['success' => true, 'preview' => true, 'message' => 'Email preview generated (development mode). No live email sent.'];
        }

        if (count($sentLegs) > 1) {
            // Whole-group email: every attached leg is marked emailed (its own auto-send then reports already_sent).
            $legIds = array_keys($sentLegs);
            $pdo->prepare('UPDATE payments SET receipt_emailed_at = NOW(), receipt_email_count = receipt_email_count + 1, updated_at = NOW() WHERE id IN ('
                . implode(',', array_fill(0, count($legIds), '?')) . ')')->execute($legIds);
            $legNote = 'Receipt emailed (whole-group payment: ' . count($sentLegs) . ' receipts in one email: ' . implode(', ', $sentLegs) . ')';
            foreach ($sentLegs as $legId => $legNo) {
                receipt_log_event($pdo, (int)$legId, (string)$legNo, 'emailed', $to, 'email', $legNote, $user);
            }
            rh_log_event('receipts', 'info', 'Receipts emailed (whole-group payment)', ['payment_id' => $paymentId, 'payment_ids' => $legIds,
                'receipt_numbers' => array_values($sentLegs), 'recipient' => $to]);
            return ['success' => true, 'message' => 'Receipts emailed to ' . $to . ' (1 email, ' . count($sentLegs) . ' receipts: ' . implode(', ', $sentLegs) . ')',
                'receipts' => count($sentLegs), 'payment_ids' => $legIds];
        }

        $pdo->prepare('UPDATE payments SET receipt_emailed_at = NOW(), receipt_email_count = receipt_email_count + 1, updated_at = NOW() WHERE id = ?')
            ->execute([$paymentId]);
        receipt_log_event($pdo, $paymentId, (string)$pdf['receipt_number'], 'emailed', $to, 'email', 'Receipt emailed', $user);
        rh_log_event('receipts', 'info', 'Receipt emailed', ['payment_id' => $paymentId, 'receipt_number' => $pdf['receipt_number'], 'recipient' => $to]);

        return ['success' => true, 'message' => 'Receipt emailed to ' . $to];
    }
}

/**
 * Automatically send a receipt email for a payment, safely.
 * - Only sends if payment is completed/paid and no receipt has been emailed yet (once per payment).
 * - Never throws; always returns ['success'=>bool, 'message'=>string, 'reason'=>string] so callers can tell
 *   staff exactly why nothing was sent. Reasons: sent, preview, not_found, not_collected, already_sent,
 *   template_off, no_email, bad_email, no_smtp, error.
 * - Honours the Booking Settings switch for the "Payment Receipt Email" template (off = no automatic send;
 *   the manual "Email receipt" button still works).
 */
if (!function_exists('receipt_ensure_pdf')) {
    /**
     * Make sure a collected payment has its receipt PDF on file, whether or not an email could go out
     * (walk-in till sales, tabs and split legs have no address). Never throws; skips anything not collected
     * and anything that already has its PDF. Returns true when a PDF exists afterwards.
     */
    function receipt_ensure_pdf(PDO $pdo, int $paymentId): bool
    {
        try {
            $payment = receipt_get_payment($pdo, $paymentId);
            if (!$payment || !in_array((string)($payment['payment_status'] ?? ''), ['completed', 'paid', 'partially_refunded'], true)
                || (string)($payment['payment_type'] ?? '') === 'refund') {
                return false;
            }
            if (!empty($payment['receipt_generated']) && !empty($payment['receipt_path'])) {
                return true;
            }
            receipt_generate_pdf($pdo, $paymentId, null);
            return true;
        } catch (Throwable $e) {
            error_log('receipt_ensure_pdf failed for payment ' . $paymentId . ': ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('receipt_auto_send')) {
    function receipt_auto_send(PDO $pdo, int $paymentId, ?array $user = null): array
    {
        $res = receipt_auto_send_mail($pdo, $paymentId, $user);
        // Whatever stopped the email (no address, switched off, no SMTP, error), the receipt document is still
        // produced so the Receipts page never lists a collected payment as "Needs PDF".
        if (empty($res['success']) && in_array((string)($res['reason'] ?? ''), ['template_off', 'no_email', 'bad_email', 'no_smtp', 'error'], true)) {
            receipt_ensure_pdf($pdo, $paymentId);
        }
        return $res;
    }
}

if (!function_exists('receipt_auto_send_mail')) {
    function receipt_auto_send_mail(PDO $pdo, int $paymentId, ?array $user = null): array
    {
        try {
            receipt_ensure_schema($pdo);
            $payment = receipt_get_payment($pdo, $paymentId);
            if (!$payment) {
                return ['success' => false, 'reason' => 'not_found', 'message' => 'Payment not found'];
            }
            if (!in_array((string)($payment['payment_status'] ?? ''), ['completed', 'paid', 'partially_refunded'], true)
                || (string)($payment['payment_type'] ?? '') === 'refund') {
                return ['success' => false, 'reason' => 'not_collected', 'message' => 'Payment not in completed/paid status'];
            }
            if (!empty($payment['receipt_emailed_at'])) {
                return ['success' => false, 'reason' => 'already_sent', 'message' => 'Receipt already emailed at ' . $payment['receipt_emailed_at']];
            }
            $tpl = function_exists('getBookingEmailTemplateConfig') ? getBookingEmailTemplateConfig('payment_receipt', []) : [];
            if (is_array($tpl) && array_key_exists('is_active', $tpl) && (int)$tpl['is_active'] === 0) {
                return ['success' => false, 'reason' => 'template_off', 'message' => 'Payment receipt emails are switched off in Booking Settings'];
            }
            $context = receipt_hydrate_context($pdo, $payment);
            $to = trim((string)($context['guest_email'] ?? ''));
            if ($to === '') {
                return ['success' => false, 'reason' => 'no_email', 'message' => 'No guest email address on file'];
            }
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'reason' => 'bad_email', 'message' => 'The guest email address is not valid'];
            }
            if (trim((string)getEmailSetting('smtp_host', '')) === '') {
                return ['success' => false, 'reason' => 'no_smtp', 'message' => 'SMTP host is not configured'];
            }
            $res = receipt_send_email($pdo, $paymentId, null, $user);
            $res['reason'] = !empty($res['preview']) ? 'preview' : 'sent';
            return $res;
        } catch (Throwable $e) {
            error_log('receipt_auto_send failed for payment ' . $paymentId . ': ' . $e->getMessage());
            return ['success' => false, 'reason' => 'error', 'message' => $e->getMessage()];
        }
    }
}

if (!function_exists('receipt_staff_notice')) {
    /**
     * Plain sentence for the staff success message, built from a receipt_auto_send() result.
     * '' when there is nothing to add (already sent, or a payment that is not collected yet).
     */
    function receipt_staff_notice(array $result): string
    {
        switch ((string)($result['reason'] ?? '')) {
            case 'sent':
                return ' Receipt emailed to the guest.';
            case 'preview':
                return ' Receipt generated (development mode: preview only, no live email sent).';
            case 'no_email':
                return ' Receipt not emailed: guest has no email address - use Email receipt on the payment.';
            case 'bad_email':
                return ' Receipt not emailed: the guest email address is not valid - correct it, then use Email receipt on the payment.';
            case 'no_smtp':
                return ' Receipt not emailed: email sending is not set up yet (SMTP in Email settings) - use Email receipt on the payment once it is.';
            case 'template_off':
                return ' Receipt not emailed: payment receipt emails are switched off in Booking Settings - use Email receipt on the payment.';
            case 'error':
                error_log('Receipt email failed: ' . (string)($result['message'] ?? 'unknown error'));
                return ' Receipt NOT emailed (the email could not be sent - details are in System Logs) - use Email receipt on the payment.';
            default:
                return '';
        }
    }
}

if (!function_exists('receipt_after_payment')) {
    /**
     * The one call every "payment received" path makes right after the money is committed:
     * emails the receipt (once) and returns ['sent'=>bool, 'notice'=>string, 'result'=>array].
     * Append 'notice' to the staff success message. Never throws.
     *
     * $newMoney: true when this call is for money that has just been received (every create path, or an edit that
     * moves a payment from pending to collected); false for a plain edit of an already-collected payment. Only new
     * money can trigger the paid-in-full statement.
     */
    function receipt_after_payment(PDO $pdo, int $paymentId, ?array $user = null, bool $newMoney = true): array
    {
        if ($paymentId <= 0) {
            return ['sent' => false, 'notice' => '', 'result' => ['success' => false, 'reason' => 'not_found']];
        }
        $result = receipt_auto_send($pdo, $paymentId, $user);
        $notice = receipt_staff_notice($result);
        try {
            if ($newMoney) {
                $notice .= receipt_statement_after_payment($pdo, $paymentId);
            }
        } catch (Throwable $e) {
            error_log('receipt_statement_after_payment failed for payment ' . $paymentId . ': ' . $e->getMessage());
        }
        return ['sent' => !empty($result['success']) && ($result['reason'] ?? '') === 'sent', 'notice' => $notice, 'result' => $result];
    }
}

if (!function_exists('receipt_statement_after_payment')) {
    /**
     * A guest checked out with a balance and got a FINAL INVOICE ("Balance due"). When THIS payment is the one that
     * clears that balance, replace it with the paid-in-full stay statement (same number, no new invoice number) and
     * email it, so the guest is not left holding an invoice that still asks for money. Any other payment (not a room
     * payment, a refund, no invoice issued yet, balance still owed, or the booking was already paid before this
     * payment) does nothing. Returns a staff notice sentence, or ''.
     */
    function receipt_statement_after_payment(PDO $pdo, int $paymentId): string
    {
        $tol = defined('BALANCE_TOLERANCE') ? (float)BALANCE_TOLERANCE : 0.01;
        $ps = $pdo->prepare("SELECT booking_type, booking_id, total_amount, payment_type, payment_status, created_at, updated_at FROM payments WHERE id = ? AND deleted_at IS NULL");
        $ps->execute([$paymentId]);
        $p = $ps->fetch(PDO::FETCH_ASSOC);
        if (!$p || (string)$p['booking_type'] !== 'room' || (int)$p['booking_id'] <= 0
            || (string)($p['payment_type'] ?? '') === 'refund'
            || !in_array((string)($p['payment_status'] ?? ''), ['completed', 'paid'], true)) {
            return '';
        }
        $bookingId = (int)$p['booking_id'];
        $bs = $pdo->prepare("SELECT final_invoice_generated, status, final_invoice_sent_at FROM bookings WHERE id = ?");
        $bs->execute([$bookingId]);
        $b = $bs->fetch(PDO::FETCH_ASSOC);
        if (!$b || (int)($b['final_invoice_generated'] ?? 0) !== 1 || in_array((string)$b['status'], ['cancelled', 'no-show', 'expired'], true)) {
            return '';
        }
        // Once only: the statement already went out after this money was collected (final_invoice_sent_at is stamped
        // when it is emailed). The money counts as collected at the later of created_at and updated_at: a payment
        // created pending before checkout and marked collected afterwards (its update stamps updated_at) is newer
        // than the checkout invoice and must still get its statement.
        $collectedTs = max((int)strtotime((string)($p['created_at'] ?? '')), (int)strtotime((string)($p['updated_at'] ?? '')));
        if (!empty($b['final_invoice_sent_at']) && $collectedTs > 0 && strtotime((string)$b['final_invoice_sent_at']) >= $collectedTs) {
            return '';
        }
        // Only the payment that cleared the balance: no later collected payment may exist on this booking.
        $later = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE booking_type = 'room' AND booking_id = ? AND id > ? AND deleted_at IS NULL
            AND COALESCE(payment_type, '') <> 'refund' AND payment_status IN ('completed', 'paid')");
        $later->execute([$bookingId, $paymentId]);
        if ((int)$later->fetchColumn() > 0) {
            return '';
        }
        if (!function_exists('getBookingFolioSummary')) {
            return '';
        }
        $fs = getBookingFolioSummary($bookingId);
        if (isset($fs['error'])) {
            return '';
        }
        $dueNow = (float)$fs['balance_due'];
        $dueBefore = (float)$fs['grand_total'] - ((float)$fs['amount_paid'] - (float)$p['total_amount']);
        if ($dueNow > $tol || $dueBefore <= $tol) {
            return '';
        }
        if (!function_exists('rh_issue_paid_statement')) {
            require_once __DIR__ . '/invoice.php';
        }
        $res = rh_issue_paid_statement($pdo, $bookingId, true);
        if (empty($res['success'])) {
            return ' Paid-in-full statement could not be produced: ' . (string)($res['message'] ?? '');
        }
        return !empty($res['email_sent'])
            ? ' Balance cleared: paid-in-full stay statement emailed to the guest.'
            : ' Balance cleared: paid-in-full stay statement generated (not emailed: ' . (string)($res['message'] ?? 'no valid guest email') . ').';
    }
}

if (!function_exists('receipt_queue_after_request')) {
    /**
     * For code that records payments inside someone else's transaction (the till): queue the receipt and send
     * it when the request ends, after the commit. A payment that was rolled back no longer exists by then and
     * is skipped. receipt_auto_send() refuses duplicates, so a queued id is harmless if sent twice.
     */
    function receipt_queue_after_request(int $paymentId): void
    {
        static $registered = false;
        if ($paymentId <= 0) {
            return;
        }
        $GLOBALS['rh_receipt_queue'][$paymentId] = true;
        if ($registered) {
            return;
        }
        $registered = true;
        register_shutdown_function(static function (): void {
            $ids = array_keys($GLOBALS['rh_receipt_queue'] ?? []);
            $GLOBALS['rh_receipt_queue'] = [];
            if (!$ids || empty($GLOBALS['pdo']) || !($GLOBALS['pdo'] instanceof PDO)) {
                return;
            }
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            foreach ($ids as $id) {
                try {
                    if ($GLOBALS['pdo']->inTransaction()) {
                        return; // never send on an open (possibly rolled-back) transaction
                    }
                    receipt_auto_send($GLOBALS['pdo'], (int)$id, null);
                } catch (Throwable $e) {
                    error_log('Queued receipt failed for payment ' . $id . ': ' . $e->getMessage());
                }
            }
        });
    }
}

if (!function_exists('receipt_whatsapp_message')) {
    function receipt_whatsapp_message(PDO $pdo, int $paymentId): array
    {
        receipt_ensure_schema($pdo);
        $payment = receipt_get_payment($pdo, $paymentId);
        if (!$payment) {
            throw new RuntimeException('Payment not found.');
        }
        receipt_generate_pdf($pdo, $paymentId, null);
        $payment = receipt_get_payment($pdo, $paymentId) ?: $payment;
        $context = receipt_hydrate_context($pdo, $payment);
        $placeholders = receipt_placeholders($pdo, $payment, $context);
        $template = getSetting('receipt_whatsapp_template', 'Receipt {{receipt_number}} for {{total_amount}} is ready.');
        $message = html_entity_decode(str_replace(array_keys($placeholders), array_values($placeholders), $template), ENT_QUOTES, 'UTF-8');
        $phone = preg_replace('/[^0-9]+/', '', (string)$context['guest_phone']);
        $url = $phone !== '' ? 'https://wa.me/' . $phone . '?text=' . rawurlencode($message) : 'https://wa.me/?text=' . rawurlencode($message);
        return ['success' => true, 'message' => $message, 'url' => $url, 'phone' => $phone];
    }
}
