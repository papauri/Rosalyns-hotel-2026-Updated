<?php

/**
 * Staff presence endpoint (GET only).
 *
 *   GET presence.php            -> who is online now. Administrators and managers only (403 for
 *                                  everyone else); IPs are included for administrators only.
 *   GET presence.php?ping=1&page=bookings.php
 *                               -> heartbeat from an open admin tab while the person is using it.
 *                                  Writes only the caller's own row and needs the
 *                                  X-Requested-With header, which a cross-site request cannot
 *                                  send, so it needs no CSRF token. Being a GET it does not
 *                                  reset the 8-hour idle sign-out clock (only real page loads do).
 *   GET presence.php?booking=1&ci=2026-11-12&co=2026-11-14&rooms=3,5&age=90[&idle=1]
 *                               -> the "someone else is booking" banner on Create Booking. For anyone
 *                                  who can open create-booking.php (403 otherwise, nothing written):
 *                                  records the caller's own note (dates, room types, when the page was
 *                                  opened; skipped when idle=1 so an abandoned tab ages out) and returns
 *                                  the OTHER people with that page open right now. Same
 *                                  X-Requested-With rule as the ping.
 *   GET presence.php?editing=edit-booking&id=42[&idle=1]
 *                               -> the "someone else has this open" warning (never blocks). The key must
 *                                  be one of rh_presence_edit_pages() (edit-booking, stock-count,
 *                                  data-import, stock-ingredients, menu-food, menu-drink, stock-items-grid,
 *                                  stock-reorder, stock-budget; the two menu keys are the whole food (id 1) /
 *                                  drinks (id 2) grid, the stock grid keys the whole Stock Items / Reorder grid
 *                                  (id 1) and the Budget month (id YYYYMM)) and id a whole number > 0, else 400.
 *                                  Needs permission to open the key's page (403 otherwise, nothing
 *                                  written). Records the caller's own note (skipped when idle=1) and
 *                                  returns the OTHER people with the same record open right now.
 *                                  Same X-Requested-With rule as the ping.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/api-init.php';
require_once __DIR__ . '/../includes/presence-lib.php';
/** @var array $user */
/** @var PDO $pdo */

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$userId = (int)($user['id'] ?? 0);
$role = (string)($user['role'] ?? '');

if (isset($_GET['ping'])) {
    if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== 'xmlhttprequest') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Bad request']);
        exit;
    }
    rh_presence_heartbeat($pdo, $userId, (string)($_GET['page'] ?? ''));
    echo json_encode(['success' => true]);
    exit;
}

if (isset($_GET['booking'])) {
    if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== 'xmlhttprequest') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Bad request']);
        exit;
    }
    if (!rhCanOpenPage($userId, 'create-booking.php')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied']);
        exit;
    }
    $ctx = rh_presence_booking_ctx_clean(
        (string)($_GET['ci'] ?? ''),
        (string)($_GET['co'] ?? ''),
        (string)($_GET['rooms'] ?? ''),
        (int)($_GET['age'] ?? 0)
    );
    if (empty($_GET['idle'])) {
        rh_presence_booking_write($pdo, $userId, $ctx);
    }
    $others = rh_presence_booking_others($pdo, $userId, $ctx);
    echo json_encode([
        'success' => true,
        'data' => ['others' => $others, 'overlap' => (bool)array_filter($others, function ($o) { return $o['overlap']; })],
    ]);
    exit;
}

if (isset($_GET['editing'])) {
    if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== 'xmlhttprequest') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Bad request']);
        exit;
    }
    $editPages = rh_presence_edit_pages();
    $editKey = is_string($_GET['editing']) ? $_GET['editing'] : '';
    $editIdRaw = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
    if (!array_key_exists($editKey, $editPages) || preg_match('/^[1-9][0-9]{0,9}$/', $editIdRaw) !== 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Bad request']);
        exit;
    }
    $editId = (int)$editIdRaw;
    if (!rhCanOpenPage($userId, $editPages[$editKey])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied']);
        exit;
    }
    if (empty($_GET['idle'])) {
        rh_presence_edit_write($pdo, $userId, $editKey, $editId);
    }
    echo json_encode([
        'success' => true,
        'data' => ['others' => rh_presence_edit_others($pdo, $userId, $editKey, $editId)],
    ]);
    exit;
}

if (!rh_presence_can_view($role)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Permission denied']);
    exit;
}

echo json_encode([
    'success' => true,
    'data' => ['online' => rh_presence_rows($pdo, rh_presence_can_see_ip($role))],
]);
