<?php

/**
 * Assistant action cards (.claude/AI_ASSISTANT_PLAN.md Phase 4 "Actions with confirm" + §Map "Actions").
 *
 * The Assistant never changes business data. An action tool only PROPOSES: it works out a read-only preview on
 * the server (same helpers the screens use), stores one ai_actions row (status proposed, 15-minute expiry, fresh
 * client_uuid) and returns a card. A person taps Confirm; admin/api/ai-action.php re-checks the owner, expiry and
 * permissions, re-runs the preview (a changed price or availability gives a new card instead), marks the row
 * confirmed (single use, row lock) and hands back the replay: the browser then posts to the EXISTING screen
 * endpoint with the person's own session, security token and the X-Requested-With header, so every rule, lock,
 * permission, email and timeline entry is exactly the screen's. The browser reports the endpoint's answer back;
 * the outcome is checked against the database (executed / failed) and written to the activity log "via Assistant".
 *
 * Registry entry: key => {tool, label, description, schema, perm (all-of), page (replayed screen: its page
 * permission and module are checked too), gate (optional), preview, verify}.
 * There is no action for stock, recipes, till orders, payments, refunds, no-shows, invoices (other than sending the
 * existing one), credit notes, shift / end-of-day close, rates, prices or deals (hard limits; tested; owner 2026-10-29:
 * "do not touch money" - money is read and shown, never moved).
 * Guest names, emails and phones stay on the server: the model sees only privacy tokens.
 */

require_once __DIR__ . '/ai-core.php';
require_once __DIR__ . '/ai-vault.php';
require_once __DIR__ . '/ai-tools.php';

if (!defined('RH_AI_CARD_MINUTES')) {
    define('RH_AI_CARD_MINUTES', 15);       // a card can be confirmed for 15 minutes
}
if (!defined('RH_AI_CARDS_PER_TURN')) {
    define('RH_AI_CARDS_PER_TURN', 3);      // most cards one question may prepare
}

/** Action cards switch (kill switch layer 4): '0' hides every card; chat keeps working. */
function rh_ai_actions_enabled(): bool
{
    return rh_ai_setting('ai_actions_enabled', '1') !== '0';
}

