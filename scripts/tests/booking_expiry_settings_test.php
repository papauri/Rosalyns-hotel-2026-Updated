<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); } // never runnable over the web
/**
 * Booking expiry settings (owner 2026-12-06): the per-hotel hold timers (days + hours) and the "Bookings never expire"
 * switch on Hotel Settings > Hotel details & policies > Booking expiry.
 *   php scripts/tests/booking_expiry_settings_test.php
 * Liwonde only (refuses a LIVE_TARGETS database or a site that is not Liwonde). Settings are simulated in this
 * process's memory only (never written). The one DB check (the switch clearing / restarting open hold times) runs in a
 * transaction that is always rolled back, and checks every hold time came back exactly as it was.
 */
$root = dirname(__DIR__, 2);
chdir($root);
if (stripos($root, 'Liwonde') === false) { fwrite(STDERR, "Refused: runs in the Liwonde repo only.\n"); exit(1); }
require $root . '/config/database.php';
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$live = (string)@file_get_contents($root . '/.claude/LIVE_TARGETS');
if ($dbName === '' || stripos($live, $dbName) !== false) { fwrite(STDERR, "Refused: $dbName is a live target.\n"); exit(1); }
if (stripos((string)getSetting('site_name', ''), 'liwonde') === false) { fwrite(STDERR, "Refused: site is not Liwonde.\n"); exit(1); }
require_once $root . '/admin/includes/permissions.php';
require_once $root . '/admin/includes/hotel-details-settings.php';
require_once $root . '/includes/settings-save-changed.php';
require_once $root . '/includes/auto-email-jobs.php';

$pass = 0; $fail = 0;
function check(bool $c, string $l, string $d = ''): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL $l" . ($d !== '' ? ": $d" : '') . "\n"; } }
function eq($got, $want, string $l): void { check($got === $want, $l, 'got ' . var_export($got, true) . ', want ' . var_export($want, true)); }

$KEYS = ['bookings_never_expire', 'tentative_duration_hours', 'tentative_reminder_hours', 'pending_expiry_hours',
    'unpaid_confirmed_release_hours', 'unpaid_confirmed_reminder_hours'];
$UNSET = '__rh_setting_unset__';
// In-memory only: getSetting() reads $_SITE_SETTINGS first, so nothing is written anywhere.
$memSet = static function (array $vals) use ($KEYS, $UNSET): void {
    foreach ($KEYS as $k) {
        $GLOBALS['_SITE_SETTINGS'][$k] = array_key_exists($k, $vals) ? ($vals[$k] === null ? $UNSET : (string)$vals[$k]) : $UNSET;
    }
    rh_expiry_cache_reset();
};
$memSaved = [];
foreach ($KEYS as $k) { $memSaved[$k] = $GLOBALS['_SITE_SETTINGS'][$k] ?? null; }

// ---- pure helpers
eq(rh_expiry_hours_value(null, 48, 1, 720), 48, 'value: missing = default');
eq(rh_expiry_hours_value('', 48, 1, 720), 48, 'value: blank = default');
eq(rh_expiry_hours_value('  ', 24, 1, 168), 24, 'value: spaces = default');
eq(rh_expiry_hours_value('0', 48, 1, 720), 1, 'value: below min clamped');
eq(rh_expiry_hours_value('9999', 48, 1, 720), 720, 'value: above max clamped');
eq(rh_expiry_hours_value('0', 48, 0, 720), 0, 'value: 0 kept where 0 = never');
eq(rh_expiry_hours_value('36', 48, 1, 720), 36, 'value: stored hours kept');
eq(rh_hours_label(48), '2 days', 'label: 48 = 2 days');
eq(rh_hours_label(24), '1 day', 'label: 24 = 1 day');
eq(rh_hours_label(36), '36 hours', 'label: 36 = 36 hours');
eq(rh_hours_label(1), '1 hour', 'label: 1 = 1 hour');
eq(rh_hours_label(0), '', 'label: 0 = empty');
eq(rh_hotel_details_duration_text(52), '2 days 4 hours', 'duration text: 52');
eq(rh_hotel_details_duration_text(25), '1 day 1 hour', 'duration text: 25');
eq(rh_hotel_details_duration_text(0), '0 hours', 'duration text: 0');
eq(rh_hotel_details_duration_text(5), '5 hours', 'duration text: 5');

