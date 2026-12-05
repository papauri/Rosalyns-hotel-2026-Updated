<?php
/**
 * Bookings API Endpoint
 * POST /api/bookings
 *
 * Creates a new booking
 * Requires permission: bookings.create
 *
 * Request body (JSON):
 * {
 *   "room_id": 1,
 *   "guest_name": "John Doe",
 *   "guest_email": "john@example.com",
 *   "guest_phone": "+265123456789",
 *   "guest_country": "Malawi",
 *   "guest_address": "123 Street",
 *   "number_of_guests": 2,
 *   "child_guests": 0,
 *   "occupancy_type": "double",
 *   "check_in_date": "2026-02-01",
 *   "check_out_date": "2026-02-03",
 *   "special_requests": "Early check-in please",
 *   "booking_type": "standard" // Optional: "standard" or "tentative" (default: "standard")
 * }
 *
 * SECURITY: This file must only be accessed through api/index.php
 * Direct access is blocked to prevent authentication bypass
 */

// Prevent direct access - must be accessed through api/index.php router
if (!defined('API_ACCESS_ALLOWED') || !isset($auth) || !isset($client)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'error' => 'Direct access to this endpoint is not allowed',
        'code' => 403,
        'message' => 'Please use the API router at /api/bookings'
    ]);
    exit;
}

// Check permission
if (!$auth->checkPermission($client, 'bookings.create')) {
    ApiResponse::error('Permission denied: bookings.create', 403);
}

require_once __DIR__ . '/../includes/booking-functions.php';
require_once __DIR__ . '/../includes/pricing.php';
require_once __DIR__ . '/../includes/guest-allocation.php';
require_once __DIR__ . '/../includes/whatsapp-functions.php';
require_once __DIR__ . '/../includes/idempotency.php';
require_once __DIR__ . '/../includes/booking-timeline.php';
if (!isBookingEnabled()) {
    ApiResponse::error('Booking system is currently disabled', 503);
}

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ApiResponse::error('Method not allowed. Use POST.', 405);
}