function rh_ai_action_registry(): array
{
    $date = ['type' => 'string', 'description' => 'Date as YYYY-MM-DD', 'format' => 'date'];
    $bk = ['booking_id' => ['type' => 'integer', 'minimum' => 1], 'reference' => ['type' => 'string', 'maxLength' => 40, 'description' => 'Booking reference (a [BK_n] token is fine)']];
    return [
        'create_booking' => [
            'tool' => 'propose_create_booking', 'label' => 'New booking', 'page' => 'create-booking.php', 'perm' => ['create_booking'],
            'description' => 'Prepare a new room booking card (one room type, one or more rooms). Priced exactly like Create Booking. Guest name, email and phone may be tokens or left out: the person fills them in on the card. Set payment_requested when they want to take a payment, other_room_types when they want more than one room type: the card then hands over to the Create Booking screen.',
            // Property order = the order Create Booking takes them (dates, party, room type, guest, who sleeps there, contact,
            // requests): the guided steps (ai-guided.php) ask in this order. 'ask' = the optional fields the form asks for too
            // ('needed' = the form requires it before saving).
            'schema' => ['properties' => [
                'check_in' => $date, 'check_out' => $date,
                'adults' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 40], 'children' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 20],
                'rooms' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10], 'room_type' => ['type' => 'string', 'maxLength' => 80],
                'occupancy' => ['type' => 'string', 'enum' => ['single', 'double', 'triple']], 'status' => ['type' => 'string', 'enum' => ['confirmed', 'pending', 'tentative']],
                'guest_name' => ['type' => 'string', 'maxLength' => 120], 'room_guest' => ['type' => 'string', 'maxLength' => 150, 'description' => 'Who sleeps in the room(s), when not the guest who booked'],
                'guest_phone' => ['type' => 'string', 'maxLength' => 40], 'guest_email' => ['type' => 'string', 'maxLength' => 160],
                'guest_country' => ['type' => 'string', 'maxLength' => 60], 'special_requests' => ['type' => 'string', 'maxLength' => 500],
                'payment_requested' => ['type' => 'boolean'], 'other_room_types' => ['type' => 'string', 'maxLength' => 120],
            ], 'required' => ['room_type', 'check_in', 'check_out', 'adults']],
            'ask' => ['children' => 'optional', 'guest_name' => 'needed', 'room_guest' => 'optional', 'guest_phone' => 'needed', 'guest_email' => 'needed', 'special_requests' => 'optional'],
            'preview' => 'rh_ai_pv_create_booking', 'verify' => 'rh_ai_vf_create_booking',
        ],
        'edit_booking' => [
            'tool' => 'propose_edit_booking', 'label' => 'Change booking', 'page' => 'bookings.php', 'perm' => ['edit_booking', 'quick_modify_booking'],
            'description' => 'Prepare a quick change to a booking: guest name, email, phone, country, dates (before arrival), number of adults or special requests. Shows old and new values and the new total.',
            'schema' => ['properties' => $bk + ['guest_name' => ['type' => 'string', 'maxLength' => 120], 'guest_email' => ['type' => 'string', 'maxLength' => 160], 'guest_phone' => ['type' => 'string', 'maxLength' => 40],
                'guest_country' => ['type' => 'string', 'maxLength' => 60], 'check_in' => $date, 'check_out' => $date, 'adults' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 40],
                'special_requests' => ['type' => 'string', 'maxLength' => 500], 'note' => ['type' => 'string', 'maxLength' => 200]]],
            'preview' => 'rh_ai_pv_edit_booking', 'verify' => 'rh_ai_vf_edit_booking',
        ],
        'extend_stay' => [
            // Owner 2026-11-13: Extend stay is front-desk departure work, the screen's own rule (rhBookingActionPermission).
            'tool' => 'propose_extend_stay', 'label' => 'Extend stay', 'page' => 'bookings.php', 'perm' => ['checkout_guest'],
            'description' => 'Prepare a card to extend an in-house guest\'s stay to a later check-out date (booked nightly rate).',
            'schema' => ['properties' => $bk + ['new_checkout' => $date], 'required' => ['new_checkout']],
            'preview' => 'rh_ai_pv_extend_stay', 'verify' => 'rh_ai_vf_checkout_date',
        ],
        'change_checkout' => [
            'tool' => 'propose_change_checkout', 'label' => 'Correct check-out date', 'page' => 'bookings.php', 'perm' => ['edit_booking'], 'gate' => 'rh_ai_gate_admin_manager',
            'description' => 'Administrators and managers: prepare a correction of an in-house guest\'s check-out date (earlier or later) with a reason.',
            'schema' => ['properties' => $bk + ['new_checkout' => $date, 'reason' => ['type' => 'string', 'maxLength' => 200]], 'required' => ['new_checkout']],
            'ask' => ['reason' => 'needed'],
            'preview' => 'rh_ai_pv_change_checkout', 'verify' => 'rh_ai_vf_checkout_date',
        ],
        'room_type_change' => [
            'tool' => 'propose_room_type_change', 'label' => 'Change room type', 'page' => 'bookings.php', 'perm' => ['edit_booking'],
            'description' => 'Prepare a move of a booking to another room type (paid upgrade or downgrade, priced like the Bookings screen).',
            'schema' => ['properties' => $bk + ['new_room_type' => ['type' => 'string', 'maxLength' => 80], 'note' => ['type' => 'string', 'maxLength' => 200], 'email_guest' => ['type' => 'boolean']], 'required' => ['new_room_type']],
            'preview' => 'rh_ai_pv_room_type_change', 'verify' => 'rh_ai_vf_room_type',
        ],
        'cancel_booking' => [
            'tool' => 'propose_cancel_booking', 'label' => 'Cancel booking', 'page' => 'bookings.php', 'perm' => ['cancel_booking'],
            'description' => 'Prepare a cancellation card. It shows what the hotel\'s cancellation rule does with money paid; it never works out a refund (staff handle refunds).',
            'schema' => ['properties' => $bk + ['reason' => ['type' => 'string', 'maxLength' => 200]]],
            'ask' => ['reason' => 'needed'],
            'preview' => 'rh_ai_pv_cancel_booking', 'verify' => 'rh_ai_vf_status',
        ],
        'check_in' => [
            'tool' => 'propose_check_in', 'label' => 'Check in', 'page' => 'bookings.php', 'perm' => ['checkin_guest'],
            'description' => 'Prepare a check-in card, optionally assigning a room number first. A late arrival (the booked arrival date has passed) gets no check-in card: the card opens Late Check-In on Bookings.',
            'schema' => ['properties' => $bk + ['room' => ['type' => 'string', 'maxLength' => 20, 'description' => 'Room number to assign first (optional)']]],
            'preview' => 'rh_ai_pv_check_in', 'verify' => 'rh_ai_vf_status',
        ],
        'assign_room' => [
            'tool' => 'propose_assign_room', 'label' => 'Assign room', 'page' => 'bookings.php', 'perm' => [],
            'description' => 'Prepare a card assigning a room number to a booking (or suggest the best free, clean room of its type).',
            'schema' => ['properties' => $bk + ['room' => ['type' => 'string', 'maxLength' => 20]]],
            'preview' => 'rh_ai_pv_assign_room', 'verify' => 'rh_ai_vf_assign_room',
        ],
        'confirm_booking' => [
            'tool' => 'propose_confirm_booking', 'label' => 'Confirm booking', 'page' => 'bookings.php', 'perm' => ['edit_booking'],
            'description' => 'Prepare confirming a pending booking or a tentative hold - the same Confirm as on Bookings (the room is checked again; the guest gets the hotel\'s booking confirmed email).',
            'schema' => ['properties' => $bk],
            'preview' => 'rh_ai_pv_confirm_booking', 'verify' => 'rh_ai_vf_status',
        ],
        'booking_note' => [
            'tool' => 'propose_booking_note', 'label' => 'Booking note', 'page' => 'booking-details.php', 'perm' => [],
            'description' => 'Prepare adding a staff note to one booking (the Notes box on the booking screen; staff only, never sent to the guest). Write the note in note (tokens like [GUEST_1] are fine); the person can edit it on the card.',
            'schema' => ['properties' => $bk + ['note' => ['type' => 'string', 'maxLength' => 1000]], 'required' => ['note']],
            'preview' => 'rh_ai_pv_booking_note', 'verify' => 'rh_ai_vf_booking_note',
        ],
        'check_out' => [
            'tool' => 'propose_check_out', 'label' => 'Check out', 'page' => 'bookings.php', 'perm' => ['checkout_guest'],
            'description' => 'Prepare a check-out card. Only when nothing is owed and the guest leaves on the booked day; otherwise the card opens checkout on Bookings.',
            'schema' => ['properties' => $bk],
            'preview' => 'rh_ai_pv_check_out', 'verify' => 'rh_ai_vf_status',
        ],
        'housekeeping_job' => [
            'tool' => 'propose_housekeeping_job', 'label' => 'New housekeeping job', 'page' => 'housekeeping.php', 'perm' => ['housekeeping'],
            'description' => 'Prepare a new housekeeping job for one room.',
            'schema' => ['properties' => ['room' => ['type' => 'string', 'maxLength' => 20], 'job' => ['type' => 'string', 'enum' => ['checkout_cleanup', 'regular_cleaning', 'deep_clean', 'turn_down', 'maintenance']],
                'priority' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']], 'due_date' => $date, 'notes' => ['type' => 'string', 'maxLength' => 300]], 'required' => ['room']],
            'ask' => ['job' => 'optional'],
            'preview' => 'rh_ai_pv_housekeeping_job', 'verify' => 'rh_ai_vf_housekeeping_job',
        ],
        'maintenance_job' => [
            'tool' => 'propose_maintenance_job', 'label' => 'New maintenance job', 'page' => 'room-maintenance.php', 'perm' => ['room_maintenance'],
            'description' => 'Prepare a new maintenance job for one room. block_room takes the room off sale until the job ends.',
            'schema' => ['properties' => ['room' => ['type' => 'string', 'maxLength' => 20], 'title' => ['type' => 'string', 'maxLength' => 120], 'description' => ['type' => 'string', 'maxLength' => 500],
                'type' => ['type' => 'string', 'enum' => ['repair', 'replacement', 'inspection', 'upgrade', 'emergency']], 'priority' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'urgent']],
                'due_date' => $date, 'block_room' => ['type' => 'boolean']], 'required' => ['room', 'title']],
            'ask' => ['block_room' => 'optional'],
            'preview' => 'rh_ai_pv_maintenance_job', 'verify' => 'rh_ai_vf_maintenance_job',
        ],
        'housekeeping_progress' => [
            'tool' => 'propose_housekeeping_progress', 'label' => 'Housekeeping job', 'page' => 'housekeeping.php', 'perm' => ['housekeeping'],
            'description' => 'Prepare marking one room\'s open housekeeping job as started or done - the same Start / Complete as on Housekeeping (the room\'s cleaning state follows, as on the screen).',
            'schema' => ['properties' => ['room' => ['type' => 'string', 'maxLength' => 20], 'step' => ['type' => 'string', 'enum' => ['start', 'complete']], 'job_id' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['room', 'step']],
            'preview' => 'rh_ai_pv_housekeeping_progress', 'verify' => 'rh_ai_vf_job_progress',
        ],
        'maintenance_progress' => [
            'tool' => 'propose_maintenance_progress', 'label' => 'Maintenance job', 'page' => 'room-maintenance.php', 'perm' => ['room_maintenance'],
            'description' => 'Prepare marking one room\'s open maintenance job as started or done - the same Start / Complete as on Room Maintenance (the room stays in Maintenance until the job is verified there, as on the screen).',
            'schema' => ['properties' => ['room' => ['type' => 'string', 'maxLength' => 20], 'step' => ['type' => 'string', 'enum' => ['start', 'complete']], 'job_id' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['room', 'step']],
            'preview' => 'rh_ai_pv_maintenance_progress', 'verify' => 'rh_ai_vf_job_progress',
        ],
        'room_status' => [
            'tool' => 'propose_room_status', 'label' => 'Room status', 'page' => 'individual-rooms.php', 'perm' => ['individual_rooms'],
            'description' => 'Prepare a change of one room\'s status (available, cleaning, maintenance, out of order). Maintenance and out of order take it off sale.',
            'schema' => ['properties' => ['room' => ['type' => 'string', 'maxLength' => 20], 'status' => ['type' => 'string', 'enum' => ['available', 'cleaning', 'maintenance', 'out_of_order']], 'reason' => ['type' => 'string', 'maxLength' => 200]], 'required' => ['room', 'status']],
            'preview' => 'rh_ai_pv_room_status', 'verify' => 'rh_ai_vf_room_status',
        ],
        'send_email' => [
            'tool' => 'propose_send_email', 'label' => 'Send guest email', 'page' => 'bookings.php', 'perm' => [],
            'description' => 'Prepare sending one of the booking emails again (received, confirmed, tentative, converted, cancelled, reminder, invoice).',
            'schema' => ['properties' => $bk + ['email_type' => ['type' => 'string', 'enum' => ['booking_received', 'booking_confirmed', 'tentative_confirmed', 'tentative_converted', 'booking_cancelled', 'booking_reminder', 'invoice']]], 'required' => ['email_type']],
            'preview' => 'rh_ai_pv_send_email', 'verify' => 'rh_ai_vf_send_email',
        ],
        'send_invoice' => [
            'tool' => 'propose_send_invoice', 'label' => 'Send invoice', 'page' => 'bookings.php', 'perm' => [],
            'description' => 'Prepare emailing the booking\'s invoice to the guest.',
            'schema' => ['properties' => $bk],
            'preview' => 'rh_ai_pv_send_invoice', 'verify' => 'rh_ai_vf_send_invoice',
        ],
        'whatsapp' => [
            'tool' => 'propose_whatsapp', 'label' => 'WhatsApp the guest', 'page' => 'booking-details.php', 'perm' => ['bookings'],
            'description' => 'WhatsApp messages are sent from the booking screen: this gives a card that opens it.',
            'schema' => ['properties' => $bk],
            'preview' => 'rh_ai_pv_whatsapp', 'verify' => 'rh_ai_vf_json',
        ],
        // Phase 4c: draft replies. The card holds the draft (the person edits it); Confirm posts it through the screen.
        'reply_review' => [
            'tool' => 'propose_reply_review', 'label' => 'Reply to review', 'page' => 'reviews.php', 'perm' => ['reviews'],
            'description' => 'Prepare a reply to a guest review (review_id from reply_queue). Write the draft in reply (warm, specific, short; tokens like [GUEST_1] are fine) or leave it out for a plain template. The person edits it on the card; Confirm posts it on the Reviews screen and can email it to the guest.',
            'schema' => ['properties' => ['review_id' => ['type' => 'integer', 'minimum' => 1], 'reply' => ['type' => 'string', 'maxLength' => 2000], 'email_guest' => ['type' => 'boolean']], 'required' => ['review_id']],
            'preview' => 'rh_ai_pv_reply_review', 'verify' => 'rh_ai_vf_reply_review',
        ],
        'reply_enquiry' => [
            'tool' => 'propose_reply_enquiry', 'label' => 'Reply to enquiry', 'page' => 'contact-inquiries.php', 'perm' => ['contact'],
            'description' => 'Prepare an email reply to a website enquiry (inquiry_id from reply_queue). Write the draft in reply or leave it out for a plain template. The person edits it on the card; Confirm sends it from the Enquiries screen.',
            'schema' => ['properties' => ['inquiry_id' => ['type' => 'integer', 'minimum' => 1], 'subject' => ['type' => 'string', 'maxLength' => 200], 'reply' => ['type' => 'string', 'maxLength' => 3000]], 'required' => ['inquiry_id']],
            'preview' => 'rh_ai_pv_reply_enquiry', 'verify' => 'rh_ai_vf_reply_enquiry',
        ],
        // Owner 2026-10-29 ("do it all"): the remaining screen-only desk tasks, each the screen's own button.
        'block_dates' => [
            'tool' => 'propose_block_dates', 'label' => 'Block dates', 'page' => 'blocked-dates.php', 'perm' => [], 'gate' => 'rh_ai_gate_block_rooms',
            'description' => 'Prepare closing dates for sale, the same as Block dates on the Blocked Dates screen: the whole hotel (all room types), one room type, or one room (a joined room blocks both its rooms). from and to are the first and last date closed (leave to out for one date).',
            'schema' => ['properties' => ['what' => ['type' => 'string', 'maxLength' => 80, 'description' => '"all rooms", a room type name, or "room 12"'], 'from' => $date, 'to' => $date,
                'type' => ['type' => 'string', 'enum' => ['manual', 'maintenance', 'event', 'full']], 'reason' => ['type' => 'string', 'maxLength' => 200]], 'required' => ['what', 'from']],
            'ask' => ['reason' => 'optional'],
            'preview' => 'rh_ai_pv_block_dates', 'verify' => 'rh_ai_vf_block_dates',
        ],
        'unblock_dates' => [
            'tool' => 'propose_unblock_dates', 'label' => 'Unblock dates', 'page' => 'blocked-dates.php', 'perm' => [], 'gate' => 'rh_ai_gate_block_rooms',
            'description' => 'Prepare opening blocked dates again, the same as Unblock on the Blocked Dates screen: the whole hotel, one room type or one room, from a date to a date (leave to out for one date).',
            'schema' => ['properties' => ['what' => ['type' => 'string', 'maxLength' => 80, 'description' => '"all rooms", a room type name, or "room 12"'], 'from' => $date, 'to' => $date], 'required' => ['what', 'from']],
            'preview' => 'rh_ai_pv_unblock_dates', 'verify' => 'rh_ai_vf_unblock_dates',
        ],
        'extend_hold' => [
            'tool' => 'propose_extend_hold', 'label' => 'Extend hold', 'page' => 'tentative-bookings.php', 'perm' => ['edit_booking'],
            'description' => 'Prepare giving a tentative hold more time before it runs out, the same as Extend hold on Tentative Bookings (12, 24, 48 or 72 hours).',
            'schema' => ['properties' => $bk + ['hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 168]]],
            'ask' => ['hours' => 'optional'],
            'preview' => 'rh_ai_pv_extend_hold', 'verify' => 'rh_ai_vf_extend_hold',
        ],
        'send_quotation' => [
            'tool' => 'propose_send_quotation', 'label' => 'Send quotation', 'page' => 'tentative-bookings.php', 'perm' => ['create_booking'],
            'description' => 'Prepare emailing the guest a quotation (PDF) for a booking that is not paid and not yet arrived, the same as Send quotation on Tentative Bookings.',
            'schema' => ['properties' => $bk + ['valid_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90], 'notes' => ['type' => 'string', 'maxLength' => 500]]],
            'ask' => ['valid_days' => 'optional', 'notes' => 'optional'],
            'preview' => 'rh_ai_pv_send_quotation', 'verify' => 'rh_ai_vf_send_quotation',
        ],
        'housekeeping_verify' => [
            'tool' => 'propose_housekeeping_verify', 'label' => 'Verify housekeeping job', 'page' => 'housekeeping.php', 'perm' => ['housekeeping'],
            'description' => 'Prepare signing off (verifying) one room\'s finished housekeeping job - the same Verify as on Housekeeping.',
            'schema' => ['properties' => ['room' => ['type' => 'string', 'maxLength' => 20], 'job_id' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['room']],
            'preview' => 'rh_ai_pv_housekeeping_verify', 'verify' => 'rh_ai_vf_job_verify',
        ],
        'maintenance_verify' => [
            'tool' => 'propose_maintenance_verify', 'label' => 'Verify maintenance job', 'page' => 'room-maintenance.php', 'perm' => ['room_maintenance'],
            'description' => 'Prepare signing off (verifying) one room\'s finished maintenance job - the same Verify as on Room Maintenance (the room status then follows, as on the screen).',
            'schema' => ['properties' => ['room' => ['type' => 'string', 'maxLength' => 20], 'job_id' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['room']],
            'preview' => 'rh_ai_pv_maintenance_verify', 'verify' => 'rh_ai_vf_job_verify',
        ],
        'gym_checkin' => [
            'tool' => 'propose_gym_checkin', 'label' => 'Gym check-in', 'page' => 'gym-checkin.php', 'perm' => [],
            'description' => 'Prepare checking a gym member in, the same as a manual entry on Gym Check-in (membership and daily-visit rules included). member = name or member number.',
            'schema' => ['properties' => ['member' => ['type' => 'string', 'maxLength' => 80]], 'required' => ['member']],
            'preview' => 'rh_ai_pv_gym_checkin', 'verify' => 'rh_ai_vf_gym_checkin',
        ],
    ];
}

/** Actions a briefing point may prepare with one tap (no model call). */
function rh_ai_tap_actions(): array
{
    return ['check_out', 'check_in', 'assign_room'];
}

function rh_ai_gate_admin_manager(array $user): bool
{
    return in_array((string)($user['role'] ?? ''), ['admin', 'manager'], true);
}

/** Blocking and unblocking dates takes rooms off sale: the Blocked Dates screen's own Block Rooms rule. */
function rh_ai_gate_block_rooms(array $user): bool
{
    return function_exists('rhCanBlockRooms') && rhCanBlockRooms((int)($user['id'] ?? 0));
}

/** Every module a page needs is switched on (a page may need more than one, as admin-init checks). */
function rh_ai_page_modules_on(string $page): bool
{
    $mod = function_exists('getModuleForPage') ? getModuleForPage($page) : null;
    foreach ($mod === null ? [] : (array)$mod as $m) {
        if (!rh_ai_module_on((string)$m)) {
            return false;
        }
    }
    return true;
}

/** May this person prepare / confirm this action right now? '' = yes, otherwise the plain reason. */
function rh_ai_action_problem(array $user, string $key): string
{
    $def = rh_ai_action_registry()[$key] ?? null;
    $uid = (int)($user['id'] ?? 0);
    if ($def === null) {
        return 'There is no such action.';
    }
    if ($uid <= 0 || !function_exists('hasPermission') || !rh_ai_has_perm($uid, 'ai_assistant_use') || !rh_ai_has_perm($uid, 'ai_assistant_actions')) {
        return 'Your account cannot confirm Assistant actions.';
    }
    if (!rh_ai_actions_enabled()) {
        return 'Assistant action cards are switched off.';
    }
    $page = (string)$def['page'];
    $need = $def['perm'];
    $pagePerm = function_exists('getPermissionForPage') ? getPermissionForPage($page) : null;
    if ($pagePerm !== null) {
        $need[] = $pagePerm;
    }
    foreach (array_unique($need) as $p) {
        if (!rh_ai_has_perm($uid, $p)) {
            return "That's outside what your account can do.";
        }
    }
    if (function_exists('rh_module_key_enabled') && !rh_ai_page_modules_on($page)) {
        return 'That part of the system is switched off.';
    }
    if (!empty($def['gate']) && !call_user_func($def['gate'], $user)) {
        return "That's outside what your account can do.";
    }
    return '';
}

function rh_ai_action_allowed(array $user, string $key): bool
{
    return rh_ai_action_problem($user, $key) === '';
}

/** Action tool specs for the model (only those this person may use), sorted by name. */
function rh_ai_action_specs(array $user): array
{
    $specs = [];
    foreach (rh_ai_action_registry() as $key => $def) {
        if (rh_ai_action_allowed($user, $key)) {
            $specs[$def['tool']] = ['name' => $def['tool'], 'description' => $def['description'], 'schema' => $def['schema']];
        }
    }
    ksort($specs);
    return array_values($specs);
}

/** Action key for a tool name ('' when it is not an action tool). */
function rh_ai_action_key_for_tool(string $tool): string
{
    foreach (rh_ai_action_registry() as $key => $def) {
        if ($def['tool'] === $tool) {
            return $key;
        }
    }
    return '';
}

// ── Small helpers (read only) ────────────────────────────────────────────────

function rh_ai_uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function rh_ai_fmt_money(float $v): string
{
    $c = rh_ai_currency();
    return ($c !== '' ? $c . ' ' : '') . number_format($v, 2);
}

function rh_ai_fmt_date(string $d): string
{
    $t = strtotime($d);
    return $t ? date('D j M Y', $t) : $d;
}

/** "j***@gmail.com" - the recipient shown on a card. */
function rh_ai_mask_email(string $e): string
{
    $e = trim($e);
    if ($e === '' || strpos($e, '@') === false) {
        return $e === '' ? 'no email on the booking' : $e;
    }
    [$l, $d] = explode('@', $e, 2);
    return mb_substr($l, 0, 1) . '***@' . $d;
}

function rh_ai_mask_phone(string $p): string
{
    $digits = preg_replace('/\D+/', '', $p);
    return $digits === '' ? 'no phone on the booking' : 'number ending ' . substr($digits, -3);
}

/** One booking by id or reference (live rows only). */
function rh_ai_act_booking(PDO $db, array $a): array
{
    if (empty($a['booking_id']) && empty($a['reference'])) {
        return ['error' => 'Say which booking (its reference or id).'];
    }
    $st = $db->prepare("SELECT b.*, r.name AS room_name, ir.room_number FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id
                        LEFT JOIN individual_rooms ir ON ir.id = b.individual_room_id
                        WHERE b.deleted_at IS NULL AND " . (!empty($a['booking_id']) ? 'b.id = ?' : 'b.booking_reference = ?') . " LIMIT 1");
    $st->execute([!empty($a['booking_id']) ? (int)$a['booking_id'] : (string)$a['reference']]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    return $b ?: ['error' => 'No booking found for that reference.'];
}

/** One active physical room by its number (or id). */
function rh_ai_act_room(PDO $db, string $q): ?array
{
    $q = trim(preg_replace('/^room\s+/i', '', $q));
    if ($q === '') {
        return null;
    }
    $st = $db->prepare("SELECT ir.*, r.name AS type_name FROM individual_rooms ir LEFT JOIN rooms r ON r.id = ir.room_type_id WHERE ir.is_active = 1 AND ir.room_number = ? LIMIT 1");
    $st->execute([$q]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r && ctype_digit($q)) {
        $st = $db->prepare("SELECT ir.*, r.name AS type_name FROM individual_rooms ir LEFT JOIN rooms r ON r.id = ir.room_type_id WHERE ir.is_active = 1 AND ir.id = ? LIMIT 1");
        $st->execute([(int)$q]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    }
    return $r ?: null;
}

/** Common booking facts for the model (tokenised later) and the card's first rows. */
function rh_ai_bk_rows(array $b): array
{
    return [
        ['label' => 'Booking', 'new' => (string)$b['booking_reference']],
        ['label' => 'Guest', 'new' => (string)$b['guest_name']],
        ['label' => 'Stay', 'new' => rh_ai_fmt_date((string)$b['check_in_date']) . ' to ' . rh_ai_fmt_date((string)$b['check_out_date'])],
        ['label' => 'Room', 'new' => trim((string)($b['room_name'] ?? '') . (!empty($b['room_number']) ? ', room ' . $b['room_number'] : ', no room assigned yet'))],
    ];
}

/**
 * Card row for a change of nights: the booked rate × nights before and after ("K356,000 × 3 nights = K1,068,000" ->
 * "K356,000 × 4 nights = K1,424,000"), the same lines as the Bookings screen (owner 2026-11-09). $rp:
 * rh_reprice_at_booked_rate($b, $nights). Local text only; null when either line is unknown.
 */
function rh_ai_booked_rate_row(array $b, array $rp, int $nights): ?array
{
    if (!function_exists('rh_booked_rate_change_for_booking') || !function_exists('rh_booked_stay_split')) {
        return null;
    }
    try {
        $old = rh_booked_rate_line($b);
        $new = rh_booked_rate_change_for_booking($b, $rp, $nights, ['currency' => (string)$old['currency']]); // same currency as the screen
    } catch (Throwable $e) {
        return null;
    }
    if (empty($old['ok']) || empty($new['ok'])) {
        return null;
    }
    return ['label' => 'Booked rate × nights', 'old' => (string)$old['text'], 'new' => (string)$new['text']];
}

/**
 * A staff change of dates priced exactly as the save prices it (admin/bookings.php modify_booking, extend_stay and
 * admin_update_checkout_date, RP-3 2026-11-10): a single length-of-stay, weekend or seasonal discount the new stay no
 * longer qualifies for is added back (rh_rate_plan_dropped), then rh_reprice_at_booked_rate. Not for early / late
 * check-out (those keep the booked rate). Returns [rh_reprice_at_booked_rate result, rh_rate_plan_dropped result].
 */
function rh_ai_stay_reprice(PDO $db, array $b, string $newIn, string $newOut, int $nights): array
{
    if (!function_exists('rh_rate_plan_dropped')) {
        require_once dirname(__DIR__) . '/pricing.php';
    }
    $drop = rh_rate_plan_dropped($db, $b, $newIn, $newOut, $nights, (int)($b['room_id'] ?? 0));
    return [rh_reprice_at_booked_rate($b, $nights, (float)$drop['per_night']), $drop];
}

/**
 * Card row, note and fact when the date change removes the booking's discount (the Bookings screen's own wording,
 * bookings_stay_rate_preview plan_note). Plain text: the panel sets textContent. row null / note '' / facts [] when the
 * discount stays.
 * @return array{row:?array,note:string,facts:array}
 */
function rh_ai_drop_card(array $drop): array
{
    if (empty($drop['removed'])) {
        return ['row' => null, 'note' => '', 'facts' => []];
    }
    $name = (string)$drop['plan_name'];
    return [
        'row'   => ['label' => 'Rate plan discount', 'old' => $name, 'new' => 'Removed'],
        'note'  => 'The ' . $name . ' discount will be removed: ' . (string)$drop['reason'] . '. ' . rh_ai_fmt_money((float)$drop['per_night']) . ' a night is added back to the rate.',
        'facts' => ['discount_removed' => $name, 'discount_removed_reason' => (string)$drop['reason'], 'discount_added_back_per_night' => round((float)$drop['per_night'], 2)],
    ];
}

function rh_ai_bk_facts(array $b): array
{
    return ['booking_id' => (int)$b['id'], 'reference' => (string)$b['booking_reference'], 'guest_name' => (string)$b['guest_name'], 'status' => (string)$b['status'],
        'check_in' => (string)$b['check_in_date'], 'check_out' => (string)$b['check_out_date'], 'room_type' => (string)($b['room_name'] ?? ''), 'room_number' => $b['room_number'] ?? null];
}

/** A card skeleton. */
function rh_ai_card_base(string $title, string $help, array $rows, string $confirm, array $opt = []): array
{
    return array_merge(['title' => $title, 'help' => $help, 'rows' => $rows, 'warn' => [], 'notes' => [], 'confirm' => $confirm,
        'danger' => false, 'handoff' => null, 'fields' => [], 'choices' => []], $opt);
}

/**
 * One replay step: POST to an existing admin screen. $fields = [[name, value], ...]. $json: the screen's own button
 * sends a JSON body (api/tentative-actions.php, api/send-quotation.php): the panel sends the same fields as JSON with
 * the security token, exactly as that button does.
 */
function rh_ai_step(string $url, array $fields, string $guard = '', bool $json = false): array
{
    $s = ['url' => $url, 'fields' => array_map(static fn($f) => [(string)$f[0], (string)$f[1]], $fields)];
    if ($guard !== '') {
        $s['guard'] = $guard;
    }
    if ($json) {
        $s['json'] = true;
    }
    return $s;
}

// ── Previews (read only, server-computed) ────────────────────────────────────
// Each returns ['error'] or ['card', 'steps', 'fp' (what must not change before Confirm), 'facts' (for the model)].

function rh_ai_pv_create_booking(PDO $db, array $user, array $a): array
{
    $q = rh_ai_t_quote_stay($db, $user, ['room_type' => $a['room_type'], 'check_in' => $a['check_in'], 'check_out' => $a['check_out'],
        'adults' => $a['adults'], 'children' => $a['children'] ?? 0, 'rooms' => $a['rooms'] ?? 1] + (!empty($a['occupancy']) ? ['occupancy' => $a['occupancy']] : []));
    if (!empty($q['error'])) {
        return ['error' => (string)$q['error']];
    }
    if (empty($q['available'])) {
        return ['error' => 'Not available: ' . implode(' ', (array)$q['notes'])];
    }
    if ($a['check_in'] < date('Y-m-d')) {
        return ['error' => 'The check-in date is in the past.'];
    }
    $status = (string)($a['status'] ?? 'confirmed');
    if ($status === 'tentative' && getSetting('tentative_bookings_enabled', '1') === '0') {
        return ['error' => 'Tentative holds are switched off in this hotel.'];
    }
    $adults = (int)$a['adults'];
    $children = (int)($a['children'] ?? 0);
    $rows = [
        ['label' => 'Room type', 'new' => $q['room_type'] . ((int)$q['rooms'] > 1 ? ' x ' . (int)$q['rooms'] . ' rooms' : '')],
        ['label' => 'Stay', 'new' => rh_ai_fmt_date($q['check_in']) . ' to ' . rh_ai_fmt_date($q['check_out']) . ' (' . (int)$q['nights'] . ' night' . ((int)$q['nights'] === 1 ? '' : 's') . ')'],
        ['label' => 'Guests', 'new' => $adults . ' adult' . ($adults === 1 ? '' : 's') . ($children > 0 ? ', ' . $children . ' child' . ($children === 1 ? '' : 'ren') : '') . ', ' . $q['occupancy'] . ' occupancy'],
        ['label' => 'Price per night', 'new' => rh_ai_fmt_money((float)$q['price_per_night']) . ($q['rate_plan'] ? ' (' . $q['rate_plan'] . ')' : '')],
    ];
    $planLines = rh_ai_rate_plan_lines($q, 'rh_ai_fmt_money');
    if ($planLines) {
        $rows[] = ['label' => 'Rate plan', 'new' => implode('; ', $planLines)];
    }
    if ((float)$q['child_charge'] > BALANCE_TOLERANCE) {
        $rows[] = ['label' => 'Child charge', 'new' => rh_ai_fmt_money((float)$q['child_charge'])];
    }
    if ((float)$q['vat'] > BALANCE_TOLERANCE) {
        $rows[] = ['label' => 'VAT (in the total)', 'new' => rh_ai_fmt_money((float)$q['vat'])];
    }
    if ((float)$q['levy'] > BALANCE_TOLERANCE) {
        $rows[] = ['label' => 'Tourism levy (in the total)', 'new' => rh_ai_fmt_money((float)$q['levy'])];
    }
    $rows[] = ['label' => 'Total', 'new' => rh_ai_fmt_money((float)$q['total']), 'tone' => 'money'];
    $facts = ['room_type' => $q['room_type'], 'check_in' => $q['check_in'], 'check_out' => $q['check_out'], 'nights' => $q['nights'], 'rooms' => $q['rooms'],
        'adults' => $adults, 'children' => $children, 'total' => $q['total'], 'currency' => $q['currency'], 'status' => $status];
    $prefill = ['guest_name' => (string)($a['guest_name'] ?? ''), 'guest_email' => (string)($a['guest_email'] ?? ''), 'guest_phone' => (string)($a['guest_phone'] ?? ''),
        'guest_country' => (string)($a['guest_country'] ?? ''), 'check_in_date' => $q['check_in'], 'check_out_date' => $q['check_out'],
        'number_of_guests' => (string)($adults + $children), 'child_guests' => (string)$children, 'special_requests' => (string)($a['special_requests'] ?? '')];
    if (!empty($a['payment_requested']) || trim((string)($a['other_room_types'] ?? '')) !== '') {
        $why = !empty($a['payment_requested']) ? 'Taking a payment is done on the Create Booking screen.' : 'A booking with more than one room type is finished on the Create Booking screen.';
        return ['card' => rh_ai_card_base('New booking: finish on Create Booking', $why . ' The guest, dates and party below are filled in for you; pick the rooms there.', $rows, '',
            ['handoff' => ['label' => 'Open in Create Booking', 'url' => 'create-booking.php', 'prefill' => array_filter($prefill, static fn($v) => $v !== '')]]),
            'steps' => [], 'fp' => [round((float)$q['total'], 2)], 'facts' => $facts + ['handoff' => 'create booking screen']];
    }
    $rows[] = ['label' => 'Status', 'new' => ['confirmed' => 'Confirmed', 'pending' => 'Pending', 'tentative' => 'Tentative (hold)'][$status] ?? $status];
    $name = trim((string)($a['guest_name'] ?? ''));
    $email = trim((string)($a['guest_email'] ?? ''));
    $phone = trim((string)($a['guest_phone'] ?? ''));
    $missing = [];
    if ($name === '') {
        $missing[] = 'name';
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $missing[] = 'email';
    }
    if ($phone === '') {
        $missing[] = 'phone';
    }
    $roomGuest = trim((string)($a['room_guest'] ?? ''));
    if ($roomGuest !== '') {
        $rows[] = ['label' => 'Sleeping in the room', 'new' => $roomGuest];
    }
    $card = rh_ai_card_base('New booking', 'Priced the same way as Create Booking. Room numbers are assigned automatically. Check the guest details, then confirm.', $rows, 'Create booking', [
        'fields' => [
            ['name' => 'guest_name', 'label' => 'Guest name', 'type' => 'text', 'value' => $name, 'required' => true],
            ['name' => 'guest_email', 'label' => 'Guest email', 'type' => 'email', 'value' => $email, 'required' => true],
            ['name' => 'guest_phone', 'label' => 'Guest phone', 'type' => 'tel', 'value' => $phone, 'required' => true],
            ['name' => 'special_requests', 'label' => 'Special requests (optional)', 'type' => 'text', 'value' => (string)($a['special_requests'] ?? ''), 'required' => false],
        ],
        'choices' => [['name' => 'email_guest', 'label' => 'Email the guest', 'value' => (string)($a['email_guest'] ?? '1') === '0' ? '0' : '1', 'options' => [['1', 'Yes, send the booking email'], ['0', 'No email']]]],
    ]);
    if ($missing) {
        $card['notes'][] = 'Fill in the guest ' . implode(', ', $missing) . ' before confirming.';
    }
    foreach ((array)$q['notes'] as $n) {
        $card['notes'][] = (string)$n;
    }
    $steps = [];
    if (!$missing) {
        $f = [['create_booking', '1'], ['response', 'json'], ['client_uuid', '{uuid}'], ['guest_name', $name], ['guest_email', $email], ['guest_phone', $phone],
            ['guest_country', (string)($a['guest_country'] ?? '')], ['check_in_date', $q['check_in']], ['check_out_date', $q['check_out']],
            ['number_of_guests', (string)($adults + $children)], ['child_guests', (string)$children], ['booking_status', $status], ['auto_assign_room', '1'],
            ['room_line_room_id[]', (string)$q['room_type_id']], ['room_line_qty[]', (string)(int)$q['rooms']], ['room_line_occupancy[]', (string)$q['occupancy']],
            ['special_requests', (string)($a['special_requests'] ?? '')]];
        if ($roomGuest !== '') {
            $f[] = ['room_line_guest_name[]', $roomGuest]; // Create Booking's "who sleeps in this room" on the room line
        }
        if (($a['email_guest'] ?? '1') !== '0') {
            $f[] = ['send_email', '1'];
        }
        $steps[] = rh_ai_step('create-booking.php', $f);
    }
    return ['card' => $card, 'steps' => $steps, 'fp' => [round((float)$q['total'], 2), true], 'facts' => $facts + ['guest_name' => $name, 'contact_missing' => $missing],
        'total' => round((float)$q['total'], 2), 'incomplete' => (bool)$missing];
}

function rh_ai_pv_edit_booking(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    if (!in_array((string)$b['status'], ['pending', 'tentative', 'confirmed', 'checked-in'], true)) {
        return ['error' => 'This booking is ' . $b['status'] . ': guest details are corrected on the full edit page.'];
    }
    $map = ['guest_name' => 'guest_name', 'guest_email' => 'guest_email', 'guest_phone' => 'guest_phone', 'guest_country' => 'guest_country',
        'check_in' => 'check_in_date', 'check_out' => 'check_out_date', 'special_requests' => 'special_requests'];
    $labels = ['guest_name' => 'Guest name', 'guest_email' => 'Email', 'guest_phone' => 'Phone', 'guest_country' => 'Country', 'check_in_date' => 'Check-in', 'check_out_date' => 'Check-out', 'special_requests' => 'Special requests'];
    $changes = [];
    foreach ($map as $arg => $col) {
        if (isset($a[$arg]) && trim((string)$a[$arg]) !== trim((string)$b[$col])) {
            $changes[$col] = trim((string)$a[$arg]);
        }
    }
    if (isset($a['adults']) && (int)$a['adults'] !== (int)$b['adult_guests']) {
        $changes['adult_guests'] = (int)$a['adults'];
        $changes['number_of_guests'] = (int)$a['adults'] + (int)$b['child_guests'];
    }
    if (!$changes) {
        return ['error' => 'Nothing to change: those details already match the booking.'];
    }
    if (isset($changes['guest_email']) && !filter_var($changes['guest_email'], FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'That email address does not look right.'];
    }
    $ci = $changes['check_in_date'] ?? (string)$b['check_in_date'];
    $co = $changes['check_out_date'] ?? (string)$b['check_out_date'];
    $datesChanged = isset($changes['check_in_date']) || isset($changes['check_out_date']);
    if ($datesChanged) {
        if ((string)$b['status'] === 'checked-in') {
            return ['error' => 'The guest is in-house: use Extend stay (or a check-out date correction) to change their dates.'];
        }
        if ($co <= $ci) {
            return ['error' => 'Check-out must be after check-in.'];
        }
        if (isset($changes['check_in_date']) && $ci < date('Y-m-d')) {
            return ['error' => 'The check-in date cannot be moved into the past.'];
        }
    }
    $rows = [['label' => 'Booking', 'new' => (string)$b['booking_reference']]];
    foreach ($changes as $col => $v) {
        if ($col === 'number_of_guests') {
            continue;
        }
        $old = $col === 'adult_guests' ? (string)(int)$b['adult_guests'] : (string)$b[$col];
        $rows[] = ['label' => $col === 'adult_guests' ? 'Adults' : $labels[$col], 'old' => in_array($col, ['check_in_date', 'check_out_date'], true) ? rh_ai_fmt_date($old) : $old,
            'new' => in_array($col, ['check_in_date', 'check_out_date'], true) ? rh_ai_fmt_date((string)$v) : (string)$v];
    }
    $fp = [];
    $total = null;
    $dropBits = rh_ai_drop_card([]);
    if ($datesChanged) {
        $av = checkRoomAvailability((int)$b['room_id'], $ci, $co, (int)$b['id'], (int)$b['child_guests']);
        if (empty($av['available'])) {
            return ['error' => 'Not available for the new dates: ' . (string)($av['error'] ?? 'no room of this type is free.')];
        }
        $nights = max(1, (int)round((strtotime($co) - strtotime($ci)) / 86400));
        [$rp, $drop] = rh_ai_stay_reprice($db, $b, $ci, $co, $nights); // the same figure modify_booking writes
        $dropBits = rh_ai_drop_card($drop);
        $total = round((float)$rp['new_gross'], 2);
        $rows[] = ['label' => 'Nights', 'old' => (string)(int)$b['number_of_nights'], 'new' => (string)$nights];
        $rows[] = ['label' => 'Total', 'old' => rh_ai_fmt_money((float)$rp['old_gross']), 'new' => rh_ai_fmt_money($total), 'tone' => 'money'];
        $rateRow = rh_ai_booked_rate_row($b, $rp, $nights);
        if ($rateRow) {
            $rows[] = $rateRow;
        }
        if ($dropBits['row']) {
            $rows[] = $dropBits['row'];
        }
        if ($nights < (int)$b['number_of_nights'] && ($h = rh_ai_unused_fee_handoff($db, $b, $ci, $co, date('Y-m-d'), $total, $rows, 'Edit booking')) !== null) {
            return $h; // modify_booking quotes a shortening on today's notice
        }
        $fp = [$total, true];
    }
    // Quick Modify's stale-edit check (admin/bookings.php modify_booking refuses a post without a valid _row_hash): the
    // hash of the modal's own columns from a PLAIN read of the row, as the modal takes it when it opens. rh_ai_confirm
    // runs this preview again, so the hash is the row as it is at Confirm (fp still guards price / availability).
    require_once dirname(__DIR__) . '/stale-edit.php';
    require_once dirname(__DIR__) . '/booking-stale-edit.php';
    $hCols = rh_booking_quick_modify_stale_cols();
    $hSt = $db->prepare('SELECT `' . implode('`, `', $hCols) . '` FROM bookings WHERE id = ?');
    $hSt->execute([(int)$b['id']]);
    $hRow = $hSt->fetch(PDO::FETCH_ASSOC);
    if (!$hRow) {
        return ['error' => 'No booking found for that reference.'];
    }
    $rowHash = rh_stale_hash($hRow, $hCols);
    // In fp too (review 2026-12-01): a booking changed by someone else after this card was made gives a new card to check
    // at Confirm, never a silent overwrite of their change (Confirm compares fp before anything is replayed).
    $fp['row_hash'] = $rowHash;
    $fields = [['action', 'modify_booking'], ['id', (string)(int)$b['id']], ['_row_hash', $rowHash]];
    foreach ($changes as $col => $v) {
        $fields[] = [$col, (string)$v];
    }
    $fields[] = ['note', trim('Changed via the Assistant. ' . (string)($a['note'] ?? ''))];
    $card = rh_ai_card_base('Change booking', 'Old value on the left, new on the right. Dates are repriced at the guest\'s booked nightly rate, the same as the Bookings screen.', $rows, 'Save changes');
    if ($dropBits['note'] !== '') {
        $card['notes'][] = $dropBits['note'];
    }
    $card['notes'][] = 'The guest gets the usual "booking changed" email when dates, guests or contact details change.';
    return ['card' => $card, 'steps' => [rh_ai_step('bookings.php', $fields)], 'fp' => $fp, 'facts' => rh_ai_bk_facts($b) + ['changes' => array_keys($changes), 'new_total' => $total] + $dropBits['facts']];
}

/** Shared by extend stay and the check-out date correction. */
function rh_ai_pv_new_checkout(PDO $db, array $user, array $a, bool $correction): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    if ((string)$b['status'] !== 'checked-in') {
        return ['error' => 'Only an in-house (checked-in) guest\'s check-out date can be changed here; this booking is ' . $b['status'] . '.'];
    }
    $new = (string)$a['new_checkout'];
    $old = (string)$b['check_out_date'];
    if ($new <= (string)$b['check_in_date']) {
        return ['error' => 'The new check-out date must be after check-in.'];
    }
    if (!$correction) {
        if ($new <= $old) {
            return ['error' => 'To extend, the new check-out date must be after ' . $old . '.'];
        }
        if ($new < date('Y-m-d')) {
            return ['error' => 'The new check-out date cannot be in the past.'];
        }
    } elseif ($new === $old) {
        return ['error' => 'That is already the check-out date.'];
    }
    if ($new > $old) {
        $av = checkRoomAvailability((int)$b['room_id'], $old, $new, (int)$b['id'], (int)$b['child_guests']);
        if (empty($av['available'])) {
            return ['error' => 'The room type is not free for the extra nights: ' . (string)($av['error'] ?? 'fully booked.')];
        }
    }
    $nights = max(1, (int)(new DateTime((string)$b['check_in_date']))->diff(new DateTime($new))->days);
    [$rp, $drop] = rh_ai_stay_reprice($db, $b, (string)$b['check_in_date'], $new, $nights); // the same figure extend_stay / admin_update_checkout_date write
    $dropBits = rh_ai_drop_card($drop);
    $total = round((float)$rp['new_gross'], 2);
    $rows = rh_ai_bk_rows($b);
    $rows[] = ['label' => 'Check-out', 'old' => rh_ai_fmt_date($old), 'new' => rh_ai_fmt_date($new)];
    $rows[] = ['label' => 'Nights', 'old' => (string)(int)$b['number_of_nights'], 'new' => (string)$nights];
    $rows[] = ['label' => 'Total', 'old' => rh_ai_fmt_money((float)$rp['old_gross']), 'new' => rh_ai_fmt_money($total), 'tone' => 'money'];
    $rateRow = rh_ai_booked_rate_row($b, $rp, $nights);
    if ($rateRow) {
        $rows[] = $rateRow;
    }
    if ($dropBits['row']) {
        $rows[] = $dropBits['row'];
    }
    if ($correction && $new < $old && rh_ai_shorter_stay_leaves_credit($b, $total)) {
        // The screen's own rule (admin_update_checkout_date, L1 2026-11-13): a shorter stay that would leave paid money on
        // the booking is refused there, so no card is offered here. Taking off nights with money going back stays with staff.
        $card = rh_ai_card_base('Take off nights on Bookings', 'A shorter stay here would leave money paid that the guest no longer owes, so the date is not corrected from the chat.', $rows, '',
            ['handoff' => ['label' => 'Open the booking on Bookings', 'url' => 'bookings.php?search=' . rawurlencode((string)$b['booking_reference'])]]);
        $card['warn'][] = 'Use "Add / take off nights" on Bookings (refund or credit note, amount retyped), or Check out & settle if the guest is leaving today.';
        return ['card' => $card, 'steps' => [], 'fp' => [false], 'facts' => rh_ai_bk_facts($b) + ['new_checkout' => $new, 'handoff' => 'take off nights on the bookings screen']];
    }
    if ($correction && $new < $old && ($h = rh_ai_unused_fee_handoff($db, $b, (string)$b['check_in_date'], $new, min(date('Y-m-d'), $new), $total, $rows, 'the check-out date correction')) !== null) {
        return $h; // the notice date admin_update_checkout_date uses: a future check-out is a notice given today
    }
    if ($correction) {
        $reason = trim((string)($a['reason'] ?? ''));
        $card = rh_ai_card_base('Correct check-out date', 'Administrators and managers: fixes a wrong check-out date. The stay is repriced at the booked nightly rate.', $rows, 'Correct the date',
            ['fields' => [['name' => 'reason', 'label' => 'Reason', 'type' => 'text', 'value' => $reason, 'required' => true]]]);
        $steps = [rh_ai_step('bookings.php', [['action', 'admin_update_checkout_date'], ['booking_id', (string)(int)$b['id']], ['new_checkout', $new], ['reason', $reason !== '' ? $reason . ' (via the Assistant)' : 'Via the Assistant']])];
        if ($reason === '') {
            $card['notes'][] = 'Type the reason before confirming.';
            $steps = [];
        }
    } else {
        $card = rh_ai_card_base('Extend stay', 'Adds nights at the guest\'s booked nightly rate, the same as Extend stay on Bookings.', $rows, 'Extend stay');
        $steps = [rh_ai_step('bookings.php', [['action', 'extend_stay'], ['booking_id', (string)(int)$b['id']], ['new_checkout', $new]])];
    }
    if ($dropBits['note'] !== '') {
        array_unshift($card['notes'], $dropBits['note']);
    }
    return ['card' => $card, 'steps' => $steps, 'fp' => [$total], 'facts' => rh_ai_bk_facts($b) + ['new_checkout' => $new, 'new_total' => $total] + $dropBits['facts'], 'incomplete' => !$steps];
}

/**
 * Kept for unused nights (D-R1a, sync 2026-11-20): when a shorter stay keeps money under the booking's cancellation
 * policy, the Bookings save needs that amount reviewed (and may change it with a reason), which a chat card does not
 * show, so the save would refuse. Such a cut is handed to the screen instead of offered as a card. The quote is the
 * screen's own (rh_unused_nights_quote, same notice date and new total). null = no amount is kept: the card goes ahead.
 */
function rh_ai_unused_fee_handoff(PDO $db, array $b, string $newIn, string $newOut, string $notice, float $newGross, array $rows, string $screen): ?array
{
    if (!function_exists('rh_unused_nights_quote')) {
        $lib = dirname(__DIR__) . '/cancellation-policy.php';
        if (is_file($lib)) {
            require_once $lib;
        }
    }
    if (!function_exists('rh_unused_nights_quote')) {
        return null;
    }
    try {
        $q = rh_unused_nights_quote($db, $b, substr($newIn, 0, 10), substr($newOut, 0, 10), $notice, ['new_gross' => $newGross, 'cur' => rh_ai_currency()]);
    } catch (Throwable $e) {
        error_log('Assistant unused nights quote: ' . $e->getMessage());
        return null; // the save's own check still stands
    }
    if ((empty($q['applies']) && empty($q['overridable'])) || (float)($q['amount'] ?? 0) <= BALANCE_TOLERANCE) {
        return null; // the save's refusal: a kept amount above tolerance that was never shown (bookings_unused_nights_checked)
    }
    $card = rh_ai_card_base('Take off nights on Bookings', 'This booking\'s cancellation policy keeps an amount for the nights not used. That amount is reviewed on the Bookings screen, so this change is not made from the chat.', $rows, '',
        ['handoff' => ['label' => 'Open the booking on Bookings', 'url' => 'bookings.php?search=' . rawurlencode((string)$b['booking_reference'])]]);
    $card['warn'][] = 'Use ' . $screen . ' on Bookings: it shows the amount kept for unused nights, and a manager can change it with a reason.';
    return ['card' => $card, 'steps' => [], 'fp' => [false], 'facts' => rh_ai_bk_facts($b) + ['handoff' => 'amount kept for unused nights is reviewed on the bookings screen', 'unused_nights' => (int)$q['unused']]];
}

function rh_ai_pv_extend_stay(PDO $db, array $user, array $a): array
{
    return rh_ai_pv_new_checkout($db, $user, $a, false);
}

function rh_ai_pv_change_checkout(PDO $db, array $user, array $a): array
{
    return rh_ai_pv_new_checkout($db, $user, $a, true);
}

/**
 * Card rows for a booking on a company account (company pays later, owner 2026-11-13): the guest's own share and the
 * company's share, each on its own line, so the company share is never shown as the guest's debt. [] when the booking
 * is not on account (or the feature is not installed). $balance = the booking balance the card already shows.
 */
function rh_ai_company_rows(int $bookingId, float $balance, ?array $folio = null): array
{
    $f = $folio ?? (function_exists('rh_ai_folio_split') ? rh_ai_folio_split($bookingId, ['balance_due' => round($balance, 2)]) : []);
    if (empty($f['on_account'])) {
        return [];
    }
    $name = trim((string)($f['billed_to']['guest_name'] ?? ''));
    return [
        ['label' => 'Guest owes', 'new' => rh_ai_fmt_money((float)$f['guest_owes']), 'tone' => (float)$f['guest_owes'] > BALANCE_TOLERANCE ? 'money' : ''],
        ['label' => 'Company account', 'new' => rh_ai_fmt_money((float)$f['company_owes']) . ($name !== '' ? ' - ' . $name : '') . ' (company pays later, not the guest\'s debt)'],
    ];
}

/**
 * PURE. Would a shorter stay leave paid money on the booking as credit? The same test admin_update_checkout_date makes
 * after repricing (recalculateBookingFinancials: credit = paid - (room gross + folio charges), above BALANCE_TOLERANCE),
 * compared with the credit already there. $b = the bookings row (amount_paid, folio_charges_total, credit_balance).
 */
function rh_ai_shorter_stay_leaves_credit(array $b, float $newRoomGross): bool
{
    $bill = $newRoomGross + (float)($b['folio_charges_total'] ?? 0);
    $balance = $bill - max(0.0, (float)($b['amount_paid'] ?? 0));
    $after = $balance < -BALANCE_TOLERANCE ? round(-$balance, 2) : 0.0;
    return $after > round(max(0.0, (float)($b['credit_balance'] ?? 0)), 2) + BALANCE_TOLERANCE;
}

function rh_ai_pv_room_type_change(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    $t = rh_ai_find_room_type($db, (string)$a['new_room_type']);
    if (!$t) {
        return ['error' => 'No room type matches "' . $a['new_room_type'] . '".' . rh_ai_room_type_ask($db, (string)$a['new_room_type'])];
    }
    if (!function_exists('rh_room_change_options')) {
        require_once dirname(__DIR__) . '/booking-room-change.php';
    }
    try {
        $o = rh_room_change_options($db, (int)$b['id']);
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
    $opt = null;
    foreach ($o['options'] as $x) {
        if ((int)$x['id'] === (int)$t['id']) {
            $opt = $x;
        }
    }
    if (!$opt) {
        return ['error' => 'The booking is already ' . $t['name'] . '.'];
    }
    if (!$opt['available']) {
        return ['error' => $t['name'] . ': ' . $opt['unavailable_reason']];
    }
    $qt = $opt['quote'];
    $reasons = rh_room_change_reasons((string)$qt['direction']);
    $code = (string)array_key_first($reasons);
    foreach (array_keys($reasons) as $k) {
        if (strpos($k, 'guest_request') !== false) {
            $code = $k;
        }
    }
    $rows = rh_ai_bk_rows($b);
    $rows[] = ['label' => 'Room type', 'old' => (string)$b['room_name'], 'new' => (string)$t['name']];
    $rows[] = ['label' => 'Nights re-rated', 'new' => (string)(int)$qt['affected']];
    $rows[] = ['label' => 'Total', 'old' => rh_ai_fmt_money((float)$qt['current_total']), 'new' => rh_ai_fmt_money((float)$qt['charge_total']), 'tone' => 'money'];
    $dir = ['upgrade' => 'Paid upgrade', 'downgrade' => 'Downgrade (bill reduced)', 'same' => 'Room type change'][$qt['direction']] ?? 'Room type change';
    $card = rh_ai_card_base($dir, 'Priced like Change room type on Bookings: nights still to come move to the new type\'s rate. Keeping the old price (complimentary upgrade) is done on the Bookings screen.', $rows, 'Change room type', [
        'choices' => [['name' => 'reason_code', 'label' => 'Reason', 'value' => $code, 'options' => array_map(null, array_keys($reasons), array_values($reasons))]],
    ]);
    $chosen = isset($a['reason_code']) && isset($reasons[$a['reason_code']]) ? (string)$a['reason_code'] : $code;
    $card['choices'][0]['value'] = $chosen;
    $fields = [['action', 'upgrade_room_type'], ['booking_id', (string)(int)$b['id']], ['new_room_id', (string)(int)$t['id']], ['pricing', 'charge'],
        ['reason_code', $chosen], ['note', trim('Via the Assistant. ' . (string)($a['note'] ?? ''))], ['send_email', !empty($a['email_guest']) ? '1' : '0']];
    // Room packages (d9a3bb8, owner 2026-11-26): a package the new room type does not offer is refused by the screen
    // unless staff confirm they told the guest (package_ack). The card asks the same; only the person's own choice on
    // the card sends package_ack=1 (never in the schema, never a server-side extra, so the model cannot set it).
    $pkgFlags = array_values(array_filter(array_map('strval', (array)($qt['package_flags'] ?? []))));
    $fp = [round((float)$qt['charge_total'], 2), true];
    $facts = rh_ai_bk_facts($b) + ['new_room_type' => $t['name'], 'new_total' => $qt['charge_total'], 'direction' => $qt['direction']];
    $steps = [];
    if ($pkgFlags) {
        $flagText = trim((string)($qt['package_flag_text'] ?? '')) !== '' ? (string)$qt['package_flag_text'] : rh_room_change_package_flag_text($pkgFlags, (string)$t['name']);
        $ack = (string)($a['package_ack'] ?? '0') === '1';
        $card['warn'][] = $flagText . ' The package is not offered for the new room type; it stays on the bill at its booked price. Tell the guest before you confirm.';
        $card['choices'][] = ['name' => 'package_ack', 'label' => 'I have told the guest about the package', 'value' => $ack ? '1' : '0',
            'options' => [['0', 'Not yet'], ['1', 'Yes, I have told the guest']]];
        $fp[] = $pkgFlags; // a package flagged or cleared since the card was made gives a new card
        $facts['packages_not_offered'] = $pkgFlags;
        $facts['needs'] = 'the person to confirm on the card that they told the guest';
        if ($ack) {
            $fields[] = ['package_ack', '1'];
            $steps[] = rh_ai_step('bookings.php', $fields);
        } else {
            $card['notes'][] = 'Choose "Yes, I have told the guest" before confirming.';
        }
    } else {
        $steps[] = rh_ai_step('bookings.php', $fields);
    }
    return ['card' => $card, 'steps' => $steps, 'fp' => $fp, 'facts' => $facts, 'new_room_id' => (int)$t['id']] + ($pkgFlags ? ['incomplete' => !$steps] : []);
}

function rh_ai_pv_cancel_booking(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    $tr = validateBookingStatusTransition((string)$b['status'], 'cancelled');
    if (empty($tr['allowed'])) {
        return ['error' => (string)$tr['reason']];
    }
    $f = function_exists('getBookingFolioSummary') ? getBookingFolioSummary((int)$b['id']) : [];
    $paid = round((float)($f['amount_paid'] ?? 0), 2);
    $owed = round((float)($f['balance_due'] ?? 0), 2);
    $group = function_exists('rh_booking_group_members') ? rh_booking_group_members($db, (int)$b['id']) : [];
    $n = max(1, count($group));
    $mode = getCancellationRefundModeLabel();
    $reason = trim((string)($a['reason'] ?? ''));
    $scope = ($a['scope'] ?? 'single') === 'group' && $n > 1 ? 'group' : 'single';
    // Cancellation policy locked at booking (2026-11-14): the fee, refund and credit the cancel dialog shows
    // (rh_cancel_policy_dialog_quote, the screens' helper). The card posts the quoted fee as the dialog does
    // (fee_quoted), so the screen re-checks it under its row lock; it never posts a lower fee (lowering or waiving
    // is done by staff on Booking Details). No policy on any room: exactly the old card.
    $cq = function_exists('rh_cancel_policy_dialog_quote') ? rh_cancel_policy_dialog_quote($db, (int)$b['id']) : ['policy' => false, 'single' => null, 'group' => null];
    $feeQuoted = null;
    $policyRows = [];
    $one = (array)($cq['single'] ?? []);
    if (!empty($cq['policy']) && $scope === 'group' && is_array($cq['group'] ?? null)) {
        $g = $cq['group'];
        $feeQuoted = round((float)$g['fee'], 2);
        $policyRows[] = ['label' => 'Cancellation fee (all ' . (int)$g['count'] . ' rooms)', 'new' => rh_ai_fmt_money($feeQuoted), 'tone' => 'money'];
        foreach (array_slice((array)$g['rooms'], 0, 10) as $r) {
            $policyRows[] = ['label' => 'Room ' . $r['reference'], 'new' => $r['source'] !== 'policy' ? 'No policy locked: ' . $mode : ((float)$r['fee'] > BALANCE_TOLERANCE ? (string)$r['fee_text'] : 'No fee (' . $r['tier_label'] . ')')];
        }
        $policyRows[] = ['label' => 'Refunded on cancelling', 'new' => rh_ai_fmt_money((float)$g['refund'])];
        if ((float)$g['credit'] > BALANCE_TOLERANCE) {
            $policyRows[] = ['label' => 'Kept as the guest\'s credit', 'new' => rh_ai_fmt_money((float)$g['credit'])];
        }
    } elseif (($one['source'] ?? '') === 'policy') {
        $feeQuoted = round((float)$one['amount'], 2);
        $policyRows[] = ['label' => 'Cancellation policy', 'new' => 'Locked at booking' . ((int)$one['version'] > 0 ? ' (v' . (int)$one['version'] . ', ' . $one['kind'] . ' bookings)' : '')];
        $policyRows[] = ['label' => 'Cancellation fee', 'new' => !empty($one['applies']) ? (string)$one['fee_text'] : 'No fee (' . $one['tier_label'] . ')', 'tone' => 'money'];
        if (!empty($one['applies'])) {
            $policyRows[] = ['label' => 'Why this fee', 'new' => (string)$one['tier_label']];
        }
        $policyRows[] = ['label' => 'Refunded on cancelling', 'new' => rh_ai_fmt_money((float)$one['refund'])];
        if ((float)$one['credit'] > BALANCE_TOLERANCE) {
            $policyRows[] = ['label' => 'Kept as the guest\'s credit', 'new' => rh_ai_fmt_money((float)$one['credit'])];
        }
    }
    $rows = rh_ai_bk_rows($b);
    $rows[] = ['label' => 'Status', 'old' => ucfirst(str_replace('-', ' ', (string)$b['status'])), 'new' => 'Cancelled', 'tone' => 'danger'];
    $rows[] = ['label' => 'Paid so far', 'new' => rh_ai_fmt_money($paid)];
    $rows[] = ['label' => 'Still owed', 'new' => rh_ai_fmt_money($owed)];
    $rows = array_merge($rows, rh_ai_company_rows((int)$b['id'], $owed));
    if ($feeQuoted !== null) {
        $rows = array_merge($rows, $policyRows);
    } else {
        $rows[] = ['label' => 'Money paid', 'new' => $mode];
    }
    $help = $feeQuoted !== null
        ? 'The fee comes from the cancellation policy locked when this booking was made: a % of the booked stay (booked rate x nights), the same figures the cancel dialog shows. The screen checks the fee again when you confirm.'
        : 'The cancellation rule set in Booking Settings decides what happens to money paid. Refunds are recorded by staff on screen; this card never works one out.';
    $card = rh_ai_card_base('Cancel booking', $help, $rows, 'Cancel booking', [
        'danger' => true,
        'fields' => [['name' => 'reason', 'label' => 'Reason for cancelling (staff only: kept on the booking History, never in the guest email)', 'type' => 'text', 'value' => $reason, 'required' => true, 'max' => 500]],
    ]);
    if ($feeQuoted !== null && $feeQuoted > BALANCE_TOLERANCE) {
        $card['warn'][] = rh_ai_has_perm((int)($user['id'] ?? 0), 'waive_cancellation_fee')
            ? 'This card charges the fee shown. To lower or waive it, cancel from Booking Details, where you give the reason.'
            : 'This card charges the fee shown. Lowering or waiving a cancellation fee needs that permission (a manager or an administrator).';
    }
    if ($n > 1) {
        $card['choices'][] = ['name' => 'scope', 'label' => 'Booked together: ' . $n . ' rooms', 'value' => $scope, 'options' => [['single', 'Cancel only this room'], ['group', 'Cancel all ' . $n . ' rooms']]];
    }
    // Owner 2026-11-12 (quiet cancel): the guest email goes only where the screen's own rule would send it (the list
    // path: a booking that was confirmed); there the card offers the same "Email the guest" choice, default yes.
    // The model cannot pick it (not in the schema): only the person on the card can switch it to No.
    require_once dirname(__DIR__) . '/email-send-log.php';
    $statuses = [(string)$b['status']];
    if ($scope === 'group') {
        foreach ($group as $m) {
            $statuses[] = (string)($m['status'] ?? '');
        }
    }
    $wouldEmail = false;
    foreach ($statuses as $s) {
        $wouldEmail = $wouldEmail || rh_cancel_email_default_ticked('list', $s);
    }
    $emailGuest = $wouldEmail && (string)($a['email_guest'] ?? '1') !== '0';
    $rooms = 'Cancelling releases the room' . ($n > 1 && $scope === 'group' ? 's' : '');
    if ($wouldEmail) {
        $card['choices'][] = ['name' => 'email_guest', 'label' => 'Email the guest that this booking is cancelled', 'value' => $emailGuest ? '1' : '0',
            'options' => [['1', 'Yes, send the cancellation email'], ['0', 'No, cancel quietly']]];
        // The card does not re-read when a choice changes, so this line holds for either answer.
        $card['warn'][] = $rooms . '. The guest gets the cancellation email unless you choose No below; then no email or WhatsApp goes to the guest.';
    } else {
        $card['warn'][] = $rooms . '. No cancellation email goes to the guest: only a confirmed booking gets one.';
    }
    $steps = [];
    // Cancel reasons required (2026-11-25): the screens' own rule (includes/cancel-reason.php: at least 5 characters; the
    // old automatic "Cancelled by admin" and a bare "Other" refused), checked here too so the card never replays a reason
    // the screen would refuse. The reason stays internal (History, audit, System Logs); the guest email never shows it.
    require_once dirname(__DIR__) . '/cancel-reason.php';
    $reasonCheck = $reason === '' ? null : rh_cancel_reason_check($reason);
    if ($reason === '') {
        $card['notes'][] = 'Type the reason before confirming.';
    } elseif (empty($reasonCheck['ok'])) {
        $card['notes'][] = (string)$reasonCheck['error'];
    } else {
        $f = [['action', 'update_status'], ['id', (string)(int)$b['id']], ['status', 'cancelled'], ['cancellation_reason', (string)$reasonCheck['reason']], ['scope', $scope]];
        if ($wouldEmail) {
            $f[] = ['email_guest', $emailGuest ? '1' : '0']; // left out otherwise: the screen's old behaviour (no email)
        }
        if ($feeQuoted !== null) {
            $f[] = ['fee_quoted', number_format($feeQuoted, 2, '.', '')]; // the dialog's own field; never a lower fee
        }
        $steps[] = rh_ai_step('bookings.php', $f);
    }
    return ['card' => $card, 'steps' => $steps, 'fp' => [(string)$b['status'], $mode, $paid, $owed, $n, $wouldEmail] + ($feeQuoted !== null ? [6 => $scope, 7 => $feeQuoted] : []), 'facts' => rh_ai_bk_facts($b) + ['paid' => $paid, 'still_owed' => $owed, 'cancellation_rule' => $feeQuoted !== null ? 'cancellation policy locked at booking' : $mode, 'rooms_booked_together' => $n, 'email_guest' => $emailGuest ? 'yes' : 'no']
        + ($feeQuoted !== null ? ['cancellation_fee' => $feeQuoted, 'fee_reason' => $scope === 'group' ? 'each room\'s own locked policy' : (string)($one['tier_label'] ?? '')] : []), 'incomplete' => !$steps, 'expect_status' => 'cancelled'];
}

/** A free, clean room of the booking's type (or the named one). Joined-room types return null (assigned as pairs on Bookings). */
function rh_ai_pick_room(PDO $db, array $b, string $want, bool $inHouse): array
{
    if (roomTypeHasActiveCombinations((int)$b['room_id'])) {
        return ['handoff' => true];
    }
    $ci = (string)$b['check_in_date'];
    if ($inHouse && $ci < date('Y-m-d')) {
        $ci = date('Y-m-d');
    }
    $c = rh_room_assignment_candidates((int)$b['room_id'], $ci, (string)$b['check_out_date'], (int)$b['id'], $inHouse);
    $want = trim(preg_replace('/^room\s+/i', '', $want));
    $free = [];
    foreach ($c['items'] as $it) {
        if ($want !== '' && (string)$it['label'] === $want) {
            if (!$it['available']) {
                return ['error' => 'Room ' . $want . ' cannot be used: ' . $it['reason']];
            }
            if ((int)$b['child_guests'] > 0 && (int)$it['children_allowed'] === 0) {
                return ['error' => 'Room ' . $want . ' does not take children; assign it on Bookings with an override note.'];
            }
            return ['room' => $it, 'options' => [$it]];
        }
        if ($it['available'] && !$it['current'] && ((int)$b['child_guests'] === 0 || (int)$it['children_allowed'] === 1)) {
            $free[] = $it;
        }
    }
    if ($want !== '') {
        return ['error' => 'Room ' . $want . ' is not a ' . $b['room_name'] . ' room.'];
    }
    return $free ? ['room' => $free[0], 'options' => array_slice($free, 0, 8)] : ['error' => 'No ' . $b['room_name'] . ' room is free for this stay.'];
}

function rh_ai_pv_assign_room(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    $v = validateRoomAssignment($b);
    if (empty($v['allowed'])) {
        return ['error' => function_exists('getBookingActionErrorMessage') ? getBookingActionErrorMessage('assign_room', (string)$v['reason']) : (string)$v['reason']];
    }
    $pick = rh_ai_pick_room($db, $b, (string)($a['room'] ?? ''), (string)$b['status'] === 'checked-in');
    if (!empty($pick['error'])) {
        return ['error' => $pick['error']];
    }
    $rows = rh_ai_bk_rows($b);
    if (!empty($pick['handoff'])) {
        return ['card' => rh_ai_card_base('Assign joined rooms on Bookings', 'Joined (family) rooms are assigned as a pair on the Bookings screen so both rooms stay together.', $rows, '',
            ['handoff' => ['label' => 'Open on Bookings', 'url' => 'bookings.php?action=assign-room&booking_id=' . (int)$b['id']]]), 'steps' => [], 'fp' => [], 'facts' => rh_ai_bk_facts($b) + ['handoff' => 'bookings screen']];
    }
    $chosen = !empty($a['room_id']) ? (int)$a['room_id'] : (int)$pick['room']['id'];
    $ok = false;
    foreach ($pick['options'] as $o) {
        $ok = $ok || (int)$o['id'] === $chosen;
    }
    if (!$ok) {
        $chosen = (int)$pick['room']['id'];
    }
    $label = '';
    foreach ($pick['options'] as $o) {
        if ((int)$o['id'] === $chosen) {
            $label = (string)$o['label'] . ($o['turnover'] !== '' ? ' (' . $o['turnover'] . ')' : '');
        }
    }
    $rows[3] = ['label' => 'Room', 'old' => !empty($b['room_number']) ? 'Room ' . $b['room_number'] : 'None yet', 'new' => 'Room ' . $label];
    $card = rh_ai_card_base('Assign room', 'Only rooms free for the whole stay are offered, the same list as Assign room on Bookings.', $rows, 'Assign room', [
        'choices' => [['name' => 'room_id', 'label' => 'Room', 'value' => (string)$chosen, 'options' => array_map(static fn($o) => [(string)$o['id'], 'Room ' . $o['label'] . ($o['turnover'] !== '' ? ' - ' . $o['turnover'] : '')], $pick['options'])]],
    ]);
    return ['card' => $card, 'steps' => [rh_ai_step('bookings.php', [['action', 'assign_individual_room'], ['booking_id', (string)(int)$b['id']], ['individual_room_id', (string)$chosen]])],
        'fp' => [$chosen], 'facts' => rh_ai_bk_facts($b) + ['room_offered' => $label], 'room_id' => $chosen];
}

function rh_ai_pv_check_in(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    $v = validateCheckIn($b);
    if (empty($v['allowed'])) {
        return ['error' => function_exists('getBookingActionErrorMessage') ? getBookingActionErrorMessage('check_in', (string)$v['reason']) : (string)$v['reason']];
    }
    $rows = rh_ai_bk_rows($b);
    // Late arrival (owner 2026-11-12 "Dont assume, have options"): front desk says what happened on Bookings' Late
    // Check-In, so no Check-in card and no room step here - only a link there. Decided before any room is picked.
    $lateDays = (int)($v['late_days'] ?? 0);
    if ($lateDays > 0) {
        $ended = !empty($v['stay_ended']);
        $card = rh_ai_card_base('Late check-in on Bookings', 'A late arrival is checked in on Bookings, where front desk chooses what happened. Nothing is changed from here.', $rows, '',
            ['handoff' => ['label' => 'Open Late Check-In on Bookings', 'url' => 'bookings.php?action=checkin&booking_id=' . (int)$b['id']]]);
        $card['notes'][] = 'The booked arrival was ' . rh_ai_fmt_date((string)$b['check_in_date']) . ' (' . $lateDays . ' day' . ($lateDays === 1 ? '' : 's') . ' ago). Use Late Check-In on Bookings to choose: arrived on the booked date, arriving today'
            . ($ended ? ', or already stayed and left' : '') . '.';
        return ['card' => $card, 'steps' => [], 'fp' => [false], 'facts' => rh_ai_bk_facts($b) + ['late_days' => $lateDays, 'stay_ended' => $ended, 'handoff' => 'late check-in on the bookings screen']];
    }
    $steps = [];
    $roomId = 0;
    if (!empty($a['room'])) {
        $pick = rh_ai_pick_room($db, $b, (string)$a['room'], false);
        if (!empty($pick['error'])) {
            return ['error' => $pick['error']];
        }
        if (!empty($pick['handoff'])) {
            return ['error' => 'Joined (family) rooms are assigned as a pair on Bookings first; then I can check the guest in.'];
        }
        $roomId = (int)$pick['room']['id'];
        $rows[3] = ['label' => 'Room', 'old' => !empty($b['room_number']) ? 'Room ' . $b['room_number'] : 'None yet', 'new' => 'Room ' . $pick['room']['label']];
        $steps[] = rh_ai_step('bookings.php', [['action', 'assign_individual_room'], ['booking_id', (string)(int)$b['id']], ['individual_room_id', (string)$roomId]]);
    }
    $f = rh_ai_folio((int)$b['id']);
    if ($f) {
        // Only the guest's own share is collected at the desk; a company-account share is billed to the company
        $rows[] = ['label' => 'Balance to collect', 'new' => rh_ai_fmt_money(rh_ai_guest_owes($f)), 'tone' => rh_ai_guest_owes($f) > BALANCE_TOLERANCE ? 'money' : ''];
        if (!empty($f['on_account'])) {
            $rows[] = rh_ai_company_rows((int)$b['id'], (float)$f['balance_due'], $f)[1];
        }
    }
    $rows[] = ['label' => 'Status', 'old' => ucfirst((string)$b['status']), 'new' => 'Checked in'];
    $card = rh_ai_card_base('Check in', 'Uses the same check-in as Bookings (payment and clean-room rules included).', $rows, 'Check in');
    $override = !empty($a['_room_not_ready_ok']);
    $ready = true;
    if ($roomId === 0) {
        $gate = evaluateCheckInRoomReady((int)$b['id'], (int)$user['id'], $override);
        if (!$gate['allowed'] && !$gate['needs_confirm']) {
            return ['error' => (string)$gate['message']];
        }
        $ready = empty($gate['rooms']);
        if (!$ready) {
            $names = implode(', ', array_map(static fn($r) => 'room ' . $r['room_number'], $gate['rooms']));
            $card['warn'][] = $override
                ? 'Not marked clean: ' . $names . '. Confirming checks the guest in anyway; it is recorded in the booking timeline.'
                : (string)$gate['message'] . ' You will be asked to confirm a second time.';
        }
    } elseif (!empty($pick['room']['turnover'])) {
        $ready = false;
        $card['warn'][] = 'Room ' . $pick['room']['label'] . ': ' . $pick['room']['turnover'] . '. If it is not clean you will be asked to confirm again.';
    }
    if ($override) {
        $card['title'] = 'Check in anyway (room not clean)';
        $card['confirm'] = 'Check in anyway';
        $card['danger'] = true;
    }
    $ci = [['action', 'update_status'], ['id', (string)(int)$b['id']], ['status', 'checked-in'], ['checkin_note', 'Checked in via the Assistant']];
    if ($override) {
        $ci[] = ['confirm_checkin_room_not_ready', '1'];
    }
    $steps[] = rh_ai_step('bookings.php', $ci);
    $card['warn'] = array_values(array_filter($card['warn']));
    return ['card' => $card, 'steps' => $steps, 'fp' => [(string)$b['status'], (string)$b['payment_status'], $roomId, $ready], 'facts' => rh_ai_bk_facts($b) + ['room_ready' => $ready], 'expect_status' => 'checked-in'];
}

function rh_ai_pv_check_out(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    if ((string)$b['status'] !== 'checked-in') {
        return ['error' => 'Only a checked-in guest can be checked out; this booking is ' . $b['status'] . '.'];
    }
    $rows = rh_ai_bk_rows($b);
    $f = rh_ai_folio((int)$b['id']);
    // The checkout gate's own rule (evaluateCheckoutBalance): on a company account only the guest's share holds up checkout
    $owed = rh_ai_guest_owes($f);
    $rows[] = ['label' => !empty($f['on_account']) ? 'Guest owes' : 'Balance', 'new' => rh_ai_fmt_money($owed), 'tone' => $owed > BALANCE_TOLERANCE ? 'danger' : ''];
    if (!empty($f['on_account'])) {
        $rows[] = rh_ai_company_rows((int)$b['id'], (float)$f['balance_due'], $f)[1];
    }
    $settle = rh_checkout_settlement_reason($b);
    $link = ['label' => 'Open checkout on Bookings', 'url' => 'bookings.php?action=checkout&booking_id=' . (int)$b['id']];
    if ($settle !== null || $owed > BALANCE_TOLERANCE) {
        $why = $settle ?? ('The guest still owes ' . rh_ai_fmt_money($owed) . '. Take the payment on the booking first, or check out on Bookings.');
        $card = rh_ai_card_base('Check out on Bookings', 'Money is settled on the Bookings screen: extra or unused nights and balances are decided and recorded there.', $rows, '', ['handoff' => $link]);
        $card['warn'][] = $why;
        return ['card' => $card, 'steps' => [], 'fp' => [false], 'facts' => rh_ai_bk_facts($b) + ['balance_due' => $owed, 'handoff' => 'settlement on the bookings screen']];
    }
    $rows[] = ['label' => 'Status', 'old' => 'Checked in', 'new' => 'Checked out'];
    $onAcc = !empty($f['on_account']) && (float)($f['company_owes'] ?? 0) > BALANCE_TOLERANCE;
    $card = rh_ai_card_base('Check out', ($onAcc ? 'The guest owes nothing (the rest stays on the company account, company pays later)' : 'Nothing is owed')
        . ' and the guest leaves on the booked day. The final invoice or paid statement is made by the checkout, the same as on Bookings.', $rows, 'Check out');
    $steps = [rh_ai_step('bookings.php', [['action', 'checkout_assess'], ['id', (string)(int)$b['id']]], 'assess_clear'),
        rh_ai_step('bookings.php', [['action', 'checkout'], ['id', (string)(int)$b['id']]])];
    return ['card' => $card, 'steps' => $steps, 'fp' => [true], 'facts' => rh_ai_bk_facts($b) + ['balance_due' => $owed] + ($onAcc ? ['company_owes' => (float)$f['company_owes']] : []), 'expect_status' => 'checked-out', 'handoff_on_fail' => $link];
}

/**
 * Confirm a pending booking or a tentative hold (owner 2026-10-29): the Bookings screen's own Confirm - a tentative hold
 * through Convert to confirmed (convert_tentative), a pending booking through update_status. Availability is checked
 * here with the same helper the screen re-checks under its lock; a room that is no longer free gives no card.
 */
function rh_ai_pv_confirm_booking(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    $s = (string)$b['status'];
    if (!in_array($s, ['pending', 'tentative'], true)) {
        return ['error' => 'Only a pending booking or a tentative hold can be confirmed; this booking is ' . str_replace('-', ' ', $s) . '.'];
    }
    $tr = validateBookingStatusTransition($s, 'confirmed');
    if (empty($tr['allowed'])) {
        return ['error' => (string)$tr['reason']];
    }
    $av = checkRoomAvailability((int)$b['room_id'], (string)$b['check_in_date'], (string)$b['check_out_date'], (int)$b['id']);
    if (empty($av['available'])) {
        return ['error' => function_exists('getBookingActionErrorMessage') ? getBookingActionErrorMessage('confirm', (string)($av['error'] ?? 'No rooms available')) : 'No room of this type is free for these dates any more.'];
    }
    $tentative = $s === 'tentative' && (int)($b['is_tentative'] ?? 0) === 1;
    $rows = rh_ai_bk_rows($b);
    $rows[] = ['label' => 'Status', 'old' => $tentative ? 'Tentative hold' : ucfirst($s), 'new' => 'Confirmed'];
    if ($tentative && !empty($b['tentative_expires_at'])) {
        $rows[] = ['label' => 'Hold ends', 'new' => date('D j M Y, H:i', strtotime((string)$b['tentative_expires_at']))];
    }
    $f = rh_ai_folio((int)$b['id']);
    if ($f) {
        $rows[] = ['label' => 'Still owed', 'new' => rh_ai_fmt_money((float)$f['balance_due']), 'tone' => (float)$f['balance_due'] > BALANCE_TOLERANCE ? 'money' : ''];
        $rows = array_merge($rows, rh_ai_company_rows((int)$b['id'], (float)$f['balance_due'], $f));
    }
    $card = rh_ai_card_base('Confirm booking', 'The same Confirm as on Bookings: the room is checked again when you confirm, and the room count is updated.', $rows, 'Confirm booking');
    $card['notes'][] = 'The guest gets the hotel\'s ' . ($tentative ? 'booking confirmed (converted hold)' : 'booking confirmed') . ' email, as when you confirm on Bookings.';
    $steps = [rh_ai_step('bookings.php', $tentative ? [['action', 'convert_tentative'], ['id', (string)(int)$b['id']]] : [['action', 'update_status'], ['id', (string)(int)$b['id']], ['status', 'confirmed']])];
    return ['card' => $card, 'steps' => $steps, 'fp' => [$s, true], 'facts' => rh_ai_bk_facts($b) + ['hold' => $tentative], 'expect_status' => 'confirmed'];
}

/** A staff note on one booking - the booking screen's own Notes box (add_note), shown in its timeline. */
function rh_ai_pv_booking_note(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    $note = trim((string)($a['note'] ?? ''));
    $rows = rh_ai_bk_rows($b);
    $card = rh_ai_card_base('Add a booking note', 'Adds the note to the booking, the same as the Notes box on the booking screen. Staff see it; the guest never does.', $rows, 'Add note', [
        'fields' => [['name' => 'note', 'label' => 'Note (edit before confirming)', 'type' => 'textarea', 'value' => $note, 'required' => true, 'max' => 1000]],
    ]);
    $steps = [];
    if ($note === '') {
        $card['notes'][] = 'Type the note before confirming.';
    } else {
        $steps[] = rh_ai_step('booking-details.php?id=' . (int)$b['id'], [['add_note', '1'], ['note_text', $note]]);
    }
    return ['card' => $card, 'steps' => $steps, 'fp' => [], 'facts' => rh_ai_bk_facts($b) + ['note' => $note], 'incomplete' => !$steps, 'note_booking' => (int)$b['id']];
}

/** One room's open jobs of one board for a progress card: [room row, jobs] or ['error']. */
function rh_ai_job_progress_rows(PDO $db, array $a, string $board): array
{
    $r = rh_ai_act_room($db, (string)$a['room']);
    if (!$r) {
        return ['error' => 'No active room numbered "' . $a['room'] . '".'];
    }
    $start = (string)$a['step'] === 'start';
    if ($board === 'housekeeping') {
        $st = $db->prepare("SELECT id, assignment_type AS title, status, due_date FROM housekeeping_assignments WHERE individual_room_id = ? AND status IN (" . ($start ? "'pending'" : "'pending','in_progress'") . ")
                            ORDER BY (due_date IS NULL), due_date, id LIMIT 10");
    } else {
        $st = $db->prepare("SELECT id, title, status, due_date, block_room FROM room_maintenance_schedules WHERE individual_room_id = ? AND status IN (" . ($start ? "'planned','pending',''" : "'planned','pending','','in_progress'") . ")
                            ORDER BY (due_date IS NULL), due_date, id LIMIT 10");
    }
    $st->execute([(int)$r['id']]);
    $jobs = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$jobs) {
        $what = $board === 'housekeeping' ? 'housekeeping' : 'maintenance';
        return ['error' => 'Room ' . $r['room_number'] . ' has no open ' . $what . ' job waiting to be ' . ($start ? 'started' : 'finished') . '. Open ' . ($board === 'housekeeping' ? 'Housekeeping' : 'Room Maintenance') . ' to check, or ask me to add one.'];
    }
    return ['room' => $r, 'jobs' => $jobs];
}

/** Housekeeping / maintenance progress card (start or complete one open job of one room) - the board's own buttons. */
function rh_ai_pv_job_progress(PDO $db, array $a, string $board): array
{
    $x = rh_ai_job_progress_rows($db, $a, $board);
    if (!empty($x['error'])) {
        return $x;
    }
    [$r, $jobs] = [$x['room'], $x['jobs']];
    $start = (string)$a['step'] === 'start';
    $chosen = (int)($a['job_id'] ?? 0);
    $job = null;
    foreach ($jobs as $j) {
        if ((int)$j['id'] === $chosen) {
            $job = $j;
        }
    }
    if ($chosen > 0 && $job === null) {
        return ['error' => 'That job is not open on room ' . $r['room_number'] . '.'];
    }
    $job = $job ?? $jobs[0];
    $label = static fn(array $j): string => ucfirst(str_replace('_', ' ', (string)$j['title'])) . (!empty($j['due_date']) ? ' (due ' . date('j M', strtotime((string)$j['due_date'])) . ')' : '');
    $state = static fn(string $s): string => $s === 'in_progress' ? 'In progress' : ($s === 'planned' || $s === '' ? 'Planned' : ucfirst($s));
    $rows = [['label' => 'Room', 'new' => 'Room ' . $r['room_number'] . ' (' . $r['type_name'] . ')'], ['label' => 'Job', 'new' => $label($job)],
        ['label' => 'Status', 'old' => $state((string)$job['status']), 'new' => $start ? 'In progress' : 'Done']];
    $screen = $board === 'housekeeping' ? 'Housekeeping' : 'Room Maintenance';
    $card = rh_ai_card_base(($start ? 'Start ' : 'Finish ') . ($board === 'housekeeping' ? 'housekeeping job' : 'maintenance job'), 'The same ' . ($start ? 'Start' : 'Complete') . ' as on ' . $screen . '; the room\'s state follows as it does there.', $rows, $start ? 'Start job' : 'Mark done');
    if (count($jobs) > 1) {
        $card['choices'][] = ['name' => 'job_id', 'label' => 'Which job', 'value' => (string)(int)$job['id'], 'options' => array_map(static fn($j) => [(string)(int)$j['id'], $label($j)], $jobs)];
    }
    if ($board === 'maintenance' && $start && (int)($job['block_room'] ?? 0) === 1) {
        $card['warn'][] = 'This job keeps room ' . $r['room_number'] . ' off sale while it runs.';
    }
    if (!$start) { // what the board's own Mark done says
        $card['notes'][] = $board === 'maintenance' ? 'Room ' . $r['room_number'] . ' stays in Maintenance until the job is verified on Room Maintenance.' : 'A supervisor can then verify it on Housekeeping.';
    }
    $page = $board === 'housekeeping' ? 'housekeeping.php' : 'room-maintenance.php';
    return ['card' => $card, 'steps' => [rh_ai_step($page, [['action', $start ? 'mark_started' : 'mark_complete'], ['id', (string)(int)$job['id']]])],
        'fp' => array_map(static fn($j) => (int)$j['id'] . ':' . (string)$j['status'], $jobs), 'facts' => ['room' => $r['room_number'], 'job' => (string)$job['title'], 'from' => (string)$job['status'], 'to' => $start ? 'in_progress' : 'completed'],
        'job_id' => (int)$job['id'], 'job_board' => $board, 'expect_job' => $start ? 'in_progress' : 'completed'];
}

function rh_ai_pv_housekeeping_progress(PDO $db, array $user, array $a): array
{
    return rh_ai_pv_job_progress($db, $a, 'housekeeping');
}

function rh_ai_pv_maintenance_progress(PDO $db, array $user, array $a): array
{
    return rh_ai_pv_job_progress($db, $a, 'maintenance');
}

function rh_ai_pv_housekeeping_job(PDO $db, array $user, array $a): array
{
    $r = rh_ai_act_room($db, (string)$a['room']);
    if (!$r) {
        return ['error' => 'No active room numbered "' . $a['room'] . '".'];
    }
    $job = (string)($a['job'] ?? 'regular_cleaning');
    $prio = (string)($a['priority'] ?? 'medium');
    $due = (string)($a['due_date'] ?? date('Y-m-d'));
    if ($due < date('Y-m-d')) {
        return ['error' => 'The due date cannot be in the past.'];
    }
    $notes = trim((string)($a['notes'] ?? ''));
    $st = $db->prepare("SELECT id FROM housekeeping_assignments WHERE individual_room_id = ? AND due_date = ? AND assignment_type = ? AND status IN ('pending','in_progress','blocked') LIMIT 1");
    $st->execute([(int)$r['id'], $due, $job]);
    if ($dup = (int)$st->fetchColumn()) {
        return ['error' => 'Room ' . $r['room_number'] . ' already has an open ' . str_replace('_', ' ', $job) . ' job for ' . $due . ' (task #' . $dup . ').'];
    }
    $rows = [['label' => 'Room', 'new' => 'Room ' . $r['room_number'] . ' (' . $r['type_name'] . ')'], ['label' => 'Job', 'new' => ucfirst(str_replace('_', ' ', $job))],
        ['label' => 'Priority', 'new' => ucfirst($prio)], ['label' => 'Due', 'new' => rh_ai_fmt_date($due)], ['label' => 'Assigned to', 'new' => 'Nobody yet - assign it on Housekeeping']];
    if ($notes !== '') {
        $rows[] = ['label' => 'Notes', 'new' => $notes];
    }
    $card = rh_ai_card_base('New housekeeping job', 'Adds the job to the Housekeeping board, the same as Add job there.', $rows, 'Add job');
    $steps = [rh_ai_step('housekeeping.php', [['action', 'add_assignment'], ['individual_room_id', (string)(int)$r['id']], ['assignment_type', $job], ['priority', $prio],
        ['due_date', $due], ['notes', $notes], ['status', 'pending'], ['estimated_duration', '30']])];
    return ['card' => $card, 'steps' => $steps, 'fp' => [], 'facts' => ['room' => $r['room_number'], 'job' => $job, 'priority' => $prio, 'due_date' => $due], 'room_id' => (int)$r['id']];
}

function rh_ai_pv_maintenance_job(PDO $db, array $user, array $a): array
{
    $r = rh_ai_act_room($db, (string)$a['room']);
    if (!$r) {
        return ['error' => 'No active room numbered "' . $a['room'] . '".'];
    }
    $title = trim((string)$a['title']);
    $type = (string)($a['type'] ?? 'repair');
    $prio = (string)($a['priority'] ?? 'medium');
    $due = (string)($a['due_date'] ?? date('Y-m-d'));
    if ($due < date('Y-m-d')) {
        return ['error' => 'The due date cannot be in the past.'];
    }
    $st = $db->prepare("SELECT id FROM room_maintenance_schedules WHERE individual_room_id = ? AND LOWER(TRIM(title)) = LOWER(TRIM(?)) AND status IN ('planned','in_progress') LIMIT 1");
    $st->execute([(int)$r['id'], $title]);
    if ($dup = (int)$st->fetchColumn()) {
        return ['error' => 'Room ' . $r['room_number'] . ' already has an open maintenance job called "' . $title . '" (request #' . $dup . ').'];
    }
    $block = !empty($a['block_room']);
    $start = (string)($a['_start'] ?? date('Y-m-d H:i:s'));
    $end = max($due . ' 23:59:59', date('Y-m-d H:i:s', strtotime($start) + 3600));
    $rows = [['label' => 'Room', 'new' => 'Room ' . $r['room_number'] . ' (' . $r['type_name'] . ')'], ['label' => 'Job', 'new' => $title], ['label' => 'Type', 'new' => ucfirst($type)],
        ['label' => 'Priority', 'new' => ucfirst($prio)], ['label' => 'Due', 'new' => rh_ai_fmt_date($due)]];
    if (trim((string)($a['description'] ?? '')) !== '') {
        $rows[] = ['label' => 'Details', 'new' => trim((string)$a['description'])];
    }
    $rows[] = ['label' => 'Room on sale', 'new' => $block ? 'No - off sale from ' . date('j M H:i', strtotime($start)) . ' to ' . date('j M H:i', strtotime($end)) : 'Yes, stays on sale', 'tone' => $block ? 'danger' : ''];
    $card = rh_ai_card_base('New maintenance job', 'Adds the job to Room Maintenance, the same as New job there.', $rows, 'Add job', ['danger' => $block]);
    if ($block) {
        $card['warn'][] = 'This takes room ' . $r['room_number'] . ' off sale until the job ends: it cannot be booked or assigned.';
    }
    $f = [['action', 'add_schedule'], ['individual_room_id', (string)(int)$r['id']], ['title', $title], ['description', trim((string)($a['description'] ?? ''))],
        ['maintenance_type', $type], ['priority', $prio], ['due_date', $due], ['start_date', $start], ['end_date', $end], ['status', 'pending'], ['estimated_duration', '60']];
    if ($block) {
        $f[] = ['block_room', '1'];
    }
    return ['card' => $card, 'steps' => [rh_ai_step('room-maintenance.php', $f)], 'fp' => [], 'facts' => ['room' => $r['room_number'], 'title' => $title, 'block_room' => $block, 'due_date' => $due],
        'room_id' => (int)$r['id'], 'args_extra' => ['_start' => $start]];
}

function rh_ai_pv_room_status(PDO $db, array $user, array $a): array
{
    $r = rh_ai_act_room($db, (string)$a['room']);
    if (!$r) {
        return ['error' => 'No active room numbered "' . $a['room'] . '".'];
    }
    $new = (string)$a['status'];
    if ((string)$r['status'] === $new) {
        return ['error' => 'Room ' . $r['room_number'] . ' is already ' . str_replace('_', ' ', $new) . '.'];
    }
    $blocks = rhStatusBlocksRoom($new);
    if ($blocks && !rhCanBlockRooms((int)$user['id'])) {
        return ['error' => rhBlockRoomsDeniedMessage()];
    }
    $label = static fn(string $s) => ucfirst(str_replace('_', ' ', $s));
    $rows = [['label' => 'Room', 'new' => 'Room ' . $r['room_number'] . ' (' . $r['type_name'] . ')'], ['label' => 'Status', 'old' => $label((string)$r['status']), 'new' => $label($new), 'tone' => $blocks ? 'danger' : '']];
    $card = rh_ai_card_base('Room status', 'Changes the room status, the same as Change status on Individual Rooms (written to the room log).', $rows, 'Change status', ['danger' => $blocks]);
    $pair = $db->prepare("SELECT CASE WHEN rc.room_a_id = ? THEN b.room_number ELSE a.room_number END FROM room_combinations rc JOIN individual_rooms a ON a.id = rc.room_a_id JOIN individual_rooms b ON b.id = rc.room_b_id
                          WHERE rc.is_active = 1 AND (rc.room_a_id = ? OR rc.room_b_id = ?) LIMIT 1");
    $pair->execute([(int)$r['id'], (int)$r['id'], (int)$r['id']]);
    if (($other = $pair->fetchColumn()) !== false) {
        $card['notes'][] = 'Joined room: room ' . $other . ' changes with it, as on the screen.';
    }
    if ($blocks) {
        $card['warn'][] = 'Room ' . $r['room_number'] . ' goes off sale: it cannot be booked or assigned until it is set back to available.';
    }
    $guest = $db->prepare("SELECT COUNT(*) FROM bookings WHERE deleted_at IS NULL AND status = 'checked-in' AND individual_room_id = ?");
    $guest->execute([(int)$r['id']]);
    if ((int)$guest->fetchColumn() > 0) {
        $card['warn'][] = 'A guest is checked in to this room.';
    }
    $reason = trim((string)($a['reason'] ?? ''));
    return ['card' => $card, 'steps' => [rh_ai_step('individual-rooms.php', [['action', 'update_status'], ['id', (string)(int)$r['id']], ['new_status', $new], ['reason', trim(($reason !== '' ? $reason . ' ' : '') . '(via the Assistant)')]])],
        'fp' => [(string)$r['status']], 'facts' => ['room' => $r['room_number'], 'from' => $r['status'], 'to' => $new], 'room_id' => (int)$r['id']];
}

function rh_ai_email_labels(): array
{
    return ['booking_received' => 'Booking received', 'booking_confirmed' => 'Booking confirmed', 'tentative_confirmed' => 'Tentative hold confirmed', 'tentative_converted' => 'Tentative booking confirmed',
        'booking_cancelled' => 'Booking cancelled', 'booking_reminder' => 'Arrival reminder', 'invoice' => 'Invoice'];
}

function rh_ai_pv_send_email(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    $type = (string)$a['email_type'];
    if ($type === 'booking_cancelled' && !in_array($b['status'], ['cancelled', 'expired', 'no-show'], true)) {
        return ['error' => 'A cancellation email can only be sent for a cancelled, expired or no-show booking.'];
    }
    if ($type === 'booking_reminder' && !in_array($b['status'], ['confirmed', 'pending', 'checked-in'], true)) {
        return ['error' => 'Reminder emails are only for active bookings.'];
    }
    if (!filter_var((string)$b['guest_email'], FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'This booking has no valid guest email.'];
    }
    $rows = [['label' => 'Booking', 'new' => (string)$b['booking_reference']], ['label' => 'Email', 'new' => rh_ai_email_labels()[$type]], ['label' => 'To', 'new' => rh_ai_mask_email((string)$b['guest_email'])]];
    $card = rh_ai_card_base('Send guest email', 'Sends the hotel\'s own email template, the same as Resend email on Bookings.', $rows, 'Send email');
    return ['card' => $card, 'steps' => [rh_ai_step('bookings.php', [['action', 'resend_email'], ['booking_id', (string)(int)$b['id']], ['email_type', $type]])], 'fp' => [], 'facts' => rh_ai_bk_facts($b) + ['email' => $type]];
}

function rh_ai_pv_send_invoice(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    if (!filter_var((string)$b['guest_email'], FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'This booking has no valid guest email.'];
    }
    $rows = [['label' => 'Booking', 'new' => (string)$b['booking_reference']], ['label' => 'Email', 'new' => 'Invoice'], ['label' => 'To', 'new' => rh_ai_mask_email((string)$b['guest_email'])]];
    $card = rh_ai_card_base('Send invoice', 'Emails the booking\'s invoice, the same as Send invoice on Bookings. The hotel gets hidden copies at the addresses under "Hotel copies of invoices, statements and credit notes" in ' . rh_ai_settings_screen() . ' > Email Configuration; the guest does not see them.', $rows, 'Send invoice');
    return ['card' => $card, 'steps' => [rh_ai_step('bookings.php', [['action', 'send_invoice_email'], ['booking_id', (string)(int)$b['id']]])], 'fp' => [], 'facts' => rh_ai_bk_facts($b)];
}

function rh_ai_pv_whatsapp(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    $rows = [['label' => 'Booking', 'new' => (string)$b['booking_reference']], ['label' => 'To', 'new' => rh_ai_mask_phone((string)$b['guest_phone'])]];
    $card = rh_ai_card_base('WhatsApp the guest', 'WhatsApp messages are sent from the booking screen (Invoices section). This opens it.', $rows, '',
        ['handoff' => ['label' => 'Open booking', 'url' => 'booking-details.php?id=' . (int)$b['id']]]);
    return ['card' => $card, 'steps' => [], 'fp' => [], 'facts' => rh_ai_bk_facts($b) + ['handoff' => 'booking screen']];
}

// ── Cards: store, show ───────────────────────────────────────────────────────

// ── Phase 4c: draft replies (reviews, website enquiries) ─────────────────────

/** First name for a greeting (local only: the card, never the model). */
function rh_ai_first_name(string $name): string
{
    $n = trim((string)preg_replace('/\s+/', ' ', $name));
    $first = $n === '' ? '' : explode(' ', $n)[0];
    return $first !== '' ? $first : 'there';
}

function rh_ai_pv_reply_review(PDO $db, array $user, array $a): array
{
    $st = $db->prepare("SELECT id, guest_name, guest_email, rating, title, comment, status FROM reviews WHERE id = ?");
    $st->execute([(int)$a['review_id']]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return ['error' => 'I can\'t find that review.'];
    }
    $hotel = function_exists('getSetting') ? (string)getSetting('site_name', 'Hotel') : 'Hotel';
    $first = rh_ai_first_name((string)$r['guest_name']);
    $rating = (int)$r['rating'];
    $draft = trim((string)($a['reply'] ?? ''));
    if ($draft === '') {
        $draft = $rating >= 4
            ? "Dear $first, thank you for staying with us and for your kind review. We are glad you enjoyed your time at $hotel and we look forward to welcoming you back."
            : "Dear $first, thank you for your review and for telling us honestly about your stay. We are sorry it fell short and we are looking into what you raised. We would be glad to welcome you back to $hotel.";
    }
    $n = mb_strlen($draft);
    $hasEmail = filter_var((string)$r['guest_email'], FILTER_VALIDATE_EMAIL) !== false;
    $ev = $a['email_guest'] ?? false;
    $email = $hasEmail && ($ev === true || $ev === 1 || $ev === '1' || $ev === 'true');
    $cnt = $db->prepare("SELECT COUNT(*) FROM review_responses WHERE review_id = ?");
    $cnt->execute([(int)$r['id']]);
    $replies = (int)$cnt->fetchColumn();
    $rows = [['label' => 'Guest', 'new' => (string)$r['guest_name']], ['label' => 'Rating', 'new' => $rating . ' / 5'],
        ['label' => 'Their review', 'new' => mb_substr(trim((string)$r['title'] . '. ' . (string)$r['comment']), 0, 220)],
        ['label' => 'Shown', 'new' => (string)$r['status'] === 'approved' ? 'Under the review on the website' : 'Under the review once it is published']];
    $opt = ['fields' => [['name' => 'reply', 'label' => 'Your reply (edit before confirming)', 'type' => 'textarea', 'value' => $draft, 'required' => true, 'max' => 5000]]];
    if ($hasEmail) {
        $opt['choices'] = [['name' => 'email_guest', 'label' => 'Email it to the guest too', 'value' => $email ? '1' : '0', 'options' => [['0', 'No - website only'], ['1', 'Yes - also email the guest']]]];
    }
    if ($replies > 0) {
        $opt['warn'] = ['This review already has ' . $replies . ' reply(ies). This adds another.'];
    }
    $card = rh_ai_card_base('Reply to review', 'A draft written for you. Read and edit it; Confirm posts it the same way as Reply on the Reviews screen.', $rows, 'Post reply', $opt);
    $fp = ['review' => (int)$r['id'], 'replies' => $replies];
    if ($n < 10) {
        $card['notes'][] = 'A reply needs at least 10 characters.';
        return ['card' => $card, 'steps' => [], 'incomplete' => true, 'fp' => $fp, 'facts' => ['review_id' => (int)$r['id'], 'rating' => $rating]];
    }
    if ($n > 5000) {
        return ['error' => 'The reply is longer than 5,000 characters.'];
    }
    return ['card' => $card, 'steps' => [rh_ai_step('api/review-responses.php', [['review_id', (string)(int)$r['id']], ['response', $draft], ['notify_guest', $email ? '1' : '0']])],
        'fp' => $fp, 'facts' => ['review_id' => (int)$r['id'], 'rating' => $rating, 'draft_ready' => true]];
}

function rh_ai_pv_reply_enquiry(PDO $db, array $user, array $a): array
{
    try {
        $st = $db->prepare("SELECT id, reference_number, name, email, subject, message, status FROM contact_inquiries WHERE id = ?");
        $st->execute([(int)$a['inquiry_id']]);
        $q = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $q = null;
    }
    if (!$q) {
        return ['error' => 'I can\'t find that enquiry.'];
    }
    if (!filter_var((string)$q['email'], FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'This enquiry has no valid email address, so it cannot be answered by email.'];
    }
    $hotel = function_exists('getSetting') ? (string)getSetting('site_name', 'Hotel') : 'Hotel';
    $first = rh_ai_first_name((string)$q['name']);
    $subject = trim((string)($a['subject'] ?? '')) ?: mb_substr('Re: ' . (string)$q['subject'], 0, 200);
    $draft = trim((string)($a['reply'] ?? ''));
    if ($draft === '') {
        $draft = "Dear $first,\n\nThank you for contacting $hotel.\n\nKind regards,\n" . (trim((string)($user['full_name'] ?? '')) ?: $hotel);
    }
    $rows = [['label' => 'From', 'new' => (string)$q['name']], ['label' => 'To', 'new' => rh_ai_mask_email((string)$q['email'])],
        ['label' => 'They wrote', 'new' => mb_substr(trim((string)$q['subject'] . ': ' . (string)$q['message']), 0, 220)]];
    $opt = ['fields' => [['name' => 'subject', 'label' => 'Subject', 'type' => 'text', 'value' => $subject, 'required' => true, 'max' => 255],
        ['name' => 'reply', 'label' => 'Your reply (edit before confirming)', 'type' => 'textarea', 'value' => $draft, 'required' => true, 'max' => 5000]]];
    if ((string)$q['status'] === 'replied') {
        $opt['warn'] = ['This enquiry was already answered. This sends another email.'];
    }
    $card = rh_ai_card_base('Reply to enquiry', 'A draft written for you. Read and edit it; Confirm sends it from the hotel email the same way as Reply on the Enquiries screen.', $rows, 'Send reply', $opt);
    if (mb_strlen($draft) > 5000 || mb_strlen($subject) > 255) {
        return ['error' => 'The subject must be under 255 characters and the reply under 5,000.'];
    }
    return ['card' => $card, 'steps' => [rh_ai_step('contact-inquiries.php', [['inquiry_action', 'reply_email'], ['inquiry_id', (string)(int)$q['id']], ['reply_subject', $subject], ['reply_message', $draft]])],
        'fp' => ['inquiry' => (int)$q['id']], 'facts' => ['inquiry_id' => (int)$q['id'], 'draft_ready' => true]];
}

// ── Owner 2026-10-29 ("do it all"): block / unblock dates, extend a hold, send a quotation, verify a finished job,
// gym check-in. Each is read here only; Confirm replays the screen's own button. No money moves in any of them.

/**
 * What a block covers, from plain words: "all rooms" / "the whole hotel" (every room type), a room type name, or
 * "room 12" (one room; a joined room is blocked with its partner by the Blocked Dates screen itself).
 * @return array ['scope' => all|type|room, 'room_id' => ?int (type), 'ir_id' => ?int (room), 'label'] or ['error']
 */
function rh_ai_block_target(PDO $db, string $what): array
{
    $w = trim(mb_strtolower($what));
    if ($w === '' ) {
        return ['error' => 'Say what to block: the whole hotel, a room type or a room number.'];
    }
    if (preg_match('/^(?:the )?(?:all(?: (?:the )?rooms?| room types?)?|whole hotel|entire hotel|hotel|every(?:thing| room)|all of it)$/u', $w)) {
        return ['scope' => 'all', 'room_id' => null, 'ir_id' => null, 'label' => 'The whole hotel (all room types)'];
    }
    if (preg_match('/^(?:room|rm|#)\s*([a-z0-9][a-z0-9\-]{0,9})$/u', $w, $m)) {
        $r = rh_ai_act_room($db, $m[1]);
        if (!$r) {
            return ['error' => 'No active room numbered "' . $m[1] . '".'];
        }
        $label = 'Room ' . $r['room_number'] . ' (' . $r['type_name'] . ')';
        $pair = function_exists('rh_joined_only_pair_map') ? (rh_joined_only_pair_map()[(int)$r['id']] ?? null) : null;
        if ($pair) {
            $label .= ' - a joined room: both its rooms are blocked together';
        }
        return ['scope' => 'room', 'room_id' => null, 'ir_id' => (int)$r['id'], 'label' => $label];
    }
    $t = rh_ai_find_room_type($db, trim($what));
    if (!$t) {
        return ['error' => 'No room type or room called "' . trim($what) . '".' . rh_ai_room_type_ask($db, trim($what))];
    }
    return ['scope' => 'type', 'room_id' => (int)$t['id'], 'ir_id' => null, 'label' => (string)$t['name'] . ' (the whole type)'];
}

/** Blocked rows of exactly this target between two dates (the Blocked Dates screen's own list). */
function rh_ai_block_rows(array $t, string $from, string $to): array
{
    $out = [];
    foreach (function_exists('getBlockedDates') ? (array)getBlockedDates(null, $from, $to) : [] as $r) {
        $scope = (string)($r['block_scope'] ?? 'type');
        $hit = ($t['scope'] === 'all' && $scope === 'type' && ($r['room_id'] === null || (string)$r['room_id'] === ''))
            || ($t['scope'] === 'type' && $scope === 'type' && (int)$r['room_id'] === (int)$t['room_id'])
            || ($t['scope'] === 'room' && $scope === 'individual' && (int)$r['individual_room_id'] === (int)$t['ir_id']);
        if ($hit) {
            $out[] = $r;
        }
    }
    return $out;
}

/** Each date from $from to $to (both included), today or later, at most 366 (the screen's own limit). */
function rh_ai_block_days(string $from, string $to): array
{
    $out = [];
    for ($d = $from; $d <= $to && count($out) < 366; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        $out[] = $d;
    }
    return $out;
}

/** "Fri 5 Dec 2026" or "Fri 5 Dec to Sun 7 Dec 2026 (3 dates)". */
function rh_ai_block_span_text(array $dates): string
{
    if (!$dates) {
        return '-';
    }
    $a = $dates[0];
    $b = $dates[count($dates) - 1];
    return $a === $b ? rh_ai_fmt_date($a) : date('D j M', strtotime($a)) . ' to ' . rh_ai_fmt_date($b) . ' (' . count($dates) . ' dates)';
}

function rh_ai_block_dates_check(PDO $db, array $a): array
{
    $t = rh_ai_block_target($db, (string)($a['what'] ?? ''));
    if (!empty($t['error'])) {
        return $t;
    }
    $from = (string)$a['from'];
    $to = (string)($a['to'] ?? '') !== '' ? (string)$a['to'] : $from;
    if ($to < $from) {
        return ['error' => 'The last date is before the first date.'];
    }
    if ((strtotime($to) - strtotime($from)) / 86400 > 365) {
        return ['error' => 'At most 366 dates at a time, as on the Blocked Dates screen.'];
    }
    return ['t' => $t, 'from' => $from, 'to' => $to];
}

function rh_ai_pv_block_dates(PDO $db, array $user, array $a): array
{
    $c = rh_ai_block_dates_check($db, $a);
    if (!empty($c['error'])) {
        return $c;
    }
    [$t, $from, $to] = [$c['t'], $c['from'], $c['to']];
    if ($from < date('Y-m-d')) {
        return ['error' => 'A date in the past cannot be blocked: choose today or later.'];
    }
    $have = [];
    foreach (rh_ai_block_rows($t, $from, $to) as $r) {
        $have[substr((string)$r['block_date'], 0, 10)] = true;
    }
    $dates = array_values(array_filter(rh_ai_block_days($from, $to), static fn($d) => !isset($have[$d])));
    if (!$dates) {
        return ['error' => $t['label'] . ' is already blocked on ' . rh_ai_block_span_text(rh_ai_block_days($from, $to)) . '.'];
    }
    $type = (string)($a['type'] ?? 'manual');
    $reason = trim((string)($a['reason'] ?? ''));
    // The screen's save skips booked nights (and on a room-type / All-rooms night with bookings blocks only the free
    // rooms, one by one): the same check, read only, so the card says what will happen and the verify checks exactly
    // what the save is allowed to write (GRID_UNIFY_PLAN Phase 2).
    require_once __DIR__ . '/../block-save.php';
    if ($t['scope'] === 'room') {
        $ids = rh_block_room_ids((string)$t['ir_id']);
        sort($ids);
        $tgt = ['scope' => 'room', 'id' => $ids[0] ?? (int)$t['ir_id'], 'room_ids' => $ids ?: [(int)$t['ir_id']],
            'type_id' => (int)$db->query('SELECT room_type_id FROM individual_rooms WHERE id = ' . (int)$t['ir_id'])->fetchColumn(), 'label' => rh_block_label($db, null, $ids ?: [(int)$t['ir_id']]), 'dates' => $dates];
    } else {
        $tgt = ['scope' => $t['scope'], 'id' => $t['scope'] === 'type' ? (int)$t['room_id'] : null, 'room_ids' => [], 'type_id' => $t['scope'] === 'type' ? (int)$t['room_id'] : null,
            'label' => $t['scope'] === 'type' ? rh_block_label($db, (int)$t['room_id']) : 'All rooms', 'dates' => $dates];
    }
    $res = rh_room_nights_clash($db, [rh_block_clash_target($tgt)], ['advisory' => true, 'convert' => true]);
    $sum = rh_block_clash_summary([$tgt], $res);
    $pn = rh_block_preview_note($sum);
    if (!$pn['can_block']) {
        return ['error' => $pn['note'] . ' Move those bookings first, or block single free rooms.'];
    }
    $freeDates = array_values($sum['free'][$tgt['label']] ?? []);
    $singles = []; // [room id, night] the save blocks one by one (room type / All rooms on a night with bookings)
    foreach ($res['targets'][0]['singles'] ?? [] as $n => $units) {
        foreach ($units as $u) {
            foreach ($u['room_ids'] as $rid) {
                $singles[] = [(int)$rid, (string)$n];
            }
        }
    }
    $skipCount = $pn['skip_nights'];
    $labels = ['manual' => 'Manual block', 'maintenance' => 'Maintenance', 'event' => 'Event', 'full' => 'Fully booked'];
    $rows = [['label' => 'Close for sale', 'new' => $t['label'], 'tone' => 'danger'], ['label' => 'Dates', 'new' => rh_ai_block_span_text($dates)], ['label' => 'Type of block', 'new' => $labels[$type] ?? $type]];
    if (count($have) > 0) {
        $rows[] = ['label' => 'Already blocked', 'new' => count($have) . ' of those dates (left as they are)'];
    }
    if ($skipCount > 0 || $pn['single_nights'] > 0) {
        $rows[] = ['label' => 'Booked nights', 'new' => ($skipCount > 0 ? $skipCount . ' skipped (stay open)' : '') . ($skipCount > 0 && $pn['single_nights'] > 0 ? '; ' : '')
            . ($pn['single_nights'] > 0 ? $pn['single_nights'] . ' with only the free rooms blocked' : '')];
    }
    $card = rh_ai_card_base('Block dates', 'Closes these dates for sale, the same as Block dates on the Blocked Dates screen. A night a booking sleeps on is never blocked over: it is skipped and listed.', $rows, 'Block dates', [
        'danger' => true, 'fields' => [['name' => 'reason', 'label' => 'Note (optional)', 'type' => 'text', 'value' => $reason, 'required' => false, 'max' => 200]],
    ]);
    if ($sum['bookings']) {
        $card['warn'][] = $pn['note'];
    }
    $f = [['action', 'block_multiple'], ['block_scope', $t['scope'] === 'room' ? 'individual' : 'type'], ['dates', json_encode($dates)], ['block_type', $type], ['reason', $reason]];
    $f[] = $t['scope'] === 'room' ? ['individual_room_id', (string)$t['ir_id']] : ['room_id', $t['scope'] === 'type' ? (string)$t['room_id'] : ''];
    return ['card' => $card, 'steps' => [rh_ai_step('blocked-dates.php', $f)], 'fp' => [implode(',', $dates), count($sum['bookings']), $skipCount],
        'facts' => ['what' => $t['label'], 'dates' => $dates, 'bookings_on_those_nights' => count($sum['bookings']), 'booked_nights_skipped' => $skipCount],
        'block' => $t + ['dates' => $freeDates, 'singles' => $singles]];
}

function rh_ai_pv_unblock_dates(PDO $db, array $user, array $a): array
{
    $c = rh_ai_block_dates_check($db, $a);
    if (!empty($c['error'])) {
        return $c;
    }
    [$t, $from, $to] = [$c['t'], $c['from'], $c['to']];
    $rows0 = rh_ai_block_rows($t, $from, $to);
    if (!$rows0) {
        return ['error' => $t['label'] . ' has no blocked dates on ' . rh_ai_block_span_text(rh_ai_block_days($from, $to)) . '.'];
    }
    $tokens = [];
    $dates = [];
    foreach ($rows0 as $r) {
        $tokens[] = ((string)$r['block_scope'] === 'individual' ? 'individual' : 'type') . '-' . (int)$r['id'];
        $dates[] = substr((string)$r['block_date'], 0, 10);
    }
    sort($dates);
    $rows = [['label' => 'Open for sale again', 'new' => $t['label']], ['label' => 'Blocked dates opened', 'new' => count($dates) === 1 ? rh_ai_fmt_date($dates[0]) : count($dates) . ' (' . date('D j M', strtotime($dates[0])) . ' to ' . rh_ai_fmt_date($dates[count($dates) - 1]) . ')']];
    $notes = array_values(array_unique(array_filter(array_map(static fn($r) => trim((string)($r['reason'] ?? '')), $rows0))));
    if ($notes) {
        $rows[] = ['label' => 'Their notes', 'new' => mb_substr(implode('; ', $notes), 0, 200)];
    }
    $card = rh_ai_card_base('Unblock dates', 'Opens these dates for sale again, the same as Unblock on the Blocked Dates screen.', $rows, 'Unblock dates');
    $f = [['action', 'bulk_unblock']];
    foreach ($tokens as $tk) {
        $f[] = ['bulk_ids[]', $tk];
    }
    return ['card' => $card, 'steps' => [rh_ai_step('blocked-dates.php', $f)], 'fp' => [implode(',', $tokens)], 'facts' => ['what' => $t['label'], 'dates' => $dates], 'block' => $t + ['tokens' => $tokens]];
}

/** The tentative hold of one booking, or an error line. */
function rh_ai_pv_extend_hold(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    if ((string)$b['status'] !== 'tentative' || (int)($b['is_tentative'] ?? 0) !== 1) {
        return ['error' => 'Only a tentative hold can be extended; this booking is ' . str_replace('-', ' ', (string)$b['status']) . '.'];
    }
    $hours = max(1, min(168, (int)($a['hours'] ?? rh_ai_num('ai_hold_extend_hours'))));
    $old = (string)($b['tentative_expires_at'] ?? '');
    $base = max(time(), (int)strtotime($old));
    $new = date('Y-m-d H:i:s', $base + $hours * 3600);
    $rows = rh_ai_bk_rows($b);
    $rows[] = ['label' => 'Hold ends', 'old' => $old !== '' ? date('D j M Y, H:i', strtotime($old)) : 'not set', 'new' => date('D j M Y, H:i', strtotime($new))];
    $opts = array_values(array_unique(array_merge([12, 24, 48, 72], [$hours]))); // the Extend hold buttons on Tentative Bookings
    sort($opts);
    $card = rh_ai_card_base('Extend hold', 'Gives the hold more time, the same as Extend hold on Tentative Bookings. The reminder email can go again before the new time.', $rows, 'Extend hold', [
        'choices' => [['name' => 'hours', 'label' => 'Extra time', 'value' => (string)$hours, 'options' => array_map(static fn($h) => [(string)$h, '+' . $h . ' hours'], $opts)]],
    ]);
    return ['card' => $card, 'steps' => [rh_ai_step('api/tentative-actions.php', [['action', 'extend'], ['booking_id', (string)(int)$b['id']], ['hours', (string)$hours]], '', true)],
        'fp' => [$old], 'facts' => rh_ai_bk_facts($b) + ['hold_ends' => $old, 'new_hold_ends' => $new], 'old_expiry' => $old];
}

function rh_ai_pv_send_quotation(PDO $db, array $user, array $a): array
{
    $b = rh_ai_act_booking($db, $a);
    if (!empty($b['error'])) {
        return $b;
    }
    if (!in_array((string)$b['status'], ['pending', 'tentative', 'confirmed'], true)) {
        return ['error' => 'A quotation is only sent for a pending, tentative or confirmed booking; this one is ' . str_replace('-', ' ', (string)$b['status']) . '.'];
    }
    if ((string)$b['check_in_date'] < date('Y-m-d')) {
        return ['error' => 'The stay has already started, so a quotation is not sent (the booking screen offers it only before arrival).'];
    }
    $f = rh_ai_folio((int)$b['id']);
    if ((float)($f['paid'] ?? 0) > BALANCE_TOLERANCE) {
        return ['error' => 'Money has been paid on this booking, so a quotation is not sent (the booking screen offers it only before any payment). Send the invoice instead.'];
    }
    if (!function_exists('bookingAllowsAction') && is_file(dirname(__DIR__, 2) . '/admin/includes/booking-lifecycle.php')) {
        require_once dirname(__DIR__, 2) . '/admin/includes/booking-lifecycle.php';
    }
    if (function_exists('bookingAllowsAction')) {
        $lc = bookingAllowsAction($b, 'send_quotation');
        if (empty($lc['allowed'])) {
            return ['error' => (string)$lc['reason']];
        }
    }
    if (!filter_var((string)$b['guest_email'], FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'This booking has no valid guest email.'];
    }
    $days = max(1, min(90, (int)($a['valid_days'] ?? rh_ai_num('ai_quote_valid_days'))));
    $notes = trim((string)($a['notes'] ?? ''));
    if (!function_exists('rh_doc_stay_lines')) {
        require_once dirname(__DIR__) . '/pricing.php';
    }
    $total = function_exists('rh_doc_stay_lines') ? round((float)rh_doc_stay_lines($b)['total'], 2) : round((float)($f['total'] ?? 0), 2);
    $rows = rh_ai_bk_rows($b);
    $rows[] = ['label' => 'Quoted total', 'new' => rh_ai_fmt_money($total), 'tone' => 'money'];
    $quoteRate = function_exists('rh_booked_stay_split') ? rh_booked_rate_line($b) : ['ok' => false]; // owner 2026-11-09: booked rate × nights
    if (!empty($quoteRate['ok']) && abs((float)$quoteRate['total'] - $total) <= BALANCE_TOLERANCE) {
        $rows[] = ['label' => 'Booked rate × nights', 'new' => (string)$quoteRate['text']];
    }
    $rows[] = ['label' => 'Valid for', 'new' => $days . ' day' . ($days === 1 ? '' : 's') . ' (until ' . rh_ai_fmt_date(date('Y-m-d', strtotime('+' . $days . ' days'))) . ')'];
    $rows[] = ['label' => 'To', 'new' => rh_ai_mask_email((string)$b['guest_email'])];
    $opts = array_values(array_unique([3, 7, 14, 30, $days]));
    sort($opts);
    $card = rh_ai_card_base('Send quotation', 'Emails the hotel\'s quotation (PDF) for this stay, the same as Send quotation on Tentative Bookings. It is kept in Quotations.', $rows, 'Send quotation', [
        'fields' => [['name' => 'notes', 'label' => 'Note on the quotation (optional)', 'type' => 'text', 'value' => $notes, 'required' => false, 'max' => 500]],
        'choices' => [['name' => 'valid_days', 'label' => 'Valid for', 'value' => (string)$days, 'options' => array_map(static fn($d) => [(string)$d, $d . ' days'], $opts)]],
    ]);
    return ['card' => $card, 'steps' => [rh_ai_step('api/send-quotation.php', [['booking_id', (string)(int)$b['id']], ['valid_days', (string)$days], ['quotation_notes', $notes]], '', true)],
        'fp' => [(string)$b['status'], $total], 'facts' => rh_ai_bk_facts($b) + ['quoted_total' => $total, 'valid_days' => $days], 'quote_booking' => (int)$b['id']];
}

/** A finished, not yet verified job of one room on one board: the board's own Verify button. */
function rh_ai_pv_job_verify(PDO $db, array $a, string $board): array
{
    $r = rh_ai_act_room($db, (string)$a['room']);
    if (!$r) {
        return ['error' => 'No active room numbered "' . $a['room'] . '".'];
    }
    $hk = $board === 'housekeeping';
    try {
        $st = $db->prepare($hk
            ? "SELECT id, assignment_type AS title, completed_at FROM housekeeping_assignments WHERE individual_room_id = ? AND status = 'completed' AND verified_at IS NULL ORDER BY completed_at DESC, id DESC LIMIT 10"
            : "SELECT id, title, completed_at FROM room_maintenance_schedules WHERE individual_room_id = ? AND status = 'completed' AND verified_at IS NULL ORDER BY completed_at DESC, id DESC LIMIT 10");
        $st->execute([(int)$r['id']]);
        $jobs = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return ['error' => 'Verifying jobs is not set up on this system yet (the ' . ($hk ? 'Housekeeping' : 'Room Maintenance') . ' screen says what is missing).'];
    }
    if (!$jobs) {
        return ['error' => 'Room ' . $r['room_number'] . ' has no finished ' . ($hk ? 'housekeeping' : 'maintenance') . ' job waiting to be verified.'];
    }
    $chosen = (int)($a['job_id'] ?? 0);
    $job = null;
    foreach ($jobs as $j) {
        if ((int)$j['id'] === $chosen) {
            $job = $j;
        }
    }
    if ($chosen > 0 && $job === null) {
        return ['error' => 'That job is not waiting to be verified on room ' . $r['room_number'] . '.'];
    }
    $job = $job ?? $jobs[0];
    $label = static fn(array $j): string => ucfirst(str_replace('_', ' ', (string)$j['title'])) . (!empty($j['completed_at']) ? ' (done ' . date('j M H:i', strtotime((string)$j['completed_at'])) . ')' : '');
    $rows = [['label' => 'Room', 'new' => 'Room ' . $r['room_number'] . ' (' . $r['type_name'] . ')'], ['label' => 'Job', 'new' => $label($job)], ['label' => 'Status', 'old' => 'Done', 'new' => 'Verified']];
    $card = rh_ai_card_base($hk ? 'Verify housekeeping job' : 'Verify maintenance job', 'Signs the job off, the same as Verify on ' . ($hk ? 'Housekeeping' : 'Room Maintenance') . '; the room\'s state follows as it does there.', $rows, 'Verify job');
    if (count($jobs) > 1) {
        $card['choices'][] = ['name' => 'job_id', 'label' => 'Which job', 'value' => (string)(int)$job['id'], 'options' => array_map(static fn($j) => [(string)(int)$j['id'], $label($j)], $jobs)];
    }
    if (!$hk) {
        $card['notes'][] = 'Once verified, room ' . $r['room_number'] . ' can go back on sale (as when you verify on Room Maintenance).';
    }
    return ['card' => $card, 'steps' => [rh_ai_step($hk ? 'housekeeping.php' : 'room-maintenance.php', [['action', $hk ? 'verify_assignment' : 'verify_schedule'], ['id', (string)(int)$job['id']]])],
        'fp' => array_map(static fn($j) => (int)$j['id'], $jobs), 'facts' => ['room' => $r['room_number'], 'job' => (string)$job['title']], 'job_id' => (int)$job['id'], 'job_board' => $board];
}

function rh_ai_pv_housekeeping_verify(PDO $db, array $user, array $a): array
{
    return rh_ai_pv_job_verify($db, $a, 'housekeeping');
}

function rh_ai_pv_maintenance_verify(PDO $db, array $user, array $a): array
{
    return rh_ai_pv_job_verify($db, $a, 'maintenance');
}

/**
 * One gym member by member number or name (exact, else the shared close-match rule): ['member' => row, 'read_as' => bool]
 * or ['error'] (several, none, or "Do you mean ...?").
 */
function rh_ai_gym_member(PDO $db, string $q): array
{
    $q = trim((string)preg_replace('/^(?:member|no\.?|number|#)\s*/iu', '', trim($q)));
    if ($q === '') {
        return ['error' => 'Which member? Give their name or member number.'];
    }
    $cols = "id, member_number, full_name, membership_type, start_date, expiry_date, status";
    try {
        $st = $db->prepare("SELECT $cols FROM gym_members WHERE member_number = ? LIMIT 1");
        $st->execute([$q]);
        if ($m = $st->fetch(PDO::FETCH_ASSOC)) {
            return ['member' => $m, 'read_as' => false];
        }
        $st = $db->prepare("SELECT $cols FROM gym_members WHERE LOWER(TRIM(full_name)) = LOWER(?) ORDER BY (status = 'active') DESC, id DESC LIMIT " . (rh_ai_num('ai_lookup_matches') + 1));
        $st->execute([$q]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) === 1) {
            return ['member' => $rows[0], 'read_as' => false];
        }
        if (count($rows) > 1) {
            return ['error' => count($rows) . ' members have that name: give the member number (' . implode(', ', array_map(static fn($r) => (string)$r['member_number'], $rows)) . ').', 'options' => array_map(static fn($r) => (string)$r['member_number'], $rows), 'by_number' => true];
        }
        $fz = rh_ai_fuzzy_from_table($db, $q, 'gym_members', 'full_name');
    } catch (Throwable $e) {
        return ['error' => 'The gym members could not be read just now.'];
    }
    if (!empty($fz['clear'])) {
        $st = $db->prepare("SELECT $cols FROM gym_members WHERE full_name = ? ORDER BY (status = 'active') DESC, id DESC LIMIT 1");
        $st->execute([(string)$fz['clear']]);
        if ($m = $st->fetch(PDO::FETCH_ASSOC)) {
            return ['member' => $m, 'read_as' => true];
        }
    }
    if (!empty($fz['options'])) {
        return ['error' => 'No gym member has exactly that name; there are close ones - check the spelling or give the member number.', 'options' => array_values((array)$fz['options'])];
    }
    return ['error' => 'No gym member matches that name or number - check the spelling, or give the member number.'];
}

function rh_ai_pv_gym_checkin(PDO $db, array $user, array $a): array
{
    $g = rh_ai_gym_member($db, (string)$a['member']);
    if (!empty($g['error'])) {
        return ['error' => $g['error']];
    }
    $m = $g['member'];
    $today = date('Y-m-d');
    $st = $db->prepare("SELECT id, checked_in_at FROM gym_attendance WHERE member_id = ? AND checked_out_at IS NULL ORDER BY checked_in_at DESC LIMIT 1");
    $st->execute([(int)$m['id']]);
    if ($open = $st->fetch(PDO::FETCH_ASSOC)) {
        return ['error' => 'This member is already checked in (since ' . date('H:i', strtotime((string)$open['checked_in_at'])) . '). Checking out is done on Gym Check-in.'];
    }
    // The same rules the scan applies (admin/includes/gym-checkin-lib.php), read only
    $expired = !empty($m['expiry_date']) && (string)$m['expiry_date'] < $today;
    $notStarted = !empty($m['start_date']) && (string)$m['start_date'] > $today;
    if ((string)$m['status'] !== 'active' || $expired || $notStarted) {
        $why = $expired ? 'membership expired ' . date('M j, Y', strtotime((string)$m['expiry_date'])) : ($notStarted ? 'membership starts ' . date('M j, Y', strtotime((string)$m['start_date'])) : 'membership is ' . $m['status']);
        return ['error' => 'This member cannot check in - ' . $why . '.'];
    }
    $md = function_exists('getSetting') ? (int)getSetting('gym_max_daily_visits', 2) : 2;
    $maxDaily = $md >= 1 && $md <= 10 ? $md : 2;
    $st = $db->prepare("SELECT COUNT(*) FROM gym_attendance WHERE member_id = ? AND checked_in_at >= CURDATE()");
    $st->execute([(int)$m['id']]);
    $visits = (int)$st->fetchColumn();
    if ($visits >= $maxDaily) {
        return ['error' => 'This member has already visited ' . $visits . ' times today (the daily limit). A manager can let them in on Gym Check-in after checking it is them.'];
    }
    $rows = [['label' => 'Member', 'new' => $m['full_name'] . ' (' . $m['member_number'] . ')'], ['label' => 'Membership', 'new' => trim((string)$m['membership_type']) !== '' ? (string)$m['membership_type'] : 'Active'],
        ['label' => 'Expires', 'new' => !empty($m['expiry_date']) ? rh_ai_fmt_date((string)$m['expiry_date']) : 'No end date'], ['label' => 'Visits today', 'new' => $visits . ' of ' . $maxDaily]];
    $card = rh_ai_card_base('Gym check-in', 'Checks the member in, the same as a manual entry on Gym Check-in.', $rows, 'Check in');
    if (!empty($g['read_as'])) {
        $card['notes'][] = 'Taken as the closest name on file: check it is the right person.';
    }
    return ['card' => $card, 'steps' => [rh_ai_step('api/gym-checkin.php', [['action', 'scan'], ['code', (string)$m['member_number']], ['method', 'manual']])],
        'fp' => [0, $visits], 'facts' => ['guest' => (string)$m['full_name'], 'visits_today' => $visits], 'member_id' => (int)$m['id']];
}

/** Run an action's preview with validated args. */
function rh_ai_action_preview(PDO $db, array $user, string $key, array $args): array
{
    $def = rh_ai_action_registry()[$key];
    try {
        return (array)call_user_func($def['preview'], $db, $user, $args);
    } catch (Throwable $e) {
        error_log('Assistant action preview ' . $key . ' failed: ' . $e->getMessage());
        return ['error' => 'That could not be prepared just now.'];
    }
}

/**
 * Propose an action: permission + module re-check, tokens resolved, arguments validated, read-only preview,
 * ONE ai_actions row (proposed, 15 minutes, fresh client_uuid). Nothing else is written.
 * @return array{ok:bool, error:string, card:?array, json:string}
 */
function rh_ai_propose(PDO $db, array $user, int $conv, string $key, array $args, bool $fromModel = true): array
{
    $fail = static function (string $msg) {
        return ['ok' => false, 'error' => $msg, 'card' => null, 'json' => rh_ai_compact_json(['error' => $msg])];
    };
    $reg = rh_ai_action_registry();
    if (!isset($reg[$key])) {
        return $fail('There is no such action.');
    }
    $problem = rh_ai_action_problem($user, $key);
    if ($problem !== '') {
        return $fail($problem);
    }
    if ($fromModel) {
        $args = rh_ai_vault_resolve_args($db, $conv, $args);
    }
    if (rh_ai_vault_unresolved_in($args)) { // a name cleared at sign-out: never act on "(guest)" or a raw token (owner 2026-11-11)
        return $fail(rh_ai_vault_unresolved_msg());
    }
    [$ok, $clean] = rh_ai_tool_validate($reg[$key]['schema'], $args);
    if (!$ok) {
        return $fail('Arguments not valid: ' . $clean);
    }
    foreach ($args as $k => $v) { // server-side extras (never from the model: their names start with "_" or are card choices)
        if (!$fromModel && in_array($k, ['room_id', 'scope', 'reason_code', 'email_guest'], true)) {
            $clean[$k] = $v;
        }
    }
    $pv = rh_ai_action_preview($db, $user, $key, $clean);
    if (!empty($pv['error'])) {
        return $fail((string)$pv['error']);
    }
    $clean = array_merge($clean, (array)($pv['args_extra'] ?? []));
    $uuid = rh_ai_uuid4();
    $db->prepare("INSERT INTO ai_actions (conversation_id, user_id, action_key, params_json, preview_json, status, client_uuid, expires_at)
                  VALUES (?, ?, ?, ?, ?, 'proposed', ?, DATE_ADD(NOW(), INTERVAL " . (int)RH_AI_CARD_MINUTES . " MINUTE))")
        ->execute([$conv, (int)$user['id'], $key, json_encode(['args' => $clean], JSON_UNESCAPED_UNICODE), json_encode($pv, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), $uuid]);
    $id = (int)$db->lastInsertId();
    $card = rh_ai_card_public($db, $id);
    $forModel = rh_ai_vault_protect($db, $conv, (array)($pv['facts'] ?? []));
    $forModel = ['card_id' => $id, 'card' => $reg[$key]['label'], 'waiting_for' => !empty($pv['card']['handoff']) ? 'the person to open the screen the card links to' : 'the person to check the card and tap Confirm (nothing has changed yet)'] + $forModel;
    return ['ok' => true, 'error' => '', 'card' => $card, 'json' => rh_ai_compact_json($forModel)];
}

/** One card as the panel shows it (real values: local only, never sent to a provider). */
function rh_ai_card_public(PDO $db, int $id, ?array $row = null): ?array
{
    if ($row === null) {
        $st = $db->prepare("SELECT *, (expires_at < NOW()) AS is_past FROM ai_actions WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$row) {
        return null;
    }
    $pv = json_decode((string)$row['preview_json'], true) ?: [];
    $res = json_decode((string)$row['result_json'], true) ?: [];
    $status = (string)$row['status'];
    if ($status === 'proposed' && !empty($row['is_past'])) {
        $status = 'expired';
    }
    $c = (array)($pv['card'] ?? []);
    if (!empty($c['handoff']) && $status === 'proposed') {
        $status = 'handoff';
    }
    return [
        'id' => (int)$row['id'], 'key' => (string)$row['action_key'], 'status' => $status,
        'title' => (string)($c['title'] ?? ''), 'help' => (string)($c['help'] ?? ''), 'rows' => (array)($c['rows'] ?? []), 'warn' => (array)($c['warn'] ?? []),
        'notes' => (array)($c['notes'] ?? []), 'confirm' => (string)($c['confirm'] ?? ''), 'danger' => !empty($c['danger']), 'handoff' => $c['handoff'] ?? ($res['handoff'] ?? null),
        'fields' => (array)($c['fields'] ?? []), 'choices' => (array)($c['choices'] ?? []), 'incomplete' => !empty($pv['incomplete']),
        'message' => (string)($res['message'] ?? ''), 'expires_at' => (string)$row['expires_at'],
        'password' => rh_ai_card_risky((string)$row['action_key'], (array)(json_decode((string)$row['params_json'], true)['args'] ?? [])),
    ];
}

/** Cards of one conversation by id (for history), real values restored. */
function rh_ai_cards_for(PDO $db, int $conv, array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return [];
    }
    $st = $db->prepare("SELECT *, (expires_at < NOW()) AS is_past FROM ai_actions WHERE conversation_id = ? AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY id");
    $st->execute(array_merge([$conv], $ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = rh_ai_card_public($db, (int)$r['id'], $r);
    }
    return $out;
}

/** Load one card row of this person, optionally locked. */
function rh_ai_card_row(PDO $db, int $uid, int $id, bool $lock = false): ?array
{
    $st = $db->prepare("SELECT *, (expires_at < NOW()) AS is_past FROM ai_actions WHERE id = ? AND user_id = ?" . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$id, $uid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// ── Confirm, report, cancel ──────────────────────────────────────────────────

/**
 * Confirm a card (single use, row lock): owner, still proposed, not expired, permission still held, preview
 * re-run with the person's edits; a changed price / availability gives a NEW card. Returns the replay steps.
 * @return array{success:bool, error?:string, changed?:bool, card?:array, steps?:array, card_id?:int}
 */
function rh_ai_confirm(PDO $db, array $user, int $id, array $edits = [], string $password = ''): array
{
    $uid = (int)$user['id'];
    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    $done = static function (array $r) use ($db, $own): array {
        if ($own && $db->inTransaction()) {
            $db->commit();
        }
        return $r;
    };
    try {
        $row = rh_ai_card_row($db, $uid, $id, true);
        if (!$row) {
            return $done(['success' => false, 'error' => 'That card was not found.']);
        }
        if ((string)$row['status'] !== 'proposed') {
            return $done(['success' => false, 'error' => 'This card has already been used or cancelled.', 'card' => rh_ai_card_public($db, $id)]);
        }
        if (!empty($row['is_past'])) {
            $db->prepare("UPDATE ai_actions SET status = 'expired' WHERE id = ?")->execute([$id]);
            return $done(['success' => false, 'error' => 'This card has expired. Ask again for a fresh one.', 'card' => rh_ai_card_public($db, $id)]);
        }
        $key = (string)$row['action_key'];
        $problem = rh_ai_action_problem($user, $key);
        if ($problem !== '') {
            return $done(['success' => false, 'error' => $problem]);
        }
        $old = json_decode((string)$row['preview_json'], true) ?: [];
        if (!empty($old['card']['handoff'])) {
            return $done(['success' => false, 'error' => 'This one is finished on the screen: use the button on the card.']);
        }
        $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
        $editable = [];
        foreach (array_merge((array)($old['card']['fields'] ?? []), (array)($old['card']['choices'] ?? [])) as $f) {
            $editable[(string)$f['name']] = $f;
        }
        foreach ($edits as $k => $v) {
            if (isset($editable[$k]) && is_scalar($v)) {
                $v = mb_substr(trim((string)$v), 0, max(1, min(5000, (int)($editable[$k]['max'] ?? 500))));
                if (!empty($editable[$k]['options']) && !in_array($v, array_map(static fn($o) => (string)$o[0], $editable[$k]['options']), true)) {
                    continue;
                }
                $args[$k] = $v;
            }
        }
        if (rh_ai_vault_unresolved_in($args)) { // never act on a name this chat no longer holds
            return $done(['success' => false, 'error' => rh_ai_vault_unresolved_msg()]);
        }
        // Phase 4c: cancel, check-out, date correction, room off sale, anything sent to a guest. Checked after the
        // card's own choices are applied, so switching "Email it to the guest too" to Yes still needs the password.
        if (rh_ai_card_risky($key, $args)) {
            $pw = rh_ai_password_check($db, $user, $password);
            if (!$pw['ok']) {
                return $done(['success' => false, 'error' => $pw['error'], 'need_password' => true, 'locked' => $pw['locked'], 'password_locked' => $pw['locked']]);
            }
        }
        $new = rh_ai_action_preview($db, $user, $key, $args);
        if (!empty($new['error'])) {
            $db->prepare("UPDATE ai_actions SET status = 'failed', result_json = ? WHERE id = ?")->execute([json_encode(['message' => 'Not done: ' . $new['error']]), $id]);
            $r = $done(['success' => false, 'error' => 'Not done: ' . $new['error'], 'card' => rh_ai_card_public($db, $id)]);
            rh_ai_audit_seal($db, $id);
            return $r;
        }
        if (!empty($new['incomplete']) || !$new['steps']) {
            return $done(['success' => false, 'error' => trim(implode(' ', (array)($new['card']['notes'] ?? []))) ?: 'Fill in the card first.']);
        }
        if (json_encode($new['fp'] ?? []) !== json_encode($old['fp'] ?? [])) {
            // Price or availability moved since the card was made: never act on the old figures.
            $db->prepare("UPDATE ai_actions SET status = 'expired', result_json = ? WHERE id = ?")->execute([json_encode(['message' => 'Replaced: the price or availability changed.']), $id]);
            $newArgs = array_merge($args, (array)($new['args_extra'] ?? []));
            if (array_key_exists('package_ack', $newArgs)) {
                // "I have told the guest" answered the old card's package list; the new card asks again (sync review 2026-12-01).
                unset($newArgs['package_ack']);
                $new = rh_ai_action_preview($db, $user, $key, $newArgs);
                if (!empty($new['error'])) {
                    $db->prepare("UPDATE ai_actions SET status = 'failed', result_json = ? WHERE id = ?")->execute([json_encode(['message' => 'Not done: ' . $new['error']]), $id]);
                    $r = $done(['success' => false, 'error' => 'Not done: ' . $new['error'], 'card' => rh_ai_card_public($db, $id)]);
                    rh_ai_audit_seal($db, $id);
                    return $r;
                }
            }
            $uuid = rh_ai_uuid4();
            $db->prepare("INSERT INTO ai_actions (conversation_id, user_id, action_key, params_json, preview_json, status, client_uuid, expires_at) VALUES (?, ?, ?, ?, ?, 'proposed', ?, DATE_ADD(NOW(), INTERVAL " . (int)RH_AI_CARD_MINUTES . " MINUTE))")
                ->execute([(int)$row['conversation_id'], $uid, $key, json_encode(['args' => $newArgs], JSON_UNESCAPED_UNICODE), json_encode($new, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), $uuid]);
            $nid = (int)$db->lastInsertId();
            $onlyRow = isset($old['fp']['row_hash'], $new['fp']['row_hash']) && $old['fp']['row_hash'] !== $new['fp']['row_hash']
                && json_encode(array_diff_key((array)$old['fp'], ['row_hash' => 1])) === json_encode(array_diff_key((array)$new['fp'], ['row_hash' => 1]));
            return $done(['success' => false, 'changed' => true, 'error' => ($onlyRow ? 'The booking was changed by someone else since this card was made.' : 'The price or availability changed since this card was made.') . ' Check the new card before confirming.',
                'card' => rh_ai_card_public($db, $id), 'new_card' => rh_ai_card_public($db, $nid)]);
        }
        $steps = $new['steps'];
        foreach ($steps as &$s) {
            foreach ($s['fields'] as &$f) {
                $f[1] = str_replace('{uuid}', (string)$row['client_uuid'], $f[1]);
            }
            unset($f);
        }
        unset($s);
        $new['args'] = $args;
        $db->prepare("UPDATE ai_actions SET status = 'confirmed', params_json = ?, preview_json = ? WHERE id = ? AND status = 'proposed'")
            ->execute([json_encode(['args' => $args, 'steps' => $steps], JSON_UNESCAPED_UNICODE), json_encode($new, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), $id]);
        $r = $done(['success' => true, 'card_id' => $id, 'steps' => $steps]);
        rh_ai_audit_seal($db, $id); // Phase 4c: tamper-evident record of what was confirmed
        return $r;
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Assistant confirm failed: ' . $e->getMessage());
        return ['success' => false, 'error' => 'That could not be confirmed just now.'];
    }
}

// Verify (after the browser reports): the database decides; the screen's own message is shown.
// Each returns true (done), false (not done) or null (no database trace: the screen's answer decides).

/** No record to check (WhatsApp hand-off): the screen's word only, recorded as "reported by the screen". */
function rh_ai_vf_json(PDO $db, array $row, array $pv): ?bool
{
    return null;
}

/**
 * The screen's own record that it did it: a Booking History row ($action) by this person on this booking since the
 * card was made. true = seen; null = no such record (the screen's word only - the record write can fail quietly,
 * so its absence never counts as "not done").
 */
function rh_ai_vf_booking_audit(PDO $db, array $row, string $action): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    $b = rh_ai_act_booking($db, $args);
    if (!empty($b['error']) || empty($b['id'])) {
        return null;
    }
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM booking_audit_log WHERE booking_id = ? AND action = ? AND performed_by = ? AND performed_at >= DATE_SUB(?, INTERVAL 5 SECOND)");
        $st->execute([(int)$b['id'], $action, (int)$row['user_id'], (string)$row['created_at']]);
        return (int)$st->fetchColumn() > 0 ? true : null;
    } catch (Throwable $e) {
        return null;
    }
}

/** Change booking: Bookings writes "modified" to Booking History once the change is saved. */
function rh_ai_vf_edit_booking(PDO $db, array $row, array $pv): ?bool
{
    return rh_ai_vf_booking_audit($db, $row, 'modified');
}

/** Send invoice: Bookings writes "email_sent" to Booking History only when the email went out. */
function rh_ai_vf_send_invoice(PDO $db, array $row, array $pv): ?bool
{
    return rh_ai_vf_booking_audit($db, $row, 'email_sent');
}

/** Send guest email: only the invoice email leaves a record; the other emails are the screen's word only. */
function rh_ai_vf_send_email(PDO $db, array $row, array $pv): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    return (string)($args['email_type'] ?? '') === 'invoice' ? rh_ai_vf_booking_audit($db, $row, 'email_sent') : null;
}

function rh_ai_vf_status(PDO $db, array $row, array $pv): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    $b = rh_ai_act_booking($db, $args);
    return empty($b['error']) && !empty($pv['expect_status']) ? (string)$b['status'] === (string)$pv['expect_status'] : null;
}

function rh_ai_vf_checkout_date(PDO $db, array $row, array $pv): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    $b = rh_ai_act_booking($db, $args);
    return empty($b['error']) ? substr((string)$b['check_out_date'], 0, 10) === (string)$args['new_checkout'] : null;
}

function rh_ai_vf_room_type(PDO $db, array $row, array $pv): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    $b = rh_ai_act_booking($db, $args);
    return empty($b['error']) && !empty($pv['new_room_id']) ? (int)$b['room_id'] === (int)$pv['new_room_id'] : null;
}

function rh_ai_vf_assign_room(PDO $db, array $row, array $pv): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    $b = rh_ai_act_booking($db, $args);
    if (!empty($b['error']) || empty($pv['room_id'])) {
        return null;
    }
    return (int)$b['individual_room_id'] === (int)$pv['room_id'] || in_array((int)$pv['room_id'], array_map('intval', getBookingRoomIds((int)$b['id'])), true);
}

function rh_ai_vf_housekeeping_job(PDO $db, array $row, array $pv): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    $st = $db->prepare("SELECT COUNT(*) FROM housekeeping_assignments WHERE individual_room_id = ? AND due_date = ? AND assignment_type = ? AND created_by = ? AND created_at >= DATE_SUB(?, INTERVAL 5 SECOND)");
    $st->execute([(int)$pv['room_id'], (string)($args['due_date'] ?? date('Y-m-d')), (string)($args['job'] ?? 'regular_cleaning'), (int)$row['user_id'], (string)$row['created_at']]);
    return (int)$st->fetchColumn() > 0;
}

function rh_ai_vf_maintenance_job(PDO $db, array $row, array $pv): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    $st = $db->prepare("SELECT COUNT(*) FROM room_maintenance_schedules WHERE individual_room_id = ? AND title = ? AND created_by = ? AND created_at >= DATE_SUB(?, INTERVAL 5 SECOND)");
    $st->execute([(int)$pv['room_id'], trim((string)$args['title']), (int)$row['user_id'], (string)$row['created_at']]);
    return (int)$st->fetchColumn() > 0;
}

/** A booking note: the note row by this person on this booking since the card was made (the screen answers with its page). */
function rh_ai_vf_booking_note(PDO $db, array $row, array $pv): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    $st = $db->prepare("SELECT COUNT(*) FROM booking_notes WHERE booking_id = ? AND created_by = ? AND note_text = ? AND created_at >= DATE_SUB(?, INTERVAL 5 SECOND)");
    $st->execute([(int)($pv['note_booking'] ?? 0), (int)$row['user_id'], trim((string)($args['note'] ?? '')), (string)$row['created_at']]);
    return (int)$st->fetchColumn() > 0;
}

/** A job started or done: the job's own status in the database (the board answers with its page, not JSON). */
function rh_ai_vf_job_progress(PDO $db, array $row, array $pv): ?bool
{
    $table = ['housekeeping' => 'housekeeping_assignments', 'maintenance' => 'room_maintenance_schedules'][(string)($pv['job_board'] ?? '')] ?? '';
    if ($table === '' || empty($pv['job_id'])) {
        return null;
    }
    $st = $db->prepare("SELECT status FROM $table WHERE id = ?");
    $st->execute([(int)$pv['job_id']]);
    $now = (string)$st->fetchColumn();
    return $now === (string)$pv['expect_job'] || ($pv['expect_job'] === 'in_progress' && $now === 'completed');
}

function rh_ai_vf_room_status(PDO $db, array $row, array $pv): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    $st = $db->prepare("SELECT status FROM individual_rooms WHERE id = ?");
    $st->execute([(int)$pv['room_id']]);
    return (string)$st->fetchColumn() === (string)$args['status'];
}

function rh_ai_vf_create_booking(PDO $db, array $row, array $pv): ?bool
{
    $st = $db->prepare("SELECT COUNT(*) FROM bookings WHERE client_uuid = ?");
    $st->execute([(string)$row['client_uuid']]);
    return (int)$st->fetchColumn() > 0;
}

/**
 * Every night the card said it would block is now blocked: the free nights on the target's own row, plus the rooms
 * blocked one by one on a room-type / All-rooms night with bookings. Booked nights were skipped by design, so they
 * are not expected (a correct partial save verifies).
 */
function rh_ai_vf_block_dates(PDO $db, array $row, array $pv): ?bool
{
    $t = (array)($pv['block'] ?? []);
    $dates = (array)($t['dates'] ?? []);
    $singles = (array)($t['singles'] ?? []);
    if (!$dates && !$singles) {
        return null;
    }
    if ($dates) {
        $have = [];
        foreach (rh_ai_block_rows($t, (string)$dates[0], (string)$dates[count($dates) - 1]) as $r) {
            $have[substr((string)$r['block_date'], 0, 10)] = true;
        }
        foreach ($dates as $d) {
            if (!isset($have[$d])) {
                return false;
            }
        }
    }
    if ($singles) {
        $st = $db->prepare('SELECT COUNT(*) FROM individual_room_blocked_dates WHERE individual_room_id = ? AND block_date = ?');
        foreach ($singles as $s) {
            $st->execute([(int)($s[0] ?? 0), (string)($s[1] ?? '')]);
            if ((int)$st->fetchColumn() === 0) {
                return false;
            }
        }
    }
    return true;
}

/** None of the card's blocked rows is left (the screen answers with its page, not JSON). */
function rh_ai_vf_unblock_dates(PDO $db, array $row, array $pv): ?bool
{
    $tokens = (array)($pv['block']['tokens'] ?? []);
    if (!$tokens) {
        return null;
    }
    foreach ($tokens as $tk) {
        [$scope, $id] = explode('-', (string)$tk, 2) + [1 => '0'];
        $st = $db->prepare($scope === 'individual' ? "SELECT COUNT(*) FROM individual_room_blocked_dates WHERE id = ?" : "SELECT COUNT(*) FROM blocked_dates WHERE id = ?");
        $st->execute([(int)$id]);
        if ((int)$st->fetchColumn() > 0) {
            return false;
        }
    }
    return true;
}

/** The hold now ends later than it did when the card was made. */
function rh_ai_vf_extend_hold(PDO $db, array $row, array $pv): ?bool
{
    $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
    $b = rh_ai_act_booking($db, $args);
    if (!empty($b['error'])) {
        return null;
    }
    return (string)$b['tentative_expires_at'] !== '' && strtotime((string)$b['tentative_expires_at']) > (int)strtotime((string)($pv['old_expiry'] ?? ''));
}

/** A quotation for the booking was recorded as sent since the card was made. */
function rh_ai_vf_send_quotation(PDO $db, array $row, array $pv): ?bool
{
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM quotations WHERE booking_id = ? AND booking_type = 'room' AND sent_at >= DATE_SUB(?, INTERVAL 5 SECOND)");
        $st->execute([(int)($pv['quote_booking'] ?? 0), (string)$row['created_at']]);
        return (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) {
        return null;
    }
}

/** The job is now verified on its board. */
function rh_ai_vf_job_verify(PDO $db, array $row, array $pv): ?bool
{
    $table = ['housekeeping' => 'housekeeping_assignments', 'maintenance' => 'room_maintenance_schedules'][(string)($pv['job_board'] ?? '')] ?? '';
    if ($table === '' || empty($pv['job_id'])) {
        return null;
    }
    try {
        $st = $db->prepare("SELECT verified_at IS NOT NULL FROM $table WHERE id = ?");
        $st->execute([(int)$pv['job_id']]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return null;
    }
}

/** An open visit for the member started since the card was made (the scan answers success even when it refuses). */
function rh_ai_vf_gym_checkin(PDO $db, array $row, array $pv): ?bool
{
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM gym_attendance WHERE member_id = ? AND checked_out_at IS NULL AND checked_in_at >= DATE_SUB(?, INTERVAL 5 SECOND)");
        $st->execute([(int)($pv['member_id'] ?? 0), (string)$row['created_at']]);
        return (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * The browser reports what the screen answered. The database decides executed / failed (where an action leaves
 * no record, the screen's answer is kept as "reported by the screen, not checked" - never "Done"); the activity log
 * gets "... via Assistant"; an AI-made booking's saved total is compared with the card (an incident is
 * recorded when they differ by more than BALANCE_TOLERANCE). Check-in into a room not marked clean gives a
 * NEW card for a second, explicit confirm (never sent on its own).
 * @param array|null $result the endpoint's JSON (null when it answered with a page instead)
 */
function rh_ai_vf_reply_review(PDO $db, array $row, array $pv): ?bool
{
    $st = $db->prepare("SELECT COUNT(*) FROM review_responses WHERE review_id = ? AND created_at >= ?");
    $st->execute([(int)($pv['fp']['review'] ?? 0), (string)$row['created_at']]);
    return (int)$st->fetchColumn() > 0;
}

function rh_ai_vf_reply_enquiry(PDO $db, array $row, array $pv): ?bool
{
    $st = $db->prepare("SELECT status = 'replied' AND updated_at >= ? FROM contact_inquiries WHERE id = ?");
    $st->execute([(string)$row['created_at'], (int)($pv['fp']['inquiry'] ?? 0)]);
    return (bool)$st->fetchColumn();
}

function rh_ai_report(PDO $db, array $user, int $id, ?array $result, array $info = []): array
{
    $uid = (int)$user['id'];
    $own = !$db->inTransaction();
    if ($own) {
        $db->beginTransaction();
    }
    try {
        $row = rh_ai_card_row($db, $uid, $id, true);
        if (!$row || (string)$row['status'] !== 'confirmed') {
            if ($own) {
                $db->rollBack();
            }
            return ['success' => false, 'error' => 'That card is not waiting for a result.'];
        }
        $key = (string)$row['action_key'];
        $def = rh_ai_action_registry()[$key];
        $pv = json_decode((string)$row['preview_json'], true) ?: [];
        $msg = trim(strip_tags((string)($result['message'] ?? ($result['error'] ?? ''))));
        $screenOk = is_array($result) && !empty($result['success']) && empty($info['guard_failed']);
        $db_ok = call_user_func($def['verify'], $db, $row, $pv);
        $ok = $db_ok === null ? $screenOk : $db_ok;
        // Security sweep S3 (2026-11-06): with no record to check, the browser's report is only the screen's word.
        // It is kept as "reported by the screen" and never shown or told to the model as done / verified.
        $checked = $db_ok !== null;
        $res = ['message' => '', 'verified' => $ok && $checked, 'checked_by' => $checked ? 'database' : 'screen_report',
            'screen' => is_array($result) ? array_intersect_key($result, array_flip(['success', 'message', 'error', 'booking_id', 'reference', 'duplicate', 'needs_confirm_room'])) : ['non_json' => true]];
        $next = null;
        if ($ok && !$checked) {
            $res['message'] = 'Reported by the screen, not checked: ' . ($msg !== '' ? $msg : $def['label'] . ' sent.') . ' This leaves no record the Assistant can check - open the screen if you need to be sure.';
        } elseif ($ok) {
            $res['message'] = 'Done. ' . ($msg !== '' ? $msg : $def['label'] . ' saved.');
            $ra = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
            $ev = $ra['email_guest'] ?? false;
            if ($key === 'reply_review' && ($ev === true || $ev === 1 || $ev === '1' || $ev === 'true')) {
                $res['message'] .= ' The email to the guest is as the screen reported (not checked).';
            }
        } else {
            $res['message'] = 'Not done. ' . ($msg !== '' ? $msg : 'The screen did not confirm it - open it to check.');
            if (!empty($info['guard_failed'])) {
                $res['message'] = 'Not done: something is owed or the departure date changed. Open checkout on Bookings to settle it.';
                $res['handoff'] = $pv['handoff_on_fail'] ?? null;
            }
        }
        if ($key === 'create_booking') {
            $st = $db->prepare("SELECT id, booking_reference FROM bookings WHERE client_uuid = ?");
            $st->execute([(string)$row['client_uuid']]);
            if ($bk = $st->fetch(PDO::FETCH_ASSOC)) {
                $res['booking_id'] = (int)$bk['id'];
                $res['reference'] = (string)$bk['booking_reference'];
                $res['handoff'] = ['label' => 'Open booking', 'url' => 'booking-details.php?id=' . (int)$bk['id']];
                $tt = $db->prepare("SELECT COALESCE(SUM(total_with_vat), 0) FROM bookings WHERE client_uuid = ? OR client_uuid LIKE ?");
                $tt->execute([(string)$row['client_uuid'], (string)$row['client_uuid'] . ':b%']);
                $saved = round((float)$tt->fetchColumn(), 2);
                $card = round((float)($pv['total'] ?? 0), 2);
                if (abs($saved - $card) > BALANCE_TOLERANCE) {
                    $res['incident'] = ['type' => 'price_mismatch', 'card_total' => $card, 'saved_total' => $saved];
                    if (function_exists('rh_log_event')) {
                        rh_log_event('assistant', 'warning', 'Assistant booking total differs from its card', ['action_id' => $id, 'booking_id' => (int)$bk['id'], 'card_total' => $card, 'saved_total' => $saved]);
                    }
                }
            }
        }
        if ($key === 'check_in' && !$ok && !empty($result['needs_confirm_room'])) {
            $args = (array)(json_decode((string)$row['params_json'], true)['args'] ?? []);
            $args['_room_not_ready_ok'] = 1;
            unset($args['room']); // the room was assigned by the first step
            $npv = rh_ai_action_preview($db, $user, 'check_in', $args);
            if (empty($npv['error'])) {
                $db->prepare("INSERT INTO ai_actions (conversation_id, user_id, action_key, params_json, preview_json, status, client_uuid, expires_at) VALUES (?, ?, 'check_in', ?, ?, 'proposed', ?, DATE_ADD(NOW(), INTERVAL " . (int)RH_AI_CARD_MINUTES . " MINUTE))")
                    ->execute([(int)$row['conversation_id'], $uid, json_encode(['args' => $args], JSON_UNESCAPED_UNICODE), json_encode($npv, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), rh_ai_uuid4()]);
                $next = (int)$db->lastInsertId();
                $res['message'] = 'Not done yet: ' . ($msg !== '' ? $msg : 'the room is not marked clean.') . ' Confirm again on the new card to check in anyway.';
            }
        }
        $db->prepare("UPDATE ai_actions SET status = ?, result_json = ?, executed_at = NOW() WHERE id = ?")
            ->execute([$ok ? 'executed' : 'failed', json_encode($res, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), $id]);
        if ($own) {
            $db->commit();
        }
        rh_ai_audit_seal($db, $id);
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Assistant report failed: ' . $e->getMessage());
        return ['success' => false, 'error' => 'The result could not be recorded.'];
    }
    $summary = $def['label'] . ' via Assistant (card ' . $id . ')' . (!empty($res['reference']) ? ': ' . $res['reference'] : '') . ($ok ? ($checked ? '' : ' - reported by the screen, not checked') : ' - not done');
    if (function_exists('logActivity')) {
        logActivity($uid, 'ai_action', mb_substr($summary . '. ' . $res['message'], 0, 480));
    }
    // Phase 4b: learn from it (incidents hold the card type and the screen's words, never names) and pause
    // the Assistant after a burst of failed or cancelled cards (kill switch 6).
    if (!$ok) {
        rh_ai_incident_add($db, 'action_failed', $def['label'] . ' card was not done', ['action' => $key, 'screen_message' => mb_substr($msg, 0, 200), 'guard' => !empty($info['guard_failed'])],
            ['user_id' => $uid, 'conversation_id' => (int)$row['conversation_id'], 'action_id' => $id]);
        rh_ai_check_action_burst($db);
    }
    if (!empty($res['incident'])) {
        rh_ai_incident_add($db, 'price_mismatch', 'A booking made from a card saved a different total from the card', $res['incident'] + ['action' => $key], ['severity' => 'warning', 'user_id' => $uid, 'action_id' => $id]);
        rh_ai_fault_add($db, 'price_mismatch', 'A booking made by the Assistant saved a different total from its card',
            'The card showed ' . $res['incident']['card_total'] . ' but the booking saved ' . $res['incident']['saved_total'] . ' (card ' . $id . '). The card price and the Create Booking price should come from the same rule.', $res['incident'] + ['card_id' => $id]);
    }
    try { // the outcome joins the chat so the Assistant knows what happened (stored with privacy tokens)
        rh_ai_message_store_outcome($db, (int)$row['conversation_id'], $def['label'] . ': ' . $res['message']);
    } catch (Throwable $e) {
    }
    return ['success' => true, 'status' => $ok ? 'executed' : 'failed', 'verified' => $ok && $checked, 'message' => $res['message'], 'card' => rh_ai_card_public($db, $id), 'next_card' => $next ? rh_ai_card_public($db, $next) : null];
}

/** The outcome line, tokenised, as an assistant message of that conversation. */
function rh_ai_message_store_outcome(PDO $db, int $conv, string $text): void
{
    $db->prepare("INSERT INTO ai_messages (conversation_id, role, agent, content) VALUES (?, 'assistant', 'action', ?)")->execute([$conv, rh_ai_scrub_outbound($db, $conv, mb_substr($text, 0, 600))]);
    $db->prepare("UPDATE ai_conversations SET updated_at = NOW() WHERE id = ?")->execute([$conv]);
}

/** Cancel a card that has not been confirmed. */
function rh_ai_cancel_card(PDO $db, array $user, int $id): array
{
    $st = $db->prepare("UPDATE ai_actions SET status = 'cancelled', result_json = ? WHERE id = ? AND user_id = ? AND status = 'proposed'");
    $st->execute([json_encode(['message' => 'Cancelled. Nothing was changed.']), $id, (int)$user['id']]);
    if ($st->rowCount() === 0) {
        $own = rh_ai_card_row($db, (int)$user['id'], $id); // only the owner ever sees a card's contents
        return $own ? ['success' => false, 'error' => 'That card cannot be cancelled now.', 'card' => rh_ai_card_public($db, $id, $own)] : ['success' => false, 'error' => 'That card was not found.'];
    }
    rh_ai_audit_seal($db, $id);
    $card = rh_ai_card_public($db, $id);
    rh_ai_incident_add($db, 'action_cancelled', 'A card was cancelled by the person', ['action' => (string)($card['key'] ?? '')], ['user_id' => (int)$user['id'], 'action_id' => $id]);
    rh_ai_check_action_burst($db);
    return ['success' => true, 'card' => $card];
}