// ---- registry: the group, its keys moved out of Stay policies, a help text on every field
$groups = rh_hotel_details_fields();
check(isset($groups['Booking expiry']), 'registry: Booking expiry group exists');
eq(array_keys($groups['Booking expiry'] ?? []), $KEYS, 'registry: the six expiry keys, switch first');
foreach (['pending_expiry_hours', 'unpaid_confirmed_release_hours', 'unpaid_confirmed_reminder_hours', 'tentative_reminder_hours'] as $k) {
    check(!isset($groups['Stay policies'][$k]), "registry: $k no longer in Stay policies");
}
foreach ($groups['Booking expiry'] ?? [] as $k => $spec) {
    check(trim((string)($spec['help'] ?? '')) !== '', "registry: $k has a help text");
}
$f = [];
foreach ($groups as $g) { $f += $g; }
eq($f['bookings_never_expire']['default'] ?? null, '0', 'registry: never expire defaults to off');

// ---- compose (days + hours -> whole hours)
$cmp = rh_hotel_details_compose_durations(['tentative_duration_hours__days' => '2', 'tentative_duration_hours__hours' => '4']);
eq($cmp['tentative_duration_hours'] ?? null, '52', 'compose: 2 days 4 hours = 52');
$cmp = rh_hotel_details_compose_durations(['pending_expiry_hours__days' => '', 'pending_expiry_hours__hours' => '6']);
eq($cmp['pending_expiry_hours'] ?? null, '6', 'compose: blank days + 6 hours = 6');
$cmp = rh_hotel_details_compose_durations(['tentative_duration_hours' => '36', 'tentative_duration_hours__days' => '9']);
eq($cmp['tentative_duration_hours'] ?? null, '36', 'compose: a posted plain hours value is left as it is');
$cmp = rh_hotel_details_compose_durations(['tentative_duration_hours__days' => '2', 'tentative_duration_hours__hours' => '0', 'tentative_duration_hours__shown' => '48']);
check(!array_key_exists('tentative_duration_hours', $cmp), 'compose: untouched field (total = shown) is not posted');
$cmp = rh_hotel_details_compose_durations(['tentative_duration_hours__days' => 'a', 'tentative_duration_hours__hours' => '1']);
eq($cmp['tentative_duration_hours'] ?? null, 'x', 'compose: non-number part = invalid');
$cmp = rh_hotel_details_compose_durations(['tentative_duration_hours__days' => '1', 'tentative_duration_hours__hours' => '-3']);
eq($cmp['tentative_duration_hours'] ?? null, 'x', 'compose: negative hours = invalid');
$cmp = rh_hotel_details_compose_durations(['tentative_duration_hours__days' => '', 'tentative_duration_hours__hours' => '']);
eq($cmp['tentative_duration_hours'] ?? null, '', 'compose: both blank = blank (refused by clean)');
check(!array_key_exists('pending_expiry_hours', rh_hotel_details_compose_durations(['check_in_time' => '2:00 PM'])), 'compose: a duration not on the form stays unposted');

// ---- clean (duration)
$c = static fn(string $k, string $v) => rh_hotel_details_clean($k, $f[$k], $v);
eq($c('tentative_duration_hours', '720')[0], '720', 'clean: hold 720 ok');
check($c('tentative_duration_hours', '721')[1] !== null, 'clean: hold above 30 days refused');
check($c('tentative_duration_hours', '0')[1] !== null, 'clean: hold 0 refused (min 1)');
check($c('tentative_duration_hours', 'x')[1] !== null, 'clean: invalid refused');
check($c('tentative_duration_hours', '')[1] !== null, 'clean: blank refused');
eq($c('pending_expiry_hours', '0')[0], '0', 'clean: pending 0 (never) ok');
eq($c('unpaid_confirmed_release_hours', '2160')[0], '2160', 'clean: release 90 days ok');
check($c('tentative_reminder_hours', '169')[1] !== null, 'clean: reminder above 7 days refused');
check(strpos((string)$c('tentative_duration_hours', '721')[1], 'from 1 hour to 30 days') !== false, 'clean: message in days/hours', (string)$c('tentative_duration_hours', '721')[1]);
eq($c('bookings_never_expire', '1')[0], '1', 'clean: switch on ok');
check($c('bookings_never_expire', 'yes')[1] !== null, 'clean: switch junk refused');

