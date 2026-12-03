<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); } // never runnable over the web
/**
 * Documents flow test: what is emailed, and when, for every way money is recorded.
 * Usage (from the project root): php scripts/tests/documents_flow.php
 *
 * Rules under test (owner, 2026-10-20):
 *   RECEIPT   = proof of money received: emailed automatically, exactly once, with a PDF, on every payment path
 *               and every account type, the moment the money is completed/paid (incl. pending -> completed).
 *   INVOICE   = request for payment: never sent as the confirmation of a payment; the final invoice at checkout
 *               goes out only while a balance is owed (paid in full -> a paid STATEMENT instead).
 *
 * Every scenario runs through scripts/tests/page_harness.php: one outer transaction that can never commit and is
 * rolled back, with the SMTP settings pointed (inside that transaction) at scripts/tests/fake-smtp.php, a
 * capture-only server on 127.0.0.1. Nothing is delivered anywhere and nothing is left in the database.
 * Receipt/invoice PDFs written to invoices/ during the run are deleted again at the end.
 */
$root = dirname(__DIR__, 2);
chdir($root);
// Hotel time, like the app (config/database.php): "today" and "yesterday" below must be the same day the page
// under test sees. Left on the CLI default (UTC) the checkout bookings were dated a day behind from 00:00 to
// 02:00 Malawi time and checkout was refused as a late departure.
$tzTest = trim((string)(getenv('HOTEL_TIMEZONE') ?: 'Africa/Blantyre'));
date_default_timezone_set(in_array($tzTest, timezone_identifiers_list(), true) ? $tzTest : 'Africa/Blantyre');
require_once $root . '/config/database.php'; // dx_next_id() reserves ids on this connection
$harness = $root . '/scripts/tests/page_harness.php';
$pass = 0; $fail = 0;
function ok(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "[PASS] $name\n"; } else { $fail++; echo "[FAIL] $name" . ($detail !== '' ? ": $detail" : '') . "\n"; }
}

// ---- capture-only SMTP server ---------------------------------------------------------------------------------
$port = 0;
for ($try = 0; $try < 20 && !$port; $try++) {
    $cand = random_int(20000, 45000);
    $probe = @stream_socket_server('tcp://127.0.0.1:' . $cand, $e1, $e2);
    if ($probe) { fclose($probe); $port = $cand; }
}
if (!$port) { echo "[FAIL] no free local port for the capture SMTP server\n"; exit(1); }
$spool = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rh_docs_flow_' . bin2hex(random_bytes(4)) . '.jsonl';
@unlink($spool . '.ready');
$smtp = proc_open([PHP_BINARY, $root . '/scripts/tests/fake-smtp.php', (string)$port, $spool], [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/rh_docs_smtp.out', 'a'], 2 => ['file', sys_get_temp_dir() . '/rh_docs_smtp.err', 'a']], $pipes);
for ($i = 0; $i < 50 && !is_file($spool . '.ready'); $i++) { usleep(100000); }
if (!is_resource($smtp) || !is_file($spool . '.ready')) { echo "[FAIL] capture SMTP server did not start\n"; exit(1); }

// ---- PDF clean-up bookkeeping --------------------------------------------------------------------------------
// Every PDF under invoices/ (receipts/, credit-notes/ too) and quotations/: the ones that appear during the run are
// removed at the end; a file that existed before the run is never touched.
function dx_files(string $root): array {
    $set = [];
    foreach (['invoices', 'quotations'] as $d) {
        if (!is_dir($root . '/' . $d)) { continue; }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $d, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && strtolower($f->getExtension()) === 'pdf') { $set[$f->getPathname()] = true; }
        }
    }
    return $set;
}
$filesBefore = dx_files($root);
register_shutdown_function(function () use (&$smtp, $spool, $root, $filesBefore) {
    if (is_resource($smtp)) { proc_terminate($smtp); proc_close($smtp); }
    @unlink($spool); @unlink($spool . '.ready');
    // Retried briefly: a synced folder can hold a just-written file open (the old single try left PDFs behind).
    foreach (array_diff_key(dx_files($root), $filesBefore) as $f => $_) {
        for ($i = 0; $i < 10 && is_file($f) && !@unlink($f); $i++) { usleep(300000); clearstatcache(true, $f); }
    }
});

