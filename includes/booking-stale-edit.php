<?php
/**
 * Booking stale-edit pieces shared by Edit Booking (admin/edit-booking.php) and Quick Modify (admin/bookings.php
 * action modify_booking). The hash itself is includes/stale-edit.php.
 */

if (!function_exists('rh_booking_quick_modify_stale_cols')) {
    /**
     * The booking columns the Quick Modify modal shows and posts. A save is refused when any of them changed since the
     * modal was opened. Payments, totals, status and the assigned room are not in the list (the modal does not show or
     * set them; the stay-change gate re-checks the current room under the lock), so they never refuse a Quick Modify.
     */
    function rh_booking_quick_modify_stale_cols(): array
    {
        return ['guest_name', 'guest_email', 'guest_phone', 'guest_country', 'special_requests',
            'check_in_date', 'check_out_date', 'number_of_guests', 'adult_guests', 'child_guests'];
    }
}

if (!function_exists('rh_booking_stale_message')) {
    /**
     * The refusal message for a stale booking save. Names who changed it and when only from the latest
     * booking_audit_log row that changed one of the form's own $cols; without such a row the message names nobody.
     */
    function rh_booking_stale_message(PDO $pdo, int $bookingId, array $cols): string
    {
        $tail = ' since you opened it, so nothing was saved. Reload the page to see the new details, then make your change again.';
        try {
            $st = $pdo->prepare("SELECT changed_fields, new_values, performed_by_name, performed_at FROM booking_audit_log
                                  WHERE booking_id = ? ORDER BY id DESC LIMIT 50");
            $st->execute([$bookingId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $fields = json_decode((string)($a['changed_fields'] ?? ''), true);
                if (!is_array($fields) || $fields === []) {
                    $nv = json_decode((string)($a['new_values'] ?? ''), true);
                    $fields = is_array($nv) ? array_keys($nv) : [];
                }
                if (!array_intersect(array_map('strval', $fields), $cols)) {
                    continue;
                }
                $who = trim((string)($a['performed_by_name'] ?? ''));
                $ts = strtotime((string)($a['performed_at'] ?? ''));
                if ($who === '' || !$ts) {
                    break;
                }
                return 'This booking was changed by ' . $who . ' on ' . date('j M Y', $ts) . ' at ' . date('H:i', $ts) . $tail;
            }
        } catch (Throwable $e) {
            // no audit table: the message names nobody
        }
        return 'This booking was changed by someone else' . $tail;
    }
}