// ---- defaults: missing / blank settings reproduce the old behaviour
// The switch is simulated through its per-request copy ($GLOBALS['rh_expiry_cache']['never']), never written.
$memSet([]);
$GLOBALS['rh_expiry_cache']['never'] = false;
eq(rh_tentative_duration_hours(), 48, 'default: hold 48 when missing');
eq(rh_tentative_reminder_hours(), 24, 'default: reminder 24 when missing');
eq(rh_unpaid_release_hours(), 0, 'default: release 0 (off) when missing');
eq(rh_unpaid_reminder_hours(), 24, 'default: pay reminder 24 when missing');
$memSet(['tentative_duration_hours' => '', 'tentative_reminder_hours' => '', 'unpaid_confirmed_release_hours' => '']);
$GLOBALS['rh_expiry_cache']['never'] = false;
eq(rh_tentative_duration_hours(), 48, 'default: hold 48 when blank');
eq(rh_tentative_reminder_hours(), 24, 'default: reminder 24 when blank');
eq(rh_unpaid_release_hours(), 0, 'default: release 0 when blank');
eq(rh_pending_expiry_hours(null) >= 0, true, 'pending reader returns hours from the DB');

// ---- switch OFF: timers apply
$memSet(['tentative_duration_hours' => '36', 'tentative_reminder_hours' => '12', 'unpaid_confirmed_release_hours' => '72', 'unpaid_confirmed_reminder_hours' => '24']);
$GLOBALS['rh_expiry_cache']['never'] = false;
$GLOBALS['rh_expiry_cache']['pending'] = 30; // the pending reader reads site_settings directly; its cached copy stands in
eq(rh_tentative_duration_hours(), 36, 'off: hold follows the setting');
eq(rh_tentative_reminder_hours(), 12, 'off: reminder follows the setting');
eq(rh_unpaid_release_hours(), 72, 'off: release follows the setting');
eq(rh_pending_expiry_hours(), 30, 'off: pending follows the setting');
$exp = rh_new_hold_expires_at();
check(is_string($exp) && abs(strtotime((string)$exp) - (time() + 36 * 3600)) <= 5, 'off: a new hold expires now + 36 hours', (string)$exp);

// ---- switch ON: nothing lapses
$GLOBALS['rh_expiry_cache'] = ['never' => true];
check(rh_bookings_never_expire($pdo) === true, 'on: switch read');
eq(rh_new_hold_expires_at(), null, 'on: a new hold has no expiry time');
eq(rh_pending_expiry_hours($pdo), 0, 'on: pending never lapses');
eq(rh_unpaid_release_hours(), 0, 'on: pay-by release off');
eq(rh_tentative_duration_hours(), 36, 'on: the stored hold length is kept (only hidden)');
$zero = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
eq(rh_job_tentative_hold_reminder($pdo, ['test_mode' => true]), $zero, 'on: hold reminder job does nothing');
eq(rh_job_tentative_expired_notice($pdo, ['test_mode' => true]), $zero, 'on: tentative expired notice job does nothing');
eq(rh_job_pending_expired_notice($pdo, ['test_mode' => true]), $zero, 'on: pending expired notice job does nothing');
eq(rh_job_unpaid_confirmed_reminder($pdo, ['test_mode' => true]), $zero, 'on: unpaid reminder job does nothing');
eq(rh_job_unpaid_confirmed_release($pdo, ['test_mode' => true]), $zero, 'on: unpaid release job does nothing');
rh_expiry_cache_reset();
check(!isset($GLOBALS['rh_expiry_cache']), 'cache reset clears the per-request copies');