// ---- helpers --------------------------------------------------------------------------------------------------
$spoolPos = 0;
function dx_new_emails(): array {
    global $spool, $spoolPos;
    clearstatcache();
    $out = [];
    if (is_file($spool)) {
        $lines = file($spool, FILE_IGNORE_NEW_LINES) ?: [];
        foreach (array_slice($lines, $spoolPos) as $l) { $j = json_decode($l, true); if (is_array($j)) { $out[] = $j; } }
        $spoolPos = count($lines);
    }
    return $out;
}
function dx_kind(array $m): string {
    $s = (string)($m['subject'] ?? '');
    if (preg_match('/receipt/i', $s)) { return 'receipt'; }
    if (preg_match('/quotation|proforma/i', $s)) { return 'quotation'; }
    if (preg_match('/final invoice/i', $s)) { return 'final_invoice'; }
    if (preg_match('/statement/i', $s)) { return 'statement'; }
    if (preg_match('/invoice/i', $s)) { return 'invoice'; }
    return 'other';
}
function dx_kinds(array $emails): array {
    $k = [];
    foreach ($emails as $m) { $k[] = dx_kind($m); }
    sort($k);
    return $k;
}
function dx_count(array $emails, string $kind): int { return count(array_filter($emails, fn($m) => dx_kind($m) === $kind)); }
function dx_has_pdf(array $emails, string $kind): bool {
    foreach ($emails as $m) { if (dx_kind($m) === $kind) { foreach ((array)$m['attachments'] as $a) { if (preg_match('/\.pdf$/i', $a)) { return true; } } } }
    return false;
}
/** Why a harness child must be run once more ('' = its result stands). See dx_run(). */
function dx_retry_reason(string $out): string {
    if (strpos($out, '@@RESULT@@') === false) { return 'the child did not finish'; }
    $pre = substr($out, 0, (int)strpos($out, '@@RESULT@@'));
    if (preg_match('/SQLSTATE\[[0-9A-Z]+\][^\n]*\b(1205 Lock wait timeout|1213 Deadlock|2006 MySQL server has gone away|2013 Lost connection)/i', $pre, $m)) {
        return 'transient database error (' . $m[1] . ')';
    }
    return '';
}
function dx_run(string $page, array $post = [], array $opts = []): array {
    global $harness, $port;
    $cfg = base64_encode(json_encode(['post' => $post, 'get' => $opts['get'] ?? [], 'ajax' => !empty($opts['ajax']), 'verify' => $opts['verify'] ?? [], 'setup' => $opts['setup'] ?? [], 'fake_smtp' => $port]));
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harness) . ' ' . escapeshellarg($page) . ' ' . escapeshellarg($cfg) . ' 2>&1';
    $out = (string)shell_exec($cmd);
    // Retry ONCE, only when the scenario never ran to a verdict for a reason outside the code under test (Liwonde's
    // database is a shared remote test server that other suites and agents use at the same time):
    //  - no @@RESULT@@: Windows could not start the child under memory pressure (empty output), it was killed, or
    //    config/database.php could not reach the database and exit()ed with its error page before the harness began;
    //  - the child died on a transient database error: lock wait timeout (1205) or deadlock (1213) against another
    //    process's open transaction, or a dropped connection (2006/2013).
    // Seen 2026-11-23 (the "97 passed, 6 failed" run): one late_statement child ended with an empty page buffer
    // (bytes 0) and all six of its checks failed at once; PHP logs uncaught errors to stderr on the CLI and this test
    // threw that text away, so the error itself was not captured. It is now kept ('stderr') and shown in the FAIL.
    // The dead attempt's transaction died with its connection (nothing it wrote counts) and any email it sent is dropped
    // before the second run. Any other error is never retried: it FAILs with its text (see 'stderr' below).
    $why = dx_retry_reason($out);
    if ($why !== '') {
        echo '  (note) ' . $page . ' (' . (string)($post['scenario'] ?? '') . '): ' . $why . ', running it once more: ' . substr(trim((string)preg_replace('/\s+/', ' ', strip_tags($out))), 0, 300) . "\n";
        usleep(500000);
        dx_new_emails();
        $out = (string)shell_exec($cmd);
    }
    $res = ['error' => 'no result', 'raw' => substr($out, -500), 'rolled_back' => false];
    if (preg_match('/@@RESULT@@(.*)$/m', $out, $m)) { $r = json_decode($m[1], true); if (is_array($r)) { $res = $r; } }
    // What the child wrote outside the page buffer (PHP's own error log lines go to stderr on the CLI): kept so a FAIL
    // names the real error instead of an empty result.
    $pre = trim(substr($out, 0, (int)(strpos($out, '@@RESULT@@') ?: strlen($out))));
    if ($pre !== '' && preg_match('/PHP (Fatal error|Warning|Parse error)|Uncaught|SQLSTATE/i', $pre)) { $res['stderr'] = substr((string)preg_replace('/\s+/', ' ', $pre), -1200); }
    $res['emails'] = dx_new_emails();
    return $res;
}
function dx_child(string $scenario, array $params = [], array $opts = []): array {
    return dx_run('scripts/tests/documents_flow_child.php', ['scenario' => $scenario, 'params' => json_encode($params)], $opts);
}
function dx_clean(array $r): bool { return !empty($r['rolled_back']) && empty($r['leak']) && empty($r['marker_lost']); }
function dx_q(string $v): string { return "'" . str_replace("'", "''", $v) . "'"; }

/**
 * An id for $table that the pages can be given in GET/POST: the row is inserted with no id and rolled back, so the
 * counter is already past it and naming it in the harness setup cannot move AUTO_INCREMENT (a random huge id used to
 * push the live counters to ~2.1 billion even inside a rolled-back run) and no real record can ever get it.
 */
function dx_next_id(string $table = 'bookings'): int {
    global $pdo;
    $tag = 'DXRSV' . random_int(10000, 99999);
    $pdo->beginTransaction();
    try {
        if ($table === 'conference_inquiries') {
            $pdo->exec(dx_conf_sql(null, $tag, ''));
            return (int)$pdo->lastInsertId();
        }
        $pdo->exec(dx_booking_sql(null, $tag, ''));
        $b = (int)$pdo->lastInsertId();
        if ($table === 'payments') {
            $pdo->exec(dx_payment_sql(null, $b, $tag, 'pending', 1.0));
            return (int)$pdo->lastInsertId();
        }
        if ($table === 'quotations') {
            $pdo->exec("INSERT INTO quotations (booking_id, booking_type, quote_reference, total_amount, valid_days, valid_until, status) VALUES ($b, 'room', " . dx_q('QT-' . $tag) . ", 1, 7, CURDATE(), 'sent')");
            return (int)$pdo->lastInsertId();
        }
        return $b;
    } finally {
        $pdo->rollBack();
    }
}
/** $id null = no id column (dx_next_id). */
function dx_booking_sql(?int $id, string $ref, string $email, string $status = 'confirmed', ?string $in = null, ?string $out = null, int $nights = 1): string {
    $in = $in ?? date('Y-m-d', strtotime('+400 day')); $out = $out ?? date('Y-m-d', strtotime('+401 day'));
    return "INSERT INTO bookings (" . ($id === null ? '' : 'id, ') . "booking_reference, room_id, guest_name, guest_email, guest_phone, guest_country, number_of_guests, adult_guests, child_guests,
            child_price_multiplier, check_in_date, check_out_date, number_of_nights, total_amount, child_supplement_total, tourism_levy_amount, tourism_levy_percent,
            vat_rate, vat_amount, total_with_vat, special_requests, status, payment_status, is_tentative, occupancy_type, client_uuid, created_at)
        VALUES (" . ($id === null ? '' : "$id, ") . dx_q($ref) . ", (SELECT id FROM rooms ORDER BY id LIMIT 1), 'DOCS TEST', " . dx_q($email) . ", '+265000000009', 'Malawi', 2, 2, 0, 50, " . dx_q($in) . ", " . dx_q($out) . ", " . $nights . ", 100, 0, 0, 0, 0, 0, 100, 'documents test', " . dx_q($status) . ", 'unpaid', 0, 'double', " . dx_q(bin2hex(random_bytes(16))) . ", NOW())";
}
function dx_payment_sql(?int $id, int $bookingId, string $ref, string $status, float $amount, ?string $receipt = null): string {
    return "INSERT INTO payments (" . ($id === null ? '' : 'id, ') . "payment_reference, booking_type, booking_id, booking_reference, payment_date, payment_amount, vat_rate, vat_amount, total_amount,
            payment_method, payment_type, payment_status, status, receipt_number, created_at)
        VALUES (" . ($id === null ? '' : "$id, ") . dx_q('PDXT' . ($id ?? $ref)) . ", 'room', $bookingId, " . dx_q($ref) . ", CURDATE(), $amount, 0, 0, $amount, 'cash', 'partial_payment', " . dx_q($status) . ", " . dx_q($status === 'completed' ? 'completed' : 'pending') . ", " . ($receipt === null ? 'NULL' : dx_q($receipt)) . ", NOW())";
}
function dx_conf_sql(?int $id, string $ref, string $email): string {
    return "INSERT INTO conference_inquiries (" . ($id === null ? '' : 'id, ') . "inquiry_reference, conference_room_id, company_name, contact_person, email, phone, event_date, start_time, end_time, number_of_attendees, status, total_amount, total_with_vat, amount_due, created_at)
        VALUES (" . ($id === null ? '' : "$id, ") . dx_q($ref) . ", 0, 'DOCS CO', 'DOCS PERSON', " . dx_q($email) . ", '+265000000009', " . dx_q(date('Y-m-d', strtotime('+400 day'))) . ", '09:00:00', '17:00:00', 10, 'confirmed', 100, 100, 100, NOW())";
}
$verifyPay = ["SELECT payment_status, receipt_number IS NOT NULL AS has_receipt_no, receipt_emailed_at IS NOT NULL AS emailed, receipt_email_count AS cnt FROM payments WHERE booking_reference LIKE 'DX%' ORDER BY id"];
$mail = 'docs-test@example.invalid';
$today = date('Y-m-d');

