<?php

/**
 * Room Booking Page with Enhanced Security
 * Features:
 * - CSRF protection
 * - Secure session management
 * - Input validation
 */

// Start session
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/includes/session-boot.php'; rh_session_start();
}

require_once 'config/database.php';
require_once 'includes/booking-functions.php';
require_once 'includes/page-guard.php';
require_once 'config/email.php';
require_once 'includes/validation.php';
require_once 'includes/booking-timeline.php';
require_once 'includes/idempotency.php';
require_once 'includes/pricing.php';
require_once 'includes/public-csrf.php';
require_once 'includes/guest-allocation.php';
require_once 'includes/mixed-booking.php';
require_once 'includes/guest-booking-quote.php';

// Price check (dry run) of the booking page: the same POST with response=wizard + dry_run=1 runs every check and
// works out every figure the save would store, then answers JSON and stops before anything is written: no booking,
// log, email, session change or redirect. dry_run_upto (1-5) = the step the guest has reached; fields of later steps
// are not checked yet and the duplicate check runs only at 5. Any other POST is the normal save, unchanged.
$gbDry = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && (string)($_POST['response'] ?? '') === 'wizard'
    && (string)($_POST['dry_run'] ?? '') === '1';
$gbUpto = max(1, min(5, (int)($_POST['dry_run_upto'] ?? 5) ?: 5));
$gbStep = 0;     // booking page step a refusal belongs to (0 = the whole page: token, too many tries, busy)
$gbField = '';   // the form field it is about
$gbReply = static function (array $reply): void {
    $reply = array_merge(['ok' => false, 'step' => 0, 'message' => '', 'field' => ''], $reply);
    $reply['csrf_token'] = pub_csrf_generate('booking');
    $reply += ['quote' => null, 'warnings' => []];
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($reply, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
// Book from the steps page (G-C): the same save posted in the background with response=wizard (no dry_run) and
// quote_total = the Review total the guest saw. It runs the very same save, emails and session steps as a plain
// POST and answers JSON instead of a redirect / re-rendered page. Any POST without response=wizard is unchanged.
$gbWizard = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && (string)($_POST['response'] ?? '') === 'wizard'
    && !$gbDry;
$gbSaved = false;    // true from the moment the booking rows are committed
$gbSavedRef = '';    // their reference (lead row)
// Before anything is written: the save's own grand total must match the total the guest saw on Review.
$gbQuoteGate = static function (array $quote) use ($gbReply): void {
    $seen = $_POST['quote_total'] ?? null;
    $grand = round((float)($quote['totals']['total_with_vat'] ?? 0), 2);
    if (!is_string($seen) || !is_numeric(trim($seen))) {
        $gbReply(['ok' => false, 'step' => 5, 'field' => '', 'quote' => $quote,
            'message' => 'The price was not checked before booking. Please review the total below and press Confirm Booking again.']);
    }
    if (round(abs($grand - (float)trim($seen)), 2) > BALANCE_TOLERANCE) {
        $cur = (string)($quote['currency'] ?? '');
        $gbReply(['ok' => false, 'step' => 5, 'field' => '', 'quote' => $quote, 'price_changed' => true,
            'message' => 'The price changed since you checked it: ' . $cur . number_format((float)trim($seen), 2) . ' is now '
                . $cur . number_format($grand, 2) . '. Please review the new total below and press Confirm Booking again.']);
    }
};
// The rows are committed but a later step (log, email) failed: the booking exists, so the guest goes to it.
$gbSavedReply = static function (string $ref) use ($gbReply): void {
    unset($_SESSION['booking_form_uuid']);
    pub_confirm_remember('booking', $ref);
    $gbReply(['ok' => true, 'saved' => true, 'step' => 5, 'redirect' => 'booking-confirmation.php?ref=' . urlencode($ref),
        'message' => 'Your booking was saved.']);
};
if (($gbDry || $gbWizard) && !isBookingEnabled()) {
    $gbReply(['ok' => false, 'step' => 0, 'message' => 'Online booking is unavailable right now.']);
}


// Check if booking system is enabled
requireBookingEnabled();

// Generate per-session CSRF token for the booking form
$booking_csrf_token = pub_csrf_generate('booking');

// Handle booking submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // CSRF validation — must pass before any processing
        // The price check only compares the token (it is sent several times before the save); the save uses it up.
        if ($gbDry ? !pub_csrf_check((string)($_POST['csrf_token'] ?? ''), 'booking') : !pub_csrf_validate($_POST['csrf_token'] ?? '', 'booking')) {
            throw new Exception('Security token invalid. Please refresh the page and try again.');
        }

        // Idempotency short-circuit: if this client_uuid already produced a booking,
        // never create a duplicate — just redirect the guest to its confirmation page.
        // Guarantees that double-clicks, network retries, browser back-button resubmits,
        // and offline-queue replays all converge to the SAME single booking.
        $__incomingClientUuid = $_POST['client_uuid'] ?? null;
        if ($__existing = idem_find_existing_booking($pdo, $__incomingClientUuid)) {
            if ($gbDry) {
                // Price check: say where the booking is, change nothing.
                $gbReply(['ok' => true, 'duplicate' => true, 'step' => 5,
                    'redirect' => 'booking-confirmation.php?ref=' . urlencode((string)$__existing['booking_reference']),
                    'message' => 'This booking has already been made.']);
            }
            pub_confirm_remember('booking', (string)$__existing['booking_reference']);
            if ($gbWizard) {
                // Book pressed again for a booking already made (same booking id): it counts as done.
                $gbReply(['ok' => true, 'duplicate' => true, 'step' => 5,
                    'redirect' => 'booking-confirmation.php?ref=' . urlencode((string)$__existing['booking_reference'])]);
            }
            header('Location: booking-confirmation.php?ref=' . urlencode((string)$__existing['booking_reference']));
            exit;
        }
        if ($gbDry) {
            // The price check has its own light per-IP limit; it never counts as a booking attempt.
            if (!pub_ip_rate_limit('booking_quote', 60, 600)) {
                throw new Exception('Too many price checks. Please wait a few minutes and try again.');
            }
        } else {
            // Rate limiting: max 5 booking submissions per 10 minutes
            if (!isset($_SESSION['booking_attempts'])) {
                $_SESSION['booking_attempts'] = [];
            }
            $_SESSION['booking_attempts'] = array_filter($_SESSION['booking_attempts'], function ($t) {
                return $t > time() - 600;
            });
            if (count($_SESSION['booking_attempts']) >= 5 || !pub_ip_rate_limit('booking_form', 10, 600)) {
                throw new Exception('Too many booking attempts. Please wait a few minutes before trying again.');
            }
            $_SESSION['booking_attempts'][] = time();
        }

        // Initialize validation errors array
        $validation_errors = [];
        $sanitized_data = [];

        // Validate room_id
        $room_validation = validateRoomId($_POST['room_id'] ?? '');
        if (!$room_validation['valid']) {
            $validation_errors['room_id'] = $room_validation['error'];
        } else {
            $sanitized_data['room_id'] = $room_validation['room']['id'];
        }

        // Validate guest_name
        $name_validation = validateName($_POST['guest_name'] ?? '', 2, true);
        if (!$name_validation['valid']) {
            $validation_errors['guest_name'] = $name_validation['error'];
        } else {
            $sanitized_data['guest_name'] = sanitizeString($name_validation['value'], 100);
        }

        // Validate guest_email
        $guest_email_value = $_POST['guest_email'] ?? '';

        if (empty($guest_email_value)) {
            $validation_errors['guest_email'] = 'Guest email is required';
        } else {
            $guest_email_value = trim($guest_email_value);

            if (!filter_var($guest_email_value, FILTER_VALIDATE_EMAIL)) {
                $validation_errors['guest_email'] = 'Please enter a valid email address';
            } else {
                $sanitized_data['guest_email'] = sanitizeString($guest_email_value, 254);
            }
        }

        // Validate guest_phone
        $phone_validation = validatePhone($_POST['guest_phone'] ?? '');
        if (!$phone_validation['valid']) {
            $validation_errors['guest_phone'] = $phone_validation['error'];
        } else {
            $sanitized_data['guest_phone'] = $phone_validation['sanitized'];
        }

        // Validate guest_country (optional)
        $country_validation = validateText($_POST['guest_country'] ?? '', 0, 100, false);
        if (!$country_validation['valid']) {
            $validation_errors['guest_country'] = $country_validation['error'];
        } else {
            $sanitized_data['guest_country'] = sanitizeString($country_validation['value'], 100);
        }

        // Validate guest_address (optional)
        $address_validation = validateText($_POST['guest_address'] ?? '', 0, 500, false);
        if (!$address_validation['valid']) {
            $validation_errors['guest_address'] = $address_validation['error'];
        } else {
            $sanitized_data['guest_address'] = sanitizeString($address_validation['value'], 500);
        }

        // Validate number_of_guests (total guests: adults + children)
        $guests_validation = validateNumber($_POST['number_of_guests'] ?? '', 1, 20, true);
        if (!$guests_validation['valid']) {
            $validation_errors['number_of_guests'] = $guests_validation['error'];
        } else {
            $sanitized_data['number_of_guests'] = $guests_validation['value'];
        }

        // Validate child_guests (optional)
        $children_validation = validateNumber($_POST['child_guests'] ?? 0, 0, 20, false);
        if (!$children_validation['valid']) {
            $validation_errors['child_guests'] = $children_validation['error'];
        } else {
            $sanitized_data['child_guests'] = (int)($children_validation['value'] ?? 0);
        }

        // Validate check_in_date
        $check_in_validation = validateDate($_POST['check_in_date'] ?? '', false, true);
        if (!$check_in_validation['valid']) {
            $validation_errors['check_in_date'] = $check_in_validation['error'];
        } else {
            $sanitized_data['check_in_date'] = $check_in_validation['date']->format('Y-m-d');
        }

        // Validate check_out_date
        $check_out_validation = validateDate($_POST['check_out_date'] ?? '', false, true);
        if (!$check_out_validation['valid']) {
            $validation_errors['check_out_date'] = $check_out_validation['error'];
        } else {
            $sanitized_data['check_out_date'] = $check_out_validation['date']->format('Y-m-d');
        }

        // Validate date range
        if (empty($validation_errors['check_in_date']) && empty($validation_errors['check_out_date'])) {
            $date_range_validation = validateDateRange($sanitized_data['check_in_date'], $sanitized_data['check_out_date'], 30);
            if (!$date_range_validation['valid']) {
                $validation_errors['dates'] = $date_range_validation['error'];
            }
        }

        // Validate special_requests (optional)
        $requests_validation = validateText($_POST['special_requests'] ?? '', 0, 1000, false);
        if (!$requests_validation['valid']) {
            $validation_errors['special_requests'] = $requests_validation['error'];
        } else {
            $sanitized_data['special_requests'] = sanitizeString($requests_validation['value'], 1000);
        }

        // Adults/children consistency validation
        if (isset($sanitized_data['number_of_guests'], $sanitized_data['child_guests'])) {
            $totalGuests = (int)$sanitized_data['number_of_guests'];
            $childGuests = (int)$sanitized_data['child_guests'];
            $adultGuests = $totalGuests - $childGuests;

            if ($childGuests >= $totalGuests) {
                $validation_errors['child_guests'] = 'At least 1 adult is required for every booking';
            }

            if ($adultGuests < 1) {
                $validation_errors['number_of_guests'] = 'At least 1 adult is required';
            } else {
                $sanitized_data['adult_guests'] = $adultGuests;
            }
        }

        // Check for validation errors
        if ($gbDry) {
            // Price check: only the fields of the steps the guest has reached; the lowest step's messages are the answer.
            $gbFieldSteps = rh_guest_field_steps();
            $gbErrors = [];
            foreach ($validation_errors as $field => $message) {
                $s = $gbFieldSteps[$field] ?? 4;
                if ($s <= $gbUpto) {
                    $gbErrors[$s][$field] = $message;
                }
            }
            if ($gbErrors) {
                ksort($gbErrors);
                $gbStep = (int)array_key_first($gbErrors);
                $gbField = (string)array_key_first($gbErrors[$gbStep]);
                throw new Exception(implode(' ', $gbErrors[$gbStep]));
            }
            if ($gbUpto <= 2) {
                // Dates and party are fine; nothing to price before a room is chosen.
                $gbReply(['ok' => true, 'step' => $gbUpto]);
            }
            // Details not asked yet (step 4): stand-ins so the shared availability check can run. Never saved:
            // the price check stops before anything is written, and the duplicate check needs step 5.
            $sanitized_data += ['guest_name' => 'Guest', 'guest_email' => 'guest@example.invalid', 'guest_phone' => '00000000',
                'guest_country' => '', 'guest_address' => '', 'special_requests' => ''];
        } elseif (!empty($validation_errors)) {
            $error_messages = [];
            // The re-rendered page opens the lowest step with an error (js/booking.js, postedBooking.error_step).
            $gbFieldSteps = rh_guest_field_steps();
            foreach ($validation_errors as $field => $message) {
                $error_messages[] = '• ' . $message;
                $s = $gbFieldSteps[$field] ?? 4;
                if ($gbStep === 0 || $s < $gbStep) {
                    $gbStep = $s;
                    $gbField = (string)$field;
                }
            }
            throw new Exception('Please fix the following before submitting: ' . implode(' ', $error_messages));
        }

        // Load room now so we can apply occupancy policies before availability validation
        $gbStep = 3;
        $gbField = 'room_id';
        $room_pre_stmt = $pdo->prepare("
            SELECT r.*,
                   GREATEST(
                       r.max_guests,
                       COALESCE((SELECT MAX(ir.max_guests_override) FROM individual_rooms ir WHERE ir.room_type_id = r.id AND ir.is_active = 1), 0),
                       COALESCE((SELECT MAX(rc.max_guests_combined) FROM room_combinations rc WHERE rc.combined_room_type_id = r.id AND rc.is_active = 1), 0)
                   ) AS max_guests
            FROM rooms r
            WHERE r.id = ? AND r.is_active = 1
        ");
        $room_pre_stmt->execute([$sanitized_data['room_id']]);
        $selected_room = $room_pre_stmt->fetch(PDO::FETCH_ASSOC);
        if (!$selected_room) {
            throw new Exception('Selected room not found or inactive.');
        }

        // One party in rooms of different types: the guest added rooms (extra_room_types[], in the order added) because the
        // chosen type cannot seat everyone. The server seats the party itself (ga_plan_mixed) and never trusts guest counts
        // from the page. Without extras the single-type flow below runs exactly as before.
        $extraTypeIds = rh_mixed_parse_extras($_POST['extra_room_types'] ?? []);
        if ($extraTypeIds) {
            $mxCheckIn = $sanitized_data['check_in_date'];
            $mxCheckOut = $sanitized_data['check_out_date'];
            $mxTotal = (int)$sanitized_data['number_of_guests'];
            $mxChildren = (int)($sanitized_data['child_guests'] ?? 0);
            $mxAdults = $mxTotal - $mxChildren;
            $mxNights = (int)(new DateTime($mxCheckIn))->diff(new DateTime($mxCheckOut))->days;

            // Add-on packages: validated against the chosen (lead) type and charged on the lead row, as in a split booking.
            $mxPackageTotal = 0.0;
            $mxPackageRows = [];
            $mxPkgIds = (!empty($_POST['package_ids']) && is_array($_POST['package_ids'])) ? array_values(array_unique(array_map('intval', $_POST['package_ids']))) : [];
            if ($mxPkgIds) {
                // A package switched off or no longer offered for this room since the guest ticked it is refused,
                // never silently dropped (owner 2026-11-26).
                $mxPk = rh_packages_for_booking($pdo, (int)$sanitized_data['room_id'], $mxPkgIds, $mxNights, $mxAdults);
                if ($mxPk['missing']) {
                    $gbField = 'package_ids';
                    throw new Exception(rh_package_unavailable_message($mxPk['missing']));
                }
                $mxPackageTotal = $mxPk['total'];
                $mxPackageRows = $mxPk['rows'];
            }

            if (!$gbDry || $gbUpto >= 5) {
                $gbStep = 5;
                $gbField = '';
                $mxDup = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE guest_email = ? AND room_id = ? AND status IN ('pending', 'tentative', 'confirmed', 'checked-in') AND check_in_date = ? AND check_out_date = ?");
                $mxDup->execute([$sanitized_data['guest_email'], $sanitized_data['room_id'], $mxCheckIn, $mxCheckOut]);
                if ((int)$mxDup->fetchColumn() > 0) {
                    throw new Exception('A booking already exists for these dates and room. Please check your existing bookings.');
                }
            }

            $mxPrep = null;
            if ($gbDry || $gbWizard) {
                // Price check: the same checks and prices as rh_mixed_create(), the stock re-check without the lock.
                // Book (wizard): the same prices, compared with the Review total, then handed to rh_mixed_create()
                // so the rows it stores are exactly the ones compared.
                $mxPrep = rh_mixed_prepare($pdo, [
                    'chosen_id' => (int)$sanitized_data['room_id'],
                    'extra_ids' => $extraTypeIds,
                    'total_guests' => $mxTotal,
                    'child_guests' => $mxChildren,
                    'check_in' => $mxCheckIn,
                    'check_out' => $mxCheckOut,
                    'validation_data' => $sanitized_data,
                ]);
                if (empty($mxPrep['ok'])) {
                    $gbStep = (int)$mxPrep['step'];
                    $gbField = (string)$mxPrep['field'];
                    throw new Exception($mxPrep['error'] ?: 'These rooms cannot seat your party.');
                }
                $gbStep = 3;
                $gbField = 'room_id';
                if ($gbDry) {
                    // (Book re-checks the stock under the lock inside rh_mixed_create().)
                    $mxRecheck = rh_mixed_recheck($mxPrep['resolved'], $mxPrep['priced'], $mxCheckIn, $mxCheckOut);
                    if ($mxRecheck !== '') {
                        throw new Exception($mxRecheck);
                    }
                }
                $mxTentativeQuote = isset($_POST['booking_type']) && $_POST['booking_type'] === 'tentative' && getSetting('tentative_bookings_enabled', '1') !== '0';
                $gbRows = [];
                foreach ($mxPrep['priced']['rows'] as $i => $row) {
                    $p = $row['priced'];
                    $gbRows[] = [
                        'room_id' => (int)$row['room_id'], 'name' => (string)($row['room_name'] ?? ''), 'occupancy' => (string)$row['occupancy_type'],
                        'guests' => (int)$row['guests'], 'adults' => (int)$row['adults'], 'children' => (int)$row['children'],
                        'priced' => [
                            'rate' => $p['rate_per_night'], 'child_supplement' => $p['child_supplement'], 'dynamic' => $p['dynamic'],
                        ] + rh_guest_row_amounts($p['stay'], ($i === 0) ? (float)$mxPackageTotal : 0.0),
                    ];
                }
                $mxQuote = rh_guest_build_quote($gbRows, $mxPackageRows, (float)$mxPackageTotal, (int)$mxPrep['nights'], $mxTentativeQuote);
                if ($gbDry) {
                    $gbReply(['ok' => true, 'step' => $gbUpto, 'quote' => $mxQuote]);
                }
                $gbStep = 5;
                $gbField = '';
                $gbQuoteGate($mxQuote);
            }

            $mxPrefix = rh_booking_reference_prefix();
            do {
                $mxReference = $mxPrefix . date('Y') . str_pad(random_int(1, 999999), 6, '0', STR_PAD_LEFT);
                $mxRefCheck = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE booking_reference = ?");
                $mxRefCheck->execute([$mxReference]);
            } while ((int)$mxRefCheck->fetchColumn() > 0);

            $mxTentative = isset($_POST['booking_type']) && $_POST['booking_type'] === 'tentative' && getSetting('tentative_bookings_enabled', '1') !== '0';
            $mxExpires = $mxTentative ? rh_new_hold_expires_at() : null; // Hotel Settings > Booking expiry (null = never expires)
            $mxStatus = $mxTentative ? 'tentative' : 'pending';

            $mxCreated = rh_mixed_create($pdo, [
                'chosen_id' => (int)$sanitized_data['room_id'],
                'extra_ids' => $extraTypeIds,
                'guest_name' => $sanitized_data['guest_name'],
                'guest_email' => $sanitized_data['guest_email'],
                'guest_phone' => $sanitized_data['guest_phone'],
                'guest_country' => $sanitized_data['guest_country'],
                'guest_address' => $sanitized_data['guest_address'],
                'total_guests' => $mxTotal,
                'child_guests' => $mxChildren,
                'check_in' => $mxCheckIn,
                'check_out' => $mxCheckOut,
                'special_requests' => $sanitized_data['special_requests'],
                'status' => $mxStatus,
                'is_tentative' => $mxTentative ? 1 : 0,
                'tentative_expires_at' => $mxExpires,
                'reference' => $mxReference,
                'client_uuid' => idem_normalize_uuid($__incomingClientUuid),
                'package_total' => $mxPackageTotal,
                'package_rows' => $mxPackageRows,
                'validation_data' => $sanitized_data,
                'prepared' => $gbWizard ? $mxPrep : null,
            ]);
            if (empty($mxCreated['success'])) {
                throw new Exception($mxCreated['error'] ?: 'These rooms cannot seat your party.');
            }
            $gbSaved = true;
            $gbSavedRef = (string)($mxCreated['references'][0] ?? $mxReference);
            $mxRef = rh_mixed_finish([
                'created' => $mxCreated,
                'lead_room' => $selected_room,
                'guest_name' => $sanitized_data['guest_name'],
                'guest_email' => $sanitized_data['guest_email'],
                'guest_phone' => $sanitized_data['guest_phone'],
                'check_in' => $mxCheckIn,
                'check_out' => $mxCheckOut,
                'nights' => $mxNights,
                'total_guests' => $mxTotal,
                'adult_guests' => $mxAdults,
                'child_guests' => $mxChildren,
                'special_requests' => $sanitized_data['special_requests'],
                'status' => $mxStatus,
                'is_tentative' => $mxTentative ? 1 : 0,
                'is_tentative_booking' => $mxTentative,
                'tentative_expires_at' => $mxExpires,
            ], $gbWizard);
            // Only Book (wizard) gets here: a plain POST was redirected inside rh_mixed_finish().
            $gbReply(['ok' => true, 'step' => 5, 'redirect' => 'booking-confirmation.php?ref=' . urlencode($mxRef)]);
        }

        // One shared rule set (includes/guest-allocation.php): rooms needed, per-room
        // split, occupancy tier, children policy, 1+ adult per room. The guest page and
        // check-availability.php run the very same function.
        $plan = ga_plan($selected_room, (int)$sanitized_data['number_of_guests'], (int)($sanitized_data['child_guests'] ?? 0));
        $roomPolicy = $plan['policy'];
        $gbStep = 2;
        $gbField = in_array((string)($plan['reason'] ?? ''), ['children_not_allowed', 'children_max'], true) ? 'child_guests' : 'number_of_guests';
        if (empty($roomPolicy['single_enabled']) && empty($roomPolicy['double_enabled']) && empty($roomPolicy['triple_enabled'])) {
            throw new Exception('Selected room type has no enabled occupancy pricing. Please contact support.');
        }
        if (empty($plan['valid'])) {
            throw new Exception($plan['message'] ?: 'Unable to allocate guests across rooms.');
        }
        $bookingAllocation = $plan['allocation'];
        $roomsNeeded = (int)$plan['rooms_needed'];

        // Availability + capacity are validated per ROOM: the capacity check sees the
        // largest party sharing one room, and the child check sees how many rooms carry
        // children, so a party split across several rooms is judged room by room.
        $validation_payload = $sanitized_data;
        $validation_payload['child_rooms_needed'] = (int)$plan['child_rooms_needed'];
        $validation_payload['number_of_guests'] = ga_max_guests_in_one_room($bookingAllocation);
        $validation_result = validateBookingWithAvailability($validation_payload);

        if (!$validation_result['valid'] && ($gbDry || $gbWizard)) {
            [$gbStep, $gbField] = rh_guest_availability_step($validation_result, (int)$sanitized_data['room_id'], $sanitized_data['check_in_date'], $sanitized_data['check_out_date']);
        }
        if (!$validation_result['valid']) {
            // Handle validation errors
            if ($validation_result['type'] === 'availability') {
                // Room availability issue - provide detailed conflict info
                $conflict_message = $validation_result['errors']['availability'];
                if (!empty($validation_result['conflicts'])) {
                    $conflict_message .= ' ' . $validation_result['errors']['conflicts'];
                }
                throw new Exception($conflict_message);
            } elseif ($validation_result['type'] === 'capacity') {
                // Room capacity issue
                throw new Exception($validation_result['errors']['number_of_guests']);
            } else {
                // General validation errors
                $error_messages = [];
                foreach ($validation_result['errors'] as $field => $message) {
                    $error_messages[] = "$field: $message";
                }
                throw new Exception(implode('; ', $error_messages));
            }
        }

        // All validations passed - proceed with booking
        $room_id = $sanitized_data['room_id'];
        $guest_name = $sanitized_data['guest_name'];
        $guest_email = $sanitized_data['guest_email'];
        $guest_phone = $sanitized_data['guest_phone'];
        $guest_country = $sanitized_data['guest_country'];
        $guest_address = $sanitized_data['guest_address'];
        $number_of_guests = $sanitized_data['number_of_guests'];
        $child_guests = (int)($sanitized_data['child_guests'] ?? 0);
        $adult_guests = (int)($sanitized_data['adult_guests'] ?? max(1, $number_of_guests - $child_guests));
        $check_in_date = $sanitized_data['check_in_date'];
        $check_out_date = $sanitized_data['check_out_date'];
        $special_requests = $sanitized_data['special_requests'];

        // Get booking type (standard or tentative)
        $is_tentative_booking = isset($_POST['booking_type'])
            && $_POST['booking_type'] === 'tentative'
            && getSetting('tentative_bookings_enabled', '1') !== '0';

        // Get room details for pricing
        $room = $selected_room;
        $number_of_nights = $validation_result['availability']['nights'];

        // Reserve one joined-room combination per split room up front, so each room is
        // priced from the combination it will actually be assigned.
        $gbStep = 3;
        $gbField = 'room_id';
        $usesCombinations   = roomTypeHasActiveCombinations((int)$room['id']);
        $combinationQueue   = [];
        if ($usesCombinations) {
            $availableCombinationsForPricing = getAvailableRoomCombinations((int)$room['id'], $check_in_date, $check_out_date);
            if (empty($availableCombinationsForPricing)) {
                throw new Exception('All joined rooms for this room type are already reserved for those dates.');
            }
            // Two combinations can list the same physical room (101+102 and 102+103 are
            // both individually available), so the queue cannot simply be the first N —
            // it must be N combinations that share no physical room between them.
            $claimedPhysicalRooms = [];
            foreach ($availableCombinationsForPricing as $candidateCombination) {
                if (count($combinationQueue) >= $roomsNeeded) {
                    break;
                }
                $candidateRoomIds = [(int)$candidateCombination['room_a_id'], (int)$candidateCombination['room_b_id']];
                if (array_intersect($candidateRoomIds, $claimedPhysicalRooms)) {
                    continue;
                }
                $claimedPhysicalRooms = array_merge($claimedPhysicalRooms, $candidateRoomIds);
                $combinationQueue[] = $candidateCombination;
            }

            if (count($combinationQueue) < $roomsNeeded) {
                $availableJoined = count($combinationQueue);
                throw new Exception("Only {$availableJoined} joined-room combination" . ($availableJoined === 1 ? '' : 's') . " available for {$check_in_date} to {$check_out_date}, but your group requires {$roomsNeeded}. Please adjust your guest count or dates.");
            }

            // Headline figures shown to the guest come from the first combination.
            $pricingCombination = $combinationQueue[0];
            $combinedRate = $pricingCombination['price_override'] !== null && $pricingCombination['price_override'] !== ''
                ? (float)$pricingCombination['price_override']
                : (float)$room['price_per_night'];
            $room['price_per_night'] = $combinedRate;
            $room['price_single_occupancy'] = $combinedRate;
            $room['price_double_occupancy'] = $combinedRate;
            $room['price_triple_occupancy'] = $combinedRate;
            $room['max_guests'] = max((int)$room['max_guests'], (int)($pricingCombination['max_guests_combined'] ?? 0));
        }

        // Determine primary occupancy type from the actual split allocation.
        $occupancyPolicy = ga_resolve_policy($room);
        $occupancy_type = $bookingAllocation[0]['occupancy_type'] ?? null;

        if ($occupancy_type === null) {
            $enabledOptions = [];
            if (!empty($occupancyPolicy['single_enabled'])) $enabledOptions[] = 'single';
            if (!empty($occupancyPolicy['double_enabled'])) $enabledOptions[] = 'double';
            if (!empty($occupancyPolicy['triple_enabled'])) $enabledOptions[] = 'triple';
            $optionsList = empty($enabledOptions) ? 'none' : implode(', ', $enabledOptions);
            $gbStep = 2;
            $gbField = 'number_of_guests';
            throw new Exception("No valid occupancy option available for the allocated room. Room configuration allows: {$optionsList}. Please contact support.");
        }

        if (empty($occupancyPolicy['children_allowed']) && $child_guests > 0) {
            throw new Exception('Children are not allowed for the selected room type.');
        }

        $room_price = ga_price_for_occupancy($room, $occupancy_type);

        // ── Dynamic pricing: apply any matching rate plan ──────────────
        $dynamicResult    = applyDynamicPricing($pdo, $room_id, $check_in_date, $check_out_date, $number_of_nights, (float)$room_price);
        $room_price       = $dynamicResult['final_price'];
        $applied_rate_plan_id    = $dynamicResult['rate_plan_id'];
        $applied_rate_plan_label = $dynamicResult['rate_plan_label'];
        $applied_rate_discount   = $dynamicResult['discount_amount'];
        $applied_rate_plan_row   = $dynamicResult['rate_plan_row'];

        $base_amount = $room_price * $number_of_nights;
        // One child-charge rule per room type (includes/pricing.php): % of rate or fixed per night, free children, max per room.
        $childRule = rh_child_rule($room);
        $child_price_multiplier = $childRule['percent'];
        $childSnapshot = rh_child_rule_snapshot($childRule);
        foreach ($bookingAllocation as $allocPart) {
            $childLimitError = rh_child_limit_error($childRule, (int)$allocPart['children'], !empty($occupancyPolicy['children_allowed']), (string)$room['name']);
            if ($childLimitError !== '') {
                throw new Exception($childLimitError);
            }
        }

        $child_supplement_total = rh_child_supplement($childRule, $child_guests, $number_of_nights, (float)$room_price);
        $total_amount = $base_amount + $child_supplement_total;

        $tourism_levy_percent = (float)getSetting('tourism_levy_percent', 0);
        // Levy and VAT are inside the all-in room price (owner 2026-10-24): nothing is added on top here;
        // the saved totals come from rh_stay_totals() below. This value is only a legacy fallback.

        // ── Packages: validate and cost selected add-ons ───────────────
        $selectedPackageIds  = [];
        $packageTotal        = 0.0;
        $packageRowsToInsert = [];
        $rawPkgIds = $_POST['package_ids'] ?? [];
        if (!empty($rawPkgIds) && is_array($rawPkgIds)) {
            $selectedPackageIds = array_values(array_unique(array_map('intval', $rawPkgIds)));
        }
        if (!empty($selectedPackageIds)) {
            // A package switched off or no longer offered for this room since the guest ticked it is refused,
            // never silently dropped (owner 2026-11-26). quantity = the units charged (nights, or persons x nights).
            $pkPick = rh_packages_for_booking($pdo, (int)$room_id, $selectedPackageIds, (int)$number_of_nights, (int)$adult_guests);
            if ($pkPick['missing']) {
                $gbField = 'package_ids';
                throw new Exception(rh_package_unavailable_message($pkPick['missing']));
            }
            $packageTotal = $pkPick['total'];
            $packageRowsToInsert = $pkPick['rows'];
        }
        $total_amount += $packageTotal;

        // Check for duplicate bookings (same email, room, overlapping dates)
        if (!$gbDry || $gbUpto >= 5) {
            $gbStep = 5;
            $gbField = '';
            $dup_check = $pdo->prepare("
                SELECT COUNT(*) as count FROM bookings
                WHERE guest_email = ? AND room_id = ?
                AND status IN ('pending', 'tentative', 'confirmed', 'checked-in')
                AND check_in_date = ? AND check_out_date = ?
            ");
            $dup_check->execute([
                $sanitized_data['guest_email'],
                $sanitized_data['room_id'],
                $check_in_date,
                $check_out_date
            ]);
            if ($dup_check->fetch(PDO::FETCH_ASSOC)['count'] > 0) {
                throw new Exception('A booking already exists for these dates and room. Please check your existing bookings.');
            }
        }

        // Stock re-check: enough rooms of this type must be free for EVERY night (inventory minus overlapping
        // bookings), for ALL rooms the party needs. The save runs it under the lock, the price check without.
        $gbRecheck = static function () use ($room_id, $check_in_date, $check_out_date, $child_guests, $bookingAllocation, $roomsNeeded, $room, $usesCombinations, $combinationQueue): void {
            $childRoomsNeeded = ga_child_rooms($bookingAllocation);
            $lockedAvailability = checkRoomAvailability($room_id, $check_in_date, $check_out_date, null, $child_guests, $childRoomsNeeded);
            $inventoryError = ga_inventory_error($lockedAvailability, $roomsNeeded, (string)$room['name'], $check_in_date, $check_out_date);
            if ($inventoryError !== '') {
                throw new Exception($inventoryError . ' Please adjust your dates, guest count or room type.');
            }
            // Joined rooms: a member-type booking committed a moment ago has no room yet (see the helper).
            if ($usesCombinations) {
                $joinedErr = rh_joined_members_stock_error($combinationQueue, $check_in_date, $check_out_date);
                if ($joinedErr !== '') {
                    throw new Exception($joinedErr . ' Please adjust your dates or room type.');
                }
            }
        };

        if ($gbDry || $gbWizard) {
            // Price check: every room priced by the same helper the insert loop below uses.
            // Book (wizard): the same figures, compared with the Review total before anything is written.
            $gbStep = 3;
            $gbField = 'room_id';
            if ($gbDry) {
                $gbRecheck(); // (Book re-checks the stock under the lock below.)
            }
            $gbRows = [];
            for ($i = 0; $i < $roomsNeeded; $i++) {
                $allocationPart = $bookingAllocation[$i];
                $gbRows[] = [
                    'room_id' => (int)$room_id, 'name' => (string)($selected_room['name'] ?? ''), 'occupancy' => (string)$allocationPart['occupancy_type'],
                    'guests' => (int)$allocationPart['guests'], 'adults' => (int)$allocationPart['adults'], 'children' => (int)$allocationPart['children'],
                    'priced' => rh_guest_price_row($pdo, $room, $selected_room, $usesCombinations ? $combinationQueue[$i] : null, (int)$room_id,
                        $check_in_date, $check_out_date, (int)$number_of_nights, (string)$allocationPart['occupancy_type'],
                        (int)$allocationPart['children'], $childRule, ($i === 0) ? (float)$packageTotal : 0.0),
                ];
            }
            $gbQuote = rh_guest_build_quote($gbRows, $packageRowsToInsert, (float)$packageTotal, (int)$number_of_nights, (bool)$is_tentative_booking);
            if ($gbDry) {
                $gbReply(['ok' => true, 'step' => $gbUpto, 'quote' => $gbQuote]);
            }
            $gbStep = 5;
            $gbField = '';
            $gbQuoteGate($gbQuote);
        }

        // Generate unique booking reference (guaranteed unique)
        $ref_prefix = rh_booking_reference_prefix();
        do {
            $booking_reference = $ref_prefix . date('Y') . str_pad(random_int(1, 999999), 6, '0', STR_PAD_LEFT);
            $ref_check = $pdo->prepare("SELECT COUNT(*) as count FROM bookings WHERE booking_reference = ?");
            $ref_check->execute([$booking_reference]);
            $ref_exists = $ref_check->fetch(PDO::FETCH_ASSOC)['count'] > 0;
        } while ($ref_exists);

        // Determine status and tentative expiration
        $booking_status = $is_tentative_booking ? 'tentative' : 'pending';
        $is_tentative = $is_tentative_booking ? 1 : 0;
        $tentative_expires_at = null;

        if ($is_tentative_booking) {
            // Hold length from Hotel Settings > Booking expiry (default 48 hours); null while bookings never expire.
            $tentative_expires_at = rh_new_hold_expires_at();
        }

        // Auto-split guests across multiple bookings using the validated allocation.
        $maxGuestsPerRoom = (int)($room['max_guests'] ?? 1);
        if ($maxGuestsPerRoom < 1) $maxGuestsPerRoom = 1;

        // Insert booking(s) with transaction for data integrity.
        // Conflict check is now INSIDE the transaction with a per-room row lock to
        // prevent the classic check-then-insert race that allows overbooking when two
        // guests submit for the last room simultaneously.
        // The set of room types to lock (this one plus joined-room types sharing its rooms) is read BEFORE the
        // transaction: a plain read inside it would open the snapshot ahead of the locks.
        $lockTypeIds = rh_related_room_type_ids($pdo, [(int)$room_id]);
        $pdo->beginTransaction();

        try {
            // Per-room serialisation lock — concurrent transactions wait here until
            // the current insert+commit finishes, eliminating the race window.
            // Also locks the joined-room types that share physical rooms with this one (ascending id).
            rh_lock_room_types($pdo, $lockTypeIds);

            // Re-check under the lock (the closure above, shared with the price check).
            $gbRecheck();

            $insert_stmt = $pdo->prepare("
                INSERT INTO bookings (
                    booking_reference, room_id, guest_name, guest_email, guest_phone,
                    guest_country, guest_address, number_of_guests, adult_guests, child_guests,
                    child_price_multiplier, child_charge_mode, child_charge_amount, free_children,
                    check_in_date, check_out_date, number_of_nights,
                    total_amount, amount_due, vat_rate, vat_amount, total_with_vat, child_supplement_total, tourism_levy_amount, tourism_levy_percent,
                    special_requests, status,
                    is_tentative, tentative_expires_at, occupancy_type, client_uuid,
                    rate_plan_id, rate_plan_label, rate_plan_discount, package_total
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            // Build per-row idempotency tag. The first row uses the client uuid verbatim;
            // split-bookings get a deterministic suffix so each row stays unique while
            // the SAME client uuid is still findable via the first row on resubmit.
            $__idemBase = idem_normalize_uuid($__incomingClientUuid);

            $createdBookingIds = [];
            $createdReferences = [];
            $createdPriceSnaps = [];
            $createdBookingTotals = [];
            $createdGuestCounts = [];
            $bookingGroupTotal = 0.0;
            $bookingGroupVat = 0.0;
            $bookingGroupTotalWithVat = 0.0;
            $bookingGroupChildSupplementTotal = 0.0;
            $bookingGroupTourismLevyTotal = 0.0;

            for ($i = 0; $i < $roomsNeeded; $i++) {
                $allocationPart = $bookingAllocation[$i];
                $guestsThisBooking = (int)$allocationPart['guests'];
                $adultsThisBooking = (int)$allocationPart['adults'];
                $childrenThisBooking = (int)$allocationPart['children'];
                $occThisBooking = $allocationPart['occupancy_type'];

                // Price this room off the combination it will actually be assigned, with the one helper the price
                // check also uses (includes/guest-booking-quote.php). Packages go on the first room only.
                $pricedThisBooking = rh_guest_price_row($pdo, $room, $selected_room, $usesCombinations ? $combinationQueue[$i] : null, (int)$room_id,
                    $check_in_date, $check_out_date, (int)$number_of_nights, (string)$occThisBooking, $childrenThisBooking, $childRule,
                    ($i === 0) ? (float)$packageTotal : 0.0);
                $baseRateThisBooking = $pricedThisBooking['base_rate'];
                $dynamicThisBooking = $pricedThisBooking['dynamic'];
                $rateThisBooking = $pricedThisBooking['rate'];
                $pkgTotalThisBooking = $pricedThisBooking['package_total'];
                $childSupplementThisBooking = $pricedThisBooking['child_supplement'];
                $tourismLevyThisBooking = $pricedThisBooking['levy'];
                $vatRateThisBooking     = $pricedThisBooking['vat_rate'];
                $vatAmtThisBooking      = $pricedThisBooking['vat'];
                $totalWithVatBooking    = $pricedThisBooking['total_with_vat'];
                // total_amount convention: net of VAT, levy included (net + levy);
                // total_with_vat = net + levy + VAT = everything the guest owes.
                $totalThisBooking       = $pricedThisBooking['total_amount'];
                $tourismLevyPctBooking  = $pricedThisBooking['levy_rate'];

                $refForBooking = ($i === 0) ? $booking_reference : ($booking_reference . '-' . ($i + 1));
                if ($i > 0) {
                    $uniqueCheck = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE booking_reference = ?");
                    while (true) {
                        $uniqueCheck->execute([$refForBooking]);
                        if ((int)$uniqueCheck->fetchColumn() === 0) {
                            break;
                        }
                        $refForBooking .= 'X';
                    }
                }

                $requestsForBooking = $special_requests;
                if ($roomsNeeded > 1) {
                    $requestsForBooking = trim($special_requests . ' | Split booking part ' . ($i + 1) . '/' . $roomsNeeded);
                }

                $rowUuid = $__idemBase ? ($i === 0 ? $__idemBase : $__idemBase . '-' . ($i + 1)) : null;
                $insert_stmt->execute([
                    $refForBooking,
                    $room_id,
                    $guest_name,
                    $guest_email,
                    $guest_phone,
                    $guest_country,
                    $guest_address,
                    $guestsThisBooking,
                    $adultsThisBooking,
                    $childrenThisBooking,
                    $childSnapshot['child_price_multiplier'],
                    $childSnapshot['child_charge_mode'],
                    $childSnapshot['child_charge_amount'],
                    $childSnapshot['free_children'],
                    $check_in_date,
                    $check_out_date,
                    $number_of_nights,
                    $totalThisBooking,      // total_amount   — priced amount
                    $totalWithVatBooking,   // amount_due     — what the guest owes
                    $vatRateThisBooking,
                    $vatAmtThisBooking,
                    $totalWithVatBooking,   // total_with_vat
                    $childSupplementThisBooking,
                    $tourismLevyThisBooking,
                    $tourismLevyPctBooking,
                    $requestsForBooking,
                    $booking_status,
                    $is_tentative,
                    $tentative_expires_at,
                    $occThisBooking,
                    $rowUuid,
                    $dynamicThisBooking['rate_plan_id'],
                    $dynamicThisBooking['rate_plan_label'] ?: null,
                    $dynamicThisBooking['discount_amount'] ?: null,
                    $pkgTotalThisBooking
                ]);

                $newBookingId = (int)$pdo->lastInsertId();
                if ($usesCombinations) {
                    // Assign the exact combination this room was priced from above.
                    // assignRoomCombinationToBooking() re-validates availability under
                    // the transaction's lock, so a combination taken since the queue was
                    // built still fails here rather than being silently double-booked.
                    $assignment = assignRoomCombinationToBooking($newBookingId, (int)$combinationQueue[$i]['id']);
                    if (empty($assignment['success'])) {
                        throw new Exception($assignment['message'] ?: 'Joined rooms are no longer available for those dates. Please choose another date or room type.');
                    }
                }

                // History: how this row's price was worked out, as saved (same keys as admin create-booking.php).
                // Plain values only here; rounded and logged after the commit, where a failure never stops the booking.
                $createdPriceSnaps[] = [
                    'source' => $usesCombinations ? 'joined_room' : (!empty($dynamicThisBooking['rate_plan_id']) ? 'rate_plan' : 'room_type'),
                    'rate' => $rateThisBooking, 'list_rate' => $baseRateThisBooking,
                    'nights' => (int)$number_of_nights, 'occupancy' => $occThisBooking, 'room_type_id' => (int)$room_id, 'room_type' => (string)($room['name'] ?? ''),
                    'rate_plan_id' => $dynamicThisBooking['rate_plan_id'] ?? null, 'rate_plan_label' => ($dynamicThisBooking['rate_plan_label'] ?? '') ?: null,
                    'rate_plan_discount' => ($dynamicThisBooking['discount_amount'] ?? 0) ?: null, 'child_supplement' => $childSupplementThisBooking,
                    'vat_rate' => $vatRateThisBooking, 'vat_amount' => $vatAmtThisBooking, 'levy_rate' => $tourismLevyPctBooking, 'levy_amount' => $tourismLevyThisBooking,
                    'total_with_vat' => $totalWithVatBooking, 'joined_rooms_id' => $usesCombinations ? (int)($combinationQueue[$i]['id'] ?? 0) : null,
                ];
                $createdBookingIds[] = $newBookingId;
                $createdReferences[] = $refForBooking;
                $createdBookingTotals[] = $totalThisBooking;
                $createdGuestCounts[] = $guestsThisBooking;
                $bookingGroupTotal += $totalThisBooking;
                $bookingGroupVat += $vatAmtThisBooking;
                $bookingGroupTotalWithVat += $totalWithVatBooking;
                $bookingGroupChildSupplementTotal += $childSupplementThisBooking;
                $bookingGroupTourismLevyTotal += $tourismLevyThisBooking;
            }

            // A split party (e.g. 4 guests in 2 rooms) is one group: link every later room to the first, the same
            // way the admin group booking does (primary_booking_id NULL on the lead), so the cancel dialog offers
            // the whole group and one room cannot be left holding stock.
            if (count($createdBookingIds) > 1) {
                $linkGroupStmt = $pdo->prepare("UPDATE bookings SET primary_booking_id = ? WHERE id = ?");
                foreach (array_slice($createdBookingIds, 1) as $secondaryBookingId) {
                    $linkGroupStmt->execute([$createdBookingIds[0], $secondaryBookingId]);
                }
            }

            // Cancellation policy locked onto every room of this booking (after linking; Off = nothing happens).
            rh_cancel_policy_stamp($pdo, $createdBookingIds);

            // Insert booking_packages rows inside the transaction (atomic with the booking insert)
            if (!empty($packageRowsToInsert) && !empty($createdBookingIds)) {
                $pkgStmt = $pdo->prepare("INSERT INTO booking_packages
                    (booking_id, package_id, package_name, price_type, price_amount, quantity, total_cost)
                    VALUES (?, ?, ?, ?, ?, ?, ?)");
                foreach ($packageRowsToInsert as $pkgRow) {
                    $pkgStmt->execute([
                        $createdBookingIds[0],
                        $pkgRow['package_id'],
                        $pkgRow['package_name'],
                        $pkgRow['price_type'],
                        $pkgRow['price_amount'],
                        max(1, (int)($pkgRow['quantity'] ?? 1)),
                        $pkgRow['total_cost'],
                    ]);
                }
            }

            // Commit transaction - booking + packages secured atomically
            $pdo->commit();
            $gbSaved = true;
            $gbSavedRef = (string)($createdReferences[0] ?? $booking_reference);

            // Log booking creation to timeline
            foreach ($createdBookingIds as $index => $bookingId) {
                $timelineBookingData = [
                    'id' => $bookingId,
                    'booking_reference' => $createdReferences[$index],
                    'room_id' => $room_id,
                    'guest_name' => $guest_name,
                    'guest_email' => $guest_email,
                    'check_in_date' => $check_in_date,
                    'check_out_date' => $check_out_date,
                    'number_of_nights' => $number_of_nights,
                    'number_of_guests' => $createdGuestCounts[$index] ?? $number_of_guests,
                    'total_amount' => $createdBookingTotals[$index] ?? $total_amount,
                    'status' => $booking_status,
                    'is_tentative' => $is_tentative
                ];
                $priceSnap = null;
                try {
                    $priceSnap = $createdPriceSnaps[$index] ?? null;
                    if (is_array($priceSnap)) {
                        $priceSnap['rate'] = round((float)$priceSnap['rate'], 2);
                        $priceSnap['list_rate'] = round((float)$priceSnap['list_rate'], 2);
                        $priceSnap['child_supplement'] = round((float)$priceSnap['child_supplement'], 2);
                    }
                } catch (Throwable $snapEx) {
                    $priceSnap = null;
                }
                logBookingCreated($timelineBookingData, 'guest', null, $guest_name, $priceSnap);
                logBookingCreatedAudit($bookingId, $createdReferences[$index], 'guest', $guest_name, $priceSnap);
            }

            // Send email notifications using working email system
            $booking_data = [
                'id' => $createdBookingIds[0] ?? $pdo->lastInsertId(),
                'booking_reference' => $createdReferences[0] ?? $booking_reference,
                'room_id' => $room_id,
                'guest_name' => $guest_name,
                'guest_email' => $guest_email,
                'guest_phone' => $guest_phone,
                'check_in_date' => $check_in_date,
                'check_out_date' => $check_out_date,
                'number_of_nights' => $number_of_nights,
                'number_of_guests' => $number_of_guests,
                'adult_guests' => $adult_guests,
                'child_guests' => $child_guests,
                'child_price_multiplier' => $child_price_multiplier,
                'child_charge_mode' => $childSnapshot['child_charge_mode'],
                'child_charge_amount' => $childSnapshot['child_charge_amount'],
                'free_children' => $childSnapshot['free_children'],
                'rooms_in_group' => max(1, count(array_filter($bookingAllocation, static fn($p) => (int)$p['children'] > 0))), // rooms carrying children
                'child_supplement_total' => $bookingGroupChildSupplementTotal,
                'tourism_levy_amount' => $bookingGroupTourismLevyTotal,
                'tourism_levy_percent' => $tourism_levy_percent,
                'total_amount' => $bookingGroupTotal,
                'vat_amount' => round($bookingGroupVat, 2),
                'total_with_vat' => round($bookingGroupTotalWithVat, 2),
                'amount_due' => round($bookingGroupTotalWithVat, 2),
                'special_requests' => $special_requests,
                'status' => $booking_status,
                'is_tentative' => $is_tentative,
                'tentative_expires_at' => $tentative_expires_at,
                'occupancy_type' => $occupancy_type,
                'room_price' => $roomsNeeded > 1
                    ? round($bookingGroupTotal / max(1, $number_of_nights), 2)
                    : $room_price,
                'room_price_per_room' => $room_price,
                'rooms_needed' => $roomsNeeded,
                'split_count' => count($createdReferences),
                'all_references' => $createdReferences
            ];

            // Send appropriate email based on booking type
            if ($is_tentative_booking) {
                // Send tentative booking confirmation email
                $email_result = sendTentativeBookingConfirmedEmail($booking_data);
                $log_type = "Tentative booking confirmed";
            } else {
                // Send standard booking received email
                $email_result = sendBookingReceivedEmail($booking_data);
                $log_type = "Booking received";
            }

            // Log email result for debugging
            if (!$email_result['success']) {
                error_log("Failed to send {$log_type} email: " . $email_result['message']);
            } else {
                // Log success with preview URL if available
                $logMsg = "{$log_type} email processed (PHPMailer)";
                if (isset($email_result['preview_url'])) {
                    $logMsg .= " - Preview: " . $email_result['preview_url'];
                }
                error_log($logMsg);
            }

            // Send notification to admin (simplified PHPMailer)
            $admin_result = sendAdminNotificationEmail($booking_data);

            if (!$admin_result['success']) {
                error_log("Failed to send admin notification: " . $admin_result['message']);
            } else {
                // Log success with preview URL if available
                $logMsg = "Admin notification processed (PHPMailer)";
                if (isset($admin_result['preview_url'])) {
                    $logMsg .= " - Preview: " . $admin_result['preview_url'];
                }
                error_log($logMsg);
            }

            // Success - redirect to confirmation
            // Burn the per-render idempotency token so the next form load gets a fresh one,
            // letting the same browser create a NEW booking afterwards.
            unset($_SESSION['booking_form_uuid']);
            $_SESSION['booking_success'] = [
                'reference' => $createdReferences[0] ?? $booking_reference,
                'guest_name' => $guest_name,
                'room_name' => $room['name'],
                'check_in' => $check_in_date,
                'check_out' => $check_out_date,
                'nights' => $number_of_nights,
                'total' => round($bookingGroupTotalWithVat, 2),   // what the guest owes
                'vat_amount' => round($bookingGroupVat, 2),
                'levy_amount' => round($bookingGroupTourismLevyTotal, 2),
                'email_sent' => $email_result['success'],
                'is_tentative' => $is_tentative,
                'tentative_expires_at' => $tentative_expires_at,
                'split_count' => count($createdReferences),
                'all_references' => $createdReferences
            ];

            pub_confirm_remember('booking', (string)($createdReferences[0] ?? $booking_reference));
            if ($gbWizard) {
                $gbReply(['ok' => true, 'step' => 5, 'redirect' => 'booking-confirmation.php?ref=' . urlencode($createdReferences[0] ?? $booking_reference)]);
            }
            header('Location: booking-confirmation.php?ref=' . urlencode($createdReferences[0] ?? $booking_reference));
            exit;
        } catch (Exception $e) {
            // Rollback on insert error
            if ($pdo->inTransaction() && !($gbWizard && $gbSaved)) {
                $pdo->rollBack();
            }
            throw $e;
        }
    } catch (Exception $e) {
        if ($gbWizard && $gbSaved) {
            // Book: the rows are committed, a later step failed. Never "nothing was saved": go to the booking.
            error_log('Guest booking ' . $gbSavedRef . ' saved; a later step failed: ' . $e->getMessage());
            $gbSavedReply($gbSavedRef);
        }
        // Rollback transaction on any error
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error_message = rh_is_lock_conflict($e) ? rh_lock_conflict_message() : $e->getMessage();
        if (rh_is_lock_conflict($e)) {
            $gbStep = 0;
            $gbField = '';
        }
        if ($gbDry || $gbWizard) {
            $gbReply(['ok' => false, 'step' => rh_is_lock_conflict($e) ? 0 : $gbStep, 'message' => $error_message, 'field' => $gbField]);
        }
    } catch (Throwable $e) {
        // A PHP error (not an Exception). A plain POST behaves exactly as before (the error is not caught here).
        if (!$gbWizard) {
            throw $e;
        }
        if ($gbSaved) {
            error_log('Guest booking ' . $gbSavedRef . ' saved; a later step failed: ' . $e->getMessage());
            $gbSavedReply($gbSavedRef);
        }
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Guest booking (Book) failed before saving: ' . $e->getMessage());
        $gbReply(['ok' => false, 'step' => 5, 'field' => '',
            'message' => 'Something went wrong and your booking was not saved. Please try again in a moment.']);
    }
}

// Get pre-selected room from URL
$preselected_room_id = isset($_GET['room_id']) ? (int)$_GET['room_id'] : null;
$preselected_room = null;

// Handle hero widget GET parameters
$hero_check_in = '';
$hero_check_out = '';
$hero_guests = '';
$hero_children = '';
$hero_room_type = '';

if (isset($_GET['check_in']) && !empty($_GET['check_in'])) {
    $hero_check_in = sanitizeString($_GET['check_in'], 10);
    // Validate date format
    if (DateTime::createFromFormat('Y-m-d', $hero_check_in) === false) {
        $hero_check_in = '';
    }
}

if (isset($_GET['check_out']) && !empty($_GET['check_out'])) {
    $hero_check_out = sanitizeString($_GET['check_out'], 10);
    // Validate date format
    if (DateTime::createFromFormat('Y-m-d', $hero_check_out) === false) {
        $hero_check_out = '';
    }
}

if (isset($_GET['guests']) && !empty($_GET['guests'])) {
    $hero_guests = (int)$_GET['guests'];
    if ($hero_guests < 1 || $hero_guests > 20) {
        $hero_guests = '';
    }
}

if (isset($_GET['children']) && !empty($_GET['children'])) {
    $hero_children = (int)$_GET['children'];
    if ($hero_children < 0 || $hero_children > 19) {
        $hero_children = '';
    }
}

if (isset($_GET['room_type']) && !empty($_GET['room_type'])) {
    $hero_room_type = sanitizeString($_GET['room_type'], 100);
    // Map room type to room_id if not already set
    if (!$preselected_room_id) {
        $room_type_mapping = [
            'standard' => 'Standard Room',
            'deluxe' => 'Deluxe Room',
            'suite' => 'Suite',
            'family' => 'Family Room'
        ];
        // We'll handle this in JavaScript after fetching rooms
    }
}

// A rejected submission re-renders this page: restore everything the guest chose
// (dates, room, guests, children, booking type, add-ons) so they never start over.
// Values are strictly validated here and only ever emitted through json_encode / casts.
$posted_room_id = 0;
$posted_booking_type = '';
$posted_package_ids = [];
$posted_extra_room_types = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($error_message)) {
    $posted_extra_room_types = rh_mixed_parse_extras($_POST['extra_room_types'] ?? []);
    foreach (['check_in_date' => 'hero_check_in', 'check_out_date' => 'hero_check_out'] as $postKey => $varName) {
        $postedDate = trim((string)($_POST[$postKey] ?? ''));
        $parsedDate = DateTime::createFromFormat('Y-m-d', $postedDate);
        if ($parsedDate !== false && $parsedDate->format('Y-m-d') === $postedDate) {
            $$varName = $postedDate;
        }
    }
    $postedGuests = (int)($_POST['number_of_guests'] ?? 0);
    if ($postedGuests >= 1 && $postedGuests <= 20) {
        $hero_guests = $postedGuests;
        $postedChildren = (int)($_POST['child_guests'] ?? 0);
        $hero_children = ($postedChildren >= 1 && $postedChildren <= 19) ? $postedChildren : '';
    }
    $posted_room_id = (int)($_POST['room_id'] ?? 0);
    $posted_booking_type = (($_POST['booking_type'] ?? '') === 'tentative') ? 'tentative' : 'standard';
    if (!empty($_POST['package_ids']) && is_array($_POST['package_ids'])) {
        $posted_package_ids = array_values(array_unique(array_filter(array_map('intval', $_POST['package_ids']))));
    }
}

// Fetch available rooms for booking form with all details needed for validation
$rooms_stmt = $pdo->query("
    SELECT r.id, r.name, r.price_per_night, r.price_single_occupancy, r.price_double_occupancy,
           r.price_triple_occupancy, r.child_price_multiplier,
           r.child_charge_mode, r.child_charge_amount, r.free_children, r.max_children,
           GREATEST(
               r.max_guests,
               COALESCE((SELECT MAX(ir.max_guests_override) FROM individual_rooms ir WHERE ir.room_type_id = r.id AND ir.is_active = 1), 0),
               COALESCE((SELECT MAX(rc.max_guests_combined) FROM room_combinations rc WHERE rc.combined_room_type_id = r.id AND rc.is_active = 1), 0)
           ) AS max_guests,
           r.rooms_available, r.total_rooms, r.short_description, r.image_url,
           r.single_occupancy_enabled, r.double_occupancy_enabled, r.triple_occupancy_enabled,
           r.children_allowed, r.badge
    FROM rooms r
    WHERE r.is_active = 1
    ORDER BY r.display_order ASC
");
$available_rooms = $rooms_stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($available_rooms as &$__r) { // real sellable rooms, not the drifting stored figure
    $__r['rooms_available'] = rh_room_type_sellable_count((int)$__r['id'], (int)$__r['rooms_available']);
}
unset($__r);

// Extract unique badges for room category filters
$room_badges = ['All'];
$badge_counts = ['All' => count($available_rooms)];
foreach ($available_rooms as $room) {
    if (!empty($room['badge'])) {
        $badge_key = $room['badge'];
        if (!in_array($badge_key, $room_badges)) {
            $room_badges[] = $badge_key;
        }
        $badge_counts[$badge_key] = isset($badge_counts[$badge_key]) ? $badge_counts[$badge_key] + 1 : 1;
    }
}

// Build rooms data for JavaScript with occupancy pricing
$rooms_data = [];
foreach ($available_rooms as $room) {
    $policy = resolveOccupancyPolicy($room, null);
    $rooms_data[] = [
        'id' => (int)$room['id'],
        'name' => $room['name'],
        'max_guests' => (int)$room['max_guests'],
        'price_per_night' => (float)$room['price_per_night'],
        'price_single_occupancy' => (float)($room['price_single_occupancy'] ?? $room['price_per_night']),
        'price_double_occupancy' => (float)($room['price_double_occupancy'] ?? $room['price_per_night']),
        'price_triple_occupancy' => (float)($room['price_triple_occupancy'] ?? $room['price_per_night']),
        'child_price_multiplier' => rh_child_rule($room)['percent'],
        'child_rule' => rh_child_rule_js(rh_child_rule($room)),
        'rooms_available' => (int)$room['rooms_available'],
        'total_rooms' => (int)$room['total_rooms'],
        'single_enabled' => (int)$policy['single_enabled'],
        'double_enabled' => (int)$policy['double_enabled'],
        'triple_enabled' => (int)$policy['triple_enabled'],
        'children_allowed' => (int)$policy['children_allowed']
    ];
}

// Get pre-selected room details
if ($preselected_room_id) {
    foreach ($available_rooms as $room) {
        if ($room['id'] == $preselected_room_id) {
            $preselected_room = $room;
            break;
        }
    }
}

// Fetch site settings
$site_name = getSetting('site_name');
$site_logo = getSetting('site_logo');
$currency_symbol = getSetting('currency_symbol');
$phone_main = getSetting('phone_main');
$email_reservations = getSetting('email_reservations');
$email_reservations_esc = addslashes($email_reservations); // For JavaScript

// Get maximum advance booking days
$max_advance_days = (int)getSetting('max_advance_booking_days', 30);
$max_advance_date = date('Y-m-d', strtotime("+{$max_advance_days} days"));

// Build blocked date sets for booking calendar parity with admin logic
// - Global blocked dates apply to all rooms (room_id IS NULL)
// - Room blocked dates apply only to that room
$blocked_dates_by_room = [];
$global_blocked_dates = [];
$calendar_start_date = date('Y-m-d');
$calendar_end_date = $max_advance_date;
$calendar_blocked_dates = getBlockedDates(null, $calendar_start_date, $calendar_end_date);

foreach ($calendar_blocked_dates as $bd) {
    $blockedDate = $bd['block_date'] ?? null;
    if (!$blockedDate) {
        continue;
    }

    if (($bd['block_scope'] ?? 'type') === 'individual') {
        continue;
    }

    if ($bd['room_id'] === null || $bd['room_id'] === '') {
        $global_blocked_dates[$blockedDate] = true;
        continue;
    }

    $roomIdKey = (int)$bd['room_id'];
    if (!isset($blocked_dates_by_room[$roomIdKey])) {
        $blocked_dates_by_room[$roomIdKey] = [];
    }
    $blocked_dates_by_room[$roomIdKey][$blockedDate] = true;
}

// Nights on which every room of a type is off on its own (each room blocked, out of service or in a
// maintenance window; for a joined type every pair): the type is as unsellable as a room-type block.
require_once __DIR__ . '/includes/blocked-nights.php';
foreach (rh_fully_blocked_type_nights($pdo, $calendar_start_date, $calendar_end_date) as $fullTypeId => $fullNights) {
    foreach ($fullNights as $fullNight) {
        $blocked_dates_by_room[(int)$fullTypeId][$fullNight] = true;
    }
}

// Normalize to indexed arrays for JSON output
$global_blocked_dates = array_keys($global_blocked_dates);
foreach ($blocked_dates_by_room as $roomId => $datesMap) {
    $blocked_dates_by_room[$roomId] = array_keys($datesMap);
}

// Get booked dates for all rooms (including tentative bookings)
// This ensures the calendar shows unavailable dates on page load
$booked_dates_by_room = [];
try {
    // Get all active rooms
    $roomsStmt = $pdo->query("SELECT id FROM rooms WHERE is_active = 1");
    $activeRooms = $roomsStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($activeRooms as $room) {
        $roomId = (int)$room['id'];
        $bookedDates = getBookedDatesForRoom($roomId, $calendar_start_date, $calendar_end_date);
        $booked_dates_by_room[$roomId] = $bookedDates;
    }
} catch (PDOException $e) {
    error_log("Error getting booked dates: " . $e->getMessage());
    $booked_dates_by_room = [];
}

// Get payment policy
$payment_policy = getSetting('payment_policy');

// Fetch policies for footer modals
$policies = [];
try {
    $policyStmt = $pdo->query("SELECT slug, title, summary, content FROM policies WHERE is_active = 1 ORDER BY display_order ASC, id ASC");
    $policies = $policyStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching policies: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <?php
    $seo_data = [
        'title' => 'Book Your Stay | ' . $site_name,
        'description' => "Book your stay at {$site_name}. Choose from our luxurious rooms and suites, and enjoy a memorable experience.",
        'type' => 'website'
    ];
    require_once 'includes/seo-meta.php';
    ?>

    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="format-detection" content="telephone=yes">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,500;0,600;1,300;1,400;1,500&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet" media="print" onload="this.media='all'">

    <!-- Main CSS - Loads all stylesheets in correct order -->
    <link rel="stylesheet" href="css/base/critical.css">
    <link rel="stylesheet" href="css/main.css">

    <!-- Flatpickr CSS -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
</head>

<body class="booking-page">
    <?php include 'includes/loader.php'; ?>

    <?php include 'includes/header.php'; ?>
    <?php include 'includes/alert.php'; ?>

    <main id="main-content">
        <div class="main-content">
            <div class="booking-header">
                <p class="booking-header__eyebrow"><i class="fas fa-bed"></i> Room Reservation</p>
                <h1>Book Your Stay</h1>
                <p class="booking-header__sub">Select your dates and room below. We'll confirm your reservation within 24 hours.</p>
                <div class="booking-header__trust">
                    <span><i class="fas fa-shield-alt"></i> Secure Booking</span>
                    <span class="trust-divider">·</span>
                    <span><i class="fas fa-clock"></i> Fast Confirmation</span>
                    <span class="trust-divider">·</span>
                    <span><i class="fas fa-headset"></i> 24/7 Support</span>
                </div>
            </div>

            <?php if (isset($error_message)): ?>
                <?php showAlert($error_message, 'error'); ?>
            <?php endif; ?>

            <div class="booking-form-wrapper">
                <!-- Booking steps: shown by js/booking.js (without JS the whole form shows at once) -->
                <nav class="gb-stepbar" id="gbStepBar" aria-label="Booking steps" hidden>
                    <ol class="gb-stepbar__list">
                        <?php foreach ([1 => 'When', 2 => 'Who', 3 => 'Room', 4 => 'Your details', 5 => 'Review'] as $gbN => $gbLabel): ?>
                        <li class="gb-stepbar__item">
                            <button type="button" class="gb-stepbar__btn" data-gb-go="<?php echo $gbN; ?>">
                                <span class="gb-stepbar__num" aria-hidden="true"><?php echo $gbN; ?></span>
                                <span class="gb-stepbar__label"><?php echo htmlspecialchars($gbLabel); ?></span>
                            </button>
                        </li>
                        <?php endforeach; ?>
                    </ol>
                </nav>
                <form method="POST" action="<?php echo htmlspecialchars($_SERVER['PHP_SELF']); ?>" class="booking-form-card" id="bookingForm" novalidate>
                <?php
                // Per-render idempotency token. Survives double-clicks, refresh-resubmit,
                // and offline-queue replays — the DB unique index is the ultimate guarantor.
                if (empty($_SESSION['booking_form_uuid'])) {
                    $_SESSION['booking_form_uuid'] = bin2hex(random_bytes(16));
                }
                ?>
                <input type="hidden" name="client_uuid" value="<?php echo htmlspecialchars($_SESSION['booking_form_uuid']); ?>">
                <div id="extraRoomInputs"></div><!-- extra_room_types[] hidden inputs, filled by js/booking.js -->
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(pub_csrf_generate('booking'), ENT_QUOTES, 'UTF-8'); ?>">

                <!-- Step 1 When -->
                <section class="gb-step" data-step="1" id="gbStep1" tabindex="-1" aria-label="Step 1 of 5: When">
                <p class="gb-step__error" role="alert" hidden></p>
                <!-- Booking Details — date-first UX: pick dates before browsing rooms -->
                <div class="form-section form-section--step" id="bookingDetailsSection">
                    <h3 class="form-section-title"><i class="fas fa-calendar-alt"></i> When Are You Staying?</h3>
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="check_in_date" class="required">Check-in Date</label>
                            <div class="calendar-wrapper">
                                <input type="text" id="check_in_date" name="check_in_date" class="form-control" required
                                    placeholder="Select check-in date" readonly>
                            </div>
                            <small class="form-hint">
                                <i class="fas fa-info-circle"></i> Bookings can only be made up to <?php echo $max_advance_days; ?> days in advance
                            </small>
                        </div>
                        <div class="form-group">
                            <label for="check_out_date" class="required">Check-out Date</label>
                            <div class="calendar-wrapper">
                                <input type="text" id="check_out_date" name="check_out_date" class="form-control" required
                                    placeholder="Select check-out date" readonly>
                            </div>
                        </div>
                    </div>

                    <!-- Calendar Legend -->
                    <div class="calendar-legend">
                        <div class="legend-item">
                            <div class="legend-color available"></div>
                            <span>Available</span>
                        </div>
                        <div class="legend-item">
                            <div class="legend-color booked"></div>
                            <span>Fully Booked</span>
                        </div>
                        <div class="legend-item">
                            <div class="legend-color blocked"></div>
                            <span>Blocked</span>
                        </div>
                        <div class="legend-item">
                            <div class="legend-color selected"></div>
                            <span>Selected</span>
                        </div>
                    </div>
                </div>
                <div class="gb-step__nav">
                    <button type="button" class="editorial-btn-primary gb-btn-next" data-gb-next>Continue <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                </div>
                </section>

                <!-- Step 2 Who -->
                <section class="gb-step" data-step="2" id="gbStep2" tabindex="-1" aria-label="Step 2 of 5: Who">
                <p class="gb-step__error" role="alert" hidden></p>
                <!-- Who is staying? Guests come BEFORE rooms so every room card can say up front
                     whether it fits the party, how many rooms it takes, and what that costs. -->
                <div class="form-section form-section--step" id="partySection">
                    <h3 class="form-section-title"><i class="fas fa-users"></i> Who Is Staying?</h3>
                    <?php
                    // A room picked up front (booking.php?room_id=…) that is adults only: the children
                    // question stays, with a plain statement; children go into an added room that takes them.
                    $party_adults_only = $preselected_room && !(int)$preselected_room['children_allowed'];
                    ?>
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="number_of_guests" class="required">Number of Guests</label>
                            <select id="number_of_guests" name="number_of_guests" class="form-control" required aria-describedby="guestCapacityHint">
                                <?php
                                $party_selected_guests = (int)($hero_guests ?: 2);
                                if ($party_selected_guests < 1 || $party_selected_guests > 20) {
                                    $party_selected_guests = 2;
                                }
                                for ($g = 1; $g <= 20; $g++): ?>
                                    <option value="<?php echo $g; ?>"<?php echo $g === $party_selected_guests ? ' selected' : ''; ?>><?php echo $g; ?> Guest<?php echo $g === 1 ? '' : 's'; ?></option>
                                <?php endfor; ?>
                            </select>
                            <small id="guestCapacityHint" class="form-hint">Adults and children together. A party larger than one room holds is placed in several rooms of the same type automatically, with at least 1 adult in every room.</small>
                        </div>
                        <div class="form-group">
                            <label for="child_guests">Of whom children (under 12)</label>
                            <input
                                type="number"
                                id="child_guests"
                                name="child_guests"
                                class="form-control"
                                min="0"
                                max="19"
                                inputmode="numeric"
                                aria-describedby="childGuestHint"
                                value="<?php echo isset($_POST['child_guests']) ? (int)$_POST['child_guests'] : (int)($hero_children ?: 0); ?>">
                            <?php if ($party_adults_only): ?>
                            <small id="childGuestHint" class="form-hint" style="color:#dc3545;"><i class="fas fa-ban" style="color:#dc3545;"></i> <?php echo htmlspecialchars($preselected_room['name']); ?> is adults only. Children cannot stay in it. If children are coming, add a room that takes children for them below (with at least 1 adult).</small>
                            <?php else: ?>
                            <small id="childGuestHint" class="form-hint">Children must be accompanied by at least 1 adult. Some room types are adults only.</small>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="gb-step__nav">
                    <button type="button" class="gb-btn gb-btn--ghost" data-gb-back><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</button>
                    <button type="button" class="editorial-btn-primary gb-btn-next" data-gb-next>Continue <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                </div>
                </section>

                <!-- Step 3 Room -->
                <section class="gb-step" data-step="3" id="gbStep3" tabindex="-1" aria-label="Step 3 of 5: Room">
                <p class="gb-step__error" role="alert" hidden></p>
                <!-- Room Selection -->
                <?php if (!$preselected_room): ?>
                    <div class="form-section form-section--room form-section--step" id="roomSectionWrapper">
                        <h3 class="form-section-title"><i class="fas fa-bed"></i> Select Your Room</h3>
                        <!-- Room Category Filter Tabs -->
                        <div class="rooms-filter" id="roomsFilterTabs">
                            <?php foreach ($room_badges as $badge): ?>
                                <span class="chip <?php echo $badge === 'All' ? 'active' : ''; ?>"
                                    data-filter="<?php echo htmlspecialchars(strtolower(str_replace(' ', '-', $badge))); ?>"
                                    data-badge-filter="<?php echo htmlspecialchars($badge); ?>">
                                    <?php echo htmlspecialchars($badge); ?>
                                    <small class="chip-count">(<?php echo isset($badge_counts[$badge]) ? $badge_counts[$badge] : 0; ?>)</small>
                                </span>
                            <?php endforeach; ?>
                        </div>
                        <div class="room-selection">
                            <!-- Availability message container -->
                            <div id="roomAvailabilityMessage" class="availability-message" style="display: none;"></div>
                            <?php foreach ($available_rooms as $room): ?>
                                <?php
                                $room_badge_value = !empty($room['badge']) ? strtolower(str_replace(' ', '-', $room['badge'])) : 'all';
                                ?>
                                <label class="room-option" onclick="selectRoom(this)"
                                    data-room-id="<?php echo $room['id']; ?>"
                                    data-room-name="<?php echo htmlspecialchars($room['name']); ?>"
                                    data-room-price="<?php echo $room['price_per_night']; ?>"
                                    data-max-guests="<?php echo $room['max_guests']; ?>"
                                    data-rooms-available="<?php echo $room['rooms_available']; ?>"
                                    data-children-allowed="<?php echo (int)$room['children_allowed']; ?>"
                                    data-filter="all <?php echo htmlspecialchars($room_badge_value); ?>"
                                    data-badge="<?php echo htmlspecialchars($room['badge'] ?? ''); ?>">
                                    <input type="radio" name="room_id" value="<?php echo $room['id']; ?>" required>
                                    <div class="room-option__thumb<?php echo empty($room['image_url']) ? ' room-option__thumb--placeholder' : ''; ?>">
                                        <?php if (!empty($room['image_url'])): ?>
                                        <img src="<?php echo htmlspecialchars($room['image_url']); ?>" alt="<?php echo htmlspecialchars($room['name']); ?>" loading="lazy">
                                        <?php else: ?>
                                        <div class="room-thumb-placeholder"><i class="fas fa-bed"></i></div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="room-info">
                                        <h4><?php echo htmlspecialchars($room['name']); ?></h4>
                                        <p><?php echo htmlspecialchars($room['short_description']); ?></p>
                                        <p><i class="fas fa-users"></i> Max <?php echo $room['max_guests']; ?> guests <span class="room-availability-count" data-default-text="(<?php echo $room['rooms_available']; ?> room<?php echo $room['rooms_available'] == 1 ? '' : 's'; ?> available)">(<?php echo $room['rooms_available']; ?> room<?php echo $room['rooms_available'] == 1 ? '' : 's'; ?> available)</span></p>
                                        <?php if ((int)$room['children_allowed']): ?>
                                            <span class="room-child-badge room-child-badge--yes"><i class="fas fa-child" aria-hidden="true"></i> Children welcome</span>
                                        <?php else: ?>
                                            <span class="room-child-badge room-child-badge--no"><i class="fas fa-ban" aria-hidden="true"></i> Adults only</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="room-price">
                                        <div class="room-price-amount"><?php echo $currency_symbol; ?><?php echo number_format($room['price_per_night'], 0); ?></div>
                                        <div class="room-price-period">per night</div>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Pre-selected Room Info (shown if room is pre-selected) -->
                <?php if ($preselected_room): ?>
                    <div class="form-section" id="preselectedRoomSection">
                        <h3 class="form-section-title"><i class="fas fa-bed"></i> Selected Room</h3>
                        <div class="room-selection">
                            <div class="room-option selected"
                                data-room-id="<?php echo $preselected_room['id']; ?>"
                                data-room-name="<?php echo htmlspecialchars($preselected_room['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                data-room-price="<?php echo $preselected_room['price_per_night']; ?>"
                                data-max-guests="<?php echo $preselected_room['max_guests']; ?>"
                                data-children-allowed="<?php echo (int)$preselected_room['children_allowed']; ?>">
                                <input type="hidden" name="room_id" value="<?php echo $preselected_room['id']; ?>" id="preselectedRoomId">
                                <div class="room-option__thumb<?php echo empty($preselected_room['image_url']) ? ' room-option__thumb--placeholder' : ''; ?>">
                                    <?php if (!empty($preselected_room['image_url'])): ?>
                                    <img src="<?php echo htmlspecialchars($preselected_room['image_url']); ?>" alt="<?php echo htmlspecialchars($preselected_room['name']); ?>" loading="lazy">
                                    <?php else: ?>
                                    <div class="room-thumb-placeholder"><i class="fas fa-bed"></i></div>
                                    <?php endif; ?>
                                </div>
                                <div class="room-info">
                                    <h4><?php echo htmlspecialchars($preselected_room['name']); ?></h4>
                                    <p><?php echo htmlspecialchars($preselected_room['short_description']); ?></p>
                                    <p><i class="fas fa-users"></i> Max <?php echo $preselected_room['max_guests']; ?> guests <span class="room-availability-count" data-default-text="(<?php echo $preselected_room['rooms_available']; ?> room<?php echo $preselected_room['rooms_available'] == 1 ? '' : 's'; ?> available)">(<?php echo $preselected_room['rooms_available']; ?> room<?php echo $preselected_room['rooms_available'] == 1 ? '' : 's'; ?> available)</span></p>
                                    <?php if ((int)$preselected_room['children_allowed']): ?>
                                        <span class="room-child-badge room-child-badge--yes"><i class="fas fa-child" aria-hidden="true"></i> Children welcome</span>
                                    <?php else: ?>
                                        <span class="room-child-badge room-child-badge--no"><i class="fas fa-ban" aria-hidden="true"></i> Adults only</span>
                                    <?php endif; ?>
                                </div>
                                <div class="room-price">
                                    <div class="room-price-amount"><?php echo $currency_symbol; ?><?php echo number_format($preselected_room['price_per_night'], 0); ?></div>
                                    <div class="room-price-period">per night</div>
                                </div>
                            </div>
                        </div>
                        <p class="back-to-rooms-link">
                            <a href="rooms-gallery.php">
                                <i class="fas fa-arrow-left"></i> Choose a different room
                            </a>
                        </p>
                    </div>
                <?php endif; ?>

                <div class="form-section form-section--step" id="guestDetailsSection">
                    <h3 class="form-section-title"><i class="fas fa-users"></i> Your Rooms</h3>
                    <!-- Occupancy Type Guide (Informational Only) -->
                    <div class="form-group">
                        <label>Price per Night (by Guest Count)</label>
                        <div class="occupancy-type-group occupancy-guide" id="occupancyTypeGroup">
                            <div class="occupancy-type-label" id="singleOccupancyLabel">
                                <strong>Single</strong>
                                <span>1 Guest</span>
                                <span id="singlePriceDisplay" class="price-display">-</span>
                            </div>
                            <div class="occupancy-type-label selected" id="doubleOccupancyLabel">
                                <strong>Double</strong>
                                <span>2 Guests</span>
                                <span id="doublePriceDisplay" class="price-display">-</span>
                            </div>
                            <div class="occupancy-type-label" id="tripleOccupancyLabel">
                                <strong>Triple</strong>
                                <span id="tripleGuestsText">3+ Guests</span>
                                <span id="triplePriceDisplay" class="price-display">-</span>
                            </div>
                        </div>
                        <small class="form-hint" id="occupancyHint">
                            <i class="fas fa-info-circle"></i> The rate per night adjusts automatically based on how many guests are staying
                        </small>
                    </div>

                    <!-- Second Room Suggestion (hidden by default) -->
                    <!-- Your rooms: how many rooms of this type the party gets, who sleeps where,
                         rate per room - or exactly why it is not possible (filled by js/booking.js) -->
                    <div id="secondRoomSuggestion" role="status" aria-live="polite">
                        <div style="display: flex; align-items: start; gap: 12px;">
                            <i id="partyPlanIcon" class="fas fa-bed" style="color: var(--gold); font-size: 20px; margin-top: 2px;"></i>
                            <div style="flex:1;">
                                <h4 id="partyPlanTitle" style="margin: 0 0 8px 0; color: var(--navy); font-size: 16px;">Your rooms</h4>
                                <p id="partyPlanIntro" style="margin: 0 0 10px 0; color: #666; font-size: 14px;"></p>
                                <div id="secondRoomOptions" style="margin-top: 10px;"></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Rate Plan Badge (shown via JS when a discount/surcharge is active) -->
                <div class="form-section" id="ratePlanSection" style="display:none;">
                    <div id="ratePlanBadge" class="rate-plan-badge"></div>
                </div>

                <!-- Package Add-ons (populated via JS after availability check) -->
                <div class="form-section" id="packagesSection" style="display:none;">
                    <h3 class="form-section-title"><i class="fas fa-gift"></i> Add-On Packages</h3>
                    <p class="form-section-subtitle">
                        Enhance your stay with one of our curated packages.
                    </p>
                    <div id="packagesList"></div>
                </div>
                <div class="gb-step__nav">
                    <button type="button" class="gb-btn gb-btn--ghost" data-gb-back><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</button>
                    <button type="button" class="editorial-btn-primary gb-btn-next" data-gb-next>Continue <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                </div>
                </section>

                <!-- Step 4 Your details -->
                <section class="gb-step" data-step="4" id="gbStep4" tabindex="-1" aria-label="Step 4 of 5: Your details">
                <p class="gb-step__error" role="alert" hidden></p>
                <!-- Guest Information -->
                <div class="form-section form-section--step" id="guestInfoSection">
                    <h3 class="form-section-title"><i class="fas fa-user"></i> Guest Information</h3>
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="guest_name" class="required">Full Name</label>
                            <input type="text" id="guest_name" name="guest_name" class="form-control" required autocomplete="name" autocapitalize="words" placeholder="Your full name" value="<?php echo isset($_POST['guest_name']) ? htmlspecialchars($_POST['guest_name']) : ''; ?>">
                        </div>
                        <div class="form-group">
                            <label for="guest_email" class="required">Email Address</label>
                            <input type="email" id="guest_email" name="guest_email" class="form-control" required autocomplete="email" inputmode="email" autocapitalize="off" spellcheck="false" placeholder="your@email.com" value="<?php echo isset($_POST['guest_email']) ? htmlspecialchars($_POST['guest_email']) : ''; ?>">
                        </div>
                        <div class="form-group">
                            <label for="guest_phone" class="required">Phone Number</label>
                            <input type="tel" id="guest_phone" name="guest_phone" class="form-control" required autocomplete="tel" inputmode="tel" placeholder="+265 999 123 456" value="<?php echo isset($_POST['guest_phone']) ? htmlspecialchars($_POST['guest_phone']) : ''; ?>">
                        </div>
                        <div class="form-group">
                            <label for="guest_country">Country</label>
                            <input type="text" id="guest_country" name="guest_country" class="form-control" autocomplete="country-name" autocapitalize="words" value="<?php echo isset($_POST['guest_country']) ? htmlspecialchars($_POST['guest_country']) : ''; ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="guest_address">Address</label>
                        <textarea id="guest_address" name="guest_address" class="form-control" rows="2"><?php echo isset($_POST['guest_address']) ? htmlspecialchars($_POST['guest_address']) : ''; ?></textarea>
                    </div>
                    <div class="form-group">
                        <label for="special_requests">Special Requests (Optional)</label>
                        <textarea id="special_requests" name="special_requests" class="form-control" rows="3" placeholder="E.g., early check-in, airport pickup, dietary requirements..."><?php echo isset($_POST['special_requests']) ? htmlspecialchars($_POST['special_requests']) : ''; ?></textarea>
                    </div>
                </div>

                <!-- Booking Type Selection -->
                <?php $tentative_bookings_enabled = getSetting('tentative_bookings_enabled', '1') !== '0'; ?>
                <div class="form-section" id="bookingTypeSection">
                    <h3 class="form-section-title"><i class="fas fa-clipboard-list"></i> Booking Type</h3>
                    <div class="booking-type-selection">
                        <label class="booking-type-option" onclick="selectBookingType('standard')">
                            <input type="radio" name="booking_type" value="standard" checked>
                            <div class="booking-type-content">
                                <div class="booking-type-header">
                                    <i class="fas fa-check-circle"></i>
                                    <h4>Standard Booking</h4>
                                </div>
                                <p class="booking-type-description">
                                    Confirm your booking immediately. Our team will review and confirm your reservation within 24 hours.
                                    Payment details will be provided upon confirmation.
                                </p>
                                <div class="booking-type-badge recommended">
                                    <i class="fas fa-star"></i> Recommended
                                </div>
                            </div>
                        </label>

                        <?php if ($tentative_bookings_enabled): ?>
                            <label class="booking-type-option" onclick="selectBookingType('tentative')">
                                <input type="radio" name="booking_type" value="tentative">
                                <div class="booking-type-content">
                                    <div class="booking-type-header">
                                        <i class="fas fa-clock"></i>
                                        <h4>Tentative Booking</h4>
                                    </div>
                                    <p class="booking-type-description">
                                        <?php if (rh_bookings_never_expire()): ?>
                                        Place this room on hold without immediate confirmation: it is held until we confirm it with you.
                                        Perfect when you need time to finalize travel plans.
                                        <?php else: ?>
                                        Place this room on temporary hold for <?php echo htmlspecialchars(rh_hours_label(rh_tentative_duration_hours())); ?> without immediate confirmation.
                                        Perfect when you need time to finalize travel plans. You'll receive a reminder before expiration.
                                        <?php endif; ?>
                                    </p>
                                    <div class="booking-type-badge info">
                                        <i class="fas fa-info-circle"></i> No payment required yet
                                    </div>
                                </div>
                            </label>
                        <?php endif; ?>
                    </div>
                    <?php if ($tentative_bookings_enabled): ?>
                        <p style="margin-top: 15px; color: #666; font-size: 13px; text-align: center;">
                            <i class="fas fa-lightbulb" style="color: var(--gold);"></i>
                            <strong>Tentative bookings</strong> can be converted to standard bookings anytime before expiration.
                            After expiration, the room hold will be released automatically.
                        </p>
                    <?php endif; ?>
                </div>

                <div class="gb-step__nav">
                    <button type="button" class="gb-btn gb-btn--ghost" data-gb-back><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</button>
                    <button type="button" class="editorial-btn-primary gb-btn-next" data-gb-next>Review booking <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                </div>
                </section>

                <!-- Step 5 Review and book: every amount here is the server's price check (js/booking.js) -->
                <section class="gb-step" data-step="5" id="gbStep5" tabindex="-1" aria-label="Step 5 of 5: Review and book">
                <p class="gb-step__error" role="alert" hidden></p>
                <!-- ── Booking Bottom: summary + submit ──── -->
                <div class="booking-bottom-section">

                    <!-- Empty state (hidden once summary is populated) -->
                    <div class="booking-bottom-empty" id="bookingSidebarEmpty">
                        <div class="bottom-empty-inner">
                            <div class="sidebar-empty-icon"><i class="fas fa-clipboard-list"></i></div>
                            <div>
                                <h4>Almost there!</h4>
                                <p>Select your dates, a room, and enter your guest details to see your full booking summary here.</p>
                            </div>
                        </div>
                    </div>

                    <!-- Populated summary (shown by JS) -->
                    <div class="booking-summary" id="bookingSummary">

                        <!-- ── Top bar ── -->
                        <div class="bsum-topbar">
                            <div class="bsum-title">
                                <span class="bsum-title-icon"><i class="fas fa-receipt"></i></span>
                                <span>Booking Summary</span>
                            </div>
                            <div class="bsum-type-badge" id="summaryBookingTypeBadge">
                                <i class="fas fa-check-circle"></i>
                                <span id="summaryBookingType">Standard Booking</span>
                            </div>
                        </div>

                        <!-- ── Room hero ── -->
                        <div class="bsum-room-hero">
                            <div class="bsum-room-name" id="summaryRoom">—</div>
                            <ul class="bsum-room-list" id="summaryRoomList" style="display:none;"></ul>
                            <div class="bsum-room-meta">
                                <span class="bsum-rate-type" id="summaryOccupancyType"></span>
                                <span class="bsum-meta-dot">·</span>
                                <span class="bsum-rate-night"><strong id="summaryRatePerNight"></strong><span class="bsum-per-night"> / night</span></span>
                            </div>
                        </div>

                        <!-- ── Dates + nights ── -->
                        <div class="bsum-dates-row">
                            <div class="bsum-date-block">
                                <div class="bsum-date-label"><i class="fas fa-sign-in-alt"></i> Check-in</div>
                                <div class="bsum-date-val" id="summaryCheckIn">—</div>
                            </div>
                            <div class="bsum-nights-badge">
                                <span class="bsum-nights-num" id="summaryNights">—</span>
                                <span class="bsum-nights-lbl">night</span>
                            </div>
                            <div class="bsum-date-block bsum-date-block--out">
                                <div class="bsum-date-label"><i class="fas fa-sign-out-alt"></i> Check-out</div>
                                <div class="bsum-date-val" id="summaryCheckOut">—</div>
                            </div>
                        </div>

                        <!-- ── Guests ── -->
                        <div class="bsum-guests-row">
                            <i class="fas fa-users"></i>
                            <span id="summaryGuests">—</span>
                            <span id="summaryChildChargeRow" style="display:none;" class="bsum-child-charge"><i class="fas fa-child" aria-hidden="true"></i> <span id="summaryChildCharge"></span> child supplement</span>
                        </div>

                        <!-- ── Optional rows (packages / rate plan) ── -->
                        <div id="summaryRatePlanRow" style="display:none;" class="bsum-detail-row">
                            <span id="summaryRatePlanLabel">Special Rate</span>
                            <span id="summaryRatePlanValue" class="summary-discount"></span>
                        </div>
                        <div id="summaryPackageTotalRow" style="display:none;" class="bsum-detail-row bsum-detail-row--packages">
                            <div class="bsum-pkg-info">
                                <span class="bsum-pkg-label"><i class="fas fa-gift" aria-hidden="true"></i> Add-on Packages</span>
                                <ul class="bsum-pkg-list" id="summaryPackageNames"></ul>
                            </div>
                            <span id="summaryPackageTotal" class="bsum-pkg-total"></span>
                        </div>

                        <!-- ── Total ── -->
                        <div class="bsum-total-block">
                            <div class="bsum-total-info">
                                <div class="bsum-total-label">Total Amount</div>
                                <div class="bsum-total-note" id="summaryNote">
                                    <i class="fas fa-info-circle"></i> Payment on confirmation
                                </div>
                                <div id="summaryTourismLevyNote" style="display:none;" class="bsum-total-note bsum-total-note--levy">
                                    <i class="fas fa-percent"></i> <span id="tourismLevyText"></span>
                                </div>
                            </div>
                            <div class="bsum-total-amount" id="summaryTotal">—</div>
                        </div>

                        <?php
                        // Cancellation policy the guest agrees to (current settings; nothing shown when switched off). Individual
                        // vs group wording follows the number of rooms in the summary.
                        $bkCpSet = rh_cancel_policy_settings();
                        $bkCpInd = rh_current_policy_text('individual');
                        $bkCpGrp = $bkCpSet['group'] !== null ? rh_current_policy_text('group') : $bkCpInd;
                        if ($bkCpInd !== '' || $bkCpGrp !== ''):
                        ?>
                        <div class="bsum-detail-row" id="summaryCancelPolicy" style="display:block;"
                             data-cp-individual="<?php echo htmlspecialchars($bkCpInd, ENT_QUOTES); ?>"
                             data-cp-group="<?php echo htmlspecialchars($bkCpGrp, ENT_QUOTES); ?>"
                             data-cp-min="<?php echo (int)$bkCpSet['group_min_rooms']; ?>">
                            <div style="font-weight:600;"><i class="fas fa-file-contract" aria-hidden="true"></i> Cancellation policy</div>
                            <div id="summaryCancelPolicyText" style="white-space:pre-line;font-size:13px;line-height:1.5;margin-top:4px;"><?php echo htmlspecialchars($bkCpInd !== '' ? $bkCpInd : $bkCpGrp); ?></div>
                        </div>
                        <script>
                        (function () {
                            var box = document.getElementById('summaryCancelPolicy');
                            var summary = document.getElementById('bookingSummary');
                            if (!box || !summary || box.dataset.cpBound === '1') return;
                            box.dataset.cpBound = '1';
                            var min = parseInt(box.dataset.cpMin, 10) || 2;
                            function rooms() {
                                var txt = ((document.getElementById('summaryOccupancyType') || {}).textContent || '') + ' ' + ((document.getElementById('summaryRoom') || {}).textContent || '');
                                var m = txt.match(/(\d+)\s+rooms/);
                                return m ? parseInt(m[1], 10) : 1;
                            }
                            function apply() {
                                var t = rooms() >= min ? box.dataset.cpGroup : box.dataset.cpIndividual;
                                var el = document.getElementById('summaryCancelPolicyText');
                                if (el && t && el.textContent !== t) el.textContent = t;
                            }
                            var timer = null;
                            new MutationObserver(function () { clearTimeout(timer); timer = setTimeout(apply, 50); })
                                .observe(summary, { childList: true, subtree: true, characterData: true });
                            apply();
                        })();
                        </script>
                        <?php endif; ?>

                    </div><!-- /#bookingSummary -->

                    <!-- Submit + trust -->
                    <div class="booking-action-bar">
                        <p class="gb-quote-status" id="gbQuoteStatus" role="status" aria-live="polite"></p>
                        <button type="submit" class="btn-submit" form="bookingForm">
                            <i class="fas fa-check-circle"></i> Confirm Booking
                        </button>
                        <p class="booking-footer-info">
                            <i class="fas fa-info-circle"></i> <?php echo htmlspecialchars($payment_policy); ?>
                        </p>
                        <div class="booking-trust-row">
                            <div class="trust-badge"><i class="fas fa-lock"></i> SSL Secured</div>
                            <div class="trust-badge"><i class="fas fa-check-circle"></i> No Hidden Fees</div>
                            <div class="trust-badge"><i class="fas fa-headset"></i> 24/7 Support</div>
                            <div class="trust-badge"><i class="fas fa-phone-alt"></i> Call to Book</div>
                        </div>
                    </div>

                </div><!-- /.booking-bottom-section -->
                <div class="gb-step__nav gb-step__nav--review">
                    <button type="button" class="gb-btn gb-btn--ghost" data-gb-back><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</button>
                </div>
                </section>

                </form>
            </div><!-- /.booking-form-wrapper -->
        </div>
    </main>

    <script src="js/main.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <!-- Availability Modal -->
    <div id="availabilityModal" class="modal modal--sm">
        <div class="modal__wrapper">
            <button class="avail-modal__close" onclick="closeAvailabilityModal()" aria-label="Close">&times;</button>
            <div class="avail-modal__body">
                <div class="avail-modal__icon-wrap">
                    <i class="fas fa-calendar-times"></i>
                </div>
                <h3 class="avail-modal__title">Room Unavailable</h3>
                <p id="availabilityModalMessage" class="avail-modal__message">
                    The selected room is fully booked for your chosen dates.
                </p>
                <div class="avail-modal__suggestions">
                    <p class="avail-modal__suggestions-title"><i class="fas fa-lightbulb"></i> Suggested Options</p>
                    <ul>
                        <li>Try selecting different check-in or check-out dates</li>
                        <li>Choose another available room type from the list</li>
                        <li>Contact us directly if you need special assistance</li>
                    </ul>
                </div>
            </div>
            <div class="avail-modal__footer">
                <button type="button" class="btn btn--primary" onclick="closeAvailabilityModal()">
                    <i class="fas fa-calendar-alt"></i> Try Different Dates
                </button>
            </div>
        </div>
    </div>

    <script>
        // Site settings
        // Every PHP value placed in JS goes through json_encode with the HEX flags so
        // a quote, backslash or closing script tag in a setting or query string cannot break out.
        const emailReservations = <?php echo json_encode((string)$email_reservations, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const currencySymbol = <?php echo json_encode((string)$currency_symbol, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const childPriceMultiplier = <?php echo json_encode((float)getSetting('booking_child_price_multiplier', getSetting('child_guest_price_multiplier', 50)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        // Tourism levy settings
        const tourismLevyEnabled = <?php echo json_encode(in_array(getSetting('tourism_levy_enabled', '0'), ['1', 1, true, 'true', 'on'], true), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const tourismLevyPercent = <?php echo json_encode((float)getSetting('tourism_levy_percent', 0), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        // VAT settings (levy sits outside the VAT base; see rh_stay_totals in includes/pricing.php)
        const siteVatMode = <?php echo json_encode(vat_mode(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const siteVatRate = <?php echo json_encode(vat_mode() === 'off' ? 0.0 : (float)getSetting('vat_rate', 0), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        // Blocked dates from server (global + per room)
        const globalBlockedDates = <?php echo json_encode(array_values($global_blocked_dates), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const blockedDatesByRoom = <?php echo json_encode($blocked_dates_by_room, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const preselectedRoomId = <?php echo $preselected_room_id ? (int)$preselected_room_id : 'null'; ?>;
        const preselectedRoomPrice = <?php echo $preselected_room ? json_encode((float)$preselected_room['price_per_night']) : 'null'; ?>;
        const preselectedRoomName = <?php echo $preselected_room ? json_encode((string)$preselected_room['name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : 'null'; ?>;
        const preselectedRoomMaxGuests = <?php echo $preselected_room ? (int)$preselected_room['max_guests'] : 'null'; ?>;

        // Hero widget parameters
        const heroCheckIn = <?php echo $hero_check_in ? json_encode((string)$hero_check_in, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : 'null'; ?>;
        const heroCheckOut = <?php echo $hero_check_out ? json_encode((string)$hero_check_out, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : 'null'; ?>;
        const heroGuests = <?php echo $hero_guests ? (int)$hero_guests : 'null'; ?>;
        const heroChildren = <?php echo $hero_children ? (int)$hero_children : 'null'; ?>;
        const heroRoomType = <?php echo $hero_room_type ? json_encode((string)$hero_room_type, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : 'null'; ?>;

        // Restored after a rejected submission (null/empty on a fresh page load)
        const postedBooking = <?php echo json_encode([
            'room_id' => $posted_room_id ?: null,
            'booking_type' => $posted_booking_type ?: null,
            'package_ids' => $posted_package_ids,
            'extra_room_types' => $posted_extra_room_types,
            // The step of the refusal (1-5; 0 = the whole page) and its field: the page opens that step.
            'error_step' => ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($error_message)) ? (int)$gbStep : null,
            'error_field' => ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($error_message)) ? (string)$gbField : '',
            'error_message' => ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($error_message)) ? (string)$error_message : '',
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;

        // Rooms data for dynamic validation
        const roomsData = <?php echo json_encode($rooms_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        // Maximum advance booking window (days)
        const maxAdvanceDays = <?php echo (int)$max_advance_days; ?>;

        let checkInCalendar = null;
        let checkOutCalendar = null;
        let selectedRoomId = preselectedRoomId;
        let selectedRoomPrice = preselectedRoomPrice;
        let selectedRoomName = preselectedRoomName;
        let selectedRoomMaxGuests = preselectedRoomMaxGuests;

        // Dynamic pricing / packages state (populated after availability AJAX call)
        let currentDynamicPricing = null;
        let currentPackages = [];
        let selectedPackageIds = new Set();
        let currentAvailabilityResult = null;

        // Track booked dates per room (dates that are fully booked/unavailable)
        // Pre-loaded with booked dates from database (includes tentative bookings)
        const bookedDatesByRoom = <?php echo json_encode($booked_dates_by_room, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        // Track the date range that was checked for availability
        let lastCheckedDateRange = {
            checkIn: null,
            checkOut: null,
            roomId: null
        };
    </script>
    <script src="js/booking.js?v=<?php echo @filemtime(__DIR__ . '/js/booking.js'); ?>"></script>

    <?php include 'includes/footer.php'; ?>
</body>

</html>