// ---- cross-check (current values in memory: hold 48, reminder 24, release 0, pay reminder 24)
$memSet(['tentative_duration_hours' => '48', 'tentative_reminder_hours' => '24', 'unpaid_confirmed_release_hours' => '0', 'unpaid_confirmed_reminder_hours' => '24']);
check(rh_hotel_details_expiry_crosscheck(['tentative_reminder_hours' => '48']) !== '', 'cross: reminder = hold refused');
check(rh_hotel_details_expiry_crosscheck(['tentative_duration_hours' => '24']) !== '', 'cross: hold lowered to the reminder refused');
eq(rh_hotel_details_expiry_crosscheck(['tentative_duration_hours' => '72', 'tentative_reminder_hours' => '48']), '', 'cross: both changed, reminder shorter: ok');
check(rh_hotel_details_expiry_crosscheck(['unpaid_confirmed_release_hours' => '24']) !== '', 'cross: release = pay reminder refused');
eq(rh_hotel_details_expiry_crosscheck(['unpaid_confirmed_release_hours' => '48']), '', 'cross: release longer than pay reminder ok');
eq(rh_hotel_details_expiry_crosscheck(['unpaid_confirmed_reminder_hours' => '30']), '', 'cross: release off (0), any pay reminder ok');
eq(rh_hotel_details_expiry_crosscheck(['unpaid_confirmed_release_hours' => '48', 'unpaid_confirmed_reminder_hours' => '0']), '', 'cross: pay reminder 0 = none, ok');
$memSet(['tentative_duration_hours' => '48', 'tentative_reminder_hours' => '60', 'unpaid_confirmed_release_hours' => '0', 'unpaid_confirmed_reminder_hours' => '24']);
eq(rh_hotel_details_expiry_crosscheck(['check_in_time' => '2:00 PM']), '', 'cross: a bad stored pair never blocks a save of other fields');
eq(rh_hotel_details_expiry_crosscheck(['tentative_duration_hours' => '48']), '', 'cross: unchanged pair value is not checked');