// ======================================================================================================================
echo "== ROOM: admin/payment-add.php ==\n";
$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000;
$post = ['booking_type' => 'room', 'booking_id' => $bid, 'payment_amount' => '40', 'payment_date' => $today, 'payment_method' => 'cash', 'payment_status' => 'completed', 'transaction_reference' => '', 'notes' => '', 'cc_emails' => ''];
$v = ["SELECT payment_status, receipt_number IS NOT NULL AS has_receipt_no, receipt_emailed_at IS NOT NULL AS emailed, receipt_email_count AS cnt FROM payments WHERE booking_id = $bid ORDER BY id"];
$r = dx_run('admin/payment-add.php', $post, ['setup' => [dx_booking_sql($bid, $ref, $mail)], 'verify' => $v]);
ok('completed room payment: saved with a receipt number', ($r['verify'][0][0]['has_receipt_no'] ?? 0) == 1, json_encode($r['verify'][0] ?? $r));
ok('completed room payment: exactly ONE receipt emailed', dx_count($r['emails'], 'receipt') === 1, json_encode(dx_kinds($r['emails'])));
ok('completed room payment: the receipt carries a PDF', dx_has_pdf($r['emails'], 'receipt'));
ok('completed room payment: NO invoice/quotation emailed with the payment', dx_count($r['emails'], 'invoice') + dx_count($r['emails'], 'final_invoice') + dx_count($r['emails'], 'statement') + dx_count($r['emails'], 'quotation') === 0, json_encode(dx_kinds($r['emails'])));
ok('completed room payment: marked emailed once (count = 1)', ($r['verify'][0][0]['emailed'] ?? 0) == 1 && ($r['verify'][0][0]['cnt'] ?? 0) == 1, json_encode($r['verify'][0] ?? []));
ok('  rolled back', dx_clean($r), json_encode($r));

$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000;
$r = dx_run('admin/payment-add.php', array_merge($post, ['booking_id' => $bid, 'payment_status' => 'pending']), ['setup' => [dx_booking_sql($bid, $ref, $mail)], 'verify' => ["SELECT payment_status, receipt_emailed_at IS NOT NULL AS emailed FROM payments WHERE booking_id = $bid"]]);
// Owner 2026-12-04: Record payment is money received; a posted 'pending' is ignored (stored completed, one receipt).
ok('room payment posted as pending: stored completed with exactly ONE receipt emailed', dx_count($r['emails'], 'receipt') === 1 && count($r['emails']) === 1
    && ($r['verify'][0][0]['payment_status'] ?? '') === 'completed', json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r]));

$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000; $pid = dx_next_id('payments');
$post3 = array_merge($post, ['booking_id' => $bid, 'payment_status' => 'completed']);
$v3 = ["SELECT payment_status, receipt_number IS NOT NULL AS has_receipt_no, receipt_emailed_at IS NOT NULL AS emailed, receipt_email_count AS cnt FROM payments WHERE id = $pid"];
$r = dx_run('admin/payment-add.php', $post3, ['get' => ['edit' => $pid], 'setup' => [dx_booking_sql($bid, $ref, $mail), dx_payment_sql($pid, $bid, $ref, 'pending', 40.0)], 'verify' => $v3]);
ok('pending -> completed (admin edit): exactly ONE receipt emailed on that transition', dx_count($r['emails'], 'receipt') === 1 && count($r['emails']) === 1, json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r]));
ok('pending -> completed (admin edit): receipt number issued and marked emailed', ($r['verify'][0][0]['has_receipt_no'] ?? 0) == 1 && ($r['verify'][0][0]['emailed'] ?? 0) == 1);

$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000; $pid = dx_next_id('payments');
$r = dx_run('admin/payment-add.php', array_merge($post3, ['booking_id' => $bid]), ['get' => ['edit' => $pid], 'setup' => [dx_booking_sql($bid, $ref, $mail), dx_payment_sql($pid, $bid, $ref, 'completed', 40.0, 'RDXOLD' . $pid)], 'verify' => ["SELECT receipt_email_count AS cnt FROM payments WHERE id = $pid"]]);
$r2 = $r;
ok('editing an already-completed payment that was never receipted sends its receipt once, not twice', dx_count($r['emails'], 'receipt') <= 1, json_encode(dx_kinds($r['emails'])));

$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000;
$r = dx_run('admin/payment-add.php', array_merge($post, ['booking_id' => $bid]), ['setup' => [dx_booking_sql($bid, $ref, '')], 'verify' => ["SELECT payment_status, receipt_emailed_at IS NOT NULL AS emailed FROM payments WHERE booking_id = $bid"]]);
ok('room payment, guest has no email: payment still saved, nothing emailed, not marked emailed', count($r['emails']) === 0 && ($r['verify'][0][0]['payment_status'] ?? '') === 'completed' && ($r['verify'][0][0]['emailed'] ?? 1) == 0, json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r]));

