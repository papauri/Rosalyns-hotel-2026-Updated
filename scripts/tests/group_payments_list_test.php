<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); } // never runnable over the web
/**
 * Group payments list (owner 2026-12-04, display only). Usage (repo root, TEST HOTEL ONLY):
 *   php scripts/tests/group_payments_list_test.php [group lead booking id, default 2100008837]
 * Every case runs inside a transaction that is ROLLED BACK (nothing is ever committed).
 *  (a) a whole-group payment (rh_group_pay_record) is ONE row: amount = sum of its legs, split per room, both receipts
 *  (b) a single-room payment by the same person and method in the same second stays its own row
 *  (c) a pending row (status pending, payment_status partial, no receipt) is "Not counted" and left out of the total
 *  (d) total received = the counted payments = Paid of all rooms in the rooms table (no refunds here)
 *  (e) History marks the pending payment "Not counted" (payment row and timeline row), never a counted one
 *  (f) two whole-group payments with no uuid, same note, same second: 2 rows; a third leg 2 minutes later stays apart
 */
$root = dirname(__DIR__, 2);
chdir($root);
require_once $root . '/config/database.php';
if (stripos((string)DB_NAME, 'rosalyn') !== false) { // Rosalyn's is LIVE: DB tests run at the test hotel only
    fwrite(STDERR, "Refused: run this test from the Liwonde (test hotel) folder only.\n");
    exit(1);
}
require_once $root . '/admin/includes/finance-schema.php';
require_once $root . '/admin/includes/finance-account-sync.php';
require_once $root . '/admin/includes/group-payment.php';
require_once $root . '/includes/finance-sequences.php';
require_once $root . '/includes/idempotency.php'; // the recorder stores client_uuid only when this is loaded (as payment-add does)
require_once $root . '/includes/booking-history-format.php';
require_once $root . '/includes/booking-history.php';
require_once $root . '/includes/group-room-table.php';
require_once $root . '/includes/group-payments-list.php';

$pass = 0; $fail = 0;
function ok(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "[PASS] $name\n"; } else { $fail++; echo "[FAIL] $name" . ($detail !== '' ? ": $detail" : '') . "\n"; }
}
$tol = (float)BALANCE_TOLERANCE;
$near = static fn($a, $b): bool => abs((float)$a - (float)$b) <= $tol;