try {
    // Get request body
    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true);
    
    if (!$input) {
        ApiResponse::error('Invalid JSON request body', 400);
    }

    // Idempotency: API clients can pass `client_uuid` in the JSON body. If we've already
    // processed this exact uuid, return the cached booking instead of creating a duplicate.
    // Critical defense for offline-queue replays and API retries on flaky networks.
    $__incomingClientUuid = isset($input['client_uuid']) ? (string)$input['client_uuid'] : null;
    if ($__existingBooking = idem_find_existing_booking($pdo, $__incomingClientUuid)) {
        ApiResponse::success([
            'booking_id' => (int)$__existingBooking['id'],
            'booking_reference' => $__existingBooking['booking_reference'],
            'idempotent_replay' => true,
        ], 'Booking already exists for this client_uuid', 200);
    }
    
    // Validate required fields
    $requiredFields = [
        'room_id', 'guest_name', 'guest_email', 'guest_phone',
        'number_of_guests', 'check_in_date', 'check_out_date'
    ];
    
    // Validate booking type (optional, defaults to 'standard')
    $bookingType = isset($input['booking_type']) ? trim($input['booking_type']) : 'standard';
    if (!in_array($bookingType, ['standard', 'tentative'])) {
        ApiResponse::validationError(['booking_type' => 'Invalid booking type. Must be "standard" or "tentative"']);
    }
    
    $missingFields = [];
    foreach ($requiredFields as $field) {
        if (empty($input[$field])) {
            $missingFields[$field] = ucfirst(str_replace('_', ' ', $field)) . ' is required';
        }
    }
    
    if (!empty($missingFields)) {
        ApiResponse::validationError($missingFields);
    }
    
    // Sanitize and validate data
    $bookingData = [
        'room_id' => (int)$input['room_id'],
        'guest_name' => trim($input['guest_name']),
        'guest_email' => trim($input['guest_email']),
        'guest_phone' => trim($input['guest_phone']),
        'guest_country' => isset($input['guest_country']) ? trim($input['guest_country']) : '',
        'guest_address' => isset($input['guest_address']) ? trim($input['guest_address']) : '',
        'number_of_guests' => (int)$input['number_of_guests'],
        'child_guests' => isset($input['child_guests']) ? (int)$input['child_guests'] : 0,
        // Optional: the tier is derived from the guests in the room (same rule as the
        // website). If a client sends one it must match that derived tier.
        'occupancy_type' => isset($input['occupancy_type']) ? trim((string)$input['occupancy_type']) : '',
        'check_in_date' => $input['check_in_date'],
        'check_out_date' => $input['check_out_date'],
        'special_requests' => isset($input['special_requests']) ? trim($input['special_requests']) : ''
    ];

    if ($bookingData['occupancy_type'] !== '' && !in_array($bookingData['occupancy_type'], ['single', 'double', 'triple'], true)) {
        ApiResponse::validationError(['occupancy_type' => 'Invalid occupancy type. Must be single, double, or triple']);
    }

    if ($bookingData['child_guests'] < 0) {
        ApiResponse::validationError(['child_guests' => 'Children count cannot be negative']);
    }

    if ($bookingData['child_guests'] >= $bookingData['number_of_guests']) {
        ApiResponse::validationError(['child_guests' => 'At least 1 adult is required']);
    }

    $adultGuests = $bookingData['number_of_guests'] - $bookingData['child_guests'];
    if ($adultGuests < 1) {
        ApiResponse::validationError(['number_of_guests' => 'At least 1 adult is required']);
    }
    
    // Email validation
    if (!filter_var($bookingData['guest_email'], FILTER_VALIDATE_EMAIL)) {
        ApiResponse::validationError(['guest_email' => 'Invalid email address']);
    }
    
    // Date validation
    $checkInDate = new DateTime($bookingData['check_in_date']);
    $checkOutDate = new DateTime($bookingData['check_out_date']);
    $today = new DateTime('today');
    
    if ($checkInDate < $today) {
        ApiResponse::error('Check-in date cannot be in the past', 400);
    }
    
    if ($checkOutDate <= $checkInDate) {
        ApiResponse::error('Check-out date must be after check-in date', 400);
    }
    
    // Check advance booking restriction
    $maxAdvanceDays = (int)getSetting('max_advance_booking_days', 30);
    $maxAdvanceDate = new DateTime();
    $maxAdvanceDate->modify('+' . $maxAdvanceDays . ' days');
    
    if ($checkInDate > $maxAdvanceDate) {
        ApiResponse::error("Bookings can only be made up to {$maxAdvanceDays} days in advance. Please select an earlier check-in date.", 400);
    }
    
    // Check if room exists and is active
    $roomStmt = $pdo->prepare(" 
        SELECT r.id, r.name, r.price_per_night,
               COALESCE(price_single_occupancy, price_per_night) AS price_single_occupancy,
               COALESCE(price_double_occupancy, price_per_night) AS price_double_occupancy,
               COALESCE(price_triple_occupancy, price_per_night) AS price_triple_occupancy,
               COALESCE(child_price_multiplier, 50.00) AS child_price_multiplier,
               r.child_charge_mode, r.child_charge_amount, r.free_children, r.max_children,
               GREATEST(
                   r.max_guests,
                   COALESCE((SELECT MAX(ir.max_guests_override) FROM individual_rooms ir WHERE ir.room_type_id = r.id AND ir.is_active = 1), 0),
                   COALESCE((SELECT MAX(rc.max_guests_combined) FROM room_combinations rc WHERE rc.combined_room_type_id = r.id AND rc.is_active = 1), 0)
               ) AS max_guests,
               single_occupancy_enabled,
               double_occupancy_enabled,
               triple_occupancy_enabled,
               children_allowed
        FROM rooms r
        WHERE r.id = ? AND r.is_active = 1
    ");
    $roomStmt->execute([$bookingData['room_id']]);
    $room = $roomStmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$room) {
        ApiResponse::error('Room not found or not available', 404);
    }
    
    // One shared rule set (includes/guest-allocation.php), identical to booking.php and
    // check-availability.php: capacity, children policy, 1+ adult per room, occupancy tier.
    // This endpoint creates ONE room booking, so the party must fit a single room of the
    // type; a larger party must be submitted as one request per room (each with its own
    // guests), exactly the split the website makes automatically.
    $plan = ga_plan($room, $bookingData['number_of_guests'], $bookingData['child_guests']);
    $occupancyPolicy = $plan['policy'];
    if (empty($plan['valid'])) {
        ApiResponse::validationError(['number_of_guests' => $plan['message'] ?: 'This guest mix cannot be booked in the selected room type']);
    }
    if ((int)$plan['rooms_needed'] > 1) {
        ApiResponse::validationError(['number_of_guests' => "This room type holds {$room['max_guests']} guests per room, so {$bookingData['number_of_guests']} guests need {$plan['rooms_needed']} rooms (" . $plan['summary'] . "). Submit one booking per room with each room's own guests."]);
    }
    $derivedOccupancy = $plan['allocation'][0]['occupancy_type'];
    if ($bookingData['occupancy_type'] === '') {
        $bookingData['occupancy_type'] = $derivedOccupancy;
    } elseif ($bookingData['occupancy_type'] !== $derivedOccupancy) {
        ApiResponse::validationError(['occupancy_type' => "{$bookingData['number_of_guests']} guest(s) in one room are priced as '{$derivedOccupancy}', not '{$bookingData['occupancy_type']}'. Omit occupancy_type or send '{$derivedOccupancy}'."]);
    }

    // Check availability — preliminary (best-effort) check before pricing.
    // The authoritative check happens INSIDE the transaction below under a row lock
    // so concurrent submissions cannot both pass and overbook the same room.
    $availability = checkRoomAvailability($bookingData['room_id'], $bookingData['check_in_date'], $bookingData['check_out_date'], null, $bookingData['child_guests']);
    
    if (empty($availability['available'])) {
        ApiResponse::error($availability['error'] ?? 'This room is not available for the selected dates. Please choose different dates.', 409);
    }

    if (roomTypeHasActiveCombinations((int)$bookingData['room_id'])) {
        $availableCombinations = getAvailableRoomCombinations((int)$bookingData['room_id'], $bookingData['check_in_date'], $bookingData['check_out_date']);
        if (empty($availableCombinations)) {
            ApiResponse::error('Joined rooms are not available for the selected dates. Please choose different dates.', 409);
        }
        $pricingCombination = $availableCombinations[0];
        $combinedRate = $pricingCombination['price_override'] !== null && $pricingCombination['price_override'] !== ''
            ? (float)$pricingCombination['price_override']
            : (float)$room['price_per_night'];
        $room['price_per_night'] = $combinedRate;
        $room['price_single_occupancy'] = $combinedRate;
        $room['price_double_occupancy'] = $combinedRate;
        $room['price_triple_occupancy'] = $combinedRate;
        $room['max_guests'] = max((int)$room['max_guests'], (int)($pricingCombination['max_guests_combined'] ?? 0));
    }
    
    // Calculate nights and total
    $nights = $checkInDate->diff($checkOutDate)->days;
    if ($bookingData['occupancy_type'] === 'single') {
        $roomRate = (float)$room['price_single_occupancy'];
    } elseif ($bookingData['occupancy_type'] === 'triple') {
        $roomRate = (float)$room['price_triple_occupancy'];
    } else {
        $roomRate = (float)$room['price_double_occupancy'];
    }

    // One child-charge rule per room type (includes/pricing.php), shared with booking.php.
    $childRule = rh_child_rule($room);
    $childPriceMultiplier = $childRule['percent'];
    $childSnapshot = rh_child_rule_snapshot($childRule);
    $childLimitError = rh_child_limit_error($childRule, (int)$bookingData['child_guests'], !empty($occupancyPolicy['children_allowed']), (string)$room['name']);
    if ($childLimitError !== '') {
        ApiResponse::validationError(['child_guests' => $childLimitError]);
    }

    $baseAmount = $roomRate * $nights;
    $childSupplementTotal = rh_child_supplement($childRule, (int)$bookingData['child_guests'], (int)$nights, (float)$roomRate);
    
    // Stay totals via the shared helper (same as booking.php): levy is OUTSIDE the VAT
    // base, levy = net * levy%. total_amount = net + levy (ex-VAT), vat_amount = VAT,
    // total_with_vat = net + levy + VAT = what the guest owes.
    $stayTotals = rh_stay_totals((float)($baseAmount + $childSupplementTotal), 'price');
    $tourismLevyAmount  = round($stayTotals['levy'], 2);
    $tourismLevyPercent = $stayTotals['levy_rate'];
    $vatRateBooking     = $stayTotals['vat_rate'];
    $vatAmountBooking   = round($stayTotals['vat'], 2);
    $totalWithVat       = round($stayTotals['total_with_vat'], 2);
    $totalAmount        = round($stayTotals['net'] + $tourismLevyAmount, 2);
    
    // Generate unique booking reference
    $refPrefix = rh_booking_reference_prefix();
    do {
        $bookingReference = $refPrefix . date('Y') . str_pad(random_int(1, 999999), 6, '0', STR_PAD_LEFT);
        $refCheck = $pdo->prepare("SELECT COUNT(*) as count FROM bookings WHERE booking_reference = ?");
        $refCheck->execute([$bookingReference]);
        $refExists = $refCheck->fetch(PDO::FETCH_ASSOC)['count'] > 0;
    } while ($refExists);
    
    // Determine status and tentative expiration
    $bookingStatus = ($bookingType === 'tentative') ? 'tentative' : 'pending';
    $isTentative = ($bookingType === 'tentative') ? 1 : 0;
    $tentativeExpiresAt = null;
    
    if ($bookingType === 'tentative') {
        // Hold length from Hotel Settings > Booking expiry (default 48 hours); null while bookings never expire.
        $tentativeExpiresAt = rh_new_hold_expires_at();
    }
    
    // Start transaction. The room types to lock (this one plus joined-room types sharing its rooms) are read
    // BEFORE it: a plain read inside would open the snapshot ahead of the locks.
    $lockTypeIds = rh_related_room_type_ids($pdo, [(int)$bookingData['room_id']]);
    $pdo->beginTransaction();
    
    try {
        // Authoritative availability re-check INSIDE the transaction with a per-room
        // row lock. Concurrent transactions wait here, eliminating the check-then-insert
        // race that would otherwise allow overbooking.
        rh_lock_room_types($pdo, $lockTypeIds);
        $lockedAvailability = checkRoomAvailability($bookingData['room_id'], $bookingData['check_in_date'], $bookingData['check_out_date'], null, $bookingData['child_guests']);
        if (empty($lockedAvailability['available'])) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            ApiResponse::error($lockedAvailability['error'] ?? 'This room is no longer available for the selected dates. Please choose different dates.', 409);
        }
        $lockedInventoryError = ga_inventory_error($lockedAvailability, 1, (string)$room['name'], $bookingData['check_in_date'], $bookingData['check_out_date']);
        if ($lockedInventoryError !== '') {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            ApiResponse::error($lockedInventoryError, 409);
        }

        // Insert booking
        $insertStmt = $pdo->prepare("
            INSERT INTO bookings (
                booking_reference, room_id, guest_name, guest_email, guest_phone,
                guest_country, guest_address, number_of_guests, adult_guests, child_guests,
                child_price_multiplier, child_charge_mode, child_charge_amount, free_children,
                check_in_date, check_out_date, number_of_nights,
                total_amount, amount_due, vat_rate, vat_amount, total_with_vat,
                child_supplement_total, tourism_levy_amount, tourism_levy_percent,
                special_requests, status, is_tentative, tentative_expires_at, occupancy_type, client_uuid
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $__bookingClientUuid = idem_normalize_uuid($__incomingClientUuid ?? null);
        $insertStmt->execute([
            $bookingReference,
            $bookingData['room_id'],
            $bookingData['guest_name'],
            $bookingData['guest_email'],
            $bookingData['guest_phone'],
            $bookingData['guest_country'],
            $bookingData['guest_address'],
            $bookingData['number_of_guests'],
            $adultGuests,
            $bookingData['child_guests'],
            $childSnapshot['child_price_multiplier'],
            $childSnapshot['child_charge_mode'],
            $childSnapshot['child_charge_amount'],
            $childSnapshot['free_children'],
            $bookingData['check_in_date'],
            $bookingData['check_out_date'],
            $nights,
            $totalAmount,
            $totalWithVat, // amount_due = everything the guest owes (no payments yet)
            $vatRateBooking,
            $vatAmountBooking,
            $totalWithVat,
            $childSupplementTotal,
            $tourismLevyAmount,
            $tourismLevyPercent,
            $bookingData['special_requests'],
            $bookingStatus,
            $isTentative,
            $tentativeExpiresAt,
            $bookingData['occupancy_type'],
            $__bookingClientUuid
        ]);
        
        $bookingId = (int)$pdo->lastInsertId();
        $__assignedComboId = null; // History price snapshot: the joined rooms this booking actually holds

        if (roomTypeHasActiveCombinations((int)$bookingData['room_id'])) {
            $availableCombinations = getAvailableRoomCombinations((int)$bookingData['room_id'], $bookingData['check_in_date'], $bookingData['check_out_date'], $bookingId);
            if (empty($availableCombinations)) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                ApiResponse::error('Joined rooms are no longer available for the selected dates. Please choose different dates.', 409);
            }
            $assignment = assignRoomCombinationToBooking($bookingId, (int)$availableCombinations[0]['id']);
            if (empty($assignment['success'])) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                ApiResponse::error($assignment['message'] ?? 'Failed to reserve joined rooms for this booking.', 409);
            }
            $__assignedComboId = (int)$availableCombinations[0]['id'];
        }
        
        // Update room availability count for confirmed bookings
        // Note: 'pending' bookings don't decrement availability until confirmed
        // Individual rooms are assigned later during check-in or manually

        // Cancellation policy locked onto the booking (the API never links rooms: always individual; Off = nothing).
        rh_cancel_policy_stamp($pdo, [$bookingId]);

        // Commit transaction
        $pdo->commit();

        // Log booking creation to timeline and audit log
        $__timelineData = [
            'id'               => $bookingId,
            'booking_reference'=> $bookingReference,
            'room_id'          => $bookingData['room_id'],
            'guest_name'       => $bookingData['guest_name'],
            'guest_email'      => $bookingData['guest_email'],
            'check_in_date'    => $bookingData['check_in_date'],
            'check_out_date'   => $bookingData['check_out_date'],
            'number_of_nights' => $nights,
            'number_of_guests' => $bookingData['number_of_guests'],
            'total_amount'     => $totalAmount,
            'status'           => $bookingStatus,
            'is_tentative'     => $isTentative,
        ];
        // History: how the price was worked out, as saved (same keys as admin create-booking.php). This path applies
        // no rate plan, so the list rate is the booked rate. It always charges the room-type rate, even when a joined
        // pair is assigned, so the source is always room_type. Logging only: a failure here never stops the booking.
        $__priceSnap = null;
        try {
            $__priceSnap = [
                'source' => 'room_type',
                'rate' => round((float)$roomRate, 2), 'list_rate' => round((float)$roomRate, 2),
                'nights' => (int)$nights, 'occupancy' => (string)$bookingData['occupancy_type'],
                'room_type_id' => (int)$bookingData['room_id'], 'room_type' => (string)($room['name'] ?? ''),
                'rate_plan_id' => null, 'rate_plan_label' => null, 'rate_plan_discount' => null,
                'child_supplement' => round((float)$childSupplementTotal, 2),
                'vat_rate' => $vatRateBooking, 'vat_amount' => $vatAmountBooking, 'levy_rate' => $tourismLevyPercent, 'levy_amount' => $tourismLevyAmount,
                'total_with_vat' => $totalWithVat, 'joined_rooms_id' => $__assignedComboId,
            ];
        } catch (Throwable $__snapEx) {
            $__priceSnap = null;
        }
        logBookingCreated($__timelineData, 'api', null, $bookingData['guest_name'], $__priceSnap);
        logBookingCreatedAudit($bookingId, $bookingReference, 'api', $bookingData['guest_name'], $__priceSnap);

        // Prepare booking data for email
        $bookingForEmail = [
            'id' => $bookingId,
            'booking_reference' => $bookingReference,
            'room_id' => $bookingData['room_id'],
            'guest_name' => $bookingData['guest_name'],
            'guest_email' => $bookingData['guest_email'],
            'guest_phone' => $bookingData['guest_phone'],
            'check_in_date' => $bookingData['check_in_date'],
            'check_out_date' => $bookingData['check_out_date'],
            'number_of_nights' => $nights,
            'number_of_guests' => $bookingData['number_of_guests'],
            'adult_guests' => $adultGuests,
            'child_guests' => $bookingData['child_guests'],
            'child_price_multiplier' => $childPriceMultiplier,
            'child_charge_mode' => $childSnapshot['child_charge_mode'],
            'child_charge_amount' => $childSnapshot['child_charge_amount'],
            'free_children' => $childSnapshot['free_children'],
            'child_supplement_total' => $childSupplementTotal,
            'tourism_levy_amount' => $tourismLevyAmount,
            'tourism_levy_percent' => $tourismLevyPercent,
            'occupancy_type' => $bookingData['occupancy_type'],
            'total_amount' => $totalAmount,
            'vat_rate' => $vatRateBooking,
            'vat_amount' => $vatAmountBooking,
            'total_with_vat' => $totalWithVat,
            'special_requests' => $bookingData['special_requests'],
            'status' => $bookingStatus,
            'is_tentative' => $isTentative,
            'tentative_expires_at' => $tentativeExpiresAt
        ];
        
        // Send appropriate email based on booking type
        if ($bookingType === 'tentative') {
            // Send tentative booking confirmation email
            $emailResult = sendTentativeBookingConfirmedEmail($bookingForEmail);
        } else {
            // Send standard booking received email
            $emailResult = sendBookingReceivedEmail($bookingForEmail);
        }
        
        // Send notification to admin
        $adminResult = sendAdminNotificationEmail($bookingForEmail);
        
        // Send WhatsApp notifications (to both guest and hotel)
        $bookingForWhatsApp = $bookingForEmail;
        $bookingForWhatsApp['room_name'] = $room['name'];
        
        if ($bookingType === 'tentative') {
            $whatsappResult = sendTentativeWhatsAppNotifications($bookingForWhatsApp, $room);
        } else {
            $whatsappResult = sendBookingWhatsAppNotifications($bookingForWhatsApp, $room);
        }
        
        // Fetch the created booking
        $fetchStmt = $pdo->prepare("
            SELECT 
                b.*,
                r.name as room_name,
                r.price_per_night,
                r.max_guests
            FROM bookings b
            LEFT JOIN rooms r ON b.room_id = r.id
            WHERE b.id = ?
        ");
        $fetchStmt->execute([$bookingId]);
        $booking = $fetchStmt->fetch(PDO::FETCH_ASSOC);
        
        // Format response
        $response = [
            'booking' => [
                'id' => (int)$booking['id'],
                'booking_reference' => $booking['booking_reference'],
                'status' => $booking['status'],
                'is_tentative' => (bool)$booking['is_tentative'],
                'room' => [
                    'id' => (int)$booking['room_id'],
                    'name' => $booking['room_name'],
                    'price_per_night' => (float)$booking['price_per_night'],
                    'max_guests' => (int)$booking['max_guests'],
                    'assignment' => getBookingRoomLabel((int)$booking['id'])
                ],
                'guest' => [
                    'name' => $booking['guest_name'],
                    'email' => $booking['guest_email'],
                    'phone' => $booking['guest_phone'],
                    'country' => $booking['guest_country'],
                    'address' => $booking['guest_address']
                ],
                'dates' => [
                    'check_in' => $booking['check_in_date'],
                    'check_out' => $booking['check_out_date'],
                    'nights' => (int)$booking['number_of_nights']
                ],
                'details' => [
                    'number_of_guests' => (int)$booking['number_of_guests'],
                    'adult_guests' => (int)($booking['adult_guests'] ?? $adultGuests),
                    'child_guests' => (int)($booking['child_guests'] ?? $bookingData['child_guests']),
                    'occupancy_type' => $booking['occupancy_type'] ?? $bookingData['occupancy_type'],
                ],
                'pricing' => [
                    'base_amount' => (float)($booking['total_amount'] - ($booking['child_supplement_total'] ?? 0) - ($booking['tourism_levy_amount'] ?? 0)),
                    'child_supplement_total' => (float)($booking['child_supplement_total'] ?? $childSupplementTotal),
                    'child_price_multiplier' => (float)($booking['child_price_multiplier'] ?? $childPriceMultiplier),
                    'child_charge_mode' => (string)($booking['child_charge_mode'] ?? $childSnapshot['child_charge_mode']),
                    'child_charge_amount' => isset($booking['child_charge_amount']) ? (float)$booking['child_charge_amount'] : $childSnapshot['child_charge_amount'],
                    'free_children' => (int)($booking['free_children'] ?? $childSnapshot['free_children']),
                    'tourism_levy_amount' => (float)($booking['tourism_levy_amount'] ?? $tourismLevyAmount),
                    'tourism_levy_percent' => (float)($booking['tourism_levy_percent'] ?? $tourismLevyPercent),
                    'total_amount' => (float)$booking['total_amount'],
                    'vat_amount' => (float)($booking['vat_amount'] ?? 0),
                    'total_with_vat' => rh_booking_full_total($booking),
                    'total' => rh_booking_full_total($booking), // full amount: room + VAT + levy (total_amount stays ex-VAT)
                    'currency' => getSetting('currency_symbol'),
                    'currency_code' => getSetting('currency_code')
                ],
                'special_requests' => $booking['special_requests'],
                'created_at' => $booking['created_at']
            ],
            'notifications' => [
                'guest_email_sent' => $emailResult['success'],
                'admin_email_sent' => $adminResult['success'],
                'guest_email_message' => $emailResult['message'],
                'admin_email_message' => $adminResult['message'],
                'whatsapp_guest_sent' => $whatsappResult['guest']['success'] ?? false,
                'whatsapp_hotel_sent' => $whatsappResult['hotel']['success'] ?? false,
                'whatsapp_guest_message' => $whatsappResult['guest']['message'] ?? '',
                'whatsapp_hotel_message' => $whatsappResult['hotel']['message'] ?? ''
            ],
            'next_steps' => []
        ];
        
        // Add tentative booking specific information
        if ($bookingType === 'tentative' && $tentativeExpiresAt === null) {
            $response['next_steps'] = [
                'booking_status' => 'Your room has been placed on hold. It is held until we confirm it with you.',
                'email_notification' => $emailResult['success']
                    ? 'A tentative booking confirmation email has been sent to ' . $booking['guest_email']
                    : 'Email notification pending - System will send confirmation once email service is configured',
                'confirmation' => 'Your booking reference is ' . $bookingReference . '. Use this reference when confirming your booking.',
                'contact' => 'To confirm your booking, please contact us at ' . getSetting('email_reservations') . ' or call us.',
                'payment' => 'Payment will be required when you confirm your tentative booking.'
            ];
        } elseif ($bookingType === 'tentative' && $tentativeExpiresAt) {
            $response['booking']['tentative_expires_at'] = $tentativeExpiresAt;
            $response['next_steps'] = [
                'booking_status' => 'Your room has been placed on tentative hold. You will receive a confirmation email with expiration details.',
                'email_notification' => $emailResult['success']
                    ? 'A tentative booking confirmation email has been sent to ' . $booking['guest_email']
                    : 'Email notification pending - System will send confirmation once email service is configured',
                'expiration' => 'This tentative booking will expire on ' . date('F j, Y \a\t g:i A', strtotime($tentativeExpiresAt)) . '. Please confirm your booking before this time.',
                'reminder' => 'You will receive a reminder email ' . rh_hours_label(rh_tentative_reminder_hours()) . ' before expiration.',
                'confirmation' => 'Your booking reference is ' . $bookingReference . '. Use this reference when confirming your booking.',
                'contact' => 'To confirm your booking, please contact us at ' . getSetting('email_reservations') . ' or call us.',
                'payment' => 'Payment will be required when you confirm your tentative booking.'
            ];
        } else {
            $response['next_steps'] = [
                'booking_status' => 'Your booking has been created successfully and is now in the system.',
                'email_notification' => $emailResult['success']
                    ? 'A confirmation email has been sent to ' . $booking['guest_email']
                    : 'Email notification pending - System will send confirmation once email service is configured',
                'payment' => getSetting('payment_policy'),
                'confirmation' => 'Your booking reference is ' . $bookingReference . '. Keep this reference for check-in.',
                'contact' => 'If you have any questions, please contact us at ' . getSetting('email_reservations')
            ];
        }
        
        ApiResponse::success($response, 'Booking created successfully', 201);
        
    } catch (Exception $e) {
        // Rollback on error
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    
} catch (PDOException $e) {
    error_log("Booking API Database Error: " . $e->getMessage());
    if (rh_is_lock_conflict($e)) {
        ApiResponse::error(rh_lock_conflict_message(), 409);
    }
    ApiResponse::error('Database error occurred while creating booking', 500);
} catch (Exception $e) {
    error_log("Booking API Error: " . $e->getMessage());
    ApiResponse::error('Failed to create booking. Please try again or contact the hotel.', 500);
}