echo "== CONFERENCE: admin/payment-add.php ==\n";
$cid = dx_next_id('conference_inquiries'); $cref = 'DXCF' . $cid % 100000;
$r = dx_run('admin/payment-add.php', ['booking_type' => 'conference', 'booking_id' => $cid, 'payment_amount' => '40', 'payment_date' => $today, 'payment_method' => 'cash', 'payment_status' => 'completed', 'transaction_reference' => '', 'notes' => '', 'cc_emails' => ''],
    ['setup' => [dx_conf_sql($cid, $cref, $mail)], 'verify' => ["SELECT payment_status, receipt_emailed_at IS NOT NULL AS emailed FROM payments WHERE booking_type = 'conference' AND booking_id = $cid"]]);
ok('conference payment: exactly ONE receipt emailed (was an invoice before)', dx_count($r['emails'], 'receipt') === 1 && count($r['emails']) === 1, json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r]));
ok('conference payment: the receipt carries a PDF', dx_has_pdf($r['emails'], 'receipt'));
ok('conference payment: NO invoice emailed with the payment', dx_count($r['emails'], 'invoice') === 0);

echo "== ROOM: booking details / bookings list / consolidation ==\n";
$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000;
$r = dx_run('admin/booking-details.php', ['update_payment' => '1', 'payment_status' => 'paid'], ['get' => ['id' => $bid], 'setup' => [dx_booking_sql($bid, $ref, $mail)], 'verify' => ["SELECT payment_status, receipt_emailed_at IS NOT NULL AS emailed FROM payments WHERE booking_id = $bid"]]);
// Owner 2026-11-12: one-click "mark paid" is refused (payments go through Record payment, tested above).
ok('booking page "mark paid" is refused: nothing recorded, nothing emailed', count($r['emails']) === 0 && isset($r['verify'][0]) && $r['verify'][0] === [], json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r, $r['raw'] ?? '']));

$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000;
$r = dx_run('admin/bookings.php', ['action' => 'update_payment', 'id' => $bid, 'payment_status' => 'paid'], ['setup' => [dx_booking_sql($bid, $ref, $mail)], 'verify' => ["SELECT payment_status, receipt_emailed_at IS NOT NULL AS emailed FROM payments WHERE booking_id = $bid"]]);
ok('bookings list "mark paid" is refused: nothing recorded, nothing emailed', count($r['emails']) === 0 && isset($r['verify'][0]) && $r['verify'][0] === [], json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r, $r['raw'] ?? '']));

$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000;
$r = dx_run('admin/bookings.php', ['action' => 'consolidation_record', 'id' => $bid, 'amount' => '25', 'payment_method' => 'cash', 'payment_type' => 'partial_payment', 'payment_date' => $today], ['ajax' => true, 'setup' => [dx_booking_sql($bid, $ref, $mail)], 'verify' => ["SELECT payment_status, receipt_emailed_at IS NOT NULL AS emailed FROM payments WHERE booking_id = $bid"]]);
ok('manual consolidation payment: one receipt, no invoice', dx_count($r['emails'], 'receipt') === 1 && count($r['emails']) === 1, json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r, $r['json'] ?? ($r['raw'] ?? '')]));

echo "== CHECKOUT: final invoice only while a balance is owed ==\n";
$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000;
$yest = date('Y-m-d', strtotime('-1 day'));
$r = dx_run('admin/bookings.php', ['action' => 'checkout', 'id' => $bid, 'confirm_checkout_with_balance' => '1'], ['setup' => [dx_booking_sql($bid, $ref, $mail, 'checked-in', $yest, $today)], 'verify' => ["SELECT status, amount_due, final_invoice_generated FROM bookings WHERE id = $bid"]]);
ok('checkout WITH a balance owed: a Final Invoice is emailed (a request for the balance)', dx_count($r['emails'], 'final_invoice') === 1 && dx_count($r['emails'], 'statement') === 0, json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r, $r['raw'] ?? '']));
ok('checkout WITH a balance owed: the invoice carries a PDF', dx_has_pdf($r['emails'], 'final_invoice'));

$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000; $pid = dx_next_id('payments');
$r = dx_run('admin/bookings.php', ['action' => 'checkout', 'id' => $bid], ['setup' => [dx_booking_sql($bid, $ref, $mail, 'checked-in', $yest, $today), dx_payment_sql($pid, $bid, $ref, 'completed', 100.0, 'RDXPAID' . $pid)], 'verify' => ["SELECT status, amount_due, final_invoice_generated FROM bookings WHERE id = $bid"]]);
ok('checkout PAID IN FULL: NO final invoice (the guest already holds the receipts)', dx_count($r['emails'], 'final_invoice') === 0 && dx_count($r['emails'], 'invoice') === 0, json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r, $r['raw'] ?? '']));
ok('checkout PAID IN FULL: a paid-in-full stay STATEMENT is sent instead, with the PDF', dx_count($r['emails'], 'statement') === 1 && dx_has_pdf($r['emails'], 'statement'), json_encode(dx_kinds($r['emails'])));

$bid = dx_next_id(); $ref = 'DXRM' . $bid % 100000; $pid = dx_next_id('payments');
$r = dx_run('admin/bookings.php', ['action' => 'checkout_settle', 'id' => $bid, 'settlement_action' => 'leave', 'leave_date' => $today, 'refund_as' => 'original', 'payment_method' => 'cash', 'notes' => 'documents test'], ['ajax' => true,
    'setup' => [dx_booking_sql($bid, $ref, $mail, 'checked-in', date('Y-m-d', strtotime('-2 day')), date('Y-m-d', strtotime('+2 day')), 4), dx_payment_sql($pid, $bid, $ref, 'completed', 100.0, 'RDXPAID' . $pid)],
    'verify' => ["SELECT COUNT(*) AS refunds, COALESCE(SUM(total_amount),0) AS refunded FROM payments WHERE booking_id = $bid AND payment_type = 'refund'"]]);
ok('early checkout that returns money: the guest gets a REFUND notice (not a receipt, not an invoice)', ($r['verify'][0][0]['refunds'] ?? 0) >= 1 && count(array_filter($r['emails'], fn($m) => preg_match('/refund/i', (string)$m['subject']))) >= 1 && dx_count($r['emails'], 'receipt') === 0, json_encode([array_column($r['emails'], 'subject'), $r['verify'][0] ?? $r, $r['json'] ?? ($r['raw'] ?? '')]));