$lead = (int)($argv[1] ?? 2100008837);
$rq = $pdo->prepare('SELECT COALESCE(NULLIF(primary_booking_id, 0), id) FROM bookings WHERE id = ?');
$rq->execute([$lead]);
$root0 = (int)$rq->fetchColumn();
$ga = $pdo->prepare('SELECT id FROM bookings WHERE (id = ? OR primary_booking_id = ?) AND deleted_at IS NULL ORDER BY (id = ?) DESC, id');
$ga->execute([$root0, $root0, $root0]);
$gids = array_map('intval', $ga->fetchAll(PDO::FETCH_COLUMN));
if ($root0 !== $lead || count($gids) < 2) {
    ok("fixture: $lead is the primary room of a group of at least 2 rooms", false, json_encode($gids));
    echo "\n$pass passed, $fail failed\n";
    exit(1);
}
$g0 = $gids[0];
$g1 = $gids[1];
$user = $pdo->query("SELECT id, username, full_name FROM admin_users WHERE is_active = 1 AND role = 'admin' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$user = ['id' => (int)$user['id'], 'username' => (string)$user['username'], 'full_name' => (string)$user['full_name']];
$vatRate = rh_vat_enabled() ? (float)getSetting('vat_rate') : 0.0;
$txnCol = finance_payment_transaction_column($pdo);
$cur = (string)getSetting('currency_symbol', 'MWK');
$who = 'gpl test';

/** Two rooms only (the rest detached), no payments left on them (soft-deleted), balances resynced. All rolled back. */
$fixture = static function () use ($pdo, $gids, $g0, $g1): void {
    $drop = array_values(array_diff($gids, [$g0, $g1]));
    if ($drop) {
        $pdo->prepare('UPDATE bookings SET primary_booking_id = NULL WHERE id IN (' . implode(',', array_fill(0, count($drop), '?')) . ')')->execute($drop);
    }
    $pdo->prepare("UPDATE payments SET deleted_at = NOW() WHERE booking_type = 'room' AND booking_id IN (?, ?) AND deleted_at IS NULL")->execute([$g0, $g1]);
    recalculateBookingFinancials($g0);
    recalculateBookingFinancials($g1);
};
/** One payments row written directly (columns as payment-add / the group recorder write them). */
$insert = static function (int $bid, float $amt, array $o) use ($pdo, $who): int {
    $ref = 'PAY' . date('Ym') . strtoupper(substr(uniqid(), -6)) . random_int(10, 99);
    $b = $pdo->prepare('SELECT booking_reference FROM bookings WHERE id = ?');
    $b->execute([$bid]);
    $pdo->prepare("INSERT INTO payments (payment_reference, booking_type, booking_id, booking_reference, payment_date, payment_amount, vat_rate,
            vat_amount, total_amount, payment_method, payment_status, status, receipt_number, processed_by, notes, client_uuid, payment_type, created_at)
        VALUES (?, 'room', ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute([
        $ref, $bid, (string)$b->fetchColumn(), $o['date'] ?? date('Y-m-d'), $amt, $amt, $o['method'] ?? 'cash',
        $o['payment_status'] ?? 'completed', $o['status'] ?? 'completed', $o['receipt'] ?? null, $o['who'] ?? $who, $o['notes'] ?? null,
        $o['uuid'] ?? null, $o['type'] ?? 'partial_payment', $o['created_at'] ?? date('Y-m-d H:i:s'),
    ]);
    $id = (int)$pdo->lastInsertId();
    recalculateBookingFinancials($bid);
    return $id;
};

// ---- (a)-(e) ---------------------------------------------------------------------------------------------------------
$pdo->beginTransaction();
try {
    $fixture();
    $pre = rh_group_pay_preview($pdo, $g0, 1000.0);
    $owed = (float)($pre['group_owed'] ?? 0);
    $amt = round(min(200000.0, max(2.0, $owed * 0.5)), 2);
    $pre = rh_group_pay_preview($pdo, $g0, $amt);
    $res = rh_group_pay_record($pdo, $g0, ['amount' => $amt, 'method' => 'cash', 'date' => date('Y-m-d'), 'status' => 'completed',
        'reference' => '', 'notes' => '', 'cc_emails' => '', 'client_uuid' => 'gpltest-' . bin2hex(random_bytes(8)), 'confirm_overpay' => false,
        'expect' => $pre['expect'], 'vat_rate' => $vatRate, 'processed_by' => $who, 'txn_column' => $txnCol], $user);
    $legs = $res['legs'];
    ok('fixture: the whole-group payment has 2 legs (one per room)', count($legs) === 2, json_encode(array_column($legs, 'amount')));

    $single = $insert($g1, 1000.00, ['receipt' => finance_next_receipt_number($pdo, date('Y-m-d')), 'uuid' => 'gpltest-' . bin2hex(random_bytes(8))]);
    $stray = $insert($g1, 500.00, ['payment_status' => 'partial', 'status' => 'pending', 'receipt' => null, 'uuid' => bin2hex(random_bytes(16))]);
    $sref = $pdo->prepare('SELECT payment_reference FROM payments WHERE id = ?');
    $sref->execute([$stray]);
    $strayRef = (string)$sref->fetchColumn();

    $L = rh_group_payments_list($pdo, $g0, $cur);
    $counted = array_values(array_filter($L['rows'], static fn($r) => $r['counted']));
    $notCounted = array_values(array_filter($L['rows'], static fn($r) => !$r['counted']));
    ok('(a) the list has 2 counted rows (the group payment + the single-room payment)', count($counted) === 2, json_encode(array_column($L['rows'], 'kind')));
    $grp = null; $one = null;
    foreach ($counted as $r) { if ($r['kind'] === 'group') { $grp = $r; } elseif ($r['kind'] === 'single') { $one = $r; } }
    ok('(a) group row amount = sum of its legs = the amount taken', $grp !== null && $near($grp['amount'], $amt)
        && $near($grp['amount'], array_sum(array_column($legs, 'amount'))), json_encode($grp['amount'] ?? null));
    $legRooms = $grp ? array_column($grp['legs'], 'booking_id') : [];
    sort($legRooms);
    $want = [$g0, $g1];
    sort($want);
    ok('(a) split shown per room: one share on each room, each share = that leg', $grp !== null && $legRooms === $want
        && $near(array_sum(array_column($grp['legs'], 'amount')), $amt) && $grp['legs'][0]['room'] !== '' && $grp['legs'][0]['ref'] !== '');
    $legReceipts = array_column($legs, 'receipt_number');
    sort($legReceipts);
    $rowReceipts = $grp['receipts'] ?? [];
    sort($rowReceipts);
    ok('(a) both leg receipts listed on the group row', $legReceipts === $rowReceipts && count($rowReceipts) === 2, json_encode($rowReceipts));
    ok('(b) the single-room payment (same person, method and second) is its own row on room 2',
        $one !== null && $near($one['amount'], 1000) && count($one['legs']) === 1 && $one['legs'][0]['booking_id'] === $g1 && count($one['receipts']) === 1);
    ok('(c) the pending row is the one not-counted row', count($notCounted) === 1 && $notCounted[0]['legs'][0]['payment_id'] === $stray
        && $near($notCounted[0]['amount'], 500), json_encode($notCounted));
    $txt = $notCounted[0]['not_counted_text'] ?? '';
    ok('(c) its text: Not counted, amount, pending, no receipt, entered date, confirm or cancel',
        strpos($txt, 'Not counted: ' . $cur . ' 500.00, pending, no receipt (entered ') === 0 && strpos($txt, 'Not part of what has been paid. Confirm it or cancel it.') !== false, $txt);
    ok('(c) flagged for staff (uncounted_open) and summed apart', count($L['uncounted_open']) === 1 && $near($L['uncounted_total'], 500));
    ok('(d) total received = the counted payments only', $near($L['total_received'], $amt + 1000), json_encode($L['total_received']));
    $T = rh_group_room_table($pdo, $g0, $cur);
    ok('(d) total received = Paid of all rooms in the rooms table (no refunds)', $near($L['total_received'], $T['totals']['paid']) && $near($T['totals']['refunds'], 0),
        json_encode(['list' => $L['total_received'], 'table' => $T['totals']['paid']]));
    ok('(d) receipts issued: the 3 counted receipts', count($L['receipts']) === 3, json_encode($L['receipts']));
    $L1 = rh_group_payments_list($pdo, $g1, $cur);
    ok('(d) the same list from the other room of the group', $near($L1['total_received'], $L['total_received']) && count($L1['rows']) === count($L['rows']));
    // Notes replaced (as the test-hotel mirror does): the legs still group by their client_uuid (base + ":g{room id}").
    $legIds = array_column($legs, 'payment_id');
    $uq = $pdo->prepare('SELECT client_uuid FROM payments WHERE id IN (?, ?) ORDER BY id');
    $uq->execute($legIds);
    $uu = $uq->fetchAll(PDO::FETCH_COLUMN);
    ok('fixture: the legs carry the recorder\'s uuid (base, then base:g{room id})', count($uu) === 2 && (string)$uu[0] !== ''
        && strpos((string)$uu[1], (string)$uu[0] . ':g') === 0, json_encode($uu));
    $pdo->prepare('UPDATE payments SET notes = ? WHERE id IN (?, ?)')->execute(['Test note (replaced)', $legIds[0], $legIds[1]]);
    $Lr = rh_group_payments_list($pdo, $g0, $cur);
    $grpR = array_values(array_filter($Lr['rows'], static fn($r) => $r['kind'] === 'group'));
    ok('(a) notes replaced: still one group row of 2 legs (grouped by the uuid)', count($grpR) === 1 && count($grpR[0]['legs']) === 2
        && $near($grpR[0]['amount'], $amt) && $grpR[0]['note_amount'] === null, json_encode(array_column($Lr['rows'], 'kind')));

    // (e) History of room 2 (the DB rows, same connection): the stray is marked, the counted payments are not.
    $H = rh_booking_history($pdo, $g1, ['light' => true]);
    $strayEv = null; $marked = 0;
    foreach ($H as $e) {
        if (strpos($e['what'], $strayRef) !== false) { $strayEv = $e; }
        if (strpos($e['what'], 'Not counted') !== false) { $marked++; }
    }
    ok('(e) History: the pending payment step says "Not counted"', $strayEv !== null && strpos($strayEv['what'], 'Not counted') !== false
        && strpos($strayEv['detail'], 'Not counted: status pending, so this is not part of what has been paid. Confirm it or cancel it.') !== false,
        json_encode($strayEv));
    ok('(e) History: only that one step is marked (the counted payments are not)', $marked === 1, (string)$marked);
} catch (Throwable $e) {
    ok('(a)-(e) ran without an error', false, $e->getMessage());
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
}

// (e) the timeline branch (a booking_timeline_logs payment row like Fanny's "Received ... Owed before/after"), in memory.
$bk = ['id' => 1, 'booking_reference' => 'RBHTEST', 'created_at' => '2026-11-05 09:00:00', 'status' => 'confirmed', 'check_in_date' => '2026-11-10',
    'check_out_date' => '2026-11-12', 'number_of_nights' => 2, 'total_with_vat' => 1000000, 'total_amount' => 1000000];
$pRow = ['id' => 77, 'payment_reference' => 'PAYGPL77', 'payment_type' => 'partial_payment', 'total_amount' => 500000, 'payment_method' => 'bank_transfer',
    'payment_status' => 'partial', 'status' => 'pending', 'created_at' => '2026-11-16 17:06:55', 'payment_date' => '2026-11-05'];
$tl = ['action_type' => 'payment', 'action' => 'Payment PAYGPL77 recorded', 'description' => 'Received MWK 500,000 by bank transfer. Owed before: MWK 1,000,000. Owed after: MWK 500,000.',
    'performed_by_type' => 'admin', 'performed_by_id' => 0, 'performed_by_name' => 'Staff', 'created_at' => '2026-11-16 17:07:30',
    'metadata' => json_encode(['payment_id' => 77, 'payment_ref' => 'PAYGPL77', 'amount' => 500000, 'balance_before' => 1000000, 'balance_after' => 500000])];
$ctx = ['booking' => $bk, 'staff' => [], 'cur' => 'MWK', 'pay_not_counted' => ['id:77' => $pRow, 'ref:PAYGPL77' => $pRow]];
$tev = rh_hist_from_timeline([$tl], $ctx);
ok('(e) timeline row of a not-counted payment: title and line say "Not counted"', count($tev) === 1 && strpos($tev[0]['what'], 'Payment PAYGPL77 recorded · Not counted') === 0
    && strpos($tev[0]['detail'], 'Not counted: status pending') !== false, json_encode($tev));
$built = rh_hist_build(['booking' => $bk, 'cur' => 'MWK', 'timeline' => [$tl], 'payments' => [$pRow]]);
$hit = array_values(array_filter($built, static fn($e) => strpos($e['what'], 'PAYGPL77') !== false));
ok('(e) merged History (payment row + timeline row): one step, marked once', count($hit) === 1 && substr_count($hit[0]['what'], 'Not counted') === 1
    && strpos($hit[0]['detail'], 'Received MWK 500,000') !== false && substr_count($hit[0]['detail'], 'Not counted:') === 1, json_encode($hit));
$pDone = ['payment_status' => 'completed', 'status' => 'completed'] + $pRow;
$built2 = rh_hist_build(['booking' => $bk, 'cur' => 'MWK', 'timeline' => [$tl], 'payments' => [$pDone]]);
ok('(e) once the payment is confirmed, the same timeline row is not marked', strpos(json_encode($built2), 'Not counted') === false);

// ---- (f) no-uuid legs: two group payments in the same second, a third leg 2 minutes later ---------------------------
$pdo->beginTransaction();
try {
    $fixture();
    $note = 'Part of a whole-group payment of ' . $cur . ' 3,000.00 split across 2 rooms.';
    $t0 = date('Y-m-d H:i:s');
    $mk = static fn(string $at): array => ['notes' => $note, 'created_at' => $at, 'uuid' => null, 'receipt' => finance_next_receipt_number($GLOBALS['pdo'], date('Y-m-d'))];
    $a1 = $insert($g0, 1500, $mk($t0));
    $a2 = $insert($g1, 1500, $mk($t0));
    $b1 = $insert($g0, 1500, $mk($t0));
    $b2 = $insert($g1, 1500, $mk($t0));
    $c1 = $insert($g0, 1500, $mk(date('Y-m-d H:i:s', strtotime($t0) + 120)));
    $L = rh_group_payments_list($pdo, $g0, $cur);
    $groups = array_values(array_filter($L['rows'], static fn($r) => $r['kind'] === 'group'));
    $ok2 = count($groups) === 2;
    foreach ($groups as $g) {
        $bids = array_column($g['legs'], 'booking_id');
        sort($bids);
        $ok2 = $ok2 && count($g['legs']) === 2 && $bids === $want && $near($g['amount'], 3000);
    }
    ok('(f) two same-second group payments without a uuid: 2 rows, each one leg per room, 3,000 each', $ok2, json_encode(array_map(static fn($r) => [$r['kind'], array_column($r['legs'], 'payment_id')], $L['rows'])));
    $late = array_values(array_filter($L['rows'], static fn($r) => in_array($c1, array_column($r['legs'], 'payment_id'), true)));
    ok('(f) a leg 2 minutes later is never merged in (its own row)', count($late) === 1 && $late[0]['kind'] === 'single' && count($late[0]['legs']) === 1);
    ok('(f) total received = all five payments', $near($L['total_received'], 7500) && count($L['rows']) === 3);
} catch (Throwable $e) {
    ok('(f) ran without an error', false, $e->getMessage());
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
}

$left = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE processed_by = ?');
$left->execute([$who]);
ok('nothing left behind (every case rolled back)', (int)$left->fetchColumn() === 0);

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
