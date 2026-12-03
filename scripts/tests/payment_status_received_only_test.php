<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
/**
 * Record payment = money received (owner 2026-12-04, "option 1"). Run from the TEST hotel's root only (Liwonde):
 *   php scripts/tests/payment_status_received_only_test.php
 * Every page run goes through scripts/tests/page_harness.php: one outer transaction that never commits and is rolled
 * back; seed guests have no email address.
 *   (a)/(b) a NEW payment posted as partial / pending is stored completed, counted, has a receipt number, part payment;
 *   (c) a full-amount new payment is full_payment (posted 'paid' / 'cancelled' are ignored too);
 *   (d) a pending entry edited to "Money received" becomes completed, counted, receipt issued, balance drops;
 *   (e) a partial entry edited to "Cancel this entry" is cancelled and stays uncounted; any other status is refused;
 *   (f) a received (completed) entry is never edited on this form (redirect to its details page, no status choice);
 *   screens: the new form has no status choice ("Received"); a pending entry offers only the two plain choices.
 */
$root = dirname(__DIR__, 2);
chdir($root);
require_once $root . '/config/database.php';
if (stripos((string)DB_NAME, 'rosalyn') !== false) { // Rosalyn's is LIVE: DB tests run at the test hotel only
    fwrite(STDERR, "Refused: run this test from the Liwonde (test hotel) folder only.\n");
    exit(2);
}
$harness = $root . '/scripts/tests/page_harness.php';
function psr_pdf_set(string $root): array {
    $set = [];
    foreach (['invoices', 'credit-notes', 'receipts'] as $d) {
        if (!is_dir($root . '/' . $d)) { continue; }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $d, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && strtolower($f->getExtension()) === 'pdf') { $set[$f->getPathname()] = true; }
        }
    }
    return $set;
}
$psrPdfBefore = psr_pdf_set($root);
register_shutdown_function(function () use ($root, $psrPdfBefore) { // only PDFs this run wrote; files from before are never touched
    foreach (array_diff_key(psr_pdf_set($root), $psrPdfBefore) as $f => $_) {
        for ($i = 0; $i < 10 && is_file($f) && !@unlink($f); $i++) { usleep(300000); clearstatcache(true, $f); }
    }
});
$pass = 0; $fail = 0;
function ok(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "[PASS] $name\n"; } else { $fail++; echo "[FAIL] $name" . ($detail !== '' ? ": $detail" : '') . "\n"; }
}
// The refusal as printed in the re-shown form's toast list (JSON with each quote escaped as backslash-u0022).
define('PSR_REFUSED', str_replace('"', chr(92) . 'u0022', 'Choose "Money received" or "Cancel this entry". Nothing was changed.'));
/** The message staff see: the redirect alert, or the alert printed on the re-shown form. */
function psr_msg(array $r): string { return (string)($r['session']['alert']['message'] ?? '') . ' ' . implode(' ', (array)($r['output_flash'] ?? [])); }
function psr_q(string $v): string { return "'" . str_replace("'", "''", $v) . "'"; }
function psr_bq(string $ref): string { return "(SELECT id FROM bookings WHERE booking_reference = " . psr_q($ref) . ")"; }
function psr_run(string $page, array $post, array $opts, string $ref, ?string $payRef = null): array {
    global $harness;
    $vars = ['bid' => "SELECT id FROM bookings WHERE booking_reference = " . psr_q($ref)];
    if ($payRef !== null) { $vars['pid'] = "SELECT id FROM payments WHERE payment_reference = " . psr_q($payRef); }
    $cfg = json_encode(['post' => $post, 'get' => $opts['get'] ?? [], 'method' => $opts['method'] ?? 'POST', 'verify' => $opts['verify'] ?? [],
        'setup' => $opts['setup'] ?? [], 'grep' => $opts['grep'] ?? [], 'vars' => $vars, 'session_keys' => ['alert'],
        'dump_html' => $opts['dump_html'] ?? '']);
    $tmp = tempnam(sys_get_temp_dir(), 'psr');
    file_put_contents($tmp, base64_encode($cfg));
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harness) . ' ' . escapeshellarg($page) . ' ' . escapeshellarg('@' . $tmp) . ' 2>&1');
    @unlink($tmp);
    $res = ['error' => 'no result', 'raw' => substr((string)$out, -800), 'rolled_back' => false];
    if (preg_match('/@@RESULT@@(.*)$/m', (string)$out, $m)) { $r = json_decode($m[1], true); if (is_array($r)) { $res = $r; } }
    if (empty($res['rolled_back']) || !empty($res['leak']) || !empty($res['marker_lost'])) {
        echo "HARNESS PROBLEM: " . json_encode(array_intersect_key($res, ['rolled_back' => 1, 'leak' => 1, 'marker_lost' => 1, 'raw' => 1, 'error' => 1])) . "\n";
    }
    return $res;
}
/** A confirmed one-night 100.00 room (no VAT, no levy, no email address), owing 100. */
function psr_booking_sql(string $ref): string {
    $in = date('Y-m-d', strtotime('+20 day')); $out = date('Y-m-d', strtotime('+21 day'));
    return "INSERT INTO bookings (booking_reference, room_id, guest_name, guest_email, guest_phone, guest_country, number_of_guests, adult_guests, child_guests,
            child_price_multiplier, check_in_date, check_out_date, number_of_nights, total_amount, child_supplement_total, tourism_levy_amount, tourism_levy_percent,
            vat_rate, vat_amount, total_with_vat, special_requests, status, payment_status, is_tentative, occupancy_type, client_uuid, amount_paid, amount_due, created_at)
        VALUES (" . psr_q($ref) . ", (SELECT id FROM rooms ORDER BY id LIMIT 1), 'RECEIVED ONLY TEST', '', '+265000000009', 'Malawi', 2, 2, 0, 50, " . psr_q($in) . ", " . psr_q($out)
        . ", 1, 100, 0, 0, 0, 0, 0, 100, 'received-only test', 'confirmed', 'unpaid', 0, 'double', " . psr_q(bin2hex(random_bytes(16))) . ", 0, 100, NOW())";
}
/** An existing payment row on that booking (pending / partial: no receipt number; completed: with one). */
function psr_pay_sql(string $ref, string $payRef, string $status, float $amount): string {
    $legacy = in_array($status, ['completed', 'paid'], true) ? 'completed' : ($status === 'cancelled' ? 'failed' : 'pending');
    $receipt = in_array($status, ['completed', 'paid'], true) ? psr_q('R' . $payRef) : 'NULL';
    return "INSERT INTO payments (payment_reference, booking_type, booking_id, booking_reference, payment_date, payment_amount, vat_rate, vat_amount, total_amount,
            payment_method, payment_type, payment_status, status, receipt_number, created_at)
        VALUES (" . psr_q($payRef) . ", 'room', " . psr_bq($ref) . ", " . psr_q($ref) . ", CURDATE(), $amount, 0, 0, $amount, 'cash', 'partial_payment', "
        . psr_q($status) . ", " . psr_q($legacy) . ", $receipt, NOW())";
}
function psr_state(string $ref): array {
    $bid = psr_bq($ref);
    return ["SELECT amount_paid, amount_due FROM bookings WHERE id = $bid",
            "SELECT payment_reference, payment_status, status, payment_type, receipt_number, total_amount FROM payments
              WHERE booking_type = 'room' AND booking_id = $bid AND COALESCE(payment_type,'') <> 'refund' ORDER BY id"];
}
$near = static function ($a, $b): bool { return abs((float)$a - (float)$b) <= BALANCE_TOLERANCE + 0.001; };
$today = date('Y-m-d');
$post = static function (string $amt, string $status, array $x = []) use ($today): array {
    return array_merge(['booking_type' => 'room', 'booking_id' => '{bid}', 'payment_amount' => $amt, 'payment_date' => $today, 'payment_method' => 'cash',
        'payment_status' => $status, 'transaction_reference' => '', 'notes' => '', 'cc_emails' => ''], $x);
};
$ref = static function (): string { return 'PSR' . random_int(100000, 999999); };

echo "== (a)(b) new payment: a posted part / pending status is ignored ==\n";
foreach (['partial', 'pending'] as $posted) {
    $r1 = $ref();
    $r = psr_run('admin/payment-add.php', $post('40', $posted), ['setup' => [psr_booking_sql($r1)], 'verify' => psr_state($r1)], $r1);
    $b = $r['verify'][0][0] ?? []; $rows = $r['verify'][1] ?? []; $p = $rows[0] ?? [];
    ok("posted $posted: one row stored as completed (legacy status completed)", count($rows) === 1 && ($p['payment_status'] ?? '') === 'completed' && ($p['status'] ?? '') === 'completed',
        json_encode([$rows, $r['session']['alert'] ?? null, $r['raw'] ?? null]));
    ok("  ... receipt number issued", !empty($p['receipt_number']), json_encode($p));
    ok("  ... part payment (40 of 100) = partial_payment", ($p['payment_type'] ?? '') === 'partial_payment', json_encode($p));
    ok("  ... counted: paid 40, owes 60", $near($b['amount_paid'] ?? -1, 40) && $near($b['amount_due'] ?? -1, 60), json_encode($b));
}

echo "== (c) new payment for the full amount ==\n";
foreach (['paid', 'cancelled'] as $posted) {
    $r1 = $ref();
    $r = psr_run('admin/payment-add.php', $post('100', $posted), ['setup' => [psr_booking_sql($r1)], 'verify' => psr_state($r1)], $r1);
    $b = $r['verify'][0][0] ?? []; $p = $r['verify'][1][0] ?? [];
    ok("posted $posted, 100 of 100: completed + full_payment + receipt", ($p['payment_status'] ?? '') === 'completed' && ($p['payment_type'] ?? '') === 'full_payment' && !empty($p['receipt_number']),
        json_encode([$r['verify'][1] ?? null, $r['session']['alert'] ?? null, $r['raw'] ?? null]));
    ok("  ... owes 0", $near($b['amount_due'] ?? -1, 0) && $near($b['amount_paid'] ?? -1, 100), json_encode($b));
}
$r1 = $ref();
$r = psr_run('admin/payment-add.php', array_diff_key($post('100', 'completed'), ['payment_status' => 1]), ['setup' => [psr_booking_sql($r1)], 'verify' => psr_state($r1)], $r1);
$p = $r['verify'][1][0] ?? [];
ok('no status posted at all: stored completed (the default is no longer pending)', ($p['payment_status'] ?? '') === 'completed', json_encode([$r['verify'][1] ?? null, $r['raw'] ?? null]));

echo "== (d) pending entry -> Money received ==\n";
$r1 = $ref(); $pr = 'PSRP' . random_int(100000, 999999);
$r = psr_run('admin/payment-add.php', $post('40', 'completed'), ['get' => ['edit' => '{pid}'], 'setup' => [psr_booking_sql($r1), psr_pay_sql($r1, $pr, 'pending', 40.0)],
    'verify' => psr_state($r1)], $r1, $pr);
$b = $r['verify'][0][0] ?? []; $p = $r['verify'][1][0] ?? [];
ok('pending -> completed (legacy completed)', ($p['payment_status'] ?? '') === 'completed' && ($p['status'] ?? '') === 'completed', json_encode([$p, $r['session']['alert'] ?? null, $r['raw'] ?? null]));
ok('  ... receipt number issued', !empty($p['receipt_number']), json_encode($p));
ok('  ... counted: balance 100 -> 60, paid 40', $near($b['amount_due'] ?? -1, 60) && $near($b['amount_paid'] ?? -1, 40), json_encode($b));
ok('  ... success message', stripos((string)($r['session']['alert']['message'] ?? ''), 'Payment updated successfully') !== false, json_encode($r['session']['alert'] ?? null));

foreach (['partial', 'pending', 'paid', ''] as $posted) {
    $r1 = $ref(); $pr = 'PSRP' . random_int(100000, 999999);
    $r = psr_run('admin/payment-add.php', $post('40', $posted), ['get' => ['edit' => '{pid}'], 'setup' => [psr_booking_sql($r1), psr_pay_sql($r1, $pr, 'pending', 40.0)],
        'verify' => psr_state($r1), 'grep' => [PSR_REFUSED]], $r1, $pr);
    $p = $r['verify'][1][0] ?? [];
    ok("pending entry, posted '" . $posted . "': refused, still pending, no receipt", ($p['payment_status'] ?? '') === 'pending' && empty($p['receipt_number'])
        && !empty($r['found'][PSR_REFUSED]),
        json_encode([$p, $r['found'] ?? null, psr_msg($r)]));
}

echo "== (e) partial entry -> Cancel this entry ==\n";
$r1 = $ref(); $pr = 'PSRP' . random_int(100000, 999999);
$r = psr_run('admin/payment-add.php', $post('40', 'cancelled'), ['get' => ['edit' => '{pid}'], 'setup' => [psr_booking_sql($r1), psr_pay_sql($r1, $pr, 'partial', 40.0)],
    'verify' => psr_state($r1)], $r1, $pr);
$b = $r['verify'][0][0] ?? []; $p = $r['verify'][1][0] ?? [];
ok('partial -> cancelled (legacy failed), no receipt', ($p['payment_status'] ?? '') === 'cancelled' && ($p['status'] ?? '') === 'failed' && empty($p['receipt_number']),
    json_encode([$p, $r['session']['alert'] ?? null, $r['raw'] ?? null]));
ok('  ... not counted: paid 0, owes 100', $near($b['amount_paid'] ?? -1, 0) && $near($b['amount_due'] ?? -1, 100), json_encode($b));

$r1 = $ref(); $pr = 'PSRP' . random_int(100000, 999999);
$r = psr_run('admin/payment-add.php', $post('40', 'completed'), ['get' => ['edit' => '{pid}'], 'setup' => [psr_booking_sql($r1), psr_pay_sql($r1, $pr, 'cancelled', 40.0)],
    'verify' => psr_state($r1)], $r1, $pr);
$p = $r['verify'][1][0] ?? [];
ok('cancelled entry posted as completed: refused, stays cancelled', ($p['payment_status'] ?? '') === 'cancelled' && empty($p['receipt_number']), json_encode([$p, psr_msg($r)]));

echo "== (f) a received entry is never edited on this form ==\n";
$r1 = $ref(); $pr = 'PSRC' . random_int(100000, 999999);
$r = psr_run('admin/payment-add.php', [], ['method' => 'GET', 'get' => ['edit' => '{pid}'], 'setup' => [psr_booking_sql($r1), psr_pay_sql($r1, $pr, 'completed', 40.0)],
    'grep' => ['id="pa-status"', 'value="pending"', 'value="partial"']], $r1, $pr);
ok('completed entry: sent to its details page (corrected there with a reason)', stripos((string)($r['session']['alert']['message'] ?? ''), 'received') !== false
    && empty($r['found']['id="pa-status"']), json_encode([$r['session']['alert'] ?? null, $r['found'] ?? null, $r['bytes'] ?? null]));
$r = psr_run('admin/payment-add.php', $post('40', 'pending'), ['get' => ['edit' => '{pid}'], 'setup' => [psr_booking_sql($r1), psr_pay_sql($r1, $pr, 'completed', 40.0)],
    'verify' => psr_state($r1)], $r1, $pr);
$p = $r['verify'][1][0] ?? [];
ok('completed entry posted as pending: refused, stays completed', ($p['payment_status'] ?? '') === 'completed', json_encode([$p, psr_msg($r)]));

echo "== screens ==\n";
$dump = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psr_new_form.html';
$r1 = $ref();
$r = psr_run('admin/payment-add.php', [], ['method' => 'GET', 'dump_html' => $dump, 'setup' => [psr_booking_sql($r1)],
    'grep' => ['<input type="hidden" id="pa-status" name="payment_status" value="completed">', '<p class="pa-static">Received</p>',
        'Record only money that has arrived. Part or full payment is worked out from the amount.', '<select id="pa-status"', 'value="partial"', 'value="pending"', 'Choose…']], $r1);
$f = $r['found'] ?? [];
ok('new form: status is a hidden "completed" shown as "Received" with the ? helper', !empty($f['<input type="hidden" id="pa-status" name="payment_status" value="completed">'])
    && !empty($f['<p class="pa-static">Received</p>']) && !empty($f['Record only money that has arrived. Part or full payment is worked out from the amount.']), json_encode($f));
ok('new form: no status select, no Pending / Partial', empty($f['<select id="pa-status"']) && empty($f['value="partial"']) && empty($f['value="pending"']), json_encode($f));

$dump2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psr_edit_form.html';
$r1 = $ref(); $pr = 'PSRP' . random_int(100000, 999999);
$r = psr_run('admin/payment-add.php', [], ['method' => 'GET', 'dump_html' => $dump2, 'get' => ['edit' => '{pid}'], 'setup' => [psr_booking_sql($r1), psr_pay_sql($r1, $pr, 'partial', 40.0)]], $r1, $pr);
$html = is_file($dump2) ? (string)file_get_contents($dump2) : '';
preg_match('#<select id="pa-status".*?</select>#s', $html, $m);
$opts = [];
if (!empty($m[0]) && preg_match_all('#<option value="([^"]*)"[^>]*>\s*(.*?)\s*</option>#s', $m[0], $om, PREG_SET_ORDER)) { foreach ($om as $o) { $opts[$o[1]] = $o[2]; } }
ok('partial entry edit: only "Choose…", "Money received", "Cancel this entry"', $opts === ['' => 'Choose…', 'completed' => 'Money received', 'cancelled' => 'Cancel this entry'], json_encode($opts ?: substr($html, 0, 300)));
ok('  ... nothing preselected but the placeholder', !empty($m[0]) && preg_match('#<option value="" selected disabled>#', $m[0]) === 1 && substr_count($m[0], 'selected') === 1, (string)($m[0] ?? ''));
echo "html dumps: $dump | $dump2\n";

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