// ---- the save: refusals write nothing, untouched fields = no changes
$admin = (int)$pdo->query("SELECT id FROM admin_users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
$memSet(['tentative_duration_hours' => '48', 'tentative_reminder_hours' => '24', 'unpaid_confirmed_release_hours' => '0', 'unpaid_confirmed_reminder_hours' => '24']);
$base = json_encode(rh_settings_base_map($pdo, rh_hotel_details_base_spec()));
$untouched = ['_settings_base' => $base];
foreach (['tentative_duration_hours' => 48, 'tentative_reminder_hours' => 24, 'unpaid_confirmed_release_hours' => 0, 'unpaid_confirmed_reminder_hours' => 24] as $k => $h) {
    $untouched[$k . '__days'] = (string)intdiv($h, 24);
    $untouched[$k . '__hours'] = (string)($h % 24);
    $untouched[$k . '__shown'] = (string)$h;
}
$pdo->beginTransaction(); // a regression must never leave a value behind: every save below is rolled back
try {
[$msg, $err] = rh_hotel_details_save($untouched, ['id' => $admin, 'username' => 'test']);
check($err === '' && $msg === 'No changes to save.', 'save: untouched duration fields = no changes', "$msg|$err");
[$msg, $err] = rh_hotel_details_save(['tentative_reminder_hours__days' => '2', 'tentative_reminder_hours__hours' => '0', 'tentative_reminder_hours__shown' => '24', '_settings_base' => $base], ['id' => $admin, 'username' => 'test']);
check($msg === '' && strpos($err, 'must be shorter than the hold') !== false && strpos($err, 'Nothing was saved') !== false, 'save: reminder >= hold refused as a whole', "$msg|$err");
[$msg, $err] = rh_hotel_details_save(['tentative_duration_hours__days' => '40', 'tentative_duration_hours__hours' => '0', '_settings_base' => $base], ['id' => $admin, 'username' => 'test']);
check($msg === '' && strpos($err, 'Tentative hold lasts') !== false, 'save: hold above 30 days refused by name', "$msg|$err");
check($pdo->inTransaction(), 'save: still inside the test transaction (the save never commits a caller transaction)');
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
}

// ---- the card
$memSet(['bookings_never_expire' => '1', 'tentative_duration_hours' => '52', 'tentative_reminder_hours' => '24', 'unpaid_confirmed_release_hours' => '0', 'unpaid_confirmed_reminder_hours' => '24']);
ob_start(); rh_hotel_details_render(['id' => $admin], 'tok'); $html = (string)ob_get_clean();
check(strpos($html, 'id="booking-expiry"') !== false, 'card: Booking expiry section has its stable id');
check(preg_match('/data-expiry-on-note>/', $html) === 1, 'card on: the never-expire note shows');
check(preg_match('/data-expiry-timer[^>]*style="display:none"/', $html) === 1, 'card on: the timers are hidden (values kept)');
check(strpos($html, 'name="tentative_duration_hours__days"') !== false && strpos($html, 'value="2"') !== false, 'card: hold shown as days + hours');
$memSet(['bookings_never_expire' => '0', 'tentative_duration_hours' => '52']);
ob_start(); rh_hotel_details_render(['id' => $admin], 'tok'); $html = (string)ob_get_clean();
check(preg_match('/data-expiry-on-note style="display:none"/', $html) === 1, 'card off: the note is hidden');
check(preg_match('/data-expiry-timer[^>]*style="display:none"/', $html) === 0, 'card off: the timers show');
check(strpos($html, 'data-dur-total') !== false, 'card: live total line present');

// ---- the switch moves open hold times (rolled back; every hold time checked to be exactly as it was)
$memSet(['tentative_duration_hours' => '48']);
$GLOBALS['rh_expiry_cache'] = ['never' => false];
$snap = static function () use ($pdo): array {
    return $pdo->query("SELECT id, tentative_expires_at FROM bookings WHERE status = 'tentative' ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
};
$auditReady = function_exists('auditTableExists') ? auditTableExists($pdo, 'booking_audit_log') : true;
if (!$auditReady) {
    echo "SKIP switch DB check: booking_audit_log missing (its lazy CREATE would end the test transaction).\n";
} else {
    $before = $snap();
    $pdo->beginTransaction();
    try {
        $stamped = count(array_filter($before, static fn($v) => $v !== null));
        $nOn = rh_hold_times_apply_switch($pdo, true, 'booking_expiry_settings_test (rolled back)');
        check($pdo->inTransaction(), 'switch on: still inside the test transaction');
        eq($nOn, min(500, $stamped), 'switch on: every stamped hold cleared');
        eq((int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'tentative' AND tentative_expires_at IS NOT NULL")->fetchColumn(), max(0, $stamped - 500), 'switch on: no open hold keeps a time');
        $nOff = rh_hold_times_apply_switch($pdo, false, 'booking_expiry_settings_test (rolled back)');
        check($pdo->inTransaction(), 'switch off: still inside the test transaction');
        eq($nOff, min(500, count($before)), 'switch off: every hold without a time restarted');
        $late = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'tentative' AND (tentative_expires_at IS NULL OR tentative_expires_at < DATE_ADD(NOW(), INTERVAL 47 HOUR))")->fetchColumn();
        eq($late, max(0, count($before) - 500), 'switch off: restarted holds run 48 hours from now');
    } finally {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
    }
    eq($snap(), $before, 'switch: every hold time back exactly as it was after rollback');
}

// put this process's memory back (nothing was ever written)
foreach ($memSaved as $k => $v) { if ($v === null) { unset($GLOBALS['_SITE_SETTINGS'][$k]); } else { $GLOBALS['_SITE_SETTINGS'][$k] = $v; } }
rh_expiry_cache_reset();

echo "booking_expiry_settings: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