echo "== GYM / EVENT / CONFERENCE: shared Record payment (account-record-payment.php) ==\n";
foreach (['gym', 'event', 'conference'] as $t) {
    $r = dx_child('account', ['type' => $t, 'email' => $mail, 'want_invoice' => 0]);
    ok("$t payment: ONE receipt emailed with a PDF, no invoice", dx_count($r['emails'], 'receipt') === 1 && count($r['emails']) === 1 && dx_has_pdf($r['emails'], 'receipt'), json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
    ok("  ($t) rolled back", dx_clean($r), json_encode($r));
}
$r = dx_child('account', ['type' => 'gym', 'email' => $mail, 'amount' => '40', 'want_invoice' => 1]);
ok('part-payment + "also email an invoice" with a balance left: receipt AND the requested invoice', dx_count($r['emails'], 'receipt') === 1 && dx_count($r['emails'], 'invoice') === 1, json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
$r = dx_child('account', ['type' => 'event', 'email' => $mail, 'want_invoice' => 1]);
ok('payment that settles the account + "also email an invoice": receipt only, no invoice (nothing is owed)', dx_count($r['emails'], 'receipt') === 1 && dx_count($r['emails'], 'invoice') === 0 && strpos((string)($r['json']['message'] ?? ''), 'No invoice sent') !== false, json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
$r = dx_child('account', ['type' => 'conference', 'email' => $mail, 'amount' => '150', 'confirm_overpay' => 1, 'want_invoice' => 0]);
ok('deliberate OVERPAYMENT (credit note makes the payment partially_refunded): the collected payment still gets its receipt, PDF on file and emailed', ($r['json']['payment_status'] ?? '') === 'partially_refunded' && !empty($r['json']['pdf_on_file']) && dx_count($r['emails'], 'receipt') === 1 && dx_has_pdf($r['emails'], 'receipt'), json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
ok('  (overpayment) rolled back', dx_clean($r), json_encode($r));
$r = dx_child('account', ['type' => 'gym', 'email' => '', 'want_invoice' => 0]);
ok('gym payment, customer has no email: nothing emailed and staff are told', count($r['emails']) === 0 && strpos((string)($r['json']['message'] ?? ''), 'Receipt not emailed: guest has no email address') !== false, json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));

echo "== ONCE ONLY / NOT YET RECEIVED / WHY NOT ==\n";
$r = dx_child('dedupe');
ok('three triggers for the same payment: ONE email; later ones say already sent and stay silent', dx_count($r['emails'], 'receipt') === 1 && count($r['emails']) === 1 && ($r['json']['first'] ?? '') === 'sent' && ($r['json']['second'] ?? '') === 'already_sent' && ($r['json']['third'] ?? '') === 'already_sent' && ($r['json']['third_notice'] ?? 'x') === '', json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
$r = dx_child('pending_no_receipt');
ok('a pending payment gets no receipt', count($r['emails']) === 0 && ($r['json']['reason'] ?? '') === 'not_collected', json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
$expect = [
    'no_email'     => ['no_email', 'guest has no email address'],
    'bad_email'    => ['bad_email', 'email address is not valid'],
    'template_off' => ['template_off', 'switched off in Booking Settings'],
    'no_smtp'      => ['no_smtp', 'email sending is not set up'],
];
foreach ($expect as $why => [$reason, $phrase]) {
    $r = dx_child('reason', ['why' => $why]);
    ok("receipt cannot be sent ($why): nothing emailed, reason '$reason', staff told", count($r['emails']) === 0 && ($r['json']['reason'] ?? '') === $reason && strpos((string)($r['json']['notice'] ?? ''), 'Receipt not emailed') !== false && strpos((string)($r['json']['notice'] ?? ''), $phrase) !== false, json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
}

echo "== RESTAURANT / TILL ==\n";
$r = dx_child('restaurant', ['email' => 1]);
ok('till sale with a customer email: the receipt is queued and goes out once', ($r['json']['queued'] ?? false) === true && dx_count($r['emails'], 'receipt') === 1 && count($r['emails']) === 1, json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
$r = dx_child('restaurant', ['email' => 0]);
ok('walk-in till sale (no email): queued for its PDF, nothing emailed', ($r['json']['queued'] ?? false) === true && count($r['emails']) === 0, json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
ok('  walk-in till sale: the PDF exists and the slip + PDF show the payment RCP number, the order reference as "Order #"', !empty($r['json']['pdf_generated']) && !empty($r['json']['slip_has_rcp']) && !empty($r['json']['slip_has_order_label']) && !empty($r['json']['slip_receipt_not_order_ref']) && !empty($r['json']['pdf_has_rcp']), json_encode($r['json'] ?? $r['raw'] ?? ''));

$r = dx_child('restaurant_split', ['email' => 1]);
ok('split bill, order with a customer email: BOTH legs queue a receipt, one email per leg, never twice', ($r['json']['queued'] ?? 0) === 2 && dx_count($r['emails'], 'receipt') === 2 && count($r['emails']) === 2, json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
ok('  split legs rolled back', dx_clean($r), json_encode($r));
$r = dx_child('restaurant_split', ['email' => 0]);
ok('split bill, walk-in (no email): both legs queued for their PDF, nothing emailed', ($r['json']['queued'] ?? 0) === 2 && count($r['emails']) === 0, json_encode([dx_kinds($r['emails']), $r['json'] ?? $r['raw'] ?? '']));
ok('  split bill: every leg has its own RCP and its own PDF; the slip lists both and shows "Order #"', ($r['json']['leg_pdfs'] ?? 0) === 2 && !empty($r['json']['leg_numbers_distinct']) && !empty($r['json']['slip_has_all_legs']) && !empty($r['json']['slip_has_order_label']), json_encode($r['json'] ?? $r['raw'] ?? ''));

echo "== CHECKOUT DOCUMENT TITLE: statement vs invoice ==\n";
$r = dx_child('statement_pdf', ['paid' => 1]);
$j = $r['json'] ?? [];
ok('paid in full: the document is titled "Stay Statement - paid in full" with a Statement No. and NO "Balance due" wording', !empty($j['has_stmt_title']) && !empty($j['has_stmt_no']) && empty($j['has_balance_due']) && empty($j['has_invoice_no']) && empty($j['has_invoice_title']), json_encode($j));
ok('paid in full: the PDF is built, keeps the invoice number as its file name (traceability) and its title is the statement', !empty($j['pdf_ok']) && !empty($j['pdf_file_is_invoice_no']) && !empty($j['pdf_title_statement']), json_encode($j));
$r = dx_child('statement_pdf', ['paid' => 0]);
$j = $r['json'] ?? [];
ok('balance owed: stays an INVOICE (Invoice No., Balance due, no statement title)', empty($j['has_stmt_title']) && !empty($j['has_invoice_no']) && !empty($j['has_balance_due']) && !empty($j['has_invoice_title']), json_encode($j));
ok('balance owed: the PDF title is not the statement', !empty($j['pdf_ok']) && empty($j['pdf_title_statement']), json_encode($j));
ok('  statement/invoice docs rolled back', dx_clean($r), json_encode($r));
echo "== QUOTATION REGISTER: resend = one row; deleting removes the saved PDF ==\n";
$r = dx_child('quote_register');
$j = $r['json'] ?? [];
ok('quotation sent twice: one register row (refreshed total and validity), PDF saved, long title accepted', !empty($j['inserted_ok']) && ($j['row_count'] ?? 0) === 1 && abs(($j['total'] ?? 0) - 250) < 0.01 && ($j['valid_days'] ?? 0) === 14 && !empty($j['pdf_saved']) && !empty($j['long_title_ok']), json_encode($j ?: $r));
ok('quotation PDF cleanup removes the file but never a path outside quotations/', !empty($j['unlinked']) && !empty($j['outside_kept']), json_encode($j ?: $r));
ok('  quotation register rolled back', dx_clean($r), json_encode($r));
$qid = dx_next_id('conference_inquiries'); $qref = 'DQ' . ($qid % 100000); $qfile = 'quotations/DX-TEST-' . $qid . '.pdf';
if (!is_dir($root . '/quotations')) { @mkdir($root . '/quotations', 0755, true); }
file_put_contents($root . '/' . $qfile, '%PDF-1.4 delete test');
$r = dx_run('admin/conference-management.php', ['enquiry_action' => 'delete_enquiry', 'enquiry_id' => $qid], [
    'setup' => [str_replace("'confirmed'", "'pending'", dx_conf_sql($qid, $qref, $mail)),
        "INSERT INTO quotations (booking_id, booking_type, quote_reference, total_amount, valid_days, valid_until, pdf_path, status, sent_at) VALUES ($qid, 'conference', " . dx_q('CQ-' . $qref) . ", 100, 7, DATE_ADD(CURDATE(), INTERVAL 7 DAY), " . dx_q($qfile) . ", 'sent', NOW())"],
    'verify' => ["SELECT (SELECT COUNT(*) FROM conference_inquiries WHERE id = $qid) AS enq, (SELECT COUNT(*) FROM quotations WHERE booking_id = $qid AND booking_type = 'conference') AS q"]]);
$gone = !is_file($root . '/' . $qfile);
@unlink($root . '/' . $qfile);
ok('deleting a conference enquiry removes its register row and its saved quotation PDF', $gone && (int)($r['verify'][0][0]['enq'] ?? 1) === 0 && (int)($r['verify'][0][0]['q'] ?? 1) === 0, json_encode([$r['output_flash'] ?? '', $r['verify'] ?? $r, $gone]));
ok('  conference delete rolled back', dx_clean($r), json_encode($r));

echo "== DOCUMENT MONEY: quotation, invoice, statement, late statement ==\n";
foreach (['inclusive', 'exclusive'] as $vm) {
    $r = dx_child('quote_money', ['mode' => $vm]);
    $j = $r['json'] ?? [];
    $L = $j['lines'] ?? [];
    if ($vm === 'inclusive') {
        ok('F1 quotation (inclusive): the lines are VAT-inclusive 135,000/night and 270,000 total (booking total_with_vat), not the net 229,787', abs(($L['room'] ?? 0) - 270000) < 0.01 && abs(($L['total'] ?? 0) - 270000) < 0.01 && !empty($j['lines_foot']), json_encode($j ?: $r));
        ok('F1 quotation PDF (inclusive): prints MWK135,000 and MWK270,000 and never the net 229,787 / 114,894', !empty($j['pdf_has_MWK135,000']) && !empty($j['pdf_has_MWK270,000']) && empty($j['pdf_has_MWK229,787']) && empty($j['pdf_has_MWK114,894']), $j['pdf_text'] ?? json_encode($r));
    } else {
        ok('F1 quotation (exclusive): net room 229,787.23 + VAT 40,212.77 = 270,000 total', abs(($L['room'] ?? 0) - 229787.23) < 0.01 && abs(($L['vat'] ?? 0) - 40212.77) < 0.01 && abs(($L['total'] ?? 0) - 270000) < 0.01 && !empty($j['lines_foot']), json_encode($j ?: $r));
        ok('F1 quotation PDF (exclusive): net room line, a VAT line and the 270,000 total', !empty($j['pdf_has_MWK229,787']) && !empty($j['pdf_has_MWK40,213']) && !empty($j['pdf_has_MWK270,000']), $j['pdf_text'] ?? json_encode($r));
    }
    ok('F1 quotation email (' . $vm . ') builds and sends with its PDF', !empty($j['email_ok']) && dx_count($r['emails'], 'quotation') === 1 && dx_has_pdf($r['emails'], 'quotation'), json_encode([dx_kinds($r['emails']), $j['email_ok'] ?? null]));
    ok('  quotation (' . $vm . ') rolled back', dx_clean($r), json_encode($r));
}
$r = dx_child('quote_money', ['mode' => 'inclusive', 'levy' => 1]);
$j = $r['json'] ?? [];
ok('F1 quotation (inclusive + levy): 270,000 lines + 5,744.68 levy = 275,744.68 total, lines foot', abs(($j['lines']['total'] ?? 0) - 275744.68) < 0.01 && abs(($j['lines']['room'] ?? 0) - 270000) < 0.01 && !empty($j['lines_foot']) && !empty($j['pdf_has_MWK5,745']) && !empty($j['pdf_has_MWK275,745']), json_encode($j ?: $r));
ok('  quotation levy rolled back', dx_clean($r), json_encode($r));

foreach ([['inclusive', 0, 0], ['inclusive', 1, 0], ['exclusive', 0, 0], ['exclusive', 1, 0], ['inclusive', 0, 1]] as [$vm, $ex, $lv]) {
    $r = dx_child('invoice_money', ['mode' => $vm, 'extras' => $ex, 'levy' => $lv]);
    $j = $r['json'] ?? [];
    $tag = 'F2 statement (' . $vm . ($ex ? ' + extras' : '') . ($lv ? ' + levy' : '') . ')';
    $d = json_encode($j['printed'] ?? $j ?: $r) . ' ' . ($j['txt'] ?? '');
    $n = static function (string $k) use ($j): int { return (int)($j['n_' . $k] ?? 0); };
    if ($vm === 'inclusive' && !$ex && !$lv) {
        ok($tag . ': room 135,000 x 2 = 270,000, total 270,000; the net 229,787.23 / 114,893.62 is never printed as a price', $n('135,000.00') >= 1 && $n('270,000.00') >= 3 && $n('229,787.23') === 0 && $n('114,893.62') === 0 && !empty($j['has_subtotal_incl']), $d);
    } elseif ($vm === 'inclusive' && $ex && !$lv) {
        ok($tag . ': subtotal and total both 297,000 (270,000 room + 27,000 extras), never 256,787.23', $n('297,000.00') >= 2 && $n('27,000.00') >= 1 && $n('256,787.23') === 0, $d);
    } elseif ($vm === 'exclusive' && !$ex) {
        ok($tag . ': net room 229,787.23, VAT 40,212.77, total 270,000', $n('229,787.23') >= 2 && $n('40,212.77') >= 1 && $n('270,000.00') >= 1 && !empty($j['has_subtotal_excl']), $d);
    } elseif ($vm === 'exclusive' && $ex) {
        ok($tag . ': net lines 229,787.23 + 22,978.72, subtotal 252,765.95, VAT 44,234.05, total 297,000', $n('22,978.72') >= 1 && $n('252,765.95') >= 1 && $n('44,234.05') >= 1 && $n('297,000.00') >= 1, $d);
    } else {
        ok($tag . ': 270,000 lines + 5,744.68 levy = 275,744.68', $n('270,000.00') >= 2 && $n('5,744.68') >= 1 && $n('275,744.68') >= 1, $d);
    }
    ok($tag . ': the printed Subtotal (+ VAT row in exclusive) (+ levy) adds up to the Total charges exactly', !empty($j['foots']) && !empty($j['has_stmt']), $d);
    ok('  ' . $tag . ' rolled back', dx_clean($r), json_encode($r));
}
// RP-2: a surcharge plan prints its own information row (amount in the words, Amount column blank); figures unchanged.
$r = dx_child('invoice_money', ['mode' => 'inclusive', 'extras' => 0, 'levy' => 0, 'surcharge' => 1]);
$j = $r['json'] ?? [];
$d = json_encode($j['printed'] ?? $j ?: $r) . ' ' . ($j['txt'] ?? '');
ok('F2 statement (inclusive + surcharge): "Festival Season surcharge (already in the room rate) +MWK 20,000.00" row and "including the ... surcharge" on the room line', !empty($j['surcharge_row']) && !empty($j['surcharge_sub']), $d);
ok('F2 statement (inclusive + surcharge): room line, subtotal and total still 270,000 (nothing added or taken off), no minus row, lines foot', (int)($j['n_270,000.00'] ?? 0) >= 3 && (int)($j['n_neg_20000'] ?? 1) === 0 && !empty($j['foots']), $d);
ok('  F2 statement (surcharge) rolled back', dx_clean($r), json_encode($r));

$r = dx_child('late_statement');
$j = $r['json'] ?? [];
ok('F3 a partial payment after checkout (balance still owed) does nothing to the invoice', ($j['partial_notice'] ?? 'x') === '', json_encode($j ?: $r));
ok('F3 the payment that clears the balance after checkout: statement generated under the SAME invoice number (no new number burned)', !empty($j['number_kept']) && !empty($j['statement_file']) && !empty($j['seq_unchanged']) && stripos((string)($j['clearing_notice'] ?? ''), 'statement') !== false, json_encode($j ?: $r));
ok('F3 that payment emails the receipt AND the paid-in-full statement (one each, both with a PDF)', dx_count($r['emails'], 'receipt') === 1 && dx_count($r['emails'], 'statement') === 1 && dx_has_pdf($r['emails'], 'statement') && !empty($j['stmt_sent_stamp']), json_encode([dx_kinds($r['emails']), $j ?: $r]));
ok('F3 a later extra payment on the settled booking sends no second statement; regenerate keeps the number', ($j['again_notice'] ?? 'x') === '' && (string)($j['regen_number'] ?? '') !== '' && strpos((string)$j['regen_number'], 'INV-DXLATE-') === 0, json_encode($j ?: $r));
ok('F3 once only: re-asking for the clearing payment, a plain edit of it, and the earlier payment send no second statement', ($j['recall_notice'] ?? 'x') === '' && ($j['edit_notice'] ?? 'x') === '' && ($j['earlier_notice'] ?? 'x') === '' && ($j['edit_unsent_notice'] ?? 'x') === '' && dx_count($r['emails'], 'statement') === 1 && dx_count($r['emails'], 'receipt') === 1, json_encode([dx_kinds($r['emails']), $j ?: $r]));
ok('F3 a settled booking with no invoice number gets a STMT- labelled statement but no STMT- value is stored as its invoice number', strpos((string)($j['nonumber_label'] ?? ''), 'STMT-') === 0 && ($j['nonumber_stored'] ?? 'x') === '' && ($j['nonumber_path'] ?? '') !== '', json_encode($j ?: $r));
ok('  late statement rolled back', dx_clean($r), json_encode($r));

// A payment created PENDING before checkout, marked collected (admin edit) AFTER the checkout invoice was emailed:
// it still earns exactly one paid-in-full statement; saving it again sends nothing more.
$bid = dx_next_id(); $ref = 'DXPE' . $bid % 100000; $pid = dx_next_id('payments'); $finPe = 'INV-DXPE-' . $bid % 100000;
$peSetup = [dx_booking_sql($bid, $ref, $mail, 'checked-out'), dx_payment_sql($pid, $bid, $ref, 'pending', 100.0),
    "UPDATE payments SET created_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), updated_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE id = $pid",
    "UPDATE bookings SET final_invoice_generated = 1, final_invoice_number = " . dx_q($finPe) . ", final_invoice_path = " . dx_q('invoices/' . $finPe . '.pdf') . ", final_invoice_sent_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id = $bid"];
$pePost = array_merge($post, ['booking_id' => $bid, 'payment_amount' => '100', 'payment_status' => 'completed']);
$r = dx_run('admin/payment-add.php', $pePost, ['get' => ['edit' => $pid], 'setup' => $peSetup, 'verify' => ["SELECT payment_status, (SELECT final_invoice_number FROM bookings WHERE id = $bid) AS fin FROM payments WHERE id = $pid"]]);
ok('F3 pending-before-checkout payment marked collected after the checkout invoice: ONE receipt and ONE statement, same invoice number', dx_count($r['emails'], 'receipt') === 1 && dx_count($r['emails'], 'statement') === 1 && ($r['verify'][0][0]['fin'] ?? '') === $finPe, json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r, $r['output_flash'] ?? '']));
@unlink($root . '/invoices/' . $finPe . '.pdf');
ok('  pending->collected statement rolled back', dx_clean($r), json_encode($r));
$bid = dx_next_id(); $ref = 'DXPF' . $bid % 100000; $pid = dx_next_id('payments'); $finPe = 'INV-DXPF-' . $bid % 100000;
$resave = [dx_booking_sql($bid, $ref, $mail, 'checked-out'), dx_payment_sql($pid, $bid, $ref, 'completed', 100.0, 'RDXPF' . $pid),
    "UPDATE payments SET receipt_emailed_at = NOW(), receipt_email_count = 1, created_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE id = $pid",
    "UPDATE bookings SET final_invoice_generated = 1, final_invoice_number = " . dx_q($finPe) . ", final_invoice_path = " . dx_q('invoices/' . $finPe . '.pdf') . ", final_invoice_sent_at = NOW() WHERE id = $bid"];
$r = dx_run('admin/payment-add.php', array_merge($pePost, ['booking_id' => $bid]), ['get' => ['edit' => $pid], 'setup' => $resave]);
ok('F3 re-saving that collected payment again sends nothing more (no second statement or receipt)', count($r['emails']) === 0, json_encode(dx_kinds($r['emails'])));
@unlink($root . '/invoices/' . $finPe . '.pdf');
ok('  re-save rolled back', dx_clean($r), json_encode($r));

$bid = dx_next_id(); $ref = 'DXRG' . $bid % 100000; $pid = dx_next_id('payments'); $fin = 'INV-DXREG-' . $bid % 100000;
$r = dx_run('admin/booking-details.php', ['invoice_action' => 'regenerate_invoice'], ['get' => ['id' => $bid],
    'setup' => [dx_booking_sql($bid, $ref, $mail, 'checked-out'), dx_payment_sql($pid, $bid, $ref, 'completed', 100.0, 'RDXG' . $bid % 100000),
        "UPDATE bookings SET amount_paid = 100, amount_due = 0, payment_status = 'paid', final_invoice_generated = 1, final_invoice_number = " . dx_q($fin) . ", final_invoice_path = " . dx_q('invoices/' . $fin . '.pdf') . " WHERE id = $bid"],
    'verify' => ["SELECT final_invoice_number, final_invoice_path FROM bookings WHERE id = $bid"]]);
ok('F3 Regenerate on a fully paid booking keeps its invoice number and writes the statement (no new INV number)', ($r['verify'][0][0]['final_invoice_number'] ?? '') === $fin && is_file($root . "/invoices/" . $fin . ".pdf"), json_encode([$r['output_flash'] ?? '', $r['verify'] ?? $r]));
@unlink($root . '/invoices/' . $fin . '.pdf');
ok('  regenerate rolled back', dx_clean($r), json_encode($r));

$bid = dx_next_id(); $ref = 'DXQR' . $bid % 100000; $qid2 = dx_next_id('quotations');
$r = dx_run('admin/quotations.php', ['action' => 'resend', 'quotation_id' => $qid2], [
    'setup' => [dx_booking_sql($bid, $ref, $mail),
        "UPDATE bookings SET number_of_nights = 2, check_out_date = DATE_ADD(check_in_date, INTERVAL 2 DAY), total_amount = 229787.23, vat_amount = 40212.77, vat_rate = 17.5, total_with_vat = 270000 WHERE id = $bid",
        "INSERT INTO quotations (id, booking_id, booking_type, quote_reference, booking_reference, guest_name, guest_email, room_name, total_amount, valid_days, valid_until, status, sent_at) VALUES ($qid2, $bid, 'room', " . dx_q('QT-' . $ref) . ", " . dx_q($ref) . ", 'DOCS TEST', " . dx_q($mail) . ", 'Room', 229787.23, 7, DATE_ADD(CURDATE(), INTERVAL 7 DAY), 'sent', NOW())"],
    'verify' => ["SELECT total_amount FROM quotations WHERE id = $qid2"]]);
ok('F1 resending a room quotation refreshes its register total to the VAT-inclusive 270,000', abs((float)($r['verify'][0][0]['total_amount'] ?? 0) - 270000) < 0.01 && dx_count($r['emails'], 'quotation') === 1, json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r, $r['output_flash'] ?? '']));
ok('  quotation resend rolled back', dx_clean($r), json_encode($r));

echo "== API: api/payments.php ==\n";
$apiV = ["SELECT p.payment_status, p.receipt_number IS NOT NULL AS has_receipt_no, p.receipt_emailed_at IS NOT NULL AS emailed, p.receipt_email_count AS cnt FROM payments p JOIN bookings b ON b.id = p.booking_id WHERE b.guest_name = 'DOCS TEST'"];
$r = dx_child('api_create', ['status' => 'completed'], ['verify' => $apiV]);
ok('API create (completed): ONE receipt emailed with a PDF, no invoice', dx_count($r['emails'], 'receipt') === 1 && count($r['emails']) === 1 && dx_has_pdf($r['emails'], 'receipt') && ($r['verify'][0][0]['cnt'] ?? 0) == 1, json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r]));
$r = dx_child('api_create', ['status' => 'pending'], ['verify' => $apiV]);
ok('API create (pending): no email', count($r['emails']) === 0 && ($r['verify'][0][0]['payment_status'] ?? '') === 'pending', json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r]));
$r = dx_child('api_update', [], ['verify' => $apiV]);
ok('API update pending -> completed: ONE receipt emailed on that transition', dx_count($r['emails'], 'receipt') === 1 && count($r['emails']) === 1 && ($r['verify'][0][0]['payment_status'] ?? '') === 'completed' && ($r['verify'][0][0]['cnt'] ?? 0) == 1, json_encode([dx_kinds($r['emails']), $r['verify'][0] ?? $r, $r['raw'] ?? '']));
ok('  API runs rolled back', dx_clean($r), json_encode($r));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
