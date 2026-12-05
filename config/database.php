<?php

/**
 * Database Configuration
 * Hotel Website - Database Connection
 * Supports both LOCAL and PRODUCTION environments
 */

// Include caching system first
require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/../includes/system-logger.php';

// Database configuration — the project's .env file is the single source.
// .env (gitignored, at the project root; see .env.example) is read here. Keys it defines
// win over variables exported elsewhere, so one hotel can never pick up another hotel's
// DB_* values. Without a .env, server environment variables (OS / cPanel) are used.
// Every KEY=value in .env is also exposed via getenv()/$_ENV (e.g. APP_ENCRYPTION_SALT).
$_envFile = dirname(__DIR__) . '/.env';
if (is_readable($_envFile)) {
    foreach (file($_envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $_envLine) {
        $_envLine = trim($_envLine);
        if ($_envLine === '' || $_envLine[0] === '#' || strpos($_envLine, '=') === false) {
            continue;
        }
        [$_envKey, $_envVal] = explode('=', $_envLine, 2);
        $_envKey = trim(preg_replace("/^\xEF\xBB\xBF/", '', $_envKey)); // strip a UTF-8 BOM
        $_envVal = trim($_envVal);
        if (strlen($_envVal) >= 2 && ($_envVal[0] === '"' || $_envVal[0] === "'") && substr($_envVal, -1) === $_envVal[0]) {
            $_envVal = substr($_envVal, 1, -1);
        }
        if ($_envKey !== '') {
            putenv($_envKey . '=' . $_envVal);
            $_ENV[$_envKey] = $_envVal;
        }
    }
    unset($_envLine, $_envKey, $_envVal);
}

$db_host    = getenv('DB_HOST') ?: '';
$db_name    = getenv('DB_NAME') ?: '';
$db_user    = getenv('DB_USER') ?: '';
$db_pass    = getenv('DB_PASS') ?: '';
$db_port    = getenv('DB_PORT') ?: '3306';
$db_charset = 'utf8mb4';

// Validate that credentials are set
if (empty($db_host) || empty($db_name) || empty($db_user)) {
    $hint = file_exists($_envFile)
        ? 'A .env file was found at ' . $_envFile . ' but DB_HOST / DB_NAME / DB_USER are empty or missing in it (check the key names and that the file was saved with values).'
        : 'No .env file found at the project root (' . dirname(__DIR__) . '). '
        . 'Create one from .env.example and fill in your credentials, or set '
        . 'DB_HOST / DB_NAME / DB_USER / DB_PASS as server environment variables.';
    die('Database credentials not configured. ' . $hint);
}

// Define database constants
define('DB_HOST', $db_host);
define('DB_PORT', $db_port);
define('DB_NAME', $db_name);
define('DB_USER', $db_user);
define('DB_PASS', $db_pass);
define('DB_CHARSET', $db_charset);

// Monetary comparison tolerance — amounts within this range of zero are
// treated as settled/zero to avoid floating-point rounding artifacts.
// Use this constant everywhere balance-due and payment-status logic compares
// a computed amount against zero. Never compare raw float == 0.
if (!defined('BALANCE_TOLERANCE')) {
    define('BALANCE_TOLERANCE', 0.01);
}

// Opt-in connection diagnostics. These logged the host/db/user on EVERY request,
// which floods the production error log with noise (and repeats the credentials
// hostname each hit). Set DB_DEBUG=1 in the environment to re-enable while
// troubleshooting. Connection FAILURES are always logged below regardless.
$dbDebug = in_array(strtolower((string)getenv('DB_DEBUG')), ['1', 'true', 'on', 'yes'], true);

/**
 * Whether application code may migrate the schema on a normal request.
 *
 * Default OFF. Schema changes belong in admin/migrations/ where a failure is
 * visible; a CREATE/ALTER issued from a page request sits inside a catch block
 * and fails silently, which is how `room_inspections` stayed missing while the
 * code depending on it quietly returned empty results.
 */
if (!function_exists('rh_auto_migrate_enabled')) {
    function rh_auto_migrate_enabled(): bool
    {
        static $enabled = null;
        if ($enabled === null) {
            $enabled = in_array(
                strtolower((string)getenv('RH_ALLOW_AUTO_MIGRATE')),
                ['1', 'true', 'on', 'yes'],
                true
            );
        }
        return $enabled;
    }
}

// Hotel timezone (owner decision 2026-10-02): PHP and the MySQL session both run on
// Malawi time so NOW(), date() and every stored DATETIME agree. HOTEL_TIMEZONE overrides.
if (!defined('RH_TIMEZONE')) {
    $rhTz = trim((string)(getenv('HOTEL_TIMEZONE') ?: 'Africa/Blantyre'));
    define('RH_TIMEZONE', in_array($rhTz, timezone_identifiers_list(), true) ? $rhTz : 'Africa/Blantyre');
    unset($rhTz);
}
date_default_timezone_set(RH_TIMEZONE);
require_once __DIR__ . '/../includes/user-timezone.php';
require_once __DIR__ . '/../includes/cancellation-policy.php'; // functions only (cancellation & no-show policies)
require_once __DIR__ . '/../includes/booking-pay-state.php'; // pure: a booking's payment status from its money (step 8i)
require_once __DIR__ . '/../includes/room-status-rules.php'; // pure: room status rules (checkout target, check-in hard block, step 12a)

// Create PDO connection with performance optimizations
try {
    // Diagnostic logging (opt-in only)
    if ($dbDebug) {
        error_log("Database Connection Attempt:");
        error_log("  Host: " . DB_HOST);
        error_log("  Port: " . DB_PORT);
        error_log("  Database: " . DB_NAME);
        error_log("  User: " . DB_USER);
        error_log("  Environment Variables Set: " . (getenv('DB_HOST') ? 'YES' : 'NO'));
    }

    $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => false, // Disabled for remote DB to prevent connection pooling issues
        PDO::ATTR_TIMEOUT => 10, // Connection timeout in seconds (increased for remote DB)
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true, // Buffer results for better performance
    ];

    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);

    // Set timezone after connection
    $pdo->exec("SET time_zone = '" . (new DateTime('now'))->format('P') . "'"); // e.g. +02:00 (no DST in Malawi)

    // Strict SQL (owner decision 2026-10-03): a value that does not fit its column raises an
    // error instead of being silently truncated or replaced. The server default lacks
    // STRICT_TRANS_TABLES and cannot be changed on shared hosting, so it is set per connection.
    // Emergency switch: HOTEL_SQL_STRICT=0 in .env.
    if ((string)(getenv('HOTEL_SQL_STRICT') ?: '1') !== '0') {
        $sqlMode = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        if (stripos($sqlMode, 'STRICT_TRANS_TABLES') === false) {
            $pdo->exec("SET SESSION sql_mode = " . $pdo->quote(trim($sqlMode . ',STRICT_TRANS_TABLES', ',')));
        }
    }

    // Schema self-migration — OFF by default.
    //
    // These nine functions probe information_schema and issue CREATE/ALTER on every
    // single request. Verified against this installation: a bootstrap issues zero
    // ALTER TABLE (every column they add is already present) and two no-op
    // CREATE TABLE IF NOT EXISTS, so switching them off changes no schema — it only
    // removes the per-request cost and the standing ability for a page request to
    // alter the live database.
    //
    // Schema changes belong in admin/migrations/, where a failure is visible.
    // Set RH_ALLOW_AUTO_MIGRATE=1 to restore the old behaviour temporarily (for
    // example when deploying to a fresh database that has never been migrated).
    if (rh_auto_migrate_enabled()) {
        // Ensure child-pricing columns exist for backward-compatible deployments
        ensureChildPricingColumns($pdo);

        // Ensure housekeeping + maintenance operational tables/columns exist
        ensureOperationsSupportTables($pdo);

        // Ensure occupancy/children policy columns exist for room type + individual room overrides
        ensureOccupancyPolicyColumns($pdo);

        // Ensure per-room capacity overrides and joined-room booking ledger exist
        ensureRoomCombinationSchema($pdo);

        // Ensure external API key tables exist (keys are stored as a one-way hash only)
        ensureApiTables($pdo);

        // Ensure individual room blocked dates table exists
        ensureIndividualRoomBlockedDatesTable($pdo);

        // Ensure housekeeping enhancements columns exist (migration 004)
        ensureHousekeepingEnhancementsColumns($pdo);

        // Ensure audit log tables exist for housekeeping and maintenance (migration 006)
        ensureAuditLogTables($pdo);
    }

    // Auto-expire stale tentative bookings on every request so that:
    // (a) the availability check inside checkRoomAvailability's WHERE clause
    //     can rely on status = 'expired' for reporting, and
    // (b) admin pages other than tentative-bookings.php see current state.
    // Runs at most once per PHP process (static guard prevents re-run if
    // database.php is included more than once via require_once).
    _expireStaleTentativeBookings($pdo);

    // Same idea for unpaid 'pending' bookings (site setting pending_expiry_hours, 0 = never).
    _expireStalePendingBookings($pdo);

    if ($dbDebug) {
        error_log("Database Connection Successful!");
    }
} catch (PDOException $e) {
    // Always show a beautiful custom error page (sleeping bear)
    $errorMsg = htmlspecialchars($e->getMessage());
    error_log("Database Connection Error: " . $e->getMessage());
    error_log("Error Code: " . $e->getCode());
    include_once __DIR__ . '/../includes/db-error.php';
    exit;
}

/**
 * Silently expire all tentative bookings whose expiry time has passed.
 * Called once per PHP process immediately after the PDO connection is made,
 * ensuring every page (public and admin) sees up-to-date booking states
 * without relying on a cron job or a specific admin page being visited.
 *
 * Uses a static flag so that repeated require_once calls in the same request
 * never fire the UPDATE more than once.
 */
function _expireStaleTentativeBookings(PDO $pdo): void
{
    static $ran = false;
    if ($ran) {
        return;
    }
    $ran = true;

    try {
        // Bookings never expire (owner 2026-12-06): nothing lapses. A hold that still carries a time (made by a request
        // that read the switch as off, or by a path that stamps its own time) has it cleared here instead, so the
        // availability checks ("a passed hold time frees the room") keep its room held.
        if (rh_bookings_never_expire($pdo)) {
            rh_hold_times_apply_switch($pdo, true, 'bookings never expire is on');
            return;
        }
        // Which holds are about to lapse (a tentative hold never has orders, so only rooms/quotations are released).
        $sel = $pdo->prepare("SELECT id FROM bookings WHERE is_tentative = 1 AND status = 'tentative'
                                AND tentative_expires_at IS NOT NULL AND tentative_expires_at < NOW()");
        $sel->execute();
        $lapsing = $sel->fetchAll(PDO::FETCH_COLUMN);
        if (!$lapsing) {
            return; // nothing lapsed: no locking UPDATE, so a page never waits behind another open transaction
        }

        // Only the rows found above (by id), with the same conditions re-checked: a range UPDATE over every
        // 'tentative' row waited up to innodb_lock_wait_timeout on any uncommitted hold (2026-10-31).
        $ph = implode(',', array_fill(0, count($lapsing), '?'));
        $stmt = $pdo->prepare("
            UPDATE bookings
            SET    status = 'expired',
                   is_tentative = 0,
                   expired_at   = NOW()
            WHERE  id IN ($ph)
              AND  is_tentative          = 1
              AND  status                = 'tentative'
              AND  tentative_expires_at IS NOT NULL
              AND  tentative_expires_at  < NOW()
        ");
        $stmt->execute(array_map('intval', $lapsing));
        $count = $stmt->rowCount();
        if ($count > 0) {
            error_log("[tentative] Auto-expired {$count} tentative booking(s) on page load.");
            if ($lapsing) {
                // One batch: release the rooms they held and expire their open quotations.
                $ph = implode(',', array_fill(0, count($lapsing), '?'));
                $done = $pdo->prepare("SELECT id FROM bookings WHERE status = 'expired' AND id IN ($ph)");
                $done->execute($lapsing);
                $doneIds = $done->fetchAll(PDO::FETCH_COLUMN);
                rh_release_holds_for_booking_ids($pdo, $doneIds);
                // Group no-show / expiry charge: the setting is read first; Off = nothing else runs. Never throws.
                if (rh_group_noshow_charge_mode() !== '') {
                    foreach ($doneIds as $doneId) {
                        rh_group_noshow_fee_apply($pdo, (int)$doneId, 'expired');
                    }
                }
                // The stored balance follows the new status (an expired hold without the charge owes nothing).
                foreach ($doneIds as $doneId) {
                    try {
                        recalculateBookingFinancials((int)$doneId);
                    } catch (Throwable $e) {
                        error_log('[tentative] recalc after expiry failed: ' . $e->getMessage());
                    }
                }
            }
        }
    } catch (PDOException $e) {
        // Non-fatal — log and continue; availability queries already filter
        // expired tentatives inline via the NOT(...) clause.
        error_log('[tentative] Auto-expire sweep failed: ' . $e->getMessage());
    }
}

/**
 * SQL condition (no bind params) that is true when the booking row aliased $a has ANY money
 * against it: net paid, a paid/partial status, a paid deposit, or any non-refund payment row.
 * Used to guarantee the automatic lapse/release jobs never touch a booking with a payment.
 */
function rh_booking_has_payment_sql(string $a = 'b'): string
{
    $a = preg_replace('/[^A-Za-z0-9_]/', '', $a);
    $tol = (string)BALANCE_TOLERANCE;
    return "(COALESCE({$a}.amount_paid, 0) > {$tol}
        OR COALESCE({$a}.payment_status, '') IN ('partial', 'paid')
        OR COALESCE({$a}.deposit_paid, 0) > 0
        OR EXISTS (SELECT 1 FROM payments pp WHERE pp.booking_type = 'room' AND pp.booking_id = {$a}.id
                   AND COALESCE(pp.payment_type, '') <> 'refund' AND pp.deleted_at IS NULL))";
}

/** Pay-by window in hours (unpaid_confirmed_release_hours, 0 = feature off; always 0 while bookings never expire). */
function rh_unpaid_release_hours(): int
{
    if (rh_bookings_never_expire()) {
        return 0;
    }
    return rh_expiry_hours_value(getSetting('unpaid_confirmed_release_hours', null), 0, 0, 2160);
}

/** Reminder lead time in hours (0 = no reminder step). A blank stored value reads as the default 24, as the form shows. */
function rh_unpaid_reminder_hours(): int
{
    return rh_expiry_hours_value(getSetting('unpaid_confirmed_reminder_hours', null), 24, 0, 720);
}

/*
 * Booking expiry timers (owner 2026-12-06): each hotel sets them on Hotel Settings > Hotel details & policies >
 * Booking expiry (admin/includes/hotel-details-settings.php). The readers below are the only place the stored values
 * are turned into hours; every page, email and job reads them, never the raw setting.
 */

/** What guests and staff see for a hold without an expiry time (bookings never expire). */
if (!defined('RH_HOLD_NO_EXPIRY_TEXT')) {
    define('RH_HOLD_NO_EXPIRY_TEXT', 'No set expiry, held until we confirm it');
}

/** A stored timer value as whole hours: missing or blank = $default, anything else clamped to $min..$max. Pure. */
function rh_expiry_hours_value($raw, int $default, int $min, int $max): int
{
    if ($raw === null || $raw === false || trim((string)$raw) === '') {
        return $default;
    }
    return max($min, min($max, (int)$raw));
}

/** Clear the per-request copies of the expiry switch and the pending hold (tests and the settings save). */
function rh_expiry_cache_reset(): void
{
    unset($GLOBALS['rh_expiry_cache']);
}

/**
 * "Bookings never expire" (site setting bookings_never_expire, '1' = on; missing or blank = off = today's behaviour).
 * On: nothing lapses (pending, pay-by release, tentative holds), new holds carry no expiry time, and the expiry
 * screens and emails are hidden. Read straight from site_settings like the pending hold (the sweeps run before any
 * cache is warm); cached per request. A failed read counts as off and is not cached.
 */
function rh_bookings_never_expire(?PDO $db = null): bool
{
    if (isset($GLOBALS['rh_expiry_cache']['never'])) {
        return $GLOBALS['rh_expiry_cache']['never'];
    }
    if ($db === null) {
        $db = $GLOBALS['pdo'] ?? null;
    }
    if (!$db instanceof PDO) {
        return false;
    }
    try {
        $st = $db->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'bookings_never_expire'");
        $st->execute();
        $v = $st->fetchColumn();
    } catch (Throwable $e) {
        error_log('bookings_never_expire read: ' . $e->getMessage());
        return false;
    }
    $GLOBALS['rh_expiry_cache']['never'] = ($v !== false && $v !== null && trim((string)$v) === '1');
    return $GLOBALS['rh_expiry_cache']['never'];
}

/** Tentative hold length in hours (tentative_duration_hours): missing/blank = 48, at least 1, at most 720. */
function rh_tentative_duration_hours(): int
{
    return rh_expiry_hours_value(getSetting('tentative_duration_hours', null), 48, 1, 720);
}

/** Tentative hold reminder lead time in hours (tentative_reminder_hours): missing/blank = 24, 1 to 168. */
function rh_tentative_reminder_hours(): int
{
    return rh_expiry_hours_value(getSetting('tentative_reminder_hours', null), 24, 1, 168);
}

/**
 * The tentative_expires_at to stamp on a hold made (or restarted) now: now + the hold length, or null while bookings
 * never expire (a NULL hold time keeps the room held everywhere and is never swept).
 */
function rh_new_hold_expires_at(): ?string
{
    if (rh_bookings_never_expire()) {
        return null;
    }
    return date('Y-m-d H:i:s', strtotime('+' . rh_tentative_duration_hours() . ' hours'));
}

/** Hours in plain words: 1 -> "1 hour", 36 -> "36 hours", 48 -> "2 days", 24 -> "1 day"; 0 or less -> "". Pure. */
function rh_hours_label(int $hours): string
{
    if ($hours <= 0) {
        return '';
    }
    if ($hours % 24 === 0) {
        $d = intdiv($hours, 24);
        return $d . ($d === 1 ? ' day' : ' days');
    }
    return $hours . ($hours === 1 ? ' hour' : ' hours');
}

/**
 * Move the hold time of every open tentative hold when "bookings never expire" changes. $on true: the hold times are
 * cleared (NULL = held until staff act). $on false: holds without a time get a fresh hold period from now. Selected
 * first, then updated by id with the conditions re-checked (never a range UPDATE). Each booking gets an audit row
 * (old -> new hold time) when the audit helper is loaded. Returns the number of holds changed. Throws on a DB error.
 */
function rh_hold_times_apply_switch(PDO $pdo, bool $on, string $why): int
{
    $sel = $pdo->prepare("SELECT id, booking_reference, tentative_expires_at FROM bookings WHERE status = 'tentative'
        AND tentative_expires_at IS " . ($on ? 'NOT NULL' : 'NULL') . " LIMIT 500");
    $sel->execute();
    $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        return 0;
    }
    $hours = $on ? 0 : rh_tentative_duration_hours(); // the switch-on path runs from the page-load sweep: no getSetting()
    $upd = $on
        ? $pdo->prepare("UPDATE bookings SET tentative_expires_at = NULL WHERE id = ? AND status = 'tentative' AND tentative_expires_at IS NOT NULL")
        : $pdo->prepare("UPDATE bookings SET tentative_expires_at = DATE_ADD(NOW(), INTERVAL ? HOUR) WHERE id = ? AND status = 'tentative' AND tentative_expires_at IS NULL");
    $n = 0;
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $on ? $upd->execute([$id]) : $upd->execute([$hours, $id]);
        if ($upd->rowCount() < 1) {
            continue;
        }
        $n++;
        if (function_exists('logBookingAudit')) {
            $new = $on ? null : date('Y-m-d H:i:s', strtotime('+' . $hours . ' hours'));
            logBookingAudit($id, 'hold_expiry_changed', ['tentative_expires_at' => $r['tentative_expires_at']], ['tentative_expires_at' => $new], $why, (string)$r['booking_reference']);
        }
    }
    if ($n > 0) {
        error_log('[tentative] ' . ($on ? 'Cleared the hold time of ' : 'Restarted the hold time of ') . $n . ' hold(s): ' . $why);
        if (function_exists('rh_log_event')) {
            rh_log_event('config/database', 'info', ($on ? 'Hold times cleared: ' : 'Hold times restarted: ') . $why, ['holds' => $n]);
        }
    }
    return $n;
}

/**
 * Pay-by deadline for a confirmed booking row (string 'Y-m-d H:i:s'), or null when the policy is off or
 * the booking is not eligible by state (not confirmed, in-house, check-in not in the future, has a payment).
 * Measured from the later of creation and conversion/confirmation time. Shared by the scheduler jobs and admin/booking-details.php.
 */
function rh_unpaid_confirmed_deadline(array $b): ?string
{
    $hours = rh_unpaid_release_hours();
    if ($hours <= 0 || ($b['status'] ?? '') !== 'confirmed') {
        return null;
    }
    // An approved pay-later arrangement (bookings.checkin_without_payment, migration 083) has no pay-by deadline:
    // never "pay or lose your room", never auto-released. Missing key (column not there yet) = no arrangement.
    if (!empty($b['checkin_without_payment'])) {
        return null;
    }
    if (empty($b['check_in_date']) || (string)$b['check_in_date'] <= date('Y-m-d')) {
        return null;
    }
    if ((float)($b['amount_paid'] ?? 0) > BALANCE_TOLERANCE || in_array((string)($b['payment_status'] ?? ''), ['partial', 'paid'], true)
        || (int)($b['deposit_paid'] ?? 0) === 1) {
        return null;
    }
    $base = max((int)strtotime((string)($b['created_at'] ?? '')), (int)strtotime((string)($b['converted_to_confirmed_at'] ?? '')));
    return $base > 0 ? date('Y-m-d H:i:s', $base + $hours * 3600) : null;
}

/**
 * True once migration 093 added bookings.reactivated_at (Reactivate an expired booking, owner 2026-11-29).
 * A read-only information_schema probe (never DDL), cached once per request. Until the migration runs the
 * Reactivate action is hidden and the pending-expiry clock uses created_at exactly as before.
 */
function rh_reactivated_at_present(?PDO $db = null): bool
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if ($db === null) {
        $db = $GLOBALS['pdo'] ?? null;
    }
    if (!$db instanceof PDO) {
        return false;
    }
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings'
            AND COLUMN_NAME = 'reactivated_at'");
        $st->execute();
        $cache = (int)$st->fetchColumn() === 1;
    } catch (Throwable $e) {
        error_log('[reactivate] column probe failed: ' . $e->getMessage());
        $cache = false;
    }
    return $cache;
}

/**
 * Pending hold in hours (site setting pending_expiry_hours): blank or missing = 48, 0 or less = never lapses (0),
 * at most 720; always 0 while bookings never expire. Read straight from site_settings, the same as the expiry sweep
 * always did. Cached per request (rh_expiry_cache_reset() clears it).
 */
function rh_pending_expiry_hours(?PDO $db = null): int
{
    if (rh_bookings_never_expire($db)) {
        return 0;
    }
    if (isset($GLOBALS['rh_expiry_cache']['pending'])) {
        return $GLOBALS['rh_expiry_cache']['pending'];
    }
    if ($db === null) {
        $db = $GLOBALS['pdo'] ?? null;
    }
    $v = false;
    if ($db instanceof PDO) {
        // A failed read throws to the caller (the sweep catches it and does nothing), never a guessed hold.
        $st = $db->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'pending_expiry_hours'");
        $st->execute();
        $v = $st->fetchColumn();
    }
    $GLOBALS['rh_expiry_cache']['pending'] = rh_expiry_hours_value($v, 48, 0, 720);
    return $GLOBALS['rh_expiry_cache']['pending'];
}

/**
 * SQL for the moment a pending booking's hold clock started: the later of created_at and reactivated_at once
 * migration 093 ran, else created_at alone (a missing column never reaches the SQL). $present = null probes.
 */
function rh_pending_clock_sql(string $a = 'b', ?bool $present = null): string
{
    $a = preg_replace('/[^A-Za-z0-9_]/', '', $a);
    if ($present === null) {
        $present = rh_reactivated_at_present();
    }
    return $present
        ? "GREATEST({$a}.created_at, COALESCE({$a}.reactivated_at, {$a}.created_at))"
        : "{$a}.created_at";
}

/**
 * When a pending booking row lapses (unix time), or 0 when pending bookings never lapse. Measured from the later of
 * created_at and reactivated_at (a missing key = never reactivated). $hours = null reads the setting. Pure otherwise.
 */
function rh_pending_lapse_at(array $b, ?int $hours = null): int
{
    $hours = $hours ?? rh_pending_expiry_hours();
    if ($hours <= 0) {
        return 0;
    }
    $base = max((int)strtotime((string)($b['created_at'] ?? '')), (int)strtotime((string)($b['reactivated_at'] ?? '')));
    return $base > 0 ? $base + $hours * 3600 : 0;
}

/**
 * The automated_email_log stage of the pending-expired notice: one notice per lapse. A booking never reactivated keeps
 * the old key 'expired'; after a reactivation each new lapse gets 'expired:r<unix time of the reactivation>'.
 * $prefix is '' (live) or 'test:'. At most 40 characters (automated_email_log.stage).
 */
function rh_pending_expired_notice_stage(array $b, string $prefix = ''): string
{
    $r = trim((string)($b['reactivated_at'] ?? ''));
    $ts = $r !== '' ? (int)strtotime($r) : 0;
    return $prefix . 'expired' . ($ts > 0 ? ':r' . $ts : '');
}

/**
 * Lapse unpaid 'pending' bookings once pending_expiry_hours (default 48, 0 = never) have passed since
 * they were created. Never touches a booking with any payment, and ignores stays already over
 * (check-in in the past) so old history is left alone. Status becomes 'expired' (which frees the room:
 * availability only counts pending/tentative/confirmed/checked-in) and the guest/hotel notice is sent
 * later by the scheduler job pending_expired_notice. Once per PHP process.
 */
function _expireStalePendingBookings(PDO $pdo): void
{
    static $ran = false;
    if ($ran) {
        return;
    }
    $ran = true;

    try {
        $hours = rh_pending_expiry_hours($pdo);
        if ($hours <= 0) {
            return;
        }

        $noPay = rh_booking_has_payment_sql('b');
        // The hold clock restarts when staff reactivate an expired booking (migration 093); without the column: created_at.
        $clock = rh_pending_clock_sql('b', rh_reactivated_at_present($pdo));
        $sel = $pdo->prepare("SELECT b.id, b.booking_reference FROM bookings b
            WHERE b.status = 'pending' AND {$clock} < (NOW() - INTERVAL ? HOUR)
              AND b.check_in_date >= CURDATE() AND NOT {$noPay} LIMIT 100");
        $sel->execute([$hours]);
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return;
        }

        $upd = $pdo->prepare("UPDATE bookings b SET b.status = 'expired', b.expired_at = NOW(), b.updated_at = NOW()
            WHERE b.id = ? AND b.status = 'pending' AND NOT {$noPay}");
        foreach ($rows as $r) {
            $upd->execute([(int)$r['id']]);
            if ($upd->rowCount() === 1) {
                // A pending booking never has orders; release its rooms and expire its open quotations.
                rh_release_holds_for_booking_ids($pdo, [(int)$r['id']]);
                // Group no-show / expiry charge: the setting is read first; Off = nothing else runs. Never throws.
                if (rh_group_noshow_charge_mode() !== '') {
                    rh_group_noshow_fee_apply($pdo, (int)$r['id'], 'expired');
                }
                // The stored balance follows the new status (an expired hold without the charge owes nothing).
                try {
                    recalculateBookingFinancials((int)$r['id']);
                } catch (Throwable $e) {
                    error_log('[pending] recalc after expiry failed: ' . $e->getMessage());
                }
                try {
                    if (!function_exists('logBookingStatusChange') && is_file(__DIR__ . '/../includes/booking-timeline.php')) {
                        require_once __DIR__ . '/../includes/booking-timeline.php';
                    }
                    if (function_exists('logBookingStatusChange')) {
                        logBookingStatusChange((int)$r['id'], (string)$r['booking_reference'], 'pending', 'expired', 'system', null, 'System',
                            'No payment or confirmation within ' . $hours . ' hours of booking - room released');
                    }
                } catch (Throwable $e) {
                    error_log('[pending] timeline log failed: ' . $e->getMessage());
                }
                error_log('[pending] Auto-expired unpaid pending booking ' . $r['booking_reference']);
            }
        }
    } catch (Throwable $e) {
        error_log('[pending] Auto-expire sweep failed: ' . $e->getMessage());
    }
}

/**
 * Ensure child guest/pricing columns exist in rooms + bookings tables.
 * This keeps older databases compatible with new booking logic.
 */
function ensureChildPricingColumns(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $columnExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");

        $ensure = function (string $table, string $column, string $alterSql) use ($pdo, $columnExistsStmt): void {
            $columnExistsStmt->execute([$table, $column]);
            $exists = (int)$columnExistsStmt->fetchColumn() > 0;
            if (!$exists) {
                $pdo->exec($alterSql);
            }
        };

        // Rooms table: source-of-truth for child pricing multiplier
        $ensure(
            'rooms',
            'child_price_multiplier',
            "ALTER TABLE rooms ADD COLUMN child_price_multiplier DECIMAL(5,2) NOT NULL DEFAULT 50.00 AFTER price_triple_occupancy"
        );

        // Individual rooms: optional override for specific room child pricing
        $ensure(
            'individual_rooms',
            'child_price_multiplier',
            "ALTER TABLE individual_rooms ADD COLUMN child_price_multiplier DECIMAL(5,2) NULL DEFAULT NULL AFTER status"
        );

        // Bookings table: store guest split + calculated child supplement
        $ensure(
            'bookings',
            'adult_guests',
            "ALTER TABLE bookings ADD COLUMN adult_guests INT NOT NULL DEFAULT 1 AFTER number_of_guests"
        );
        $ensure(
            'bookings',
            'child_guests',
            "ALTER TABLE bookings ADD COLUMN child_guests INT NOT NULL DEFAULT 0 AFTER adult_guests"
        );
        $ensure(
            'bookings',
            'child_price_multiplier',
            "ALTER TABLE bookings ADD COLUMN child_price_multiplier DECIMAL(5,2) NOT NULL DEFAULT 50.00 AFTER child_guests"
        );
        $ensure(
            'bookings',
            'child_supplement_total',
            "ALTER TABLE bookings ADD COLUMN child_supplement_total DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER total_amount"
        );

        // Backfill bookings guest split from legacy total guests data
        $pdo->exec("UPDATE bookings SET adult_guests = CASE WHEN number_of_guests < 1 THEN 1 ELSE number_of_guests END WHERE adult_guests IS NULL OR adult_guests < 1");
        $pdo->exec("UPDATE bookings SET child_guests = 0 WHERE child_guests IS NULL OR child_guests < 0");

        // Backfill booking multiplier from rooms where possible. Only a MISSING value is filled: 0 is a real rule
        // (children stay free) and must keep the rule the booking was saved with.
        $pdo->exec("UPDATE bookings b LEFT JOIN rooms r ON b.room_id = r.id SET b.child_price_multiplier = COALESCE(r.child_price_multiplier, b.child_price_multiplier, 50.00) WHERE b.child_price_multiplier IS NULL");
    } catch (Throwable $e) {
        error_log('ensureChildPricingColumns warning: ' . $e->getMessage());
    }
}

/**
 * Ensure housekeeping + room-maintenance tables/columns exist for operational flows.
 */
function ensureOperationsSupportTables(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $tableExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $columnExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");

        $tableExists = function (string $table) use ($tableExistsStmt): bool {
            $tableExistsStmt->execute([$table]);
            return (int)$tableExistsStmt->fetchColumn() > 0;
        };

        $ensureColumn = function (string $table, string $column, string $alterSql) use ($columnExistsStmt, $pdo): void {
            $columnExistsStmt->execute([$table, $column]);
            $exists = (int)$columnExistsStmt->fetchColumn() > 0;
            if (!$exists) {
                $pdo->exec($alterSql);
            }
        };

        if (!$tableExists('housekeeping_assignments')) {
            $pdo->exec("CREATE TABLE housekeeping_assignments (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                individual_room_id INT UNSIGNED NOT NULL,
                status ENUM('pending','in_progress','completed','blocked') DEFAULT 'pending',
                due_date DATE DEFAULT NULL,
                assigned_to INT UNSIGNED DEFAULT NULL,
                created_by INT UNSIGNED DEFAULT NULL,
                notes TEXT NULL,
                completed_at DATETIME DEFAULT NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_housekeeping_room (individual_room_id),
                KEY idx_housekeeping_status_due (status, due_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }

        if (!$tableExists('room_maintenance_schedules')) {
            $pdo->exec("CREATE TABLE room_maintenance_schedules (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                individual_room_id INT UNSIGNED NOT NULL,
                title VARCHAR(150) NOT NULL,
                description TEXT NULL,
                status ENUM('planned','in_progress','completed','cancelled') DEFAULT 'planned',
                priority ENUM('low','medium','high','urgent') DEFAULT 'medium',
                block_room TINYINT(1) DEFAULT 1,
                start_date DATETIME NOT NULL,
                end_date DATETIME NOT NULL,
                assigned_to INT UNSIGNED DEFAULT NULL,
                created_by INT UNSIGNED DEFAULT NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_maintenance_room (individual_room_id),
                KEY idx_maintenance_status_dates (status, start_date, end_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }

        if (!$tableExists('room_maintenance_log')) {
            $pdo->exec("CREATE TABLE room_maintenance_log (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                individual_room_id INT UNSIGNED NOT NULL,
                status_from VARCHAR(50) NULL,
                status_to VARCHAR(50) NOT NULL,
                reason TEXT NULL,
                performed_by INT UNSIGNED DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_maintenance_log_room (individual_room_id),
                KEY idx_maintenance_log_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }

        // Backward-compatible column guards
        if ($tableExists('housekeeping_assignments')) {
            $ensureColumn('housekeeping_assignments', 'completed_at', "ALTER TABLE housekeeping_assignments ADD COLUMN completed_at DATETIME DEFAULT NULL AFTER notes");
        }

        if ($tableExists('individual_rooms')) {
            $ensureColumn('individual_rooms', 'housekeeping_status', "ALTER TABLE individual_rooms ADD COLUMN housekeeping_status ENUM('pending','in_progress','completed') DEFAULT 'pending' AFTER status");
            $ensureColumn('individual_rooms', 'housekeeping_notes', "ALTER TABLE individual_rooms ADD COLUMN housekeeping_notes TEXT NULL AFTER housekeeping_status");
            $ensureColumn('individual_rooms', 'last_cleaned_at', "ALTER TABLE individual_rooms ADD COLUMN last_cleaned_at DATETIME DEFAULT NULL AFTER housekeeping_notes");
        }
    } catch (Throwable $e) {
        error_log('ensureOperationsSupportTables warning: ' . $e->getMessage());
    }
}

/**
 * Ensure occupancy/children policy columns exist on rooms + individual_rooms.
 *
 * Rules:
 * - room.max_guests >= 1 => single occupancy enabled
 * - room.max_guests >= 2 => double occupancy enabled
 * - room.max_guests >= 3 => triple occupancy may be enabled/disabled (manual toggle)
 * - children allowed is explicitly configurable
 * - individual room can optionally override each policy via nullable override fields
 */
function ensureOccupancyPolicyColumns(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $columnExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");

        $ensure = function (string $table, string $column, string $alterSql) use ($pdo, $columnExistsStmt): void {
            $columnExistsStmt->execute([$table, $column]);
            $exists = (int)$columnExistsStmt->fetchColumn() > 0;
            if (!$exists) {
                $pdo->exec($alterSql);
            }
        };

        // Room type policy flags
        $ensure(
            'rooms',
            'single_occupancy_enabled',
            "ALTER TABLE rooms ADD COLUMN single_occupancy_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER max_guests"
        );
        $ensure(
            'rooms',
            'double_occupancy_enabled',
            "ALTER TABLE rooms ADD COLUMN double_occupancy_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER single_occupancy_enabled"
        );
        $ensure(
            'rooms',
            'triple_occupancy_enabled',
            "ALTER TABLE rooms ADD COLUMN triple_occupancy_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER double_occupancy_enabled"
        );
        $ensure(
            'rooms',
            'children_allowed',
            "ALTER TABLE rooms ADD COLUMN children_allowed TINYINT(1) NOT NULL DEFAULT 1 AFTER triple_occupancy_enabled"
        );

        // Individual room override flags (nullable = inherit room type)
        $ensure(
            'individual_rooms',
            'single_occupancy_enabled_override',
            "ALTER TABLE individual_rooms ADD COLUMN single_occupancy_enabled_override TINYINT(1) NULL DEFAULT NULL AFTER child_price_multiplier"
        );
        $ensure(
            'individual_rooms',
            'double_occupancy_enabled_override',
            "ALTER TABLE individual_rooms ADD COLUMN double_occupancy_enabled_override TINYINT(1) NULL DEFAULT NULL AFTER single_occupancy_enabled_override"
        );
        $ensure(
            'individual_rooms',
            'triple_occupancy_enabled_override',
            "ALTER TABLE individual_rooms ADD COLUMN triple_occupancy_enabled_override TINYINT(1) NULL DEFAULT NULL AFTER double_occupancy_enabled_override"
        );
        $ensure(
            'individual_rooms',
            'children_allowed_override',
            "ALTER TABLE individual_rooms ADD COLUMN children_allowed_override TINYINT(1) NULL DEFAULT NULL AFTER triple_occupancy_enabled_override"
        );

        // Backfill/enforce baseline occupancy behavior from max_guests
        $pdo->exec("UPDATE rooms SET single_occupancy_enabled = 1 WHERE max_guests >= 1");
        $pdo->exec("UPDATE rooms SET single_occupancy_enabled = 0 WHERE max_guests < 1");
        $pdo->exec("UPDATE rooms SET double_occupancy_enabled = 1 WHERE max_guests >= 2");
        $pdo->exec("UPDATE rooms SET double_occupancy_enabled = 0 WHERE max_guests < 2");
        $pdo->exec("UPDATE rooms SET triple_occupancy_enabled = 0 WHERE max_guests < 3");
    } catch (Throwable $e) {
        error_log('ensureOccupancyPolicyColumns warning: ' . $e->getMessage());
    }
}

/**
 * Ensure individual room capacity overrides and joined-room booking tables exist.
 */
function ensureRoomCombinationSchema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $tableExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $columnExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $indexExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");

        $tableExists = function (string $table) use ($tableExistsStmt): bool {
            $tableExistsStmt->execute([$table]);
            return (int)$tableExistsStmt->fetchColumn() > 0;
        };

        $ensureColumn = function (string $table, string $column, string $alterSql) use ($columnExistsStmt, $pdo): void {
            $columnExistsStmt->execute([$table, $column]);
            if ((int)$columnExistsStmt->fetchColumn() === 0) {
                $pdo->exec($alterSql);
            }
        };

        $ensureIndex = function (string $table, string $index, string $createSql) use ($indexExistsStmt, $pdo): void {
            $indexExistsStmt->execute([$table, $index]);
            if ((int)$indexExistsStmt->fetchColumn() === 0) {
                $pdo->exec($createSql);
            }
        };

        $ensureColumn(
            'individual_rooms',
            'max_guests_override',
            "ALTER TABLE individual_rooms ADD COLUMN max_guests_override INT UNSIGNED NULL DEFAULT NULL AFTER child_price_multiplier"
        );

        $ensureColumn(
            'bookings',
            'room_combination_id',
            "ALTER TABLE bookings ADD COLUMN room_combination_id INT UNSIGNED NULL DEFAULT NULL AFTER individual_room_id"
        );

        if (!$tableExists('room_combinations')) {
            $pdo->exec("CREATE TABLE room_combinations (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                combined_name VARCHAR(120) NOT NULL,
                combined_room_type_id INT NOT NULL,
                room_a_id INT UNSIGNED NOT NULL,
                room_b_id INT UNSIGNED NOT NULL,
                price_override DECIMAL(10,2) NULL DEFAULT NULL,
                max_guests_combined INT UNSIGNED NOT NULL DEFAULT 4,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                notes TEXT NULL,
                created_by INT UNSIGNED NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_room_combination_pair (room_a_id, room_b_id),
                KEY idx_room_combinations_type_active (combined_room_type_id, is_active),
                KEY idx_room_combinations_room_a (room_a_id),
                KEY idx_room_combinations_room_b (room_b_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }

        if (!$tableExists('booking_rooms')) {
            $pdo->exec("CREATE TABLE booking_rooms (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                booking_id INT UNSIGNED NOT NULL,
                individual_room_id INT UNSIGNED NOT NULL,
                room_combination_id INT UNSIGNED NULL DEFAULT NULL,
                is_primary TINYINT(1) NOT NULL DEFAULT 0,
                assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                released_at DATETIME NULL DEFAULT NULL,
                status_snapshot VARCHAR(40) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_booking_room (booking_id, individual_room_id),
                KEY idx_booking_rooms_booking (booking_id),
                KEY idx_booking_rooms_room (individual_room_id),
                KEY idx_booking_rooms_combo (room_combination_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }

        $ensureIndex('bookings', 'idx_bookings_room_combination', 'CREATE INDEX idx_bookings_room_combination ON bookings (room_combination_id)');
        $ensureIndex('individual_rooms', 'idx_individual_rooms_capacity_override', 'CREATE INDEX idx_individual_rooms_capacity_override ON individual_rooms (max_guests_override)');

        $pdo->exec("INSERT IGNORE INTO booking_rooms (booking_id, individual_room_id, room_combination_id, is_primary, assigned_at, status_snapshot)
            SELECT id, individual_room_id, room_combination_id, 1, COALESCE(updated_at, created_at, NOW()), status
            FROM bookings
            WHERE individual_room_id IS NOT NULL");
    } catch (Throwable $e) {
        error_log('ensureRoomCombinationSchema warning: ' . $e->getMessage());
    }
}

/**
 * Ensure individual room blocked dates table exists for dual-layer blocking.
 * This allows blocking specific individual rooms on specific dates,
 * separate from room-type level blocks.
 */
function ensureIndividualRoomBlockedDatesTable(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $tableExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $columnExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");

        $tableExists = function (string $table) use ($tableExistsStmt): bool {
            $tableExistsStmt->execute([$table]);
            return (int)$tableExistsStmt->fetchColumn() > 0;
        };

        $ensureColumn = function (string $table, string $column, string $alterSql) use ($columnExistsStmt, $pdo): void {
            $columnExistsStmt->execute([$table, $column]);
            $exists = (int)$columnExistsStmt->fetchColumn() > 0;
            if (!$exists) {
                $pdo->exec($alterSql);
            }
        };

        // Create individual_room_blocked_dates table if not exists
        if (!$tableExists('individual_room_blocked_dates')) {
            $pdo->exec("CREATE TABLE individual_room_blocked_dates (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                individual_room_id INT UNSIGNED NOT NULL,
                block_date DATE NOT NULL,
                block_type ENUM('manual', 'maintenance', 'event', 'full') DEFAULT 'manual',
                reason TEXT NULL,
                blocked_by INT UNSIGNED DEFAULT NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY idx_individual_room_date (individual_room_id, block_date),
                KEY idx_individual_room_block_date (block_date),
                KEY idx_individual_room_block_type (block_type),
                KEY idx_individual_room_blocked_by (blocked_by),
                CONSTRAINT fk_irbd_individual_room FOREIGN KEY (individual_room_id) REFERENCES individual_rooms (id) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT fk_irbd_blocked_by FOREIGN KEY (blocked_by) REFERENCES admin_users (id) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }

        // Ensure block_type column exists in blocked_dates table for consistency
        if ($tableExists('blocked_dates')) {
            $ensureColumn(
                'blocked_dates',
                'block_type',
                "ALTER TABLE blocked_dates ADD COLUMN block_type ENUM('manual', 'maintenance', 'event', 'full') DEFAULT 'manual' AFTER block_date"
            );

            // Ensure block_type index exists (check if index exists before creating)
            try {
                $indexCheckStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
                $indexCheckStmt->execute(['blocked_dates', 'idx_blocked_dates_block_type']);
                $indexExists = (int)$indexCheckStmt->fetchColumn() > 0;
                if (!$indexExists) {
                    $pdo->exec("ALTER TABLE blocked_dates ADD INDEX idx_blocked_dates_block_type (block_type)");
                }
            } catch (Throwable $e) {
                // Ignore index creation errors
            }
        }
    } catch (Throwable $e) {
        error_log('ensureIndividualRoomBlockedDatesTable warning: ' . $e->getMessage());
    }
}

/**
 * Ensure housekeeping enhancements columns exist (migration 004).
 * This adds priority, assignment_type, recurring settings, and verification workflow to housekeeping.
 * The function is idempotent - safe to run multiple times.
 */
function ensureHousekeepingEnhancementsColumns(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $tableExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $columnExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $indexExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
        $constraintExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?");

        $tableExists = function (string $table) use ($tableExistsStmt): bool {
            $tableExistsStmt->execute([$table]);
            return (int)$tableExistsStmt->fetchColumn() > 0;
        };

        $ensureColumn = function (string $table, string $column, string $alterSql) use ($columnExistsStmt, $pdo): void {
            $columnExistsStmt->execute([$table, $column]);
            $exists = (int)$columnExistsStmt->fetchColumn() > 0;
            if (!$exists) {
                $pdo->exec($alterSql);
            }
        };

        $ensureIndex = function (string $table, string $index, string $createSql) use ($indexExistsStmt, $pdo): void {
            $indexExistsStmt->execute([$table, $index]);
            $exists = (int)$indexExistsStmt->fetchColumn() > 0;
            if (!$exists) {
                $pdo->exec($createSql);
            }
        };

        $ensureConstraint = function (string $table, string $constraint, string $alterSql) use ($constraintExistsStmt, $pdo): void {
            $constraintExistsStmt->execute([$table, $constraint]);
            $exists = (int)$constraintExistsStmt->fetchColumn() > 0;
            if (!$exists) {
                $pdo->exec($alterSql);
            }
        };

        // Only proceed if housekeeping_assignments table exists
        if (!$tableExists('housekeeping_assignments')) {
            return;
        }

        // Add priority column (high, medium, low)
        $ensureColumn(
            'housekeeping_assignments',
            'priority',
            "ALTER TABLE housekeeping_assignments ADD COLUMN priority ENUM('high', 'medium', 'low') DEFAULT 'medium'"
        );

        // Add assignment_type column (checkout_cleanup, regular_cleaning, maintenance, deep_clean, turn_down)
        $ensureColumn(
            'housekeeping_assignments',
            'assignment_type',
            "ALTER TABLE housekeeping_assignments ADD COLUMN assignment_type ENUM('checkout_cleanup', 'regular_cleaning', 'maintenance', 'deep_clean', 'turn_down') DEFAULT 'regular_cleaning'"
        );

        // Add is_recurring column for recurring tasks
        $ensureColumn(
            'housekeeping_assignments',
            'is_recurring',
            "ALTER TABLE housekeeping_assignments ADD COLUMN is_recurring TINYINT(1) DEFAULT 0"
        );

        // Add recurring_pattern column (daily, weekly, monthly)
        $ensureColumn(
            'housekeeping_assignments',
            'recurring_pattern',
            "ALTER TABLE housekeeping_assignments ADD COLUMN recurring_pattern ENUM('daily', 'weekly', 'monthly') DEFAULT NULL"
        );

        // Add recurring_end_date for when recurring tasks should stop
        $ensureColumn(
            'housekeeping_assignments',
            'recurring_end_date',
            "ALTER TABLE housekeeping_assignments ADD COLUMN recurring_end_date DATE DEFAULT NULL"
        );

        // Add verified_by column for supervisor verification
        $ensureColumn(
            'housekeeping_assignments',
            'verified_by',
            "ALTER TABLE housekeeping_assignments ADD COLUMN verified_by INT DEFAULT NULL"
        );

        // Add verified_at column for verification timestamp
        $ensureColumn(
            'housekeeping_assignments',
            'verified_at',
            "ALTER TABLE housekeeping_assignments ADD COLUMN verified_at DATETIME DEFAULT NULL"
        );

        // Add estimated_duration in minutes
        $ensureColumn(
            'housekeeping_assignments',
            'estimated_duration',
            "ALTER TABLE housekeeping_assignments ADD COLUMN estimated_duration INT DEFAULT 30 COMMENT 'Estimated duration in minutes'"
        );

        // Add actual_duration in minutes
        $ensureColumn(
            'housekeeping_assignments',
            'actual_duration',
            "ALTER TABLE housekeeping_assignments ADD COLUMN actual_duration INT DEFAULT NULL COMMENT 'Actual duration in minutes'"
        );

        // Add auto_created flag for automatically created assignments (e.g., checkout cleanup)
        $ensureColumn(
            'housekeeping_assignments',
            'auto_created',
            "ALTER TABLE housekeeping_assignments ADD COLUMN auto_created TINYINT(1) DEFAULT 0"
        );

        // Add linked_booking_id for checkout cleanup assignments
        $ensureColumn(
            'housekeeping_assignments',
            'linked_booking_id',
            "ALTER TABLE housekeeping_assignments ADD COLUMN linked_booking_id BIGINT DEFAULT NULL"
        );

        // Add indexes for better query performance
        $ensureIndex(
            'housekeeping_assignments',
            'idx_housekeeping_priority',
            "CREATE INDEX idx_housekeeping_priority ON housekeeping_assignments(priority)"
        );
        $ensureIndex(
            'housekeeping_assignments',
            'idx_housekeeping_status_priority',
            "CREATE INDEX idx_housekeeping_status_priority ON housekeeping_assignments(status, priority)"
        );
        $ensureIndex(
            'housekeeping_assignments',
            'idx_housekeeping_assigned_to',
            "CREATE INDEX idx_housekeeping_assigned_to ON housekeeping_assignments(assigned_to)"
        );
        $ensureIndex(
            'housekeeping_assignments',
            'idx_housekeeping_due_date',
            "CREATE INDEX idx_housekeeping_due_date ON housekeeping_assignments(due_date)"
        );
        $ensureIndex(
            'housekeeping_assignments',
            'idx_housekeeping_type',
            "CREATE INDEX idx_housekeeping_type ON housekeeping_assignments(assignment_type)"
        );

        // Add foreign key constraint for verified_by
        $ensureConstraint(
            'housekeeping_assignments',
            'fk_housekeeping_verified_by',
            "ALTER TABLE housekeeping_assignments ADD CONSTRAINT fk_housekeeping_verified_by FOREIGN KEY (verified_by) REFERENCES admin_users(id) ON DELETE SET NULL"
        );

        // Add foreign key constraint for linked_booking_id
        $ensureConstraint(
            'housekeeping_assignments',
            'fk_housekeeping_booking',
            "ALTER TABLE housekeeping_assignments ADD CONSTRAINT fk_housekeeping_booking FOREIGN KEY (linked_booking_id) REFERENCES bookings(id) ON DELETE SET NULL"
        );

        // Update existing records to have default priority
        $pdo->exec("UPDATE housekeeping_assignments SET priority = 'medium' WHERE priority IS NULL");

        // Update existing records to have default assignment type
        $pdo->exec("UPDATE housekeeping_assignments SET assignment_type = 'regular_cleaning' WHERE assignment_type IS NULL");
    } catch (Throwable $e) {
        error_log('ensureHousekeepingEnhancementsColumns warning: ' . $e->getMessage());
    }
}

/**
 * Resolve effective occupancy + children policy for a room type (and optional individual room override).
 */
function resolveOccupancyPolicy(array $room, ?array $individualRoom = null): array
{
    $maxGuests = max(0, (int)($room['max_guests'] ?? 0));
    if ($individualRoom !== null && array_key_exists('max_guests_override', $individualRoom) && $individualRoom['max_guests_override'] !== null && $individualRoom['max_guests_override'] !== '') {
        $maxGuests = max(0, (int)$individualRoom['max_guests_override']);
    }

    $single = (int)($room['single_occupancy_enabled'] ?? 1);
    $double = (int)($room['double_occupancy_enabled'] ?? 1);
    $triple = (int)($room['triple_occupancy_enabled'] ?? 1);
    $childrenAllowed = (int)($room['children_allowed'] ?? 1);

    if ($individualRoom !== null) {
        if (array_key_exists('single_occupancy_enabled_override', $individualRoom) && $individualRoom['single_occupancy_enabled_override'] !== null) {
            $single = (int)$individualRoom['single_occupancy_enabled_override'];
        }
        if (array_key_exists('double_occupancy_enabled_override', $individualRoom) && $individualRoom['double_occupancy_enabled_override'] !== null) {
            $double = (int)$individualRoom['double_occupancy_enabled_override'];
        }
        if (array_key_exists('triple_occupancy_enabled_override', $individualRoom) && $individualRoom['triple_occupancy_enabled_override'] !== null) {
            $triple = (int)$individualRoom['triple_occupancy_enabled_override'];
        }
        if (array_key_exists('children_allowed_override', $individualRoom) && $individualRoom['children_allowed_override'] !== null) {
            $childrenAllowed = (int)$individualRoom['children_allowed_override'];
        }
    }

    // Capacity always takes precedence
    if ($maxGuests < 1) {
        $single = 0;
    }
    if ($maxGuests < 2) {
        $double = 0;
    }
    if ($maxGuests < 3) {
        $triple = 0;
    }

    // Pricing policy: If occupancy pricing is NULL, use base price (allows booking up to max_guests)
    // Only disable occupancy if explicitly set to 0 (not NULL)
    if (array_key_exists('price_double_occupancy', $room)) {
        if ($room['price_double_occupancy'] === '0' || $room['price_double_occupancy'] === 0) {
            // Explicitly disabled
            $double = 0;
        }
        // NULL or positive value means enabled (NULL will use base price as fallback)
    }
    if (array_key_exists('price_triple_occupancy', $room)) {
        if ($room['price_triple_occupancy'] === '0' || $room['price_triple_occupancy'] === 0) {
            // Explicitly disabled
            $triple = 0;
        }
        // NULL or positive value means enabled (NULL will use base price as fallback)
    }

    return [
        'max_guests' => $maxGuests,
        'single_enabled' => $single ? 1 : 0,
        'double_enabled' => $double ? 1 : 0,
        'triple_enabled' => $triple ? 1 : 0,
        'children_allowed' => $childrenAllowed ? 1 : 0,
    ];
}

// Settings cache to avoid repeated queries
$_SITE_SETTINGS = [];

/**
 * Helper function to get setting value with file-based caching
 * DRAMATICALLY reduces database queries and remote connection overhead
 */
function getSetting(string $key, mixed $default = '')
{
    global $pdo, $_SITE_SETTINGS;

    // A missing setting is cached as this marker, never as the caller's default: callers pass
    // different defaults, and caching the first one made it stick for every later caller.
    $unset = '__rh_setting_unset__';
    // Also recognise the NUL-prefixed marker an earlier build wrote to the file cache.
    $isUnset = static function ($v) use ($unset): bool {
        return is_string($v) && ltrim($v, "\0") === $unset;
    };

    // Check in-memory cache first (fastest)
    if (isset($_SITE_SETTINGS[$key])) {
        return $isUnset($_SITE_SETTINGS[$key]) ? $default : $_SITE_SETTINGS[$key];
    }

    // Check file cache (much faster than database query)
    $cachedValue = getCache("setting_{$key}", null);
    if ($cachedValue !== null) {
        $_SITE_SETTINGS[$key] = $cachedValue;
        return $isUnset($cachedValue) ? $default : $cachedValue;
    }

    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $result = $stmt->fetch();
        $stored = $result ? $result['setting_value'] : $unset;

        // Cache in memory
        $_SITE_SETTINGS[$key] = $stored;

        // Cache in file for next request (1 hour TTL)
        setCache("setting_{$key}", $stored, 3600);

        return $isUnset($stored) ? $default : $stored;
    } catch (PDOException $e) {
        error_log("Error fetching setting: " . $e->getMessage());
        return $default;
    }
}

if (!function_exists('vat_mode')) {
    /**
     * Resolve the installation-wide VAT mode.
     *   'off'       — VAT disabled (or rate 0): no VAT anywhere.
     *   'inclusive' — prices already contain VAT; totals never inflate and
     *                 customer documents show only the rate, never an amount.
     *   'exclusive' — classic add-on-top VAT (default / legacy behaviour).
     */
    function vat_mode(): string
    {
        $enabled = rh_vat_enabled();
        if (!$enabled || (float)getSetting('vat_rate', 0) <= 0) {
            return 'off';
        }
        return getSetting('vat_pricing_mode', 'exclusive') === 'inclusive' ? 'inclusive' : 'exclusive';
    }
}

if (!function_exists('vat_components')) {
    /**
     * Split a priced amount into net / VAT / total according to vat_mode().
     * $base is the priced amount (sum of item/room prices before any add-on VAT).
     *
     * off:       net = base, vat = 0,                    total = base
     * inclusive: net = base/(1+r/100), vat = base - net, total = base
     * exclusive: net = base, vat = base*r/100,           total = base + vat
     *
     * @return array{mode:string, rate:float, net:float, vat:float, total:float}
     */
    function vat_components(float $base): array
    {
        $mode = vat_mode();
        $rate = $mode === 'off' ? 0.0 : (float)getSetting('vat_rate', 0);
        if ($mode === 'inclusive' && $rate > 0) {
            $net = round($base / (1 + ($rate / 100)), 2);
            $vat = round($base - $net, 2);
            return ['mode' => $mode, 'rate' => $rate, 'net' => $net, 'vat' => $vat, 'total' => round($base, 2)];
        }
        if ($mode === 'exclusive' && $rate > 0) {
            $vat = round($base * ($rate / 100), 2);
            return ['mode' => $mode, 'rate' => $rate, 'net' => round($base, 2), 'vat' => $vat, 'total' => round($base + $vat, 2)];
        }
        return ['mode' => 'off', 'rate' => 0.0, 'net' => round($base, 2), 'vat' => 0.0, 'total' => round($base, 2)];
    }
}

if (!function_exists('vat_shows_amount')) {
    /**
     * Whether customer-facing documents (invoices, receipts, quotations,
     * emails) should print a VAT amount line. Only exclusive mode itemises
     * the amount; inclusive mode shows just the rate note; off shows nothing.
     */
    function vat_shows_amount(): bool
    {
        return vat_mode() === 'exclusive';
    }
}

if (!function_exists('rh_guest_includes_note')) {
    /**
     * Guest-facing front-end note (owner 2026-10-24): the all-in rate is not itemised for guests, it just says what it
     * includes, naming only what is switched on. '' when both are off. Back end / documents still show amounts.
     */
    function rh_guest_includes_note(): string
    {
        $vatOn  = vat_mode() !== 'off';
        $levyOn = in_array(getSetting('tourism_levy_enabled', '0'), ['1', 1, true, 'true', 'on'], true)
            && (float)getSetting('tourism_levy_percent', 0) > 0;
        if ($vatOn && $levyOn) {
            return 'Includes VAT and tourism levy';
        }
        return $vatOn ? 'Includes VAT' : ($levyOn ? 'Includes tourism levy' : '');
    }
}

if (!function_exists('vat_document_value')) {
    /**
     * The value to print next to a "VAT" label on customer documents.
     * exclusive → the formatted amount (e.g. "MWK 13,200.00")
     * inclusive → rate-only wording (e.g. "Included at 16.5%") — never the amount
     * off       → em dash
     *
     * @param string $formattedAmount Amount already formatted with currency.
     */
    function vat_document_value(string $formattedAmount): string
    {
        $mode = vat_mode();
        if ($mode === 'exclusive') {
            return $formattedAmount;
        }
        if ($mode === 'inclusive') {
            $rate = (float)getSetting('vat_rate', 0);
            $rateLabel = rtrim(rtrim(number_format($rate, 2), '0'), '.');
            return 'Included at ' . $rateLabel . '%';
        }
        return '—';
    }
}

if (!function_exists('vat_document_note')) {
    /**
     * Rate-only wording for customer documents in inclusive mode
     * (e.g. "All prices are inclusive of VAT (16.5%).").
     * Empty string in exclusive/off modes.
     */
    function vat_document_note(): string
    {
        if (vat_mode() !== 'inclusive') {
            return '';
        }
        $rate = (float)getSetting('vat_rate', 0);
        $rateLabel = rtrim(rtrim(number_format($rate, 2), '0'), '.');
        return 'All prices are inclusive of VAT (' . $rateLabel . '%).';
    }
}

if (!function_exists('moduleEnabled')) {
    /**
     * Returns true if a feature module is enabled for this installation.
     * Fails open — if the table doesn't exist yet, every module is considered on.
     * Results are cached per request via static array.
     *
     * Module keys: bookings, housekeeping, pos, stock, conference, gym, finance, website_cms
     * Station sub-keys (require pos=on): station_kds, station_bds, station_cds, station_room_service
     */
    function moduleEnabled(string $module): bool
    {
        static $cache = null;
        static $tableExists = null;

        global $pdo;

        if ($tableExists === null) {
            try {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enabled_modules'");
                $stmt->execute();
                $tableExists = ((int)$stmt->fetchColumn() > 0);

                if (!$tableExists) {
                    // Create and seed the table on first use
                    $pdo->exec("CREATE TABLE IF NOT EXISTS enabled_modules (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        module_key VARCHAR(50) NOT NULL UNIQUE,
                        module_name VARCHAR(100) NOT NULL,
                        description VARCHAR(255) NOT NULL DEFAULT '',
                        is_enabled TINYINT(1) NOT NULL DEFAULT 1,
                        sort_order INT NOT NULL DEFAULT 0,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

                    $modules = [
                        ['bookings',             'Bookings & Reservations',  'Room bookings, check-in/out, calendar, rate plans', 1],
                        ['housekeeping',         'Housekeeping',              'Cleaning schedules, room maintenance, room status', 2],
                        ['pos',                  'Point of Sale',             'Restaurant, bar, KDS/BDS/CDS, menu management',    3],
                        ['stock',                'Stock & Inventory',         'Ingredients, recipes, stock orders, wastage',      4],
                        ['conference',           'Conference & Events',       'Conference rooms, event bookings, quotations',     5],
                        ['gym',                  'Gym & Fitness',             'Gym management, packages, inquiries',              6],
                        ['finance',              'Finance & Payments',        'Invoices, credit notes, reports, accounting',      7],
                        ['website_cms',          'Website & CMS',             'Gallery, pages, deals, reviews, social settings',  8],
                        // Station sub-modules (only relevant when pos=1)
                        ['station_kds',          'Kitchen Display (KDS)',     'Kitchen order display and ticket management',      31],
                        ['station_bds',          'Bar Display (BDS)',         'Bar order display and drink ticket management',    32],
                        ['station_cds',          'Coffee Bar Display (CDS)',  'Coffee bar order display and management',          33],
                        ['station_room_service', 'Room Service Station',      'In-room dining display and order management',      34],
                    ];

                    $ins = $pdo->prepare("INSERT IGNORE INTO enabled_modules (module_key, module_name, description, is_enabled, sort_order) VALUES (?,?,?,1,?)");
                    foreach ($modules as [$key, $name, $desc, $order]) {
                        $ins->execute([$key, $name, $desc, $order]);
                    }
                    $tableExists = true;
                }
            } catch (Throwable $e) {
                error_log('moduleEnabled table check failed: ' . $e->getMessage());
                $tableExists = false;
            }
        }

        // Table doesn't exist — fail open so nothing breaks (the licence still applies)
        if (!$tableExists) {
            return rh_module_licence_allows($module);
        }

        // Load all modules into cache on first real call
        if ($cache === null) {
            $cache = [];
            try {
                $rows = $pdo->query("SELECT module_key, is_enabled FROM enabled_modules")->fetchAll(PDO::FETCH_KEY_PAIR);
                foreach ($rows as $key => $val) {
                    $cache[(string)$key] = (bool)(int)$val;
                }
            } catch (Throwable $e) {
                error_log('moduleEnabled load failed: ' . $e->getMessage());
                return true; // fail open
            }
        }

        // Unknown module keys default to enabled. The licence is the ceiling (owner 2026-11-10): for a signed-in staff
        // member a module the hotel's licence does not include is off, whatever the switch above says.
        return ($cache[$module] ?? true) && rh_module_licence_allows($module);
    }
}

if (!function_exists('rh_module_licence_allows')) {
    /**
     * May the licence use this module (includes/licence.php rh_licence_module_allowed)? Only for a signed-in staff request:
     * the guest website and command-line jobs are never limited by the licence. Fails open.
     */
    function rh_module_licence_allows(string $module): bool
    {
        if (PHP_SAPI === 'cli' || !isset($_SESSION) || !is_array($_SESSION) || empty($_SESSION['admin_user_id'])) {
            return true;
        }
        if (!function_exists('rh_licence_module_allowed')) {
            $f = __DIR__ . '/../includes/licence.php';
            if (!is_file($f)) {
                return true;
            }
            require_once $f;
        }
        return rh_licence_module_allowed($module);
    }
}

if (!function_exists('getEnabledModules')) {
    /**
     * Returns array of all modules with their enabled state.
     * Used by the module settings admin page.
     */
    function getEnabledModules(): array
    {
        global $pdo;
        try {
            // Ensure table exists by calling moduleEnabled first
            moduleEnabled('bookings');
            return $pdo->query("SELECT module_key, module_name, description, is_enabled, sort_order FROM enabled_modules ORDER BY sort_order ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('getEnabledModules failed: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('rh_is_public_frontend_request')) {
    function rh_is_public_frontend_request(): bool
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return false;
        }

        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $requestPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? $scriptName);
        $requestPath = str_replace('\\', '/', $requestPath);

        $targets = [strtolower($scriptName), strtolower($requestPath)];
        foreach ($targets as $target) {
            if (preg_match('#(^|/)(admin|api|api_key|vendor|scripts)(/|$)#', $target)) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('rh_setting_enabled')) {
    function rh_setting_enabled(string $key, bool $default = false): bool
    {
        $fallback = $default ? '1' : '0';
        $value = strtolower(trim((string)getSetting($key, $fallback)));
        return in_array($value, ['1', 'true', 'on', 'yes'], true);
    }
}

if (!function_exists('rh_render_frontend_maintenance_response')) {
    function rh_render_frontend_maintenance_response(string $siteName, string $maintenanceMessage): void
    {
        $siteNameEsc = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');
        $messageEsc = nl2br(htmlspecialchars($maintenanceMessage, ENT_QUOTES, 'UTF-8'));
        echo '<!DOCTYPE html>'
            . '<html lang="en">'
            . '<head>'
            . '<meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Maintenance - ' . $siteNameEsc . '</title>'
            . '<style>'
            . 'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f7f3ee;color:#2A2723;font-family:"Jost",sans-serif;padding:1.5rem;}'
            . '.maintenance-card{width:min(100%,42rem);background:#fff;border:1px solid #E5DDD4;border-radius:18px;padding:2rem;box-shadow:0 20px 40px rgba(35,31,28,.08);}'
            . '.maintenance-eyebrow{margin:0 0 .8rem;font-size:.78rem;letter-spacing:.12em;text-transform:uppercase;color:#8A775F;font-weight:600;}'
            . '.maintenance-title{margin:0 0 1rem;font-family:"Cormorant Garamond",serif;font-weight:600;font-size:clamp(2rem,4vw,3rem);line-height:1.12;color:#231F1C;}'
            . '.maintenance-copy{margin:0;font-size:clamp(1rem,1.2vw,1.15rem);line-height:1.8;color:#5E554D;}'
            . '</style>'
            . '<link rel="preconnect" href="https://fonts.googleapis.com">'
            . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
            . '<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@400;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">'
            . '</head>'
            . '<body>'
            . '<main class="maintenance-card" aria-live="polite">'
            . '<p class="maintenance-eyebrow">Scheduled Maintenance</p>'
            . '<h1 class="maintenance-title">We will be right back.</h1>'
            . '<p class="maintenance-copy">' . $messageEsc . '</p>'
            . '</main>'
            . '</body>'
            . '</html>';
    }
}

if (!function_exists('rh_enforce_frontend_maintenance_mode')) {
    function rh_enforce_frontend_maintenance_mode(): void
    {
        if (!rh_is_public_frontend_request()) {
            return;
        }

        // The hotel's own switch, ORed with a guest-website window from the licence panel (includes/licence-maintenance.php:
        // read fresh, fails open, ends by this site's clock). The own switch and its message win; it is never changed here.
        $panelWindow = null;
        if (!rh_setting_enabled('site_maintenance_enabled', false)) {
            try {
                $maintFile = __DIR__ . '/../includes/licence-maintenance.php';
                if (is_file($maintFile)) { // a missing file (half-copied deploy) must never take the guest site down
                    require_once $maintFile;
                    $panelWindow = rh_maint_site_offline_block();
                }
            } catch (Throwable $e) {
                $panelWindow = null;
            }
            if ($panelWindow === null) {
                return;
            }
        }

        $siteName = (string)getSetting('site_name', 'Hotel');
        if ($panelWindow !== null) {
            $maintenanceMessage = rh_maint_site_message($panelWindow);
        } else {
            $maintenanceMessage = trim((string)getSetting(
                'site_maintenance_message',
                'Our website is temporarily unavailable while we complete scheduled maintenance. Please check back shortly.'
            ));
        }
        if ($maintenanceMessage === '') {
            $maintenanceMessage = 'Our website is temporarily unavailable while we complete scheduled maintenance. Please check back shortly.';
        }

        $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $requestPath = (string)(parse_url($requestUri, PHP_URL_PATH) ?? '/');
        $acceptHeader = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $wantsJson = $isAjax || strpos($acceptHeader, 'application/json') !== false;

        $ipAddress = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $logThrottleKey = 'maintenance_block_' . md5($ipAddress . '|' . $requestPath);
        if (getCache($logThrottleKey, null) === null) {
            setCache($logThrottleKey, 1, 600);
            if (function_exists('rh_log_event')) {
                rh_log_event('frontend/maintenance-mode', 'warning', 'Public request blocked by maintenance mode', [
                    'path' => $requestPath,
                    'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
                    'ip' => $ipAddress,
                ]);
            }
        }

        if (!headers_sent()) {
            http_response_code(503);
            header('Retry-After: ' . ($panelWindow !== null ? max(60, (int)$panelWindow['ends_at'] - time()) : 1800));
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Content-Type: ' . ($wantsJson ? 'application/json' : 'text/html') . '; charset=UTF-8');
        }

        if ($wantsJson) {
            echo json_encode([
                'success' => false,
                'error' => $maintenanceMessage,
                'code' => 503,
            ]);
            exit;
        }

        rh_render_frontend_maintenance_response($siteName, $maintenanceMessage);
        exit;
    }
}

rh_enforce_frontend_maintenance_mode();

/**
 * Helper function to get email setting value with caching
 * Handles encrypted settings like passwords
 */
function getEmailSetting(string $key, mixed $default = '')
{
    global $pdo;

    try {
        // Check if email_settings table exists (cached)
        $table_exists = getCache("table_email_settings", null);
        if ($table_exists === null) {
            $table_exists = $pdo->query("SHOW TABLES LIKE 'email_settings'")->rowCount() > 0;
            setCache("table_email_settings", $table_exists, 86400); // Cache for 24 hours
        }

        if (!$table_exists) {
            // Fallback to site_settings for backward compatibility
            return getSetting($key, $default);
        }

        // Try file cache first
        $cachedValue = getCache("email_setting_{$key}", null);
        if ($cachedValue !== null) {
            return $cachedValue;
        }

        $stmt = $pdo->prepare("SELECT setting_value, is_encrypted FROM email_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $result = $stmt->fetch();

        if (!$result) {
            return $default;
        }

        $value = $result['setting_value'];
        $is_encrypted = (bool)$result['is_encrypted'];

        // Handle encrypted values (like passwords)
        if ($is_encrypted && !empty($value)) {
            try {
                // Try to decrypt using database function
                $stmt = $pdo->prepare("SELECT decrypt_setting(?) as decrypted_value");
                $stmt->execute([$value]);
                $decrypted = $stmt->fetch();
                if ($decrypted && !empty($decrypted['decrypted_value'])) {
                    $value = $decrypted['decrypted_value'];
                } else {
                    // Fallback: use raw stored value when DB decrypt function is unavailable
                    // or returns empty unexpectedly. This keeps SMTP credentials usable.
                    $value = $result['setting_value'];
                }
            } catch (Exception $e) {
                // Fallback to raw stored value when decrypt function is missing/invalid.
                $value = $result['setting_value'];
            }
        }

        // Cache only plain values (6 hours). Encrypted ones (SMTP password etc.) are never written to a
        // cache file in decrypted form; they are read from the database each time.
        if (!$is_encrypted) {
            setCache("email_setting_{$key}", $value, 21600);
        }

        return $value;
    } catch (PDOException $e) {
        error_log("Error fetching email setting: " . $e->getMessage());
        return $default;
    }
}

/**
 * Helper function to get all email settings
 */
function getAllEmailSettings()
{
    global $pdo;

    $settings = [];
    try {
        // Check if email_settings table exists
        $table_exists = $pdo->query("SHOW TABLES LIKE 'email_settings'")->rowCount() > 0;

        if (!$table_exists) {
            return $settings;
        }

        $stmt = $pdo->query("SELECT setting_key, setting_value, is_encrypted, description FROM email_settings ORDER BY setting_group, setting_key");
        $results = $stmt->fetchAll();

        foreach ($results as $row) {
            $key = $row['setting_key'];
            $value = $row['setting_value'];
            $is_encrypted = (bool)$row['is_encrypted'];

            // Handle encrypted values
            if ($is_encrypted && !empty($value)) {
                try {
                    $stmt2 = $pdo->prepare("SELECT decrypt_setting(?) as decrypted_value");
                    $stmt2->execute([$value]);
                    $decrypted = $stmt2->fetch();
                    if ($decrypted && !empty($decrypted['decrypted_value'])) {
                        $value = $decrypted['decrypted_value'];
                    } else {
                        $value = ''; // Don't expose encrypted data
                    }
                } catch (Exception $e) {
                    $value = ''; // Don't expose encrypted data on error
                }
            }

            $settings[$key] = [
                'value' => $value,
                'encrypted' => $is_encrypted,
                'description' => $row['description']
            ];
        }

        return $settings;
    } catch (PDOException $e) {
        error_log("Error fetching all email settings: " . $e->getMessage());
        return $settings;
    }
}

/**
 * Helper function to update email setting
 */
function updateEmailSetting(string $key, mixed $value, ?string $description = null, bool $is_encrypted = false)
{
    global $pdo;

    try {
        // Check if email_settings table exists
        $table_exists = $pdo->query("SHOW TABLES LIKE 'email_settings'")->rowCount() > 0;

        if (!$table_exists) {
            // Fallback to site_settings for backward compatibility
            return updateSetting($key, $value);
        }

        // Handle encryption if needed
        $final_value = $value;
        $final_is_encrypted = $is_encrypted ? 1 : 0;
        if ($is_encrypted && !empty($value)) {
            try {
                $stmt = $pdo->prepare("SELECT encrypt_setting(?) as encrypted_value");
                $stmt->execute([$value]);
                $encrypted = $stmt->fetch();
                if ($encrypted && !empty($encrypted['encrypted_value'])) {
                    $final_value = $encrypted['encrypted_value'];
                    $final_is_encrypted = 1;
                } else {
                    // Encryption function exists but returned empty. Store plaintext to avoid
                    // breaking SMTP authentication flows.
                    $final_value = $value;
                    $final_is_encrypted = 0;
                }
            } catch (Exception $e) {
                // If database encryption functions are unavailable, preserve operability by
                // storing plaintext instead of failing save.
                error_log("Email setting encryption unavailable for {$key}, saving plaintext: " . $e->getMessage());
                $final_value = $value;
                $final_is_encrypted = 0;
            }
        }

        // Update or insert
        $sql = "INSERT INTO email_settings (setting_key, setting_value, is_encrypted, description)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                setting_value = VALUES(setting_value),
                is_encrypted = VALUES(is_encrypted),
                description = VALUES(description),
                updated_at = CURRENT_TIMESTAMP";

        // Hotel Settings change log (includes/settings-change-log.php): old value read only while that page's context is on.
        $rhLogOld = function_exists('rh_settings_log_old') ? rh_settings_log_old($pdo, 'email_settings', $key) : null;

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$key, $final_value, $final_is_encrypted, $description]);

        if ($rhLogOld !== null) {
            rh_settings_log_record('email_settings', $key, $rhLogOld['value'], is_scalar($value) ? (string)$value : '', $rhLogOld['encrypted'] || $final_is_encrypted === 1);
        }

        // Clear cache for this setting
        global $_SITE_SETTINGS;
        if (isset($_SITE_SETTINGS[$key])) {
            unset($_SITE_SETTINGS[$key]);
        }

        // Clear file cache entries so new SMTP/email settings apply immediately
        deleteCache("email_setting_{$key}");
        deleteCache("setting_{$key}");

        return true;
    } catch (PDOException $e) {
        error_log("Error updating email setting: " . $e->getMessage());
        return false;
    }
}

/**
 * Helper function to update setting (for backward compatibility)
 */
function updateSetting(string $key, mixed $value)
{
    global $pdo;

    try {
        $sql = "INSERT INTO site_settings (setting_key, setting_value)
                VALUES (?, ?)
                ON DUPLICATE KEY UPDATE
                setting_value = VALUES(setting_value),
                updated_at = CURRENT_TIMESTAMP";

        // Hotel Settings change log (includes/settings-change-log.php): old value read only while that page's context is on.
        $rhLogOld = function_exists('rh_settings_log_old') ? rh_settings_log_old($pdo, 'site_settings', $key) : null;

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$key, $value]);

        if ($rhLogOld !== null) {
            rh_settings_log_record('site_settings', $key, $rhLogOld['value'], is_scalar($value) ? (string)$value : '');
        }

        // Clear cache for this setting
        global $_SITE_SETTINGS;
        if (isset($_SITE_SETTINGS[$key])) {
            unset($_SITE_SETTINGS[$key]);
        }

        // Clear file cache copy so getSetting() returns fresh value immediately
        deleteCache("setting_{$key}");

        return true;
    } catch (PDOException $e) {
        error_log("Error updating setting: " . $e->getMessage());
        return false;
    }
}

/**
 * Check if booking email templates table exists (cached)
 */
function bookingEmailTemplatesTableExists()
{
    global $pdo;

    $cacheKey = 'table_booking_email_templates';
    $cached = getCache($cacheKey, null);
    if ($cached !== null) {
        return (bool)$cached;
    }

    try {
        $exists = $pdo->query("SHOW TABLES LIKE 'booking_email_templates'")->rowCount() > 0;
        setCache($cacheKey, $exists ? 1 : 0, 86400);
        return $exists;
    } catch (PDOException $e) {
        error_log("Error checking booking_email_templates table: " . $e->getMessage());
        return false;
    }
}

/**
 * Ensure booking email templates table exists
 */
function ensureBookingEmailTemplatesTable()
{
    global $pdo;

    if (bookingEmailTemplatesTableExists()) {
        return true;
    }

    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS booking_email_templates (
            id INT NOT NULL AUTO_INCREMENT,
            template_key VARCHAR(100) NOT NULL,
            template_name VARCHAR(150) NOT NULL,
            subject VARCHAR(255) NOT NULL,
            html_body MEDIUMTEXT NOT NULL,
            text_body TEXT DEFAULT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_template_key (template_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        setCache('table_booking_email_templates', 1, 86400);
        return true;
    } catch (PDOException $e) {
        error_log("Error creating booking_email_templates table: " . $e->getMessage());
        return false;
    }
}

/**
 * Get booking email template configuration
 */
function getBookingEmailTemplateConfig(string $templateKey, array $defaults = [])
{
    global $pdo;

    // One-off wording edited by FOH for this single send (includes/email-wording.php). It replaces only the
    // html_body of an active stored template; it is never cached and never saved to booking_email_templates.
    if (isset($GLOBALS['rh_email_wording_override'][$templateKey]) && is_string($GLOBALS['rh_email_wording_override'][$templateKey])) {
        $override = $GLOBALS['rh_email_wording_override'][$templateKey];
        unset($GLOBALS['rh_email_wording_override'][$templateKey]);
        try {
            $row = getBookingEmailTemplateConfig($templateKey, $defaults);
        } finally {
            $GLOBALS['rh_email_wording_override'][$templateKey] = $override;
        }
        // FOH edited this email: never fall back to the coded default. A template switched off, emptied or removed
        // since the editor opened stops the send (the senders catch this and report the email as not sent).
        if (trim((string)($row['subject'] ?? '')) === '' || trim((string)($row['html_body'] ?? '')) === ''
            || (int)($row['is_active'] ?? 0) !== 1 || trim($override) === '') {
            throw new RuntimeException('The email template changed after the wording was edited, so nothing was sent. Open "Edit email wording" again.');
        }
        $row['html_body'] = $override;
        $row['text_body'] = '';
        return $row;
    }

    $fallback = array_merge([
        'template_key' => $templateKey,
        'template_name' => $templateKey,
        'subject' => '',
        'html_body' => '',
        'text_body' => '',
        'is_active' => 1
    ], $defaults);

    if (!bookingEmailTemplatesTableExists()) {
        return $fallback;
    }

    $cacheKey = 'booking_email_template_' . $templateKey;
    $cached = getCache($cacheKey, null);
    if (is_array($cached)) {
        return array_merge($fallback, $cached);
    }

    try {
        $stmt = $pdo->prepare("SELECT template_key, template_name, subject, html_body, text_body, is_active FROM booking_email_templates WHERE template_key = ? LIMIT 1");
        $stmt->execute([$templateKey]);
        $template = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$template) {
            return $fallback;
        }

        $template = array_merge($fallback, $template);
        setCache($cacheKey, $template, 1800);
        return $template;
    } catch (PDOException $e) {
        error_log("Error fetching booking email template {$templateKey}: " . $e->getMessage());
        return $fallback;
    }
}

/**
 * Insert or update booking email template configuration
 */
function upsertBookingEmailTemplateConfig(string $templateKey, string $templateName, string $subject, string $htmlBody, string $textBody = '', int $isActive = 1)
{
    global $pdo;

    if (!ensureBookingEmailTemplatesTable()) {
        return false;
    }

    try {
        $sql = "INSERT INTO booking_email_templates (template_key, template_name, subject, html_body, text_body, is_active)
                VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    template_name = VALUES(template_name),
                    subject = VALUES(subject),
                    html_body = VALUES(html_body),
                    text_body = VALUES(text_body),
                    is_active = VALUES(is_active),
                    updated_at = CURRENT_TIMESTAMP";

        $stmt = $pdo->prepare($sql);
        $ok = $stmt->execute([
            $templateKey,
            $templateName,
            $subject,
            $htmlBody,
            $textBody,
            (int)$isActive
        ]);

        if ($ok) {
            deleteCache('booking_email_template_' . $templateKey);
        }

        return $ok;
    } catch (PDOException $e) {
        error_log("Error upserting booking email template {$templateKey}: " . $e->getMessage());
        return false;
    }
}

/**
 * Preload common settings for better performance
 */
function preloadCommonSettings()
{
    $common_settings = [
        'site_name',
        'site_description',
        'currency_symbol',
        'phone_main',
        'email_reservations',
        'email_info',
        'social_facebook',
        'social_instagram',
        'social_twitter'
    ];

    foreach ($common_settings as $setting) {
        getSetting($setting);
    }
}

// Preload common settings for faster page loads
preloadCommonSettings();

/**
 * Helper function to get all settings by group
 */
function getSettingsByGroup(string $group)
{
    global $pdo;

    // Check cache first
    $cached = getCache("settings_group_{$group}", null);
    if ($cached !== null) {
        return $cached;
    }

    try {
        $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM site_settings WHERE setting_group = ?");
        $stmt->execute([$group]);
        $result = $stmt->fetchAll();

        // Cache for 30 minutes
        setCache("settings_group_{$group}", $result, 1800);

        return $result;
    } catch (PDOException $e) {
        error_log("Error fetching settings: " . $e->getMessage());
        return [];
    }
}

/**
 * Helper function to get cached rooms with optional filters
 * Dramatically reduces database queries for room listings
 */
function getCachedRooms(array $filters = [])
{
    global $pdo;

    // Create cache key from filters
    $cacheKey = 'rooms_' . md5(json_encode($filters));
    $cached = getCache($cacheKey, null);
    if ($cached !== null) {
        return $cached;
    }

    try {
        $sql = "SELECT * FROM rooms WHERE is_active = 1";
        $params = [];

        if (!empty($filters['is_featured'])) {
            $sql .= " AND is_featured = 1";
        }

        $sql .= " ORDER BY display_order ASC, id ASC";

        if (!empty($filters['limit'])) {
            $sql .= " LIMIT ?";
            $params[] = (int)$filters['limit'];
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rooms = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (mediaTablesAvailable() && !empty($rooms)) {
            foreach ($rooms as &$roomRow) {
                $roomRow = applyManagedMediaOverrides($roomRow, 'rooms', $roomRow['id'] ?? '', ['image_url', 'video_path']);
            }
            unset($roomRow);
        }

        // Cache for 15 minutes
        setCache($cacheKey, $rooms, 900);

        return $rooms;
    } catch (PDOException $e) {
        error_log("Error fetching rooms: " . $e->getMessage());
        return [];
    }
}

/**
 * Helper function to get cached facilities
 */
function getCachedFacilities(array $filters = [])
{
    global $pdo;

    $cacheKey = 'facilities_' . md5(json_encode($filters));
    $cached = getCache($cacheKey, null);
    if ($cached !== null) {
        return $cached;
    }

    try {
        $sql = "SELECT * FROM facilities WHERE is_active = 1";
        $params = [];

        if (!empty($filters['is_featured'])) {
            $sql .= " AND is_featured = 1";
        }

        $sql .= " ORDER BY display_order ASC";

        if (!empty($filters['limit'])) {
            $sql .= " LIMIT ?";
            $params[] = (int)$filters['limit'];
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $facilities = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Cache for 30 minutes
        setCache($cacheKey, $facilities, 1800);

        return $facilities;
    } catch (PDOException $e) {
        error_log("Error fetching facilities: " . $e->getMessage());
        return [];
    }
}

/**
 * Helper function to get cached gallery images
 */
function getCachedGalleryImages()
{
    global $pdo;

    $cacheKey = 'gallery_images';
    $cached = getCache($cacheKey, null);
    if ($cached !== null) {
        return $cached;
    }

    try {
        $stmt = $pdo->query("
            SELECT id, title, description, image_url, video_path, video_type, category, display_order
            FROM hotel_gallery
            WHERE is_active = 1
            ORDER BY display_order ASC, id ASC
        ");
        $images = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (mediaTablesAvailable() && !empty($images)) {
            foreach ($images as &$imageRow) {
                $imageRow = applyManagedMediaOverrides($imageRow, 'hotel_gallery', $imageRow['id'] ?? '', ['image_url', 'video_path']);
            }
            unset($imageRow);
        }

        // Cache for 1 hour
        setCache($cacheKey, $images, 3600);

        return $images;
    } catch (PDOException $e) {
        error_log("Error fetching gallery images: " . $e->getMessage());
        return [];
    }
}

/**
 * Fetch active managed media items by placement key.
 *
 * Backward compatibility:
 * - $group_key remains the public API parameter name.
 * - It maps to managed_media_catalog.placement_key.
 */
function getManagedMediaItems(string $group_key, array $options = []): array
{
    global $pdo;

    $limit = isset($options['limit']) ? (int)$options['limit'] : 0;
    $mediaType = $options['media_type'] ?? null; // image|video|null

    // Unified catalog path (canonical)
    try {
        $sql = "
            SELECT
                c.id,
                NULL AS group_id,
                c.title,
                c.description,
                c.media_type,
                c.source_type,
                CASE WHEN c.source_type = 'upload' THEN c.media_url ELSE NULL END AS file_path,
                CASE WHEN c.source_type = 'url' THEN c.media_url ELSE NULL END AS external_url,
                c.mime_type,
                c.alt_text,
                c.caption,
                c.display_order,
                c.is_active,
                c.placement_key,
                c.page_slug,
                c.section_key,
                c.media_url
            FROM managed_media_catalog c
            WHERE c.placement_key = ?
              AND c.is_active = 1
              AND c.media_url IS NOT NULL
              AND c.media_url <> ''
        ";

        $params = [$group_key];

        if ($mediaType === 'image' || $mediaType === 'video') {
            $sql .= " AND c.media_type = ?";
            $params[] = $mediaType;
        }

        $sql .= " ORDER BY c.display_order ASC, c.id ASC";

        if ($limit > 0) {
            $sql .= " LIMIT " . $limit;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (PDOException $e) {
        error_log("Error fetching managed media ({$group_key}): " . $e->getMessage());
        return [];
    }
}

/**
 * Returns true when unified media mapping tables are available.
 */
function mediaTablesAvailable(): bool
{
    static $available = null;
    if ($available !== null) {
        return $available;
    }

    global $pdo;

    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'managed_media_links'");
        $hasLinks = (bool)$stmt->fetchColumn();
        $stmt = $pdo->query("SHOW TABLES LIKE 'managed_media_catalog'");
        $hasCatalog = (bool)$stmt->fetchColumn();
        $available = $hasLinks && $hasCatalog;
    } catch (Throwable $e) {
        $available = false;
    }

    return $available;
}

/**
 * Returns true when managed_media_catalog has legacy tracking columns.
 */
function mediaCatalogHasLegacyColumns(): bool
{
    static $hasLegacyColumns = null;
    if ($hasLegacyColumns !== null) {
        return $hasLegacyColumns;
    }

    global $pdo;

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM managed_media_catalog LIKE 'legacy_source'");
        $hasLegacySource = (bool)$stmt->fetchColumn();
        $stmt = $pdo->query("SHOW COLUMNS FROM managed_media_catalog LIKE 'legacy_id'");
        $hasLegacyId = (bool)$stmt->fetchColumn();
        $hasLegacyColumns = $hasLegacySource && $hasLegacyId;
    } catch (Throwable $e) {
        $hasLegacyColumns = false;
    }

    return $hasLegacyColumns;
}

/**
 * Infer media type from source column/path.
 */
function inferMediaTypeFromSource(string $sourceColumn, ?string $mediaUrl = null): string
{
    $column = strtolower($sourceColumn);
    $url = strtolower((string)$mediaUrl);

    if (strpos($column, 'video') !== false) {
        return 'video';
    }

    if (preg_match('/\.(mp4|webm|ogg|mov|m4v)(\?|$)/i', $url)) {
        return 'video';
    }

    return 'image';
}

/**
 * Return source type for a media URL/path.
 */
function inferSourceTypeFromMediaUrl(?string $mediaUrl): string
{
    return preg_match('#^https?://#i', trim((string)$mediaUrl)) ? 'url' : 'upload';
}

/**
 * Upsert canonical media + source mapping.
 *
 * @param string $sourceTable Legacy source table name
 * @param int|string $sourceRecordId Legacy record identifier
 * @param string $sourceColumn Legacy media column name
 * @param string|null $mediaUrl Media path/URL from source
 * @param array $context Optional context keys: title, description, caption, alt_text,
 *                       page_slug, section_key, placement_key, entity_type, entity_id,
 *                       display_order, source_context, use_case, media_type
 */
function upsertManagedMediaForSource(
    string $sourceTable,
    int|string $sourceRecordId,
    string $sourceColumn,
    ?string $mediaUrl,
    array $context = []
): bool {
    global $pdo;

    if (!mediaTablesAvailable()) {
        return false;
    }

    $sourceRecordId = (string)$sourceRecordId;
    $mediaUrl = trim((string)$mediaUrl);
    $sourceContext = trim((string)($context['source_context'] ?? ''));

    try {
        // If source media was removed, keep mapping row but mark inactive.
        if ($mediaUrl === '') {
            $deactivate = $pdo->prepare("UPDATE managed_media_links SET is_active = 0 WHERE source_table = ? AND source_record_id = ? AND source_column = ? AND source_context = ?");
            $deactivate->execute([$sourceTable, $sourceRecordId, $sourceColumn, $sourceContext]);
            return true;
        }

        $mediaType = (($context['media_type'] ?? '') === 'video' || ($context['media_type'] ?? '') === 'image')
            ? $context['media_type']
            : inferMediaTypeFromSource($sourceColumn, $mediaUrl);
        $sourceType = inferSourceTypeFromMediaUrl($mediaUrl);

        $legacySource = $sourceTable . '.' . $sourceColumn;
        $legacyId = ctype_digit($sourceRecordId) ? (int)$sourceRecordId : null;
        $catalogHasLegacyColumns = mediaCatalogHasLegacyColumns();

        $catalogId = null;

        if ($legacyId !== null && $catalogHasLegacyColumns) {
            $lookup = $pdo->prepare("SELECT id FROM managed_media_catalog WHERE legacy_source = ? AND legacy_id = ? LIMIT 1");
            $lookup->execute([$legacySource, $legacyId]);
            $catalogId = (int)($lookup->fetchColumn() ?: 0);
        }

        if ($catalogId <= 0) {
            $lookupByLink = $pdo->prepare("SELECT media_catalog_id FROM managed_media_links WHERE source_table = ? AND source_record_id = ? AND source_column = ? AND source_context = ? LIMIT 1");
            $lookupByLink->execute([$sourceTable, $sourceRecordId, $sourceColumn, $sourceContext]);
            $catalogId = (int)($lookupByLink->fetchColumn() ?: 0);
        }

        if ($catalogId > 0) {
            $updateCatalog = $pdo->prepare("UPDATE managed_media_catalog SET title = ?, description = ?, media_type = ?, source_type = ?, media_url = ?, mime_type = COALESCE(?, mime_type), alt_text = ?, caption = ?, placement_key = ?, page_slug = ?, section_key = ?, entity_type = ?, entity_id = ?, is_active = 1, display_order = ? WHERE id = ?");
            $updateCatalog->execute([
                (string)($context['title'] ?? ucfirst(str_replace('_', ' ', $sourceColumn))),
                (string)($context['description'] ?? ''),
                $mediaType,
                $sourceType,
                $mediaUrl,
                $context['mime_type'] ?? null,
                $context['alt_text'] ?? null,
                $context['caption'] ?? null,
                $context['placement_key'] ?? null,
                $context['page_slug'] ?? null,
                $context['section_key'] ?? null,
                $context['entity_type'] ?? null,
                $context['entity_id'] ?? null,
                (int)($context['display_order'] ?? 0),
                $catalogId,
            ]);
        } else {
            if ($catalogHasLegacyColumns) {
                $insertCatalog = $pdo->prepare("INSERT INTO managed_media_catalog (title, description, media_type, source_type, media_url, mime_type, alt_text, caption, placement_key, page_slug, section_key, entity_type, entity_id, is_active, display_order, legacy_source, legacy_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)");
                $insertCatalog->execute([
                    (string)($context['title'] ?? ucfirst(str_replace('_', ' ', $sourceColumn))),
                    (string)($context['description'] ?? ''),
                    $mediaType,
                    $sourceType,
                    $mediaUrl,
                    $context['mime_type'] ?? null,
                    $context['alt_text'] ?? null,
                    $context['caption'] ?? null,
                    $context['placement_key'] ?? null,
                    $context['page_slug'] ?? null,
                    $context['section_key'] ?? null,
                    $context['entity_type'] ?? null,
                    $context['entity_id'] ?? null,
                    (int)($context['display_order'] ?? 0),
                    $legacySource,
                    $legacyId,
                    $context['created_by'] ?? null,
                ]);
            } else {
                $insertCatalog = $pdo->prepare("INSERT INTO managed_media_catalog (title, description, media_type, source_type, media_url, mime_type, alt_text, caption, placement_key, page_slug, section_key, entity_type, entity_id, is_active, display_order, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)");
                $insertCatalog->execute([
                    (string)($context['title'] ?? ucfirst(str_replace('_', ' ', $sourceColumn))),
                    (string)($context['description'] ?? ''),
                    $mediaType,
                    $sourceType,
                    $mediaUrl,
                    $context['mime_type'] ?? null,
                    $context['alt_text'] ?? null,
                    $context['caption'] ?? null,
                    $context['placement_key'] ?? null,
                    $context['page_slug'] ?? null,
                    $context['section_key'] ?? null,
                    $context['entity_type'] ?? null,
                    $context['entity_id'] ?? null,
                    (int)($context['display_order'] ?? 0),
                    $context['created_by'] ?? null,
                ]);
            }
            $catalogId = (int)$pdo->lastInsertId();
        }

        $linkLookup = $pdo->prepare("SELECT id FROM managed_media_links WHERE source_table = ? AND source_record_id = ? AND source_column = ? AND source_context = ? LIMIT 1");
        $linkLookup->execute([$sourceTable, $sourceRecordId, $sourceColumn, $sourceContext]);
        $linkId = (int)($linkLookup->fetchColumn() ?: 0);

        if ($linkId > 0) {
            $updateLink = $pdo->prepare("UPDATE managed_media_links SET media_catalog_id = ?, media_type = ?, placement_key = ?, page_slug = ?, section_key = ?, entity_type = ?, entity_id = ?, use_case = ?, display_order = ?, is_active = 1 WHERE id = ?");
            $updateLink->execute([
                $catalogId,
                $mediaType,
                $context['placement_key'] ?? null,
                $context['page_slug'] ?? null,
                $context['section_key'] ?? null,
                $context['entity_type'] ?? null,
                $context['entity_id'] ?? null,
                $context['use_case'] ?? null,
                (int)($context['display_order'] ?? 0),
                $linkId,
            ]);
        } else {
            $insertLink = $pdo->prepare("INSERT INTO managed_media_links (media_catalog_id, source_table, source_record_id, source_column, source_context, media_type, placement_key, page_slug, section_key, entity_type, entity_id, use_case, display_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
            $insertLink->execute([
                $catalogId,
                $sourceTable,
                $sourceRecordId,
                $sourceColumn,
                $sourceContext,
                $mediaType,
                $context['placement_key'] ?? null,
                $context['page_slug'] ?? null,
                $context['section_key'] ?? null,
                $context['entity_type'] ?? null,
                $context['entity_id'] ?? null,
                $context['use_case'] ?? null,
                (int)($context['display_order'] ?? 0),
            ]);
        }

        return true;
    } catch (Throwable $e) {
        error_log('upsertManagedMediaForSource failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Fetch media mapping by source table/record keyed by source_column.
 */
function getManagedMediaMapForRecord(string $sourceTable, int|string $sourceRecordId): array
{
    global $pdo;

    if (!mediaTablesAvailable()) {
        return [];
    }

    try {
        $stmt = $pdo->prepare("SELECT l.source_column, l.media_type, c.media_url, c.mime_type FROM managed_media_links l INNER JOIN managed_media_catalog c ON c.id = l.media_catalog_id WHERE l.source_table = ? AND l.source_record_id = ? AND l.is_active = 1 AND c.is_active = 1");
        $stmt->execute([$sourceTable, (string)$sourceRecordId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[$row['source_column']] = $row;
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Apply managed media overrides onto a legacy record with fallback.
 */
function applyManagedMediaOverrides(array $record, string $sourceTable, int|string $sourceRecordId, array $columns): array
{
    $map = getManagedMediaMapForRecord($sourceTable, $sourceRecordId);
    if (empty($map)) {
        return $record;
    }

    foreach ($columns as $column) {
        if (!empty($map[$column]['media_url'])) {
            $record[$column] = $map[$column]['media_url'];
        }
    }

    return $record;
}

/**
 * Fetch first active managed media item for a group key.
 */
function getManagedMediaPrimary(string $group_key, ?string $media_type = null): ?array
{
    $items = getManagedMediaItems($group_key, [
        'media_type' => $media_type,
        'limit' => 1,
    ]);
    return $items[0] ?? null;
}

/**
 * Helper function to get cached testimonials
 */
function getCachedTestimonials(int $limit = 3)
{
    global $pdo;

    $cacheKey = "testimonials_{$limit}";
    $cached = getCache($cacheKey, null);
    if ($cached !== null) {
        return $cached;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT * FROM testimonials
            WHERE is_featured = 1 AND is_approved = 1
            ORDER BY display_order ASC
            LIMIT ?
        ");
        $stmt->execute([$limit]);
        $testimonials = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Cache for 30 minutes
        setCache($cacheKey, $testimonials, 1800);

        return $testimonials;
    } catch (PDOException $e) {
        error_log("Error fetching testimonials: " . $e->getMessage());
        return [];
    }
}

/**
 * Helper function to get cached policies
 */
function getCachedPolicies()
{
    global $pdo;

    $cacheKey = 'policies';
    $cached = getCache($cacheKey, null);
    if ($cached !== null) {
        return $cached;
    }

    try {
        $stmt = $pdo->query("
            SELECT slug, title, summary, content
            FROM policies
            WHERE is_active = 1
            ORDER BY display_order ASC, id ASC
        ");
        $policies = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Cache for 1 hour
        setCache($cacheKey, $policies, 3600);

        return $policies;
    } catch (PDOException $e) {
        error_log("Error fetching policies: " . $e->getMessage());
        return [];
    }
}

/**
 * Helper function to get cached About Us content
 */
function getCachedAboutUs()
{
    global $pdo;

    $cacheKey = 'about_us';
    $cached = getCache($cacheKey, null);
    if ($cached !== null) {
        return $cached;
    }

    try {
        // Get main about content
        $stmt = $pdo->prepare("SELECT * FROM about_us WHERE section_type = 'main' AND is_active = 1 ORDER BY display_order LIMIT 1");
        $stmt->execute();
        $about_content = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!empty($about_content)) {
            $about_content = applyManagedMediaOverrides($about_content, 'about_us', $about_content['id'] ?? '', ['image_url']);
        }

        // Get features
        $stmt = $pdo->prepare("SELECT * FROM about_us WHERE section_type = 'feature' AND is_active = 1 ORDER BY display_order");
        $stmt->execute();
        $about_features = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($about_features)) {
            foreach ($about_features as &$featureRow) {
                $featureRow = applyManagedMediaOverrides($featureRow, 'about_us', $featureRow['id'] ?? '', ['image_url']);
            }
            unset($featureRow);
        }

        // Get stats
        $stmt = $pdo->prepare("SELECT * FROM about_us WHERE section_type = 'stat' AND is_active = 1 ORDER BY display_order");
        $stmt->execute();
        $about_stats = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($about_stats)) {
            foreach ($about_stats as &$statsRow) {
                $statsRow = applyManagedMediaOverrides($statsRow, 'about_us', $statsRow['id'] ?? '', ['image_url']);
            }
            unset($statsRow);
        }

        $result = [
            'content' => $about_content,
            'features' => $about_features,
            'stats' => $about_stats
        ];

        // Cache for 1 hour
        setCache($cacheKey, $result, 3600);

        return $result;
    } catch (PDOException $e) {
        error_log("Error fetching about us content: " . $e->getMessage());
        return ['content' => null, 'features' => [], 'stats' => []];
    }
}

/**
 * Invalidate all data caches when content changes
 */
function invalidateDataCaches()
{
    // Use clearCacheByPattern() which reads each file's JSON key and matches by regex.
    // The old glob(md5(prefix).'*') approach never matched anything because cache
    // filenames use getReadableCacheFilename() not raw md5 hashes.
    $patterns = [
        'rooms_*',
        'facilities_*',
        'gallery_images',
        'page_hero*',
        'testimonials_*',
        'policies',
        'about_us',
        'settings_group_*',
        'setting_*', // single settings (e.g. a logo image set from the Media Portal)
    ];

    foreach ($patterns as $pattern) {
        clearCacheByPattern($pattern);
    }

    // The in-memory copy used by getSetting() for the rest of this request
    global $_SITE_SETTINGS;
    $_SITE_SETTINGS = [];
}

/**
 * Helper: fetch active page hero by page slug.
 * Returns associative array or null.
 */
function getPageHero(string $page_slug): ?array
{
    global $pdo;
    try {
        $stmt = $pdo->prepare("
            SELECT *
            FROM page_heroes
            WHERE page_slug = ? AND is_active = 1
            ORDER BY display_order ASC, id ASC
            LIMIT 1
        ");
        $stmt->execute([$page_slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // page_heroes is the canonical source-of-truth for hero media.
        // Avoid managed_media override precedence here so DB edits to page_heroes
        // are reflected immediately and predictably on the frontend.
        return $row ?: null;
    } catch (PDOException $e) {
        error_log("Error fetching page hero ({$page_slug}): " . $e->getMessage());
        return null;
    }
}

/**
 * Helper: fetch active page hero by exact page URL (e.g. /restaurant.php).
 * Returns associative array or null.
 */
function getPageHeroByUrl(string $page_url): ?array
{
    global $pdo;
    try {
        $stmt = $pdo->prepare("
            SELECT *
            FROM page_heroes
            WHERE page_url = ? AND is_active = 1
            ORDER BY display_order ASC, id ASC
            LIMIT 1
        ");
        $stmt->execute([$page_url]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // page_heroes is the canonical source-of-truth for hero media.
        // Avoid managed_media override precedence here so DB edits to page_heroes
        // are reflected immediately and predictably on the frontend.
        return $row ?: null;
    } catch (PDOException $e) {
        error_log("Error fetching page hero by url ({$page_url}): " . $e->getMessage());
        return null;
    }
}

/**
 * Helper: get hero for the current request without hardcoding per-page slugs.
 * Strategy:
 *  1) Try exact match on page_url (SCRIPT_NAME).
 *  2) Fallback to slug derived from current filename (basename without .php).
 */
function getCurrentPageHero(): ?array
{
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    if ($script) {
        $byUrl = getPageHeroByUrl($script);
        if ($byUrl) return $byUrl;
    }

    $path = $_SERVER['SCRIPT_FILENAME'] ?? $script;
    if (!$path) return null;

    $slug = strtolower(pathinfo($path, PATHINFO_FILENAME));
    $slug = str_replace('_', '-', $slug);

    return getPageHero($slug);
}

/**
 * Helper: fetch active page loader subtext by page slug.
 * Returns the subtext string if found and active, null otherwise.
 */
function getPageLoader(string $page_slug): ?string
{
    global $pdo;
    try {
        $stmt = $pdo->prepare("
            SELECT subtext
            FROM page_loaders
            WHERE page_slug = ? AND is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$page_slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['subtext'] : null;
    } catch (PDOException $e) {
        error_log("Error fetching page loader ({$page_slug}): " . $e->getMessage());
        return null;
    }
}

/**
 * Booking Lifecycle Constants and Helper Functions
 *
 * These functions standardize booking status transitions and validation
 * across the entire application to ensure consistent behavior.
 */

/**
 * Get booking statuses that consume room inventory (block availability)
 *
 * For room type availability: includes 'pending' as they hold inventory
 * For individual room availability: only 'confirmed' and 'checked-in' as they have assigned rooms
 *
 * NOTE: active 'tentative' bookings block availability until expiration
 * NOTE: 'cancelled' bookings do NOT block availability (they free up the room)
 *
 * @param bool $forIndividualRoom If true, returns stricter list for individual rooms
 * @return array List of statuses that block availability
 */
function getBookingStatusesThatBlockAvailability(bool $forIndividualRoom = false): array
{
    if ($forIndividualRoom) {
        // Any active booking assigned to a specific physical room blocks it.
        return ['pending', 'tentative', 'confirmed', 'checked-in'];
    }
    // Room type availability considers pending and tentative bookings as blocking
    // (they hold a room from the inventory pool until cancelled, expired, or converted)
    // Cancelled bookings do NOT block - they free up the room
    return ['pending', 'tentative', 'confirmed', 'checked-in'];
}

/**
 * Get booking statuses that are considered "active" (not cancelled, expired, no-show)
 *
 * @return array List of active booking statuses
 */
function getActiveBookingStatuses(): array
{
    return ['pending', 'tentative', 'confirmed', 'checked-in', 'checked-out'];
}

/**
 * Get booking statuses that are considered "terminal" (cannot transition to other states)
 *
 * @return array List of terminal booking statuses
 */
function getTerminalBookingStatuses(): array
{
    return ['cancelled', 'expired', 'no-show', 'checked-out'];
}

/**
 * Validate if a booking status transition is allowed
 *
 * @param string $currentStatus Current booking status
 * @param string $newStatus Desired new status
 * @return array ['allowed' => bool, 'reason' => string]
 */
function validateBookingStatusTransition(string $currentStatus, string $newStatus): array
{
    // Define valid transitions
    // NOTE: 'tentative' is NOT allowed from 'confirmed' - once confirmed or paid, cannot revert to tentative
    $validTransitions = [
        'pending' => ['tentative', 'confirmed', 'cancelled', 'expired'],
        'tentative' => ['confirmed', 'cancelled', 'expired'],
        'confirmed' => ['checked-in', 'cancelled', 'no-show'], // NO 'tentative' - confirmed bookings cannot revert
        'checked-in' => ['checked-out', 'confirmed'], // Can cancel check-in (revert to confirmed)
        'checked-out' => [], // Terminal state
        'cancelled' => [], // Terminal state
        'expired' => [], // Terminal state
        'no-show' => [], // Terminal state
    ];

    // Same status is always allowed (idempotent)
    if ($currentStatus === $newStatus) {
        return ['allowed' => true, 'reason' => ''];
    }

    // Check if transition is valid
    if (!isset($validTransitions[$currentStatus])) {
        return ['allowed' => false, 'reason' => "Unknown current status: {$currentStatus}"];
    }

    if (!in_array($newStatus, $validTransitions[$currentStatus], true)) {
        return ['allowed' => false, 'reason' => "Cannot transition from '{$currentStatus}' to '{$newStatus}'"];
    }

    return ['allowed' => true, 'reason' => ''];
}

/**
 * Booking reference prefix (Admin -> Booking Settings -> Booking references). 2-6 letters/digits,
 * upper-case; falls back to this hotel's own default when the setting is empty or invalid.
 * References are <prefix><year><6 digits>, e.g. RBH2026012345.
 */
function rh_booking_reference_prefix(): string
{
    $p = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)getSetting('booking_reference_prefix', '')));
    return strlen($p) >= 2 ? substr($p, 0, 6) : 'RBH';
}

/**
 * Optional "guest name for this room" on a group booking (bookings.room_guest_name). Trimmed,
 * control characters removed, whitespace collapsed, at most 150 characters; '' when not given.
 * The lead booker stays the booking's guest; this is only who sleeps in that room.
 */
function rh_clean_room_guest_name($value): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$value);
    $s = preg_replace('/\s+/u', ' ', (string)$s);
    $s = trim((string)$s);
    if (function_exists('mb_substr')) {
        return trim(mb_substr($s, 0, 150, 'UTF-8'));
    }
    return trim(substr($s, 0, 150));
}

/** Room line label with the optional per-room guest name: "Deluxe Room – Mr & Mrs Banda". Plain text, escape on output. */
function rh_room_label_with_guest(string $roomName, $roomGuestName): string
{
    $g = trim((string)$roomGuestName);
    return $g === '' ? $roomName : $roomName . ' – ' . $g;
}

/**
 * True once migration 083 added bookings.checkin_without_payment and bookings.checkin_arrangement_note.
 * A read-only information_schema probe (never DDL), cached once per request. Until the migration runs the
 * pay-later arrangement is simply off everywhere and check-in works exactly as before.
 */
function rh_checkin_arrangement_columns_present(?PDO $db = null): bool
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if ($db === null) {
        $db = $GLOBALS['pdo'] ?? null;
    }
    if (!$db instanceof PDO) {
        return false;
    }
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings'
            AND COLUMN_NAME IN ('checkin_without_payment', 'checkin_arrangement_note')");
        $st->execute();
        $cache = (int)$st->fetchColumn() === 2;
    } catch (Throwable $e) {
        error_log('[checkin-arrangement] column probe failed: ' . $e->getMessage());
        $cache = false;
    }
    return $cache;
}

/**
 * Extra SELECT columns the check-in rule reads, for queries that name their columns (a "b.*" query already has them).
 * The arrangement columns are only named when migration 083 has run, so a SELECT never names a missing column.
 * $alias: table alias without the dot ('' = none).
 * id / primary_booking_id / billing_account_id are what rh_checkin_arrangement_inherited() reads (a group member under a
 * pay-later primary, a booking on a company account): without them the save points refused what the list offered.
 */
function rh_checkin_rule_select(string $alias = ''): string
{
    $p = preg_replace('/[^A-Za-z0-9_]/', '', $alias);
    $p = $p !== '' ? $p . '.' : '';
    $cols = ", {$p}id, {$p}primary_booking_id, {$p}amount_due, {$p}amount_paid, {$p}total_amount, {$p}vat_amount, {$p}total_with_vat, {$p}folio_charges_total";
    if (rh_checkin_arrangement_columns_present()) {
        $cols .= ", {$p}checkin_without_payment, {$p}checkin_arrangement_note";
    }
    if (!function_exists('rh_billing_ready') && is_file(__DIR__ . '/../includes/billing-accounts.php')) {
        require_once __DIR__ . '/../includes/billing-accounts.php';
    }
    if (function_exists('rh_billing_ready') && rh_billing_ready()) {
        $cols .= ", {$p}billing_account_id"; // migration 084: only named once the column exists
    }
    return $cols;
}

/**
 * SQL to append to a WHERE on bookings: leaves out bookings with an approved pay-later arrangement
 * (checkin_without_payment = 1) from the automatic payment chasers (unpaid-confirmed reminder / auto-release,
 * overdue balance reminders). A group member whose PRIMARY booking has the arrangement is left out too (the group
 * is one arrangement). '' when migration 083 has not run, so no query ever names a missing column.
 * $present = null: probe the database (cached); true/false: forced (pure tests).
 */
function rh_checkin_arrangement_exclude_sql(string $alias = 'b', ?bool $present = null): string
{
    // A booking on a company account (migration 084) is never chased either, even if its 083 switch was turned off.
    $billing = '';
    if ($present === null) {
        $present = rh_checkin_arrangement_columns_present();
        if (!function_exists('rh_billing_exclude_sql')) {
            require_once __DIR__ . '/../includes/billing-accounts.php';
        }
        $billing = rh_billing_exclude_sql($alias);
    }
    if (!$present) {
        return $billing;
    }
    $a = preg_replace('/[^A-Za-z0-9_]/', '', $alias);
    $outer = $a !== '' ? $a : 'bookings';
    return ' AND COALESCE(' . ($a !== '' ? $a . '.' : '') . 'checkin_without_payment, 0) = 0'
        . ' AND NOT EXISTS (SELECT 1 FROM bookings arr_pb WHERE arr_pb.id = ' . $outer . '.primary_booking_id AND COALESCE(arr_pb.checkin_without_payment, 0) = 1)'
        . $billing;
}

/**
 * Whether a booking row shows nothing left to pay (e.g. a house stay priced at 0). Uses only what the row carries:
 * amount_due, and when present the bill itself (total_with_vat, else total_amount + vat_amount, plus folio charges)
 * minus amount_paid, so a stale amount_due of 0 on an unpaid bill never lets a booking through. No figures = false.
 */
function rh_checkin_owes_nothing(array $b): bool
{
    $tol = defined('BALANCE_TOLERANCE') ? (float)BALANCE_TOLERANCE : 0.01;
    $known = false;
    $owed = 0.0;
    if (array_key_exists('amount_due', $b) && $b['amount_due'] !== null && is_numeric($b['amount_due'])) {
        $known = true;
        $owed = max($owed, (float)$b['amount_due']);
    }
    if (array_key_exists('amount_paid', $b) && (array_key_exists('total_with_vat', $b) || array_key_exists('total_amount', $b))) {
        $bill = (float)($b['total_with_vat'] ?? 0);
        if ($bill <= 0) {
            $bill = (float)($b['total_amount'] ?? 0) + (float)($b['vat_amount'] ?? 0);
        }
        $bill += (float)($b['folio_charges_total'] ?? 0);
        $known = true;
        $owed = max($owed, round($bill - (float)$b['amount_paid'], 2));
    }
    return $known && $owed <= $tol;
}

/**
 * Payment part of the check-in rule (validateCheckIn is the one rule; screens use this to label their gate):
 *   'paid'         payment_status shows a payment (partial is enough; the balance is collected at reception)
 *   'nothing_owed' nothing paid but nothing is owed either (e.g. a stay priced at 0)
 *   'arrangement'  nothing paid, but the booking has "Check in before payment" switched on (agreed pay-later
 *                  arrangement: invoiced company, owner's stay). The balance stays owed and visible.
 *   'blocked'      none of the above
 * A row without the checkin_without_payment key (column missing / not selected) = arrangement off.
 */
function rh_checkin_payment_gate(array $booking): string
{
    $ps = (string)($booking['payment_status'] ?? '');
    if ($ps !== 'unpaid' && $ps !== '') {
        return 'paid';
    }
    if (rh_checkin_owes_nothing($booking)) {
        return 'nothing_owed';
    }
    if (!empty($booking['checkin_without_payment'])) {
        return 'arrangement';
    }
    // Company pays later (fix 2026-11-13): the booking's own company, or a group member whose PRIMARY has the pay-later
    // switch or a company (the switch is set on the primary only) - the same rule as rh_checkin_arrangement_exclude_sql.
    if (function_exists('rh_checkin_arrangement_inherited') && rh_checkin_arrangement_inherited($booking)) {
        return 'arrangement';
    }
    return 'blocked';
}

/**
 * Whether a booking is covered by a pay-later arrangement it does not carry in its own switch: its own company
 * (migration 084), or its primary booking's switch / company. Reads the primary fresh (no cache). Needs the row's
 * billing_account_id / primary_booking_id keys; missing keys = false.
 */
function rh_checkin_arrangement_inherited(array $booking): bool
{
    global $pdo;
    if (!$pdo instanceof PDO) {
        return false;
    }
    if (!function_exists('rh_billing_ready') && is_file(__DIR__ . '/../includes/billing-accounts.php')) {
        require_once __DIR__ . '/../includes/billing-accounts.php';
    }
    $billing = function_exists('rh_billing_ready') && rh_billing_ready($pdo);
    if ($billing && (int)($booking['billing_account_id'] ?? 0) > 0) {
        return true;
    }
    $pid = (int)($booking['primary_booking_id'] ?? 0);
    if ($pid <= 0 || $pid === (int)($booking['id'] ?? 0)) {
        return false;
    }
    $cols = [];
    if (rh_checkin_arrangement_columns_present($pdo)) {
        $cols[] = 'COALESCE(checkin_without_payment, 0) AS sw';
    }
    if ($billing) {
        $cols[] = 'billing_account_id';
    }
    if (!$cols) {
        return false;
    }
    try {
        $st = $pdo->prepare('SELECT ' . implode(', ', $cols) . ' FROM bookings WHERE id = ?');
        $st->execute([$pid]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('rh_checkin_arrangement_inherited: ' . $e->getMessage());
        return false;
    }
    return $p && (!empty($p['sw']) || (int)($p['billing_account_id'] ?? 0) > 0);
}

/**
 * Validate if a booking can be checked in. The ONE check-in rule: confirmed, arrival date reached, and either some
 * payment recorded, nothing owed, or the pay-later arrangement switched on for this booking.
 *
 * @param array $booking Booking record (must include status, payment_status, check_in_date; optional amount_due /
 *                       amount_paid / total_with_vat / folio_charges_total / checkin_without_payment / checkin_arrangement_note)
 * @return array ['allowed' => bool, 'reason' => string, 'via_arrangement' => bool, 'arrangement_note' => string,
 *               'late_days' => int, 'stay_ended' => bool]
 *               via_arrangement = true only when the pay-later arrangement alone let it through. late_days = days
 *               the booked check-in is behind today; stay_ended = the booked check-out is today or earlier (needs
 *               check_out_date in the row, else false). Neither blocks.
 */
function validateCheckIn(array $booking): array
{
    // late_days / stay_ended (owner 2026-11-12 "Dont assume, have options"): never block, only tell the caller
    // how late the arrival is and whether the booked stay is already over, so the check-in dialog can ask.
    $late = ['late_days' => 0, 'stay_ended' => false];
    $ciRaw = substr((string)($booking['check_in_date'] ?? ''), 0, 10);
    $coRaw = substr((string)($booking['check_out_date'] ?? ''), 0, 10);
    $todayYmd = date('Y-m-d');
    if ($ciRaw !== '' && strtotime($ciRaw) !== false && $ciRaw < $todayYmd) {
        $late['late_days'] = (int)(new DateTime($ciRaw))->diff(new DateTime($todayYmd))->days;
    }
    $late['stay_ended'] = $coRaw !== '' && strtotime($coRaw) !== false && $coRaw <= $todayYmd;

    $requiredFields = ['status', 'payment_status', 'check_in_date'];
    foreach ($requiredFields as $field) {
        if (!array_key_exists($field, $booking)) {
            return ['allowed' => false, 'reason' => "Missing required field: {$field}", 'via_arrangement' => false, 'arrangement_note' => ''] + $late;
        }
    }

    if ($booking['status'] !== 'confirmed') {
        return ['allowed' => false, 'reason' => "Booking must be CONFIRMED to check in (current: {$booking['status']})", 'via_arrangement' => false, 'arrangement_note' => ''] + $late;
    }

    // Unpaid bookings cannot check in unless nothing is owed or a pay-later arrangement is on;
    // partial payment is allowed (balance collected at reception).
    $payGate = rh_checkin_payment_gate($booking);
    if ($payGate === 'blocked') {
        return ['allowed' => false, 'reason' => "Booking must have at least a partial payment to check in (current: {$booking['payment_status']})", 'via_arrangement' => false, 'arrangement_note' => ''] + $late;
    }

    // individual_room_id is NOT a hard requirement — not all properties track physical room numbers,
    // and auto-assigned bookings legitimately have no individual_room_id set.

    // Date-based validation: check-in only allowed on or after check-in date
    $check_in_date = new DateTime((string)$booking['check_in_date']);
    $check_in_date->setTime(0, 0, 0);
    $today = new DateTime('today');

    if ($check_in_date > $today) {
        return ['allowed' => false, 'reason' => "Check-in date has not been reached yet (check-in: {$booking['check_in_date']})", 'via_arrangement' => false, 'arrangement_note' => ''] + $late;
    }

    $viaArrangement = $payGate === 'arrangement';
    return [
        'allowed' => true,
        'reason' => '',
        'via_arrangement' => $viaArrangement,
        'arrangement_note' => $viaArrangement ? trim((string)($booking['checkin_arrangement_note'] ?? '')) : '',
    ] + $late;
}

/**
 * Timeline entry after a check-in that went ahead only because of the pay-later arrangement
 * ("Checked in under pay-later arrangement: <note>"). Call it only when validateCheckIn() said via_arrangement.
 */
function logCheckInUnderArrangement(int $bookingId, string $bookingReference, string $note, ?int $userId, ?string $userName = null): void
{
    if (!function_exists('logBookingEvent')) {
        require_once __DIR__ . '/../includes/booking-timeline.php';
    }
    $note = trim($note);
    logBookingEvent(
        $bookingId, $bookingReference, 'Checked in under pay-later arrangement', 'update',
        'Checked in under pay-later arrangement: ' . ($note !== '' ? $note : '(no note)') . '. Nothing had been paid; the balance stays owed.',
        null, null, 'admin', $userId, $userName,
        ['checkin_without_payment' => 1, 'arrangement_note' => $note]
    );
}

/**
 * SQL condition (no bound parameters): the room row aliased $alias has an open housekeeping task.
 * Default: any open task (pending / in progress / blocked) - what the housekeeping_status flag
 * mirrors, used to spot a stale flag. $gate = true is the clean-room rule used by check-in, assigning
 * and room change (same as "Rooms to Clean" plus the old due-date rule): a pending / in-progress task
 * due today or earlier (or undated); a deep clean scheduled for next week does not block today.
 * individual_rooms.housekeeping_status alone is only a display flag and can go stale (task deleted by
 * hand), so it never blocks by itself.
 */
function rh_room_open_task_sql(string $alias = 'ir', bool $gate = false): string
{
    $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
    if ($gate) {
        return "EXISTS (SELECT 1 FROM housekeeping_assignments hkx WHERE hkx.individual_room_id = {$a}.id AND hkx.status IN ('pending', 'in_progress') AND (hkx.due_date IS NULL OR hkx.due_date <= CURDATE()))";
    }
    return "EXISTS (SELECT 1 FROM housekeeping_assignments hkx WHERE hkx.individual_room_id = {$a}.id AND hkx.status IN ('pending', 'in_progress', 'blocked'))";
}

/**
 * Reset a stale housekeeping_status flag: when the room has no open housekeeping task and its status
 * is not 'cleaning', a leftover 'pending' / 'in_progress' flag is set back to 'completed'. Call after
 * housekeeping tasks are deleted or cancelled. Returns true if a flag was reset. Never throws.
 */
function rh_room_clear_stale_hk_flag(PDO $pdo, int $roomId): bool
{
    try {
        $st = $pdo->prepare("UPDATE individual_rooms ir SET ir.housekeeping_status = 'completed', ir.housekeeping_notes = NULL
            WHERE ir.id = ? AND ir.housekeeping_status IN ('pending', 'in_progress') AND ir.status <> 'cleaning'
              AND NOT " . rh_room_open_task_sql('ir'));
        $st->execute([$roomId]);
        return $st->rowCount() > 0;
    } catch (Throwable $e) {
        error_log('rh_room_clear_stale_hk_flag warning: ' . $e->getMessage());
        return false;
    }
}

/**
 * Rooms on a booking that housekeeping has not released: room status other than
 * 'available', or an open housekeeping task.
 *
 * @return array<int,array{id:int,room_number:string,status:string,housekeeping_status:?string}>
 */
function getBookingRoomsNotReady(int $bookingId): array
{
    global $pdo;
    $ids = getBookingRoomIds($bookingId);
    if (empty($ids)) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    // Not clean = an open housekeeping task (the same rule as "Rooms to Clean"); the leftover
    // housekeeping_status flag alone no longer blocks.
    $st = $pdo->prepare("SELECT id, room_number, status, housekeeping_status FROM individual_rooms ir
        WHERE id IN ($ph) AND (status <> 'available' OR " . rh_room_open_task_sql('ir', true) . ")");
    $st->execute(array_values($ids));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Clean-room gate for check-in (owner decision 2026-10-02): blocked while any assigned room
 * is not marked clean, unless a user holding 'checkin_room_not_ready' explicitly confirmed
 * ($override). Same shape as evaluateCheckoutBalance().
 *
 * @return array{allowed:bool,override:bool,needs_confirm:bool,can_override:bool,message:string,rooms:array}
 */
/**
 * Check-in of a joined-room booking that holds no rooms yet (step 8e, owner 2026-11-15): join a free pair for the
 * stay now (autoAssignIndividualRoom -> assignRoomCombinationToBooking, own transaction, usual locks and stock
 * checks); with no free pair the check-in is refused, because a joined booking always holds a whole pair. Any
 * other booking, or one that already holds rooms, is left alone. Call it AFTER validateCheckIn() passed and
 * BEFORE evaluateCheckInRoomReady(), outside any open transaction; never from render/preview code.
 *
 * @return array{ok:bool, message:string, assigned:string}
 */
function rh_checkin_ensure_joined_pair(int $bookingId): array
{
    global $pdo;
    $res = ['ok' => true, 'message' => '', 'assigned' => ''];
    $st = $pdo->prepare("SELECT room_id, individual_room_id, booking_reference FROM bookings WHERE id = ?");
    $st->execute([$bookingId]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) {
        return $res;
    }
    $typeId = (int)$b['room_id'];
    $isJoinedType = roomTypeHasActiveCombinations($typeId) || rh_joined_type_without_pairs($typeId);
    if (!$isJoinedType || !empty($b['individual_room_id']) || !empty(getBookingRoomIds($bookingId))) {
        return $res;
    }
    $as = roomTypeHasActiveCombinations($typeId) ? autoAssignIndividualRoom($bookingId) : ['success' => false];
    if (empty($as['success']) || empty($as['room_ids'])) {
        $res['ok'] = false;
        $res['message'] = 'No free joined pair for this stay. Assign rooms first (Bookings > Assign room), then check the guest in.';
        return $res;
    }
    $res['assigned'] = (string)($as['assigned_room_number'] ?? '');
    if (function_exists('logBookingAudit')) {
        logBookingAudit($bookingId, 'room_assigned', ['individual_room_id' => null, 'room_combination_id' => null],
            ['individual_room_id' => $as['assigned_room_id'] ?? null],
            'Joined rooms ' . $res['assigned'] . ' assigned automatically at check-in', (string)$b['booking_reference']);
    }
    return $res;
}

function evaluateCheckInRoomReady(int $bookingId, ?int $userId, bool $override = false): array
{
    $res = ['allowed' => true, 'override' => false, 'needs_confirm' => false, 'can_override' => false, 'message' => '', 'rooms' => []];
    $rooms = getBookingRoomsNotReady($bookingId);
    if (!$rooms) {
        return $res;
    }
    // Step 12a (R2): the "not clean" override only covers a room that still needs cleaning. A room another guest
    // is in, or one under maintenance / out of order, is always refused (the override would wipe that status).
    $hard = [];
    foreach ($rooms as $r) {
        $why = rh_checkin_room_hard_block((string)$r['status']);
        if ($why !== null) {
            $hard[] = 'Room ' . $r['room_number'] . ' (' . $why . ')';
        }
    }
    if ($hard) {
        $res['rooms'] = $rooms;
        $res['allowed'] = false;
        $res['message'] = 'Check-in blocked: ' . implode(', ', $hard) . '. Move the booking to another room first, or release the room when it is really free.';
        return $res;
    }
    $labels = [];
    foreach ($rooms as $r) {
        $why = (string)$r['status'] !== 'available'
            ? str_replace('_', ' ', (string)$r['status'])
            : 'cleaning not finished';
        $labels[] = 'Room ' . $r['room_number'] . ' (' . $why . ')';
    }
    $list = implode(', ', $labels);
    $can = $userId !== null && $userId > 0 && function_exists('hasPermission') && hasPermission($userId, 'checkin_room_not_ready');
    $res['rooms'] = $rooms;
    $res['can_override'] = $can;
    if (!$can) {
        $res['allowed'] = false;
        $res['message'] = 'Check-in blocked: ' . $list . ' is not marked clean yet. Ask housekeeping to finish the room, or ask someone with the "Check-in to Room Not Clean" permission.';
    } elseif (!$override) {
        $res['allowed'] = false;
        $res['needs_confirm'] = true;
        $res['message'] = $list . ' is not marked clean yet. Confirm to check the guest in anyway (recorded in the booking timeline).';
    } else {
        $res['override'] = true;
    }
    return $res;
}

/** Timeline entry for a check-in that went ahead into a room not marked clean. */
function logCheckInRoomNotReadyOverride(int $bookingId, string $bookingReference, array $rooms, ?int $userId, ?string $userName = null): void
{
    if (!function_exists('logBookingEvent')) {
        require_once __DIR__ . '/../includes/booking-timeline.php';
    }
    $numbers = array_map(static function ($r) { return (string)$r['room_number']; }, $rooms);
    logBookingEvent(
        $bookingId, $bookingReference, 'Checked in to a room not marked clean', 'check_in',
        'Room ' . implode(', ', $numbers) . ' was not marked clean' . ($userName ? ' (authorised by ' . $userName . ')' : ''),
        null, null, 'admin', $userId, $userName,
        ['rooms' => $rooms, 'authorised_by_user_id' => $userId]
    );
}

/**
 * Validate if a booking can be checked out
 *
 * @param array $booking Booking record (must include status, check_out_date)
 * @return array ['allowed' => bool, 'reason' => string]
 */
function validateCheckOut(array $booking): array
{
    $requiredFields = ['status', 'check_out_date'];
    foreach ($requiredFields as $field) {
        if (!isset($booking[$field])) {
            return ['allowed' => false, 'reason' => "Missing required field: {$field}"];
        }
    }

    if ($booking['status'] !== 'checked-in') {
        return ['allowed' => false, 'reason' => "Booking must be CHECKED-IN to check out (current: {$booking['status']})"];
    }

    // A plain checkout is for the booked departure day only. A late departure (extra nights to charge
    // or waive) or an early one (unused nights to refund or keep) must go through the settlement
    // window on the bookings list, so the money decision is made and recorded, never skipped.
    $settle = rh_checkout_settlement_reason($booking);
    if ($settle !== null) {
        return ['allowed' => false, 'reason' => $settle, 'needs_settlement' => true];
    }

    return ['allowed' => true, 'reason' => ''];
}

/**
 * Why a checkout needs the settlement step (late or early departure), or null on the booked day.
 */
function rh_checkout_settlement_reason(array $booking): ?string
{
    $out = substr((string)($booking['check_out_date'] ?? ''), 0, 10);
    $today = date('Y-m-d');
    if ($out === '' || $out === $today) {
        return null;
    }
    $days = (int)(new DateTime($out))->diff(new DateTime($today))->days;
    return $out < $today
        ? "The booked departure ({$out}) was {$days} day(s) ago. Use Checkout on the bookings list to say when the guest left; the bill follows that date."
        : "The guest is leaving {$days} night(s) before the booked departure ({$out}). Use Checkout on the bookings list to say when the guest left and refund (or keep) the unused night(s).";
}

/**
 * Validate if a room can be assigned to a booking
 *
 * @param array $booking Booking record (must include status)
 * @return array ['allowed' => bool, 'reason' => string]
 */
function validateRoomAssignment(array $booking): array
{
    if (!isset($booking['status'])) {
        return ['allowed' => false, 'reason' => "Missing required field: status"];
    }

    // A checked-in (in-house) guest may be moved to another room of the same type, e.g. a faulty
    // room. assignIndividualRoomToBooking() then needs a clean room and sends the old one to housekeeping.
    if (!in_array($booking['status'], ['confirmed', 'checked-in'], true)) {
        return ['allowed' => false, 'reason' => "Rooms can only be assigned to CONFIRMED bookings (current: {$booking['status']})"];
    }

    return ['allowed' => true, 'reason' => ''];
}

function getIndividualRoomEffectivePolicy(int $roomTypeId, int $individualRoomId): ?array
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("
            SELECT
                ir.id,
                ir.room_type_id,
                ir.room_number,
                ir.room_name,
                ir.floor,
                ir.single_occupancy_enabled_override,
                ir.double_occupancy_enabled_override,
                ir.triple_occupancy_enabled_override,
                ir.children_allowed_override,
                ir.max_guests_override,
                r.max_guests,
                r.single_occupancy_enabled,
                r.double_occupancy_enabled,
                r.triple_occupancy_enabled,
                r.children_allowed,
                r.price_double_occupancy,
                r.price_triple_occupancy
            FROM individual_rooms ir
            JOIN rooms r ON r.id = ir.room_type_id
            WHERE ir.id = ? AND ir.room_type_id = ? AND ir.is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$individualRoomId, $roomTypeId]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            return null;
        }

        return [
            'room' => $room,
            'policy' => resolveOccupancyPolicy($room, $room),
        ];
    } catch (PDOException $e) {
        error_log('Error resolving individual room policy: ' . $e->getMessage());
        return null;
    }
}

function autoAssignConfirmedPaidBooking(int $bookingId): array
{
    global $pdo;

    $result = [
        'success' => false,
        'message' => '',
        'assigned_room_id' => null,
        'assigned_room_number' => null,
    ];

    try {
        $stmt = $pdo->prepare("SELECT status, payment_status, individual_room_id FROM bookings WHERE id = ?");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$booking) {
            $result['message'] = 'Booking not found';
            return $result;
        }

        if (!empty($booking['individual_room_id'])) {
            $result['success'] = true;
            $result['message'] = 'Room already assigned';
            $result['assigned_room_id'] = (int)$booking['individual_room_id'];
            return $result;
        }

        if ($booking['status'] !== 'confirmed') {
            $result['message'] = 'Booking must be confirmed before auto-assignment';
            return $result;
        }

        if (!in_array($booking['payment_status'], ['paid', 'completed'], true)) {
            $result['message'] = 'Booking must be paid before auto-assignment';
            return $result;
        }

        return autoAssignIndividualRoom($bookingId);
    } catch (PDOException $e) {
        error_log('Error checking auto-assignment readiness: ' . $e->getMessage());
        $result['message'] = 'Database error during auto-assignment readiness check';
        return $result;
    }
}

/**
 * Validate if a booking can be cancelled
 *
 * Cancellation is only allowed before guest checks in.
 * Once checked-in, booking cannot be cancelled (must use check-out instead).
 *
 * @param array $booking Booking record (must include status)
 * @return array ['allowed' => bool, 'reason' => string]
 */
function validateBookingCancellation(array $booking): array
{
    if (!isset($booking['status'])) {
        return ['allowed' => false, 'reason' => "Missing required field: status"];
    }

    // Block cancellation for checked-in, checked-out, cancelled, no-show bookings
    $nonCancellableStatuses = ['checked-in', 'checked-out', 'cancelled', 'no-show'];
    if (in_array($booking['status'], $nonCancellableStatuses, true)) {
        if ($booking['status'] === 'checked-in') {
            return ['allowed' => false, 'reason' => "Cannot cancel booking: guest has already checked in (use check-out instead)"];
        }
        if ($booking['status'] === 'checked-out') {
            return ['allowed' => false, 'reason' => "Cannot cancel booking: guest has already checked out"];
        }
        if ($booking['status'] === 'cancelled') {
            return ['allowed' => false, 'reason' => "Booking is already cancelled"];
        }
        if ($booking['status'] === 'no-show') {
            return ['allowed' => false, 'reason' => "Cannot cancel booking: marked as no-show"];
        }
    }

    return ['allowed' => true, 'reason' => ''];
}

/**
 * Validate if a booking can be converted to tentative status
 *
 * Business rules:
 * - Only pending bookings can be made tentative (not confirmed, checked-in, checked-out, cancelled)
 * - Bookings with any payment (paid or partial) cannot be made tentative
 * - Once confirmed or paid, a booking cannot revert to tentative
 *
 * @param array $booking Booking record (must include status, payment_status)
 * @return array ['allowed' => bool, 'reason' => string]
 */
function validateTentativeTransition(array $booking): array
{
    $requiredFields = ['status', 'payment_status'];
    foreach ($requiredFields as $field) {
        if (!isset($booking[$field])) {
            return ['allowed' => false, 'reason' => "Missing required field: {$field}"];
        }
    }

    // Only pending bookings can be made tentative
    if ($booking['status'] !== 'pending') {
        $statusMap = [
            'tentative' => 'Booking is already tentative',
            'confirmed' => 'Confirmed bookings cannot be made tentative',
            'checked-in' => 'Checked-in bookings cannot be made tentative',
            'checked-out' => 'Checked-out bookings cannot be made tentative',
            'cancelled' => 'Cancelled bookings cannot be made tentative',
            'no-show' => 'No-show bookings cannot be made tentative',
            'expired' => 'Expired bookings cannot be made tentative',
        ];
        return ['allowed' => false, 'reason' => $statusMap[$booking['status']] ?? "Cannot make booking tentative from current status: {$booking['status']}"];
    }

    // Block if any payment exists (paid or partial)
    if (in_array($booking['payment_status'], ['paid', 'partial'], true)) {
        return ['allowed' => false, 'reason' => "Bookings with payments cannot be made tentative (current payment status: {$booking['payment_status']})"];
    }

    return ['allowed' => true, 'reason' => ''];
}

/**
 * Get user-friendly error message for booking actions
 *
 * @param string $action Action being attempted
 * @param string $reason Technical reason from validation
 * @return string User-friendly error message
 */
function getBookingActionErrorMessage(string $action, string $reason): string
{
    $messages = [
        'check_in' => [
            'status' => 'Cannot check in: Booking must be confirmed first.',
            'payment' => 'Cannot check in: record at least a partial payment first, or (for an agreed pay-later arrangement) switch on "Check in before payment" on the booking.',
            'room' => 'Cannot check in: Please assign a room first.',
            'date' => 'Cannot check in: Check-in date has not been reached yet.',
        ],
        'check_out' => [
            'status' => 'Cannot check out: Guest must be checked in first.',
            'date' => 'Cannot check out: Check-out date is too far in the future.',
        ],
        'cancel' => [
            'status' => 'Cannot cancel booking: Invalid status for cancellation.',
            'checked_in' => 'Cannot cancel booking: Guest has already checked in. Use check-out instead.',
            'checked_out' => 'Cannot cancel booking: Guest has already checked out.',
            'cancelled' => 'Booking is already cancelled.',
            'noshow' => 'Cannot cancel booking: Marked as no-show.',
        ],
        'assign_room' => [
            'status' => 'Cannot assign room: Booking must be confirmed first.',
        ],
        'confirm' => [
            'availability' => 'Cannot confirm: No rooms available for the selected dates.',
        ],
        'make_tentative' => [
            'status' => 'Cannot make tentative: Booking must be in pending status.',
            'payment' => 'Cannot make tentative: Bookings with payments cannot be made tentative.',
            'confirmed' => 'Cannot make tentative: Confirmed bookings cannot revert to tentative status.',
        ],
    ];

    // Parse the reason to determine the error type
    if (strpos($reason, 'CONFIRMED') !== false || strpos($reason, 'confirmed') !== false) {
        return $messages[$action]['status'] ?? $reason;
    }
    if (strpos($reason, 'PAID') !== false || strpos($reason, 'paid') !== false) {
        return $messages[$action]['payment'] ?? $reason;
    }
    if (strpos($reason, 'room') !== false) {
        return $messages[$action]['room'] ?? $reason;
    }
    if (strpos($reason, 'available') !== false) {
        return $messages[$action]['availability'] ?? $reason;
    }

    // Default to the original reason if no specific mapping
    return $reason;
}

/**
 * Check whether an optional availability-related table exists.
 */
function bookingAvailabilityTableExists(string $table): bool
{
    static $cache = [];
    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }

    global $pdo;
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $stmt->execute([$table]);
        $cache[$table] = ((int)$stmt->fetchColumn() > 0);
    } catch (Throwable $e) {
        error_log("Availability table check warning [{$table}]: " . $e->getMessage());
        $cache[$table] = false;
    }

    return $cache[$table];
}

/**
 * Rooms a booking holds. Default: the active booking_rooms rows (released_at IS NULL), so a room the
 * booking was moved away from is not listed. When the booking holds nothing any more (checked out,
 * cancelled: every row released) the set released last is returned, so labels, checkout and cancel
 * (which release the rows first, then change room status) still find the rooms the stay used.
 * $includeReleased = true returns every row ever held (history, including rooms moved away from).
 */
function getBookingRooms(int $bookingId, bool $includeReleased = false): array
{
    global $pdo;

    if ($bookingId <= 0) {
        return [];
    }

    try {
        if (bookingAvailabilityTableExists('booking_rooms')) {
            $select = "
                SELECT
                    br.individual_room_id,
                    br.room_combination_id,
                    br.is_primary,
                    ir.room_number,
                    ir.room_name,
                    ir.floor,
                    ir.status,
                    ir.room_type_id,
                    r.name AS room_type_name
                FROM booking_rooms br
                JOIN individual_rooms ir ON ir.id = br.individual_room_id
                LEFT JOIN rooms r ON r.id = ir.room_type_id
                WHERE br.booking_id = ?";
            $order = " ORDER BY br.is_primary DESC, ir.room_number ASC, br.id ASC";
            if ($includeReleased) {
                $stmt = $pdo->prepare($select . $order);
                $stmt->execute([$bookingId]);
            } else {
                $stmt = $pdo->prepare($select . " AND br.released_at IS NULL" . $order);
                $stmt->execute([$bookingId]);
            }
            $rooms = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rooms)) {
                return $rooms;
            }
            if (!$includeReleased) {
                // Nothing active: the last released set (all rows released together by one release).
                $stmt = $pdo->prepare($select . " AND br.released_at = (SELECT MAX(x.released_at) FROM booking_rooms x WHERE x.booking_id = br.booking_id)" . $order);
                $stmt->execute([$bookingId]);
                $rooms = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($rooms)) {
                    return $rooms;
                }
            }
        }

        $fallback = $pdo->prepare("
            SELECT
                b.individual_room_id,
                b.room_combination_id,
                1 AS is_primary,
                ir.room_number,
                ir.room_name,
                ir.floor,
                ir.status,
                ir.room_type_id,
                r.name AS room_type_name
            FROM bookings b
            JOIN individual_rooms ir ON ir.id = b.individual_room_id
            LEFT JOIN rooms r ON r.id = ir.room_type_id
            WHERE b.id = ? AND b.individual_room_id IS NOT NULL
        ");
        $fallback->execute([$bookingId]);
        return $fallback->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('getBookingRooms warning: ' . $e->getMessage());
        return [];
    }
}

/**
 * Plain-words label for an occupancy PRICE TIER (single/double/triple). Triple is the
 * "3 or more guests" tier, so it is spelled out. $maxGuests (the room's capacity) gives a
 * family range such as "Triple / family (3-4 guests)". Display only, the stored value never changes.
 */
if (!function_exists('rh_occupancy_tier_label')) {
    function rh_occupancy_tier_label($tier, ?int $maxGuests = null): string
    {
        $tier = strtolower(trim((string)$tier));
        if ($tier === 'single') return 'Single (1 guest)';
        if ($tier === 'double') return 'Double (2 guests)';
        if ($tier === 'triple') {
            if ($maxGuests !== null && $maxGuests > 3) return 'Triple / family (3–' . $maxGuests . ' guests)';
            if ($maxGuests === 3) return 'Triple (3 guests)';
            return 'Triple (3+ guests)';
        }
        return $tier === '' ? '' : ucfirst(str_replace('_', ' ', $tier));
    }
}

function getBookingRoomIds(int $bookingId, bool $includeReleased = false): array
{
    $ids = [];
    foreach (getBookingRooms($bookingId, $includeReleased) as $room) {
        $roomId = (int)($room['individual_room_id'] ?? 0);
        if ($roomId > 0) {
            $ids[] = $roomId;
        }
    }
    return array_values(array_unique($ids));
}

function getBookingRoomLabel(int $bookingId, string $fallback = ''): string
{
    $labels = [];
    foreach (getBookingRooms($bookingId) as $room) {
        $label = trim((string)($room['room_number'] ?? ''));
        if ($label === '') {
            $label = trim((string)($room['room_name'] ?? ''));
        }
        if ($label !== '') {
            $labels[] = $label;
        }
    }

    $labels = array_values(array_unique($labels));
    if (!empty($labels)) {
        return implode(' + ', $labels);
    }

    return $fallback;
}

function syncBookingRooms(int $bookingId, array $individualRoomIds, ?int $roomCombinationId = null): void
{
    global $pdo;

    if ($bookingId <= 0 || empty($individualRoomIds) || !bookingAvailabilityTableExists('booking_rooms')) {
        return;
    }

    $normalizedIds = [];
    foreach ($individualRoomIds as $roomId) {
        $roomId = (int)$roomId;
        if ($roomId > 0 && !in_array($roomId, $normalizedIds, true)) {
            $normalizedIds[] = $roomId;
        }
    }

    if (empty($normalizedIds)) {
        return;
    }

    $pdo->prepare("UPDATE booking_rooms SET released_at = NOW() WHERE booking_id = ? AND released_at IS NULL")->execute([$bookingId]);
    $insert = $pdo->prepare("
        INSERT INTO booking_rooms (booking_id, individual_room_id, room_combination_id, is_primary, assigned_at, status_snapshot)
        VALUES (?, ?, ?, ?, NOW(), 'assigned')
        ON DUPLICATE KEY UPDATE
            room_combination_id = VALUES(room_combination_id),
            is_primary = VALUES(is_primary),
            assigned_at = NOW(),
            released_at = NULL,
            status_snapshot = VALUES(status_snapshot)
    ");

    foreach ($normalizedIds as $index => $roomId) {
        $insert->execute([$bookingId, $roomId, $roomCombinationId, $index === 0 ? 1 : 0]);
    }
}

/**
 * Is this room held right now by a checked-in booking OTHER than $excludeBookingId (its primary room, or an
 * unreleased booking_rooms row)? Used before a checkout / release / status change touches the room.
 */
function rh_room_held_by_other_inhouse(int $roomId, int $excludeBookingId = 0): bool
{
    global $pdo;
    $st = $pdo->prepare("
        SELECT COUNT(*) FROM bookings b
        WHERE b.id <> ? AND b.status = 'checked-in'
          AND (b.individual_room_id = ? OR EXISTS (
                SELECT 1 FROM booking_rooms br
                WHERE br.booking_id = b.id AND br.individual_room_id = ? AND br.released_at IS NULL))
    ");
    $st->execute([$excludeBookingId, $roomId, $roomId]);
    return (int)$st->fetchColumn() > 0;
}

function updateBookingRoomsStatus(int $bookingId, string $newStatus, string $reason, ?int $performedBy = null): int
{
    global $pdo;

    $updated = 0;
    $roomIds = getBookingRoomIds($bookingId);
    if (empty($roomIds)) {
        return 0;
    }

    // Releasing a room (no-show, cancel-check-in, ...) must only free a room that is
    // actually 'occupied' and is not held by a DIFFERENT checked-in booking. Assignment no
    // longer marks rooms occupied, so a room this booking was merely reserved on may be
    // 'cleaning'/'maintenance'/in-house with another guest — flipping it to 'available'
    // would hide that.
    if ($newStatus === 'available') {
        $keep = [];
        $occStmt = $pdo->prepare("SELECT status FROM individual_rooms WHERE id = ?");
        foreach ($roomIds as $roomId) {
            $occStmt->execute([$roomId]);
            if ((string)$occStmt->fetchColumn() !== 'occupied') {
                continue;
            }
            if (rh_room_held_by_other_inhouse((int)$roomId, $bookingId)) {
                continue;
            }
            $keep[] = $roomId;
        }
        $roomIds = $keep;
        if (empty($roomIds)) {
            return 0;
        }
    }

    // Checkout ('cleaning'): a room whose departure clean housekeeping already finished after the guest left
    // ("Guest has left", admin/housekeeping.php) is not cleaned twice - it goes to inspection / available
    // (or maintenance) and gets no new task. Same rule as processGuestCheckout(). Other rooms: unchanged.
    if ($newStatus === 'cleaning') {
        if (!function_exists('rh_checkout_early_clean_target')) {
            require_once __DIR__ . '/../includes/room-management.php';
        }
        $refStmt = $pdo->prepare("SELECT booking_reference FROM bookings WHERE id = ?");
        $refStmt->execute([$bookingId]);
        $bookingRef = (string)($refStmt->fetchColumn() ?: ('Booking #' . $bookingId));
        // Step 12a (R1): the guest leaving does not make every room dirty. A room another in-house guest still
        // holds, or one that is out of order / in maintenance, keeps its status and gets no task; a room with an
        // active maintenance task that blocks it goes to maintenance and its departure clean waits there (same
        // rule as processGuestCheckout()).
        $targetStmt = $pdo->prepare("SELECT status FROM individual_rooms WHERE id = ?");
        $cleanRooms = [];
        foreach ($roomIds as $roomId) {
            $targetStmt->execute([$roomId]);
            $target = rh_vacated_room_target(
                (string)$targetStmt->fetchColumn(),
                rh_room_held_by_other_inhouse((int)$roomId, $bookingId),
                rh_room_has_active_maintenance($pdo, (int)$roomId)
            );
            if ($target === 'cleaning') {
                $cleanRooms[] = $roomId;
                continue;
            }
            if ($target !== 'maintenance') {
                continue; // left as it is
            }
            $earlyTarget = rh_checkout_early_clean_target($pdo, (int)$roomId, $bookingId);
            if ($earlyTarget !== null) {
                $applied = rh_checkout_apply_early_clean((int)$roomId, $earlyTarget, $bookingRef, $performedBy);
            } else {
                // The 'Maintenance assignment active' prefix lets the maintenance reconcile release the room later.
                $applied = updateRoomStatus((int)$roomId, 'maintenance', "Maintenance assignment active (guest checkout - Booking #{$bookingRef})", $performedBy, ['force' => true, 'notes' => $bookingRef]);
                if (!empty($applied['success'])) {
                    rh_ensure_checkout_cleaning_task((int)$roomId, $bookingId, $performedBy);
                }
            }
            if (!empty($applied['success'])) {
                $updated++;
            }
        }
        $roomIds = $cleanRooms;
        if (empty($roomIds)) {
            if ($updated > 0) {
                require_once __DIR__ . '/cache.php';
                clearRoomCache();
            }
            return $updated;
        }
        $plainRooms = [];
        foreach ($roomIds as $roomId) {
            $earlyTarget = rh_checkout_early_clean_target($pdo, (int)$roomId, $bookingId);
            if ($earlyTarget === null) {
                $plainRooms[] = $roomId;
                continue;
            }
            $applied = rh_checkout_apply_early_clean((int)$roomId, $earlyTarget, $bookingRef, $performedBy);
            if (!empty($applied['success'])) {
                $updated++;
            } else {
                $plainRooms[] = $roomId; // could not apply: fall back to today's behaviour
            }
        }
        if ($updated > 0) {
            require_once __DIR__ . '/cache.php';
            clearRoomCache();
        }
        $roomIds = $plainRooms;
        if (empty($roomIds)) {
            return $updated;
        }
    }

    if ($pdo->inTransaction()) {
        $statusStmt = $pdo->prepare("SELECT status FROM individual_rooms WHERE id = ?");
        $updateStmt = $pdo->prepare("UPDATE individual_rooms SET status = ? WHERE id = ?");
        $logStmt = $pdo->prepare("
            INSERT INTO room_maintenance_log (individual_room_id, status_from, status_to, reason, performed_by)
            VALUES (?, ?, ?, ?, ?)
        ");
        foreach ($roomIds as $roomId) {
            $statusStmt->execute([$roomId]);
            $oldStatus = (string)($statusStmt->fetchColumn() ?: 'available');
            $updateStmt->execute([$newStatus, $roomId]);
            $logStmt->execute([$roomId, $oldStatus, $newStatus, $reason, $performedBy]);
            $updated++;
        }
    } else {
        foreach ($roomIds as $roomId) {
            if (updateIndividualRoomStatus($roomId, $newStatus, $reason, $performedBy)) {
                $updated++;
            }
        }
    }

    // A room moved to 'cleaning' (checkout) must have an open housekeeping task. Without
    // one, the housekeeping reconcile sees "cleaning, nothing open" and flips the room
    // straight back to 'available' although nobody cleaned it - which is exactly the state
    // the check-in clean-room gate is supposed to catch.
    if ($newStatus === 'cleaning') {
        foreach ($roomIds as $roomId) {
            rh_ensure_checkout_cleaning_task((int)$roomId, $bookingId, $performedBy);
        }
    }

    return $updated;
}

/**
 * Make sure a room that has just been vacated has one open (pending / in-progress)
 * housekeeping assignment and housekeeping_status 'pending'. Idempotent.
 */
function rh_ensure_checkout_cleaning_task(int $individualRoomId, int $bookingId, ?int $performedBy = null): void
{
    global $pdo;

    try {
        $open = $pdo->prepare("SELECT COUNT(*) FROM housekeeping_assignments WHERE individual_room_id = ? AND status IN ('pending', 'in_progress')");
        $open->execute([$individualRoomId]);
        $hasOpen = (int)$open->fetchColumn() > 0;
        if (!$hasOpen && $bookingId > 0) {
            // A "Guest has left" early clean for THIS booking on THIS room that staff set to 'blocked' is still this
            // departure's clean (it stays open on the room): no second task. Other blocked tasks: unchanged.
            $blocked = $pdo->prepare("SELECT COUNT(*) FROM housekeeping_assignments WHERE individual_room_id = ? AND linked_booking_id = ? AND assignment_type = 'checkout_cleanup' AND status = 'blocked'");
            $blocked->execute([$individualRoomId, $bookingId]);
            $hasOpen = (int)$blocked->fetchColumn() > 0;
        }
        if (!$hasOpen) {
            $pdo->prepare("
                INSERT INTO housekeeping_assignments
                    (individual_room_id, status, due_date, priority, assignment_type, notes, created_by, auto_created, linked_booking_id, created_at)
                VALUES (?, 'pending', CURDATE(), 'medium', 'checkout_cleanup', 'Room turnover cleaning after checkout', ?, 1, ?, NOW())
            ")->execute([$individualRoomId, $performedBy, $bookingId > 0 ? $bookingId : null]);
        }
        $pdo->prepare("UPDATE individual_rooms SET housekeeping_status = 'pending' WHERE id = ?")->execute([$individualRoomId]);
    } catch (Throwable $e) {
        error_log('rh_ensure_checkout_cleaning_task warning: ' . $e->getMessage());
    }
}

/**
 * An in-house guest moved out of this room (room change). Same rule as checkout (rh_vacated_room_target()):
 * a room another in-house guest holds, or one out of order / in maintenance, keeps its status and gets no task;
 * a room with an active blocking maintenance task goes to maintenance (its clean waits); an occupied room goes
 * to cleaning. Every status change is logged in room_maintenance_log; the departure clean is created once.
 * Works inside the caller's transaction or on its own. Returns the status set, or null when nothing changed.
 */
function rh_release_room_after_move(int $roomId, int $bookingId, string $reason, ?int $performedBy = null): ?string
{
    global $pdo;
    if ($roomId <= 0) {
        return null;
    }
    if (!function_exists('rh_room_has_active_maintenance')) {
        require_once __DIR__ . '/../includes/room-management.php';
    }
    $st = $pdo->prepare("SELECT status FROM individual_rooms WHERE id = ?");
    $st->execute([$roomId]);
    $old = (string)$st->fetchColumn();
    if ($old === '') {
        return null;
    }
    $target = rh_vacated_room_target($old, rh_room_held_by_other_inhouse($roomId, $bookingId), rh_room_has_active_maintenance($pdo, $roomId));
    if ($target === null) {
        return null;
    }
    if ($target === 'maintenance') {
        // The 'Maintenance assignment active' prefix lets the maintenance reconcile release the room later.
        updateRoomStatus($roomId, 'maintenance', 'Maintenance assignment active (' . $reason . ')', $performedBy, ['force' => true]);
    } elseif ($old === 'occupied') {
        $pdo->prepare("UPDATE individual_rooms SET status = 'cleaning' WHERE id = ?")->execute([$roomId]);
        $pdo->prepare("INSERT INTO room_maintenance_log (individual_room_id, status_from, status_to, reason, performed_by) VALUES (?, 'occupied', 'cleaning', ?, ?)")
            ->execute([$roomId, $reason, $performedBy]);
    }
    rh_ensure_checkout_cleaning_task($roomId, $bookingId, $performedBy);
    require_once __DIR__ . '/cache.php';
    clearRoomCache();
    return $target;
}

/**
 * How many units of a room type can be sold at all (no dates): active joined-room
 * combinations for a joined type, else active individual rooms that are not in maintenance
 * or out of order, else the legacy rooms.rooms_available figure for types with no physical
 * rooms set up. The undated "(N rooms available)" labels use this; the per-date figure comes
 * from checkRoomAvailability(). rooms.rooms_available / total_rooms drifted (17 vs 14 real).
 */
function rh_room_type_sellable_count(int $roomTypeId, int $fallback = 0): int
{
    global $pdo;
    static $memo = [];
    if (isset($memo[$roomTypeId])) {
        return $memo[$roomTypeId];
    }
    try {
        if (rh_joined_type_without_pairs($roomTypeId)) {
            return $memo[$roomTypeId] = 0; // joined type with no active pair: nothing to sell
        }
        if (roomTypeHasActiveCombinations($roomTypeId)) {
            // Joined rooms are sold as pairs: count pairs whose two rooms are both active and in
            // service (a member in maintenance / out of order takes the whole pair off sale).
            $st = $pdo->prepare("SELECT COUNT(*) FROM room_combinations rc
                JOIN individual_rooms a ON a.id = rc.room_a_id AND a.is_active = 1 AND a.status NOT IN ('maintenance', 'out_of_order')
                JOIN individual_rooms b ON b.id = rc.room_b_id AND b.is_active = 1 AND b.status NOT IN ('maintenance', 'out_of_order')
                WHERE rc.combined_room_type_id = ? AND rc.is_active = 1");
            $st->execute([$roomTypeId]);
            return $memo[$roomTypeId] = (int)$st->fetchColumn();
        }
        $st = $pdo->prepare("SELECT COUNT(*) AS total,
                SUM(CASE WHEN status NOT IN ('maintenance', 'out_of_order') THEN 1 ELSE 0 END) AS sellable
            FROM individual_rooms WHERE room_type_id = ? AND is_active = 1");
        $st->execute([$roomTypeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'sellable' => 0];
        if ((int)$row['total'] > 0) {
            return $memo[$roomTypeId] = (int)$row['sellable'];
        }
    } catch (Throwable $e) {
        error_log('rh_room_type_sellable_count: ' . $e->getMessage());
    }
    return $memo[$roomTypeId] = max(0, $fallback);
}

/**
 * Sellable units of ONE room type for the per-type report tables (Occupancy by Room Type, the CSV export):
 *  - a joined type with no active pair: 0 (never the stored total_rooms: it has no rooms behind it);
 *  - a joined type with active pairs: its pairs whose two rooms are active and in service (a pair is ONE unit);
 *  - a type with rooms of its own: those rooms minus maintenance / out of order, a joined-only pair once
 *    (rh_sellable_room_units_by_type(), the hotel's occupancy base);
 *  - a legacy type with no rooms set up: the stored rooms.total_rooms figure.
 * A Shared pair's two rooms also count under their own type, so per-type figures can add up to more than
 * the hotel's sellable rooms. No memo: the figures follow room edits within one request.
 */
function rh_room_type_unit_total(int $roomTypeId, int $storedTotal): int
{
    global $pdo;
    try {
        if (rh_joined_type_without_pairs($roomTypeId)) {
            return 0;
        }
        // Shared pairs (rooms of another type) in service: one unit each.
        $shared = 0;
        if (roomTypeHasActiveCombinations($roomTypeId)) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM room_combinations rc
                JOIN individual_rooms a ON a.id = rc.room_a_id AND a.is_active = 1 AND a.status NOT IN ('maintenance', 'out_of_order')
                JOIN individual_rooms b ON b.id = rc.room_b_id AND b.is_active = 1 AND b.status NOT IN ('maintenance', 'out_of_order')
                WHERE rc.combined_room_type_id = ? AND rc.is_active = 1 AND rc.room_a_id <> rc.room_b_id
                  AND NOT (a.room_type_id = rc.combined_room_type_id AND b.room_type_id = rc.combined_room_type_id)");
            $st->execute([$roomTypeId]);
            $shared = (int)$st->fetchColumn();
        }
        // Own rooms + joined-only pairs (rooms of this type sold only as the pair).
        $byType = rh_sellable_room_units_by_type();
        if (array_key_exists($roomTypeId, $byType) || $shared > 0) {
            return (int)($byType[$roomTypeId] ?? 0) + $shared;
        }
        $st = $pdo->prepare('SELECT COUNT(*) FROM individual_rooms WHERE room_type_id = ? AND is_active = 1');
        $st->execute([$roomTypeId]);
        if ((int)$st->fetchColumn() > 0) {
            return 0;
        }
    } catch (Throwable $e) {
        error_log('rh_room_type_unit_total: ' . $e->getMessage());
    }
    return $storedTotal;
}

function roomTypeHasActiveCombinations(int $roomTypeId): bool
{
    global $pdo;

    if ($roomTypeId <= 0 || !bookingAvailabilityTableExists('room_combinations')) {
        return false;
    }

    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM room_combinations WHERE combined_room_type_id = ? AND is_active = 1");
        $stmt->execute([$roomTypeId]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        error_log('roomTypeHasActiveCombinations warning: ' . $e->getMessage());
        return false;
    }
}

/**
 * A joined ("Book As") room type that has nothing to sell: a room_combinations row names it (active or
 * not), none of those pairs is active, and it has no active room of its own. Such a type has ZERO units on
 * every date. Without this it fell through to the legacy rooms.total_rooms count and was sold with no
 * rooms behind it (step 8e). A type never named by a pair keeps the legacy count; a deactivated joined-only
 * pair (its rooms still belong to the joined type) keeps selling those rooms as today.
 */
function rh_joined_type_without_pairs(int $roomTypeId): bool
{
    global $pdo;

    if ($roomTypeId <= 0 || !bookingAvailabilityTableExists('room_combinations')) {
        return false;
    }
    if (roomTypeHasActiveCombinations($roomTypeId)) {
        return false;
    }
    try {
        $st = $pdo->prepare("SELECT
                EXISTS (SELECT 1 FROM room_combinations WHERE combined_room_type_id = ?) AS named,
                EXISTS (SELECT 1 FROM individual_rooms WHERE room_type_id = ? AND is_active = 1) AS has_rooms");
        $st->execute([$roomTypeId, $roomTypeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return !empty($row['named']) && empty($row['has_rooms']);
    } catch (Throwable $e) {
        error_log('rh_joined_type_without_pairs warning: ' . $e->getMessage());
        return false;
    }
}

/**
 * Room types whose stock overlaps the given ones through joined rooms: the component types of a
 * joined ("Book As") type, and the joined types that use a requested type's rooms. The result
 * includes the requested ids themselves, sorted ascending.
 *
 * Call this BEFORE beginTransaction(): it is a plain read, so it must not run inside the booking
 * transaction (it would open the transaction's snapshot before the room locks are taken, and it must
 * never hold row locks on individual_rooms / room_combinations, which the room assignment locks later
 * in a different order). Hand the result to rh_lock_room_types() inside the transaction.
 *
 * @param int[] $typeIds
 * @return int[]
 */
function rh_related_room_type_ids(PDO $pdo, array $typeIds): array
{
    $set = [];
    foreach ($typeIds as $t) {
        if ((int)$t > 0) {
            $set[(int)$t] = (int)$t;
        }
    }
    if (!$set) {
        return [];
    }
    try {
        foreach (array_values($set) as $t) {
            $st = $pdo->prepare("SELECT rc.combined_room_type_id AS comb_t, a.room_type_id AS a_t, b.room_type_id AS b_t
                FROM room_combinations rc
                JOIN individual_rooms a ON a.id = rc.room_a_id
                JOIN individual_rooms b ON b.id = rc.room_b_id
                WHERE rc.is_active = 1 AND (rc.combined_room_type_id = ? OR a.room_type_id = ? OR b.room_type_id = ?)");
            $st->execute([$t, $t, $t]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                foreach (['comb_t', 'a_t', 'b_t'] as $k) {
                    if ((int)$row[$k] > 0) {
                        $set[(int)$row[$k]] = (int)$row[$k];
                    }
                }
            }
        }
    } catch (PDOException $e) {
        // Only "table does not exist" (no joined rooms were ever set up) is harmless; a timeout, deadlock or
        // lost connection must stop the sale, not let it carry on unlocked.
        if ((string)$e->getCode() !== '42S02') {
            throw $e;
        }
    }
    $ids = array_values($set);
    sort($ids, SORT_NUMERIC);
    return $ids;
}

/**
 * Serialise concurrent sales of the same physical rooms: take the room-type row lock (FOR UPDATE) of
 * every given type, always in ascending id order so two sellers can never deadlock on each other.
 * $typeIds is the expanded set from rh_related_room_type_ids() (computed before the transaction began).
 * Must run inside the booking transaction, as the first thing that touches data after the booking's own
 * row lock (no plain read before it). Throws when no transaction is open: a lock would be released at once.
 *
 * @param int[] $typeIds
 * @return int[] ids locked
 */
function rh_lock_room_types(PDO $pdo, array $typeIds): array
{
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('rh_lock_room_types() needs an open transaction.');
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $typeIds), static fn($i) => $i > 0)));
    sort($ids, SORT_NUMERIC);
    $lock = $pdo->prepare("SELECT id FROM rooms WHERE id = ? FOR UPDATE");
    foreach ($ids as $id) {
        $lock->execute([$id]);
        $lock->fetchAll();
    }
    return $ids;
}

/** True when the database gave up on a statement because of a lock wait timeout or a deadlock (1205 / 1213). */
function rh_is_lock_conflict(Throwable $e): bool
{
    if ($e instanceof PDOException) {
        $code = (int)($e->errorInfo[1] ?? 0);
        if ($code === 1205 || $code === 1213) {
            return true;
        }
        if ((string)$e->getCode() === '40001') {
            return true;
        }
    }
    return false;
}

/** What staff / guests see instead of a raw database error when two people book the same rooms at once. */
function rh_lock_conflict_message(): string
{
    return 'Someone else was booking the same rooms at that moment. Nothing was saved - please try again.';
}

/**
 * Stock re-check for joined pairs that are about to be sold, run INSIDE the booking transaction after the
 * room-type locks. A pair is only physically free while nobody holds its rooms; a booking of a member room
 * type that was committed a moment ago has no room yet (it is assigned just after the commit), so the pair
 * check alone cannot see it. Here the member type's own remaining count (which includes such bookings) must
 * still cover the rooms the pairs take from it. Pairs whose rooms already belong to the joined type itself
 * are skipped. Returns '' when fine, otherwise a plain message.
 *
 * @param array $combinations rows from getAvailableRoomCombinations() (combined_room_type_id, room_a_type_id, room_b_type_id)
 */
function rh_joined_members_stock_error(array $combinations, string $checkIn, string $checkOut, ?int $excludeBookingId = null): string
{
    $need = [];
    foreach ($combinations as $c) {
        $own = (int)($c['combined_room_type_id'] ?? 0);
        foreach (['room_a_type_id', 'room_b_type_id'] as $k) {
            $t = (int)($c[$k] ?? 0);
            if ($t > 0 && $t !== $own) {
                $need[$t] = ($need[$t] ?? 0) + 1;
            }
        }
    }
    foreach ($need as $t => $n) {
        $av = checkRoomAvailability((int)$t, $checkIn, $checkOut, $excludeBookingId);
        if (empty($av['available']) || (int)($av['remaining_rooms'] ?? 0) < $n) {
            return 'The rooms this joined room is made of are no longer available for those dates.';
        }
    }
    return '';
}

/**
 * Joined-only pairs: combinations whose two rooms BOTH belong to the "Book As" room type, i.e.
 * the rooms are sold only as the pair and behave as ONE room everywhere staff look at rooms
 * (rooms list, blocked dates, calendar, pickers). A 'shared' pair (rooms keep their own type and
 * are also sold alone) is not returned. Keyed by combination id; no memo (callers run after writes).
 *
 * @return array<int,array> id, combined_name, combined_room_type_id, type_name, room_a_id, room_b_id,
 *                          a_number, b_number, a_name, b_name, a_status, b_status, a_floor, b_floor,
 *                          max_guests_combined, price_override, is_active, label, room_ids
 */
function rh_joined_only_pairs(bool $activeOnly = true): array
{
    global $pdo;
    if (!bookingAvailabilityTableExists('room_combinations')) {
        return [];
    }
    try {
        $rows = $pdo->query("SELECT rc.id, rc.combined_name, rc.combined_room_type_id, rc.room_a_id, rc.room_b_id,
                   rc.max_guests_combined, rc.price_override, rc.is_active, rt.name AS type_name,
                   a.room_number AS a_number, a.room_name AS a_name, a.status AS a_status, a.floor AS a_floor, a.is_active AS a_active,
                   b.room_number AS b_number, b.room_name AS b_name, b.status AS b_status, b.floor AS b_floor, b.is_active AS b_active
            FROM room_combinations rc
            JOIN individual_rooms a ON a.id = rc.room_a_id AND a.room_type_id = rc.combined_room_type_id
            JOIN individual_rooms b ON b.id = rc.room_b_id AND b.room_type_id = rc.combined_room_type_id
            JOIN rooms rt ON rt.id = rc.combined_room_type_id
            " . ($activeOnly ? 'WHERE rc.is_active = 1 AND a.is_active = 1 AND b.is_active = 1' : '') . "
            ORDER BY rt.name ASC, rc.combined_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('rh_joined_only_pairs: ' . $e->getMessage());
        return [];
    }
    $pairs = [];
    foreach ($rows as $r) {
        if ((int)$r['room_a_id'] === (int)$r['room_b_id']) {
            continue;
        }
        $r['id'] = (int)$r['id'];
        $r['room_a_id'] = (int)$r['room_a_id'];
        $r['room_b_id'] = (int)$r['room_b_id'];
        $r['label'] = $r['a_number'] . ' + ' . $r['b_number'];
        $r['room_ids'] = [$r['room_a_id'], $r['room_b_id']];
        $pairs[$r['id']] = $r;
    }
    return $pairs;
}

/**
 * The active joined-room combination of a given "Book As" type that contains this room (either
 * mode), or null. Used wherever a staff member picks the rooms of a joined booking: they pick the
 * PAIR, and this resolves any member room to it.
 *
 * A room in more than one shared pair resolves to $preferComboId (the booking's own pair) when it
 * is one of them, otherwise to the oldest pair.
 *
 * @return array{id:int,room_a_id:int,room_b_id:int,combined_name:string}|null
 */
function rh_combination_for_room(int $individualRoomId, int $combinedTypeId, int $preferComboId = 0): ?array
{
    global $pdo;
    if ($individualRoomId <= 0 || $combinedTypeId <= 0 || !bookingAvailabilityTableExists('room_combinations')) {
        return null;
    }
    try {
        $st = $pdo->prepare("SELECT id, room_a_id, room_b_id, combined_name FROM room_combinations
            WHERE combined_room_type_id = ? AND is_active = 1 AND (room_a_id = ? OR room_b_id = ?) ORDER BY (id = ?) DESC, id LIMIT 1");
        $st->execute([$combinedTypeId, $individualRoomId, $individualRoomId, $preferComboId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return ['id' => (int)$row['id'], 'room_a_id' => (int)$row['room_a_id'], 'room_b_id' => (int)$row['room_b_id'], 'combined_name' => (string)$row['combined_name']];
    } catch (Throwable $e) {
        error_log('rh_combination_for_room: ' . $e->getMessage());
        return null;
    }
}

/** Room id => its active joined-only pair (see rh_joined_only_pairs). A room is in at most one active pair. */
function rh_joined_only_pair_map(): array
{
    $map = [];
    foreach (rh_joined_only_pairs(true) as $pair) {
        foreach ($pair['room_ids'] as $rid) {
            $map[$rid] = $pair;
        }
    }
    return $map;
}

/** One status for a joined pair: whichever member is the most restrictive wins. */
function rh_joined_pair_status(string $statusA, string $statusB): string
{
    foreach (['out_of_order', 'maintenance', 'occupied', 'cleaning'] as $s) {
        if ($statusA === $s || $statusB === $s) {
            return $s;
        }
    }
    return 'available';
}

/**
 * Physical status of every sellable room unit: each active room that is not part of an active
 * joined-only pair, plus each such pair as ONE unit (its status is the most restrictive of its
 * two rooms: see rh_joined_pair_status).
 *
 * @return string[]
 */
function rh_room_unit_statuses(): array
{
    global $pdo;
    try {
        $rooms = $pdo->query('SELECT id, status FROM individual_rooms WHERE is_active = 1')->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) {
        return [];
    }
    $paired = [];
    $units = [];
    foreach (rh_joined_only_pairs(true) as $pair) {
        $a = (string)($rooms[$pair['room_a_id']] ?? '');
        $b = (string)($rooms[$pair['room_b_id']] ?? '');
        if ($a === '' || $b === '') {
            continue;
        }
        $paired[$pair['room_a_id']] = $paired[$pair['room_b_id']] = true;
        $units[] = rh_joined_pair_status($a, $b);
    }
    foreach ($rooms as $rid => $st) {
        if (!isset($paired[(int)$rid])) {
            $units[] = (string)$st;
        }
    }
    return $units;
}

/**
 * How many sellable room units there are (a joined-only pair is ONE unit), optionally only those
 * in / not in the given physical statuses. Inventory and occupancy denominators use this so a
 * joined room counts once, not twice.
 */
function rh_room_units_count(array $statuses = [], bool $excludeStatuses = false): int
{
    $units = rh_room_unit_statuses();
    if (!$statuses) {
        return count($units);
    }
    return count(array_filter($units, static function ($st) use ($statuses, $excludeStatuses) {
        return in_array($st, $statuses, true) !== $excludeStatuses;
    }));
}

/**
 * THE occupancy base (owner 2026-10-21): every room unit the hotel could sell today = all active rooms
 * (a joined-only pair counts once) minus out-of-order minus maintenance. Dashboard, Room dashboard,
 * End of Day (page / PDF / e-mail) and Reports all take their occupancy and RevPAR denominator from here.
 */
function rh_sellable_room_units(): int
{
    return rh_room_units_count(['out_of_order', 'maintenance'], true);
}

/**
 * Sellable room units per room type (room type id => units), same basis as rh_sellable_room_units():
 * active rooms minus out-of-order minus maintenance, a joined-only pair counted once (under its "Book As"
 * type, status = most restrictive of its two rooms). The values add up to rh_sellable_room_units().
 *
 * @return array<int,int>
 */
function rh_sellable_room_units_by_type(): array
{
    global $pdo;
    try {
        $rooms = $pdo->query('SELECT id, room_type_id, status FROM individual_rooms WHERE is_active = 1')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    $byId = [];
    foreach ($rooms as $r) {
        $byId[(int)$r['id']] = $r;
    }
    $paired = [];
    $out = [];
    $bad = ['out_of_order', 'maintenance'];
    foreach (rh_joined_only_pairs(true) as $pair) {
        $a = $byId[$pair['room_a_id']] ?? null;
        $b = $byId[$pair['room_b_id']] ?? null;
        if (!$a || !$b) {
            continue;
        }
        $paired[$pair['room_a_id']] = $paired[$pair['room_b_id']] = true;
        $tid = (int)$pair['combined_room_type_id'];
        $out[$tid] = ($out[$tid] ?? 0)
            + (in_array(rh_joined_pair_status((string)$a['status'], (string)$b['status']), $bad, true) ? 0 : 1);
    }
    foreach ($byId as $rid => $r) {
        if (isset($paired[$rid])) {
            continue;
        }
        $tid = (int)$r['room_type_id'];
        $out[$tid] = ($out[$tid] ?? 0) + (in_array((string)$r['status'], $bad, true) ? 0 : 1);
    }
    return $out;
}

/** Room units that cannot be sold right now (out of order + maintenance), on the same unit basis as above. */
function rh_unsellable_room_units(): int
{
    return rh_room_units_count(['out_of_order', 'maintenance']);
}

/** Occupancy % = rooms (or room-nights) sold over the sellable base, one decimal. Never divides by zero. */
function rh_occupancy_pct(float $sold, float $sellable): float
{
    return $sellable > 0 ? round(($sold / $sellable) * 100, 1) : 0.0;
}

/**
 * THE average room rate (ADR): room revenue INCLUDING VAT (owner 2026-10-21; tourism levy treated as before,
 * i.e. included) divided by room units sold. Every screen passes revenue gross of VAT, never net.
 */
function rh_adr(float $roomRevenueInclVat, float $roomsSold): float
{
    return $roomsSold > 0 ? $roomRevenueInclVat / $roomsSold : 0.0;
}

/**
 * SQL expression: a booking's room revenue INCLUDING VAT (total_with_vat, falling back to total_amount + vat_amount
 * - the same gross basis rh_booked_stay_split() uses). $alias is the bookings alias (constant, never user input).
 */
function rh_booking_gross_sql(string $alias = 'b'): string
{
    return "COALESCE(NULLIF({$alias}.total_with_vat, 0), {$alias}.total_amount + COALESCE({$alias}.vat_amount, 0))";
}

/**
 * THE booking "Total" (owner 2026-10-23): the full amount the guest pays for the stay - room + VAT + tourism
 * levy (bookings.total_with_vat). Falls back to total_amount (net + levy, ex-VAT) + vat_amount for old rows whose
 * total_with_vat is NULL/0 (same basis as rh_booking_gross_sql()). Folio charges are NOT included.
 * @param array $row a bookings row (needs total_with_vat and/or total_amount, vat_amount)
 */
function rh_booking_full_total(array $row): float
{
    $full = (float)($row['total_with_vat'] ?? 0);
    if ($full > BALANCE_TOLERANCE) {
        return round($full, 2);
    }
    return round((float)($row['total_amount'] ?? 0) + (float)($row['vat_amount'] ?? 0), 2);
}

/**
 * The room alone, without VAT or levy, for one bookings row (owner 2026-11-26: "the room rate total on its own"), from
 * the SAME stored figures as rh_doc_stay_lines(): (gross - VAT - levy) less the child charge's and packages' own nets.
 * A child charge is priced all-in like the room (VAT + levy inside), a package all-in with VAT only; both are split with
 * the booking's own stored rates. An old row with a VAT or levy amount but no stored % gets the rate from its own
 * amounts (VAT is on every net, the levy on the room + child nets), never from today's settings (rh_doc_row_rates).
 * Exclusive mode: rh_doc_stay_lines() already splits them the same way, so its room and child lines are returned as
 * they are. Display only, no queries.
 *
 * @return array{room:float,child:float,nights:int}
 */
function rh_booking_room_net(array $r): array
{
    if (!function_exists('rh_doc_stay_lines')) {
        require_once __DIR__ . '/../includes/pricing.php';
    }
    $dl = rh_doc_stay_lines($r, max(0.0, (float)($r['package_total'] ?? 0)));
    $nights = (int)($r['number_of_nights'] ?? 0);
    if ($dl['mode'] === 'exclusive') {
        // Exclusive: the document lines are already nets (child and packages split with the same rates), so the room
        // line is the room alone without VAT or levy.
        return ['room' => max(0.0, $dl['room']), 'child' => $dl['child'], 'nights' => $nights];
    }
    // VAT switched off: a leftover vat_amount on an old row is not inside the total, so nothing to take out.
    $vatIn = $dl['mode'] !== 'off' ? $dl['vat'] : 0.0;
    $levy = $dl['levy'];
    $netAll = round($dl['gross'] - $vatIn - $levy, 2); // room + child + packages, all without VAT or levy
    $rt = rh_doc_row_rates($r, $netAll, $vatIn, $levy, $dl['pkg']);
    $v = $rt['vat'];
    $l = $rt['levy'];
    $pkgNet = $rt['pkg_net'];
    $childNet = $dl['child'] > BALANCE_TOLERANCE ? round($dl['child'] / (1 + $v + $l), 2) : 0.0;
    $room = round($netAll - $childNet - $pkgNet, 2);
    return ['room' => max(0.0, $room), 'child' => $childNet, 'nights' => $nights];
}

/**
 * The "How this total is worked out" figures for one booking row or a list of rows (a group booking), built from the
 * SAME stored numbers that make the total (rh_doc_stay_lines(): total_with_vat, vat_amount, tourism_levy_amount,
 * child_supplement_total, package_total) so the lines always add up to the shown total; any leftover is a "Rounding"
 * line. Pure calculation, no queries. Old rows with missing fields show the parts that exist.
 *
 * $opts: currency (symbol), folio (optional, from getBookingFolioSummary(): booking_base_amount, extras_total,
 *        grand_total, amount_paid, balance_due, credit) adds Folio extras / Paid / Balance due lines.
 * Line kinds: add (part of the total), note (shown, not added: discount, VAT already inside), total, minus.
 *
 * @return array{ok:bool,title:string,note:string,lines:array<int,array{label:string,hint:string,value:string,kind:string}>}
 */
function rh_booking_total_breakdown(array $rows, array $opts = []): array
{
    if (!function_exists('rh_doc_stay_lines')) {
        require_once __DIR__ . '/../includes/pricing.php';
    }
    $list = (isset($rows[0]) && is_array($rows[0])) ? $rows : [$rows];
    $cur = (string)($opts['currency'] ?? (function_exists('getSetting') ? getSetting('currency_symbol') : '') ?: 'K');
    if (preg_match('/[A-Za-z]$/', $cur)) {
        $cur .= ' ';
    }
    $fmt = function (float $v) use ($cur): string {
        return ($v < 0 ? '-' : '') . $cur . number_format(abs($v), 2);
    };
    $out = ['ok' => false, 'title' => 'How this total is worked out', 'note' => 'Breakdown not available for this older booking.', 'lines' => []];

    $room = $child = $pkg = $levy = $vat = $gross = $disc = $surch = $roomNet = 0.0;
    $surchLabels = [];
    $mode = 'off';
    $rebuilt = false;
    $nightsSet = [];
    $levyPct = 0.0;
    $vatPct = 0.0;
    $planLabels = [];
    foreach ($list as $r) {
        if (!is_array($r)) {
            continue;
        }
        $dl = rh_doc_stay_lines($r, max(0.0, (float)($r['package_total'] ?? 0)));
        $mode = $dl['mode'];
        $room += $dl['room'];
        $child += $dl['child'];
        $pkg += $dl['pkg'];
        $levy += $dl['levy'];
        $vat += $dl['vat'];
        $gross += $dl['gross'];
        $roomNet += rh_booking_room_net($r)['room'];
        if ((float)($r['total_with_vat'] ?? 0) <= BALANCE_TOLERANCE) {
            $rebuilt = true;
        }
        $n = (int)($r['number_of_nights'] ?? 0);
        if ($n > 0) {
            $nightsSet[$n] = true;
        }
        $levyPct = max($levyPct, (float)($r['tourism_levy_percent'] ?? 0));
        $vatPct = max($vatPct, (float)($r['vat_rate'] ?? 0));
        $pd = (float)($r['rate_plan_discount'] ?? 0);
        // Exclusive: the room line is net, so the discount / surcharge notes are too: / (1 + v + l) with the row's own
        // rates (rh_doc_row_rates). Other modes: as stored.
        $pdF = null;
        if ($dl['mode'] === 'exclusive' && abs($pd) > BALANCE_TOLERANCE) {
            $pdRt = rh_doc_row_rates($r, (float)$dl['lines_total'], (float)$dl['vat'], (float)$dl['levy'], max(0.0, (float)($r['package_total'] ?? 0)));
            $pdF = 1 / (1 + $pdRt['vat'] + $pdRt['levy']);
        }
        if ($pd > 0 && trim((string)($r['rate_plan_label'] ?? '')) !== '') {
            $disc += $pdF !== null ? round($pd * max(1, $n) * $pdF, 2) : $pd * max(1, $n);
            $planLabels[trim((string)$r['rate_plan_label'])] = true;
        } elseif ($pd < -BALANCE_TOLERANCE && trim((string)($r['rate_plan_label'] ?? '')) !== '') {
            // Negative = a surcharge (e.g. festive season); it is already inside the room rate.
            $surch += $pdF !== null ? round(-$pd * max(1, $n) * $pdF, 2) : -$pd * max(1, $n);
            $surchLabels[trim((string)$r['rate_plan_label'])] = true;
        }
    }
    $gross = round($gross, 2);
    if ($gross <= BALANCE_TOLERANCE) {
        return $out;
    }
    $rooms = count($list);
    $nights = count($nightsSet) === 1 ? (int)array_key_first($nightsSet) : 0;
    $exclusive = ($mode === 'exclusive');
    // Owner 2026-10-24: outside exclusive mode the room rate is all-in, so the levy sits inside the room line
    // (shown as "included", not added), same as VAT.
    $levyInside = (!$exclusive && $levy > BALANCE_TOLERANCE);
    if ($levyInside) {
        $room = round($room + $levy, 2);
    }
    $trim = function (float $p): string {
        return rtrim(rtrim(number_format($p, 2), '0'), '.');
    };

    $lines = [];
    $hint = '';
    if ($nights > 0 && $room > 0) {
        $per = $room / ($nights * $rooms);
        $hint = $nights . ' night' . ($nights === 1 ? '' : 's') . ($rooms > 1 ? ' x ' . $rooms . ' rooms' : '') . ' at ' . $fmt($per) . ($rooms > 1 ? ' average' : '') . ($mode !== 'exclusive' && ($vat > 0 || $levyInside) ? ', ' . ($vat > 0 && $levyInside ? 'VAT and levy' : ($levyInside ? 'levy' : 'VAT')) . ' included' : '');
    }
    $lines[] = ['label' => $rooms > 1 ? 'Room rate x nights (' . $rooms . ' rooms)' : 'Room rate x nights', 'hint' => $hint, 'value' => $fmt($room), 'kind' => 'add'];
    if ($disc > BALANCE_TOLERANCE) {
        $lines[] = ['label' => 'Discount already taken off', 'hint' => implode(', ', array_keys($planLabels)), 'value' => $fmt(-$disc), 'kind' => 'note'];
    }
    if ($surch > BALANCE_TOLERANCE) {
        $lines[] = ['label' => 'Surcharge already in the room rate', 'hint' => implode(', ', array_keys($surchLabels)), 'value' => '+' . $fmt($surch), 'kind' => 'note'];
    }
    if ($child > BALANCE_TOLERANCE) {
        $cl = $rooms > 1 ? rh_child_doc_label($list, trim($cur)) : rh_child_charge_label($list[0], trim($cur));
        $lines[] = ['label' => 'Child charge', 'hint' => $cl, 'value' => $fmt($child), 'kind' => 'add'];
    }
    if ($pkg > BALANCE_TOLERANCE) {
        $lines[] = ['label' => 'Packages / add-ons', 'hint' => '', 'value' => $fmt($pkg), 'kind' => 'add'];
    }
    // Owner 2026-11-26: the room on its own without VAT or levy, right above the levy line. A note: never added.
    $roomNet = round($roomNet, 2);
    if (!$exclusive && (($vat > BALANCE_TOLERANCE && $mode !== 'off') || $levyInside) && $roomNet > BALANCE_TOLERANCE) {
        $netHint = '';
        if ($nights > 0) {
            $netHint = $nights . ' night' . ($nights === 1 ? '' : 's') . ($rooms > 1 ? ' x ' . $rooms . ' rooms' : '') . ' at ' . $fmt($roomNet / ($nights * $rooms)) . ($rooms > 1 ? ' average' : '');
        }
        $lines[] = ['label' => 'Room rate x nights (excl. VAT & levy)', 'hint' => $netHint, 'value' => $fmt($roomNet), 'kind' => 'note'];
    }
    if ($levy > BALANCE_TOLERANCE) {
        $lines[] = ['label' => 'Tourism levy' . ($levyPct > 0 ? ' (' . $trim($levyPct) . '%)' : ''), 'hint' => $levyInside ? 'included in the all-in room rate (first line)' : '', 'value' => $fmt($levy), 'kind' => $levyInside ? 'note' : 'add'];
    }
    if ($vat > BALANCE_TOLERANCE && $mode !== 'off') {
        $lines[] = ['label' => 'VAT' . ($vatPct > 0 ? ' (' . $trim($vatPct) . '%)' : ''), 'hint' => $exclusive ? 'added' : 'included in the all-in room rate (first line)', 'value' => $fmt($vat), 'kind' => $exclusive ? 'add' : 'note'];
    }
    $sum = round($room + $child + $pkg + ($levyInside ? 0.0 : $levy) + ($exclusive ? $vat : 0.0), 2);
    $diff = round($gross - $sum, 2);
    if (abs($diff) > 0.004) {
        $lines[] = ['label' => 'Rounding', 'hint' => '', 'value' => $fmt($diff), 'kind' => 'add'];
    }
    $lines[] = ['label' => 'Total (incl. VAT & levy)', 'hint' => '', 'value' => $fmt($gross), 'kind' => 'total'];

    $folio = $opts['folio'] ?? null;
    if (is_array($folio)) {
        $base = (float)($folio['booking_base_amount'] ?? $gross);
        if (abs($base - $gross) > BALANCE_TOLERANCE) {
            // Cancelled stays bill only what was kept: show the step so the lines still add up.
            array_pop($lines);
            $lines[] = ['label' => 'Original total', 'hint' => '', 'value' => $fmt($gross), 'kind' => 'add'];
            $lines[] = ['label' => 'Cancellation adjustment', 'hint' => 'only the amount kept is billed', 'value' => $fmt(round($base - $gross, 2)), 'kind' => 'add'];
            $lines[] = ['label' => 'Booking total', 'hint' => '', 'value' => $fmt($base), 'kind' => 'total'];
        }
        $extras = (float)($folio['extras_total'] ?? 0);
        $grand = (float)($folio['grand_total'] ?? ($base + $extras));
        if ($extras > BALANCE_TOLERANCE) {
            $lines[] = ['label' => 'Folio extras', 'hint' => 'meals, services and other charges, incl. VAT', 'value' => $fmt($extras), 'kind' => 'add'];
            $lines[] = ['label' => 'Folio total', 'hint' => '', 'value' => $fmt($grand), 'kind' => 'total'];
        }
        $paid = (float)($folio['amount_paid'] ?? 0);
        $lines[] = ['label' => 'Paid', 'hint' => '', 'value' => $fmt(-$paid), 'kind' => 'minus'];
        $credit = (float)($folio['credit'] ?? 0);
        if ($credit > BALANCE_TOLERANCE) {
            $lines[] = ['label' => 'Credit owed to guest', 'hint' => '', 'value' => $fmt($credit), 'kind' => 'total'];
        } else {
            $lines[] = ['label' => 'Balance due', 'hint' => '', 'value' => $fmt(max(0.0, (float)($folio['balance_due'] ?? 0))), 'kind' => 'total'];
        }
    }

    $out['ok'] = true;
    $out['note'] = $rebuilt ? 'Older booking: figures are rebuilt from the amounts stored at the time.' : '';
    $out['lines'] = $lines;
    return $out;
}

/**
 * The small "i" button that opens the booking-total popup (admin/js/rh-total-info.js, css/rh-total-info.css).
 * Returns '' when there is nothing to show. The data rides in an escaped data attribute (no inline script/handlers).
 * @param array $rows a bookings row, or a list of rows for a group
 */
function rh_booking_total_info_btn(array $rows, array $opts = []): string
{
    try {
        $bd = rh_booking_total_breakdown($rows, $opts);
    } catch (Throwable $e) {
        return '';
    }
    $json = json_encode($bd, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        return '';
    }
    return '<button type="button" class="rh-info-btn" aria-label="How this total is worked out" aria-haspopup="dialog" aria-expanded="false" data-rh-breakdown="' . htmlspecialchars($json, ENT_QUOTES, 'UTF-8') . '"><span aria-hidden="true">i</span></button>';
}

/**
 * Room bookings CANCELLED between $from and $to (inclusive dates), counted on the day the cancellation
 * happened, taken from the booking history (booking_timeline_logs: the "status -> cancelled" entry or the
 * "Cancellation settled" entry every cancel path writes), NOT bookings.updated_at (owner 2026-10-21). One
 * booking counts once per day however many entries it has; a booking that is deleted or no longer
 * cancelled (restored) is not counted. Returns 0 when the history cannot be read.
 */
function rh_cancellations_between(PDO $pdo, string $from, string $to): int
{
    try {
        $st = $pdo->prepare("SELECT COUNT(DISTINCT t.booking_id)
            FROM booking_timeline_logs t
            INNER JOIN bookings b ON b.id = t.booking_id AND b.deleted_at IS NULL AND b.status = 'cancelled'
            WHERE t.new_value = 'cancelled' AND t.action_type IN ('status_change', 'financial', 'cancellation')
              AND t.created_at >= ? AND t.created_at < DATE_ADD(?, INTERVAL 1 DAY)");
        $st->execute([$from . ' 00:00:00', $to]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        error_log('rh_cancellations_between: ' . $e->getMessage());
        return 0;
    }
}

/** Cancellations that happened on one date (see rh_cancellations_between). */
function rh_cancellations_on_date(PDO $pdo, string $date): int
{
    return rh_cancellations_between($pdo, $date, $date);
}

/** Reviews received on a date that are PUBLISHED (status 'approved', shown as "Published" in admin/reviews.php and on the public site): count + average rating. */
function rh_published_reviews_on_date(PDO $pdo, string $date): array
{
    try {
        $st = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(AVG(rating), 0) AS avg_rating FROM reviews WHERE DATE(created_at) = ? AND status = 'approved'");
        $st->execute([$date]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['count' => (int)($r['cnt'] ?? 0), 'avg' => (float)($r['avg_rating'] ?? 0)];
    } catch (Throwable $e) {
        error_log('rh_published_reviews_on_date: ' . $e->getMessage());
        return ['count' => 0, 'avg' => 0.0];
    }
}
/**
 * SQL expression: how many rooms ONE booking-night occupies, on the same basis as the inventory
 * denominator (rh_room_units_count): a normal booking = 1; a joined-room booking of a joined-ONLY
 * pair = 1 (the pair is one room); a joined-room booking of a shared-mode pair = 2 (both rooms).
 * Occupancy numerators, ADR denominators and the EOD all use this one fragment so they agree.
 * $alias is the bookings table alias (constant, never user input).
 */
function rh_booking_rooms_factor_sql(string $alias = 'b'): string
{
    return "(CASE WHEN {$alias}.room_combination_id IS NULL THEN 1 WHEN EXISTS (SELECT 1 FROM room_combinations rcx JOIN individual_rooms ra ON ra.id = rcx.room_a_id AND ra.room_type_id = rcx.combined_room_type_id JOIN individual_rooms rb ON rb.id = rcx.room_b_id AND rb.room_type_id = rcx.combined_room_type_id WHERE rcx.id = {$alias}.room_combination_id AND rcx.is_active = 1) THEN 1 ELSE 2 END)";
}

function getAvailableRoomCombinations(int $roomTypeId, string $checkIn, string $checkOut, ?int $excludeBookingId = null, bool $requireClean = false): array
{
    global $pdo;

    if ($roomTypeId <= 0 || !bookingAvailabilityTableExists('room_combinations')) {
        return [];
    }

    try {
        $stmt = $pdo->prepare("
            SELECT
                rc.*,
                a.room_number AS room_a_number,
                a.room_name AS room_a_name,
                a.status AS room_a_status,
                a.room_type_id AS room_a_type_id,
                b.room_number AS room_b_number,
                b.room_name AS room_b_name,
                b.status AS room_b_status,
                b.room_type_id AS room_b_type_id,
                rt.name AS combined_room_type_name,
                rt.price_per_night AS combined_type_price,
                rt.max_guests AS combined_type_max_guests
            FROM room_combinations rc
            JOIN individual_rooms a ON a.id = rc.room_a_id AND a.is_active = 1
            JOIN individual_rooms b ON b.id = rc.room_b_id AND b.is_active = 1
            JOIN rooms rt ON rt.id = rc.combined_room_type_id AND rt.is_active = 1
            WHERE rc.combined_room_type_id = ? AND rc.is_active = 1
            ORDER BY rc.combined_name ASC, a.room_number ASC, b.room_number ASC
        ");
        $stmt->execute([$roomTypeId]);
        $combinations = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $available = [];

        foreach ($combinations as $combination) {
            $roomA = (int)$combination['room_a_id'];
            $roomB = (int)$combination['room_b_id'];
            if ($roomA <= 0 || $roomB <= 0 || $roomA === $roomB) {
                continue;
            }

            $aAvailability = checkIndividualRoomAvailability($roomA, $checkIn, $checkOut, $excludeBookingId, $requireClean);
            if (empty($aAvailability['available'])) {
                continue;
            }

            $bAvailability = checkIndividualRoomAvailability($roomB, $checkIn, $checkOut, $excludeBookingId, $requireClean);
            if (empty($bAvailability['available'])) {
                continue;
            }

            // A member room whose own room type is blocked for these nights (e.g. all Superior
            // Suites closed) cannot be sold as part of a pair either.
            if (rh_combination_member_type_blocked($combination, $roomTypeId, $checkIn, $checkOut)) {
                continue;
            }

            $combination['room_ids'] = [$roomA, $roomB];
            $combination['room_numbers'] = array_values(array_filter([
                (string)($combination['room_a_number'] ?? ''),
                (string)($combination['room_b_number'] ?? ''),
            ]));
            $available[] = $combination;
        }

        // A stay starting today (or earlier): pairs whose two rooms are ready (nobody still in them, cleaning done)
        // come first, as getAvailableIndividualRooms() and the staff picker order single rooms. Without this the
        // first pair by name was given even when it was being turned over and another pair was clean, and the
        // check-in clean-room gate then stopped the guest. Later stays keep the plain name order. Rooms the booking
        // itself already holds count as ready. Stable: equal pairs keep the name order.
        if (count($available) > 1 && substr($checkIn, 0, 10) <= date('Y-m-d')) {
            $own = $excludeBookingId ? array_map('intval', getBookingRoomIds($excludeBookingId)) : [];
            $isReady = static function (int $rid, string $status) use ($own): bool {
                return in_array($rid, $own, true) || ($status !== 'occupied' && !rh_room_is_dirty_now($rid));
            };
            $keyed = [];
            foreach ($available as $i => $c) {
                $ready = $isReady((int)$c['room_a_id'], (string)($c['room_a_status'] ?? ''))
                    && $isReady((int)$c['room_b_id'], (string)($c['room_b_status'] ?? ''));
                $c['ready'] = $ready ? 1 : 0;
                $keyed[] = [$ready ? 0 : 1, $i, $c];
            }
            usort($keyed, static function (array $x, array $y): int {
                return [$x[0], $x[1]] <=> [$y[0], $y[1]];
            });
            $available = array_column($keyed, 2);
        }

        return $available;
    } catch (Throwable $e) {
        error_log('getAvailableRoomCombinations warning: ' . $e->getMessage());
        return [];
    }
}

/**
 * True when a member room of a joined pair belongs to another room type that is blocked
 * (room-type or all-rooms block) on any night of the stay. Expects room_a_type_id / room_b_type_id.
 */
function rh_combination_member_type_blocked(array $combination, int $combinedTypeId, string $checkIn, string $checkOut): bool
{
    foreach (array_unique([(int)($combination['room_a_type_id'] ?? 0), (int)($combination['room_b_type_id'] ?? 0)]) as $memberType) {
        if ($memberType > 0 && $memberType !== $combinedTypeId && !empty(getRoomTypeBlockedDatesOnly($memberType, $checkIn, $checkOut))) {
            return true;
        }
    }
    return false;
}

/**
 * Effective check-out for availability tests. A 'checked-in' booking whose check_out_date has
 * passed (overdue guest still in the room) keeps the room occupied through tomorrow; every
 * other case uses check_out_date unchanged. CURDATE() is the hotel date (session time_zone set
 * above). Pass '' for $alias when the query has no table alias.
 */
function rh_effective_checkout_sql(string $alias = 'b'): string
{
    $p = $alias === '' ? '' : $alias . '.';
    return "(CASE WHEN {$p}status = 'checked-in' AND {$p}check_out_date < CURDATE() THEN DATE_ADD(CURDATE(), INTERVAL 1 DAY) ELSE {$p}check_out_date END)";
}

/**
 * Joined-room bookings that have no rooms assigned yet (website bookings arrive this way)
 * still need a combination. They hold the first free combinations for their dates, so the
 * joined type cannot be oversold and those member rooms are not sold on their own meanwhile.
 *
 * @return array{count:int, held_combinations:array<int,array>} count = peak concurrent unassigned bookings
 */
function rh_combination_unassigned_holds(int $combinedTypeId, string $checkIn, string $checkOut, ?int $excludeBookingId = null): array
{
    global $pdo;
    $statuses = getBookingStatusesThatBlockAvailability(false);
    $ph = implode(',', array_fill(0, count($statuses), '?'));
    $effCo = rh_effective_checkout_sql('b');
    $sql = "SELECT b.id, b.check_in_date, {$effCo} AS check_out_date FROM bookings b
        WHERE b.room_id = ? AND b.individual_room_id IS NULL
          AND b.status IN ({$ph})
          AND NOT (b.status = 'tentative' AND b.tentative_expires_at IS NOT NULL AND b.tentative_expires_at < NOW())
          AND NOT ({$effCo} <= ? OR b.check_in_date >= ?)
          AND NOT EXISTS (SELECT 1 FROM booking_rooms br WHERE br.booking_id = b.id AND br.released_at IS NULL)";
    $params = array_merge([$combinedTypeId], $statuses, [$checkIn, $checkOut]);
    if ($excludeBookingId) {
        $sql .= ' AND b.id <> ?';
        $params[] = $excludeBookingId;
    }
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $count = peakConcurrentOccupancy($st->fetchAll(PDO::FETCH_ASSOC), $checkIn, $checkOut);
    } catch (Throwable $e) {
        error_log('rh_combination_unassigned_holds: ' . $e->getMessage());
        return ['count' => 0, 'held_combinations' => []];
    }
    $held = $count > 0 ? array_slice(getAvailableRoomCombinations($combinedTypeId, $checkIn, $checkOut, $excludeBookingId), 0, $count) : [];
    return ['count' => $count, 'held_combinations' => $held];
}

/**
 * Rooms of type $roomTypeId held back for unassigned joined-room bookings of OTHER types
 * (e.g. two Superior Suites combined into a Family Room).
 *
 * @return int[] individual room ids
 */
function rh_rooms_held_for_combinations(int $roomTypeId, string $checkIn, string $checkOut, ?int $excludeBookingId = null): array
{
    global $pdo;
    try {
        $st = $pdo->prepare("SELECT DISTINCT rc.combined_room_type_id FROM room_combinations rc
            JOIN individual_rooms a ON a.id = rc.room_a_id
            JOIN individual_rooms b ON b.id = rc.room_b_id
            WHERE rc.is_active = 1 AND rc.combined_room_type_id <> ? AND (a.room_type_id = ? OR b.room_type_id = ?)");
        $st->execute([$roomTypeId, $roomTypeId, $roomTypeId]);
        $familyTypes = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (!$familyTypes) {
            return [];
        }
        $typeOf = $pdo->prepare('SELECT room_type_id FROM individual_rooms WHERE id = ?');
        $held = [];
        foreach ($familyTypes as $familyType) {
            foreach (rh_combination_unassigned_holds($familyType, $checkIn, $checkOut, $excludeBookingId)['held_combinations'] as $combo) {
                foreach (['room_a_id', 'room_b_id'] as $k) {
                    $rid = (int)($combo[$k] ?? 0);
                    if ($rid > 0) {
                        $typeOf->execute([$rid]);
                        if ((int)$typeOf->fetchColumn() === $roomTypeId) {
                            $held[$rid] = $rid;
                        }
                    }
                }
            }
        }
        return array_values($held);
    } catch (Throwable $e) {
        error_log('rh_rooms_held_for_combinations: ' . $e->getMessage());
        return [];
    }
}

/**
 * Is this room needed by a joined-room booking that has no rooms yet? Joined-room bookings
 * made on the website arrive unassigned and are owed a free pair. Taking one member room of a
 * pair for another booking is only allowed while enough OTHER free pairs remain for every such
 * booking; otherwise the room is spoken for.
 *
 * @return string|null  reference(s) of the joined-room booking(s) that need the room, or null
 */
function rh_room_needed_for_joined(int $individualRoomId, string $checkIn, string $checkOut, ?int $excludeBookingId = null): ?string
{
    global $pdo;
    if ($individualRoomId <= 0 || !bookingAvailabilityTableExists('room_combinations')) {
        return null;
    }
    try {
        $own = null;
        if ($excludeBookingId) {
            $ownSt = $pdo->prepare('SELECT room_id FROM bookings WHERE id = ?');
            $ownSt->execute([$excludeBookingId]);
            $own = (int)$ownSt->fetchColumn();
        }
        $st = $pdo->prepare("SELECT DISTINCT combined_room_type_id FROM room_combinations
            WHERE is_active = 1 AND (room_a_id = ? OR room_b_id = ?)");
        $st->execute([$individualRoomId, $individualRoomId]);
        foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $familyType) {
            if ($own !== null && $familyType === $own) {
                continue; // the booking being assigned is itself of this joined type
            }
            $holds = rh_combination_unassigned_holds($familyType, $checkIn, $checkOut, $excludeBookingId);
            if ((int)$holds['count'] <= 0) {
                continue;
            }
            $otherFree = 0;
            foreach (getAvailableRoomCombinations($familyType, $checkIn, $checkOut, $excludeBookingId) as $combo) {
                if ((int)$combo['room_a_id'] !== $individualRoomId && (int)$combo['room_b_id'] !== $individualRoomId) {
                    $otherFree++;
                }
            }
            if ($otherFree < (int)$holds['count']) {
                $statuses = getBookingStatusesThatBlockAvailability(false);
                $ph = implode(',', array_fill(0, count($statuses), '?'));
                $refSt = $pdo->prepare("SELECT b.booking_reference FROM bookings b
                    WHERE b.room_id = ? AND b.individual_room_id IS NULL AND b.status IN ($ph)
                      AND b.check_in_date < ? AND b.check_out_date > ?" . ($excludeBookingId ? ' AND b.id <> ?' : '') . "
                    ORDER BY b.check_in_date LIMIT 3");
                $params = array_merge([$familyType], $statuses, [$checkOut, $checkIn]);
                if ($excludeBookingId) {
                    $params[] = $excludeBookingId;
                }
                $refSt->execute($params);
                $refs = $refSt->fetchAll(PDO::FETCH_COLUMN);
                return $refs ? implode(', ', $refs) : 'a joined-room booking';
            }
        }
    } catch (Throwable $e) {
        error_log('rh_room_needed_for_joined: ' . $e->getMessage());
    }
    return null;
}

function getRoomCombinationAvailabilitySummary(int $roomTypeId, string $checkIn, string $checkOut, ?int $excludeBookingId = null): ?array
{
    if (!roomTypeHasActiveCombinations($roomTypeId)) {
        if (rh_joined_type_without_pairs($roomTypeId)) {
            // A joined type with no active pair has nothing to sell (never the legacy total_rooms count).
            $holds = rh_combination_unassigned_holds($roomTypeId, $checkIn, $checkOut, $excludeBookingId);
            return [
                'inventory_count' => 0,
                'remaining_rooms' => 0,
                'unassigned_booking_count' => (int)$holds['count'],
                'available_combinations' => [],
                'max_guests' => 0,
            ];
        }
        return null;
    }

    $available = getAvailableRoomCombinations($roomTypeId, $checkIn, $checkOut, $excludeBookingId);
    $maxGuests = 0;
    foreach ($available as $combination) {
        $maxGuests = max($maxGuests, (int)($combination['max_guests_combined'] ?? $combination['combined_type_max_guests'] ?? 0));
    }

    $holds = rh_combination_unassigned_holds($roomTypeId, $checkIn, $checkOut, $excludeBookingId);

    return [
        'inventory_count' => count($available),
        'remaining_rooms' => max(0, count($available) - $holds['count']),
        'unassigned_booking_count' => $holds['count'],
        'available_combinations' => $available,
        'max_guests' => $maxGuests,
    ];
}

function assignRoomCombinationToBooking(int $bookingId, int $combinationId, ?int $performedBy = null): array
{
    global $pdo;

    $result = [
        'success' => false,
        'message' => '',
        'assigned_room_id' => null,
        'assigned_room_number' => null,
        'room_ids' => [],
        'room_numbers' => [],
    ];

    $ownTransaction = !$pdo->inTransaction();

    try {
        // Standalone assign (desk "Assign pair", auto-assign): lock the joined type AND the member room types,
        // like every sale does, so a pair can never take rooms another booking was just sold. The type set is
        // read BEFORE the transaction (rh_related_room_type_ids rule). A caller that owns the transaction (the
        // create paths) has already taken these locks and run the stock check.
        $assignLockTypeIds = [];
        if ($ownTransaction) {
            $preSt = $pdo->prepare("SELECT room_id FROM bookings WHERE id = ?");
            $preSt->execute([$bookingId]);
            $assignLockTypeIds = rh_related_room_type_ids($pdo, [(int)$preSt->fetchColumn()]);
            $pdo->beginTransaction();
        }

        $bookingStmt = $pdo->prepare("SELECT id, booking_reference, room_id, check_in_date, check_out_date, status FROM bookings WHERE id = ? FOR UPDATE");
        $bookingStmt->execute([$bookingId]);
        $booking = $bookingStmt->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            throw new RuntimeException('Booking not found');
        }
        if ($ownTransaction && $assignLockTypeIds) {
            rh_lock_room_types($pdo, $assignLockTypeIds);
        }
        if (!in_array((string)$booking['status'], getBookingStatusesThatBlockAvailability(true), true)) {
            throw new RuntimeException('Rooms can only be assigned to active bookings (current: ' . $booking['status'] . ')');
        }

        $comboStmt = $pdo->prepare("
            SELECT rc.*, a.room_number AS room_a_number, b.room_number AS room_b_number,
                   a.room_type_id AS room_a_type_id, b.room_type_id AS room_b_type_id
            FROM room_combinations rc
            JOIN individual_rooms a ON a.id = rc.room_a_id
            JOIN individual_rooms b ON b.id = rc.room_b_id
            WHERE rc.id = ? AND rc.is_active = 1
            LIMIT 1
        ");
        $comboStmt->execute([$combinationId]);
        $combination = $comboStmt->fetch(PDO::FETCH_ASSOC);
        if (!$combination || (int)$combination['combined_room_type_id'] !== (int)$booking['room_id']) {
            throw new RuntimeException('Room combination does not match this booking room type');
        }

        $roomIds = [(int)$combination['room_a_id'], (int)$combination['room_b_id']];
        sort($roomIds);
        $lockSql = 'SELECT id FROM individual_rooms WHERE id IN (' . implode(',', array_fill(0, count($roomIds), '?')) . ') FOR UPDATE';
        $lockStmt = $pdo->prepare($lockSql);
        $lockStmt->execute($roomIds);

        $comboMoveIn = (string)$booking['status'] === 'checked-in';
        // An in-house guest only needs the rooms for the nights still to come.
        $comboFrom = substr((string)$booking['check_in_date'], 0, 10);
        if ($comboMoveIn && $comboFrom < date('Y-m-d')) {
            $comboFrom = date('Y-m-d');
        }
        if ($comboMoveIn && $comboFrom >= substr((string)$booking['check_out_date'], 0, 10)) {
            throw new RuntimeException('No nights are left to move: the guest departs today');
        }
        // Rooms the booking holds right now (live rows only), so an in-house move can send the old ones to housekeeping.
        $heldBefore = [];
        if ($comboMoveIn) {
            $heldQ = $pdo->prepare("SELECT individual_room_id FROM bookings WHERE id = ? AND individual_room_id IS NOT NULL");
            $heldQ->execute([$bookingId]);
            foreach ($heldQ->fetchAll(PDO::FETCH_COLUMN) as $hid) {
                $heldBefore[(int)$hid] = true;
            }
            if (bookingAvailabilityTableExists('booking_rooms')) {
                $heldQ = $pdo->prepare("SELECT individual_room_id FROM booking_rooms WHERE booking_id = ? AND released_at IS NULL");
                $heldQ->execute([$bookingId]);
                foreach ($heldQ->fetchAll(PDO::FETCH_COLUMN) as $hid) {
                    $heldBefore[(int)$hid] = true;
                }
            }
        }
        foreach ($roomIds as $roomId) {
            $availability = checkIndividualRoomAvailability($roomId, $comboFrom, (string)$booking['check_out_date'], $bookingId, $comboMoveIn && !isset($heldBefore[$roomId]));
            if (empty($availability['available'])) {
                require_once __DIR__ . '/../includes/stay-change-lock.php';
                throw new RuntimeException(rh_stay_clash_text($pdo, 'Room ' . (string)($availability['individual_room']['room_number'] ?? $roomId),
                    $availability, $comboFrom, (string)$booking['check_out_date']));
            }
            $lockedConflict = rh_individual_room_locked_conflict($roomId, $comboFrom, (string)$booking['check_out_date'], $bookingId);
            if ($lockedConflict !== null) {
                throw new RuntimeException('One of the joined rooms was just taken by booking ' . $lockedConflict);
            }
        }
        // The member room types must still have the rooms to give (a member-type booking sold a moment ago may
        // hold no room yet). Only nights from today on: the availability check refuses a past check-in date.
        if ($ownTransaction) {
            $stockFrom = max($comboFrom, date('Y-m-d'));
            $stockTo = substr((string)$booking['check_out_date'], 0, 10);
            if ($stockFrom < $stockTo) {
                $stockErr = rh_joined_members_stock_error([$combination], $stockFrom, $stockTo, $bookingId);
                if ($stockErr !== '') {
                    throw new RuntimeException($stockErr);
                }
            }
        }

        $primaryRoomId = (int)$combination['room_a_id'];
        $pdo->prepare("UPDATE bookings SET individual_room_id = ?, room_combination_id = ? WHERE id = ?")
            ->execute([$primaryRoomId, $combinationId, $bookingId]);
        syncBookingRooms($bookingId, [(int)$combination['room_a_id'], (int)$combination['room_b_id']], $combinationId);

        // A room becomes 'occupied' only when the guest actually checks in. Marking it at
        // assignment time made the check-in clean-room gate (status must be 'available')
        // reject every same-day arrival, and clobbered the state of a room whose previous
        // guest was still in-house.
        if ((string)$booking['status'] === 'checked-in') {
            $statusStmt = $pdo->prepare("SELECT status FROM individual_rooms WHERE id = ?");
            $updateStmt = $pdo->prepare("UPDATE individual_rooms SET status = 'occupied' WHERE id = ?");
            $logStmt = $pdo->prepare("
                INSERT INTO room_maintenance_log (individual_room_id, status_from, status_to, reason, performed_by)
                VALUES (?, ?, 'occupied', ?, ?)
            ");
            foreach ($roomIds as $roomId) {
                $statusStmt->execute([$roomId]);
                $oldStatus = (string)($statusStmt->fetchColumn() ?: 'available');
                $updateStmt->execute([$roomId]);
                $logStmt->execute([$roomId, $oldStatus, 'Joined-room booking assigned: ' . ($booking['booking_reference'] ?? $bookingId), $performedBy]);
            }
            // An in-house guest moved to another pair leaves the old rooms dirty, not free.
            foreach (array_keys($heldBefore) as $oldRoomId) {
                if (!in_array($oldRoomId, $roomIds, true)) {
                    // A room that is out of service (maintenance / out of order) keeps its status and gets no cleaning task.
                    $oldSt = $pdo->prepare("SELECT status FROM individual_rooms WHERE id = ?");
                    $oldSt->execute([$oldRoomId]);
                    if (in_array((string)$oldSt->fetchColumn(), rh_room_out_of_service_statuses(), true)) {
                        continue;
                    }
                    $pdo->prepare("UPDATE individual_rooms SET status = 'cleaning' WHERE id = ? AND status = 'occupied'")->execute([$oldRoomId]);
                    rh_ensure_checkout_cleaning_task($oldRoomId, $bookingId, $performedBy);
                }
            }
        }

        if ($ownTransaction) {
            $pdo->commit();
        }

        $roomNumbers = array_values(array_filter([(string)$combination['room_a_number'], (string)$combination['room_b_number']]));
        $result['success'] = true;
        $result['message'] = 'Joined rooms ' . implode(' + ', $roomNumbers) . ' assigned';
        $result['assigned_room_id'] = $primaryRoomId;
        $result['assigned_room_number'] = implode(' + ', $roomNumbers);
        $result['room_ids'] = $roomIds;
        $result['room_numbers'] = $roomNumbers;
        return $result;
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('assignRoomCombinationToBooking warning: ' . $e->getMessage());
        if (rh_is_lock_conflict($e)) {
            if (!$ownTransaction) {
                throw $e; // the caller's transaction is already rolled back by the server: let it show the plain retry message
            }
            $result['message'] = rh_lock_conflict_message();
            return $result;
        }
        // Never show raw database text to a user.
        $result['message'] = $e instanceof PDOException ? 'The joined rooms could not be reserved. Please try again.' : $e->getMessage();
        return $result;
    }
}

/**
 * Get global or room-type blocked dates only. Individual room blocks must not
 * make the whole room type unavailable unless every physical room is blocked.
 */
function getRoomTypeBlockedDatesOnly(int $room_id, string $check_in_date, string $check_out_date): array
{
    global $pdo;

    $stmt = $pdo->prepare("
        SELECT
            bd.id,
            bd.room_id,
            r.name AS room_name,
            bd.block_date,
            COALESCE(bd.block_type, 'manual') AS block_type,
            bd.reason,
            'type' AS block_scope
        FROM blocked_dates bd
        LEFT JOIN rooms r ON bd.room_id = r.id
        WHERE (bd.room_id = ? OR bd.room_id IS NULL)
        AND bd.block_date >= ?
        AND bd.block_date < ?
        ORDER BY bd.block_date ASC, bd.room_id ASC
    ");
    $stmt->execute([$room_id, $check_in_date, $check_out_date]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Calculate available physical rooms for a room type when individual inventory
 * exists. Unassigned room-type bookings consume one available physical room.
 */
function getRoomTypeIndividualAvailabilitySummary(int $room_id, string $check_in_date, string $check_out_date, ?int $exclude_booking_id = null): ?array
{
    global $pdo;

    $roomsStmt = $pdo->prepare("
        SELECT
            ir.id,
            ir.room_number,
            ir.single_occupancy_enabled_override,
            ir.double_occupancy_enabled_override,
            ir.triple_occupancy_enabled_override,
            ir.children_allowed_override,
            ir.max_guests_override,
            r.max_guests,
            r.single_occupancy_enabled,
            r.double_occupancy_enabled,
            r.triple_occupancy_enabled,
            r.children_allowed,
            r.price_double_occupancy,
            r.price_triple_occupancy
        FROM individual_rooms ir
        JOIN rooms r ON r.id = ir.room_type_id
        WHERE ir.room_type_id = ? AND ir.is_active = 1
        ORDER BY ir.display_order ASC, ir.room_number ASC
    ");
    $roomsStmt->execute([$room_id]);
    $individualRooms = $roomsStmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($individualRooms)) {
        return null;
    }

    $availableRooms = [];
    $unavailableRooms = [];
    $childEligibleAvailableCount = 0;
    $nonChildEligibleAvailableCount = 0;
    foreach ($individualRooms as $individualRoom) {
        $availability = checkIndividualRoomAvailability((int)$individualRoom['id'], $check_in_date, $check_out_date, $exclude_booking_id);
        if (!empty($availability['available'])) {
            $policy = resolveOccupancyPolicy($individualRoom, $individualRoom);
            $individualRoom['children_allowed'] = (int)$policy['children_allowed'];
            if (!empty($policy['children_allowed'])) {
                $childEligibleAvailableCount++;
            } else {
                $nonChildEligibleAvailableCount++;
            }
            $availableRooms[] = $individualRoom;
        } else {
            $unavailableRooms[] = [
                'id' => (int)$individualRoom['id'],
                'room_number' => $individualRoom['room_number'],
                'reason' => $availability['error'] ?? 'Unavailable'
            ];
        }
    }

    $blockingStatuses = getBookingStatusesThatBlockAvailability(false);
    $placeholders = implode(',', array_fill(0, count($blockingStatuses), '?'));
    $effCo = rh_effective_checkout_sql('');
    $sql = "
        SELECT child_guests, check_in_date, {$effCo} AS check_out_date
        FROM bookings
        WHERE room_id = ?
        AND individual_room_id IS NULL
        AND status IN ({$placeholders})
        AND NOT (status = 'tentative' AND tentative_expires_at IS NOT NULL AND tentative_expires_at < NOW())
        AND NOT ({$effCo} <= ? OR check_in_date >= ?)
    ";
    $params = array_merge([$room_id], $blockingStatuses, [$check_in_date, $check_out_date]);
    if ($exclude_booking_id) {
        $sql .= " AND id != ?";
        $params[] = $exclude_booking_id;
    }

    $unassignedStmt = $pdo->prepare($sql);
    $unassignedStmt->execute($params);
    $unassignedBookingsRows = $unassignedStmt->fetchAll(PDO::FETCH_ASSOC);
    // Unassigned bookings hold a room out of the pool for the nights they cover, not
    // for the whole requested range — two sequential holds occupy one room, not two.
    // Measure each group's PEAK concurrent demand across the requested nights, the
    // same way physical capacity is measured in checkRoomAvailability().
    $unassignedChildRows = [];
    $unassignedAdultRows = [];
    foreach ($unassignedBookingsRows as $unassignedBooking) {
        if ((int)($unassignedBooking['child_guests'] ?? 0) > 0) {
            $unassignedChildRows[] = $unassignedBooking;
        } else {
            $unassignedAdultRows[] = $unassignedBooking;
        }
    }
    $unassignedBookings      = peakConcurrentOccupancy($unassignedBookingsRows, $check_in_date, $check_out_date);
    $unassignedChildBookings = peakConcurrentOccupancy($unassignedChildRows, $check_in_date, $check_out_date);
    $unassignedAdultBookings = peakConcurrentOccupancy($unassignedAdultRows, $check_in_date, $check_out_date);
    $adultOverflowIntoChildRooms = max(0, $unassignedAdultBookings - $nonChildEligibleAvailableCount);
    $availableCount = count($availableRooms);
    // Free rooms of this type that unassigned joined-room bookings will need.
    $availableIds = array_map(static fn($r) => (int)$r['id'], $availableRooms);
    $comboHeldIds = array_values(array_intersect(rh_rooms_held_for_combinations($room_id, $check_in_date, $check_out_date, $exclude_booking_id), $availableIds));
    $comboHeld = count($comboHeldIds);
    $comboHeldChild = count(array_filter($availableRooms, static fn($r) => !empty($r['children_allowed']) && in_array((int)$r['id'], $comboHeldIds, true)));
    $childEligibleRemainingRooms = max(0, $childEligibleAvailableCount - $unassignedChildBookings - $adultOverflowIntoChildRooms - $comboHeldChild);

    return [
        'inventory_count' => count($individualRooms),
        'available_individual_count' => $availableCount,
        'child_eligible_available_count' => $childEligibleAvailableCount,
        'child_eligible_remaining_rooms' => $childEligibleRemainingRooms,
        'non_child_eligible_available_count' => $nonChildEligibleAvailableCount,
        'unavailable_individual_count' => count($unavailableRooms),
        'unassigned_booking_count' => $unassignedBookings,
        'unassigned_child_booking_count' => $unassignedChildBookings,
        'unassigned_adult_booking_count' => $unassignedAdultBookings,
        'combination_held_count' => $comboHeld,
        'remaining_rooms' => max(0, $availableCount - $unassignedBookings - $comboHeld),
        'available_rooms' => $availableRooms,
        'unavailable_rooms' => $unavailableRooms
    ];
}

/**
 * Helper function to check room availability
 * Returns true if room is available, false if booked or blocked
 */
function isRoomAvailable(int $room_id, string $check_in_date, string $check_out_date, ?int $exclude_booking_id = null)
{
    try {
        $availability = checkRoomAvailability($room_id, $check_in_date, $check_out_date, $exclude_booking_id);
        return !empty($availability['available']);
    } catch (PDOException $e) {
        error_log("Error checking room availability: " . $e->getMessage());
        return false; // Assume unavailable on error
    } catch (Exception $e) {
        error_log("Error checking room availability: " . $e->getMessage());
        return false;
    }
}

/**
 * Peak number of bookings occupying a room type on any single night of a window.
 *
 * Hotel capacity is a per-night quantity: a booking occupies the room type on every
 * night from its check-in date up to (but NOT including) its check-out date, because
 * the room is released on checkout morning. Counting rows that merely overlap the
 * requested range overstates demand whenever those rows are sequential rather than
 * concurrent.
 *
 * Implemented as a sweep line over clipped date boundaries, so cost is proportional
 * to the number of conflicting bookings rather than to the length of the stay.
 *
 * @param array  $conflicts  Rows with check_in_date / check_out_date (Y-m-d or datetime)
 * @param string $windowStart Requested check-in  (Y-m-d, inclusive)
 * @param string $windowEnd   Requested check-out (Y-m-d, exclusive)
 * @return int Highest concurrent occupancy across the nights in the window
 */
function peakConcurrentOccupancy(array $conflicts, string $windowStart, string $windowEnd): int
{
    $windowStart = substr($windowStart, 0, 10);
    $windowEnd   = substr($windowEnd, 0, 10);

    // Zero- or negative-length window contains no nights, so nothing is occupied.
    if ($windowStart >= $windowEnd) {
        return 0;
    }

    $delta = [];
    foreach ($conflicts as $conflict) {
        $start = substr((string)($conflict['check_in_date'] ?? ''), 0, 10);
        $end   = substr((string)($conflict['check_out_date'] ?? ''), 0, 10);
        if ($start === '' || $end === '') {
            continue;
        }

        // Clip to the requested window — nights outside it are irrelevant here.
        if ($start < $windowStart) { $start = $windowStart; }
        if ($end   > $windowEnd)   { $end   = $windowEnd; }

        // Shares no night with the window (adjacent stays, same-day turnover).
        if ($start >= $end) {
            continue;
        }

        $delta[$start] = ($delta[$start] ?? 0) + 1;
        $delta[$end]   = ($delta[$end]   ?? 0) - 1;
    }

    if (empty($delta)) {
        return 0;
    }

    // Y-m-d sorts lexicographically in chronological order.
    ksort($delta);

    $running = 0;
    $peak    = 0;
    foreach ($delta as $change) {
        $running += $change;
        if ($running > $peak) {
            $peak = $running;
        }
    }

    return $peak;
}

/**
 * Enhanced function to check room availability with detailed conflict information
 * Returns array with availability status and conflict details
 */
function checkRoomAvailability(int $room_id, string $check_in_date, string $check_out_date, ?int $exclude_booking_id = null, int $child_guests = 0, int $child_rooms_needed = 1)
{
    global $pdo;

    $result = [
        'available' => true,
        'conflicts' => [],
        'blocked_dates' => [],
        'room_exists' => false,
        'room' => null
    ];

    try {
        // Check if room exists and get details
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ? AND is_active = 1");
        $stmt->execute([$room_id]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            $result['room_exists'] = false;
            $result['error'] = 'Room not found or inactive';
            return $result;
        }

        $result['room'] = $room;
        $result['room_exists'] = true;

        // Validate dates
        $check_in = new DateTime($check_in_date);
        $check_out = new DateTime($check_out_date);
        $today = new DateTime('today');

        if ($check_in < $today) {
            $result['available'] = false;
            $result['error'] = 'Check-in date cannot be in the past';
            return $result;
        }

        if ($check_out <= $check_in) {
            $result['available'] = false;
            $result['error'] = 'Check-out date must be after check-in date';
            return $result;
        }

        // Get total capacity
        $total_capacity = (int)($room['total_rooms'] ?? 1);

        // Sanity check for capacity
        if ($total_capacity <= 0) {
            $result['available'] = false;
            $result['error'] = 'No rooms of this type are currently available (capacity is 0)';
            return $result;
        }

        // Check only global/room-type blocks here. Individual room blocks reduce
        // physical-room capacity below; one blocked physical room must not make
        // the whole room type unavailable.
        $all_blocked_dates = getRoomTypeBlockedDatesOnly($room_id, $check_in_date, $check_out_date);

        if (!empty($all_blocked_dates)) {
            $result['available'] = false;
            $result['blocked_dates'] = $all_blocked_dates;
            $result['error'] = 'Selected dates are not available for booking';

            // Build blocked dates message
            $blocked_details = [];
            foreach ($all_blocked_dates as $blocked) {
                $blocked_date = new DateTime($blocked['block_date']);

                if ($blocked['block_scope'] === 'type') {
                    // Room-type level block
                    $room_name = $blocked['room_id'] ? $blocked['room_name'] : 'All rooms';
                    $blocked_details[] = sprintf(
                        "%s on %s (%s)",
                        $room_name,
                        $blocked_date->format('M j, Y'),
                        $blocked['block_type']
                    );
                } else {
                    // Individual room level block
                    $room_name = $blocked['room_name'] ?? 'Unknown room';
                    $room_number = $blocked['individual_room_number'] ?? '';
                    $blocked_details[] = sprintf(
                        "%s %s on %s (%s)",
                        $room_name,
                        $room_number ? '#' . $room_number : '',
                        $blocked_date->format('M j, Y'),
                        $blocked['block_type']
                    );
                }
            }
            $result['blocked_message'] = implode('; ', $blocked_details);
            return $result;
        }

        $combinationAvailability = getRoomCombinationAvailabilitySummary($room_id, $check_in_date, $check_out_date, $exclude_booking_id);
        if ($combinationAvailability !== null) {
            $interval = $check_in->diff($check_out);
            $remainingCombinations = (int)$combinationAvailability['remaining_rooms'];
            $result['nights'] = $interval->days;
            $result['total_capacity'] = (int)$combinationAvailability['inventory_count'];
            $result['remaining_rooms'] = $remainingCombinations;
            $result['available_combinations'] = $combinationAvailability['available_combinations'];
            $result['max_guests'] = max((int)($room['max_guests'] ?? 0), (int)($combinationAvailability['max_guests'] ?? 0));

            if ($remainingCombinations <= 0) {
                $result['available'] = false;
                $result['error'] = 'All joined-room combinations are unavailable for the selected dates';
                $result['conflict_message'] = !roomTypeHasActiveCombinations($room_id)
                    ? 'No joined-room pair is set up and active for this room type (Individual Rooms > Room Combinations).'
                    : 'Each joined room pair has at least one physical room booked, blocked, under maintenance, or not ready.';
            }

            return $result;
        }

        $individualAvailability = getRoomTypeIndividualAvailabilitySummary($room_id, $check_in_date, $check_out_date, $exclude_booking_id);
        if ($individualAvailability !== null) {
            $interval = $check_in->diff($check_out);
            $requiresChildrenAllowed = $child_guests > 0;
            $childRoomsNeeded = $requiresChildrenAllowed ? max(1, $child_rooms_needed) : 0;
            $result['nights'] = $interval->days;
            $result['total_capacity'] = (int)$individualAvailability['inventory_count'];
            $result['remaining_rooms'] = (int)$individualAvailability['remaining_rooms'];
            $result['child_eligible_available_count'] = (int)$individualAvailability['child_eligible_available_count'];
            $result['child_eligible_remaining_rooms'] = (int)$individualAvailability['child_eligible_remaining_rooms'];
            $result['child_rooms_needed'] = $childRoomsNeeded;
            $result['available_individual_count'] = (int)$individualAvailability['available_individual_count'];
            $result['unassigned_booking_count'] = (int)$individualAvailability['unassigned_booking_count'];
            $result['unassigned_child_booking_count'] = (int)$individualAvailability['unassigned_child_booking_count'];
            $result['available_rooms'] = $individualAvailability['available_rooms'];
            $result['unavailable_rooms'] = $individualAvailability['unavailable_rooms'];

            if ($requiresChildrenAllowed) {
                $result['children_required'] = true;
            }

            if ($result['remaining_rooms'] <= 0) {
                $result['available'] = false;
                $result['error'] = 'All rooms of this type are unavailable for the selected dates';
                $result['conflict_message'] = 'Every physical room in this room type is either booked, blocked, under maintenance, or held by an unassigned booking.';
            } elseif ($requiresChildrenAllowed && (int)$individualAvailability['child_eligible_remaining_rooms'] < $childRoomsNeeded) {
                $childEligibleRemaining = (int)$individualAvailability['child_eligible_remaining_rooms'];
                $result['available'] = false;
                $result['error'] = "Only {$childEligibleRemaining} child-friendly room" . ($childEligibleRemaining === 1 ? '' : 's') . " available for the selected dates, but this guest allocation needs {$childRoomsNeeded}.";
                $result['conflict_message'] = 'Child-friendly physical rooms in this room type are booked, blocked, under maintenance, or already held by another booking.';
            }

            $max_guests = (int)$room['max_guests'];
            if ($max_guests > 0) {
                $result['max_guests'] = $max_guests;
            }

            return $result;
        }

        if ($child_guests > 0) {
            $roomPolicy = resolveOccupancyPolicy($room, null);
            if (empty($roomPolicy['children_allowed'])) {
                $result['available'] = false;
                $result['remaining_rooms'] = 0;
                $result['children_required'] = true;
                $result['error'] = 'Children are not allowed for this room type';
                return $result;
            }
        }

        // Check for overlapping bookings (use standardized status list)
        $blockingStatuses = getBookingStatusesThatBlockAvailability(false);
        $placeholders = str_repeat('?,', count($blockingStatuses) - 1) . '?';

        $effCo = rh_effective_checkout_sql('');
        $sql = "
            SELECT
                id,
                booking_reference,
                check_in_date,
                {$effCo} AS check_out_date,
                status,
                guest_name
            FROM bookings
            WHERE room_id = ?
            AND status IN ({$placeholders})
            AND NOT (status = 'tentative' AND tentative_expires_at IS NOT NULL AND tentative_expires_at < NOW())
            AND NOT ({$effCo} <= ? OR check_in_date >= ?)
        ";
        $params = array_merge([$room_id], $blockingStatuses, [$check_in_date, $check_out_date]);

        // Exclude specific booking for updates
        if ($exclude_booking_id) {
            $sql .= " AND id != ?";
            $params[] = $exclude_booking_id;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $conflicts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Capacity is consumed per NIGHT, not per overlapping booking. Two bookings
        // that both overlap the requested range but not each other (e.g. Jan 1-2 and
        // Jan 3-4 against a Jan 1-10 request) occupy one room on any given night, not
        // two. A flat count($conflicts) treats them as concurrent and falsely reports
        // the room type as full — turning away bookings the calendar shows as free
        // (getBookedDatesForRoom() below already counts per-day and would disagree).
        //
        // Sweep the requested window instead and take PEAK concurrent occupancy:
        // each conflict is clipped to the requested nights, then counted as +1 on its
        // first shared night and -1 on its checkout day (checkout frees the room that
        // morning, so a booking ending on date D does not occupy night D).
        $overlapping_bookings = peakConcurrentOccupancy($conflicts, $check_in_date, $check_out_date);

        // Calculate remaining rooms for the requested dates
        $remaining_rooms = $total_capacity - $overlapping_bookings;
        $result['total_capacity'] = $total_capacity;
        $result['remaining_rooms'] = max(0, $remaining_rooms);
        $result['overlapping_booking_count'] = $overlapping_bookings;

        // Room is unavailable if no rooms remain for the requested dates
        if ($remaining_rooms <= 0) {
            $result['available'] = false;
            $result['conflicts'] = $conflicts;
            $result['error'] = 'Room is not available for the selected dates';

            // Build detailed conflict message
            $conflict_details = [];
            foreach ($conflicts as $conflict) {
                $conflict_check_in = new DateTime($conflict['check_in_date']);
                $conflict_check_out = new DateTime($conflict['check_out_date']);
                $conflict_details[] = sprintf(
                    "Booking %s (%s) from %s to %s",
                    $conflict['booking_reference'],
                    $conflict['guest_name'],
                    $conflict_check_in->format('M j, Y'),
                    $conflict_check_out->format('M j, Y')
                );
            }
            $result['conflict_message'] = implode('; ', $conflict_details);
        }

        // Calculate number of nights
        $interval = $check_in->diff($check_out);
        $result['nights'] = $interval->days;

        // Check if room has enough capacity for requested dates
        $max_guests = (int)$room['max_guests'];
        if ($max_guests > 0) {
            $result['max_guests'] = $max_guests;
        }

        return $result;
    } catch (PDOException $e) {
        error_log("Error checking room availability: " . $e->getMessage());
        $result['available'] = false;
        $result['error'] = 'Database error while checking availability';
        return $result;
    } catch (Exception $e) {
        error_log("Error checking room availability: " . $e->getMessage());
        $result['available'] = false;
        $result['error'] = 'Invalid date format';
        return $result;
    }
}

/**
 * Per-night availability of a room type that has individual rooms.
 *
 * For every night in [startDate, endDate) returns how many physical rooms of the type can
 * be sold that night: active rooms that are not out of service (maintenance / out_of_order),
 * not blocked that night (individual_room_blocked_dates), not inside a blocking maintenance
 * window, and not occupied by an active booking (assigned directly or via
 * booking_rooms) - minus bookings of the type that have no room yet. Joined-room types count
 * free PAIRS instead. This is the per-night counterpart of checkIndividualRoomAvailability()
 * and uses exactly the same rules, so the public calendar and the assignable-room list agree.
 *
 * Room-type / global blocks (blocked_dates) are NOT applied here; callers treat them
 * separately, as checkRoomAvailability() does. Housekeeping never reduces what can be sold:
 * a room being cleaned this morning is still tonight's room.
 *
 * @return array<string,int>|null night (Y-m-d) => sellable units, or null when the type has
 *                                no individual rooms (legacy total_rooms counting applies)
 */
function getRoomTypeNightlyAvailability(int $room_id, string $start_date, string $end_date): ?array
{
    global $pdo;

    $start = substr($start_date, 0, 10);
    $end = substr($end_date, 0, 10);

    $roomsStmt = $pdo->prepare("SELECT id, status FROM individual_rooms WHERE room_type_id = ? AND is_active = 1");
    $roomsStmt->execute([$room_id]);
    $rooms = $roomsStmt->fetchAll(PDO::FETCH_ASSOC);
    // A joined type sold through Shared pairs owns no rooms itself: it is still counted per night from its
    // pairs (never the legacy total_rooms figure). A joined type with no active pair sells nothing.
    $hasPairs = roomTypeHasActiveCombinations($room_id);
    if (empty($rooms) && !$hasPairs) {
        if (rh_joined_type_without_pairs($room_id)) {
            $zero = [];
            for ($d = new DateTime($start), $e = new DateTime($end); $d < $e; $d->modify('+1 day')) {
                $zero[$d->format('Y-m-d')] = 0;
            }
            return $zero;
        }
        return null;
    }

    $roomIds = array_map('intval', array_column($rooms, 'id'));
    // Joined-room types sell pairs whose rooms can belong to another type: watch those rooms too.
    $pairs = [];
    if ($hasPairs) {
        // Only pairs whose two rooms are active (as getAvailableRoomCombinations() sells them).
        $cst = $pdo->prepare("SELECT rc.room_a_id, rc.room_b_id FROM room_combinations rc
            JOIN individual_rooms a ON a.id = rc.room_a_id AND a.is_active = 1
            JOIN individual_rooms bb ON bb.id = rc.room_b_id AND bb.is_active = 1
            WHERE rc.combined_room_type_id = ? AND rc.is_active = 1 AND rc.room_a_id <> rc.room_b_id");
        $cst->execute([$room_id]);
        $pairs = $cst->fetchAll(PDO::FETCH_ASSOC);
        foreach ($pairs as $pr) {
            $roomIds[] = (int)$pr['room_a_id'];
            $roomIds[] = (int)$pr['room_b_id'];
        }
        $roomIds = array_values(array_unique($roomIds));
    }
    if (empty($roomIds)) {
        // Active pairs but none with two active rooms: nothing to sell on any night.
        $zero = [];
        for ($d = new DateTime($start), $e = new DateTime($end); $d < $e; $d->modify('+1 day')) {
            $zero[$d->format('Y-m-d')] = 0;
        }
        return $zero;
    }
    $ownRoomIds = array_map('intval', array_column($rooms, 'id'));
    $idPh = implode(',', array_fill(0, count($roomIds), '?'));

    // Build the night list.
    $nights = [];
    $cursor = new DateTime($start);
    $endDt = new DateTime($end);
    while ($cursor < $endDt) {
        $nights[] = $cursor->format('Y-m-d');
        $cursor->modify('+1 day');
    }
    if (empty($nights)) {
        return [];
    }

    // $taken[roomId][night] = true when that physical room cannot be sold that night.
    $taken = [];
    $markRange = function (int $roomId, string $from, string $toExclusive) use (&$taken, $start, $end) {
        if ($from < $start) {
            $from = $start;
        }
        if ($toExclusive > $end) {
            $toExclusive = $end;
        }
        for ($d = new DateTime($from), $e = new DateTime($toExclusive); $d < $e; $d->modify('+1 day')) {
            $taken[$roomId][$d->format('Y-m-d')] = true;
        }
    };

    foreach ($rooms as $r) {
        if (in_array((string)$r['status'], rh_room_out_of_service_statuses(), true)) {
            $markRange((int)$r['id'], $start, $end);
        }
    }
    // Pair members that belong to OTHER room types: out of service, or their own type blocked
    // that night (room-type / all-rooms block), means the pair cannot be sold that night.
    $foreignIds = array_values(array_diff($roomIds, $ownRoomIds));
    if (!empty($foreignIds)) {
        $fst = $pdo->prepare('SELECT id, status, room_type_id FROM individual_rooms WHERE id IN (' . implode(',', array_fill(0, count($foreignIds), '?')) . ')');
        $fst->execute($foreignIds);
        $typeBlocks = [];
        foreach ($fst->fetchAll(PDO::FETCH_ASSOC) as $fr) {
            $fid = (int)$fr['id'];
            if (in_array((string)$fr['status'], rh_room_out_of_service_statuses(), true)) {
                $markRange($fid, $start, $end);
                continue;
            }
            $ft = (int)$fr['room_type_id'];
            if (!isset($typeBlocks[$ft])) {
                $typeBlocks[$ft] = array_column(getRoomTypeBlockedDatesOnly($ft, $start, $end), 'block_date');
            }
            foreach ($typeBlocks[$ft] as $bd) {
                $taken[$fid][substr((string)$bd, 0, 10)] = true;
            }
        }
    }

    // Individual room blocks (per night)
    $st = $pdo->prepare("SELECT individual_room_id, block_date FROM individual_room_blocked_dates WHERE individual_room_id IN ($idPh) AND block_date >= ? AND block_date < ?");
    $st->execute(array_merge($roomIds, [$start, $end]));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $taken[(int)$row['individual_room_id']][$row['block_date']] = true;
    }

    // Blocking maintenance windows (inclusive of their last day)
    $st = $pdo->prepare("
        SELECT individual_room_id, DATE(start_date) AS s, DATE(DATE_SUB(end_date, INTERVAL 1 SECOND)) AS e
        FROM room_maintenance_schedules
        WHERE individual_room_id IN ($idPh) AND block_room = 1
          AND COALESCE(status, '') NOT IN ('completed', 'cancelled', 'verified')
          AND DATE(start_date) < ? AND DATE(DATE_SUB(end_date, INTERVAL 1 SECOND)) >= ?
    ");
    $st->execute(array_merge($roomIds, [$end, $start]));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $to = (new DateTime($row['e']))->modify('+1 day')->format('Y-m-d');
        $markRange((int)$row['individual_room_id'], $row['s'], $to);
    }
    if (bookingAvailabilityTableExists('room_maintenance_blocks')) {
        $st = $pdo->prepare("
            SELECT individual_room_id, block_start_date AS s, block_end_date AS e
            FROM room_maintenance_blocks
            WHERE individual_room_id IN ($idPh) AND block_start_date < ? AND block_end_date >= ?
        ");
        $st->execute(array_merge($roomIds, [$end, $start]));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $to = (new DateTime($row['e']))->modify('+1 day')->format('Y-m-d');
            $markRange((int)$row['individual_room_id'], $row['s'], $to);
        }
    }

    // Active bookings holding a specific room
    $statuses = getBookingStatusesThatBlockAvailability(true);
    $stPh = implode(',', array_fill(0, count($statuses), '?'));
    $effCo = rh_effective_checkout_sql('b');
    $live = "b.status IN ($stPh) AND NOT (b.status = 'tentative' AND b.tentative_expires_at IS NOT NULL AND b.tentative_expires_at < NOW()) AND b.check_in_date < ? AND {$effCo} > ?";

    $st = $pdo->prepare("SELECT b.individual_room_id AS rid, b.check_in_date AS ci, {$effCo} AS co FROM bookings b WHERE b.individual_room_id IN ($idPh) AND $live");
    $st->execute(array_merge($roomIds, $statuses, [$end, $start]));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $markRange((int)$row['rid'], substr($row['ci'], 0, 10), substr($row['co'], 0, 10));
    }
    if (bookingAvailabilityTableExists('booking_rooms')) {
        $st = $pdo->prepare("SELECT br.individual_room_id AS rid, b.check_in_date AS ci, {$effCo} AS co FROM booking_rooms br JOIN bookings b ON b.id = br.booking_id WHERE br.individual_room_id IN ($idPh) AND br.released_at IS NULL AND $live");
        $st->execute(array_merge($roomIds, $statuses, [$end, $start]));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $markRange((int)$row['rid'], substr($row['ci'], 0, 10), substr($row['co'], 0, 10));
        }
    }

    // Bookings of this type that hold no physical room yet each consume one unit per night.
    $unassignedPerNight = array_fill_keys($nights, 0);
    $noLink = bookingAvailabilityTableExists('booking_rooms') ? " AND NOT EXISTS (SELECT 1 FROM booking_rooms br2 WHERE br2.booking_id = b.id AND br2.released_at IS NULL)" : '';
    $st = $pdo->prepare("SELECT b.check_in_date AS ci, {$effCo} AS co FROM bookings b WHERE b.room_id = ? AND b.individual_room_id IS NULL AND $live" . $noLink);
    $st->execute(array_merge([$room_id], $statuses, [$end, $start]));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $from = max(substr($row['ci'], 0, 10), $start);
        $to = min(substr($row['co'], 0, 10), $end);
        for ($d = new DateTime($from), $e = new DateTime($to); $d < $e; $d->modify('+1 day')) {
            $unassignedPerNight[$d->format('Y-m-d')]++;
        }
    }

    // Unassigned joined-room bookings of OTHER types each need a free pair that uses rooms of
    // this type: hold the first free pairs per night (same rule as rh_rooms_held_for_combinations).
    if (empty($pairs)) {
        $fst = $pdo->prepare("SELECT rc.combined_room_type_id AS ft, rc.room_a_id, rc.room_b_id FROM room_combinations rc
            JOIN individual_rooms a ON a.id = rc.room_a_id JOIN individual_rooms bb ON bb.id = rc.room_b_id
            WHERE rc.is_active = 1 AND rc.combined_room_type_id <> ? AND (a.room_type_id = ? OR bb.room_type_id = ?) ORDER BY rc.id");
        $fst->execute([$room_id, $room_id, $room_id]);
        $familyPairs = [];
        foreach ($fst->fetchAll(PDO::FETCH_ASSOC) as $fp) {
            $familyPairs[(int)$fp['ft']][] = $fp;
        }
        foreach ($familyPairs as $ft => $fps) {
            $need = array_fill_keys($nights, 0);
            $ust = $pdo->prepare("SELECT b.check_in_date AS ci, {$effCo} AS co FROM bookings b WHERE b.room_id = ? AND b.individual_room_id IS NULL AND $live" . $noLink);
            $ust->execute(array_merge([$ft], $statuses, [$end, $start]));
            foreach ($ust->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $from = max(substr($row['ci'], 0, 10), $start);
                $to = min(substr($row['co'], 0, 10), $end);
                for ($d = new DateTime($from), $e = new DateTime($to); $d < $e; $d->modify('+1 day')) {
                    $need[$d->format('Y-m-d')]++;
                }
            }
            foreach ($nights as $night) {
                for ($i = 0, $n = $need[$night]; $n > 0 && $i < count($fps); $i++) {
                    $a = (int)$fps[$i]['room_a_id'];
                    $b2 = (int)$fps[$i]['room_b_id'];
                    if (empty($taken[$a][$night]) && empty($taken[$b2][$night])) {
                        $taken[$a][$night] = true;
                        $taken[$b2][$night] = true;
                        $n--;
                    }
                }
            }
        }
    }

    $out = [];
    foreach ($nights as $night) {
        if (!empty($pairs)) {
            $free = 0;
            foreach ($pairs as $p) {
                if (empty($taken[(int)$p['room_a_id']][$night]) && empty($taken[(int)$p['room_b_id']][$night])) {
                    $free++;
                }
            }
        } else {
            $free = 0;
            foreach ($ownRoomIds as $rid) {
                if (empty($taken[$rid][$night])) {
                    $free++;
                }
            }
        }
        $out[$night] = max(0, $free - $unassignedPerNight[$night]);
    }

    return $out;
}

/**
 * Get all fully booked nights for a room type within a date range.
 * A night is "booked" when no sellable unit is left that night (see
 * getRoomTypeNightlyAvailability). Types without individual rooms fall back to the
 * legacy total_rooms capacity count. Room-type / global blocks are reported separately
 * by getBlockedDates() and merged by the caller.
 *
 * @param int $room_id Room ID
 * @param string $start_date Start date (Y-m-d format)
 * @param string $end_date End date (Y-m-d format, exclusive)
 * @return array Array of booked dates in Y-m-d format
 */
function getBookedDatesForRoom(int $room_id, string $start_date, string $end_date): array
{
    global $pdo;
    $bookedDates = [];

    try {
        $nightly = getRoomTypeNightlyAvailability($room_id, $start_date, $end_date);
        if ($nightly !== null) {
            foreach ($nightly as $night => $free) {
                if ($free <= 0) {
                    $bookedDates[] = $night;
                }
            }
            return $bookedDates;
        }

        // Get room details to check capacity
        $stmt = $pdo->prepare("SELECT total_rooms FROM rooms WHERE id = ? AND is_active = 1");
        $stmt->execute([$room_id]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            return [];
        }

        $total_capacity = (int)($room['total_rooms'] ?? 1);

        if ($total_capacity <= 0) {
            // No capacity - all dates are booked
            $current = new DateTime($start_date);
            $end = new DateTime($end_date);
            while ($current < $end) {
                $bookedDates[] = $current->format('Y-m-d');
                $current->modify('+1 day');
            }
            return $bookedDates;
        }

        // Get blocking statuses (includes active tentative holds, excludes cancelled/expired/no-show)
        $blockingStatuses = getBookingStatusesThatBlockAvailability(false);
        $placeholders = str_repeat('?,', count($blockingStatuses) - 1) . '?';

        // Get all overlapping bookings for the date range
        $effCo = rh_effective_checkout_sql('');
        $sql = "
            SELECT
                check_in_date,
                {$effCo} AS check_out_date
            FROM bookings
            WHERE room_id = ?
            AND status IN ({$placeholders})
            AND NOT (status = 'tentative' AND tentative_expires_at IS NOT NULL AND tentative_expires_at < NOW())
            AND NOT ({$effCo} <= ? OR check_in_date >= ?)
            ORDER BY check_in_date ASC
        ";
        $params = array_merge([$room_id], $blockingStatuses, [$start_date, $end_date]);

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // For each date in the range, count overlapping bookings
        $current = new DateTime($start_date);
        $end = new DateTime($end_date);

        while ($current < $end) {
            $dateStr = $current->format('Y-m-d');

            // Count bookings that overlap with this date
            $overlappingCount = 0;
            foreach ($bookings as $booking) {
                $bookingStart = new DateTime($booking['check_in_date']);
                $bookingEnd = new DateTime($booking['check_out_date']);

                // A date is booked if: date >= check_in AND date < check_out
                if ($current >= $bookingStart && $current < $bookingEnd) {
                    $overlappingCount++;
                }
            }

            // If overlapping bookings >= capacity, the date is fully booked
            if ($overlappingCount >= $total_capacity) {
                $bookedDates[] = $dateStr;
            }

            $current->modify('+1 day');
        }

        return $bookedDates;
    } catch (PDOException $e) {
        error_log("Error getting booked dates for room: " . $e->getMessage());
        return [];
    } catch (Exception $e) {
        error_log("Error getting booked dates for room: " . $e->getMessage());
        return [];
    }
}

/**
 * Function to validate booking data before insertion/update
 * Returns array with validation status and error messages
 */
function validateBookingData(array $data)
{
    $errors = [];

    // Required fields
    $required_fields = ['room_id', 'guest_name', 'guest_email', 'guest_phone', 'check_in_date', 'check_out_date', 'number_of_guests'];
    foreach ($required_fields as $field) {
        if (empty($data[$field])) {
            $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' is required';
        }
    }

    // Email validation
    if (!empty($data['guest_email'])) {
        if (!filter_var($data['guest_email'], FILTER_VALIDATE_EMAIL)) {
            $errors['guest_email'] = 'Invalid email address';
        }
    }

    // Phone number validation (basic)
    if (!empty($data['guest_phone'])) {
        $phone = preg_replace('/[^0-9+]/', '', $data['guest_phone']);
        if (strlen($phone) < 8) {
            $errors['guest_phone'] = 'Phone number is too short';
        }
    }

    // Number of guests validation
    if (!empty($data['number_of_guests'])) {
        $guests = (int)$data['number_of_guests'];
        if ($guests < 1) {
            $errors['number_of_guests'] = 'At least 1 guest is required';
        } elseif ($guests > 20) {
            $errors['number_of_guests'] = 'Maximum 20 guests allowed';
        }
    }

    // Date validation
    if (!empty($data['check_in_date']) && !empty($data['check_out_date'])) {
        try {
            $check_in = new DateTime($data['check_in_date']);
            $check_out = new DateTime($data['check_out_date']);
            $today = new DateTime();
            $today->setTime(0, 0, 0);

            if ($check_in < $today) {
                $errors['check_in_date'] = 'Check-in date cannot be in the past';
            }

            if ($check_out <= $check_in) {
                $errors['check_out_date'] = 'Check-out date must be after check-in date';
            }

            // Maximum stay duration (30 nights)
            $nights = (int)$check_in->diff($check_out)->days;
            if ($nights > 30) {
                $errors['check_out_date'] = 'Maximum stay duration is 30 nights';
            }

            // Maximum advance booking days (configurable setting)
            $max_advance_days = (int)getSetting('max_advance_booking_days', 30);
            $max_advance_date = new DateTime();
            $max_advance_date->modify('+' . $max_advance_days . ' days');
            if ($check_in > $max_advance_date) {
                $errors['check_in_date'] = "Bookings can only be made up to {$max_advance_days} days in advance. Please select an earlier check-in date.";
            }
        } catch (Exception $e) {
            $errors['dates'] = 'Invalid date format';
        }
    }

    return [
        'valid' => empty($errors),
        'errors' => $errors
    ];
}

/**
 * Function to validate booking with room availability check
 * Combines data validation and availability checking
 */
function validateBookingWithAvailability(array $data, ?int $exclude_booking_id = null)
{
    // First validate data
    $validation = validateBookingData($data);
    if (!$validation['valid']) {
        return [
            'valid' => false,
            'errors' => $validation['errors'],
            'type' => 'validation'
        ];
    }

    $availability = null;

    // If individual room requested, validate against individual room availability
    if (!empty($data['individual_room_id'])) {
        $availability = checkIndividualRoomAvailability(
            $data['individual_room_id'],
            $data['check_in_date'],
            $data['check_out_date'],
            $exclude_booking_id
        );

        if (!$availability['available']) {
            return [
                'valid' => false,
                'errors' => [
                    'availability' => $availability['error'],
                    'conflicts' => $availability['conflict_message'] ?? 'No specific conflicts found'
                ],
                'type' => 'availability',
                'conflicts' => $availability['conflicts'] ?? []
            ];
        }

        if (!empty($availability['room_type_id']) && (int)$availability['room_type_id'] !== (int)$data['room_id']) {
            return [
                'valid' => false,
                'errors' => [
                    'individual_room_id' => 'Selected room does not match the chosen room type.'
                ],
                'type' => 'validation'
            ];
        }

        if ((int)($data['child_guests'] ?? 0) > 0) {
            $policyInfo = getIndividualRoomEffectivePolicy((int)$data['room_id'], (int)$data['individual_room_id']);
            if (!$policyInfo || empty($policyInfo['policy']['children_allowed'])) {
                return [
                    'valid' => false,
                    'errors' => [
                        'child_guests' => 'Selected room number does not allow children.'
                    ],
                    'type' => 'validation'
                ];
            }
        }
    } else {
        // Then check room availability.
        // child_rooms_needed must reflect how many rooms of the allocation actually
        // carry children — a party auto-split across several rooms can need more than
        // one child-friendly room, and defaulting to 1 lets children be placed in rooms
        // whose policy forbids them. Callers that have already built an allocation pass
        // the real count; otherwise fall back to 1 when children are present.
        $childGuests = (int)($data['child_guests'] ?? 0);
        $childRoomsNeeded = isset($data['child_rooms_needed'])
            ? max(1, (int)$data['child_rooms_needed'])
            : ($childGuests > 0 ? 1 : 0);

        $availability = checkRoomAvailability(
            $data['room_id'],
            $data['check_in_date'],
            $data['check_out_date'],
            $exclude_booking_id,
            $childGuests,
            max(1, $childRoomsNeeded)
        );
    }

    if (!$availability['available']) {
        return [
            'valid' => false,
            'errors' => [
                'availability' => $availability['error'],
                'conflicts' => $availability['conflict_message'] ?? 'No specific conflicts found'
            ],
            'type' => 'availability',
            'conflicts' => $availability['conflicts'] ?? []
        ];
    }

    // Check if number of guests exceeds room capacity
    if (isset($availability['max_guests']) && isset($data['number_of_guests'])) {
        if ((int)$data['number_of_guests'] > (int)$availability['max_guests']) {
            return [
                'valid' => false,
                'errors' => [
                    'number_of_guests' => "Room capacity is {$availability['max_guests']} guests"
                ],
                'type' => 'capacity'
            ];
        }
    }

    return [
        'valid' => true,
        'availability' => $availability
    ];
}

/**
 * Get blocked dates for a specific room type, individual room, or all
 * Supports dual-layer blocking: room-type level and individual-room level
 * Returns array of blocked date records with scope indicator
 *
 * @param int|null $room_id Room type ID (rooms table)
 * @param int|null $individual_room_id Individual room ID (individual_rooms table)
 * @param string|null $start_date Filter by start date
 * @param string|null $end_date Filter by end date
 * @return array Array of blocked date records
 */
function getBlockedDates(?int $room_id = null, ?string $start_date = null, ?string $end_date = null, ?int $individual_room_id = null)
{
    global $pdo;

    try {
        $blocked_dates = [];

        // Get room-type level blocks
        $sql = "
            SELECT
                bd.id,
                bd.room_id,
                NULL as individual_room_id,
                r.name as room_name,
                NULL as individual_room_number,
                bd.block_date,
                COALESCE(bd.block_type, 'manual') as block_type,
                bd.reason,
                bd.blocked_by as created_by,
                au.username as created_by_name,
                bd.created_at,
                'type' as block_scope
            FROM blocked_dates bd
            LEFT JOIN rooms r ON bd.room_id = r.id
            LEFT JOIN admin_users au ON bd.blocked_by = au.id
            WHERE 1=1
        ";
        $params = [];

        if ($room_id !== null) {
            $sql .= " AND (bd.room_id = ? OR bd.room_id IS NULL)";
            $params[] = $room_id;
        }

        if ($start_date !== null) {
            $sql .= " AND bd.block_date >= ?";
            $params[] = $start_date;
        }

        if ($end_date !== null) {
            $sql .= " AND bd.block_date <= ?";
            $params[] = $end_date;
        }

        $sql .= " ORDER BY bd.block_date ASC, bd.room_id ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $blocked_dates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Get individual-room level blocks:
        // - when individual_room_id is specified directly
        // - when no room_id filter (load all)
        // - when room_id is specified — also pull individual blocks for that room TYPE
        //   so that blocking a specific room prevents a new booking of that type
        if ($individual_room_id !== null || $room_id === null || $room_id !== null) {
            $ir_sql = "
                SELECT
                    irbd.id,
                    NULL as room_id,
                    irbd.individual_room_id,
                    rt.name as room_name,
                    ir.room_number as individual_room_number,
                    irbd.block_date,
                    irbd.block_type,
                    irbd.reason,
                    irbd.blocked_by as created_by,
                    au.username as created_by_name,
                    irbd.created_at,
                    'individual' as block_scope
                FROM individual_room_blocked_dates irbd
                INNER JOIN individual_rooms ir ON irbd.individual_room_id = ir.id
                INNER JOIN rooms rt ON ir.room_type_id = rt.id
                LEFT JOIN admin_users au ON irbd.blocked_by = au.id
                WHERE 1=1
            ";
            $ir_params = [];

            if ($individual_room_id !== null) {
                $ir_sql .= " AND irbd.individual_room_id = ?";
                $ir_params[] = $individual_room_id;
            }

            if ($room_id !== null) {
                $ir_sql .= " AND ir.room_type_id = ?";
                $ir_params[] = $room_id;
            }

            if ($start_date !== null) {
                $ir_sql .= " AND irbd.block_date >= ?";
                $ir_params[] = $start_date;
            }

            if ($end_date !== null) {
                $ir_sql .= " AND irbd.block_date <= ?";
                $ir_params[] = $end_date;
            }

            $ir_sql .= " ORDER BY irbd.block_date ASC, irbd.individual_room_id ASC";

            $ir_stmt = $pdo->prepare($ir_sql);
            $ir_stmt->execute($ir_params);
            $individual_blocked_dates = $ir_stmt->fetchAll(PDO::FETCH_ASSOC);

            // Merge both types of blocks
            $blocked_dates = array_merge($blocked_dates, $individual_blocked_dates);
        }

        // Sort combined results by date
        usort($blocked_dates, function (array $a, array $b) {
            return strcmp($a['block_date'], $b['block_date']);
        });

        return $blocked_dates;
    } catch (PDOException $e) {
        error_log("Error fetching blocked dates: " . $e->getMessage());
        return [];
    }
}

/**
 * Get blocked dates specifically for an individual room
 * Returns array of blocked date records for the individual room
 *
 * @param int $individual_room_id Individual room ID
 * @param string|null $start_date Filter by start date
 * @param string|null $end_date Filter by end date
 * @return array Array of blocked date records
 */
function getIndividualRoomBlockedDates(int $individual_room_id, ?string $start_date = null, ?string $end_date = null)
{
    return getBlockedDates(null, $start_date, $end_date, $individual_room_id);
}

/**
 * Check if a specific individual room is blocked on a given date
 *
 * @param int $individual_room_id Individual room ID
 * @param string $date Date to check (Y-m-d format)
 * @return bool True if blocked, false otherwise
 */
function isIndividualRoomBlocked(int $individual_room_id, string $date)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM individual_room_blocked_dates
            WHERE individual_room_id = ? AND block_date = ?
        ");
        $stmt->execute([$individual_room_id, $date]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (PDOException $e) {
        error_log("Error checking individual room block: " . $e->getMessage());
        return false;
    }
}

/**
 * Get available dates for a specific room within a date range
 * Returns array of available dates
 */
function getAvailableDates(int $room_id, string $start_date, string $end_date)
{
    global $pdo;

    try {
        $available_dates = [];
        $current = new DateTime($start_date);
        $end = new DateTime($end_date);

        // Get room details
        $stmt = $pdo->prepare("SELECT rooms_available FROM rooms WHERE id = ?");
        $stmt->execute([$room_id]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room || $room['rooms_available'] <= 0) {
            return [];
        }

        $rooms_available = $room['rooms_available'];

        // Get blocked dates
        $blocked_sql = "
            SELECT block_date
            FROM blocked_dates
            WHERE block_date >= ? AND block_date <= ?
            AND (room_id = ? OR room_id IS NULL)
        ";
        $blocked_stmt = $pdo->prepare($blocked_sql);
        $blocked_stmt->execute([$start_date, $end_date, $room_id]);
        $blocked_dates = $blocked_stmt->fetchAll(PDO::FETCH_COLUMN);

        // Get booked dates
        $effCo = rh_effective_checkout_sql('');
        $booked_sql = "
            SELECT DISTINCT DATE(check_in_date) as date
            FROM bookings
            WHERE room_id = ?
            AND status IN ('pending', 'confirmed', 'checked-in')
            AND check_in_date <= ?
            AND {$effCo} > ?
        ";
        $booked_stmt = $pdo->prepare($booked_sql);
        $booked_stmt->execute([$room_id, $end_date, $start_date]);
        $booked_dates = $booked_stmt->fetchAll(PDO::FETCH_COLUMN);

        // Count bookings per date
        $booking_counts = [];
        foreach ($booked_dates as $date) {
            if (!isset($booking_counts[$date])) {
                $booking_counts[$date] = 0;
            }
            $booking_counts[$date]++;
        }

        // Build available dates array
        while ($current <= $end) {
            $date_str = $current->format('Y-m-d');

            // Check if date is blocked
            if (in_array($date_str, $blocked_dates)) {
                $current->modify('+1 day');
                continue;
            }

            // Check if date has available rooms
            $bookings_on_date = isset($booking_counts[$date_str]) ? $booking_counts[$date_str] : 0;

            if ($bookings_on_date < $rooms_available) {
                $available_dates[] = [
                    'date' => $date_str,
                    'available' => true,
                    'rooms_left' => $rooms_available - $bookings_on_date
                ];
            }

            $current->modify('+1 day');
        }

        return $available_dates;
    } catch (PDOException $e) {
        error_log("Error fetching available dates: " . $e->getMessage());
        return [];
    }
}

/**
 * One gate for EVERY change to a booking's stay (edit page, quick modify, extend stay,
 * checkout-date correction, room change). Call it inside the caller's transaction; it takes
 * the booking row lock, then the room-type row, then each room row (ordered), and checks only
 * the nights that are NEW to this booking - shortening always passes, and a block added later
 * on nights the guest already holds does not stop an unrelated extension.
 *
 *  - type level: checkRoomAvailability() for the new nights of the (new) room type
 *  - room level: each assigned room (incl. joined rooms), or the explicitly requested room,
 *    re-checked with locking reads (blocks, maintenance, overlapping bookings; a room an
 *    in-house guest moves into must also be clean)
 * For an in-house guest nights before today are history and are not re-checked.
 *
 * Phase 2b (GRID_UNIFY_PLAN, owner 2026-11-23): pass $lockPlan (includes/stay-change-lock.php rh_stay_lock_plan(),
 * locks taken by rh_stay_take_locks() as the transaction's first statements). The gate then only checks, under
 * locks taken before any plain read, and refuses when a type or room it needs is not in the plan. A clash names
 * the room, the night(s) and what is in the way ("Not saved: Room 4 is blocked on ..."); 'detail' = the same
 * without the "Not saved: " lead (previews). Messages carry guest names: show them as text.
 *
 * @param int|null $newTypeId        New room type (null = unchanged)
 * @param int|null $newIndividualRoomId Explicit different room (null/0 = keep the current one)
 * @return array{ok:bool,error:string,detail:string,conflicts:array}
 */
function rh_validate_booking_stay_change(int $bookingId, string $newCheckIn, string $newCheckOut, ?int $newTypeId = null, ?int $newIndividualRoomId = null, ?array $lockPlan = null): array
{
    global $pdo;
    require_once __DIR__ . '/../includes/stay-change-lock.php';

    $res = ['ok' => true, 'error' => '', 'detail' => '', 'conflicts' => []];
    $fail = function (string $msg, array $conflicts = []) use (&$res) {
        $res['ok'] = false;
        $res['error'] = $msg;
        $res['detail'] = strpos($msg, 'Not saved: ') === 0 ? substr($msg, 11) : $msg;
        $res['conflicts'] = $conflicts;
        return $res;
    };

    $newIn = substr($newCheckIn, 0, 10);
    $newOut = substr($newCheckOut, 0, 10);
    if ($newOut <= $newIn) {
        return $fail('Check-out date must be after check-in date.');
    }

    $st = $pdo->prepare("SELECT id, status, room_id, individual_room_id, check_in_date, check_out_date, child_guests FROM bookings WHERE id = ? FOR UPDATE");
    $st->execute([$bookingId]);
    $bk = $st->fetch(PDO::FETCH_ASSOC);
    if (!$bk) {
        return $fail('Booking not found.');
    }
    if (!in_array((string)$bk['status'], getBookingStatusesThatBlockAvailability(true), true)) {
        return $res; // cancelled / expired / no-show / checked-out bookings hold nothing
    }

    $oldIn = substr((string)$bk['check_in_date'], 0, 10);
    $oldOut = substr((string)$bk['check_out_date'], 0, 10);
    $typeId = $newTypeId !== null && $newTypeId > 0 ? $newTypeId : (int)$bk['room_id'];
    $typeChanged = $typeId !== (int)$bk['room_id'];
    $inHouse = (string)$bk['status'] === 'checked-in';
    $today = date('Y-m-d');
    $currentRoomId = (int)($bk['individual_room_id'] ?? 0);
    $explicitRoom = ($newIndividualRoomId !== null && $newIndividualRoomId > 0 && $newIndividualRoomId !== $currentRoomId) ? $newIndividualRoomId : 0;

    $clip = function (array $segs) use ($inHouse, $today): array {
        $out = [];
        foreach ($segs as [$a, $b]) {
            if ($inHouse && $a < $today) {
                $a = $today;
            }
            if ($a < $b) {
                $out[] = [$a, $b];
            }
        }
        return $out;
    };

    // Nights that are new to the room TYPE (everything when the type changes).
    if ($typeChanged) {
        $typeSegs = [[$newIn, $newOut]];
    } else {
        $typeSegs = [];
        if ($newIn < $oldIn) {
            $typeSegs[] = [$newIn, min($oldIn, $newOut)];
        }
        if ($newOut > $oldOut) {
            $typeSegs[] = [max($oldOut, $newIn), $newOut];
        }
    }
    $typeSegs = $clip($typeSegs);

    // With a lock plan every lock below is already held (a no-op); a type outside the plan would be locked late.
    if ($lockPlan !== null && !rh_stay_plan_covers($lockPlan, [$typeId], [])) {
        return $fail(rh_stay_lock_changed_message());
    }
    $pdo->prepare("SELECT id FROM rooms WHERE id = ? FOR UPDATE")->execute([$typeId]);
    $childArg = ($currentRoomId > 0 || $explicitRoom > 0) ? 0 : (int)($bk['child_guests'] ?? 0);

    // Room level
    $roomChecks = []; // [roomId, [[a,b],...], requireClean]
    if ($explicitRoom > 0) {
        $rt = $pdo->prepare("SELECT room_type_id FROM individual_rooms WHERE id = ? AND is_active = 1");
        $rt->execute([$explicitRoom]);
        $rtype = $rt->fetchColumn();
        // A room of a joined ("Book As") type is chosen as its PAIR: the partner room is checked too.
        $explicitPair = $rtype === false ? null : rh_combination_for_room($explicitRoom, $typeId);
        if ($rtype === false || ((int)$rtype !== $typeId && !$explicitPair)) {
            return $fail('The selected room does not exist or does not belong to this booking\'s room type.');
        }
        $roomChecks[] = [$explicitRoom, $clip([[$newIn, $newOut]]), $inHouse]; // an in-house guest moves in now
        if ($explicitPair) {
            $partnerRoom = $explicitPair['room_a_id'] === $explicitRoom ? $explicitPair['room_b_id'] : $explicitPair['room_a_id'];
            $roomChecks[] = [$partnerRoom, $clip([[$newIn, $newOut]]), $inHouse];
        }
    } elseif (!$typeChanged) {
        $roomSegs = [];
        if ($newIn < $oldIn) {
            $roomSegs[] = [$newIn, min($oldIn, $newOut)];
        }
        if ($newOut > $oldOut) {
            $roomSegs[] = [max($oldOut, $newIn), $newOut];
        }
        $roomSegs = $clip($roomSegs);
        if (!empty($roomSegs)) {
            foreach (getBookingRoomIds($bookingId) as $rid) {
                $roomChecks[] = [(int)$rid, $roomSegs, false];
            }
        }
    }

    usort($roomChecks, function ($x, $y) { return $x[0] <=> $y[0]; });
    if ($lockPlan !== null && !rh_stay_plan_covers($lockPlan, [], array_column($roomChecks, 0))) {
        return $fail(rh_stay_lock_changed_message());
    }
    // Every room is locked (ascending) before the first check reads anything.
    foreach ($roomChecks as [$rid]) {
        $pdo->prepare("SELECT id FROM individual_rooms WHERE id = ? FOR UPDATE")->execute([$rid]);
    }

    foreach ($roomChecks as [$rid, $segs, $requireClean]) {
        foreach ($segs as [$a, $b]) {
            $c = checkIndividualRoomAvailability($rid, $a, $b, $bookingId, $requireClean);
            $label = 'Room ' . (string)($c['individual_room']['room_number'] ?? $rid);
            if (empty($c['available'])) {
                return $fail(rh_stay_clash_text($pdo, $label, $c, $a, $b), $c['conflicts'] ?? []);
            }
            $locked = rh_individual_room_locked_conflict($rid, $a, $b, $bookingId);
            if ($locked !== null) {
                return $fail('Not saved: ' . $label . ' was just booked by ' . $locked . ' on ' . rh_block_nights_text(rh_stay_seg_nights($a, $b))
                    . '. Choose other dates or another room.');
            }
            // Step 12a (R3): moving to a room (or pair) a joined-room booking still needs is refused, the same
            // rule as assigning a room. Rooms the booking already holds are not re-judged.
            if ($explicitRoom > 0 && !in_array($rid, array_map('intval', getBookingRoomIds($bookingId)), true)) {
                $neededBy = rh_room_needed_for_joined($rid, $a, $b, $bookingId);
                if ($neededBy !== null) {
                    return $fail('Not saved: ' . $label . ' is needed for joined-room booking ' . $neededBy . ' on ' . rh_block_nights_text(rh_stay_seg_nights($a, $b))
                        . ' (no other free pair is left). Assign that booking its pair first, or pick another room.');
                }
            }
        }
    }

    // Type level after the rooms (their refusal names the exact block / booking), for the new nights:
    // room-type / All rooms blocks and the type's free units (bookings with no room yet).
    foreach ($typeSegs as [$a, $b]) {
        $av = checkRoomAvailability($typeId, $a, $b, $bookingId, $childArg, 1);
        if (empty($av['available'])) {
            return $fail(rh_stay_type_clash_text($pdo, $typeId, $av, $a, $b), $av['conflicts'] ?? []);
        }
    }

    return $res;
}

/**
 * Release every physical room held by a booking (booking_rooms rows + the primary pointer)
 * without touching money or room status. Used when a booking changes room type.
 */
function rh_release_booking_room_assignment(int $bookingId, ?PDO $db = null): void
{
    global $pdo;
    $db = $db ?? $pdo;
    $db->prepare("UPDATE bookings SET individual_room_id = NULL, room_combination_id = NULL WHERE id = ?")->execute([$bookingId]);
    if (bookingAvailabilityTableExists('booking_rooms')) {
        $db->prepare("UPDATE booking_rooms SET released_at = NOW() WHERE booking_id = ? AND released_at IS NULL")->execute([$bookingId]);
    }
}

/**
 * A completed stay stops holding its rooms: stamp booking_rooms.released_at for every room the booking
 * still holds, inside the caller's transaction. Unlike rh_release_booking_room_assignment() the primary
 * room / combination pointers on the booking stay, so the checked-out booking keeps showing which room
 * the guest stayed in. Money and room status untouched (updateBookingRoomsStatus() still finds the
 * rooms: getBookingRooms() reads released rows too).
 */
function rh_release_booking_room_holds(PDO $pdo, int $bookingId): void
{
    if ($bookingId > 0 && bookingAvailabilityTableExists('booking_rooms')) {
        $pdo->prepare("UPDATE booking_rooms SET released_at = NOW() WHERE booking_id = ? AND released_at IS NULL")->execute([$bookingId]);
    }
}

/**
 * A booking that is cancelled / deleted / no-showed / expired must stop holding rooms and stop
 * advertising a live offer: release every room it holds (booking_rooms rows - both rooms of a joined
 * pair - plus the primary pointer and combination pointer), write the released room number(s) to the
 * booking timeline, and mark its room quotations that are still 'sent' as 'expired'.
 * Runs inside the caller's transaction when there is one (never begins/commits itself). Money untouched.
 * Call AFTER updateBookingRoomsStatus() (which needs the room ids) and after the status change.
 *
 * @return array{rooms:string[],quotations:int}
 */
function rh_release_booking_holds(PDO $pdo, int $bookingId, int $userId, string $why): array
{
    $out = ['rooms' => [], 'quotations' => 0];
    if ($bookingId <= 0) {
        return $out;
    }
    $ref = '';
    $numbers = [];
    try {
        $b = $pdo->prepare("SELECT b.booking_reference, ir.room_number FROM bookings b LEFT JOIN individual_rooms ir ON ir.id = b.individual_room_id WHERE b.id = ?");
        $b->execute([$bookingId]);
        $row = $b->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $out;
        }
        $ref = (string)($row['booking_reference'] ?? '');
        if (($row['room_number'] ?? '') !== '' && $row['room_number'] !== null) {
            $numbers[(string)$row['room_number']] = true;
        }
        if (bookingAvailabilityTableExists('booking_rooms')) {
            $r = $pdo->prepare("SELECT ir.room_number FROM booking_rooms br JOIN individual_rooms ir ON ir.id = br.individual_room_id
                                 WHERE br.booking_id = ? AND br.released_at IS NULL ORDER BY ir.room_number");
            $r->execute([$bookingId]);
            foreach ($r->fetchAll(PDO::FETCH_COLUMN) as $n) {
                $numbers[(string)$n] = true;
            }
        }
    } catch (Throwable $e) {
        error_log('rh_release_booking_holds lookup failed for booking ' . $bookingId . ': ' . $e->getMessage());
    }

    rh_release_booking_room_assignment($bookingId, $pdo);
    $out['rooms'] = array_keys($numbers);

    try {
        $q = $pdo->prepare("UPDATE quotations SET status = 'expired', updated_at = NOW()
                             WHERE booking_id = ? AND booking_type = 'room' AND status = 'sent'");
        $q->execute([$bookingId]);
        $out['quotations'] = $q->rowCount();
    } catch (Throwable $e) {
        error_log('rh_release_booking_holds quotation expiry failed for booking ' . $bookingId . ': ' . $e->getMessage());
    }

    if ($out['rooms'] || $out['quotations'] > 0) {
        if (!function_exists('logBookingEvent') && is_file(__DIR__ . '/../includes/booking-timeline.php')) {
            require_once __DIR__ . '/../includes/booking-timeline.php';
        }
        if (function_exists('logBookingEvent')) {
            $parts = [];
            if ($out['rooms']) {
                $parts[] = 'Released room ' . implode(' + ', $out['rooms']);
            }
            if ($out['quotations'] > 0) {
                $parts[] = $out['quotations'] . ' quotation(s) marked expired';
            }
            logBookingEvent($bookingId, $ref, 'Room hold released', 'status_change',
                implode('; ', $parts) . ' (' . $why . ').', null, null,
                $userId > 0 ? 'admin' : 'system', $userId > 0 ? $userId : null, null,
                ['released_rooms' => $out['rooms'], 'quotations_expired' => $out['quotations'], 'why' => $why]);
        }
    }
    return $out;
}

/**
 * Batch version for the page-load expiry sweeps: one statement each, no timeline lines (the sweep
 * already logs the status change). Releases rooms and expires 'sent' room quotations for every id.
 */
function rh_release_holds_for_booking_ids(PDO $pdo, array $bookingIds): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $bookingIds), static function ($v) { return $v > 0; })));
    if (!$ids) {
        return;
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    try {
        $pdo->prepare("UPDATE bookings SET individual_room_id = NULL, room_combination_id = NULL WHERE id IN ($in)")->execute($ids);
        if (bookingAvailabilityTableExists('booking_rooms')) {
            $pdo->prepare("UPDATE booking_rooms SET released_at = NOW() WHERE booking_id IN ($in) AND released_at IS NULL")->execute($ids);
        }
        $pdo->prepare("UPDATE quotations SET status = 'expired', updated_at = NOW() WHERE booking_id IN ($in) AND booking_type = 'room' AND status = 'sent'")->execute($ids);
    } catch (Throwable $e) {
        error_log('rh_release_holds_for_booking_ids failed: ' . $e->getMessage());
    }
}

/**
 * Close every live order (room tab / room service) of a booking inside the caller's transaction, then
 * recalculate the affected bookings. Wraps rh_close_orders_for_booking() (admin/includes/pos-order-close.php).
 * Throws RuntimeException with a plain message when an order is part-paid: the caller must roll back.
 * Food the kitchen already started stays charged to the booking folio (owner, 2026-10-20) and is returned in
 * 'kept' / 'kept_total'; because the callers run this BEFORE their refund calculation, the kept charges reduce
 * the refund (refund = net paid - retained - folio_charges_total). Send the returned 'notices' with rh_send_booking_order_notices() AFTER commit.
 */
function rh_booking_close_orders(PDO $pdo, int $bookingId, int $userId, string $reason): array
{
    if (!function_exists('rh_close_orders_for_booking')) {
        require_once __DIR__ . '/../admin/includes/pos-order-close.php';
    }
    $res = rh_close_orders_for_booking($pdo, $bookingId, $userId, $reason);
    $ids = array_values(array_unique(array_merge($res['booking_ids'], [$bookingId])));
    if (!empty($res['refs'])) {
        foreach ($ids as $bid) {
            if (!recalculateBookingFinancials((int)$bid)) {
                throw new RuntimeException('Could not recalculate the booking balance after closing its orders.');
            }
        }
    }
    return $res;
}

/** Send the cashier notices collected by rh_booking_close_orders(). Only after the transaction is committed. */
function rh_send_booking_order_notices(PDO $pdo, array $notices): void
{
    if (!$notices) {
        return;
    }
    if (!function_exists('rh_pos_notice_send')) {
        require_once __DIR__ . '/../admin/includes/pos-notices.php';
    }
    foreach ($notices as $n) {
        try {
            rh_pos_notice_send($pdo, $n);
        } catch (Throwable $e) {
            error_log('rh_send_booking_order_notices failed: ' . $e->getMessage());
        }
    }
}

/** How many bookings (any status) refer to a joined-room combination. */
function rh_combination_booking_count(PDO $pdo, int $combinationId): int
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE room_combination_id = ?");
    $st->execute([$combinationId]);
    $n = (int)$st->fetchColumn();
    if (bookingAvailabilityTableExists('booking_rooms')) {
        $st = $pdo->prepare("SELECT COUNT(DISTINCT booking_id) FROM booking_rooms WHERE room_combination_id = ?");
        $st->execute([$combinationId]);
        $n = max($n, (int)$st->fetchColumn());
    }
    return $n;
}

/** COUNT(*) that treats a missing table / column as 0 (older installs). */
function rh_safe_count(PDO $pdo, string $sql, array $params = []): int
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Delete image/video files that belonged to a record that is gone. Only paths under the project's own
 * images/ or videos/ folder are touched, and a file still referenced by another row is kept.
 */
function rh_unlink_project_media(PDO $pdo, array $paths): int
{
    $root = realpath(__DIR__ . '/..');
    if ($root === false) {
        return 0;
    }
    $refs = [['individual_room_photos', 'image_path'], ['gallery', 'image_url'], ['rooms', 'image_url'], ['hotel_gallery', 'image_url']];
    $removed = 0;
    foreach (array_unique(array_map('trim', array_map('strval', $paths))) as $img) {
        if ($img === '' || preg_match('#^[a-z][a-z0-9+.\-]*:#i', $img) || strpos($img, '..') !== false || !preg_match('#^(images|videos)/#', $img)) {
            continue;
        }
        $real = realpath($root . '/' . $img);
        if ($real === false || !is_file($real) || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
            continue;
        }
        $stillUsed = false;
        foreach ($refs as [$t, $c]) {
            if (rh_safe_count($pdo, "SELECT COUNT(*) FROM `$t` WHERE `$c` = ?", [$img]) > 0) {
                $stillUsed = true;
                break;
            }
        }
        if (!$stillUsed && @unlink($real)) {
            $removed++;
        }
    }
    return $removed;
}

/**
 * Delete (or, when it has history, deactivate) an individual room - the ONE implementation behind
 * admin/individual-rooms.php and api/individual-rooms.php.
 *  - BLOCKED while a live / tentative booking holds the room (bookings.individual_room_id, an unreleased
 *    booking_rooms row, or a joined pair it belongs to).
 *  - A room with history (any booking, order, finished task, or a joined pair that was used) is kept and
 *    set inactive instead (its pairs go inactive too, so nothing sells it); open tasks are closed.
 *  - Otherwise one transaction removes the room with its amenities, photos (+files), open tasks, blocks
 *    and unused joined pairs. Log rows (room_maintenance_log) are kept.
 *
 * @return array{success:bool,error:string,mode:string,room_number:string,code:int}
 */
function rh_delete_individual_room(PDO $pdo, int $roomId, int $userId = 0): array
{
    $res = ['success' => false, 'error' => '', 'mode' => '', 'room_number' => '', 'code' => 400];
    $ownTx = !$pdo->inTransaction();
    $photos = [];
    $snapshots = [];
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $lock = $pdo->prepare("SELECT id, room_number, is_active FROM individual_rooms WHERE id = ? FOR UPDATE");
        $lock->execute([$roomId]);
        $room = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$room) {
            $res['code'] = 404;
            throw new RuntimeException('Individual room not found.');
        }
        $res['room_number'] = (string)$room['room_number'];
        $label = 'Room ' . $res['room_number'];

        // Joined pairs this room belongs to.
        $combos = [];
        if (bookingAvailabilityTableExists('room_combinations')) {
            $cs = $pdo->prepare("SELECT id FROM room_combinations WHERE room_a_id = ? OR room_b_id = ?");
            $cs->execute([$roomId, $roomId]);
            $combos = array_map('intval', $cs->fetchAll(PDO::FETCH_COLUMN));
        }

        // BLOCK: a live or tentative booking holds this room (or a pair containing it).
        $heldBy = "b.individual_room_id = ?";
        $params = [$roomId];
        if (bookingAvailabilityTableExists('booking_rooms')) {
            $heldBy .= " OR EXISTS (SELECT 1 FROM booking_rooms br WHERE br.booking_id = b.id AND br.individual_room_id = ? AND br.released_at IS NULL)";
            $params[] = $roomId;
        }
        if ($combos) {
            $heldBy .= " OR b.room_combination_id IN (" . implode(',', array_fill(0, count($combos), '?')) . ")";
            $params = array_merge($params, $combos);
        }
        $live = $pdo->prepare("SELECT b.booking_reference FROM bookings b
            WHERE b.status IN ('pending', 'tentative', 'confirmed', 'checked-in')
              AND NOT (b.status = 'tentative' AND b.tentative_expires_at IS NOT NULL AND b.tentative_expires_at < NOW())
              AND (b.status = 'checked-in' OR " . rh_effective_checkout_sql('b') . " >= CURDATE())
              AND ($heldBy) ORDER BY b.check_in_date ASC LIMIT 6");
        $live->execute($params);
        $refs = $live->fetchAll(PDO::FETCH_COLUMN);
        if ($refs) {
            throw new RuntimeException($label . ' has ' . count($refs) . (count($refs) >= 6 ? '+' : '') . ' live booking(s) (' . implode(', ', array_slice($refs, 0, 5))
                . '). Move or cancel them first, then delete the room.');
        }

        // History: anything that makes the room part of the records.
        $comboUsed = 0;
        foreach ($combos as $cid) {
            if (rh_combination_booking_count($pdo, $cid) > 0) {
                $comboUsed++;
            }
        }
        $hasHistory = $comboUsed > 0
            || rh_safe_count($pdo, "SELECT COUNT(*) FROM bookings WHERE individual_room_id = ?", [$roomId]) > 0
            || rh_safe_count($pdo, "SELECT COUNT(*) FROM booking_rooms WHERE individual_room_id = ?", [$roomId]) > 0
            || rh_safe_count($pdo, "SELECT COUNT(*) FROM stock_orders WHERE individual_room_id = ?", [$roomId]) > 0
            || rh_safe_count($pdo, "SELECT COUNT(*) FROM housekeeping_assignments WHERE individual_room_id = ? AND status = 'completed'", [$roomId]) > 0
            || rh_safe_count($pdo, "SELECT COUNT(*) FROM room_maintenance_schedules WHERE individual_room_id = ? AND status IN ('completed', 'cancelled')", [$roomId]) > 0;

        // Open housekeeping tasks go either way (a snapshot is kept in the system log: deleting a task
        // cascades its own audit rows).
        try {
            $ht = $pdo->prepare("SELECT * FROM housekeeping_assignments WHERE individual_room_id = ? AND status IN ('pending', 'in_progress', 'blocked')");
            $ht->execute([$roomId]);
            foreach ($ht->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $snapshots[] = ['housekeeping_task' => $row];
            }
            $pdo->prepare("DELETE FROM housekeeping_assignments WHERE individual_room_id = ? AND status IN ('pending', 'in_progress', 'blocked')")->execute([$roomId]);
            rh_room_clear_stale_hk_flag($pdo, $roomId);
        } catch (PDOException $e) {
            // table may not exist on an older install
        }

        if ($hasHistory) {
            // Keep the record; stop selling it; stop its open maintenance.
            $pdo->prepare("UPDATE individual_rooms SET is_active = 0 WHERE id = ?")->execute([$roomId]);
            if ($combos) {
                $pdo->prepare("UPDATE room_combinations SET is_active = 0 WHERE room_a_id = ? OR room_b_id = ?")->execute([$roomId, $roomId]);
            }
            try {
                $pdo->prepare("UPDATE room_maintenance_schedules SET status = 'cancelled' WHERE individual_room_id = ? AND status IN ('planned', 'in_progress', '')")->execute([$roomId]);
            } catch (PDOException $e) {
            }
            $res['mode'] = 'deactivated';
        } else {
            try {
                $ms = $pdo->prepare("SELECT * FROM room_maintenance_schedules WHERE individual_room_id = ?");
                $ms->execute([$roomId]);
                foreach ($ms->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $snapshots[] = ['maintenance_schedule' => $row];
                }
                $pdo->prepare("DELETE FROM room_maintenance_schedules WHERE individual_room_id = ?")->execute([$roomId]);
            } catch (PDOException $e) {
            }
            if (bookingAvailabilityTableExists('room_maintenance_blocks')) {
                $pdo->prepare("DELETE FROM room_maintenance_blocks WHERE individual_room_id = ?")->execute([$roomId]);
            }
            $pdo->prepare("DELETE FROM individual_room_blocked_dates WHERE individual_room_id = ?")->execute([$roomId]);
            $pdo->prepare("DELETE FROM individual_room_amenities WHERE individual_room_id = ?")->execute([$roomId]);
            $ps = $pdo->prepare("SELECT image_path FROM individual_room_photos WHERE individual_room_id = ?");
            $ps->execute([$roomId]);
            $photos = $ps->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare("DELETE FROM individual_room_photos WHERE individual_room_id = ?")->execute([$roomId]);
            if ($combos) {
                $pdo->prepare("DELETE FROM room_combinations WHERE room_a_id = ? OR room_b_id = ?")->execute([$roomId, $roomId]);
            }
            $pdo->prepare("DELETE FROM individual_rooms WHERE id = ?")->execute([$roomId]);
            $res['mode'] = 'deleted';
        }
        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $res['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'The room could not be deleted. Nothing was changed.';
        if (!($e instanceof RuntimeException)) {
            error_log('rh_delete_individual_room failed for room ' . $roomId . ': ' . $e->getMessage());
            $res['code'] = 500;
        }
        return $res;
    }

    if ($photos) {
        rh_unlink_project_media($pdo, $photos);
    }
    if (function_exists('rh_log_event')) {
        rh_log_event('rooms', 'warning', $res['mode'] === 'deleted' ? 'Individual room deleted' : 'Individual room deactivated (has history)',
            ['room_id' => $roomId, 'room_number' => $res['room_number'], 'by' => $userId, 'closed_tasks' => $snapshots]);
    }
    $res['success'] = true;
    return $res;
}

/**
 * Delete a room type (rooms row) - the ONE implementation behind admin/room-management.php and api/room-types.php.
 * BLOCKED while individual rooms, joined-room combinations, bookings or guest reviews (history) still use it.
 * Otherwise, in one transaction: its gallery rows, blocked_dates and room_blocked_dates go with it, and the
 * image files are removed afterwards (only ones nothing else uses).
 *
 * @return array{success:bool,error:string,code:int,name:string}
 */
function rh_delete_room_type(PDO $pdo, int $roomTypeId): array
{
    $res = ['success' => false, 'error' => '', 'code' => 400, 'name' => ''];
    $ownTx = !$pdo->inTransaction();
    $files = [];
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $lock = $pdo->prepare("SELECT id, name, image_url FROM rooms WHERE id = ? FOR UPDATE");
        $lock->execute([$roomTypeId]);
        $rt = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$rt) {
            $res['code'] = 404;
            throw new RuntimeException('Room type not found');
        }
        $res['name'] = (string)$rt['name'];

        $n = rh_safe_count($pdo, "SELECT COUNT(*) FROM individual_rooms WHERE room_type_id = ?", [$roomTypeId]);
        if ($n > 0) {
            throw new RuntimeException("Cannot delete room type with {$n} individual rooms. Please delete or reassign rooms first.");
        }
        $n = rh_safe_count($pdo, "SELECT COUNT(*) FROM room_combinations WHERE combined_room_type_id = ?", [$roomTypeId]);
        if ($n > 0) {
            throw new RuntimeException("Cannot delete room type that is the type of {$n} joined-room combination(s). Remove them in Individual Rooms first.");
        }
        $n = rh_safe_count($pdo, "SELECT COUNT(*) FROM bookings b LEFT JOIN individual_rooms ir ON ir.id = b.individual_room_id WHERE b.room_id = ? OR ir.room_type_id = ?", [$roomTypeId, $roomTypeId]);
        if ($n > 0) {
            throw new RuntimeException("This room has booking history ({$n} booking" . ($n === 1 ? '' : 's') . ") and cannot be deleted. Deactivate it instead.");
        }
        $n = rh_safe_count($pdo, "SELECT COUNT(*) FROM reviews WHERE room_id = ?", [$roomTypeId]);
        if ($n > 0) {
            throw new RuntimeException("This room has {$n} guest review" . ($n === 1 ? '' : 's') . ", which are kept as history, so it cannot be deleted. Deactivate it instead.");
        }

        $files[] = (string)($rt['image_url'] ?? '');
        try {
            $g = $pdo->prepare("SELECT image_url FROM gallery WHERE room_id = ?");
            $g->execute([$roomTypeId]);
            foreach ($g->fetchAll(PDO::FETCH_COLUMN) as $f) {
                $files[] = (string)$f;
            }
        } catch (PDOException $e) {
        }
        foreach (['gallery', 'blocked_dates', 'room_blocked_dates'] as $t) {
            try {
                $pdo->prepare("DELETE FROM `$t` WHERE room_id = ?")->execute([$roomTypeId]);
            } catch (PDOException $e) {
                // optional table on older installs
            }
        }
        $pdo->prepare("DELETE FROM rooms WHERE id = ?")->execute([$roomTypeId]);
        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof RuntimeException) {
            $res['error'] = $e->getMessage();
        } else {
            $res['error'] = 'The room type could not be deleted because other records still use it. Deactivate it instead.';
            $res['code'] = 500;
            error_log('rh_delete_room_type failed for ' . $roomTypeId . ': ' . $e->getMessage());
        }
        return $res;
    }

    rh_unlink_project_media($pdo, $files);
    if (function_exists('rh_log_event')) {
        rh_log_event('rooms', 'warning', 'Room type deleted', ['room_type_id' => $roomTypeId, 'name' => $res['name']]);
    }
    $res['success'] = true;
    return $res;
}

/**
 * Deleting a housekeeping / maintenance task cascades away its own audit rows (their FK is ON DELETE
 * CASCADE), so write a snapshot of the task to the system event log BEFORE the DELETE. Never throws.
 * $kind: 'housekeeping' | 'maintenance'.
 */
function rh_log_task_snapshot_before_delete(PDO $pdo, string $kind, int $taskId, ?int $userId = null, ?string $userName = null): void
{
    try {
        $table = $kind === 'maintenance' ? 'room_maintenance_schedules' : 'housekeeping_assignments';
        $st = $pdo->prepare("SELECT * FROM `$table` WHERE id = ?");
        $st->execute([$taskId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        if (!function_exists('rh_log_event') && is_file(__DIR__ . '/../includes/system-logger.php')) {
            require_once __DIR__ . '/../includes/system-logger.php';
        }
        if (function_exists('rh_log_event')) {
            rh_log_event($kind, 'warning', ucfirst($kind) . ' task #' . $taskId . ' deleted (snapshot before delete)',
                ['task' => $row, 'deleted_by_id' => $userId, 'deleted_by' => $userName]);
        }
    } catch (Throwable $e) {
        error_log('rh_log_task_snapshot_before_delete failed: ' . $e->getMessage());
    }
}

/** Reference of an open ('placed') order on a booking, or null. Used to block "undo check-in". */
function rh_booking_open_order_ref(PDO $pdo, int $bookingId): ?string
{
    $st = $pdo->prepare("SELECT reference FROM stock_orders WHERE booking_id = ? AND status = 'placed' ORDER BY id ASC LIMIT 1");
    $st->execute([$bookingId]);
    $ref = $st->fetchColumn();
    return $ref === false ? null : (string)$ref;
}
/**
 * Block input normalisers. A block is one NIGHT: blocking 2026-10-05 stops a stay that
 * sleeps on the night of 5 Oct, but a guest checking out on the 5th is unaffected.
 */
function rh_normalize_block_date(string $date): ?string
{
    $date = trim($date);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return null;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $date);
    return ($dt && $dt->format('Y-m-d') === $date) ? $date : null;
}

function rh_normalize_block_type(?string $type): string
{
    return in_array((string)$type, ['manual', 'maintenance', 'event', 'full'], true) ? (string)$type : 'manual';
}

function rh_normalize_block_reason(?string $reason): ?string
{
    if ($reason === null) {
        return null;
    }
    $reason = trim(strip_tags($reason));
    if ($reason === '') {
        return null;
    }
    return function_exists('mb_substr') ? mb_substr($reason, 0, 255) : substr($reason, 0, 255);
}

/**
 * Expand an inclusive date range into the list of blocked nights (first night .. last night).
 * Returns [] for an invalid or reversed range, capped at 366 nights.
 */
function rh_block_dates_in_range(string $firstNight, string $lastNight): array
{
    $a = rh_normalize_block_date($firstNight);
    $b = rh_normalize_block_date($lastNight);
    if ($a === null || $b === null || $b < $a) {
        return [];
    }
    $dates = [];
    for ($d = new DateTime($a), $e = new DateTime($b); $d <= $e && count($dates) < 366; $d->modify('+1 day')) {
        $dates[] = $d->format('Y-m-d');
    }
    return $dates;
}

/**
 * Existing active bookings that already sleep in a room (or room type) on any of the
 * given blocked nights. Blocking never cancels or moves a booking; staff use this list to
 * warn that those stays still need to be moved or honoured.
 *
 * @param int|null $roomTypeId       Room type (null = every type, for a global block)
 * @param int|null $individualRoomId Specific room (takes precedence over the type)
 * @param array    $dates            Blocked nights (Y-m-d)
 * @return array<int,array{id:int,booking_reference:string,guest_name:string,check_in_date:string,check_out_date:string,status:string}>
 */
function getBookingsOverlappingBlockDates(?int $roomTypeId, ?int $individualRoomId, array $dates): array
{
    global $pdo;

    $nights = [];
    foreach ($dates as $d) {
        $n = rh_normalize_block_date((string)$d);
        if ($n !== null) {
            $nights[$n] = true;
        }
    }
    if (empty($nights)) {
        return [];
    }
    ksort($nights);
    $first = array_key_first($nights);
    $last = array_key_last($nights);
    $lastEx = (new DateTime($last))->modify('+1 day')->format('Y-m-d');

    $statuses = getBookingStatusesThatBlockAvailability(true);
    $ph = implode(',', array_fill(0, count($statuses), '?'));
    $effCo = rh_effective_checkout_sql('b');
    $where = "b.status IN ($ph) AND NOT (b.status = 'tentative' AND b.tentative_expires_at IS NOT NULL AND b.tentative_expires_at < NOW()) AND b.check_in_date < ? AND {$effCo} > ?";
    $params = array_merge($statuses, [$lastEx, $first]);

    if ($individualRoomId !== null) {
        $sql = "SELECT DISTINCT b.id, b.booking_reference, b.guest_name, b.check_in_date, {$effCo} AS check_out_date, b.status
                FROM bookings b
                WHERE $where AND (b.individual_room_id = ? OR EXISTS (
                    SELECT 1 FROM booking_rooms br WHERE br.booking_id = b.id AND br.individual_room_id = ? AND br.released_at IS NULL))";
        $params[] = $individualRoomId;
        $params[] = $individualRoomId;
    } elseif ($roomTypeId !== null) {
        // Bookings of the type, plus joined-room bookings whose pair uses rooms of this type
        // (a room-type block also stops those pairs).
        $sql = "SELECT DISTINCT b.id, b.booking_reference, b.guest_name, b.check_in_date, {$effCo} AS check_out_date, b.status
                FROM bookings b WHERE $where AND (b.room_id = ? OR EXISTS (
                    SELECT 1 FROM booking_rooms br JOIN individual_rooms irx ON irx.id = br.individual_room_id
                    WHERE br.booking_id = b.id AND br.released_at IS NULL AND irx.room_type_id = ?))";
        $params[] = $roomTypeId;
        $params[] = $roomTypeId;
    } else {
        $sql = "SELECT b.id, b.booking_reference, b.guest_name, b.check_in_date, {$effCo} AS check_out_date, b.status
                FROM bookings b WHERE $where";
    }

    try {
        $st = $pdo->prepare($sql . ' ORDER BY b.check_in_date ASC');
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('getBookingsOverlappingBlockDates warning: ' . $e->getMessage());
        return [];
    }

    // Keep only stays that actually sleep on one of the blocked nights.
    $hits = [];
    foreach ($rows as $row) {
        $ci = substr((string)$row['check_in_date'], 0, 10);
        $co = substr((string)$row['check_out_date'], 0, 10);
        foreach (array_keys($nights) as $n) {
            if ($n >= $ci && $n < $co) {
                $hits[] = $row;
                break;
            }
        }
    }
    return $hits;
}

/**
 * Re-validate a booking's assigned room(s) against NEW dates (date change / extend stay /
 * edit). Call inside the caller's transaction after taking its own booking lock; each
 * assigned room is row-locked (ordered by id) and re-checked, ignoring the booking itself.
 *
 * @return array{ok:bool,conflicts:array<int,array{individual_room_id:int,room_number:string,error:string}>}
 */
function revalidateBookingRoomAssignment(int $bookingId, string $newCheckIn, string $newCheckOut): array
{
    global $pdo;

    $out = ['ok' => true, 'conflicts' => []];
    $roomIds = getBookingRoomIds($bookingId);
    if (empty($roomIds)) {
        return $out;
    }
    sort($roomIds);
    $ph = implode(',', array_fill(0, count($roomIds), '?'));
    $pdo->prepare("SELECT id FROM individual_rooms WHERE id IN ($ph) FOR UPDATE")->execute($roomIds);

    foreach ($roomIds as $rid) {
        $check = checkIndividualRoomAvailability($rid, $newCheckIn, $newCheckOut, $bookingId);
        $error = '';
        if (empty($check['available'])) {
            $error = (string)($check['error'] ?? 'Room unavailable for the new dates');
        } else {
            $locked = rh_individual_room_locked_conflict($rid, $newCheckIn, $newCheckOut, $bookingId);
            if ($locked !== null) {
                $error = 'Room is held by booking ' . $locked . ' on the new dates';
            }
        }
        if ($error !== '') {
            $out['ok'] = false;
            $out['conflicts'][] = [
                'individual_room_id' => $rid,
                'room_number' => (string)($check['individual_room']['room_number'] ?? $rid),
                'error' => $error,
            ];
        }
    }
    return $out;
}

/**
 * Block a specific date for a room type or all rooms
 * Returns true on success, false on failure
 *
 * @param int|null $room_id Room type ID (null for all rooms)
 * @param string $block_date Date to block (Y-m-d format)
 * @param string $block_type Type of block (manual, maintenance, event, full)
 * @param string|null $reason Optional reason for the block
 * @param int|null $created_by Admin user ID who created the block
 * @return bool True on success, false on failure
 */
function blockRoomDate(?int $room_id, string $block_date, string $block_type = 'manual', ?string $reason = null, ?int $created_by = null)
{
    global $pdo;

    $block_date = rh_normalize_block_date($block_date);
    if ($block_date === null) {
        return false;
    }
    $block_type = rh_normalize_block_type($block_type);
    $reason = rh_normalize_block_reason($reason);

    try {
        // Check if date is already blocked
        $check_sql = "
            SELECT id FROM blocked_dates
            WHERE room_id " . ($room_id === null ? "IS NULL" : "= ?") . "
            AND block_date = ?
        ";
        $check_params = $room_id === null ? [$block_date] : [$room_id, $block_date];

        $check_stmt = $pdo->prepare($check_sql);
        $check_stmt->execute($check_params);

        if ($check_stmt->fetch()) {
            // Date already blocked, update instead
            $update_sql = "
                UPDATE blocked_dates
                SET block_type = ?, reason = ?, blocked_by = ?
                WHERE room_id " . ($room_id === null ? "IS NULL" : "= ?") . "
                AND block_date = ?
            ";
            $update_params = [$block_type, $reason, $created_by];
            if ($room_id !== null) {
                $update_params[] = $room_id;
            }
            $update_params[] = $block_date;

            $update_stmt = $pdo->prepare($update_sql);
            return $update_stmt->execute($update_params);
        }

        // Insert new blocked date
        $sql = "
            INSERT INTO blocked_dates (room_id, block_date, block_type, reason, blocked_by)
            VALUES (?, ?, ?, ?, ?)
        ";
        $stmt = $pdo->prepare($sql);
        return $stmt->execute([$room_id, $block_date, $block_type, $reason, $created_by]);
    } catch (PDOException $e) {
        error_log("Error blocking room date: " . $e->getMessage());
        return false;
    }
}

/**
 * Unblock a specific date for a room type or all rooms
 * Returns true on success, false on failure
 *
 * @param int|null $room_id Room type ID (null for all rooms)
 * @param string $block_date Date to unblock (Y-m-d format)
 * @return bool True on success, false on failure
 */
function unblockRoomDate(?int $room_id, string $block_date)
{
    global $pdo;

    try {
        $sql = "
            DELETE FROM blocked_dates
            WHERE room_id " . ($room_id === null ? "IS NULL" : "= ?") . "
            AND block_date = ?
        ";
        $params = $room_id === null ? [$block_date] : [$room_id, $block_date];

        $stmt = $pdo->prepare($sql);
        return $stmt->execute($params);
    } catch (PDOException $e) {
        error_log("Error unblocking room date: " . $e->getMessage());
        return false;
    }
}

/**
 * Block multiple dates for a room type or all rooms
 * Returns number of dates blocked
 *
 * @param int|null $room_id Room type ID (null for all rooms)
 * @param array $dates Array of dates to block (Y-m-d format)
 * @param string $block_type Type of block (manual, maintenance, event, full)
 * @param string|null $reason Optional reason for the blocks
 * @param int|null $created_by Admin user ID who created the blocks
 * @return int Number of dates successfully blocked
 */
function blockRoomDates(?int $room_id, array $dates, string $block_type = 'manual', ?string $reason = null, ?int $created_by = null)
{
    $blocked_count = 0;

    foreach ($dates as $date) {
        if (blockRoomDate($room_id, $date, $block_type, $reason, $created_by)) {
            $blocked_count++;
        }
    }

    return $blocked_count;
}

/**
 * Unblock multiple dates for a room type or all rooms
 * Returns number of dates unblocked
 *
 * @param int|null $room_id Room type ID (null for all rooms)
 * @param array $dates Array of dates to unblock (Y-m-d format)
 * @return int Number of dates successfully unblocked
 */
function unblockRoomDates(?int $room_id, array $dates)
{
    $unblocked_count = 0;

    foreach ($dates as $date) {
        if (unblockRoomDate($room_id, $date)) {
            $unblocked_count++;
        }
    }

    return $unblocked_count;
}

/**
 * Block a specific date for an individual room
 * Returns true on success, false on failure
 *
 * @param int $individual_room_id Individual room ID
 * @param string $block_date Date to block (Y-m-d format)
 * @param string $block_type Type of block (manual, maintenance, event, full)
 * @param string|null $reason Optional reason for the block
 * @param int|null $created_by Admin user ID who created the block
 * @return bool True on success, false on failure
 */
function blockIndividualRoomDate(int $individual_room_id, string $block_date, string $block_type = 'manual', ?string $reason = null, ?int $created_by = null)
{
    global $pdo;

    $block_date = rh_normalize_block_date($block_date);
    if ($block_date === null) {
        return false;
    }
    $block_type = rh_normalize_block_type($block_type);
    $reason = rh_normalize_block_reason($reason);

    try {
        // The room must exist (and be active) - the FK would reject an unknown id anyway,
        // but this gives callers a clean false instead of a logged SQL error.
        $exists = $pdo->prepare("SELECT 1 FROM individual_rooms WHERE id = ? AND is_active = 1");
        $exists->execute([$individual_room_id]);
        if (!$exists->fetchColumn()) {
            return false;
        }

        // Check if date is already blocked
        $check_sql = "
            SELECT id FROM individual_room_blocked_dates
            WHERE individual_room_id = ? AND block_date = ?
        ";
        $check_stmt = $pdo->prepare($check_sql);
        $check_stmt->execute([$individual_room_id, $block_date]);

        if ($check_stmt->fetch()) {
            // Date already blocked, update instead
            $update_sql = "
                UPDATE individual_room_blocked_dates
                SET block_type = ?, reason = ?, blocked_by = ?
                WHERE individual_room_id = ? AND block_date = ?
            ";
            $update_stmt = $pdo->prepare($update_sql);
            return $update_stmt->execute([$block_type, $reason, $created_by, $individual_room_id, $block_date]);
        }

        // Insert new blocked date
        $sql = "
            INSERT INTO individual_room_blocked_dates (individual_room_id, block_date, block_type, reason, blocked_by)
            VALUES (?, ?, ?, ?, ?)
        ";
        $stmt = $pdo->prepare($sql);
        return $stmt->execute([$individual_room_id, $block_date, $block_type, $reason, $created_by]);
    } catch (PDOException $e) {
        error_log("Error blocking individual room date: " . $e->getMessage());
        return false;
    }
}

/**
 * Unblock a specific date for an individual room
 * Returns true on success, false on failure
 *
 * @param int $individual_room_id Individual room ID
 * @param string $block_date Date to unblock (Y-m-d format)
 * @return bool True on success, false on failure
 */
function unblockIndividualRoomDate(int $individual_room_id, string $block_date)
{
    global $pdo;

    try {
        $sql = "
            DELETE FROM individual_room_blocked_dates
            WHERE individual_room_id = ? AND block_date = ?
        ";
        $stmt = $pdo->prepare($sql);
        return $stmt->execute([$individual_room_id, $block_date]);
    } catch (PDOException $e) {
        error_log("Error unblocking individual room date: " . $e->getMessage());
        return false;
    }
}

/**
 * Block multiple dates for an individual room
 * Returns number of dates blocked
 *
 * @param int $individual_room_id Individual room ID
 * @param array $dates Array of dates to block (Y-m-d format)
 * @param string $block_type Type of block (manual, maintenance, event, full)
 * @param string|null $reason Optional reason for the blocks
 * @param int|null $created_by Admin user ID who created the blocks
 * @return int Number of dates successfully blocked
 */
function blockIndividualRoomDates(int $individual_room_id, array $dates, string $block_type = 'manual', ?string $reason = null, ?int $created_by = null)
{
    $blocked_count = 0;

    foreach ($dates as $date) {
        if (blockIndividualRoomDate($individual_room_id, $date, $block_type, $reason, $created_by)) {
            $blocked_count++;
        }
    }

    return $blocked_count;
}

/**
 * Unblock multiple dates for an individual room
 * Returns number of dates unblocked
 *
 * @param int $individual_room_id Individual room ID
 * @param array $dates Array of dates to unblock (Y-m-d format)
 * @return int Number of dates successfully unblocked
 */
function unblockIndividualRoomDates(int $individual_room_id, array $dates)
{
    $unblocked_count = 0;

    foreach ($dates as $date) {
        if (unblockIndividualRoomDate($individual_room_id, $date)) {
            $unblocked_count++;
        }
    }

    return $unblocked_count;
}

/**
 * ============================================
 * TENTATIVE BOOKING SYSTEM HELPER FUNCTIONS
 * ============================================
 */

/**
 * Convert a tentative booking to a standard booking
 * Returns true on success, false on failure
 */
function convertTentativeBooking(int $booking_id, ?int $admin_user_id = null)
{
    global $pdo;

    try {
        // Start transaction
        $pdo->beginTransaction();

        // Get current booking details
        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ? AND status = 'tentative'");
        $stmt->execute([$booking_id]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$booking) {
            $pdo->rollBack();
            return false;
        }

        // Update booking status to pending
        $update_stmt = $pdo->prepare("
            UPDATE bookings
            SET status = 'pending',
                is_tentative = 0,
                tentative_expires_at = NULL,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        $update_stmt->execute([$booking_id]);

        // Log the action
        logTentativeBookingAction($booking_id, 'converted', [
            'converted_by' => $admin_user_id,
            'previous_status' => 'tentative',
            'new_status' => 'pending',
            'previous_is_tentative' => 1,
            'new_is_tentative' => 0
        ]);

        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error converting tentative booking: " . $e->getMessage());
        return false;
    }
}

/**
 * Cancel a tentative booking
 * Returns true on success, false on failure
 */
function cancelTentativeBooking(int $booking_id, ?int $admin_user_id = null, ?string $reason = null)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("SELECT status FROM bookings WHERE id = ?");
        $stmt->execute([$booking_id]);
        if ((string)$stmt->fetchColumn() !== 'tentative') {
            return false;
        }

        // Settle through the shared cancellation path (status, room release, bill
        // treatment and any refund in one transaction, per the active cancellation mode).
        $res = cancelRoomBookingSettled($pdo, $booking_id, (int)($admin_user_id ?? 0), (string)($reason ?? ''));
        if (empty($res['success'])) {
            return false;
        }

        logTentativeBookingAction($booking_id, 'cancelled', [
            'cancelled_by' => $admin_user_id,
            'previous_status' => 'tentative',
            'new_status' => 'cancelled',
            'reason' => $reason
        ]);
        return true;
    } catch (Throwable $e) {
        error_log("Error cancelling tentative booking: " . $e->getMessage());
        return false;
    }
}

/**
 * Get tentative bookings with optional filters
 * Returns array of tentative bookings
 */
function getTentativeBookings(array $filters = [])
{
    global $pdo;

    try {
        $sql = "
            SELECT
                b.*,
                r.name as room_name,
                r.price_per_night,
                au.username as admin_username
            FROM bookings b
            LEFT JOIN rooms r ON b.room_id = r.id
            LEFT JOIN admin_users au ON b.updated_by = au.id
            WHERE b.is_tentative = 1
        ";
        $params = [];

        // Filter by status
        if (!empty($filters['status'])) {
            $sql .= " AND b.status = ?";
            $params[] = $filters['status'];
        }

        // Filter by room
        if (!empty($filters['room_id'])) {
            $sql .= " AND b.room_id = ?";
            $params[] = $filters['room_id'];
        }

        // Filter by expiration status
        if (!empty($filters['expiration_status'])) {
            $now = date('Y-m-d H:i:s');
            if ($filters['expiration_status'] === 'expired') {
                $sql .= " AND b.tentative_expires_at < ?";
                $params[] = $now;
            } elseif ($filters['expiration_status'] === 'active') {
                $sql .= " AND b.tentative_expires_at >= ?";
                $params[] = $now;
            }
        }

        // Filter by date range
        if (!empty($filters['date_from'])) {
            $sql .= " AND b.created_at >= ?";
            $params[] = $filters['date_from'] . ' 00:00:00';
        }

        if (!empty($filters['date_to'])) {
            $sql .= " AND b.created_at <= ?";
            $params[] = $filters['date_to'] . ' 23:59:59';
        }

        // Search by guest name or email
        if (!empty($filters['search'])) {
            $sql .= " AND (b.guest_name LIKE ? OR b.guest_email LIKE ? OR b.booking_reference LIKE ?)";
            $search_term = '%' . $filters['search'] . '%';
            $params[] = $search_term;
            $params[] = $search_term;
            $params[] = $search_term;
        }

        $sql .= " ORDER BY b.created_at DESC";

        // Limit results
        if (!empty($filters['limit'])) {
            $sql .= " LIMIT ?";
            $params[] = (int)$filters['limit'];
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $bookings;
    } catch (PDOException $e) {
        error_log("Error fetching tentative bookings: " . $e->getMessage());
        return [];
    }
}

/**
 * Get bookings expiring within X hours
 * Returns array of bookings expiring soon
 */
function getExpiringTentativeBookings(int $hours = 24)
{
    global $pdo;

    try {
        $now = date('Y-m-d H:i:s');
        $cutoff = date('Y-m-d H:i:s', strtotime("+{$hours} hours"));

        $stmt = $pdo->prepare("
            SELECT
                b.*,
                r.name as room_name,
                TIMESTAMPDIFF(HOUR, NOW(), b.tentative_expires_at) as hours_until_expiration
            FROM bookings b
            LEFT JOIN rooms r ON b.room_id = r.id
            WHERE b.is_tentative = 1
            AND b.status = 'tentative'
            AND b.tentative_expires_at >= ?
            AND b.tentative_expires_at <= ?
            ORDER BY b.tentative_expires_at ASC
        ");
        $stmt->execute([$now, $cutoff]);
        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $bookings;
    } catch (PDOException $e) {
        error_log("Error fetching expiring tentative bookings: " . $e->getMessage());
        return [];
    }
}

/**
 * Get expired tentative bookings
 * Returns array of expired bookings
 */
function getExpiredTentativeBookings()
{
    global $pdo;

    try {
        $now = date('Y-m-d H:i:s');

        $stmt = $pdo->prepare("
            SELECT
                b.*,
                r.name as room_name,
                TIMESTAMPDIFF(HOUR, b.tentative_expires_at, NOW()) as hours_since_expiration
            FROM bookings b
            LEFT JOIN rooms r ON b.room_id = r.id
            WHERE b.is_tentative = 1
            AND b.status = 'tentative'
            AND b.tentative_expires_at < ?
            ORDER BY b.tentative_expires_at ASC
        ");
        $stmt->execute([$now]);
        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $bookings;
    } catch (PDOException $e) {
        error_log("Error fetching expired tentative bookings: " . $e->getMessage());
        return [];
    }
}

/**
 * Mark a tentative booking as expired
 * Returns true on success, false on failure
 */
function markTentativeBookingExpired(int $booking_id)
{
    global $pdo;

    try {
        // Start transaction
        $pdo->beginTransaction();

        // Get current booking details
        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ? AND status = 'tentative'");
        $stmt->execute([$booking_id]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$booking) {
            $pdo->rollBack();
            return false;
        }

        // Update booking status to expired; clear is_tentative flag so badge counts stay accurate
        $update_stmt = $pdo->prepare("
            UPDATE bookings
            SET status = 'expired',
                is_tentative = 0,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        $update_stmt->execute([$booking_id]);

        // A lapsed hold must not keep a room or an open quotation (a tentative booking has no orders).
        rh_release_booking_holds($pdo, $booking_id, 0, 'tentative hold expired');
        // Group no-show / expiry charge (savepoint inside this transaction; Off = nothing runs; never throws).
        if (rh_group_noshow_charge_mode() !== '') {
            rh_group_noshow_fee_apply($pdo, (int)$booking_id, 'expired');
        }
        // The stored balance follows the new status (an expired hold without the charge owes nothing).
        recalculateBookingFinancials((int)$booking_id);

        // Log the action
        logTentativeBookingAction($booking_id, 'expired', [
            'previous_status' => 'tentative',
            'new_status' => 'expired',
            'expired_at' => date('Y-m-d H:i:s')
        ]);

        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error marking tentative booking as expired: " . $e->getMessage());
        return false;
    }
}

/**
 * Log an action for a tentative booking
 * Returns true on success, false on failure
 */
function logTentativeBookingAction(int $booking_id, string $action, array $details = [])
{
    global $pdo;

    try {
        // Check if tentative_booking_log table exists
        $table_exists = $pdo->query("SHOW TABLES LIKE 'tentative_booking_log'")->rowCount() > 0;

        if (!$table_exists) {
            // Table doesn't exist, skip logging
            return true;
        }

        $stmt = $pdo->prepare("
            INSERT INTO tentative_booking_log (booking_id, action, performed_by, action_reason)
            VALUES (?, ?, NULL, ?)
        ");
        $stmt->execute([$booking_id, $action, !empty($details) ? json_encode($details) : null]);

        return true;
    } catch (PDOException $e) {
        error_log("Error logging tentative booking action: " . $e->getMessage());
        return false;
    }
}

/**
 * Get tentative booking statistics
 * Returns array with statistics
 */
function getTentativeBookingStatistics()
{
    global $pdo;

    try {
        $now = date('Y-m-d H:i:s');
        $reminder_cutoff = date('Y-m-d H:i:s', strtotime("+24 hours"));

        // Get total tentative bookings
        $stmt = $pdo->query("
            SELECT COUNT(*) as total
            FROM bookings
            WHERE is_tentative = 1
            AND status = 'tentative'
        ");
        $total = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

        // Get expiring soon (within 24 hours)
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as expiring_soon
            FROM bookings
            WHERE is_tentative = 1
            AND status = 'tentative'
            AND tentative_expires_at >= ?
            AND tentative_expires_at <= ?
        ");
        $stmt->execute([$now, $reminder_cutoff]);
        $expiring_soon = $stmt->fetch(PDO::FETCH_ASSOC)['expiring_soon'];

        // Get expired
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as expired
            FROM bookings
            WHERE is_tentative = 1
            AND status = 'tentative'
            AND tentative_expires_at < ?
        ");
        $stmt->execute([$now]);
        $expired = $stmt->fetch(PDO::FETCH_ASSOC)['expired'];

        // Get converted (standard bookings that were tentative)
        $stmt = $pdo->query("
            SELECT COUNT(*) as converted
            FROM bookings
            WHERE is_tentative = 0
            AND status IN ('pending', 'confirmed', 'checked-in', 'checked-out')
            AND tentative_expires_at IS NOT NULL
        ");
        $converted = $stmt->fetch(PDO::FETCH_ASSOC)['converted'];

        return [
            'total' => (int)$total,
            'expiring_soon' => (int)$expiring_soon,
            'expired' => (int)$expired,
            'converted' => (int)$converted,
            'active' => (int)($total - $expired)
        ];
    } catch (PDOException $e) {
        error_log("Error fetching tentative booking statistics: " . $e->getMessage());
        return [
            'total' => 0,
            'expiring_soon' => 0,
            'expired' => 0,
            'converted' => 0,
            'active' => 0
        ];
    }
}

/**
 * Check if a booking can be converted (is tentative and not expired)
 * Returns array with status and message
 */
function canConvertTentativeBooking(int $booking_id)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ?");
        $stmt->execute([$booking_id]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$booking) {
            return [
                'can_convert' => false,
                'reason' => 'Booking not found'
            ];
        }

        if ($booking['is_tentative'] != 1) {
            return [
                'can_convert' => false,
                'reason' => 'This is not a tentative booking'
            ];
        }

        if ($booking['status'] === 'expired') {
            return [
                'can_convert' => false,
                'reason' => 'This booking has expired'
            ];
        }

        if ($booking['status'] === 'cancelled') {
            return [
                'can_convert' => false,
                'reason' => 'This booking has been cancelled'
            ];
        }

        if ($booking['status'] !== 'tentative') {
            return [
                'can_convert' => false,
                'reason' => 'Booking has already been converted'
            ];
        }

        // Check if expired
        if ($booking['tentative_expires_at'] && $booking['tentative_expires_at'] < date('Y-m-d H:i:s')) {
            return [
                'can_convert' => false,
                'reason' => 'This booking has expired'
            ];
        }

        return [
            'can_convert' => true,
            'expires_at' => $booking['tentative_expires_at']
        ];
    } catch (PDOException $e) {
        error_log("Error checking if booking can be converted: " . $e->getMessage());
        return [
            'can_convert' => false,
            'reason' => 'Database error'
        ];
    }
}

/**
 * ============================================================================
 * INDIVIDUAL ROOM MANAGEMENT FUNCTIONS
 * ============================================================================
 */

/**
 * Get available individual rooms for a room type and date range
 *
 * Single source of truth: every room goes through checkIndividualRoomAvailability(),
 * the same function the type-level count (checkRoomAvailability) is built from, so the
 * website count and the rooms staff can actually assign cannot drift apart.
 *
 * Result is ordered best-first for auto-assignment: rooms that are ready to hand over
 * (status 'available' and housekeeping finished) before rooms still awaiting turnover,
 * then by the configured display order and natural room number.
 *
 * @param int $roomTypeId Room type ID
 * @param string $checkIn Check-in date (YYYY-MM-DD)
 * @param string $checkOut Check-out date (YYYY-MM-DD)
 * @param int $excludeBookingId Optional booking ID to exclude from conflicts
 * @param bool $requireClean Only rooms clean right now (an in-house guest moving in today)
 * @return array Available individual rooms
 */
function getAvailableIndividualRooms(int $roomTypeId, string $checkIn, string $checkOut, ?int $excludeBookingId = null, bool $requireChildrenAllowed = false, bool $requireClean = false)
{
    global $pdo;

    try {
        $sql = "
            SELECT
                ir.id,
                ir.room_number,
                ir.room_name,
                ir.floor,
                ir.status,
                ir.housekeeping_status,
                " . rh_room_open_task_sql('ir', true) . " AS has_open_hk_task,
                ir.display_order,
                ir.specific_amenities,
                ir.single_occupancy_enabled_override,
                ir.double_occupancy_enabled_override,
                ir.triple_occupancy_enabled_override,
                ir.children_allowed_override,
                ir.max_guests_override,
                r.max_guests,
                r.single_occupancy_enabled,
                r.double_occupancy_enabled,
                r.triple_occupancy_enabled,
                r.children_allowed,
                r.price_double_occupancy,
                r.price_triple_occupancy
            FROM individual_rooms ir
            JOIN rooms r ON r.id = ir.room_type_id
            WHERE ir.room_type_id = ?
            AND ir.is_active = 1
            ORDER BY ir.display_order ASC, ir.room_number ASC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$roomTypeId]);
        $rooms = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $availableRooms = [];

        foreach ($rooms as $room) {
            $roomAvailability = checkIndividualRoomAvailability((int)$room['id'], $checkIn, $checkOut, $excludeBookingId, $requireClean);
            if (empty($roomAvailability['available'])) {
                continue;
            }
            // A member room an unassigned joined-room booking still needs is not offered.
            if (rh_room_needed_for_joined((int)$room['id'], $checkIn, $checkOut, $excludeBookingId) !== null) {
                continue;
            }

            $policy = resolveOccupancyPolicy($room, $room);
            if ($requireChildrenAllowed && empty($policy['children_allowed'])) {
                continue;
            }

            $ready = ((string)$room['status'] === 'available') && empty($room['has_open_hk_task']);

            $availableRooms[] = [
                'id' => $room['id'],
                'room_number' => $room['room_number'],
                'room_name' => $room['room_name'],
                'floor' => $room['floor'],
                'status' => $room['status'],
                'housekeeping_status' => $room['housekeeping_status'],
                'ready' => $ready ? 1 : 0,
                'display_order' => (int)$room['display_order'],
                'children_allowed' => (int)$policy['children_allowed'],
                'specific_amenities' => $room['specific_amenities'] ? json_decode($room['specific_amenities'], true) : []
            ];
        }

        usort($availableRooms, function (array $a, array $b) {
            if ($a['ready'] !== $b['ready']) {
                return $b['ready'] <=> $a['ready'];
            }
            if ($a['display_order'] !== $b['display_order']) {
                return $a['display_order'] <=> $b['display_order'];
            }
            $cmp = strnatcmp((string)$a['room_number'], (string)$b['room_number']);
            return $cmp !== 0 ? $cmp : ((int)$a['id'] <=> (int)$b['id']);
        });

        return $availableRooms;
    } catch (PDOException $e) {
        error_log("Error getting available individual rooms: " . $e->getMessage());
        return [];
    }
}

/** Short staff-facing reason from a checkIndividualRoomAvailability() result. */
function rh_room_unavailable_reason(array $check): string
{
    if (!empty($check['conflicts'])) {
        $c = $check['conflicts'][0];
        return 'Booked: ' . $c['booking_reference'] . ' (' . date('j M', strtotime((string)$c['check_in_date'])) . ' - ' . date('j M', strtotime((string)$c['check_out_date'])) . ')'
            . (count($check['conflicts']) > 1 ? ' +' . (count($check['conflicts']) - 1) . ' more' : '');
    }
    if (!empty($check['blocked_dates'])) {
        return 'Blocked on ' . date('j M', strtotime((string)$check['blocked_dates'][0]['block_date']))
            . (count($check['blocked_dates']) > 1 ? ' and ' . (count($check['blocked_dates']) - 1) . ' more night(s)' : '');
    }
    if (!empty($check['maintenance'])) {
        return 'Maintenance during the stay';
    }
    return (string)($check['error'] ?? 'Unavailable');
}

/**
 * Every room (or joined-room pair) an admin could assign to a stay, each with its state, so the
 * picker shows WHY a room cannot be used instead of silently dropping it. Joined-room types
 * (active room_combinations) are assigned as pairs, never as one member room.
 *
 * Turnover (previous guest still in, or cleaning not finished) only matters for a stay that
 * starts today or earlier and never makes a room unassignable: check-in is gated on a clean room.
 * $requireClean (in-house move) makes such a room unavailable instead.
 *
 * @return array{mode:string, items:array<int,array>}
 */
function rh_room_assignment_candidates(int $roomTypeId, string $checkIn, string $checkOut, ?int $excludeBookingId = null, bool $requireClean = false): array
{
    global $pdo;

    $checkIn = substr($checkIn, 0, 10);
    $checkOut = substr($checkOut, 0, 10);
    $sameDay = $checkIn <= date('Y-m-d');
    $currentIds = $excludeBookingId ? array_map('intval', getBookingRoomIds($excludeBookingId)) : [];

    $turnover = static function (string $status, int $roomId) use ($sameDay): string {
        if (!$sameDay) {
            return '';
        }
        if ($status === 'occupied') {
            return 'Previous guest still in the room';
        }
        return rh_room_is_dirty_now($roomId) ? 'Being cleaned' : '';
    };

    try {
        if (roomTypeHasActiveCombinations($roomTypeId)) {
            $st = $pdo->prepare("
                SELECT rc.id, rc.combined_name, rc.room_a_id, rc.room_b_id,
                       a.room_number AS a_number, a.status AS a_status, a.room_type_id AS room_a_type_id,
                       b.room_number AS b_number, b.status AS b_status, b.room_type_id AS room_b_type_id
                FROM room_combinations rc
                JOIN individual_rooms a ON a.id = rc.room_a_id AND a.is_active = 1
                JOIN individual_rooms b ON b.id = rc.room_b_id AND b.is_active = 1
                WHERE rc.combined_room_type_id = ? AND rc.is_active = 1
                ORDER BY rc.combined_name ASC, a.room_number ASC, b.room_number ASC
            ");
            $st->execute([$roomTypeId]);
            $items = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $members = [
                    [(int)$c['room_a_id'], (string)$c['a_number'], (string)$c['a_status']],
                    [(int)$c['room_b_id'], (string)$c['b_number'], (string)$c['b_status']],
                ];
                if ($members[0][0] === $members[1][0]) {
                    continue;
                }
                $reason = '';
                $notes = [];
                foreach ($members as [$rid, $num, $status]) {
                    $chk = checkIndividualRoomAvailability($rid, $checkIn, $checkOut, $excludeBookingId, $requireClean && !in_array($rid, $currentIds, true));
                    if (empty($chk['available'])) {
                        $reason = 'Room ' . $num . ': ' . rh_room_unavailable_reason($chk);
                        break;
                    }
                    $t = $turnover($status, $rid);
                    if ($t !== '') {
                        $notes[] = 'Room ' . $num . ': ' . $t;
                    }
                }
                if ($reason === '' && rh_combination_member_type_blocked($c, $roomTypeId, $checkIn, $checkOut)) {
                    $reason = 'The room type of one of these rooms is blocked on these dates';
                }
                $items[] = [
                    'id' => (int)$c['id'],
                    'label' => $members[0][1] . ' + ' . $members[1][1],
                    'room_name' => (string)($c['combined_name'] ?? ''),
                    'floor' => null,
                    'available' => $reason === '',
                    'reason' => $reason,
                    'ready' => empty($notes) ? 1 : 0,
                    'turnover' => implode('; ', $notes),
                    'children_allowed' => 1,
                    'held_for_joined' => false,
                    'current' => in_array($members[0][0], $currentIds, true) && in_array($members[1][0], $currentIds, true),
                    'display_order' => 0,
                ];
            }
            usort($items, static function (array $a, array $b): int {
                return [$b['available'], $b['ready']] <=> [$a['available'], $a['ready']] ?: strnatcmp($a['label'], $b['label']);
            });
            return ['mode' => 'combinations', 'items' => $items];
        }

        $st = $pdo->prepare("
            SELECT ir.id, ir.room_number, ir.room_name, ir.floor, ir.status, ir.display_order,
                   ir.single_occupancy_enabled_override, ir.double_occupancy_enabled_override,
                   ir.triple_occupancy_enabled_override, ir.children_allowed_override, ir.max_guests_override,
                   r.max_guests, r.single_occupancy_enabled, r.double_occupancy_enabled, r.triple_occupancy_enabled,
                   r.children_allowed, r.price_double_occupancy, r.price_triple_occupancy
            FROM individual_rooms ir
            JOIN rooms r ON r.id = ir.room_type_id
            WHERE ir.room_type_id = ? AND ir.is_active = 1
        ");
        $st->execute([$roomTypeId]);
        $held = array_map('intval', rh_rooms_held_for_combinations($roomTypeId, $checkIn, $checkOut, $excludeBookingId));
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $room) {
            $rid = (int)$room['id'];
            $isCurrent = in_array($rid, $currentIds, true);
            $chk = checkIndividualRoomAvailability($rid, $checkIn, $checkOut, $excludeBookingId, $requireClean && !$isCurrent);
            $available = !empty($chk['available']);
            $reason = $available ? '' : rh_room_unavailable_reason($chk);
            if ($available && !$isCurrent) {
                $neededBy = rh_room_needed_for_joined($rid, $checkIn, $checkOut, $excludeBookingId);
                if ($neededBy !== null) {
                    $available = false;
                    $reason = 'Needed for joined-room booking ' . $neededBy . ' (assign that booking its pair first)';
                }
            }
            $policy = resolveOccupancyPolicy($room, $room);
            $t = $available ? $turnover((string)$room['status'], $rid) : '';
            $items[] = [
                'id' => $rid,
                'label' => (string)$room['room_number'],
                'room_number' => (string)$room['room_number'],
                'room_name' => (string)($room['room_name'] ?? ''),
                'floor' => $room['floor'],
                'available' => $available,
                'reason' => $reason,
                'ready' => $t === '' ? 1 : 0,
                'turnover' => $t,
                'children_allowed' => (int)$policy['children_allowed'],
                'held_for_joined' => $available && in_array($rid, $held, true),
                'current' => $isCurrent,
                'display_order' => (int)$room['display_order'],
            ];
        }
        usort($items, static function (array $a, array $b): int {
            return [$b['available'], $b['ready'], $a['held_for_joined'], $a['display_order']] <=> [$a['available'], $a['ready'], $b['held_for_joined'], $b['display_order']]
                ?: strnatcmp($a['label'], $b['label']);
        });
        return ['mode' => 'rooms', 'items' => $items];
    } catch (Throwable $e) {
        error_log('rh_room_assignment_candidates warning: ' . $e->getMessage());
        return ['mode' => 'rooms', 'items' => []];
    }
}

/**
 * Check if an individual room is available for specific dates
 *
 * @param int $individualRoomId Individual room ID
 * @param string $checkIn Check-in date (YYYY-MM-DD)
 * @param string $checkOut Check-out date (YYYY-MM-DD)
 * @param int $excludeBookingId Optional booking ID to exclude
 * @return bool True if available, false otherwise
 */
function isIndividualRoomAvailable(int $individualRoomId, string $checkIn, string $checkOut, ?int $excludeBookingId = null)
{
    $availability = checkIndividualRoomAvailability($individualRoomId, $checkIn, $checkOut, $excludeBookingId);
    return $availability['available'];
}

/**
 * Explain whether an individual room is blocked from being assigned to a guest because it
 * is out of service (maintenance / out of order), or - only when the guest moves in right
 * now ($movingInNow: an in-house room move) - because it is not clean yet.
 *
 * Cleaning never blocks assigning a reservation, even a same-day arrival: the room is
 * turned over before the guest arrives and check-in itself is gated on a clean room
 * (evaluateCheckInRoomReady). Blocking assignment hid every room that checked out that
 * morning, and stale housekeeping tasks hid rooms for days.
 *
 * @return array{blocked:bool, reason:string, message:string}|null
 *         null  => no housekeeping/status block (room is free to assign)
 */
function getRoomHousekeepingAssignmentBlock(int $individualRoomId, bool $movingInNow = false): ?array
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("SELECT room_number, room_name, status, housekeeping_status FROM individual_rooms WHERE id = ?");
        $stmt->execute([$individualRoomId]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$room) {
            return null; // let the caller's existing not-found handling deal with it
        }

        $label = trim((string)($room['room_number'] ?? '')) !== ''
            ? 'Room ' . $room['room_number']
            : (trim((string)($room['room_name'] ?? '')) ?: 'This room');

        if ($movingInNow && rh_room_is_dirty_now($individualRoomId)) {
            return [
                'blocked' => true,
                'reason'  => 'housekeeping_pending',
                'message' => $label . ' is not clean yet, so the guest cannot move in now. '
                    . 'Open Housekeeping and mark the cleanup as completed, or pick a clean room.',
            ];
        }

        $physicalStatus = (string)($room['status'] ?? '');
        if (in_array($physicalStatus, ['maintenance', 'out_of_order'], true)) {
            $stateLabel = $physicalStatus === 'out_of_order' ? 'out of order' : 'under maintenance';
            return [
                'blocked' => true,
                'reason'  => 'room_' . $physicalStatus,
                'message' => $label . ' cannot be assigned — it is currently ' . $stateLabel . '. '
                    . 'Clear the room status in Room Management before assigning it.',
            ];
        }

        return null;
    } catch (Throwable $e) {
        error_log('getRoomHousekeepingAssignmentBlock error: ' . $e->getMessage());
        return null; // fail open to the existing availability enforcement
    }
}

/**
 * room_maintenance_schedules.status is enum(planned, in_progress, completed, cancelled), but the
 * maintenance screens and API speak a six-state workflow (pending ... verified). Writing 'pending'
 * or 'verified' stored '' (non-strict SQL mode) so those rows could never be found again. These
 * two helpers translate at the storage boundary: pending <-> planned, verified <-> completed with
 * verified_at/verified_by set. Existing '' rows read back as pending.
 */
function rh_maint_status_to_db(string $logical): string
{
    if ($logical === 'pending') {
        return 'planned';
    }
    if ($logical === 'verified') {
        return 'completed';
    }
    return $logical;
}

function rh_maint_status_from_db($dbStatus, $verifiedMarker = null): string
{
    $dbStatus = (string)$dbStatus;
    if ($dbStatus === '' || $dbStatus === 'planned') {
        return 'pending';
    }
    if ($dbStatus === 'completed' && $verifiedMarker !== null && $verifiedMarker !== '' && $verifiedMarker !== '0000-00-00 00:00:00') {
        return 'verified';
    }
    return $dbStatus;
}

/**
 * Room statuses that take a physical room out of the sellable pool for EVERY night
 * (they describe a long-running physical state, not a single night). 'occupied' and
 * 'cleaning' are transient and are deliberately NOT in this list: whether a room is
 * taken on a given night is decided by bookings, whether it is dirty by housekeeping.
 */
function rh_room_out_of_service_statuses(): array
{
    return ['maintenance', 'out_of_order'];
}

/**
 * Is this individual room "dirty right now": status 'cleaning' or an open housekeeping
 * task? Used for stays that start today (or earlier); a stay starting later is cleaned long
 * before it begins. Same definition the check-in clean-room gate (evaluateCheckInRoomReady)
 * and Rooms to Clean apply; a stale housekeeping_status flag with no task does not count.
 */
function rh_room_is_dirty_now(int $individualRoomId): bool
{
    global $pdo;
    try {
        $st = $pdo->prepare("SELECT status, " . rh_room_open_task_sql('ir', true) . " AS has_open_hk_task FROM individual_rooms ir WHERE ir.id = ?");
        $st->execute([$individualRoomId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        // One rule everywhere (as "Rooms to Clean"): status cleaning OR an open housekeeping task.
        // The leftover housekeeping_status flag with no task does not count.
        return (string)$row['status'] === 'cleaning' || !empty($row['has_open_hk_task']);
    } catch (Throwable $e) {
        error_log('rh_room_is_dirty_now warning: ' . $e->getMessage());
        return false;
    }
}

/**
 * Enhanced availability check for a specific individual room.
 *
 * Night model (hotel standard): a stay occupies nights check_in .. check_out-1; the
 * check-out day is free. Every date comparison below follows that: blocks are per
 * night (block_date >= check_in AND block_date < check_out), bookings overlap only when
 * they share a night, maintenance windows are inclusive of their last day.
 *
 * Housekeeping never takes a room off sale or out of the assignable list: a room being
 * turned over today is still tonight's room (the check-in clean-room gate,
 * evaluateCheckInRoomReady, stops a guest walking into it dirty). Pass $requireClean only
 * when a guest moves in straight away (an in-house room move): then a dirty room is refused.
 */
function checkIndividualRoomAvailability(int $individualRoomId, string $checkIn, string $checkOut, ?int $excludeBookingId = null, bool $requireClean = false)
{
    global $pdo;

    $result = [
        'available' => true,
        'conflicts' => [],
        'maintenance' => [],
        'housekeeping' => [],
        'room' => null,
        'individual_room' => null,
        'room_type_id' => null
    ];

    try {
        $checkIn = substr($checkIn, 0, 10);
        $checkOut = substr($checkOut, 0, 10);

        // Get room status + room type info
        $stmt = $pdo->prepare("
            SELECT ir.*, r.name as room_type_name, r.max_guests, r.price_per_night
            FROM individual_rooms ir
            JOIN rooms r ON ir.room_type_id = r.id
            WHERE ir.id = ? AND ir.is_active = 1
        ");
        $stmt->execute([$individualRoomId]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            $result['available'] = false;
            $result['error'] = 'Room not found or inactive';
            return $result;
        }

        $result['individual_room'] = $room;
        $result['room_type_id'] = (int)$room['room_type_id'];
        $result['room'] = [
            'id' => (int)$room['room_type_id'],
            'name' => $room['room_type_name'],
            'price_per_night' => (float)$room['price_per_night'],
            'max_guests' => (int)($room['max_guests_override'] ?? $room['max_guests'])
        ];
        $result['max_guests'] = (int)($room['max_guests_override'] ?? $room['max_guests']);

        if ($checkOut <= $checkIn) {
            $result['available'] = false;
            $result['error'] = 'Check-out date must be after check-in date';
            return $result;
        }

        // Long-running physical states take the room out of service for every night.
        // 'occupied' / 'cleaning' do NOT: they are per-night facts decided by bookings
        // and housekeeping below (the old `status !== 'available'` test made a room that
        // is occupied tonight unavailable for next month, shrinking public availability).
        if (in_array((string)$room['status'], rh_room_out_of_service_statuses(), true)) {
            $result['available'] = false;
            $result['error'] = 'Selected room is out of service (' . str_replace('_', ' ', (string)$room['status']) . ')';
            return $result;
        }

        // Maintenance schedules that block the room. The schedule status enum is
        // planned/in_progress/completed/cancelled (older rows hold ''), so match on
        // "not finished" rather than on a status the column can never contain. The window
        // is inclusive of its last day (an end of exactly 00:00:00 means the previous day).
        $maintenanceStmt = $pdo->prepare("
            SELECT id, title, start_date, end_date, status
            FROM room_maintenance_schedules
            WHERE individual_room_id = ?
            AND block_room = 1
            AND COALESCE(status, '') NOT IN ('completed', 'cancelled', 'verified')
            AND DATE(start_date) < ?
            AND DATE(DATE_SUB(end_date, INTERVAL 1 SECOND)) >= ?
        ");
        $maintenanceStmt->execute([$individualRoomId, $checkOut, $checkIn]);
        $maintenance = $maintenanceStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($maintenance)) {
            $result['available'] = false;
            $result['maintenance'] = $maintenance;
            $result['error'] = 'Selected room is blocked for maintenance during these dates';
            return $result;
        }

        if (bookingAvailabilityTableExists('room_maintenance_blocks')) {
            $mbStmt = $pdo->prepare("
                SELECT id, block_start_date AS start_date, block_end_date AS end_date, reason
                FROM room_maintenance_blocks
                WHERE individual_room_id = ?
                AND block_start_date < ?
                AND block_end_date >= ?
            ");
            $mbStmt->execute([$individualRoomId, $checkOut, $checkIn]);
            $mb = $mbStmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($mb)) {
                $result['available'] = false;
                $result['maintenance'] = $mb;
                $result['error'] = 'Selected room is blocked for maintenance during these dates';
                return $result;
            }
        }

        // Check for individual room blocked dates (per night; the check-out day is free)
        $blockedStmt = $pdo->prepare("
            SELECT
                id,
                individual_room_id,
                block_date,
                block_type,
                reason
            FROM individual_room_blocked_dates
            WHERE individual_room_id = ?
            AND block_date >= ? AND block_date < ?
            ORDER BY block_date ASC
        ");
        $blockedStmt->execute([$individualRoomId, $checkIn, $checkOut]);
        $blockedDates = $blockedStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($blockedDates)) {
            $result['available'] = false;
            $result['blocked_dates'] = $blockedDates;
            $result['error'] = 'Selected room is blocked on the selected dates';

            $blocked_details = [];
            foreach ($blockedDates as $blocked) {
                $blocked_date = new DateTime($blocked['block_date']);
                $blocked_details[] = sprintf(
                    "%s on %s (%s)",
                    $room['room_number'],
                    $blocked_date->format('M j, Y'),
                    $blocked['block_type']
                );
            }
            $result['blocked_message'] = implode('; ', $blocked_details);
            return $result;
        }

        // Check for booking conflicts (use standardized status list for individual rooms)
        $blockingStatuses = getBookingStatusesThatBlockAvailability(true);
        $placeholders = str_repeat('?,', count($blockingStatuses) - 1) . '?';

        $excludeSql = $excludeBookingId ? " AND b.id != ?" : "";
        $effCo = rh_effective_checkout_sql('b');
        $sql = "
            SELECT * FROM (
                SELECT
                    b.id,
                    b.booking_reference,
                    b.check_in_date,
                    {$effCo} AS check_out_date,
                    b.status,
                    b.guest_name
                FROM bookings b
                WHERE b.individual_room_id = ?
                AND b.status IN ({$placeholders})
                AND NOT (b.status = 'tentative' AND b.tentative_expires_at IS NOT NULL AND b.tentative_expires_at < NOW())
                AND NOT ({$effCo} <= ? OR b.check_in_date >= ?)
                {$excludeSql}
                UNION
                SELECT
                    b.id,
                    b.booking_reference,
                    b.check_in_date,
                    {$effCo} AS check_out_date,
                    b.status,
                    b.guest_name
                FROM booking_rooms br
                JOIN bookings b ON b.id = br.booking_id
                WHERE br.individual_room_id = ?
                AND br.released_at IS NULL
                AND b.status IN ({$placeholders})
                AND NOT (b.status = 'tentative' AND b.tentative_expires_at IS NOT NULL AND b.tentative_expires_at < NOW())
                AND NOT ({$effCo} <= ? OR b.check_in_date >= ?)
                {$excludeSql}
            ) conflicts
            ORDER BY check_in_date ASC
        ";

        $params = array_merge([$individualRoomId], $blockingStatuses, [$checkIn, $checkOut]);
        if ($excludeBookingId) {
            $params[] = $excludeBookingId;
        }
        $params = array_merge($params, [$individualRoomId], $blockingStatuses, [$checkIn, $checkOut]);
        if ($excludeBookingId) {
            $params[] = $excludeBookingId;
        }

        $conflictStmt = $pdo->prepare($sql);
        $conflictStmt->execute($params);
        $conflicts = $conflictStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($conflicts)) {
            $result['available'] = false;
            $result['conflicts'] = $conflicts;
            $result['error'] = 'Selected room is not available for the selected dates';

            $conflict_details = [];
            foreach ($conflicts as $conflict) {
                $conflict_check_in = new DateTime($conflict['check_in_date']);
                $conflict_check_out = new DateTime($conflict['check_out_date']);
                $conflict_details[] = sprintf(
                    "Booking %s (%s) from %s to %s",
                    $conflict['booking_reference'],
                    $conflict['guest_name'],
                    $conflict_check_in->format('M j, Y'),
                    $conflict_check_out->format('M j, Y')
                );
            }
            $result['conflict_message'] = implode('; ', $conflict_details);
            return $result;
        }

        // A guest moving in right now (in-house room move) needs a clean room.
        if ($requireClean && rh_room_is_dirty_now($individualRoomId)) {
            $result['available'] = false;
            $result['error'] = 'Selected room has not been cleaned yet';
            return $result;
        }

        $checkInDate = new DateTime($checkIn);
        $checkOutDate = new DateTime($checkOut);
        $result['nights'] = $checkInDate->diff($checkOutDate)->days;

        return $result;
    } catch (PDOException $e) {
        error_log("Error checking individual room availability: " . $e->getMessage());
        $result['available'] = false;
        $result['error'] = 'Database error while checking availability';
        return $result;
    } catch (Exception $e) {
        error_log("Error checking individual room availability: " . $e->getMessage());
        $result['available'] = false;
        $result['error'] = 'Invalid date format';
        return $result;
    }
}

/**
 * Update individual room status with logging
 *
 * @param int $individualRoomId Individual room ID
 * @param string $newStatus New status
 * @param string $reason Optional reason for status change
 * @param int $performedBy User ID who performed the change
 * @return bool True on success, false on failure
 */
function updateIndividualRoomStatus(int $individualRoomId, string $newStatus, ?string $reason = null, ?int $performedBy = null)
{
    global $pdo;

    try {
        $pdo->beginTransaction();

        // Get current status
        $stmt = $pdo->prepare("SELECT status FROM individual_rooms WHERE id = ?");
        $stmt->execute([$individualRoomId]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            $pdo->rollBack();
            return false;
        }

        $oldStatus = $room['status'];

        // Update status
        $updateStmt = $pdo->prepare("UPDATE individual_rooms SET status = ? WHERE id = ?");
        $updateStmt->execute([$newStatus, $individualRoomId]);

        // Log the change
        $logStmt = $pdo->prepare("
            INSERT INTO room_maintenance_log (individual_room_id, status_from, status_to, reason, performed_by)
            VALUES (?, ?, ?, ?, ?)
        ");
        $logStmt->execute([
            $individualRoomId,
            $oldStatus,
            $newStatus,
            $reason,
            $performedBy
        ]);

        $pdo->commit();

        // Clear cache
        require_once __DIR__ . '/cache.php';
        clearRoomCache();

        return true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Error updating individual room status: " . $e->getMessage());
        return false;
    }
}

/**
 * Get room type with individual rooms count
 *
 * @param int $roomTypeId Room type ID
 * @return array Room type data with counts
 */
function getRoomTypeWithCounts(int $roomTypeId)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("
            SELECT
                rt.*,
                COUNT(DISTINCT ir.id) as individual_rooms_count,
                SUM(CASE WHEN ir.status = 'available' THEN 1 ELSE 0 END) as available_count,
                SUM(CASE WHEN ir.status = 'occupied' THEN 1 ELSE 0 END) as occupied_count,
                SUM(CASE WHEN ir.status = 'cleaning' THEN 1 ELSE 0 END) as cleaning_count,
                SUM(CASE WHEN ir.status = 'maintenance' THEN 1 ELSE 0 END) as maintenance_count
            FROM rooms rt
            LEFT JOIN individual_rooms ir ON rt.id = ir.room_type_id AND ir.is_active = 1
            WHERE rt.id = ?
            GROUP BY rt.id
        ");
        $stmt->execute([$roomTypeId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($result) {
            // Decode amenities JSON
            if ($result['amenities']) {
                $result['amenities'] = json_decode($result['amenities'], true);
            } else {
                $result['amenities'] = [];
            }
        }

        return $result;
    } catch (PDOException $e) {
        error_log("Error getting room type with counts: " . $e->getMessage());
        return null;
    }
}

/**
 * Get all room types with individual room counts
 *
 * @param bool $activeOnly Only return active room types
 * @return array Room types with counts
 */
function getAllRoomTypesWithCounts(bool $activeOnly = true)
{
    global $pdo;

    try {
        $sql = "
            SELECT
                rt.id,
                rt.name,
                rt.slug,
                rt.price_per_night,
                rt.image_url,
                rt.is_featured,
                rt.is_active,
                rt.display_order,
                COUNT(DISTINCT ir.id) as individual_rooms_count,
                SUM(CASE WHEN ir.status = 'available' THEN 1 ELSE 0 END) as available_count
            FROM rooms rt
            LEFT JOIN individual_rooms ir ON rt.id = ir.room_type_id AND ir.is_active = 1
        ";

        if ($activeOnly) {
            $sql .= " WHERE rt.is_active = 1";
        }

        $sql .= " GROUP BY rt.id ORDER BY rt.display_order ASC, rt.name ASC";

        $stmt = $pdo->query($sql);
        $roomTypes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Process amenities
        foreach ($roomTypes as &$type) {
            $type['amenities'] = [];
            $type['available_count'] = (int)($type['available_count'] ?? 0);
            $type['individual_rooms_count'] = (int)($type['individual_rooms_count'] ?? 0);
        }

        return $roomTypes;
    } catch (PDOException $e) {
        error_log("Error getting all room types with counts: " . $e->getMessage());
        return [];
    }
}

/**
 * Assign individual room to booking
 *
 * @param int $bookingId Booking ID
 * @param int $individualRoomId Individual room ID
 * @return bool True on success, false on failure
 */
function assignIndividualRoomToBooking(int $bookingId, int $individualRoomId, bool $allowChildPolicyOverride = false, ?string $childPolicyOverrideNote = null, ?int $performedBy = null)
{
    global $pdo;

    rh_room_assign_last_error('');
    // Join a caller's transaction when there is one (the combination path already does);
    // otherwise own it. A bare beginTransaction() here threw inside a caller's
    // transaction and made every assignment from such a caller silently fail.
    $ownTransaction = !$pdo->inTransaction();
    $assignPlan = null;

    try {
        if ($ownTransaction) {
            // Phase 2b: booking -> room types -> rooms, the booking-creation lock order. The type + room set is
            // read BEFORE the transaction (a caller that owns the transaction has taken its own locks).
            require_once __DIR__ . '/../includes/stay-change-lock.php';
            $assignPlan = rh_stay_lock_plan($pdo, $bookingId, [], [$individualRoomId]);
            $pdo->beginTransaction();
        }
        $rollback = function () use ($pdo, $ownTransaction) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        };

        // Lock the booking first, then the room (same order as the combination path, so
        // two assignments can never deadlock on opposite lock order). Fetch finance columns
        // so we can preserve levy + packages on total recalc.
        $bookingStmt = $pdo->prepare("SELECT id, booking_reference, room_id, check_in_date, check_out_date, number_of_nights, number_of_guests, child_guests, occupancy_type, total_amount, tourism_levy_percent, package_total, vat_rate, status, individual_room_id AS previous_individual_room_id FROM bookings WHERE id = ? FOR UPDATE");
        $bookingStmt->execute([$bookingId]);
        $booking = $bookingStmt->fetch(PDO::FETCH_ASSOC);

        if (!$booking) {
            $rollback();
            rh_room_assign_last_error('Booking not found');
            return false;
        }
        if ($assignPlan !== null) {
            rh_room_nights_take_locks($pdo, $assignPlan);
            if (!rh_stay_plan_covers($assignPlan, [(int)$booking['room_id']], [$individualRoomId])) {
                $rollback();
                rh_room_assign_last_error(rh_stay_lock_changed_message());
                return false;
            }
        }

        // A cancelled / expired / no-show / checked-out booking must never take a room.
        if (!in_array((string)$booking['status'], getBookingStatusesThatBlockAvailability(true), true)) {
            $rollback();
            rh_room_assign_last_error('Rooms can only be assigned to active bookings (current: ' . $booking['status'] . ')');
            return false;
        }

        // Verify individual room exists and is available.
        // FOR UPDATE locks this room row for the transaction so two admins
        // assigning the SAME room concurrently serialize: the second blocks here,
        // then its availability re-check below sees the first (now committed)
        // booking and is correctly rejected — closing a double-assignment race.
        $roomStmt = $pdo->prepare("SELECT id, room_type_id, status FROM individual_rooms WHERE id = ? FOR UPDATE");
        $roomStmt->execute([$individualRoomId]);
        $room = $roomStmt->fetch(PDO::FETCH_ASSOC);

        if (!$room || (int)$room['room_type_id'] !== (int)$booking['room_id']) {
            $rollback();
            rh_room_assign_last_error('Selected room does not belong to this booking\'s room type');
            return false;
        }

        // A joined-room booking always holds a whole pair (assignRoomCombinationToBooking).
        if (roomTypeHasActiveCombinations((int)$booking['room_id'])) {
            $rollback();
            rh_room_assign_last_error('This is a joined-room booking: assign a pair of rooms, not a single room');
            return false;
        }

        $policyInfo = getIndividualRoomEffectivePolicy((int)$booking['room_id'], $individualRoomId);
        if (!$policyInfo) {
            $rollback();
            rh_room_assign_last_error('Selected room is inactive or does not match this booking\'s room type');
            return false;
        }

        // An in-house guest only needs the room for the nights still to come; nights already slept
        // are history and must not clash with whoever used that room earlier in the stay.
        $availFrom = substr((string)$booking['check_in_date'], 0, 10);
        if ((string)$booking['status'] === 'checked-in' && $availFrom < date('Y-m-d')) {
            $availFrom = date('Y-m-d');
        }
        if ((string)$booking['status'] === 'checked-in' && $availFrom >= substr((string)$booking['check_out_date'], 0, 10)) {
            $rollback();
            rh_room_assign_last_error('No nights are left to move: the guest departs today. Check them out instead');
            return false;
        }

        $neededBy = rh_room_needed_for_joined($individualRoomId, $availFrom, (string)$booking['check_out_date'], $bookingId);
        if ($neededBy !== null && (int)($booking['previous_individual_room_id'] ?? 0) !== $individualRoomId) {
            $rollback();
            rh_room_assign_last_error('This room is needed for joined-room booking ' . $neededBy . ' (no other free pair is left). Assign that booking its pair first, or pick another room');
            return false;
        }

        $children = max(0, (int)($booking['child_guests'] ?? 0));
        $overrideNote = trim((string)($childPolicyOverrideNote ?? ''));
        if ($children > 0 && empty($policyInfo['policy']['children_allowed'])) {
            if (!$allowChildPolicyOverride || $overrideNote === '') {
                $rollback();
                rh_room_assign_last_error('This booking includes children and the selected room does not accept them');
                return false;
            }
        }

        // Check if room is available for booking dates
        // An in-house guest moving to another room moves in now: that room must be clean.
        $movingInNow = (string)$booking['status'] === 'checked-in' && (int)($booking['previous_individual_room_id'] ?? 0) !== $individualRoomId;
        $assignAvailability = checkIndividualRoomAvailability($individualRoomId, $availFrom, (string)$booking['check_out_date'], $bookingId, $movingInNow);
        if (empty($assignAvailability['available'])) {
            $rollback();
            // Names the room, the night(s) and what is in the way (block, job or booking): plain text, shown escaped.
            require_once __DIR__ . '/../includes/stay-change-lock.php';
            rh_room_assign_last_error(rh_stay_clash_text($pdo, 'Room ' . (string)($assignAvailability['individual_room']['room_number'] ?? $individualRoomId),
                $assignAvailability, $availFrom, (string)$booking['check_out_date']));
            return false;
        }

        // Authoritative re-check under row locks. The check above may run on an older
        // read snapshot when the caller already holds a transaction; a locking read always
        // sees the latest committed bookings, so a competing assignment that committed
        // after that snapshot is still caught before we write.
        $lockedConflict = rh_individual_room_locked_conflict($individualRoomId, $availFrom, (string)$booking['check_out_date'], $bookingId);
        if ($lockedConflict !== null) {
            $rollback();
            rh_room_assign_last_error('Selected room was just taken by booking ' . $lockedConflict . '. Pick another room.');
            return false;
        }

        // Assigning a physical room of the booking's OWN room type never touches money: the
        // guest keeps the booked nightly rate, totals, VAT, levy and balance exactly as they
        // were (owner rule). Re-rating on assignment used base catalogue rates and overwrote
        // rate plans, manager overrides and the payments-derived balance. A different room
        // TYPE is refused above; type changes go through the explicit upgrade flow, which
        // reprices.
        $pdo->prepare("UPDATE bookings SET individual_room_id = ?, room_combination_id = NULL WHERE id = ?")
            ->execute([$individualRoomId, $bookingId]);
        syncBookingRooms($bookingId, [$individualRoomId], null);

        // An in-house guest moved to another room leaves the old one dirty, not free.
        $prevRoomId = (int)($booking['previous_individual_room_id'] ?? 0);
        if ($prevRoomId > 0 && $prevRoomId !== $individualRoomId && (string)$booking['status'] === 'checked-in') {
            // A room that is out of service (maintenance / out of order) keeps its status and gets no cleaning task.
            rh_release_room_after_move($prevRoomId, $bookingId, 'Guest moved rooms (' . (string)($booking['booking_reference'] ?? ('Booking #' . $bookingId)) . ')', $performedBy);
        }

        // A room becomes 'occupied' when the guest actually checks in (updateBookingRoomsStatus
        // at check-in), not when it is assigned. Marking it here made the check-in clean-room
        // gate reject every same-day arrival, and the old "future booking" branch flipped a
        // room that still had an in-house guest back to 'available'. Only a booking that is
        // ALREADY checked-in (room change for an in-house guest) marks the new room occupied.
        if ((string)$booking['status'] === 'checked-in') {
            $currentStatusStmt = $pdo->prepare("SELECT status FROM individual_rooms WHERE id = ?");
            $currentStatusStmt->execute([$individualRoomId]);
            $oldStatus = (string)($currentStatusStmt->fetchColumn() ?: 'available');

            $pdo->prepare("UPDATE individual_rooms SET status = 'occupied' WHERE id = ?")->execute([$individualRoomId]);
            $pdo->prepare("
                INSERT INTO room_maintenance_log (individual_room_id, status_from, status_to, reason, performed_by)
                VALUES (?, ?, 'occupied', ?, ?)
            ")->execute([
                $individualRoomId,
                $oldStatus,
                'Assigned to checked-in booking: ' . $bookingId,
                $performedBy,
            ]);
        }

        if ($ownTransaction) {
            $pdo->commit();
        }

        if ($children > 0 && empty($policyInfo['policy']['children_allowed']) && $overrideNote !== '') {
            if (function_exists('logBookingAudit')) {
                logBookingAudit(
                    $bookingId,
                    'room_child_policy_override',
                    null,
                    ['individual_room_id' => $individualRoomId],
                    $overrideNote,
                    $booking['booking_reference'] ?? null
                );
            }
            if (function_exists('rh_log_event')) {
                rh_log_event('room-assignment', 'warning', 'Child room policy override used', [
                    'booking_id' => $bookingId,
                    'individual_room_id' => $individualRoomId,
                    'performed_by' => $performedBy,
                ]);
            }
        }

        // Clear cache
        require_once __DIR__ . '/cache.php';
        clearRoomCache();

        return true;
    } catch (PDOException $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Error assigning individual room to booking: " . $e->getMessage());
        rh_room_assign_last_error(rh_is_lock_conflict($e) ? rh_lock_conflict_message() : 'Database error while assigning the room');
        return false;
    }
}

/**
 * Last human-readable reason assignIndividualRoomToBooking() refused (or '' on success).
 * Pass a string to set it. Lets callers show WHY an assignment failed without changing the
 * function's boolean contract.
 */
function rh_room_assign_last_error(?string $set = null): string
{
    static $last = '';
    if ($set !== null) {
        $last = $set;
    }
    return $last;
}

/**
 * Authoritative double-booking check, taken with locking reads so it always sees the
 * newest committed rows (call it after locking the room row). Returns the booking
 * reference of a conflicting active booking, or null when the room is free for the stay.
 */
function rh_individual_room_locked_conflict(int $individualRoomId, string $checkIn, string $checkOut, ?int $excludeBookingId = null): ?string
{
    global $pdo;

    $checkIn = substr($checkIn, 0, 10);
    $checkOut = substr($checkOut, 0, 10);
    $statuses = getBookingStatusesThatBlockAvailability(true);
    $ph = implode(',', array_fill(0, count($statuses), '?'));
    $exclude = $excludeBookingId ? ' AND b.id <> ?' : '';
    $effCo = rh_effective_checkout_sql('b');

    $direct = $pdo->prepare("
        SELECT b.booking_reference FROM bookings b
        WHERE b.individual_room_id = ? AND b.status IN ($ph)
          AND NOT (b.status = 'tentative' AND b.tentative_expires_at IS NOT NULL AND b.tentative_expires_at < NOW())
          AND b.check_in_date < ? AND {$effCo} > ? $exclude
        LIMIT 1 FOR UPDATE
    ");
    $p = array_merge([$individualRoomId], $statuses, [$checkOut, $checkIn]);
    if ($excludeBookingId) {
        $p[] = $excludeBookingId;
    }
    $direct->execute($p);
    $ref = $direct->fetchColumn();
    if ($ref !== false) {
        return (string)$ref;
    }

    if (bookingAvailabilityTableExists('booking_rooms')) {
        $joined = $pdo->prepare("
            SELECT b.booking_reference FROM booking_rooms br
            JOIN bookings b ON b.id = br.booking_id
            WHERE br.individual_room_id = ? AND br.released_at IS NULL AND b.status IN ($ph)
              AND NOT (b.status = 'tentative' AND b.tentative_expires_at IS NOT NULL AND b.tentative_expires_at < NOW())
              AND b.check_in_date < ? AND {$effCo} > ? $exclude
            LIMIT 1 FOR UPDATE
        ");
        $joined->execute($p);
        $ref = $joined->fetchColumn();
        if ($ref !== false) {
            return (string)$ref;
        }
    }

    return null;
}

/**
 * Auto-assign an available individual room to a booking
 * Uses deterministic selection: first available room ordered by room number
 *
 * @param int $bookingId Booking ID
 * @return array Result with success status and message
 */
function autoAssignIndividualRoom(int $bookingId)
{
    global $pdo;

    $result = [
        'success' => false,
        'message' => '',
        'assigned_room_id' => null,
        'assigned_room_number' => null
    ];

    try {
        // Get booking details with room type information
        $stmt = $pdo->prepare("
                        SELECT b.id, b.room_id, b.check_in_date, b.check_out_date, b.status, b.payment_status, b.child_guests, b.individual_room_id,
                                     r.name as room_type_name, r.id as room_type_id
            FROM bookings b
            LEFT JOIN rooms r ON b.room_id = r.id
            WHERE b.id = ?
        ");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$booking) {
            $result['message'] = 'Booking not found';
            return $result;
        }

        // Skip if already has an individual room assigned
        if (!empty($booking['individual_room_id'])) {
            $result['success'] = true;
            $result['message'] = 'Room already assigned';
            $result['assigned_room_id'] = $booking['individual_room_id'];
            return $result;
        }

        $roomTypeId = (int)($booking['room_type_id'] ?? 0);

        if ($roomTypeId <= 0) {
            $result['message'] = 'Invalid room type for booking';
            return $result;
        }

        if (!in_array((string)$booking['status'], getBookingStatusesThatBlockAvailability(true), true)) {
            $result['message'] = 'Booking is ' . $booking['status'] . '; no room is assigned to it';
            return $result;
        }

        // A guest already in the building (in-house room-type change) moves in now and needs
        // clean rooms; any other arrival is turned over before it checks in.
        $movingInNow = (string)$booking['status'] === 'checked-in';
        $availableCombinations = getAvailableRoomCombinations(
            $roomTypeId,
            $booking['check_in_date'],
            $booking['check_out_date'],
            $bookingId,
            $movingInNow
        );

        if (!empty($availableCombinations)) {
            // Try each free pair in turn: a competing assignment can take one between the
            // availability read and the locked write.
            $lastComboResult = null;
            foreach ($availableCombinations as $combination) {
                $lastComboResult = assignRoomCombinationToBooking($bookingId, (int)$combination['id']);
                if (!empty($lastComboResult['success'])) {
                    return $lastComboResult;
                }
            }
            return $lastComboResult;
        }
        if (roomTypeHasActiveCombinations($roomTypeId)) {
            // A joined-room booking never falls back to a single member room.
            $result['message'] = 'No free joined-room pair for the selected dates';
            return $result;
        }

        // Get available individual rooms using existing availability logic
        $availableRooms = getAvailableIndividualRooms(
            $roomTypeId,
            $booking['check_in_date'],
            $booking['check_out_date'],
            $bookingId,
            (int)($booking['child_guests'] ?? 0) > 0,
            $movingInNow
        );

        if (empty($availableRooms)) {
            $result['message'] = ((int)($booking['child_guests'] ?? 0) > 0)
                ? 'No child-friendly rooms available for the selected dates'
                : 'No available rooms for the selected dates';
            return $result;
        }

        // getAvailableIndividualRooms() already returns rooms best-first: clean/ready rooms
        // before ones awaiting turnover, then display order and natural room number.
        // Walk the list: if a concurrent assignment grabs the first choice between the read
        // and the locked write, fall through to the next free room instead of failing.
        foreach ($availableRooms as $selectedRoom) {
            if (assignIndividualRoomToBooking($bookingId, (int)$selectedRoom['id'])) {
                $result['success'] = true;
                $result['message'] = 'Room ' . $selectedRoom['room_number'] . ' auto-assigned successfully';
                $result['assigned_room_id'] = $selectedRoom['id'];
                $result['assigned_room_number'] = $selectedRoom['room_number'];
                return $result;
            }
        }

        $result['message'] = 'Failed to assign room (availability changed)';
        return $result;
    } catch (PDOException $e) {
        error_log("Error auto-assigning individual room: " . $e->getMessage());
        $result['message'] = 'Database error during auto-assignment';
        return $result;
    }
}

/**
 * Get individual room details with booking info
 *
 * @param int $individualRoomId Individual room ID
 * @return array Room details with current/upcoming bookings
 */
function getIndividualRoomDetails(int $individualRoomId)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("
            SELECT
                ir.*,
                rt.name as room_type_name,
                rt.slug as room_type_slug,
                rt.price_per_night,
                rt.amenities as room_type_amenities
            FROM individual_rooms ir
            JOIN rooms rt ON ir.room_type_id = rt.id
            WHERE ir.id = ?
        ");
        $stmt->execute([$individualRoomId]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            return null;
        }

        // Decode amenities
        $room['specific_amenities'] = $room['specific_amenities'] ? json_decode($room['specific_amenities'], true) : [];
        $room['room_type_amenities'] = $room['room_type_amenities'] ? json_decode($room['room_type_amenities'], true) : [];

        // Get current booking if occupied
        if ($room['status'] === 'occupied') {
            $bookingStmt = $pdo->prepare("
                SELECT id, booking_reference, guest_name, guest_email,
                       guest_phone, check_in_date, check_out_date, status
                FROM bookings
                WHERE individual_room_id = ?
                AND status IN ('confirmed', 'checked-in')
                AND " . rh_effective_checkout_sql('') . " >= CURDATE()
                ORDER BY check_in_date DESC
                LIMIT 1
            ");
            $bookingStmt->execute([$individualRoomId]);
            $room['current_booking'] = $bookingStmt->fetch(PDO::FETCH_ASSOC);
        }

        // Get upcoming bookings
        $upcomingStmt = $pdo->prepare("
            SELECT id, booking_reference, guest_name, check_in_date, check_out_date
            FROM bookings
            WHERE individual_room_id = ?
            AND status IN ('confirmed', 'pending')
            AND check_in_date > CURDATE()
            ORDER BY check_in_date ASC
            LIMIT 5
        ");
        $upcomingStmt->execute([$individualRoomId]);
        $room['upcoming_bookings'] = $upcomingStmt->fetchAll(PDO::FETCH_ASSOC);

        // Get maintenance log
        $logStmt = $pdo->prepare("
            SELECT
                rml.*,
                u.username as performed_by_name
            FROM room_maintenance_log rml
            LEFT JOIN admin_users u ON rml.performed_by = u.id
            WHERE rml.individual_room_id = ?
            ORDER BY rml.created_at DESC
            LIMIT 20
        ");
        $logStmt->execute([$individualRoomId]);
        $room['maintenance_log'] = $logStmt->fetchAll(PDO::FETCH_ASSOC);

        return $room;
    } catch (PDOException $e) {
        error_log("Error getting individual room details: " . $e->getMessage());
        return null;
    }
}

/**
 * Get room status summary for a room type
 *
 * @param int $roomTypeId Room type ID
 * @return array Status summary
 */
function getRoomTypeStatusSummary(int $roomTypeId)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("
            SELECT
                status,
                COUNT(*) as count
            FROM individual_rooms
            WHERE room_type_id = ? AND is_active = 1
            GROUP BY status
        ");
        $stmt->execute([$roomTypeId]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $summary = [
            'available' => 0,
            'occupied' => 0,
            'cleaning' => 0,
            'maintenance' => 0,
            'out_of_order' => 0,
            'total' => 0
        ];

        foreach ($results as $row) {
            $summary[$row['status']] = (int)$row['count'];
            $summary['total'] += (int)$row['count'];
        }


        return $summary;
    } catch (PDOException $e) {
        error_log("Error getting room type status summary: " . $e->getMessage());
        return [
            'available' => 0,
            'occupied' => 0,
            'cleaning' => 0,
            'maintenance' => 0,
            'out_of_order' => 0,
            'total' => 0
        ];
    }
}

/**
 * Ensure API key and usage log tables exist.
 */
function ensureApiTables(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $pdo->exec("\n            CREATE TABLE IF NOT EXISTS api_keys (\n                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,\n                api_key VARCHAR(255) NOT NULL COMMENT 'Hashed API key',\n                api_key_plain TEXT NULL COMMENT 'AES-256 encrypted retrievable API key for admin view',\n                client_name VARCHAR(255) NOT NULL COMMENT 'Name of the client/website using the API',\n                client_website VARCHAR(255) NULL COMMENT 'Website URL of the client',\n                client_email VARCHAR(255) NOT NULL COMMENT 'Contact email for the client',\n                permissions TEXT NULL COMMENT 'JSON array of permissions',\n                rate_limit_per_hour INT NOT NULL DEFAULT 100,\n                is_active TINYINT(1) NOT NULL DEFAULT 1,\n                last_used_at TIMESTAMP NULL DEFAULT NULL,\n                usage_count INT UNSIGNED NOT NULL DEFAULT 0,\n                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n                INDEX idx_api_keys_active (is_active),\n                INDEX idx_api_keys_client (client_name(100))\n            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci\n        ");

        $pdo->exec("\n            CREATE TABLE IF NOT EXISTS api_usage_logs (\n                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,\n                api_key_id INT UNSIGNED NOT NULL,\n                endpoint VARCHAR(255) NOT NULL,\n                method VARCHAR(10) NOT NULL,\n                ip_address VARCHAR(45) NULL,\n                user_agent TEXT NULL,\n                response_code INT NOT NULL,\n                response_time DECIMAL(10,4) NOT NULL DEFAULT 0.0000,\n                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n                INDEX idx_api_usage_key_created (api_key_id, created_at),\n                INDEX idx_api_usage_endpoint (endpoint(120)),\n                INDEX idx_api_usage_created (created_at)\n            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci\n        ");
    } catch (Throwable $e) {
        error_log('ensureApiTables warning: ' . $e->getMessage());
    }
}

// ============================================================================
// BOOKING CHARGES / FOLIO MANAGEMENT FUNCTIONS
// ============================================================================

/**
 * Ensure booking_charges table exists (migration helper)
 */
function ensureBookingChargesTable(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $tableExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $columnExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");

        $tableExistsStmt->execute(['booking_charges']);
        $tableExists = (int)$tableExistsStmt->fetchColumn() > 0;

        if (!$tableExists) {
            // Create booking_charges table
            $pdo->exec("CREATE TABLE booking_charges (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                booking_id INT UNSIGNED NOT NULL,
                charge_type ENUM('room', 'food', 'drink', 'service', 'minibar', 'custom', 'breakfast', 'room_service', 'laundry', 'other') NOT NULL DEFAULT 'custom',
                source_item_id INT UNSIGNED NULL COMMENT 'FK to menu item ID if applicable',
                description VARCHAR(255) NOT NULL COMMENT 'Snapshot of charge description at time of creation',
                quantity DECIMAL(10,2) NOT NULL DEFAULT 1.000,
                unit_price DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'Snapshot of unit price at time of creation',
                line_subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'quantity * unit_price',
                vat_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00 COMMENT 'VAT rate percentage for this line',
                vat_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'VAT amount for this line',
                line_total DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'line_subtotal + vat_amount',
                posted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When charge was posted to folio',
                added_by INT UNSIGNED NULL COMMENT 'Admin user ID who added the charge',
                voided TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Whether charge is voided/reversed',
                voided_at DATETIME NULL COMMENT 'When charge was voided',
                void_reason VARCHAR(255) NULL COMMENT 'Reason for voiding',
                voided_by INT UNSIGNED NULL COMMENT 'Admin user ID who voided the charge',
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_booking_charges_booking_id (booking_id),
                KEY idx_booking_charges_type (charge_type),
                KEY idx_booking_charges_source (source_item_id),
                KEY idx_booking_charges_voided (voided),
                KEY idx_booking_charges_posted_at (posted_at),
                CONSTRAINT fk_booking_charges_booking_id FOREIGN KEY (booking_id)
                    REFERENCES bookings(id) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }

        // Ensure bookings table has final invoice tracking columns
        $ensureColumn = function (string $table, string $column, string $alterSql) use ($columnExistsStmt, $pdo): void {
            $columnExistsStmt->execute([$table, $column]);
            $exists = (int)$columnExistsStmt->fetchColumn() > 0;
            if (!$exists) {
                $pdo->exec($alterSql);
            }
        };

        $ensureColumn('bookings', 'final_invoice_generated', "ALTER TABLE bookings ADD COLUMN final_invoice_generated TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Whether final invoice has been generated at checkout'");
        $ensureColumn('bookings', 'final_invoice_path', "ALTER TABLE bookings ADD COLUMN final_invoice_path VARCHAR(255) NULL COMMENT 'Path to final invoice file'");
        $ensureColumn('bookings', 'final_invoice_number', "ALTER TABLE bookings ADD COLUMN final_invoice_number VARCHAR(50) NULL COMMENT 'Final invoice number'");
        $ensureColumn('bookings', 'final_invoice_sent_at', "ALTER TABLE bookings ADD COLUMN final_invoice_sent_at DATETIME NULL COMMENT 'When final invoice email was sent'");
        $ensureColumn('bookings', 'checkout_completed_at', "ALTER TABLE bookings ADD COLUMN checkout_completed_at DATETIME NULL COMMENT 'When checkout was completed'");
        $ensureColumn('bookings', 'folio_charges_total', "ALTER TABLE bookings ADD COLUMN folio_charges_total DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'Total of all folio charge lines (including VAT)'");
        $ensureColumn('bookings', 'primary_booking_id', "ALTER TABLE bookings ADD COLUMN primary_booking_id INT UNSIGNED NULL DEFAULT NULL COMMENT 'For group bookings: ID of the primary (lead) booking. NULL on the primary itself.'");
        // Money owed BACK to the guest — e.g. a stay shortened after payment. amount_due
        // is clamped at 0 and cannot carry a negative, so without this column an
        // overpayment was invisible to every finance page (it lived only inside the
        // metadata JSON of booking_date_adjustments).
        $ensureColumn('bookings', 'credit_balance', "ALTER TABLE bookings ADD COLUMN credit_balance DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'Amount owed back to the guest (overpayment / shortened stay). Settled via refund or credit note.'");
        // Cancelled bookings: the room charge retained after cancellation (first night
        // under 'keep_first_night', otherwise 0/NULL). Original total fields stay intact
        // as history; recalculateBookingFinancials bills this instead for cancelled rows.
        $ensureColumn('bookings', 'cancellation_retained_amount', "ALTER TABLE bookings ADD COLUMN cancellation_retained_amount DECIMAL(12,2) NULL DEFAULT NULL COMMENT 'Room charge retained on cancellation (NULL/0 = bill voided). Used as the room bill when status = cancelled.'");
    } catch (Throwable $e) {
        error_log('ensureBookingChargesTable warning: ' . $e->getMessage());
    }
}

// Initialize booking charges table on connection (gated — see rh_auto_migrate_enabled)
if (rh_auto_migrate_enabled()) {
    ensureBookingChargesTable($pdo);
}

/**
 * Single source of truth for "is VAT switched on?". The setting is stored as
 * '1', 'true', 'on' or 'yes' depending on which screen saved it; every money
 * path must read it through here so they cannot disagree.
 */
if (!function_exists('rh_vat_enabled')) {
    function rh_vat_enabled(): bool
    {
        $v = getSetting('vat_enabled');
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower(trim((string)$v)), ['1', 'true', 'on', 'yes'], true);
    }
}

/**
 * Add a charge to a booking folio
 *
 * @param int $bookingId Booking ID
 * @param string $chargeType Type of charge (room, food, drink, service, minibar, custom, etc.)
 * @param string $description Charge description
 * @param float $quantity Quantity
 * @param float $unitPrice Unit price (snapshot at time of creation)
 * @param int|null $sourceItemId Source menu item ID if applicable
 * @param int|null $addedBy Admin user ID who added the charge
 * @return array Result with success status and charge ID
 */
function addBookingCharge(int $bookingId, string $chargeType, string $description, float $quantity, float $unitPrice, ?int $sourceItemId = null, ?int $addedBy = null, ?float $explicitVat = null): array
{
    global $pdo;

    if ($quantity <= 0) {
        return ['success' => false, 'message' => 'Quantity must be greater than zero'];
    }
    if ($unitPrice < 0) {
        return ['success' => false, 'message' => 'Unit price cannot be negative'];
    }

    $ownTransaction = !$pdo->inTransaction();

    try {
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }

        // Get VAT settings
        $vatEnabled = rh_vat_enabled();
        $vatRate = $vatEnabled ? (float)getSetting('vat_rate') : 0;

        // unitPrice is the VAT-inclusive (gross) price — F&B/menu convention shared
        // with the POS (pos_calculateRestaurantVatParts): the displayed menu price is
        // what the guest pays, so net/VAT are extracted from gross regardless of
        // vat_pricing_mode. (Room/conference/gym accounts instead use vat_components(),
        // which honours the exclusive/inclusive mode.)
        $lineTotal    = round($quantity * $unitPrice, 2);
        if ($explicitVat !== null) {
            // Caller already split the gross (e.g. a room-rate line carrying levy outside the VAT base).
            $vatAmount    = max(0.0, min($lineTotal, round($explicitVat, 2)));
            $lineSubtotal = round($lineTotal - $vatAmount, 2);
        } elseif ($vatRate > 0) {
            $lineSubtotal = round($lineTotal / (1 + ($vatRate / 100)), 2);
            $vatAmount    = round($lineTotal - $lineSubtotal, 2);
        } else {
            $lineSubtotal = $lineTotal;
            $vatAmount    = 0.0;
        }

        // Insert charge
        $stmt = $pdo->prepare("
            INSERT INTO booking_charges (
                booking_id, charge_type, source_item_id, description,
                quantity, unit_price, line_subtotal, vat_rate, vat_amount, line_total,
                posted_at, added_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ");

        $stmt->execute([
            $bookingId,
            $chargeType,
            $sourceItemId,
            $description,
            $quantity,
            $unitPrice,
            $lineSubtotal,
            $vatRate,
            $vatAmount,
            $lineTotal,
            $addedBy
        ]);

        $chargeId = $pdo->lastInsertId();

        // Recalculate booking financials (a failure must undo the charge)
        if (!recalculateBookingFinancials($bookingId)) {
            throw new RuntimeException('Could not recalculate the booking balance after posting the charge.');
        }

        if ($ownTransaction) {
            $pdo->commit();
        }

        return [
            'success' => true,
            'charge_id' => $chargeId,
            'line_total' => $lineTotal
        ];
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("addBookingCharge error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => 'Failed to add charge: ' . $e->getMessage()
        ];
    }
}

/**
 * Add a charge from a menu item (food or drink)
 * Snapshots the current item name and price
 *
 * @param int $bookingId Booking ID
 * @param string $menuType 'food' or 'drink'
 * @param int $menuItemId Menu item ID
 * @param float $quantity Quantity
 * @param int|null $addedBy Admin user ID
 * @return array Result with success status
 */
function addBookingChargeFromMenu(int $bookingId, string $menuType, int $menuItemId, float $quantity, ?int $addedBy = null): array
{
    global $pdo;

    try {
        // Fetch menu item from unified menu_items table
        $stmt = $pdo->prepare("SELECT mi.item_name, mi.price, mi.category,
                                      COALESCE(mi.station, mc.default_station) AS station
                               FROM menu_items mi
                               LEFT JOIN menu_categories mc ON mc.id = mi.category_id
                               WHERE mi.id = ? AND mi.is_available = 1");
        $stmt->execute([$menuItemId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$item) {
            return [
                'success' => false,
                'message' => 'Menu item not found or unavailable'
            ];
        }

        $description = $item['item_name'];
        $unitPrice = (float)$item['price'];
        /* $menuType is a menu_categories.slug (arbitrary, e.g. 'retail'), not strictly food/drink.
         * Classify by the item's prep station first (bar / coffee_bar = drink, kitchen = food);
         * fall back to the legacy slug mapping when the station is unknown. */
        $itemStation = (string)($item['station'] ?? '');
        if ($itemStation === 'kitchen') {
            $chargeType = 'food';
        } elseif ($itemStation === 'bar' || $itemStation === 'coffee_bar') {
            $chargeType = 'drink';
        } else {
            $chargeType = $menuType === 'food' ? 'food' : 'drink';
        }

        $result = addBookingCharge($bookingId, $chargeType, $description, $quantity, $unitPrice, $menuItemId, $addedBy);

        // Stock integration: deduct ingredients if a recipe exists for this item.
        // Charge is NOT rolled back if stock deduction fails — kitchen gets the order,
        // reconciliation flag (booking_charges.stock_tracked=0) surfaces it on dashboard.
        if (!empty($result['success']) && !empty($result['charge_id'])) {
            try {
                // Only set stock_tracked=1 when the item actually has a recipe with ingredients.
                // deductStockForMenuItem returns true even for no-recipe items (silent pass-through),
                // which would cause false-positive stock_tracked flags and corrupt reconciliation counts.
                $rChk = $pdo->prepare(
                    "SELECT COUNT(sri.id) FROM stock_recipes sr
                     JOIN stock_recipe_ingredients sri ON sri.recipe_id = sr.id
                     WHERE sr.menu_item_id = ? AND sr.menu_type = ?"
                );
                $rChk->execute([$menuItemId, $menuType]);
                $hasRecipe = (int)$rChk->fetchColumn() > 0;

                $stockOk = deductStockForMenuItem($menuItemId, $menuType, $quantity, 'room_service', (int)$result['charge_id'], $addedBy);
                if ($stockOk && $hasRecipe) {
                    $upd = $pdo->prepare("UPDATE booking_charges SET stock_tracked = 1 WHERE id = ?");
                    $upd->execute([(int)$result['charge_id']]);
                } elseif (!$stockOk) {
                    rh_log_event('stock', 'warning', "Room-service stock deduction failed after charge #{$result['charge_id']} was posted", [
                        'charge_id'    => (int)$result['charge_id'],
                        'booking_id'   => $bookingId,
                        'menu_item_id' => $menuItemId,
                        'quantity'     => $quantity,
                        'action'       => 'charge kept; reconcile stock manually',
                    ]);
                }
            } catch (Throwable $stockEx) {
                error_log("addBookingChargeFromMenu stock deduction failed for charge {$result['charge_id']}: " . $stockEx->getMessage());
                rh_log_event('stock', 'warning', "Room-service stock deduction errored after charge #{$result['charge_id']} was posted", [
                    'charge_id'    => (int)$result['charge_id'],
                    'booking_id'   => $bookingId,
                    'menu_item_id' => $menuItemId,
                    'quantity'     => $quantity,
                    'error'        => $stockEx->getMessage(),
                ]);
            }
        }

        return $result;
    } catch (PDOException $e) {
        error_log("addBookingChargeFromMenu error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => 'Database error: ' . $e->getMessage()
        ];
    }
}

/**
 * Void a booking charge (audit-safe reversal)
 *
 * @param int $chargeId Charge ID
 * @param string $voidReason Reason for voiding
 * @param int|null $voidedBy Admin user ID who voided the charge
 * @return array Result with success status
 */
function voidBookingCharge(int $chargeId, string $voidReason, ?int $voidedBy = null): array
{
    global $pdo;

    try {
        // Lock order (step 14): the kitchen order row BEFORE the charge, the same order as the
        // station 86 (api/kds-action.php void_item: stock_orders -> lines -> booking_charges ->
        // bookings), so a folio void and an 86 on the same order queue instead of deadlocking.
        // The order id is read BEFORE the transaction starts, so no read snapshot is taken before
        // the wait on the order lock (later plain reads then see a just-committed 86).
        $lockedOrderId = 0;
        $hasOrderLink = true;
        try {
            $preSo = $pdo->prepare("SELECT stock_order_id FROM booking_charges WHERE id = ?");
            $preSo->execute([$chargeId]);
            $lockedOrderId = (int)$preSo->fetchColumn();
        } catch (Throwable $preSoEx) {
            $hasOrderLink = false; // legacy schema without booking_charges.stock_order_id
        }

        $pdo->beginTransaction();
        if ($lockedOrderId > 0) {
            $pdo->prepare("SELECT id FROM stock_orders WHERE id = ? FOR UPDATE")->execute([$lockedOrderId]);
        }

        // Get charge details (need extra fields for stock restoration)
        $stmt = $pdo->prepare("SELECT booking_id, voided, charge_type, description, source_item_id, quantity, stock_tracked, line_total FROM booking_charges WHERE id = ? FOR UPDATE");
        $stmt->execute([$chargeId]);
        $charge = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($charge && $hasOrderLink) {
            // Locking read (current row, not the snapshot of the first read above).
            $postSo = $pdo->prepare("SELECT stock_order_id FROM booking_charges WHERE id = ? FOR UPDATE");
            $postSo->execute([$chargeId]);
            if ((int)$postSo->fetchColumn() !== $lockedOrderId) { // re-linked between the two reads: never act on an unlocked order
                $pdo->rollBack();
                return ['success' => false, 'message' => 'The charge changed while it was being voided. Please try again.'];
            }
        }

        if (!$charge) {
            $pdo->rollBack();
            return [
                'success' => false,
                'message' => 'Charge not found'
            ];
        }

        if ($charge['voided']) {
            $pdo->rollBack();
            return [
                'success' => false,
                'message' => 'Charge already voided'
            ];
        }

        // A charge posted for a kitchen order that is still open (status 'placed') is part of a live
        // ticket: voiding only the bill line would leave the order running and its stock unsettled.
        // The order must be voided / cancelled in Orders & Tabs, which voids the charge itself.
        try {
            $ordStmt = $pdo->prepare("
                SELECT so.reference FROM booking_charges bc
                JOIN stock_orders so ON so.id = bc.stock_order_id
                WHERE bc.id = ? AND so.status = 'placed'
                FOR UPDATE
            "); // locking read: the current order status, not the snapshot taken before the order lock
            $ordStmt->execute([$chargeId]);
            $openOrderRef = $ordStmt->fetchColumn();
        } catch (Throwable $ordEx) {
            $openOrderRef = false; // legacy schema without booking_charges.stock_order_id
        }
        if ($openOrderRef !== false) {
            $pdo->rollBack();
            return [
                'success' => false,
                'message' => 'This charge belongs to order ' . (string)$openOrderRef . ', which is still open. Void or cancel the order in Orders & Tabs.'
            ];
        }

        // Mark as voided
        $updateStmt = $pdo->prepare("
            UPDATE booking_charges
            SET voided = 1, voided_at = NOW(), void_reason = ?, voided_by = ?
            WHERE id = ? AND voided = 0
        ");
        $updateStmt->execute([$voidReason, $voidedBy, $chargeId]);
        if ($updateStmt->rowCount() !== 1) { // a concurrent void got there first: never restore stock twice
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Charge already voided'];
        }

        // Stock integration: restore ingredients if this charge actually deducted stock.
        // Skips pre-migration charges (stock_tracked=0) so we never add phantom stock.
        // Failures are logged but do not block the void.
        if (
            !empty($charge['stock_tracked'])
            && in_array($charge['charge_type'], ['food', 'drink'], true)
            && !empty($charge['source_item_id'])
        ) {
            try {
                // A room-service charge booked against a kitchen order follows the kitchen line:
                // prepared food becomes wastage, not a restore (same rule as an 86 / order void).
                $stockOrderId = 0;
                try {
                    $soStmt = $pdo->prepare("SELECT stock_order_id FROM booking_charges WHERE id = ?");
                    $soStmt->execute([$chargeId]);
                    $stockOrderId = (int)$soStmt->fetchColumn();
                } catch (Throwable $soEx) {
                    $stockOrderId = 0; // legacy schema without booking_charges.stock_order_id
                }
                if ($stockOrderId > 0) {
                    if (!function_exists('rh_restore_room_service_charge_stock')) {
                        require_once __DIR__ . '/../admin/includes/restaurant-payment-sync.php';
                    }
                    rh_restore_room_service_charge_stock(
                        $pdo,
                        $stockOrderId,
                        [
                            'id' => $chargeId,
                            'charge_type' => $charge['charge_type'],
                            'source_item_id' => $charge['source_item_id'],
                            'quantity' => $charge['quantity'],
                            'stock_tracked' => $charge['stock_tracked'],
                        ],
                        'Charge voided: ' . $voidReason,
                        $voidedBy
                    );
                } elseif (!restoreStockForMenuItem(
                    (int)$charge['source_item_id'],
                    $charge['charge_type'],
                    (float)$charge['quantity'],
                    'Charge voided: ' . $voidReason,
                    $voidedBy,
                    $chargeId
                )) {
                    error_log("voidBookingCharge stock restore returned false for charge {$chargeId}: stock was not restored, reconcile manually");
                }
            } catch (Throwable $stockEx) {
                error_log("voidBookingCharge stock restore failed for charge {$chargeId}: " . $stockEx->getMessage());
            }
        }

        // The charge's UNSERVED kitchen line goes with it (tracked or not): void + stock flag cleared, so a
        // later 86 / order close cannot settle its stock a second time. A served line is left as it is.
        // Runs after the stock call above (that reads the line status). Order totals: see the block below.
        if (in_array($charge['charge_type'], ['food', 'drink'], true) && !empty($charge['source_item_id'])) {
            try {
                $lineOrderId = 0;
                try {
                    $loStmt = $pdo->prepare("SELECT stock_order_id FROM booking_charges WHERE id = ?");
                    $loStmt->execute([$chargeId]);
                    $lineOrderId = (int)$loStmt->fetchColumn();
                } catch (Throwable $loEx) {
                    $lineOrderId = 0; // legacy schema without booking_charges.stock_order_id
                }
                if ($lineOrderId > 0) {
                    if (!function_exists('rh_close_unserved_line_for_voided_charge')) {
                        require_once __DIR__ . '/../admin/includes/restaurant-payment-sync.php';
                    }
                    $pdo->exec('SAVEPOINT rh_vbc_line');
                    rh_close_unserved_line_for_voided_charge($pdo, $lineOrderId, (int)$charge['source_item_id'], (float)$charge['quantity'], $voidedBy);
                    $pdo->exec('RELEASE SAVEPOINT rh_vbc_line');
                }
            } catch (Throwable $lineEx) {
                if (rh_is_lock_conflict($lineEx)) {
                    throw $lineEx; // the DB already rolled the whole transaction back
                }
                try {
                    $pdo->exec('ROLLBACK TO SAVEPOINT rh_vbc_line');
                } catch (Throwable $spEx) {
                    // savepoint not reached (failed before it): nothing to undo
                }
                error_log("voidBookingCharge kitchen line close failed for charge {$chargeId}: " . $lineEx->getMessage());
                if (function_exists('rh_log_event')) {
                    rh_log_event('pos', 'warning', "Charge #{$chargeId} voided but its unserved kitchen line could not be closed - check the order on the stations.", ['charge_id' => $chargeId, 'error' => $lineEx->getMessage()]);
                }
            }
        }

        // A charge of a CLOSED room-service order (charged to room) takes its money off the order too, so
        // the order total, the Z / End of Day "Charged to room" line and the folio agree (step 9 B3). Same
        // transaction: a DB failure here rolls the whole void back. Logged in the order audit.
        $totOrderId = 0;
        try {
            $toStmt = $pdo->prepare("SELECT stock_order_id FROM booking_charges WHERE id = ?");
            $toStmt->execute([$chargeId]);
            $totOrderId = (int)$toStmt->fetchColumn();
        } catch (Throwable $toEx) {
            $totOrderId = 0; // legacy schema without booking_charges.stock_order_id
        }
        if ($totOrderId > 0) {
            if (!function_exists('rh_lower_order_total_for_voided_charge')) {
                require_once __DIR__ . '/../admin/includes/restaurant-payment-sync.php';
            }
            rh_lower_order_total_for_voided_charge($pdo, $totOrderId, (float)($charge['line_total'] ?? 0), 'Folio charge #' . $chargeId . ' voided: ' . $voidReason, $voidedBy);
        }

        // Recalculate booking financials
        recalculateBookingFinancials($charge['booking_id']);

        // Booking History: who voided which charge, its amount and the reason (step 12). Same transaction.
        // Written as the voider even when the page's $user is someone else / not set (CLI, API).
        if (!function_exists('logBookingAudit') && is_file(__DIR__ . '/../admin/includes/audit-functions.php')) {
            require_once __DIR__ . '/../admin/includes/audit-functions.php';
        }
        // Only when the table exists: creating it here would end the transaction (implicit commit).
        if (function_exists('logBookingAudit') && function_exists('auditTableExists') && auditTableExists($pdo, 'booking_audit_log')) {
            $hadUser = array_key_exists('user', $GLOBALS);
            $prevUser = $hadUser ? $GLOBALS['user'] : null;
            $swapUser = $voidedBy !== null && $voidedBy > 0 && (int)(is_array($prevUser) ? ($prevUser['id'] ?? 0) : 0) !== $voidedBy;
            if ($swapUser) {
                $vu = $pdo->prepare("SELECT id, username, full_name FROM admin_users WHERE id = ?");
                $vu->execute([$voidedBy]);
                $GLOBALS['user'] = $vu->fetch(PDO::FETCH_ASSOC) ?: ['id' => $voidedBy];
            }
            try {
                $amt = round((float)($charge['line_total'] ?? 0), 2);
                logBookingAudit(
                    (int)$charge['booking_id'],
                    'charge_voided',
                    ['voided' => 0, 'line_total' => $amt],
                    ['voided' => 1, 'charge_id' => $chargeId, 'charge_type' => (string)$charge['charge_type'],
                     'description' => (string)($charge['description'] ?? ''), 'line_total' => $amt, 'void_reason' => $voidReason],
                    'Charge #' . $chargeId . ' voided: ' . (string)($charge['description'] ?? '') . ' (' . number_format($amt, 2) . '). Reason: ' . $voidReason
                );
            } finally {
                if ($swapUser) {
                    if ($hadUser) {
                        $GLOBALS['user'] = $prevUser;
                    } else {
                        unset($GLOBALS['user']);
                    }
                }
            }
        }

        $pdo->commit();

        return [
            'success' => true,
            'message' => 'Charge voided successfully'
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("voidBookingCharge error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => 'Failed to void charge: ' . $e->getMessage()
        ];
    }
}

/**
 * Get all charges for a booking (non-voided only by default)
 *
 * @param int $bookingId Booking ID
 * @param bool $includeVoided Include voided charges
 * @return array List of charges
 */
function getBookingCharges(int $bookingId, bool $includeVoided = false): array
{
    global $pdo;

    try {
        $voidedFilter = $includeVoided ? '' : 'AND bc.voided = 0';

        $stmt = $pdo->prepare("
            SELECT
                bc.*,
                mi.item_name AS source_item_name,
                mi.category  AS source_item_category
            FROM booking_charges bc
            LEFT JOIN menu_items mi ON mi.id = bc.source_item_id
            WHERE bc.booking_id = ? {$voidedFilter}
            ORDER BY bc.posted_at ASC, bc.id ASC
        ");

        $stmt->execute([$bookingId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("getBookingCharges error: " . $e->getMessage());
        return [];
    }
}

/**
 * Hotel setting group_noshow_charge (Hotel Settings > Refunds & cancellations; code default '0' = Off, never seeded):
 * what a room that is part of a group (2+ rooms) is charged when it becomes a no-show or expires.
 * Returns '' (Off: today's behaviour, the room keeps billing its booked stay) or 'none' / 'first_night' / 'full'.
 * Reads the in-memory setting first, then getSetting(); a read error = Off.
 */
function rh_group_noshow_charge_mode(): string
{
    global $pdo;
    $v = null;
    if (isset($GLOBALS['_SITE_SETTINGS']['group_noshow_charge'])) {
        $v = $GLOBALS['_SITE_SETTINGS']['group_noshow_charge'];
    } elseif (function_exists('getCache')) {
        $v = getSetting('group_noshow_charge', '0');
    } else {
        // Very early in the request (the expiry sweeps): read the row directly.
        try {
            $st = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'group_noshow_charge'");
            $st->execute();
            $v = $st->fetchColumn();
        } catch (Throwable $e) {
            return '';
        }
    }
    $v = is_string($v) ? trim($v) : '';
    return in_array($v, ['none', 'first_night', 'full'], true) ? $v : '';
}

/** The idempotency tag a group no-show / expiry charge carries at the end of its folio description. */
function rh_noshow_fee_tag(int $bookingId): string
{
    return '[noshow-fee:' . $bookingId . ']';
}

/**
 * The tag a "kept for unused nights" folio row carries at the end of its description (group bookings plan A3, D-R1a).
 * Every cut posts its own row with the same tag; readers SUM the live (not voided) rows per row.
 */
function rh_unused_nights_tag(int $bookingId): string
{
    return '[unused-nights:' . $bookingId . ']';
}

/**
 * A folio charge description as people see it: drops a trailing no-show / expiry tag ("[noshow-fee:<id>]") or a
 * kept-for-unused-nights tag ("[unused-nights:<id>]") and nothing else. Display only: the stored description keeps
 * the tag (it is the key the levy readers match).
 */
function rh_charge_display_desc(?string $desc): string
{
    $desc = (string)$desc;
    $out = preg_replace('/\s*\[(?:noshow-fee|unused-nights):\d+\]\s*$/', '', $desc);
    return $out === null ? $desc : $out;
}

/**
 * VAT / levy inside an amount kept for unused nights, on a basis that does not move when the stay is cut or extended:
 * the booking's ROOM part only (packages carry no levy and are not nights) - room VAT and levy as a share of the room
 * gross, scaled so a fee larger than what is left of the stay is never capped (rh_room_night_share caps at 1.0). Pure.
 * @return array{gross:float,vat:float,levy:float,net:float}
 */
function rh_unused_nights_share(array $b, float $amount): array
{
    $amount = round(max(0.0, $amount), 2);
    $split = rh_booked_stay_split($b);
    $roomGross = (float)$split['room_gross'];
    $pkgVat = 0.0;
    if ((float)$split['package_gross'] > 0) {
        if (!function_exists('rh_stay_totals')) {
            require_once __DIR__ . '/../includes/pricing.php';
        }
        $pkgVat = (float)rh_stay_totals((float)$split['package_gross'], 'price', false)['vat'];
    }
    $roomVat = max(0.0, (float)($b['vat_amount'] ?? 0) - $pkgVat);
    $levy = max(0.0, (float)($b['tourism_levy_amount'] ?? 0));
    if ($amount <= 0 || $roomGross <= BALANCE_TOLERANCE) {
        return ['gross' => $amount, 'vat' => 0.0, 'levy' => 0.0, 'net' => $amount];
    }
    $k = max(1.0, ceil($amount / $roomGross));
    return rh_room_night_share(['total_with_vat' => $roomGross * $k, 'vat_amount' => $roomVat * $k, 'tourism_levy_amount' => $levy * $k], $amount);
}

/**
 * Tourism levy inside a booking's live "kept for unused nights" rows (any status), worked out row by row (the invoice
 * does the same, so the two always agree to the cent). 0 when none. Read-only.
 */
function rh_unused_nights_levy(PDO $pdo, array $b): float
{
    $bookingId = (int)($b['id'] ?? 0);
    if ($bookingId <= 0 || (float)($b['tourism_levy_amount'] ?? 0) <= 0) {
        return 0.0;
    }
    try {
        $st = $pdo->prepare('SELECT line_total FROM booking_charges WHERE booking_id = ? AND voided = 0 AND description LIKE ?');
        $st->execute([$bookingId, '%' . rh_unused_nights_tag($bookingId)]);
        $sum = 0.0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $lt) {
            $sum += rh_unused_nights_share($b, (float)$lt)['levy'];
        }
        return round($sum, 2);
    } catch (Throwable $e) {
        error_log('rh_unused_nights_levy: ' . $e->getMessage());
        return 0.0;
    }
}

/**
 * Owner 2026-11-14 ("Like a room night"): a part of a booking's booked stay billed on its own - the night kept on a
 * cancellation, a group no-show / expiry charge - is taxed like a room night: its VAT and tourism levy are the same
 * share of $amount as the booking's stored VAT and levy are of its stored gross (total_with_vat, else total_amount +
 * vat_amount). The stored figures follow vat_pricing_mode as the booking was priced (VAT off = 0 VAT). Pure.
 * vat and levy are rounded; net = amount - vat - levy, so the three always add up to the amount exactly.
 * @return array{gross:float,vat:float,levy:float,net:float}
 */
function rh_room_night_share(array $b, float $amount): array
{
    $amount = round(max(0.0, $amount), 2);
    $gross = (float)($b['total_with_vat'] ?? 0);
    if ($gross <= 0) {
        $gross = (float)($b['total_amount'] ?? 0) + (float)($b['vat_amount'] ?? 0);
    }
    $vat = 0.0;
    $levy = 0.0;
    if ($amount > 0 && $gross > BALANCE_TOLERANCE) {
        $ratio = min(1.0, $amount / $gross);
        $vat = round(max(0.0, (float)($b['vat_amount'] ?? 0)) * $ratio, 2);
        $levy = round(max(0.0, (float)($b['tourism_levy_amount'] ?? 0)) * $ratio, 2);
        $vat = min($vat, $amount);
        $levy = min($levy, round($amount - $vat, 2));
    }
    return ['gross' => $amount, 'vat' => $vat, 'levy' => $levy, 'net' => round($amount - $vat - $levy, 2)];
}

/**
 * Badge text for a cancelled booking that still owes money (its kept fee / unpaid extras: amount_due above
 * BALANCE_TOLERANCE, owner 2026-11-14): "Cancelled - fee owed". '' for anything else, so the caller keeps its own
 * label. Plain text; the caller escapes it. Pure.
 */
function rh_cancelled_fee_owed_label(?string $status, $amountDue = 0): string
{
    return strtolower(trim((string)$status)) === 'cancelled' && round((float)$amountDue, 2) > BALANCE_TOLERANCE
        ? 'Cancelled - fee owed' : '';
}

/**
 * The tourism levy inside a booking's group no-show / expiry charge (owner 2026-11-14: taxed like a room night). The
 * charge row stores its VAT; its levy share is worked out from the booking's stored levy (rh_room_night_share on the
 * row's line_total), so the levy line includes it. 0 when the booking has no live (not voided) tagged row. Read-only.
 * $b: the bookings row (id, total_with_vat / total_amount + vat_amount, tourism_levy_amount).
 */
function rh_noshow_fee_levy(PDO $pdo, array $b): float
{
    $bookingId = (int)($b['id'] ?? 0);
    if ($bookingId <= 0 || (float)($b['tourism_levy_amount'] ?? 0) <= 0) {
        return 0.0;
    }
    try {
        $st = $pdo->prepare('SELECT COALESCE(SUM(line_total), 0) FROM booking_charges WHERE booking_id = ? AND voided = 0 AND description LIKE ?');
        $st->execute([$bookingId, '%' . rh_noshow_fee_tag($bookingId)]);
        $fee = (float)$st->fetchColumn();
    } catch (Throwable $e) {
        error_log('rh_noshow_fee_levy: ' . $e->getMessage());
        return 0.0;
    }
    return $fee > BALANCE_TOLERANCE ? rh_room_night_share($b, $fee)['levy'] : 0.0;
}

/**
 * True when the booking carries its group no-show / expiry charge row (voided or not: a voided row = charged nothing).
 * Such a no-show / expired room bills from its folio charges only; its booked stay is no longer billed.
 */
function rh_noshow_fee_tagged(PDO $pdo, int $bookingId): bool
{
    if ($bookingId <= 0) {
        return false;
    }
    try {
        $st = $pdo->prepare('SELECT 1 FROM booking_charges WHERE booking_id = ? AND description LIKE ? LIMIT 1');
        $st->execute([$bookingId, '%' . rh_noshow_fee_tag($bookingId)]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        error_log('rh_noshow_fee_tagged: ' . $e->getMessage());
        return false;
    }
}

/**
 * The group no-show / expiry charge for one booking row under a mode ('none' / 'first_night' / 'full'), worked out only
 * (pure, nothing read or written): first night = booked total incl. VAT and levy / nights, with its VAT share; full = the
 * booked total with its VAT; 'none' or anything under BALANCE_TOLERANCE = 0. 'gross' = the booked stay it replaces.
 * @return array{amount:float,vat:float,gross:float}
 */
function rh_group_noshow_fee_amount(array $b, string $mode): array
{
    $gross = (float)($b['total_with_vat'] ?? 0);
    if ($gross <= 0) {
        $gross = (float)($b['total_amount'] ?? 0) + (float)($b['vat_amount'] ?? 0);
    }
    $gross = max(0.0, $gross);
    $vat = max(0.0, (float)($b['vat_amount'] ?? 0));
    $nights = max(1, (int)($b['number_of_nights'] ?? 1));
    $amount = 0.0;
    $vatPart = 0.0;
    if ($mode === 'first_night') {
        // Same basis as the no-show refund's first night: booked total incl. VAT and levy / nights.
        $amount = round(min($gross, $gross / $nights), 2);
        $vatPart = round(min($amount, $vat / $nights), 2);
    } elseif ($mode === 'full') {
        $amount = round($gross, 2);
        $vatPart = round(min($amount, $vat), 2);
    }
    if ($amount <= BALANCE_TOLERANCE) {
        $amount = 0.0;
        $vatPart = 0.0;
    }
    return ['amount' => $amount, 'vat' => $vatPart, 'gross' => $gross];
}

/**
 * Read-only: would this booking row get the group no-show / expiry charge? True for a booking not deleted, not already
 * charged (rh_noshow_fee_tagged) and part of a group of 2+ rooms not deleted (root = primary_booking_id ?: id). The
 * status is not checked here (a preview runs before the no-show); the setting is not checked either.
 */
function rh_group_noshow_fee_applies(PDO $pdo, array $b): bool
{
    $bookingId = (int)($b['id'] ?? 0);
    if ($bookingId <= 0 || !empty($b['deleted_at']) || rh_noshow_fee_tagged($pdo, $bookingId)) {
        return false;
    }
    $root = (int)($b['primary_booking_id'] ?? 0) > 0 ? (int)$b['primary_booking_id'] : $bookingId;
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE (id = ? OR primary_booking_id = ?) AND deleted_at IS NULL');
    $cnt->execute([$root, $root]);
    return (int)$cnt->fetchColumn() >= 2;
}

/**
 * The one INSERT behind a tagged no-show / expiry charge row (group_noshow_charge and the cancellation policy's no-show
 * charge). $b: the locked bookings row (id, vat_rate). A zero amount (<= BALANCE_TOLERANCE) is stored VOIDED with
 * $zeroReason, so it is never money anywhere but still marks the room as charged. The caller recalculates and logs.
 */
function rh_noshow_fee_insert_row(PDO $pdo, array $b, string $desc, float $amount, float $vatPart, int $userId, string $zeroReason): void
{
    $isZero = $amount <= BALANCE_TOLERANCE;
    $ins = $pdo->prepare("INSERT INTO booking_charges (booking_id, charge_type, description, quantity, unit_price, line_subtotal, vat_rate, vat_amount, line_total,
            posted_at, added_by, voided, voided_at, void_reason, voided_by)
        VALUES (?, 'other', ?, 1, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)");
    $ins->execute([(int)$b['id'], $desc, $amount, round($amount - $vatPart, 2), $vatPart > 0 ? (float)($b['vat_rate'] ?? 0) : 0, $vatPart, $amount,
        $userId > 0 ? $userId : null, $isZero ? 1 : 0, $isZero ? date('Y-m-d H:i:s') : null,
        $isZero ? $zeroReason : null, $isZero && $userId > 0 ? $userId : null]);
}

/**
 * Group no-show / expiry charge (setting group_noshow_charge). Call right after a booking's status became 'no-show' or
 * 'expired'. Off: returns at once, nothing read or written. On, for a room of a group (2+ rooms not deleted, counted
 * now and frozen by the row): posts ONE folio row tagged rh_noshow_fee_tag() - first night (booked total incl. VAT
 * and levy / nights, its VAT share) or the full booked stay; "none" (or a zero amount) is stored as a VOIDED zero row,
 * so it is never money anywhere but still marks the room as charged nothing. Never posts twice (tag checked under the
 * booking row lock). Recalculates the balance and writes the booking history (actor: the user, or system).
 * Inside a caller's transaction it runs behind a savepoint, else in its own; any failure is rolled back, logged and
 * reported in 'error' - it never throws, so a no-show or an expiry always stands.
 * @return array{posted:bool,mode:string,amount:float,error:string}
 */
function rh_group_noshow_fee_apply(PDO $pdo, int $bookingId, string $event, int $userId = 0, string $userName = ''): array
{
    $out = ['posted' => false, 'mode' => '', 'amount' => 0.0, 'error' => ''];
    $mode = rh_group_noshow_charge_mode();
    if ($mode === '') {
        return $out;
    }
    $out['mode'] = $mode;
    if ($bookingId <= 0 || !in_array($event, ['no-show', 'expired'], true)) {
        return $out;
    }
    $inTx = $pdo->inTransaction();
    $sp = 'rh_group_noshow_fee';
    try {
        if ($inTx) {
            $pdo->exec('SAVEPOINT ' . $sp);
        } else {
            $pdo->beginTransaction();
        }
        $st = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
        $st->execute([$bookingId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        $go = $b && (string)$b['status'] === $event && rh_group_noshow_fee_applies($pdo, $b);
        if ($go) {
            $fee = rh_group_noshow_fee_amount($b, $mode);
            $gross = $fee['gross'];
            $amount = $fee['amount'];
            $vatPart = $fee['vat'];
            $isZero = $amount <= BALANCE_TOLERANCE;
            $what = ['none' => 'no charge', 'first_night' => 'first night', 'full' => 'full stay'][$isZero ? 'none' : $mode];
            $desc = ($event === 'no-show' ? 'No-show charge' : 'Expired booking charge') . ' - ' . $what . ' ' . rh_noshow_fee_tag($bookingId);
            rh_noshow_fee_insert_row($pdo, $b, $desc, $amount, $vatPart, $userId, 'Group no-show / expiry setting: no charge');
            if (!recalculateBookingFinancials($bookingId)) {
                throw new RuntimeException('Could not recalculate the booking balance.');
            }
            if (!function_exists('logBookingEvent') && is_file(__DIR__ . '/../includes/booking-timeline.php')) {
                require_once __DIR__ . '/../includes/booking-timeline.php';
            }
            if (function_exists('logBookingEvent')) {
                $was = round($gross, 2);
                logBookingEvent($bookingId, (string)($b['booking_reference'] ?? ''), $event === 'no-show' ? 'No-show charge posted' : 'Expiry charge posted', 'financial',
                    'Part of a group: the room is no longer billed its booked stay (' . number_format($was, 2) . '); charged '
                    . ($isZero ? 'nothing' : number_format($amount, 2) . ' (' . $what . ')') . ' under the hotel setting.',
                    'room bill ' . number_format($was, 2), 'charge ' . number_format($amount, 2),
                    $userId > 0 ? 'admin' : 'system', $userId > 0 ? $userId : null, $userId > 0 ? ($userName !== '' ? $userName : null) : 'System');
            }
            $out['posted'] = true;
            $out['amount'] = $amount;
        }
        if ($inTx) {
            $pdo->exec('RELEASE SAVEPOINT ' . $sp);
        } else {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        try {
            if ($inTx) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $sp);
                $pdo->exec('RELEASE SAVEPOINT ' . $sp);
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable $e2) {
            error_log('rh_group_noshow_fee_apply rollback: ' . $e2->getMessage());
        }
        error_log('rh_group_noshow_fee_apply failed for booking ' . $bookingId . ': ' . $e->getMessage());
        $out['posted'] = false;
        $out['amount'] = 0.0;
        $out['error'] = $e->getMessage();
    }
    return $out;
}

/**
 * Get booking folio summary with totals breakdown
 *
 * @param int $bookingId Booking ID
 * @return array Folio summary
 */
function getBookingFolioSummary(int $bookingId): array
{
    global $pdo;

    try {
        // Get booking base amount
        $bookingStmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ?");
        $bookingStmt->execute([$bookingId]);
        $booking = $bookingStmt->fetch(PDO::FETCH_ASSOC);

        if (!$booking) {
            return ['error' => 'Booking not found'];
        }

        // Get charges summary
        $chargesStmt = $pdo->prepare("
            SELECT
                charge_type,
                COUNT(*) as item_count,
                SUM(line_subtotal) as total_subtotal,
                SUM(vat_amount) as total_vat,
                SUM(line_total) as total_amount
            FROM booking_charges
            WHERE booking_id = ? AND voided = 0
            GROUP BY charge_type
            ORDER BY charge_type
        ");
        $chargesStmt->execute([$bookingId]);
        $chargesByType = $chargesStmt->fetchAll(PDO::FETCH_ASSOC);

        // Get totals
        $totalsStmt = $pdo->prepare("
            SELECT
                SUM(line_subtotal) as folio_subtotal,
                SUM(vat_amount) as folio_vat,
                SUM(line_total) as folio_total,
                COUNT(*) as total_items
            FROM booking_charges
            WHERE booking_id = ? AND voided = 0
        ");
        $totalsStmt->execute([$bookingId]);
        $folioTotals = $totalsStmt->fetch(PDO::FETCH_ASSOC);

        // Get payments — include positive completed payments and subtract completed/processing refunds
        $paymentsStmt = $pdo->prepare("
            SELECT
                SUM(CASE
                    WHEN payment_status IN ('completed', 'paid', 'refunded', 'partially_refunded') AND COALESCE(payment_type, '') != 'refund' THEN total_amount
                    WHEN payment_type = 'refund' AND refund_status IN ('completed', 'processing') THEN -total_amount
                    ELSE 0
                END) as total_paid
            FROM payments
            WHERE booking_type = 'room' AND booking_id = ? AND deleted_at IS NULL
        ");
        $paymentsStmt->execute([$bookingId]);
        $payments = $paymentsStmt->fetch(PDO::FETCH_ASSOC);

        // Calculate final totals
        $baseGross = (float)($booking['total_with_vat'] ?? 0);
        if ($baseGross <= 0) {
            $baseGross = (float)$booking['total_amount'] + (float)($booking['vat_amount'] ?? 0);
        }
        $baseNet = (float)($booking['total_amount'] ?? 0);
        $baseVat = (float)($booking['vat_amount'] ?? 0);
        $baseLevy = max(0.0, (float)($booking['tourism_levy_amount'] ?? 0));
        $extrasLevy = 0.0;
        // Cancelled: bill only what was retained on cancellation (mirrors
        // recalculateBookingFinancials); original totals stay as history. The kept amount is taxed like a room night
        // (owner 2026-11-14): its VAT and levy are the booking's own share (rh_room_night_share); the gross is unchanged.
        if (($booking['status'] ?? '') === 'cancelled') {
            $retained = max(0.0, (float)($booking['cancellation_retained_amount'] ?? 0));
            $kept = rh_room_night_share($booking, $retained);
            $baseGross = $retained;
            $baseVat = $kept['vat'];
            $baseNet = round($baseGross - $baseVat, 2);
            $baseLevy = $kept['levy'];
        } elseif (in_array(($booking['status'] ?? ''), ['no-show', 'expired'], true) && rh_noshow_fee_tagged($pdo, $bookingId)) {
            // A group room charged under group_noshow_charge: billed from its folio charges only (the tagged row). That
            // charge carries its levy share like a room night (rh_noshow_fee_levy): it is in the extras, not the base.
            $baseGross = 0.0;
            $baseNet = 0.0;
            $baseVat = 0.0;
            $baseLevy = 0.0;
            $extrasLevy = rh_noshow_fee_levy($pdo, $booking);
        } elseif (($booking['status'] ?? '') === 'expired') {
            // Expired before it was confirmed (no group no-show charge): the booked stay is never owed. Its rates stay on
            // the booking as history; folio charges, if any, stay billable.
            $baseGross = 0.0;
            $baseNet = 0.0;
            $baseVat = 0.0;
            $baseLevy = 0.0;
        }
        // Kept for unused nights (D-R1a, any status): its levy share is in the extras like the no-show charge's.
        $extrasLevy = round($extrasLevy + rh_unused_nights_levy($pdo, $booking), 2);
        $extrasSubtotal = (float)($folioTotals['folio_subtotal'] ?? 0);
        $extrasVat = (float)($folioTotals['folio_vat'] ?? 0);
        $extrasTotal = (float)($folioTotals['folio_total'] ?? 0);

        $totalSubtotal = $baseNet + $extrasSubtotal;   // net + net
        $totalVat      = $baseVat + $extrasVat;        // base VAT + extras VAT
        $grandTotal    = $baseGross + $extrasTotal;    // gross base + gross extras

        $amountPaid = max(0.0, (float)($payments['total_paid'] ?? 0));
        $balanceDue = max(0, $grandTotal - $amountPaid);

        return [
            'booking_base_amount' => $baseGross,
            'extras_subtotal' => $extrasSubtotal,
            'extras_vat' => $extrasVat,
            'extras_total' => $extrasTotal,
            'total_subtotal' => $totalSubtotal,
            'total_vat' => $totalVat,
            'grand_total' => $grandTotal,
            'amount_paid' => $amountPaid,
            'balance_due' => $balanceDue,
            'charges_by_type' => $chargesByType,
            'total_items' => (int)($folioTotals['total_items'] ?? 0),
            // Tourism levy inside these figures (levy sits in total_subtotal, outside the VAT): the booked stay's levy
            // (a cancelled booking: the kept amount's share), plus the levy share of a group no-show / expiry charge.
            'base_levy' => round($baseLevy, 2),
            'extras_levy' => round($extrasLevy, 2),
            'total_levy' => round($baseLevy + $extrasLevy, 2),
        ];
    } catch (PDOException $e) {
        error_log("getBookingFolioSummary error: " . $e->getMessage());
        return ['error' => 'Database error'];
    }
}

/**
 * Booking History row for a payment status change made by recalculateBookingFinancials() (step 8i): booking_audit_log
 * action 'payment_status_changed', old -> new payment_status, the staff member signed in (else System), and the paid /
 * owed figures behind it. Plain INSERT only (never CREATE TABLE: DDL would commit the caller's transaction); skipped
 * when the table is missing; any failure is logged and ignored.
 */
function rh_log_payment_status_change(PDO $pdo, array $booking, string $old, string $new, float $paid, float $due): void
{
    static $hasTable = [];
    try {
        $k = spl_object_id($pdo);
        if (!isset($hasTable[$k])) {
            $hasTable[$k] = (bool)$pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'booking_audit_log' LIMIT 1")->fetchColumn();
        }
        if (!$hasTable[$k]) {
            return;
        }
        $u = (isset($GLOBALS['user']) && is_array($GLOBALS['user'])) ? $GLOBALS['user'] : [];
        $byId = isset($u['id']) ? (int)$u['id'] : (isset($_SESSION['admin_user_id']) ? (int)$_SESSION['admin_user_id'] : null);
        $byName = (string)($u['full_name'] ?? $u['username'] ?? $_SESSION['admin_full_name'] ?? $_SESSION['admin_username'] ?? '');
        if ($byName === '' && !$byId) {
            $byName = 'System';
        }
        $cur = function_exists('getSetting') ? trim((string)getSetting('currency_symbol', 'MWK')) : 'MWK';
        $cur = $cur !== '' ? $cur : 'MWK';
        $note = 'Follows the money: paid so far ' . $cur . ' ' . number_format($paid, 2) . ', balance due ' . $cur . ' ' . number_format($due, 2) . '.';
        $pdo->prepare("INSERT INTO booking_audit_log
                (booking_id, booking_reference, action, old_values, new_values, changed_fields, note, performed_by, performed_by_name, ip_address, user_agent)
                VALUES (?, ?, 'payment_status_changed', ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                (int)$booking['id'],
                ($booking['booking_reference'] ?? '') !== '' ? (string)$booking['booking_reference'] : null,
                json_encode(['payment_status' => $old]),
                json_encode(['payment_status' => $new]),
                json_encode(['payment_status']),
                $note,
                $byId ?: null,
                $byName !== '' ? $byName : null,
                $_SERVER['REMOTE_ADDR'] ?? null,
                substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500) ?: null,
            ]);
    } catch (Throwable $e) {
        error_log('rh_log_payment_status_change: ' . $e->getMessage());
    }
}

/**
 * Recalculate booking financials based on room base + active charges
 * This is called automatically when charges are added/voided
 *
 * @param int $bookingId Booking ID
 * @return bool Success status
 */
function recalculateBookingFinancials(int $bookingId): bool
{
    global $pdo;

    try {
        // Get current booking (lock the row when inside a caller's transaction so
        // concurrent payment/charge writers serialise on the recalculation)
        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ?" . ($pdo->inTransaction() ? " FOR UPDATE" : ""));
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$booking) {
            return false;
        }

        // Calculate folio charges total
        $chargesStmt = $pdo->prepare("
            SELECT
                SUM(line_subtotal) as charges_subtotal,
                SUM(vat_amount) as charges_vat,
                SUM(line_total) as charges_total
            FROM booking_charges
            WHERE booking_id = ? AND voided = 0
        ");
        $chargesStmt->execute([$bookingId]);
        $charges = $chargesStmt->fetch(PDO::FETCH_ASSOC);

        $baseAmount = (float)$booking['total_amount'];
        $chargesSubtotal = (float)($charges['charges_subtotal'] ?? 0);
        $chargesVat = (float)($charges['charges_vat'] ?? 0);
        $chargesTotal = (float)($charges['charges_total'] ?? 0);

        // Get payments — include positive completed payments and subtract completed/processing refunds
        $paymentsStmt = $pdo->prepare("
            SELECT
                SUM(CASE
                    WHEN payment_status IN ('completed', 'paid', 'refunded', 'partially_refunded') AND COALESCE(payment_type, '') != 'refund' THEN total_amount
                    WHEN payment_type = 'refund' AND refund_status IN ('completed', 'processing') THEN -total_amount
                    ELSE 0
                END) as total_paid,
                SUM(CASE WHEN payment_type = 'refund' AND refund_status IN ('completed', 'processing') THEN total_amount ELSE 0 END) as total_refunded,
                MAX(CASE WHEN payment_status IN ('completed', 'paid', 'refunded', 'partially_refunded') AND COALESCE(payment_type, '') != 'refund' THEN payment_date ELSE NULL END) as last_payment_date
            FROM payments
            WHERE booking_type = 'room' AND booking_id = ? AND deleted_at IS NULL
        ");
        $paymentsStmt->execute([$bookingId]);
        $payments = $paymentsStmt->fetch(PDO::FETCH_ASSOC);

        $amountPaid = max(0.0, (float)($payments['total_paid'] ?? 0));

        // Calculate totals
        // Note: Base amount already includes VAT from bookings table
        // Charges have their own VAT calculated
        $baseTotalWithVat = (float)($booking['total_with_vat'] ?? 0);
        if ($baseTotalWithVat <= 0) {
            $baseTotalWithVat = $baseAmount + (float)($booking['vat_amount'] ?? 0);
        }
        // NOTE: bookings.total_amount and bookings.vat_amount deliberately stay as the
        // ROOM-only figures — folio charges are tracked separately in
        // folio_charges_total, and adjustBookingDates() relies on that split. Do not be
        // tempted to fold $chargesSubtotal / $chargesVat back into those columns; the
        // balance below is what reflects the full bill.
        // Cancelled bookings: the room bill is whatever was retained on cancellation
        // (cancellation_retained_amount; NULL = bill voided = 0). The original
        // total_amount / total_with_vat stay untouched as history. Folio charges already
        // posted and not voided remain billable.
        // A group room charged under group_noshow_charge (no-show / expired with its tagged row): billed from its folio
        // charges only, its booked stay no longer billed (getBookingFolioSummary does the same).
        // Expired without that charge: the booked stay is never owed (unpaid hold, not a debt); folio charges stay billable.
        $baseReplaced = ($booking['status'] ?? '') === 'cancelled';
        if (($booking['status'] ?? '') === 'cancelled') {
            $baseTotalWithVat = max(0.0, (float)($booking['cancellation_retained_amount'] ?? 0));
        } elseif (in_array(($booking['status'] ?? ''), ['no-show', 'expired'], true) && rh_noshow_fee_tagged($pdo, $bookingId)) {
            $baseTotalWithVat = 0.0;
            $baseReplaced = true;
        } elseif (($booking['status'] ?? '') === 'expired') {
            $baseTotalWithVat = 0.0;
            $baseReplaced = true;
        }
        $totalWithVat = $baseTotalWithVat + $chargesTotal; // charges_total already includes VAT
        $balance = $totalWithVat - $amountPaid;
        $amountDue = max(0, $balance);
        // Overpayment is money owed back to the guest. Keep it on the booking so it
        // stays correct as charges and payments move — otherwise a credit written by
        // adjustBookingDates() would go stale the moment a folio charge is added.
        $creditBalance = $balance < -BALANCE_TOLERANCE ? round(-$balance, 2) : 0.00;
        // One rule (includes/booking-pay-state.php, step 8i): paid / partial / unpaid from the money; a cancelled bill
        // with nothing billed and nothing paid is unpaid; one whose money all went back out is refunded.
        $paymentStatus = rh_pay_state_key($amountPaid, $amountDue, $baseReplaced, $totalWithVat,
            (float)($payments['total_refunded'] ?? 0) > BALANCE_TOLERANCE);

        // Update booking
        $updateStmt = $pdo->prepare("
            UPDATE bookings
            SET amount_paid = ?,
                amount_due = ?,
                credit_balance = ?,
                folio_charges_total = ?,
                last_payment_date = ?,
                payment_status = ?,
                updated_at = NOW()
            WHERE id = ?
        ");

        $updateStmt->execute([
            $amountPaid,
            $amountDue,
            $creditBalance,
            $chargesTotal,
            $payments['last_payment_date'] ?? null,
            $paymentStatus,
            $bookingId
        ]);

        // Booking History: the payment status moved (a payment, refund, charge, reprice, extend, room change or
        // cancellation changed the money). Who / when / old -> new; a failed log never fails the recalculation.
        $oldPaymentStatus = (string)($booking['payment_status'] ?? '');
        if ($oldPaymentStatus !== $paymentStatus) {
            rh_log_payment_status_change($pdo, $booking, $oldPaymentStatus, $paymentStatus, $amountPaid, $amountDue);
        }

        return true;
    } catch (PDOException $e) {
        error_log("recalculateBookingFinancials error: " . $e->getMessage());
        return false;
    }
}

/**
 * Tourism levy for bookings created between $startDate and $endDate (Y-m-d), after refunds ("levy follows the money").
 * Levy share = bookings.tourism_levy_amount / total_with_vat. Canonical net-paid rule (paid rows in
 * completed/paid/refunded/partially_refunded, refunds with refund_status completed/processing).
 *  - live bookings (not cancelled / expired / no-show): levy minus the levy share of their refunds;
 *  - cancelled / no-show bookings: levy share of (paid - refunded) when > 0 (e.g. first night kept), capped at the levy;
 *  - expired bookings count nothing. Zero-gross bookings count nothing (BALANCE_TOLERANCE guard).
 */
function rh_tourism_levy_for_period(PDO $pdo, string $startDate, string $endDate): float
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(ROUND(CASE
                WHEN b.tourism_levy_amount <= 0 OR b.total_with_vat <= :tol1 THEN 0
                WHEN b.status = 'expired' THEN 0
                WHEN b.status IN ('cancelled','no-show')
                    THEN LEAST(b.tourism_levy_amount, GREATEST(0, COALESCE(p.paid,0) - COALESCE(p.refunded,0)) * b.tourism_levy_amount / b.total_with_vat)
                ELSE GREATEST(0, b.tourism_levy_amount - COALESCE(p.refunded,0) * b.tourism_levy_amount / b.total_with_vat)
            END, 2)), 0)
        FROM bookings b
        LEFT JOIN (
            SELECT booking_id,
                   SUM(CASE WHEN COALESCE(payment_type,'') <> 'refund' AND payment_status IN ('completed','paid','refunded','partially_refunded') THEN total_amount ELSE 0 END) AS paid,
                   SUM(CASE WHEN payment_type = 'refund' AND refund_status IN ('completed','processing') THEN total_amount ELSE 0 END) AS refunded
            FROM payments
            WHERE booking_type = 'room' AND deleted_at IS NULL
            GROUP BY booking_id
        ) p ON p.booking_id = b.id
        WHERE b.deleted_at IS NULL AND DATE(b.created_at) BETWEEN :s AND :e");
    $stmt->execute([':tol1' => BALANCE_TOLERANCE, ':s' => $startDate, ':e' => $endDate]);
    return round((float)$stmt->fetchColumn(), 2);
}

/**
 * Split one refund of $refundGross (the full amount paid back, tax included) into its VAT and
 * net parts, pro rata to the ORIGINAL payment's own vat_amount / total_amount. The refund mirrors
 * the sale: a booking payment stores the nominal vat_rate but a vat_amount diluted by the tourism
 * levy (gross = net x (1 + vat% + levy%)), so rate / (100 + rate) would hand back too much VAT.
 * Falls back to the rate formula only when the original row carries no vat_amount at all.
 * 'net' is "everything that is not VAT" (levy stays in it), matching payments.payment_amount.
 * The cash paid out is always $refundGross; this only reverses the VAT line.
 *
 * @param array $origPayment payments row: total_amount, vat_amount, vat_rate
 * @return array{vat:float,net:float,rate:float}
 */
function rh_refund_vat_split(array $origPayment, float $refundGross): array
{
    $refundGross = round($refundGross, 2);
    $rate = (float)($origPayment['vat_rate'] ?? 0);
    if ($refundGross <= 0) {
        return ['vat' => 0.0, 'net' => $refundGross, 'rate' => $rate];
    }
    $origTotal = (float)($origPayment['total_amount'] ?? 0);
    if (isset($origPayment['vat_amount']) && $origPayment['vat_amount'] !== null && $origPayment['vat_amount'] !== '') {
        $vat = $origTotal > BALANCE_TOLERANCE
            ? round($refundGross * ((float)$origPayment['vat_amount'] / $origTotal), 2)
            : 0.0;
    } else {
        $vat = $rate > 0 ? round($refundGross * ($rate / (100 + $rate)), 2) : 0.0;
    }
    $vat = max(0.0, min($vat, $refundGross));
    return ['vat' => $vat, 'net' => round($refundGross - $vat, 2), 'rate' => $rate];
}

/**
 * Split a room-booking refund across the original payments that still have a
 * refundable balance (newest payment first). Remaining refundable per payment =
 * its gross total_amount minus refund rows against it that are pending,
 * processing or completed (same reservation rule as admin/payment-refund.php).
 * The total is capped at what can actually be refunded, so it never exceeds net
 * paid. Pass $lock=true inside a transaction to lock the payment rows.
 *
 * $scope: 'cash' (default) skips payments made by credit note - those are never paid back in
 * cash, the credit goes back to the note (see rh_refund_credit_note_payments); 'credit_note'
 * returns only the credit-note payments; 'any' returns everything (moving paid money into a new
 * credit note, which is not a cash payout).
 *
 * @return array<int, array{payment: array, amount: float}> one entry per original payment
 */
function allocateBookingRefunds(PDO $pdo, int $bookingId, float $amount, bool $lock = false, string $scope = 'cash'): array
{
    if ($amount <= BALANCE_TOLERANCE) {
        return [];
    }
    $scopeSql = $scope === 'credit_note'
        ? "AND p.payment_method = 'credit_note'"
        : ($scope === 'any' ? '' : "AND COALESCE(p.payment_method, '') <> 'credit_note'");
    $stmt = $pdo->prepare("
        SELECT p.id, p.payment_method, p.booking_type, p.booking_id, p.booking_reference, p.payment_amount, p.vat_rate, p.vat_amount, p.total_amount, p.credit_note_id,
               COALESCE((
                   SELECT SUM(COALESCE(r.refund_amount, r.total_amount))
                   FROM payments r
                   WHERE r.original_payment_id = p.id AND r.payment_type = 'refund'
                     AND r.refund_status IN ('completed','processing','pending') AND r.deleted_at IS NULL
               ), 0) AS already_refunded
        FROM payments p
        WHERE p.booking_type = 'room' AND p.booking_id = ?
          AND COALESCE(p.payment_type, '') <> 'refund'
          AND p.payment_status IN ('completed','paid','refunded','partially_refunded')
          AND p.deleted_at IS NULL
          {$scopeSql}
        ORDER BY p.payment_date DESC, p.id DESC
        " . ($lock ? "FOR UPDATE" : ""));
    $stmt->execute([$bookingId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Company pays later (migration 084, fix 2026-11-13): on an on-account booking the money goes back to whoever paid it.
    // The company's payments first, up to the company's overpaid share; the guest's own payments only for the guest's
    // overpaid share. Entries then also carry 'payer' => 'company' | 'guest'. Not on account: newest first, as before.
    if ($scope !== 'credit_note') {
        if (!function_exists('rh_billing_refund_plan') && is_file(__DIR__ . '/../includes/billing-accounts.php')) {
            require_once __DIR__ . '/../includes/billing-accounts.php';
        }
        if (function_exists('rh_billing_refund_plan')) {
            $plan = rh_billing_refund_plan($pdo, $bookingId, $rows, round($amount, 2));
            if ($plan !== null) {
                return $plan;
            }
        }
    }

    $out = [];
    $left = round($amount, 2);
    foreach ($rows as $p) {
        if ($left <= BALANCE_TOLERANCE) {
            break;
        }
        $remaining = round((float)$p['total_amount'] - (float)$p['already_refunded'], 2);
        if ($remaining <= BALANCE_TOLERANCE) {
            continue;
        }
        $take = round(min($left, $remaining), 2);
        $out[] = ['payment' => $p, 'amount' => $take];
        $left = round($left - $take, 2);
    }
    return $out;
}

/**
 * Active cancellation handling mode (booking setting, admin/booking-settings.php).
 *   void_refund_all  — bill voided, full net paid refunded (default)
 *   void_keep_credit — bill voided, no auto refund; paid money stays as the booking's
 *                      credit_balance (owed back — refund or credit note by staff)
 *   keep_first_night — first night retained, bill reduced to it, rest refunded
 */
function getCancellationRefundMode(): string
{
    $mode = (string)getSetting('cancellation_refund_mode', 'void_refund_all');
    return in_array($mode, ['void_refund_all', 'void_keep_credit', 'keep_first_night'], true) ? $mode : 'void_refund_all';
}

function getCancellationRefundModeLabel(?string $mode = null): string
{
    $mode = $mode ?? getCancellationRefundMode();
    $labels = [
        'void_refund_all'  => 'Void the bill and refund everything paid',
        'void_keep_credit' => 'Void the bill and keep payments as guest credit (no automatic refund)',
        'keep_first_night' => 'Charge the first night and refund the rest',
    ];
    return $labels[$mode] ?? $labels['void_refund_all'];
}

/**
 * Refund & cancellation rules (admin/booking-settings.php, "Refunds & cancellations").
 * One option active per rule; the first listed option is the default.
 *   guest_self_cancel_refund — pending (staff approve) | auto (refund completed at once)
 *   nonroom_cancel_mode      — keep_credit (paid money stays as credit) | refund_all (auto-refund net paid)
 *   refund_method_default    — original (locked to original method) | ask (staff may choose)
 */
function rh_refund_rule_options(): array
{
    return [
        'guest_self_cancel_refund' => ['pending', 'auto'],
        'nonroom_cancel_mode'      => ['keep_credit', 'refund_all'],
        'refund_method_default'    => ['original', 'ask'],
    ];
}

function rh_refund_rule(string $key): string
{
    $opts = rh_refund_rule_options();
    if (!isset($opts[$key])) {
        return '';
    }
    $val = (string)getSetting($key, $opts[$key][0]);
    return in_array($val, $opts[$key], true) ? $val : $opts[$key][0];
}

/**
 * Cancel a room booking and settle its money in ONE transaction: the booking row is
 * locked FOR UPDATE, status + room release + bill treatment + refund rows all commit
 * together or not at all. Uses the active cancellation mode (see
 * getCancellationRefundMode()). The original total fields are never altered — the
 * retained bill lives in bookings.cancellation_retained_amount.
 *
 * If the caller already has a transaction open, this joins it and does NOT commit or
 * roll back (on failure it returns success=false and the caller must roll back).
 *
 * Cancellation policy (bookings with a policy snapshot, includes/cancellation-policy.php): the fee from
 * rh_cancellation_fee_quote() is the ONLY retention (never the first night). $feeChoice = {quoted, override, reason}:
 * quoted must match the live fee (else refused, nothing changes); a fee above BALANCE_TOLERANCE without a quoted figure is
 * refused ("review the fee"); override only lowers (0..fee), needs permission waive_cancellation_fee and a reason.
 * Bookings without a snapshot ignore $feeChoice and run exactly as before.
 *
 * @return array{success:bool,error:string,mode:string,previous_status:string,booking_reference:string,retained:float,refund_total:float,refund_refs:array,credit_balance:float,summary:string,fee_source:string,fee_pct:float,fee_override:?float}
 */
function cancelRoomBookingSettled(PDO $pdo, int $bookingId, int $adminUserId, string $reason = '', string $refundStatus = 'completed', ?array $feeChoice = null): array
{
    // 'pending' = refund rows are queued for staff to settle through the refund lifecycle
    // (used for guest self-cancel); 'completed' = paid out now by staff.
    $refundStatus = $refundStatus === 'pending' ? 'pending' : 'completed';
    $result = [
        'success' => false, 'error' => '', 'mode' => getCancellationRefundMode(), 'previous_status' => '',
        'booking_reference' => '', 'retained' => 0.0, 'refund_total' => 0.0, 'refund_refs' => [],
        'credit_balance' => 0.0, 'summary' => '', 'fee_source' => 'legacy', 'fee_pct' => 0.0, 'fee_override' => null,
    ];
    $ownTx = !$pdo->inTransaction();

    try {
        require_once __DIR__ . '/../includes/finance-sequences.php';
        if (!function_exists('logBookingEvent')) {
            require_once __DIR__ . '/../includes/booking-timeline.php';
        }
        $currency = (string)getSetting('currency_symbol', 'MWK');
        $mode = $result['mode'];

        if ($ownTx) {
            $pdo->beginTransaction();
        }

        $lock = $pdo->prepare("SELECT * FROM bookings WHERE id = ? FOR UPDATE");
        $lock->execute([$bookingId]);
        $b = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$b) {
            throw new RuntimeException('Booking not found.');
        }
        $prev = (string)($b['status'] ?? '');
        $valid = validateBookingCancellation($b);
        if (!$valid['allowed']) {
            throw new RuntimeException($valid['reason']);
        }
        $ref = (string)($b['booking_reference'] ?? '');
        $result['previous_status'] = $prev;
        $result['booking_reference'] = $ref;

        // Cancellation policy (snapshot bookings only; NULL snapshot = source legacy = today's code below). Checked
        // under the row lock and BEFORE anything changes, so a refusal leaves the booking exactly as it was.
        $feeQ = rh_cancellation_fee_quote($pdo, $b, 'cancel');
        $feeOverride = null;
        $feeOverrideReason = '';
        if ($feeQ['source'] === 'policy') {
            $feeNow = (float)$feeQ['amount'];
            $feeFmt = $currency . ' ' . number_format($feeNow, 2);
            $quoted = ($feeChoice !== null && isset($feeChoice['quoted']) && $feeChoice['quoted'] !== '' && is_numeric($feeChoice['quoted'])) ? round((float)$feeChoice['quoted'], 2) : null;
            if ($quoted !== null && abs($quoted - $feeNow) > BALANCE_TOLERANCE) {
                throw new RuntimeException('The cancellation fee changed (now ' . $feeFmt . '). Review and cancel again.');
            }
            if ($feeNow > BALANCE_TOLERANCE && $quoted === null) {
                throw new RuntimeException('Review the cancellation fee (' . $feeFmt . ') and cancel again.');
            }
            $ovRaw = $feeChoice['override'] ?? null;
            if ($feeNow > BALANCE_TOLERANCE && $ovRaw !== null && $ovRaw !== '') {
                if (!is_numeric($ovRaw)) {
                    throw new RuntimeException('Enter the lower fee as an amount.');
                }
                $ov = round((float)$ovRaw, 2);
                if (abs($ov - $feeNow) > BALANCE_TOLERANCE) {
                    if (!(function_exists('hasPermission') && $adminUserId > 0 && hasPermission($adminUserId, 'waive_cancellation_fee'))) {
                        throw new RuntimeException('You do not have permission to lower or waive cancellation fees.');
                    }
                    if ($ov < 0 || $ov > $feeNow + BALANCE_TOLERANCE) {
                        throw new RuntimeException('The fee can only be lowered: enter an amount from 0 to ' . $feeFmt . '.');
                    }
                    $feeOverrideReason = trim((string)($feeChoice['reason'] ?? ''));
                    if ($feeOverrideReason === '') {
                        throw new RuntimeException('Give a reason for lowering the cancellation fee.');
                    }
                    if ((function_exists('mb_strlen') ? mb_strlen($feeOverrideReason) : strlen($feeOverrideReason)) > 300) {
                        throw new RuntimeException('Keep the reason for lowering the fee to 300 characters.');
                    }
                    $feeOverride = max(0.0, min($feeNow, $ov));
                }
            }
        }

        // Close the booking's live orders (room tab / room service) FIRST, so a refusal (part-paid or
        // already-started order) changes nothing. Their folio effect is recalculated before the refund below.
        $orderClose = rh_booking_close_orders($pdo, $bookingId, $adminUserId, 'Booking ' . ($ref !== '' ? $ref : ('#' . $bookingId)) . ' cancelled' . ($reason !== '' ? ': ' . $reason : ''));

        // Status change (clears tentative hold fields)
        $pdo->prepare("UPDATE bookings SET status = 'cancelled', is_tentative = 0, tentative_expires_at = NULL, updated_at = NOW() WHERE id = ?")
            ->execute([$bookingId]);

        // Release the room-type stock counter (only confirmed bookings held one) and
        // every individual room the booking holds.
        if ($prev === 'confirmed') {
            $pdo->prepare("UPDATE rooms SET rooms_available = rooms_available + 1 WHERE id = ? AND rooms_available < total_rooms")
                ->execute([$b['room_id']]);
        }
        updateBookingRoomsStatus($bookingId, 'available', 'Booking cancelled: ' . ($ref !== '' ? $ref : ('Booking #' . $bookingId)), $adminUserId ?: null);
        // Drop the room holds (booking_rooms + primary pointer) and expire any open quotation.
        rh_release_booking_holds($pdo, $bookingId, $adminUserId, 'booking cancelled');

        // Bill treatment. keep_first_night: booked nightly rate incl. its VAT/levy share
        // (total_with_vat / nights), capped at what is billed. Never-confirmed tentative
        // holds are not charged.
        $retained = 0.0;
        if ($feeQ['source'] === 'policy') {
            // The policy fee REPLACES the first-night retention (every refund mode); 0 unless the booking was confirmed.
            $retained = $feeOverride !== null ? round($feeOverride, 2) : round((float)$feeQ['amount'], 2);
        } elseif ($mode === 'keep_first_night' && $prev !== 'tentative') {
            $gross = (float)($b['total_with_vat'] ?? 0);
            if ($gross <= 0) {
                $gross = (float)($b['total_amount'] ?? 0) + (float)($b['vat_amount'] ?? 0);
            }
            $nights = max(1, (int)($b['number_of_nights'] ?? 1));
            $retained = max(0.0, round(min($gross, $gross / $nights), 2));
        }
        $pdo->prepare("UPDATE bookings SET cancellation_retained_amount = ? WHERE id = ?")->execute([$retained, $bookingId]);

        // A payment still pending (e.g. an unfinished online/mobile-money payment) must not be left
        // open on a cancelled booking: it could clear later and land as an unrefunded payment.
        // Pending payments never count as paid, so no amounts change here.
        // History (full-history rule): the rows this closes, read first with the same filter, logged after the commit.
        $pendCloseSt = $pdo->prepare("
            SELECT id, payment_reference, total_amount FROM payments
            WHERE booking_type = 'room' AND booking_id = ?
              AND COALESCE(payment_type, '') <> 'refund'
              AND payment_status = 'pending'
              AND deleted_at IS NULL
            FOR UPDATE
        ");
        $pendCloseSt->execute([$bookingId]);
        $pendClosed = $pendCloseSt->fetchAll(PDO::FETCH_ASSOC);
        $pdo->prepare("
            UPDATE payments
            SET payment_status = 'cancelled', status = 'failed',
                notes = CONCAT(COALESCE(notes, ''), CASE WHEN COALESCE(notes, '') = '' THEN '' ELSE ' ' END, '[Booking cancelled before this payment cleared]'),
                updated_at = NOW()
            WHERE booking_type = 'room' AND booking_id = ?
              AND COALESCE(payment_type, '') <> 'refund'
              AND payment_status = 'pending'
              AND deleted_at IS NULL
        ")->execute([$bookingId]);
        if ($pendClosed) {
            if (!function_exists('rh_payment_audit_defer') && is_file(__DIR__ . '/../admin/includes/finance-account-sync.php')) {
                require_once __DIR__ . '/../admin/includes/finance-account-sync.php';
            }
            if (function_exists('rh_payment_audit_defer')) {
                $pendWho = $adminUserId > 0 ? '' : (stripos($reason, 'Guest cancelled') === 0 ? 'Guest (website)' : 'System');
                foreach ($pendClosed as $pc) {
                    rh_payment_audit_defer(['payment_id' => (int)$pc['id'], 'payment_ref' => (string)$pc['payment_reference'], 'action' => 'edited',
                        'expect' => 'status:cancelled', 'changes' => ['payment_status' => ['pending', 'cancelled']],
                        'user_id' => $adminUserId, 'who' => $pendWho,
                        'note' => 'Booking cancelled before this payment cleared: the pending payment was closed (it never counted as paid).']);
                }
            }
        }

        if (!recalculateBookingFinancials($bookingId)) {
            throw new RuntimeException('Could not recalculate the booking balance.');
        }
        $fin = $pdo->prepare("SELECT amount_paid, folio_charges_total FROM bookings WHERE id = ?");
        $fin->execute([$bookingId]);
        $f = $fin->fetch(PDO::FETCH_ASSOC);
        $netPaid = round((float)($f['amount_paid'] ?? 0), 2);
        $folio = round((float)($f['folio_charges_total'] ?? 0), 2);

        // Refund = net paid less whatever is still billable (retained night + any
        // folio charges that remain posted).
        $refundTarget = 0.0;
        if ($mode !== 'void_keep_credit') {
            $refundTarget = max(0.0, round($netPaid - $retained - $folio, 2));
        }

        $refunded = 0.0;
        $refs = [];
        $cnReturned = 0.0;
        $cnNumbers = [];
        if ($refundTarget > BALANCE_TOLERANCE) {
            // Money that arrived by credit note goes back to that note (re-opened), never out as cash.
            // Done first, so the cash share below is only what the guest really paid in cash/card/etc.
            require_once __DIR__ . '/credit-notes.php';
            $cnShare = rh_refund_credit_note_payments($pdo, $bookingId, $ref, $refundTarget, $adminUserId, 'cancellation', 'Booking cancelled');
            $cnReturned = (float)$cnShare['total'];
            $cnNumbers = $cnShare['notes'];
            $refs = $cnShare['refs'];
            // 'covered' also counts a share whose note is voided/expired: that stays as credit owed back.
            $cashTarget = round($refundTarget - (float)$cnShare['covered'], 2);
            $allocs = $cashTarget > BALANCE_TOLERANCE
                ? allocateBookingRefunds($pdo, $bookingId, $cashTarget, true)
                : [];
            $ins = $pdo->prepare("
                INSERT INTO payments (
                    payment_reference, booking_type, booking_id, booking_reference,
                    payment_date, payment_amount, vat_rate, vat_amount, total_amount,
                    payment_method, payment_type, payment_status, original_payment_id,
                    refund_reason, refund_status, refund_amount, refund_notes,
                    recorded_by, created_at
                ) VALUES (?, 'room', ?, ?, CURDATE(), ?, ?, ?, ?, ?, 'refund', ?, ?,
                          'cancellation', ?, ?, ?, ?, NOW())
            ");
            foreach ($allocs as $alloc) {
                $orig = $alloc['payment'];
                $leg = (float)$alloc['amount'];
                $sp = rh_refund_vat_split($orig, $leg);
                if (!function_exists('rh_refund_leg_rate') && is_file(__DIR__ . '/../admin/includes/finance-account-sync.php')) {
                    require_once __DIR__ . '/../admin/includes/finance-account-sync.php';
                }
                // Store the original payment's TRUE VAT rate (levy outside the base); VAT amount / net unchanged
                $vr = function_exists('rh_refund_leg_rate') ? rh_refund_leg_rate($pdo, $orig, (float)$sp['rate']) : $sp['rate'];
                $va = $sp['vat'];
                $legRef = finance_next_refund_reference($pdo, date('Y-m-d'));
                $ins->execute([
                    $legRef, $bookingId, $ref,
                    round($leg - $va, 2), $vr, $va, $leg,
                    $orig['payment_method'] ?: 'other',
                    $refundStatus,
                    (int)$orig['id'],
                    $refundStatus,
                    $leg, 'Cancellation (' . $mode . ')', $adminUserId ?: null,
                ]);
                if (!function_exists('rh_refresh_original_payment_status')
                    && is_file(__DIR__ . '/../admin/includes/finance-account-sync.php')) {
                    require_once __DIR__ . '/../admin/includes/finance-account-sync.php';
                }
                if ($refundStatus === 'completed' && function_exists('rh_refresh_original_payment_status')) {
                    rh_refresh_original_payment_status($pdo, (int)$orig['id']);
                }
                if (function_exists('rh_log_payment_audit')) {
                    rh_log_payment_audit($pdo, (int)$orig['id'], (string)($orig['payment_reference'] ?? ''), 'refund_recorded', [], $adminUserId, $adminUserId > 0 ? 'staff' : 'system',
                        'Refund ' . $legRef . ' of ' . number_format($leg, 2) . ' (cancellation, ' . $refundStatus . ')');
                }
                $refunded = round($refunded + $leg, 2);
                $refs[] = $legRef;
            }
            if (!recalculateBookingFinancials($bookingId)) {
                throw new RuntimeException('Could not recalculate the booking balance after the refund.');
            }
        }

        $after = $pdo->prepare("SELECT credit_balance FROM bookings WHERE id = ?");
        $after->execute([$bookingId]);
        $credit = round((float)$after->fetchColumn(), 2);

        if ($feeQ['source'] === 'policy') {
            // Policy booking: the fee (and how it was worked out) replaces the mode's own retention.
            $summary = 'Cancellation policy v' . (int)$feeQ['version'] . ' (' . $feeQ['kind'] . ' bookings): ' . $feeQ['tier_label'] . '.';
            if ($feeOverride !== null) {
                $summary .= ' Fee lowered from ' . $currency . ' ' . number_format((float)$feeQ['amount'], 2) . ' to ' . $currency . ' ' . number_format($retained, 2) . ' (' . $feeOverrideReason . ').';
            } elseif ($retained > 0) {
                $summary .= ' Fee kept ' . $currency . ' ' . number_format($retained, 2) . ': ' . $feeQ['fee_text'] . '.';
            }
            if ($mode === 'void_keep_credit') {
                $summary .= ' Money paid above the fee stays as guest credit (no automatic refund).';
            }
        } else {
        $summary = 'Cancellation mode: ' . getCancellationRefundModeLabel($mode) . '.';
        if ($retained > 0) {
            $summary .= ' Retained ' . $currency . ' ' . number_format($retained, 2) . ' (first night).';
        }
        }
        if ($refunded > 0) {
            $summary .= ($refundStatus === 'pending' ? ' Refund queued for staff to settle ' : ' Refunded ')
                . $currency . ' ' . number_format($refunded, 2) . ' (Ref: ' . implode(', ', array_diff($refs, $cnShare['refs'] ?? [])) . ').';
        }
        if ($cnReturned > 0) {
            $summary .= ' ' . $currency . ' ' . number_format($cnReturned, 2) . ' paid by credit note was returned to credit note '
                . implode(', ', array_unique($cnNumbers)) . ' (re-opened, no cash paid out).';
        }
        if ($credit > BALANCE_TOLERANCE) {
            $summary .= ' ' . $currency . ' ' . number_format($credit, 2) . ' is owed back to the guest - refund it or issue a credit note.';
        }

        if (function_exists('logBookingEvent')) {
            $histMeta = ['mode' => $mode, 'retained' => $retained, 'refunded' => $refunded, 'credit_balance' => $credit, 'reason' => $reason];
            if ($feeQ['source'] === 'policy') {
                $histMeta['policy'] = ['kind' => $feeQ['kind'], 'version' => (int)$feeQ['version'], 'days_before' => (int)$feeQ['days_before'],
                    'tier_days' => (int)$feeQ['tier_days'], 'pct' => (float)$feeQ['pct'], 'fee' => (float)$feeQ['amount'], 'base' => (float)$feeQ['base'],
                    'override' => $feeOverride];
            }
            logBookingEvent(
                $bookingId, $ref, 'Cancellation settled', 'financial', $summary,
                $prev, 'cancelled', 'admin', $adminUserId ?: null, null,
                $histMeta
            );
            if ($feeOverride !== null) {
                logBookingEvent(
                    $bookingId, $ref, 'Cancellation fee lowered', 'financial',
                    'Cancellation fee lowered at cancellation from ' . $currency . ' ' . number_format((float)$feeQ['amount'], 2) . ' to ' . $currency . ' ' . number_format($retained, 2) . '. Reason: ' . $feeOverrideReason,
                    $currency . ' ' . number_format((float)$feeQ['amount'], 2), $currency . ' ' . number_format($retained, 2), 'admin', $adminUserId ?: null, null,
                    ['fee' => (float)$feeQ['amount'], 'new_fee' => $retained, 'reason' => $feeOverrideReason]
                );
            }
        }

        if ($ownTx) {
            $pdo->commit();
            if (function_exists('rh_payment_audit_flush')) {
                rh_payment_audit_flush($pdo); // History rows queued above (a caller that owns the transaction: end of request)
            }
            rh_send_booking_order_notices($pdo, $orderClose['notices']);
        } else {
            $result['order_notices'] = $orderClose['notices']; // caller sends them after its own commit
        }
        if (!empty($orderClose['refs'])) {
            $summary .= ' Closed order(s) ' . implode(', ', $orderClose['refs']) . '.';
        }
        if (!empty($orderClose['kept'])) {
            $summary .= ' Room service already started stays charged to the guest (' . $currency . ' ' . number_format((float)$orderClose['kept_total'], 2) . ' on the bill, taken off the refund).';
        }

        $result['success'] = true;
        $result['retained'] = $retained;
        $result['refund_total'] = $refunded;
        $result['refund_refs'] = $refs;
        $result['credit_balance'] = $credit;
        $result['summary'] = $summary;
        $result['fee_source'] = (string)$feeQ['source'];
        $result['fee_pct'] = (float)$feeQ['pct'];
        $result['fee_override'] = $feeOverride;
        return $result;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('cancelRoomBookingSettled failed for booking ' . $bookingId . ': ' . $e->getMessage());
        $result['success'] = false;
        $result['error'] = $e->getMessage();
        return $result;
    }
}

/**
 * The live members of a booking's group (bookings.primary_booking_id: NULL on the lead, the lead's id on each
 * secondary), for ANY member id. "Live" = not deleted and not already cancelled / no-show / expired / checked out,
 * so a cancelled lead never drops its secondaries and a closed room is never touched again. The given booking
 * comes first; the rest follow in id order. A booking that is not in a group returns just itself; a booking that
 * is itself no longer live returns [].
 *
 * @return array<int,array{id:int,booking_reference:string,guest_name:string,status:string,room_name:string}>
 */
function rh_booking_group_members(PDO $pdo, int $bookingId): array
{
    if ($bookingId <= 0) {
        return [];
    }
    try {
        $st = $pdo->prepare("SELECT id, primary_booking_id FROM bookings WHERE id = ?");
        $st->execute([$bookingId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return [];
        }
        $leadId = !empty($row['primary_booking_id']) ? (int)$row['primary_booking_id'] : (int)$row['id'];
        $q = $pdo->prepare("
            SELECT b.id, b.booking_reference, b.guest_name, b.status, COALESCE(r.name, '') AS room_name
            FROM bookings b
            LEFT JOIN rooms r ON r.id = b.room_id
            WHERE (b.id = ? OR b.primary_booking_id = ?)
              AND b.deleted_at IS NULL
              AND b.status NOT IN ('cancelled', 'no-show', 'expired', 'checked-out')
            ORDER BY b.id ASC
        ");
        $q->execute([$leadId, $leadId]);
        $members = [];
        $self = null;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $m['id'] = (int)$m['id'];
            if ($m['id'] === $bookingId) {
                $self = $m;
            } else {
                $members[] = $m;
            }
        }
        return $self === null ? [] : array_merge([$self], $members);
    } catch (Throwable $e) {
        error_log('rh_booking_group_members failed for booking ' . $bookingId . ': ' . $e->getMessage());
        return [];
    }
}

/** Ids of rh_booking_group_members() - the one helper cancel / delete use to decide "whole group". */
function rh_booking_group_ids(PDO $pdo, int $bookingId): array
{
    return array_map('intval', array_column(rh_booking_group_members($pdo, $bookingId), 'id'));
}

/**
 * The room a group's documents are built from (owner 2026-11-13, cancelled lead room). $rows: bookings rows of ONE group,
 * or the part of it one document lists (each with id, status, deleted_at); $rootId: the group's lead (the id the others
 * point at through primary_booking_id). The lead, unless the lead is CANCELLED while another room in $rows is still active
 * (not cancelled / no-show / expired, not deleted; a checked-out room counts): then that room becomes the lead - the
 * lowest room number (natural order, rooms not yet assigned after), then the lowest id. Read-only: no row is re-parented,
 * so company billing (members follow the original lead), guest history, payments and the overdue chase stay as they are,
 * and the original lead comes back by itself if it is ever live again. 0 = $rootId is not in $rows (caller keeps its pick).
 */
function rh_booking_group_doc_lead(array $rows, int $rootId): int
{
    $root = null;
    $cands = [];
    foreach ($rows as $r) {
        $id = (int)($r['id'] ?? 0);
        if ($id === $rootId) {
            $root = $r;
        } elseif ($id > 0 && empty($r['deleted_at']) && !in_array(strtolower((string)($r['status'] ?? '')), ['cancelled', 'no-show', 'expired'], true)) {
            $cands[] = ['id' => $id, 'no' => ''];
        }
    }
    if ($root === null) {
        return 0;
    }
    if (strtolower((string)($root['status'] ?? '')) !== 'cancelled' || !$cands) {
        return $rootId;
    }
    foreach ($cands as $i => $c) { // room labels only when the lead really hands over (no extra queries otherwise)
        $cands[$i]['no'] = function_exists('getBookingRoomLabel') ? trim(getBookingRoomLabel($c['id'])) : '';
    }
    usort($cands, static function (array $a, array $b): int {
        if (($a['no'] === '') !== ($b['no'] === '')) {
            return $a['no'] === '' ? 1 : -1;
        }
        $c = strnatcasecmp($a['no'], $b['no']);
        return $c !== 0 ? $c : ($a['id'] <=> $b['id']);
    });
    return (int)$cands[0]['id'];
}

/** rh_booking_group_doc_lead() for the whole group of $bookingId (any member id). A booking not in a group = itself. */
function rh_booking_group_effective_lead(PDO $pdo, int $bookingId): int
{
    try {
        $st = $pdo->prepare('SELECT COALESCE(NULLIF(primary_booking_id, 0), id) FROM bookings WHERE id = ?');
        $st->execute([$bookingId]);
        $root = (int)$st->fetchColumn();
        if ($root <= 0) {
            return $bookingId;
        }
        $st = $pdo->prepare('SELECT id, status, deleted_at FROM bookings WHERE id = ? OR primary_booking_id = ? ORDER BY id');
        $st->execute([$root, $root]);
        $lead = rh_booking_group_doc_lead($st->fetchAll(PDO::FETCH_ASSOC), $root);
        return $lead > 0 ? $lead : $root;
    } catch (Throwable $e) {
        error_log('rh_booking_group_effective_lead failed for booking ' . $bookingId . ': ' . $e->getMessage());
        return $bookingId;
    }
}

/**
 * Cancel every booking in $bookingIds in ONE transaction: each goes through cancelRoomBookingSettled (bill
 * treatment + refunds per booking), and if any one refuses or fails the whole group is rolled back and nothing
 * changes. A caller transaction is joined (the caller then commits / rolls back).
 *
 * $refundStatus: 'completed' (staff) or 'pending' (guest self-cancel queues the refunds for staff).
 * $feeChoice (cancellation policy): {quoted: the sum of every room's fee, override_pct: ?float, reason}. The sum is checked
 * inside the transaction before the loop (a changed fee refuses the whole group); each room then gets
 * {quoted: its own fee, override: round(room stay x pct / 100, 2) capped at its fee, reason}. Rooms without a policy
 * snapshot ignore it.
 *
 * @return array{success:bool,error:string,message:string,cancelled:array<int,array{id:int,reference:string,previous_status:string,summary:string}>}
 */
function rh_cancel_booking_group(PDO $pdo, array $bookingIds, int $adminUserId, string $reason = '', string $refundStatus = 'completed', ?array $feeChoice = null): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $bookingIds), static fn ($i) => $i > 0)));
    sort($ids); // fixed lock order: two staff cancelling the same group cannot deadlock
    $out = ['success' => false, 'error' => '', 'message' => '', 'cancelled' => []];
    if (!$ids) {
        $out['error'] = $out['message'] = 'No bookings to cancel.';
        return $out;
    }
    $refOf = static function (int $id) use ($pdo): string {
        $s = $pdo->prepare("SELECT booking_reference FROM bookings WHERE id = ?");
        $s->execute([$id]);
        $r = (string)$s->fetchColumn();
        return $r !== '' ? $r : ('#' . $id);
    };
    $allRefs = implode(', ', array_map($refOf, $ids));

    $ownTx = !$pdo->inTransaction();
    $notices = [];
    try {
        if (function_exists('ensureBookingAuditTable')) {
            ensureBookingAuditTable($pdo); // DDL, so never inside the transaction
        }
        if ($ownTx) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec("SAVEPOINT rh_grp_cancel"); // joined caller transaction: a refusal still undoes the whole group
        }
        // Cancellation policy: every room's fee, worked out under its row lock (ascending id) before anything changes.
        $roomChoice = [];
        $feeSum = 0.0;
        $anyPolicy = false;
        $maxPct = 0.0;
        $lockRow = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
        foreach ($ids as $id) {
            $lockRow->execute([$id]);
            $row = $lockRow->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                continue;
            }
            $q = rh_cancellation_fee_quote($pdo, $row, 'cancel');
            if ($q['source'] !== 'policy') {
                continue;
            }
            $anyPolicy = true;
            $feeSum = round($feeSum + (float)$q['amount'], 2);
            $maxPct = max($maxPct, (float)$q['pct']);
            $roomChoice[$id] = $q;
        }
        if ($anyPolicy) {
            $gCur = (string)getSetting('currency_symbol', 'MWK');
            $gQuoted = ($feeChoice !== null && isset($feeChoice['quoted']) && $feeChoice['quoted'] !== '' && is_numeric($feeChoice['quoted'])) ? round((float)$feeChoice['quoted'], 2) : null;
            if ($gQuoted !== null && abs($gQuoted - $feeSum) > BALANCE_TOLERANCE) {
                throw new RuntimeException('Group of ' . count($ids) . ' bookings (' . $allRefs . '): nothing was cancelled. The cancellation fee changed (now ' . $gCur . ' ' . number_format($feeSum, 2) . '). Review and cancel again.');
            }
            if ($feeSum > BALANCE_TOLERANCE && $gQuoted === null) {
                throw new RuntimeException('Group of ' . count($ids) . ' bookings (' . $allRefs . '): nothing was cancelled. Review the cancellation fee (' . $gCur . ' ' . number_format($feeSum, 2) . ') and cancel again.');
            }
            $ovPct = $feeChoice['override_pct'] ?? null;
            $ovPct = ($ovPct === null || $ovPct === '') ? null : $ovPct;
            if ($ovPct !== null && (!is_numeric($ovPct) || (float)$ovPct < 0 || (float)$ovPct > $maxPct + 0.0001)) {
                throw new RuntimeException('The fee can only be lowered: enter a percentage from 0 to ' . rh_cancel_policy_pct_label($maxPct) . '.');
            }
            foreach ($roomChoice as $id => $q) {
                $ov = null;
                if ($ovPct !== null && (float)$q['amount'] > BALANCE_TOLERANCE) {
                    $ov = min((float)$q['amount'], round((float)$q['base'] * (float)$ovPct / 100, 2));
                }
                $roomChoice[$id] = ['quoted' => (float)$q['amount'], 'override' => $ov, 'reason' => (string)($feeChoice['reason'] ?? '')];
            }
        }
        foreach ($ids as $id) {
            $res = cancelRoomBookingSettled($pdo, $id, $adminUserId, $reason, $refundStatus, $roomChoice[$id] ?? null);
            if (empty($res['success'])) {
                throw new RuntimeException('Group of ' . count($ids) . ' bookings (' . $allRefs . '): nothing was cancelled. '
                    . $refOf($id) . ' could not be cancelled: ' . ($res['error'] !== '' ? $res['error'] : 'unknown error'));
            }
            $out['cancelled'][] = [
                'id' => $id,
                'reference' => (string)($res['booking_reference'] ?: $refOf($id)),
                'previous_status' => (string)$res['previous_status'],
                'summary' => (string)$res['summary'],
                'retained' => (float)$res['retained'],
                'refund_total' => (float)$res['refund_total'],
            ];
            if (!empty($res['order_notices']) && is_array($res['order_notices'])) {
                $notices = array_merge($notices, $res['order_notices']);
            }
        }
        if ($ownTx) {
            $pdo->commit();
            rh_send_booking_order_notices($pdo, $notices);
        } else {
            $pdo->exec("RELEASE SAVEPOINT rh_grp_cancel");
            $out['order_notices'] = $notices;
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        } elseif (!$ownTx && $pdo->inTransaction()) {
            try { $pdo->exec("ROLLBACK TO SAVEPOINT rh_grp_cancel"); } catch (Throwable $e2) { /* caller rolls back */ }
        }
        $out['cancelled'] = [];
        $out['error'] = $out['message'] = $e->getMessage();
        return $out;
    }
    $out['success'] = true;
    $parts = [];
    foreach ($out['cancelled'] as $c) {
        $parts[] = $c['reference'] . ($c['summary'] !== '' ? ' - ' . $c['summary'] : '');
    }
    $out['message'] = 'Group cancelled (' . count($ids) . ' bookings: ' . $allRefs . '). ' . implode(' | ', $parts);
    return $out;
}

/**
 * Checkout balance gate. Recalculates the booking, then decides whether checkout may
 * proceed: balance within BALANCE_TOLERANCE -> yes; otherwise only a user holding the
 * 'checkout_with_balance' permission who explicitly confirmed ($override) may proceed.
 * Call it inside the transaction that locks the booking row where possible.
 *
 * @return array{allowed:bool,balance:float,override:bool,needs_confirm:bool,can_override:bool,message:string}
 * @throws RuntimeException when the balance cannot be recalculated
 */
function evaluateCheckoutBalance(PDO $pdo, int $bookingId, ?int $userId, bool $override = false): array
{
    if (!recalculateBookingFinancials($bookingId)) {
        throw new RuntimeException('Could not verify the booking balance, so checkout was not processed.');
    }
    $st = $pdo->prepare("SELECT amount_due FROM bookings WHERE id = ?");
    $st->execute([$bookingId]);
    $balance = round(max(0.0, (float)$st->fetchColumn()), 2);

    // Company pays later (owner D2 2026-11-13): the COMPANY share of an on-account booking never blocks checkout and
    // needs no override; only the guest's own share (extras the company does not cover) does. 'balance' is the
    // guest's share; company_due / company_name say what stays on the company account.
    // The company fields are filled whenever the booking is on account, also when nothing is owed yet (a fully paid
    // on-account stay can still get late-checkout nights, which are the company's - fix 2026-11-13).
    $companyDue = 0.0;
    $companyName = '';
    if (!function_exists('rh_booking_bill_split')) {
        require_once __DIR__ . '/../includes/billing-accounts.php';
    }
    if (rh_billing_ready($pdo)) {
        $sp = rh_booking_bill_split($pdo, $bookingId);
        if (!empty($sp['on_account'])) {
            $companyDue = (float)$sp['company_due'];
            $companyName = (string)$sp['name'];
            $balance = round(max(0.0, $balance - $companyDue), 2);
        }
    }

    $res = ['allowed' => true, 'balance' => $balance, 'override' => false, 'needs_confirm' => false, 'can_override' => false, 'message' => '',
        'company_due' => $companyDue, 'company_name' => $companyName];
    if ($balance <= BALANCE_TOLERANCE) {
        return $res;
    }

    $can = $userId !== null && $userId > 0 && function_exists('hasPermission') && hasPermission($userId, 'checkout_with_balance');
    $cs = (string)getSetting('currency_symbol', 'MWK');
    $res['can_override'] = $can;
    if (!$can) {
        $res['allowed'] = false;
        $res['message'] = 'Checkout blocked: the guest still owes ' . $cs . ' ' . number_format($balance, 2)
            . '. Record the payment first, or ask someone with the "Check out with balance" permission.';
    } elseif (!$override) {
        $res['allowed'] = false;
        $res['needs_confirm'] = true;
        $res['message'] = 'The guest still owes ' . $cs . ' ' . number_format($balance, 2)
            . '. Confirm to check out with the outstanding balance.';
    } else {
        $res['override'] = true;
    }
    return $res;
}

/** Timeline entry for a checkout that went ahead with an outstanding balance. */
function logCheckoutBalanceOverride(int $bookingId, string $bookingReference, float $balance, ?int $userId, ?string $userName = null): void
{
    if (!function_exists('logBookingEvent')) {
        require_once __DIR__ . '/../includes/booking-timeline.php';
    }
    $cs = (string)getSetting('currency_symbol', 'MWK');
    logBookingEvent(
        $bookingId, $bookingReference, 'Checked out with outstanding balance', 'payment',
        'Checked out with ' . $cs . ' ' . number_format($balance, 2) . ' outstanding' . ($userName ? ' (authorised by ' . $userName . ')' : ''),
        null, number_format($balance, 2, '.', ''), 'admin', $userId, $userName,
        ['outstanding_amount' => $balance, 'authorised_by_user_id' => $userId]
    );
}

/**
 * Whether today's check-out deadline (site setting check_out_time, e.g. "11:00 AM" or "13:00")
 * has passed. Compared as real times: the old string comparison of "H:i" against "11:00 AM"
 * was wrong for any afternoon setting (e.g. "13:30" < "1:00 PM" as text).
 */
function rh_checkout_time_passed_today(?int $now = null): bool
{
    $now = $now ?? time();
    $deadline = strtotime(date('Y-m-d', $now) . ' ' . trim((string)getSetting('check_out_time', '11:00 AM')));
    if ($deadline === false) {
        $deadline = strtotime(date('Y-m-d', $now) . ' 11:00');
    }
    return $now >= $deadline;
}

/**
 * Overdue state of a checked-in stay: 'overdue' when the check-out date has passed, 'late' when
 * it is today and the check-out time has passed, '' otherwise. Non-checked-in bookings are never
 * overdue (no-show / missed arrival are separate states).
 */
function rh_checkout_overdue_state(array $b, ?int $now = null): string
{
    if (($b['status'] ?? '') !== 'checked-in' || empty($b['check_out_date'])) {
        return '';
    }
    $now = $now ?? time();
    $today = date('Y-m-d', $now);
    $out = substr((string)$b['check_out_date'], 0, 10);
    if ($out < $today) {
        return 'overdue';
    }
    return ($out === $today && rh_checkout_time_passed_today($now)) ? 'late' : '';
}

/**
 * Timeline note when a guest checks out BEFORE the booked check-out date: records nights stayed vs
 * booked. The bill is not changed here (full booked stay stays billable unless staff used
 * "Adjust dates" first, which reprices and is audited in booking_date_adjustments); the entry makes the
 * decision visible. The room is released by the normal checkout (status leaves the blocking set).
 * Needs check_in_date, check_out_date, booking_reference in $bk. Never throws.
 */
function rh_log_early_checkout(array $bk, ?int $userId = null, ?string $userName = null): void
{
    try {
        $today = new DateTime('today');
        $out = new DateTime((string)($bk['check_out_date'] ?? 'today'));
        $out->setTime(0, 0, 0);
        if ($out <= $today) {
            return;
        }
        $in = new DateTime((string)($bk['check_in_date'] ?? 'today'));
        $in->setTime(0, 0, 0);
        $stayed = max(0, (int)$in->diff($today)->days);
        $unused = (int)$today->diff($out)->days;
        if (!function_exists('logBookingEvent') && is_file(__DIR__ . '/../includes/booking-timeline.php')) {
            require_once __DIR__ . '/../includes/booking-timeline.php';
        }
        if (function_exists('logBookingEvent')) {
            $earlyText = $unused > 0
                ? "Left {$unused} night(s) before the booked check-out ({$bk['check_out_date']}); stayed {$stayed} night(s). Room released; the booked total is unchanged unless the stay was shortened via Adjust dates."
                : "Checked out on the booked check-out date ({$bk['check_out_date']}); stayed {$stayed} night(s). Room released.";
            logBookingEvent((int)($bk['id'] ?? 0), (string)($bk['booking_reference'] ?? ''), $unused > 0 ? 'Early check-out' : 'Check-out', 'check_out',
                $earlyText,
                null, null, 'admin', $userId, $userName, ['nights_stayed' => $stayed, 'nights_unused' => $unused, 'booked_check_out' => $bk['check_out_date']]);
        }
    } catch (Throwable $e) {
        error_log('early checkout log failed: ' . $e->getMessage());
    }
}

/**
 * Check a checked-in booking out through the balance gate, in one transaction:
 * booking row locked, balance re-derived, status flipped, room-type stock restored.
 * Used by every status-change path (update_status, quick modify) so none bypasses the
 * "checkout blocked while a balance is owed" rule. Room housekeeping status and the
 * override timeline entry are written after the commit.
 *
 * @return array{success:bool,message:string,override:bool,balance:float}
 */
function rh_checkout_with_gate(PDO $pdo, int $bookingId, ?int $userId, bool $override = false, ?string $userName = null): array
{
    $out = ['success' => false, 'message' => '', 'override' => false, 'balance' => 0.0];
    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $st = $pdo->prepare("SELECT id, status, room_id, booking_reference, check_in_date, check_out_date FROM bookings WHERE id = ? FOR UPDATE");
        $st->execute([$bookingId]);
        $bk = $st->fetch(PDO::FETCH_ASSOC);
        if (!$bk) {
            throw new RuntimeException('Booking not found.');
        }
        if ($bk['status'] !== 'checked-in') {
            throw new RuntimeException("Cannot check out a booking that is '" . $bk['status'] . "'.");
        }
        $settle = rh_checkout_settlement_reason($bk);
        if ($settle !== null) {
            throw new RuntimeException($settle);
        }
        $gate = evaluateCheckoutBalance($pdo, $bookingId, $userId, $override);
        $out['balance'] = $gate['balance'];
        if (!$gate['allowed']) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            $out['message'] = $gate['message'];
            return $out;
        }
        $pdo->prepare("UPDATE bookings SET status = 'checked-out', checkout_completed_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$bookingId]);
        $pdo->prepare("UPDATE rooms SET rooms_available = rooms_available + 1 WHERE id = ? AND rooms_available < total_rooms")->execute([$bk['room_id']]);
        // Same as processGuestCheckout(): room-service orders already charged to the folio stop being 'placed'
        // (so the room's active-order lock is released) and the booking stops holding its rooms. The room
        // status change below still finds the rooms: getBookingRooms() reads released rows too.
        if (!function_exists('closeFolioChargedRoomServiceOrders')) {
            require_once __DIR__ . '/../includes/room-management.php';
        }
        closeFolioChargedRoomServiceOrders($pdo, $bookingId);
        if (bookingAvailabilityTableExists('booking_rooms')) {
            $pdo->prepare("UPDATE booking_rooms SET released_at = NOW() WHERE booking_id = ? AND released_at IS NULL")->execute([$bookingId]);
        }
        if ($ownTx) {
            $pdo->commit();
        }
        rh_log_early_checkout($bk, $userId, $userName);
        updateBookingRoomsStatus($bookingId, 'cleaning', 'Checkout completed: ' . ($bk['booking_reference'] ?: ('Booking #' . $bookingId)), $userId);
        if ($gate['override']) {
            logCheckoutBalanceOverride($bookingId, (string)$bk['booking_reference'], (float)$gate['balance'], $userId, $userName);
            $out['override'] = true;
        }
        $out['success'] = true;
        return $out;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $out['message'] = $e->getMessage();
        return $out;
    }
}

/**
 * Get menu items for quick-add to booking folio
 *
 * @param string $menuType 'food' or 'drink'
 * @return array Menu items grouped by category
 */
function getMenuItemsForFolio(string $menuType = 'food'): array
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("
            SELECT mi.id, mi.item_name, mi.description, mi.price, mi.category, mi.is_featured
            FROM menu_items mi
            JOIN menu_categories mc ON mc.id = mi.category_id
            WHERE mi.is_available = 1 AND mc.slug = ?
            ORDER BY mi.category ASC, mi.display_order ASC, mi.item_name ASC
        ");
        $stmt->execute([$menuType]);

        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Group by sub-category
        $grouped = [];
        foreach ($items as $item) {
            $category = $item['category'] ?? 'Other';
            if (!isset($grouped[$category])) {
                $grouped[$category] = [];
            }
            $grouped[$category][] = $item;
        }

        return $grouped;
    } catch (PDOException $e) {
        error_log("getMenuItemsForFolio error: " . $e->getMessage());
        return [];
    }
}

/**
 * Ensure booking date adjustments support tables exist
 */
function ensureBookingDateAdjustmentsSupport(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $tableExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $columnExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");

        $tableExists = function (string $table) use ($tableExistsStmt): bool {
            $tableExistsStmt->execute([$table]);
            return (int)$tableExistsStmt->fetchColumn() > 0;
        };

        $ensureColumn = function (string $table, string $column, string $alterSql) use ($columnExistsStmt, $pdo): void {
            $columnExistsStmt->execute([$table, $column]);
            $exists = (int)$columnExistsStmt->fetchColumn() > 0;
            if (!$exists) {
                $pdo->exec($alterSql);
            }
        };

        // Create booking_date_adjustments table if not exists
        if (!$tableExists('booking_date_adjustments')) {
            $pdo->exec("CREATE TABLE booking_date_adjustments (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                booking_id INT UNSIGNED NOT NULL,
                booking_reference VARCHAR(50) NOT NULL,
                old_check_in_date DATE NOT NULL COMMENT 'Previous check-in date',
                new_check_in_date DATE NOT NULL COMMENT 'New check-in date',
                old_check_out_date DATE NOT NULL COMMENT 'Previous check-out date',
                new_check_out_date DATE NOT NULL COMMENT 'New check-out date',
                old_number_of_nights INT NOT NULL COMMENT 'Previous number of nights',
                new_number_of_nights INT NOT NULL COMMENT 'New number of nights',
                old_total_amount DECIMAL(10,2) NOT NULL COMMENT 'Previous booking total amount',
                new_total_amount DECIMAL(10,2) NOT NULL COMMENT 'New booking total amount',
                amount_delta DECIMAL(10,2) NOT NULL COMMENT 'Difference in amount (positive = additional charge, negative = refund)',
                adjustment_reason TEXT NOT NULL COMMENT 'Reason for the adjustment',
                adjusted_by INT UNSIGNED NOT NULL COMMENT 'Admin user ID who made the adjustment',
                adjusted_by_name VARCHAR(255) NOT NULL COMMENT 'Admin user name who made the adjustment',
                adjustment_timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the adjustment was made',
                ip_address VARCHAR(45) NULL COMMENT 'IP address of the admin making the adjustment',
                metadata JSON NULL COMMENT 'Additional metadata',
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_booking_date_adjustments_booking_id (booking_id),
                KEY idx_booking_date_adjustments_reference (booking_reference),
                KEY idx_booking_date_adjustments_timestamp (adjustment_timestamp),
                KEY idx_booking_date_adjustments_adjusted_by (adjusted_by),
                CONSTRAINT fk_booking_date_adjustments_booking_id FOREIGN KEY (booking_id)
                    REFERENCES bookings(id) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT fk_booking_date_adjustments_adjusted_by FOREIGN KEY (adjusted_by)
                    REFERENCES admin_users(id) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
    } catch (Throwable $e) {
        error_log('ensureBookingDateAdjustmentsSupport warning: ' . $e->getMessage());
    }
}

// Initialize booking date adjustments support on connection (gated — see rh_auto_migrate_enabled)
if (rh_auto_migrate_enabled()) {
    ensureBookingDateAdjustmentsSupport($pdo);
}

/**
 * Validate if a booking is eligible for date adjustment
 *
 * @param array $booking Booking data
 * @return array Validation result with 'allowed' and 'reason' keys
 */
function validateDateAdjustment(array $booking, ?string $newCheckIn = null, ?string $newCheckOut = null): array
{
    // Check if booking exists
    if (empty($booking['id'])) {
        return [
            'allowed' => false,
            'reason' => 'booking_not_found',
            'message' => 'Booking not found.'
        ];
    }

    // Cannot adjust dates for certain statuses
    $ineligibleStatuses = ['cancelled', 'checked-out', 'no-show'];

    if (in_array($booking['status'] ?? '', $ineligibleStatuses)) {
        return [
            'allowed' => false,
            'reason' => 'status_ineligible',
            'message' => 'Cannot adjust dates for bookings that are cancelled, checked-out, or no-show.'
        ];
    }

    // Validate dates if provided
    if ($newCheckIn !== null && $newCheckOut !== null) {
        $checkIn = DateTime::createFromFormat('Y-m-d', $newCheckIn);
        $checkOut = DateTime::createFromFormat('Y-m-d', $newCheckOut);

        if (!$checkIn || !$checkOut) {
            return [
                'allowed' => false,
                'reason' => 'invalid_date_format',
                'message' => 'Invalid date format. Use Y-m-d format.'
            ];
        }

        if ($checkIn >= $checkOut) {
            return [
                'allowed' => false,
                'reason' => 'invalid_date_range',
                'message' => 'Check-out date must be after check-in date.'
            ];
        }

        // Calculate new number of nights
        $newNights = $checkIn->diff($checkOut)->days;

        if ($newNights <= 0) {
            return [
                'allowed' => false,
                'reason' => 'invalid_nights',
                'message' => 'Booking must be for at least one night.'
            ];
        }

        // Prevent adjusting to past dates (allow today if check-in hasn't happened yet)
        $today = new DateTime('today');
        $currentCheckIn = DateTime::createFromFormat('Y-m-d', $booking['check_in_date'] ?? '');

        // If original check-in is in the past, allow adjustments but warn
        // If original check-in is today or future, don't allow past dates
        if ($currentCheckIn && $currentCheckIn >= $today && $checkIn < $today) {
            return [
                'allowed' => false,
                'reason' => 'past_date_not_allowed',
                'message' => 'Cannot adjust dates to the past. The new check-in date must be today or in the future.'
            ];
        }

        // Validate maximum stay duration (e.g., 30 nights)
        $maxStayNights = 30;
        if ($newNights > $maxStayNights) {
            return [
                'allowed' => false,
                'reason' => 'max_stay_exceeded',
                'message' => "Booking cannot exceed {$maxStayNights} nights. Please contact management for extended stays."
            ];
        }
    }

    return ['allowed' => true];
}

/**
 * Booked nightly rate of a booking, as a FINAL gross (VAT + levy included) per night.
 * Derived from the booking itself (never today's catalogue rate): room portion of the
 * stay (child supplement included, packages excluded) divided by the original nights.
 * Folio charges live in booking_charges and are not part of bookings.total_with_vat.
 *
 * @return array{gross:float,package_gross:float,room_gross:float,nights:int,per_night:float,total_with_vat:float}
 */
function rh_booked_stay_split(array $b): array
{
    $total = (float)($b['total_with_vat'] ?? 0);
    if ($total <= 0) {
        $total = (float)($b['total_amount'] ?? 0) + (float)($b['vat_amount'] ?? 0);
    }
    $base = (float)($b['total_amount'] ?? 0);
    $pkg = max(0.0, (float)($b['package_total'] ?? 0));
    // package_total is stored on the price basis (per vat_pricing_mode); gross it up the
    // same way a price is (no levy on packages).
    $pkgGross = 0.0;
    if ($pkg > 0) {
        if (!function_exists('rh_stay_totals')) {
            require_once __DIR__ . '/../includes/pricing.php';
        }
        $pkgGross = min($total, rh_stay_totals($pkg, 'price', false)['total_with_vat']);
    }
    $nights = max(1, (int)($b['number_of_nights'] ?? 1));
    $roomGross = max(0.0, round($total - $pkgGross, 2));
    return [
        'gross' => $total,
        'package_gross' => $pkgGross,
        'room_gross' => $roomGross,
        'nights' => $nights,
        'per_night' => $roomGross / $nights,
        'total_with_vat' => $total,
    ];
}

/**
 * Whether levy applies to a stored booking (it had levy when booked).
 */
function rh_booking_has_levy(array $b): bool
{
    return (float)($b['tourism_levy_amount'] ?? 0) > 0 || (float)($b['tourism_levy_percent'] ?? 0) > 0;
}

/**
 * Write a repriced stay's figures to the booking row consistently:
 * total_amount = net + levy (ex-VAT), vat_amount, tourism_levy_amount, total_with_vat,
 * and optionally nights / dates / child supplement. Does NOT touch payment columns:
 * call recalculateBookingFinancials() afterwards (inside the caller's transaction).
 *
 * @param array $tt result of rh_stay_totals() for the new FULL stay value (packages included)
 */
function rh_write_booking_stay_totals(PDO $pdo, int $bookingId, array $tt, ?int $nights = null, ?string $checkIn = null, ?string $checkOut = null, ?float $childSupplement = null): void
{
    $sets = ['total_amount = ?', 'vat_amount = ?', 'tourism_levy_amount = ?', 'total_with_vat = ?'];
    $vals = [round($tt['net'] + $tt['levy'], 2), $tt['vat'], $tt['levy'], $tt['total_with_vat']];
    if ($nights !== null) {
        $sets[] = 'number_of_nights = ?';
        $vals[] = $nights;
    }
    if ($checkIn !== null && $checkOut !== null) {
        $sets[] = 'check_in_date = ?';
        $sets[] = 'check_out_date = ?';
        $vals[] = $checkIn;
        $vals[] = $checkOut;
    }
    if ($childSupplement !== null) {
        $sets[] = 'child_supplement_total = ?';
        $vals[] = round($childSupplement, 2);
    }
    // Room packages worked out again for the new stay (rh_booking_package_requote(), owner 2026-11-26): when the
    // packages sit on THIS row, package_total is written in the same UPDATE as total_with_vat, so the booked nightly
    // rate (rh_booked_stay_split) never sees a total and a package total that disagree.
    $pq = (isset($tt['packages']) && is_array($tt['packages']) && !empty($tt['packages']['changed'])) ? $tt['packages'] : null;
    if ($pq !== null && (int)$pq['target_id'] === $bookingId) {
        $sets[] = 'package_total = ?';
        $vals[] = round((float)$pq['new_total'], 2);
    }
    $sets[] = 'updated_at = NOW()';
    $vals[] = $bookingId;
    $pdo->prepare('UPDATE bookings SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    if ($pq !== null) {
        rh_booking_package_requote_write($pdo, $bookingId, $pq);
    }
}

/**
 * Room packages of a booking's party worked out again for a stay change (owner 2026-11-26). Packages are saved on the
 * group's LEAD row (bookings.primary_booking_id NULL) and were charged at booking on the party's total adults x the lead
 * room's nights; they are recalculated on the same inputs from each row's saved price_type / price_amount:
 *   - $b is the lead (or a single booking): nights = $newNights;
 *   - $b is another room of the group: nights = the lead room's own nights (unchanged), so only an adults change moves it;
 *   - persons = adult_guests summed over the group's rooms that are not deleted / cancelled / no-show / expired, with
 *     $newAdults in place of $b's own when given.
 * Per-stay packages are kept. A lead whose package_total does not equal its booking_packages rows (older data) is NOT
 * recalculated: 'unverified' is set and 'note' tells staff. Read-only; null = nothing to work out (no packages, closed
 * lead, no id, $b without package_total).
 *
 * Amounts: old_total / new_total on the price basis (bookings.package_total, booking_packages.total_cost);
 * old_gross / new_gross are those grossed up the way rh_booked_stay_split() does (rh_stay_totals(...,'price',false)).
 *
 * @return array{target_id:int,self:bool,lead_ref:string,nights:int,old_nights:int,persons:int,old_total:float,
 *               new_total:float,old_gross:float,new_gross:float,changed:bool,unverified:bool,rows:array,lines:array,note:string}|null
 */
function rh_booking_package_requote(PDO $pdo, array $b, int $newNights, ?int $newAdults = null): ?array
{
    $tol = defined('BALANCE_TOLERANCE') ? (float)BALANCE_TOLERANCE : 0.01;
    $selfId = (int)($b['id'] ?? 0);
    if ($selfId <= 0) {
        return null;
    }
    if (!function_exists('rh_pkg_requote')) {
        require_once __DIR__ . '/../includes/pricing.php';
    }
    try {
        if (!array_key_exists('primary_booking_id', $b)) {
            $st = $pdo->prepare('SELECT primary_booking_id FROM bookings WHERE id = ?');
            $st->execute([$selfId]);
            $b['primary_booking_id'] = $st->fetchColumn() ?: null;
        }
        $leadId = !empty($b['primary_booking_id']) ? (int)$b['primary_booking_id'] : $selfId;
        $self = $leadId === $selfId;
        if ($self) {
            // A row passed without package_total is priced as today (rh_booked_stay_split sees no package either).
            if (!array_key_exists('package_total', $b) || (float)$b['package_total'] <= $tol) {
                return null;
            }
            $lead = $b;
        } else {
            $st = $pdo->prepare('SELECT id, booking_reference, number_of_nights, package_total, status, deleted_at FROM bookings WHERE id = ?');
            $st->execute([$leadId]);
            $lead = $st->fetch(PDO::FETCH_ASSOC);
            if (!$lead || (float)$lead['package_total'] <= $tol) {
                return null;
            }
        }
        if (!empty($lead['deleted_at']) || in_array(strtolower((string)($lead['status'] ?? '')), ['cancelled', 'no-show', 'expired'], true)) {
            return null;
        }
        $rs = $pdo->prepare('SELECT bp.id, bp.package_id, bp.package_name, bp.price_type, bp.price_amount, bp.quantity, bp.total_cost
            FROM booking_packages bp WHERE bp.booking_id = ? ORDER BY bp.id ASC');
        $rs->execute([$leadId]);
        $rows = $rs->fetchAll(PDO::FETCH_ASSOC);

        $cur = (string)getSetting('currency_symbol', 'MWK');
        $pkgTotal = round((float)$lead['package_total'], 2);
        $oldNights = max(1, (int)($lead['number_of_nights'] ?? 1));
        $nights = $self ? max(1, $newNights) : $oldNights;
        $gross = static function (float $v): float {
            return $v > 0 ? (float)rh_stay_totals($v, 'price', false)['total_with_vat'] : 0.0;
        };
        $out = [
            'target_id' => $leadId, 'self' => $self, 'lead_ref' => (string)($lead['booking_reference'] ?? ''),
            'nights' => $nights, 'old_nights' => $oldNights, 'persons' => 0,
            'old_total' => $pkgTotal, 'new_total' => $pkgTotal, 'old_gross' => $gross($pkgTotal), 'new_gross' => $gross($pkgTotal),
            'changed' => false, 'unverified' => false, 'rows' => [], 'lines' => [], 'note' => '',
        ];
        $rowSum = round(array_sum(array_map(static function ($r) {
            return (float)$r['total_cost'];
        }, $rows)), 2);
        if (!$rows || abs($rowSum - $pkgTotal) > $tol) {
            $out['unverified'] = true;
            $out['note'] = 'The package figures saved on this booking do not match (package total ' . $cur . ' ' . number_format($pkgTotal, 2)
                . ', package lines ' . $cur . ' ' . number_format($rowSum, 2) . '), so the package was not recalculated. Tell a manager.';
            return $out;
        }

        $ps = $pdo->prepare("SELECT id, adult_guests FROM bookings
            WHERE (id = ? OR primary_booking_id = ?) AND deleted_at IS NULL AND status NOT IN ('cancelled', 'no-show', 'expired')");
        $ps->execute([$leadId, $leadId]);
        $persons = 0;
        foreach ($ps->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $a = (int)$m['adult_guests'];
            if ((int)$m['id'] === $selfId && $newAdults !== null) {
                $a = $newAdults;
            }
            $persons += max(0, $a);
        }
        $out['persons'] = max(1, $persons);

        $rq = rh_pkg_requote($rows, $nights, $out['persons'], null, $cur, $oldNights);
        $out['rows'] = $rq['rows'];
        $out['lines'] = $rq['lines'];
        $out['new_total'] = $rq['new_total'];
        $out['new_gross'] = $gross($rq['new_total']);
        $out['changed'] = $rq['changed'];
        if ($rq['changed']) {
            $out['note'] = ($self ? 'Package' : 'The party package on ' . $out['lead_ref']) . ' recalculated: '
                . $cur . ' ' . number_format($out['old_gross'], 2) . ' → ' . $cur . ' ' . number_format($out['new_gross'], 2)
                . ' (' . implode('; ', $rq['lines']) . ').';
        }
        return $out;
    } catch (Throwable $e) {
        error_log('rh_booking_package_requote failed for booking ' . $selfId . ': ' . $e->getMessage());
        return null;
    }
}

/**
 * Save a changed rh_booking_package_requote() inside the caller's transaction: the booking_packages rows (quantity,
 * total_cost) and one History line on the package row's booking. When $bookingId is the lead, bookings.package_total
 * was already written with the stay totals (rh_write_booking_stay_totals). When $bookingId is another room of the
 * group, the lead row is locked and checked (its package_total must still be the quoted one, else the save stops so
 * nothing is half-written), its package_total and stay totals are moved by the package difference only (the room part
 * and its levy stay as they are), its balance is recalculated, and both rooms get a History line.
 */
function rh_booking_package_requote_write(PDO $pdo, int $bookingId, array $pq): void
{
    $tol = defined('BALANCE_TOLERANCE') ? (float)BALANCE_TOLERANCE : 0.01;
    $leadId = (int)$pq['target_id'];
    if (!function_exists('logBookingEvent')) {
        require_once __DIR__ . '/../includes/booking-timeline.php';
    }
    if ($leadId !== $bookingId) {
        $ls = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
        $ls->execute([$leadId]);
        $lead = $ls->fetch(PDO::FETCH_ASSOC);
        if (!$lead || abs(round((float)$lead['package_total'], 2) - round((float)$pq['old_total'], 2)) > $tol) {
            throw new RuntimeException('The party package on ' . ($pq['lead_ref'] ?: 'the lead room') . ' changed while this was being saved. Reload and try again.');
        }
        $split = rh_booked_stay_split($lead);
        $newGross = round($split['total_with_vat'] - $split['package_gross'] + (float)$pq['new_gross'], 2);
        $ltt = rh_stay_totals_with_package($newGross, (float)$pq['new_gross'], rh_booking_has_levy($lead));
        $pdo->prepare('UPDATE bookings SET total_amount = ?, vat_amount = ?, tourism_levy_amount = ?, total_with_vat = ?, package_total = ?, updated_at = NOW() WHERE id = ?')
            ->execute([round($ltt['net'] + $ltt['levy'], 2), $ltt['vat'], $ltt['levy'], $ltt['total_with_vat'], round((float)$pq['new_total'], 2), $leadId]);
    }
    $up = $pdo->prepare('UPDATE booking_packages SET quantity = ?, total_cost = ? WHERE id = ? AND booking_id = ?');
    foreach ($pq['rows'] as $r) {
        if (!empty($r['changed'])) {
            $up->execute([min(65535, max(1, (int)$r['new_quantity'])), round((float)$r['new_total'], 2), (int)$r['id'], $leadId]);
        }
    }
    if ($leadId !== $bookingId && function_exists('recalculateBookingFinancials')) {
        recalculateBookingFinancials($leadId);
    }

    $uid = isset($_SESSION['admin_user_id']) ? (int)$_SESSION['admin_user_id'] : 0;
    $who = trim((string)($_SESSION['admin_full_name'] ?? ($_SESSION['admin_username'] ?? '')));
    $byType = $uid > 0 ? 'admin' : 'system';
    $cur = (string)getSetting('currency_symbol', 'MWK');
    $old = $cur . ' ' . number_format((float)$pq['old_gross'], 2);
    $new = $cur . ' ' . number_format((float)$pq['new_gross'], 2);
    $desc = implode('; ', (array)$pq['lines']);
    $meta = ['old_package_total' => (float)$pq['old_total'], 'new_package_total' => (float)$pq['new_total'],
        'nights' => (int)$pq['nights'], 'persons' => (int)$pq['persons'], 'changed_from_booking_id' => $bookingId];
    $ref = static function (PDO $pdo, int $id): string {
        $s = $pdo->prepare('SELECT booking_reference FROM bookings WHERE id = ?');
        $s->execute([$id]);
        return (string)$s->fetchColumn();
    };
    logBookingEvent($leadId, $pq['lead_ref'] !== '' ? (string)$pq['lead_ref'] : $ref($pdo, $leadId), 'Package recalculated', 'financial',
        $desc, $old, $new, $byType, $uid ?: null, $who !== '' ? $who : null, $meta);
    if ($leadId !== $bookingId) {
        logBookingEvent($bookingId, $ref($pdo, $bookingId), 'Party package recalculated', 'financial',
            'The party package on ' . $pq['lead_ref'] . ' was recalculated after this room changed: ' . $desc, $old, $new,
            $byType, $uid ?: null, $who !== '' ? $who : null, $meta);
    }
}

/**
 * Price a booking for a different number of nights at its BOOKED nightly rate
 * (see rh_booked_stay_split) and return the new split; pure calculation, no writes.
 * $addBackNight: a removed rate-plan discount added back per night (rh_rate_plan_dropped(), staff date changes
 * only; early / late check-out pass nothing and keep the booked rate). The tourism levy is taken from the room part
 * only, never from packages (rh_stay_totals_with_package()).
 *
 * Room packages (owner 2026-11-26): per-night and per-person-per-night packages are worked out again for the new stay
 * (rh_booking_package_requote(): the party's adults x the lead room's nights). On the lead row the new package is part
 * of new_gross / totals; for another room of a group the lead's package can only move on an adults change, which is
 * written to the lead row. Either way the requote travels in totals['packages'] (and 'packages'), and
 * rh_write_booking_stay_totals() saves it. $pkgOpts: 'adults' => the booking's new adult count (edit booking only);
 * 'skip' => true keeps the package exactly as saved.
 *
 * @return array{old_gross:float,new_gross:float,delta:float,totals:array,per_night:float,new_child_supplement:float,
 *               package_gross:float,package_gross_old:float,packages:?array}
 */
function rh_reprice_at_booked_rate(array $b, int $newNights, float $addBackNight = 0.0, array $pkgOpts = []): array
{
    global $pdo;
    if (!function_exists('rh_stay_totals_with_package')) {
        require_once __DIR__ . '/../includes/pricing.php';
    }
    $split = rh_booked_stay_split($b);
    $newNights = max(1, $newNights);
    $addBackNight = max(0.0, $addBackNight);
    $pq = null;
    if (empty($pkgOpts['skip']) && $pdo instanceof PDO) {
        $pq = rh_booking_package_requote($pdo, $b, $newNights, isset($pkgOpts['adults']) ? (int)$pkgOpts['adults'] : null);
    }
    $pkgGross = $split['package_gross'];
    if ($pq !== null && $pq['self'] && $pq['changed']) {
        $pkgGross = (float)$pq['new_gross'];
    }
    $newGross = round(($split['per_night'] + $addBackNight) * $newNights + $pkgGross, 2);
    $tt = rh_stay_totals_with_package($newGross, $pkgGross, rh_booking_has_levy($b));
    if ($pq !== null && $pq['changed']) {
        $tt['packages'] = $pq;
    }
    $oldChild = (float)($b['child_supplement_total'] ?? 0);
    $newChild = $oldChild > 0 ? round($oldChild * ($newNights / $split['nights']), 2) : 0.0;
    return [
        'old_gross' => $split['total_with_vat'],
        'new_gross' => $tt['total_with_vat'],
        'delta' => round($tt['total_with_vat'] - $split['total_with_vat'], 2),
        'totals' => $tt,
        'per_night' => $split['per_night'] + $addBackNight,
        'new_child_supplement' => $newChild,
        'package_gross' => $pkgGross,
        'package_gross_old' => $split['package_gross'],
        'packages' => $pq,
    ];
}

/**
 * Calculate new booking amount based on date changes, at the guest's BOOKED nightly
 * rate (not today's catalogue rate). Amounts here are total_with_vat figures.
 *
 * @param array $booking Current booking data
 * @param string $newCheckIn New check-in date (Y-m-d)
 * @param string $newCheckOut New check-out date (Y-m-d)
 * @return array Calculation result with new amount, nights, and error if any
 */
function calculateDateAdjustmentAmount(array $booking, string $newCheckIn, string $newCheckOut, float $addBackNight = 0.0): array
{
    try {
        $checkIn = DateTime::createFromFormat('Y-m-d', $newCheckIn);
        $checkOut = DateTime::createFromFormat('Y-m-d', $newCheckOut);

        if (!$checkIn || !$checkOut) {
            return ['error' => 'Invalid date format. Use Y-m-d format.'];
        }
        if ($checkIn >= $checkOut) {
            return ['error' => 'Check-out date must be after check-in date.'];
        }
        $newNights = $checkIn->diff($checkOut)->days;
        if ($newNights <= 0) {
            return ['error' => 'Booking must be for at least one night.'];
        }

        $oldNights = (int)($booking['number_of_nights'] ?? 0);
        $oldChildSupplement = (float)($booking['child_supplement_total'] ?? 0);
        // $addBackNight: a removed rate-plan discount (rh_rate_plan_dropped(), RP-3); 0 keeps the booked rate as it is.
        $rp = rh_reprice_at_booked_rate($booking, $newNights, $addBackNight);
        $tt = $rp['totals'];

        return [
            'success' => true,
            'old_nights' => $oldNights,
            'new_nights' => $newNights,
            'nights_delta' => $newNights - $oldNights,
            'old_total_amount' => $rp['old_gross'],
            'new_total_amount' => $rp['new_gross'],
            'old_child_supplement' => $oldChildSupplement,
            'new_child_supplement' => $rp['new_child_supplement'],
            'child_supplement_delta' => $rp['new_child_supplement'] - $oldChildSupplement,
            'amount_delta' => $rp['delta'],
            'price_per_night' => round($rp['per_night'], 2),
            'vat_rate' => $tt['vat_rate'],
            'vat_amount' => $tt['vat'],
            'totals' => $tt,
        ];
    } catch (Throwable $e) {
        error_log("calculateDateAdjustmentAmount error: " . $e->getMessage());
        return ['error' => 'Failed to calculate adjustment amount.'];
    }
}

/**
 * Process booking date adjustment with full audit trail and financial impact
 *
 * @param int $bookingId Booking ID
 * @param string $newCheckIn New check-in date (Y-m-d)
 * @param string $newCheckOut New check-out date (Y-m-d)
 * @param string $reason Reason for adjustment
 * @param int $adjustedBy Admin user ID
 * @param string $adjustedByName Admin user name
 * @param array  $fee  Kept for unused nights when nights are cut (D-R1a): override ('' = the policy quote), reason,
 *                     quoted (the quote staff reviewed). Notice date = today (a shortening keyed in ahead).
 * @return array Result with success status and details
 */
function processBookingDateAdjustment(int $bookingId, string $newCheckIn, string $newCheckOut, string $reason, int $adjustedBy, string $adjustedByName, array $fee = []): array
{
    global $pdo;
    require_once __DIR__ . '/../includes/stay-change-lock.php';

    try {
        // Phase 2b: the booking row, its room types and rooms are locked FIRST, in the booking-creation order
        // (planned before BEGIN), so a block / job / booking saved meanwhile is seen by the re-check below.
        $adjPlan = rh_stay_lock_plan($pdo, $bookingId);
        $pdo->beginTransaction();
        rh_stay_take_locks($pdo, $adjPlan);

        // Get current booking with room and individual room info
        $stmt = $pdo->prepare("
            SELECT b.*, r.price_per_night, r.name as room_name, ir.room_number as individual_room_number
            FROM bookings b
            JOIN rooms r ON b.room_id = r.id
            LEFT JOIN individual_rooms ir ON b.individual_room_id = ir.id
            WHERE b.id = ?
            FOR UPDATE
        ");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$booking) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Booking not found.'];
        }

        // Validate adjustment eligibility (including date validations)
        $validation = validateDateAdjustment($booking, $newCheckIn, $newCheckOut);
        if (!$validation['allowed']) {
            $pdo->rollBack();
            return ['success' => false, 'message' => $validation['message']];
        }

        // RP-3: a length-of-stay / weekend / seasonal discount the new dates no longer qualify for is removed
        // (only when the dates change; early / late check-out never come through here).
        $dateDrop = ['removed' => false, 'per_night' => 0.0];
        $adjIn = DateTime::createFromFormat('!Y-m-d', $newCheckIn);
        $adjOut = DateTime::createFromFormat('!Y-m-d', $newCheckOut);
        if ($adjIn && $adjOut && $adjOut > $adjIn
            && ($newCheckIn !== substr((string)$booking['check_in_date'], 0, 10) || $newCheckOut !== substr((string)$booking['check_out_date'], 0, 10))) {
            if (!function_exists('rh_rate_plan_dropped')) {
                require_once __DIR__ . '/../includes/pricing.php';
            }
            $dateDrop = rh_rate_plan_dropped($pdo, $booking, $newCheckIn, $newCheckOut, (int)$adjIn->diff($adjOut)->days, (int)$booking['room_id']);
        }

        // Calculate new amount
        $calculation = calculateDateAdjustmentAmount($booking, $newCheckIn, $newCheckOut, (float)$dateDrop['per_night']);
        if (isset($calculation['error'])) {
            $pdo->rollBack();
            return ['success' => false, 'message' => $calculation['error']];
        }

        // Store old values
        $oldCheckIn = $booking['check_in_date'];
        $oldCheckOut = $booking['check_out_date'];
        $oldNights = (int)$booking['number_of_nights'];
        $oldTotalAmount = (float)($booking['total_with_vat'] ?? 0) > 0 ? (float)$booking['total_with_vat'] : (float)$booking['total_amount'] + (float)($booking['vat_amount'] ?? 0);
        $oldChildSupplement = (float)($booking['child_supplement_total'] ?? 0);

        // Phase 2b re-check under the locks: the NEW nights against bookings, blocks (room, room type, All rooms) and
        // room-closing maintenance, with a message naming the room, the night(s) and what is in the way.
        $adjGate = rh_validate_booking_stay_change($bookingId, $newCheckIn, $newCheckOut, null, null, $adjPlan);
        if (empty($adjGate['ok'])) {
            $pdo->rollBack();
            return ['success' => false, 'message' => (string)$adjGate['error']];
        }

        // Check room availability for new dates (excluding current booking)
        $availabilityCheck = isRoomAvailable($booking['room_id'], $newCheckIn, $newCheckOut, $bookingId);
        if (!$availabilityCheck) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Room is not available for the selected dates.'];
        }

        // If individual room is assigned, check its specific availability
        if (!empty($booking['individual_room_id'])) {
            $individualRoomAvailable = isIndividualRoomAvailable($booking['individual_room_id'], $newCheckIn, $newCheckOut, $bookingId);
            if (!$individualRoomAvailable) {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'The assigned individual room is not available for the selected dates. Please select different dates or reassign the room.'];
            }
        }

        // Kept for unused nights (D-R1a): quoted on the locked row before the write; notice = today.
        $unQ = rh_unused_nights_quote($pdo, $booking, $newCheckIn, $newCheckOut, date('Y-m-d'), ['new_gross' => (float)$calculation['new_total_amount']]);
        $unChoice = rh_unused_nights_choice($unQ, (string)($fee['override'] ?? ''), (string)($fee['reason'] ?? ''), (string)($fee['quoted'] ?? ''));
        if (!$unChoice['ok']) {
            $pdo->rollBack();
            return ['success' => false, 'message' => $unChoice['error']];
        }
        // A policy amount nobody was shown is never kept: the review must send back the quoted figure.
        if (!empty($unQ['overridable']) && (float)($unQ['amount'] ?? 0) > BALANCE_TOLERANCE
            && trim((string)($fee['quoted'] ?? '')) === '') {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Review the dates again: the amount kept for unused nights ('
                . number_format((float)$unQ['amount'], 2) . ') was not shown before saving. Nothing was changed.'];
        }

        // Reprice at the booked nightly rate: write net/levy/VAT/total_with_vat/nights/dates
        // consistently, then let recalculateBookingFinancials() derive amount_due,
        // credit_balance and payment_status (no direct amount_due writes).
        $newRoomTotal = $calculation['new_total_amount'];
        rh_write_booking_stay_totals(
            $pdo, $bookingId, $calculation['totals'], (int)$calculation['new_nights'],
            $newCheckIn, $newCheckOut, (float)$calculation['new_child_supplement']
        );
        if (!empty($dateDrop['removed'])) {
            rh_rate_plan_drop_clear($pdo, $bookingId);
        }
        // The kept amount's folio row goes in BEFORE the recalc, so owed / credit already include it.
        $unPost = rh_unused_nights_fee_post($pdo, $booking, $unQ, $unChoice, $adjustedBy, $adjustedByName, 'Adjust stay dates');
        if (!recalculateBookingFinancials($bookingId)) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Could not recalculate the booking balance.'];
        }
        $finStmt = $pdo->prepare("SELECT credit_balance, folio_charges_total FROM bookings WHERE id = ?");
        $finStmt->execute([$bookingId]);
        $finRow = $finStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $creditBalance = (float)($finRow['credit_balance'] ?? 0);
        $folioTotal = (float)($finRow['folio_charges_total'] ?? 0);
        // L1 (same guard as admin_update_checkout_date): a shorter stay must never leave paid money sitting on the
        // booking as credit ("overpayment lives in the credit note only"). Nothing is saved; staff use a refund or a
        // credit note ("Add / take off nights", or Check out & settle).
        if (round($creditBalance, 2) > round(max(0.0, (float)($booking['credit_balance'] ?? 0)), 2) + BALANCE_TOLERANCE) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'These dates would leave ' . getSetting('currency_symbol', 'MWK') . ' ' . number_format($creditBalance, 2)
                . ' paid that the guest no longer owes. Nothing was changed. Use "Add / take off nights" (refund or credit note), or Check out & settle if the guest is leaving today.'];
        }

        // Record adjustment in audit table
        $adjustmentStmt = $pdo->prepare("
            INSERT INTO booking_date_adjustments (
                booking_id, booking_reference,
                old_check_in_date, new_check_in_date,
                old_check_out_date, new_check_out_date,
                old_number_of_nights, new_number_of_nights,
                old_total_amount, new_total_amount,
                amount_delta, adjustment_reason,
                adjusted_by, adjusted_by_name,
                ip_address, metadata
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $adjustmentStmt->execute([
            $bookingId,
            $booking['booking_reference'],
            $oldCheckIn,
            $newCheckIn,
            $oldCheckOut,
            $newCheckOut,
            $oldNights,
            $calculation['new_nights'],
            $oldTotalAmount,
            $newRoomTotal,
            $calculation['amount_delta'],
            $reason,
            $adjustedBy,
            $adjustedByName,
            $_SERVER['REMOTE_ADDR'] ?? null,
            json_encode([
                'room_id' => $booking['room_id'],
                'room_name' => $booking['room_name'],
                'individual_room_number' => $booking['individual_room_number'] ?? null,
                'price_per_night' => $calculation['price_per_night'],
                'vat_rate' => $calculation['vat_rate'],
                'old_child_supplement' => $oldChildSupplement,
                'new_child_supplement' => $calculation['new_child_supplement'],
                'child_supplement_delta' => $calculation['child_supplement_delta'],
                'folio_charges_total' => $folioTotal,
                'credit_balance' => $creditBalance > 0 ? $creditBalance : null
            ])
        ]);

        $adjustmentId = $pdo->lastInsertId();

        // Log to timeline
        require_once __DIR__ . '/../includes/booking-timeline.php';

        $adjCs = (string)getSetting('currency_symbol', 'MWK');
        $deltaText = $calculation['amount_delta'] >= 0
            ? '+' . $adjCs . ' ' . number_format(abs($calculation['amount_delta']), 2) . ' additional charge'
            : '-' . $adjCs . ' ' . number_format(abs($calculation['amount_delta']), 2) . ' refund/credit';

        // Add credit note if applicable
        $creditNote = '';
        if ($creditBalance > BALANCE_TOLERANCE) {
            $creditNote = ' (Credit balance: ' . $adjCs . ' ' . number_format($creditBalance, 2) . ')';
        }

        $description = sprintf(
            "Stay dates adjusted: %s to %s → %s to %s (%d → %d nights, %s)%s",
            $oldCheckIn,
            $oldCheckOut,
            $newCheckIn,
            $newCheckOut,
            $oldNights,
            $calculation['new_nights'],
            $deltaText,
            $creditNote
        );
        if ($unPost['history'] !== '') {
            $description .= ' ' . $unPost['history'];
        }

        logBookingEvent(
            $bookingId,
            $booking['booking_reference'],
            'Stay dates adjusted',
            'date_adjustment',
            $description,
            json_encode(['old' => ['check_in' => $oldCheckIn, 'check_out' => $oldCheckOut, 'nights' => $oldNights, 'total' => $oldTotalAmount]]),
            json_encode(['new' => ['check_in' => $newCheckIn, 'check_out' => $newCheckOut, 'nights' => $calculation['new_nights'], 'total' => $newRoomTotal]]),
            'admin',
            $adjustedBy,
            $adjustedByName,
            [
                'adjustment_id' => $adjustmentId,
                'amount_delta' => $calculation['amount_delta'],
                'child_supplement_delta' => $calculation['child_supplement_delta'],
                'credit_balance' => $creditBalance > 0 ? $creditBalance : null,
                'reason' => $reason
            ]
        );

        $pdo->commit();

        if (!empty($dateDrop['removed'])) {
            rh_rate_plan_drop_log($bookingId, $booking['booking_reference'] ?? null, $dateDrop, (float)rh_booked_stay_split($booking)['per_night'],
                (float)$calculation['price_per_night'], (float)$oldTotalAmount, (float)$newRoomTotal, $adjustedByName);
        }

        return [
            'success' => true,
            'adjustment_id' => $adjustmentId,
            'calculation' => $calculation,
            'credit_balance' => $creditBalance > 0 ? $creditBalance : null,
            'rate_plan_removed' => $dateDrop,
            'unused_nights' => ['kept' => $unPost['amount'], 'text' => $unPost['history']],
            'message' => 'Booking dates adjusted successfully.'
 . ($creditBalance > 0 ? " Guest has a credit balance of " . $adjCs . ' ' . number_format($creditBalance, 2) . "." : '')
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (rh_is_lock_conflict($e)) {
            return ['success' => false, 'message' => rh_lock_conflict_message()];
        }
        if ($e instanceof RuntimeException && $e->getMessage() === rh_stay_lock_changed_message()) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
        error_log("processBookingDateAdjustment error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to process date adjustment: ' . $e->getMessage()];
    }
}

/**
 * Get date adjustment history for a booking
 *
 * @param int $bookingId Booking ID
 * @return array List of adjustments
 */
function getBookingDateAdjustments(int $bookingId): array
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("
            SELECT * FROM booking_date_adjustments
            WHERE booking_id = ?
            ORDER BY adjustment_timestamp DESC
        ");
        $stmt->execute([$bookingId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("getBookingDateAdjustments error: " . $e->getMessage());
        return [];
    }
}

/**
 * Ensure audit log tables exist for housekeeping and maintenance.
 * This function creates the audit tables if they don't exist.
 */
function ensureAuditLogTables(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $tableExistsStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");

        $tableExists = function (string $table) use ($tableExistsStmt): bool {
            $tableExistsStmt->execute([$table]);
            return (int)$tableExistsStmt->fetchColumn() > 0;
        };

        // Create housekeeping_audit_log table if not exists
        if (!$tableExists('housekeeping_audit_log')) {
            $pdo->exec("CREATE TABLE housekeeping_audit_log (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                assignment_id INT UNSIGNED NOT NULL COMMENT 'FK to housekeeping_assignments.id',
                action ENUM('created', 'updated', 'deleted', 'verified', 'status_changed', 'assigned', 'unassigned', 'priority_changed', 'notes_updated', 'recurring_created') NOT NULL COMMENT 'Type of action performed',
                old_values JSON NULL COMMENT 'Snapshot of data before change',
                new_values JSON NULL COMMENT 'Snapshot of data after change',
                changed_fields JSON NULL COMMENT 'Array of field names that changed',
                performed_by INT UNSIGNED DEFAULT NULL COMMENT 'Admin user ID who performed the action',
                performed_by_name VARCHAR(255) DEFAULT NULL COMMENT 'Username for historical accuracy',
                performed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the action was performed',
                ip_address VARCHAR(45) DEFAULT NULL COMMENT 'IP address of the user (optional, for security)',
                user_agent VARCHAR(500) DEFAULT NULL COMMENT 'Browser user agent (optional, for context)',
                PRIMARY KEY (id),
                KEY idx_housekeeping_audit_assignment (assignment_id),
                KEY idx_housekeeping_audit_action (action),
                KEY idx_housekeeping_audit_performed_by (performed_by),
                KEY idx_housekeeping_audit_performed_at (performed_at),
                CONSTRAINT fk_housekeeping_audit_assignment FOREIGN KEY (assignment_id) REFERENCES housekeeping_assignments (id) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT fk_housekeeping_audit_performed_by FOREIGN KEY (performed_by) REFERENCES admin_users (id) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Audit log for housekeeping assignments'");
        }

        // Create maintenance_audit_log table if not exists
        if (!$tableExists('maintenance_audit_log')) {
            $pdo->exec("CREATE TABLE maintenance_audit_log (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                maintenance_id INT UNSIGNED NOT NULL COMMENT 'FK to room_maintenance_schedules.id',
                action ENUM('created', 'updated', 'deleted', 'verified', 'status_changed', 'assigned', 'unassigned', 'priority_changed', 'notes_updated', 'recurring_created', 'type_changed') NOT NULL COMMENT 'Type of action performed',
                old_values JSON NULL COMMENT 'Snapshot of data before change',
                new_values JSON NULL COMMENT 'Snapshot of data after change',
                changed_fields JSON NULL COMMENT 'Array of field names that changed',
                performed_by INT UNSIGNED DEFAULT NULL COMMENT 'Admin user ID who performed the action',
                performed_by_name VARCHAR(255) DEFAULT NULL COMMENT 'Username for historical accuracy',
                performed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the action was performed',
                ip_address VARCHAR(45) DEFAULT NULL COMMENT 'IP address of the user (optional, for security)',
                user_agent VARCHAR(500) DEFAULT NULL COMMENT 'Browser user agent (optional, for context)',
                PRIMARY KEY (id),
                KEY idx_maintenance_audit_maintenance (maintenance_id),
                KEY idx_maintenance_audit_action (action),
                KEY idx_maintenance_audit_performed_by (performed_by),
                KEY idx_maintenance_audit_performed_at (performed_at),
                CONSTRAINT fk_maintenance_audit_maintenance FOREIGN KEY (maintenance_id) REFERENCES room_maintenance_schedules (id) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT fk_maintenance_audit_performed_by FOREIGN KEY (performed_by) REFERENCES admin_users (id) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Audit log for maintenance schedules'");
        }
    } catch (Throwable $e) {
        error_log('ensureAuditLogTables warning: ' . $e->getMessage());
    }
}

/**
 * Calculate changed fields between two arrays.
 *
 * @param array $oldData Old data
 * @param array $newData New data
 * @return array List of field names that changed
 */
function calculateChangedFields(array $oldData, array $newData): array
{
    $changedFields = [];
    $allKeys = array_unique(array_merge(array_keys($oldData), array_keys($newData)));

    foreach ($allKeys as $key) {
        $oldValue = $oldData[$key] ?? null;
        $newValue = $newData[$key] ?? null;

        // Compare values (handle JSON encoding for arrays)
        if (is_array($oldValue)) {
            $oldValue = json_encode($oldValue);
        }
        if (is_array($newValue)) {
            $newValue = json_encode($newValue);
        }

        if ((string)$oldValue !== (string)$newValue) {
            $changedFields[] = $key;
        }
    }

    return $changedFields;
}

/**
 * Log an action for housekeeping assignment.
 *
 * @param int $assignmentId Assignment ID
 * @param string $action Action performed (created, updated, deleted, verified, etc.)
 * @param array|null $oldData Old data (before change)
 * @param array|null $newData New data (after change)
 * @param int|null $performedBy User ID who performed the action
 * @param string|null $performedByName Username for historical accuracy
 * @return bool Success status
 */
if (!function_exists('logHousekeepingAction')) {
    function logHousekeepingAction(int $assignmentId, string $action, ?array $oldData, ?array $newData, ?int $performedBy, ?string $performedByName = null): bool
    {
        global $pdo;

        try {
            // Ensure audit tables exist
            ensureAuditLogTables($pdo);

            // Calculate changed fields
            $changedFields = null;
            if ($oldData !== null && $newData !== null) {
                $changedFields = calculateChangedFields($oldData, $newData);
            }

            $stmt = $pdo->prepare("
            INSERT INTO housekeeping_audit_log (
                assignment_id, action, old_values, new_values, changed_fields,
                performed_by, performed_by_name, ip_address, user_agent
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

            $stmt->execute([
                $assignmentId,
                $action,
                $oldData !== null ? json_encode($oldData) : null,
                $newData !== null ? json_encode($newData) : null,
                $changedFields !== null ? json_encode($changedFields) : null,
                $performedBy,
                $performedByName,
                $_SERVER['REMOTE_ADDR'] ?? null,
                $_SERVER['HTTP_USER_AGENT'] ?? null
            ]);

            return true;
        } catch (Throwable $e) {
            error_log('logHousekeepingAction error: ' . $e->getMessage());
            return false;
        }
    }
}

/**
 * Log an action for maintenance schedule.
 *
 * @param int $maintenanceId Maintenance ID
 * @param string $action Action performed (created, updated, deleted, verified, etc.)
 * @param array|null $oldData Old data (before change)
 * @param array|null $newData New data (after change)
 * @param int|null $performedBy User ID who performed the action
 * @param string|null $performedByName Username for historical accuracy
 * @return bool Success status
 */
if (!function_exists('logMaintenanceAction')) {
    function logMaintenanceAction(int $maintenanceId, string $action, ?array $oldData, ?array $newData, ?int $performedBy, ?string $performedByName = null): bool
    {
        global $pdo;

        try {
            // Ensure audit tables exist
            ensureAuditLogTables($pdo);

            // Calculate changed fields
            $changedFields = null;
            if ($oldData !== null && $newData !== null) {
                $changedFields = calculateChangedFields($oldData, $newData);
            }

            $stmt = $pdo->prepare("
            INSERT INTO maintenance_audit_log (
                maintenance_id, action, old_values, new_values, changed_fields,
                performed_by, performed_by_name, ip_address, user_agent
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

            $stmt->execute([
                $maintenanceId,
                $action,
                $oldData !== null ? json_encode($oldData) : null,
                $newData !== null ? json_encode($newData) : null,
                $changedFields !== null ? json_encode($changedFields) : null,
                $performedBy,
                $performedByName,
                $_SERVER['REMOTE_ADDR'] ?? null,
                $_SERVER['HTTP_USER_AGENT'] ?? null
            ]);

            return true;
        } catch (Throwable $e) {
            error_log('logMaintenanceAction error: ' . $e->getMessage());
            return false;
        }
    }
}

/**
 * Get audit log history for a housekeeping assignment.
 *
 * @param int $assignmentId Assignment ID
 * @return array List of audit log entries
 */
if (!function_exists('getHousekeepingAuditLog')) {
    function getHousekeepingAuditLog(int $assignmentId): array
    {
        global $pdo;

        try {
            ensureAuditLogTables($pdo);

            $stmt = $pdo->prepare("
            SELECT * FROM housekeeping_audit_log
            WHERE assignment_id = ?
            ORDER BY performed_at DESC
        ");
            $stmt->execute([$assignmentId]);
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Decode JSON fields
            foreach ($results as &$row) {
                if ($row['old_values'] !== null) {
                    $row['old_values'] = json_decode($row['old_values'], true);
                }
                if ($row['new_values'] !== null) {
                    $row['new_values'] = json_decode($row['new_values'], true);
                }
                if ($row['changed_fields'] !== null) {
                    $row['changed_fields'] = json_decode($row['changed_fields'], true);
                }
            }

            return $results;
        } catch (Throwable $e) {
            error_log('getHousekeepingAuditLog error: ' . $e->getMessage());
            return [];
        }
    }
}

/**
 * Get audit log history for a maintenance schedule.
 *
 * @param int $maintenanceId Maintenance ID
 * @return array List of audit log entries
 */
if (!function_exists('getMaintenanceAuditLog')) {
    function getMaintenanceAuditLog(int $maintenanceId): array
    {
        global $pdo;

        try {
            ensureAuditLogTables($pdo);

            $stmt = $pdo->prepare("
            SELECT * FROM maintenance_audit_log
            WHERE maintenance_id = ?
            ORDER BY performed_at DESC
        ");
            $stmt->execute([$maintenanceId]);
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Decode JSON fields
            foreach ($results as &$row) {
                if ($row['old_values'] !== null) {
                    $row['old_values'] = json_decode($row['old_values'], true);
                }
                if ($row['new_values'] !== null) {
                    $row['new_values'] = json_decode($row['new_values'], true);
                }
                if ($row['changed_fields'] !== null) {
                    $row['changed_fields'] = json_decode($row['changed_fields'], true);
                }
            }

            return $results;
        } catch (Throwable $e) {
            error_log('getMaintenanceAuditLog error: ' . $e->getMessage());
            return [];
        }
    }
}

/**
 * Get all audit log entries for housekeeping (admin view).
 *
 * @param int|null $limit Optional limit
 * @param int|null $offset Optional offset
 * @return array List of audit log entries with related data
 */
function getAllHousekeepingAuditLogs(?int $limit = null, ?int $offset = null): array
{
    global $pdo;

    try {
        ensureAuditLogTables($pdo);

        $sql = "
            SELECT hal.*,
                   ha.individual_room_id,
                   ir.room_number,
                   ir.room_name,
                   ha.status as current_status
            FROM housekeeping_audit_log hal
            LEFT JOIN housekeeping_assignments ha ON hal.assignment_id = ha.id
            LEFT JOIN individual_rooms ir ON ha.individual_room_id = ir.id
            ORDER BY hal.performed_at DESC
        ";

        if ($limit !== null) {
            $sql .= " LIMIT " . (int)$limit;
            if ($offset !== null) {
                $sql .= " OFFSET " . (int)$offset;
            }
        }

        $stmt = $pdo->query($sql);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Decode JSON fields
        foreach ($results as &$row) {
            if ($row['old_values'] !== null) {
                $row['old_values'] = json_decode($row['old_values'], true);
            }
            if ($row['new_values'] !== null) {
                $row['new_values'] = json_decode($row['new_values'], true);
            }
            if ($row['changed_fields'] !== null) {
                $row['changed_fields'] = json_decode($row['changed_fields'], true);
            }
        }

        return $results;
    } catch (Throwable $e) {
        error_log('getAllHousekeepingAuditLogs error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Get all audit log entries for maintenance (admin view).
 *
 * @param int|null $limit Optional limit
 * @param int|null $offset Optional offset
 * @return array List of audit log entries with related data
 */
function getAllMaintenanceAuditLogs(?int $limit = null, ?int $offset = null): array
{
    global $pdo;

    try {
        ensureAuditLogTables($pdo);

        $sql = "
            SELECT mal.*,
                   rms.individual_room_id,
                   ir.room_number,
                   ir.room_name,
                   rms.status as current_status,
                   rms.title
            FROM maintenance_audit_log mal
            LEFT JOIN room_maintenance_schedules rms ON mal.maintenance_id = rms.id
            LEFT JOIN individual_rooms ir ON rms.individual_room_id = ir.id
            ORDER BY mal.performed_at DESC
        ";

        if ($limit !== null) {
            $sql .= " LIMIT " . (int)$limit;
            if ($offset !== null) {
                $sql .= " OFFSET " . (int)$offset;
            }
        }

        $stmt = $pdo->query($sql);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Decode JSON fields
        foreach ($results as &$row) {
            if ($row['old_values'] !== null) {
                $row['old_values'] = json_decode($row['old_values'], true);
            }
            if ($row['new_values'] !== null) {
                $row['new_values'] = json_decode($row['new_values'], true);
            }
            if ($row['changed_fields'] !== null) {
                $row['changed_fields'] = json_decode($row['changed_fields'], true);
            }
        }

        return $results;
    } catch (Throwable $e) {
        error_log('getAllMaintenanceAuditLogs error: ' . $e->getMessage());
        return [];
    }
}

// ============================================================================
// STOCK MANAGEMENT INTEGRATION
// (Migration 015 — see admin/migrations/015_stock_management.php)
//
// All functions below are defensive: they no-op silently if stock tables
// have not yet been created. This ensures a fresh deployment that hasn't
// run the migration won't break booking charge flows.
// ============================================================================

/**
 * Returns true if the core stock tables exist.
 * Result is cached per request via static var.
 */
function ensureStockTablesExist(): bool
{
    static $checked = null;
    if ($checked !== null) {
        return $checked;
    }
    global $pdo;
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $stmt->execute(['stock_ingredients']);
        $checked = ((int)$stmt->fetchColumn() > 0);
    } catch (Throwable $e) {
        error_log('ensureStockTablesExist warning: ' . $e->getMessage());
        $checked = false;
    }
    return $checked;
}

/**
 * Map a charge type to a stock menu_type value (slug).
 * With dynamic categories this is now a pass-through for non-null slugs.
 */
function chargeTypeToMenuType(string $chargeType): ?string
{
    // Any non-empty string is a valid category slug now
    return ($chargeType !== '') ? $chargeType : null;
}

/**
 * True when stock_adjustments carries restore_of_type (migration 020). Restores record
 * which kind of deduction they reverse, so a pos_order line id and a room_service
 * charge id that happen to share a number can never mask one another. Cached.
 */
if (!function_exists('rh_stock_adjustments_has_restore_col')) {
    function rh_stock_adjustments_has_restore_col(): bool
    {
        static $has = null;
        if ($has !== null) {
            return $has;
        }
        global $pdo;
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_adjustments' AND COLUMN_NAME = 'restore_of_type'");
            $st->execute();
            $has = ((int)$st->fetchColumn() > 0);
        } catch (Throwable $e) {
            $has = false;
        }
        return $has;
    }
}

/**
 * Deduct stock for a menu item using its recipe.
 *
 * Walks the recipe ingredients and deducts each from stock using FIFO batch
 * consumption. Yield % is applied per recipe-line: an item that "uses 100g
 * cooked chicken at 60% yield" actually deducts 166.7g of raw chicken.
 *
 * Source attribution is recorded in stock_adjustments via $sourceType + $sourceId
 * so the deduction can later be traced back to the order/charge that caused it.
 *
 * @return bool true on success, false if no recipe / tables missing / failure.
 */
function deductStockForMenuItem(int $menuItemId, string $menuType, float $portions, string $sourceType, ?int $sourceId, ?int $doneBy): bool
{
    global $pdo;
    if ($portions <= 0) return true;
    if (!ensureStockTablesExist()) return false;
    if ($menuType === '') return false;
    if (!in_array($sourceType, ['pos_order', 'room_service', 'manual', 'stock_in', 'void_restore', 'wastage', 'expiry', 'recall'], true)) {
        $sourceType = 'manual';
    }

    $ownTx = !$pdo->inTransaction();
    $spName = null; // savepoint when running inside the caller's transaction

    try {
        if ($ownTx) $pdo->beginTransaction();

        // Step U3: read before the recipe rows (same snapshot); checked again once the ingredients are locked.
        $unitMark = rh_stock_unit_change_mark($pdo);

        // Fetch recipe + ingredients
        $stmt = $pdo->prepare("
            SELECT sri.ingredient_id, sri.quantity_per_portion, sri.yield_percent
            FROM stock_recipes sr
            INNER JOIN stock_recipe_ingredients sri ON sri.recipe_id = sr.id
            WHERE sr.menu_item_id = ? AND sr.menu_type = ?
        ");
        $stmt->execute([$menuItemId, $menuType]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            // No recipe — order is allowed, just no stock impact
            if ($ownTx) $pdo->commit();
            return true;
        }

        /* All-or-nothing: a failed ingredient must not leave the others deducted while the caller
         * records the line as not deducted (it would be deducted again on retry). Inside the
         * caller's transaction the partial work is undone back to this savepoint. */
        if (!$ownTx) {
            static $deductSpSeq = 0;
            $spName = 'rh_ded_' . (++$deductSpSeq);
            $pdo->exec('SAVEPOINT ' . $spName);
        }

        /* A recipe may list the same ingredient on several lines (stock-recipes.php rejects that, the
         * menu-management API did not): total them per ingredient so it is deducted once, in full,
         * and the retry guard below cannot mistake the second line for an already-done deduction. */
        $needByIngredient = [];
        foreach ($rows as $row) {
            $rawNeeded = ((float)$row['quantity_per_portion'] * $portions) / rh_stock_yield_factor((float)$row['yield_percent']);
            $rawNeeded = round($rawNeeded, 6);
            if ($rawNeeded <= 0) continue;
            $ingKey = (int)$row['ingredient_id'];
            $needByIngredient[$ingKey] = ($needByIngredient[$ingKey] ?? 0.0) + $rawNeeded;
        }

        /* Idempotency guard: a retried request must not deduct the same line twice.
         * Deductions are compared with restores for the SAME (source type, id,
         * ingredient): if an earlier deduction has since been restored (KDS recall, 86
         * before prep) the line is owed a fresh deduction, so a re-bump deducts again. */
        $dupDeductions = null;
        $dupRestores = null;
        if (($sourceType === 'room_service' || $sourceType === 'pos_order') && $sourceId !== null) {
            $dupDeductions = $pdo->prepare("
                SELECT COUNT(*)
                FROM stock_adjustments
                WHERE source_type = ?
                  AND source_id = ?
                  AND ingredient_id = ?
                  AND quantity_change < 0
            ");
            if (rh_stock_adjustments_has_restore_col()) {
                $dupRestores = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM stock_adjustments
                    WHERE source_type = 'void_restore'
                      AND restore_of_type = ?
                      AND source_id = ?
                      AND ingredient_id = ?
                ");
            }
        }

        ksort($needByIngredient); // lock order: ingredients by ascending id (same as restore and the sweep)
        /* Step U3: an item that changed its main unit (bottle -> shot) after the recipe was read would be deducted in the
         * old unit. Lock the items (ascending, as deductStockBatchFIFO does next) and check; a change waits or fails it. */
        if ($needByIngredient && rh_stock_unit_changes_ready($pdo)) {
            $unitIds = array_keys($needByIngredient);
            $pdo->prepare('SELECT id FROM stock_ingredients WHERE id IN (' . implode(',', array_fill(0, count($unitIds), '?')) . ') ORDER BY id FOR UPDATE')->execute($unitIds);
            rh_stock_unit_change_guard($pdo, $unitIds, $unitMark);
        }
        foreach ($needByIngredient as $ingredientId => $rawNeeded) {
            if ($dupDeductions) {
                $dupDeductions->execute([$sourceType, $sourceId, $ingredientId]);
                $priorDeductions = (int)$dupDeductions->fetchColumn();
                $priorRestores = 0;
                if ($dupRestores) {
                    $dupRestores->execute([$sourceType, $sourceId, $ingredientId]);
                    $priorRestores = (int)$dupRestores->fetchColumn();
                }
                if ($priorDeductions > $priorRestores) {
                    continue;
                }
            }
            // deductStockBatchFIFO() swallows its own errors and returns null (lock wait timeout,
            // ingredient gone): that is a FAILED deduction, never a success.
            if (deductStockBatchFIFO((int)$ingredientId, $rawNeeded, $sourceType, $sourceId, $doneBy) === null) {
                throw new RuntimeException("stock deduction failed for ingredient {$ingredientId}");
            }
        }

        if ($ownTx) {
            $pdo->commit();
        } elseif ($spName !== null) {
            $pdo->exec('RELEASE SAVEPOINT ' . $spName);
        }
        return true;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        } elseif ($spName !== null && $pdo->inTransaction()) {
            try {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $spName);
            } catch (Throwable $e2) {
                error_log('deductStockForMenuItem savepoint rollback failed: ' . $e2->getMessage());
            }
        }
        error_log("deductStockForMenuItem error (item {$menuItemId}/{$menuType}): " . $e->getMessage());
        return false;
    }
}

/**
 * Lock order across lines. One order / void / refund / close that deducts or restores several lines in
 * ONE transaction must hold every ingredient row those lines can touch before any line touches a batch;
 * otherwise line 1 (ingredient 5) then line 2 (ingredient 3) against another order's 3-then-5 can
 * deadlock. Locks, in ascending id, the recipe ingredients of the lines' menu items plus the ingredients
 * of every deduction already recorded against them (pos_order line ids / room_service charge ids).
 * Recipes are matched on menu_item_id alone (a superset when a food and a drink share an id: an extra
 * lock, never a missing one). The per-line calls then re-take locks they already hold.
 * Does nothing outside a transaction (a lock would be released at once). A lock conflict is rethrown
 * (the database has already rolled the caller's transaction back); any other failure is logged and the
 * per-line locks still apply. Returns the ingredient ids locked.
 *
 * @param array<int, array{menu_item_id?:int, source_type?:string, source_id?:int|null}> $lines
 */
function rh_stock_lock_ingredients_for_lines(PDO $pdo, array $lines): array
{
    if (!$lines || !$pdo->inTransaction()) {
        return [];
    }
    $itemIds = [];
    $srcIds = ['pos_order' => [], 'room_service' => []];
    foreach ($lines as $l) {
        $mid = (int)($l['menu_item_id'] ?? 0);
        if ($mid > 0) {
            $itemIds[$mid] = $mid;
        }
        $st = (string)($l['source_type'] ?? '');
        $sid = (int)($l['source_id'] ?? 0);
        if ($sid > 0 && isset($srcIds[$st])) {
            $srcIds[$st][$sid] = $sid;
        }
    }
    try {
        if (!ensureStockTablesExist()) {
            return [];
        }
        $ing = [];
        if ($itemIds) {
            $ids = array_values($itemIds);
            $q = $pdo->prepare("SELECT DISTINCT sri.ingredient_id FROM stock_recipes sr
                                  INNER JOIN stock_recipe_ingredients sri ON sri.recipe_id = sr.id
                                 WHERE sr.menu_item_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $q->execute($ids);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $iid) {
                $ing[(int)$iid] = (int)$iid;
            }
        }
        foreach ($srcIds as $st => $set) {
            if (!$set) {
                continue;
            }
            $ids = array_values($set);
            $q = $pdo->prepare("SELECT DISTINCT ingredient_id FROM stock_adjustments
                                 WHERE source_type = ? AND source_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $q->execute(array_merge([$st], $ids));
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $iid) {
                $ing[(int)$iid] = (int)$iid;
            }
        }
        unset($ing[0]);
        if (!$ing) {
            return [];
        }
        $lockIds = array_values($ing);
        sort($lockIds);
        $pdo->prepare("SELECT id FROM stock_ingredients WHERE id IN (" . implode(',', array_fill(0, count($lockIds), '?')) . ") ORDER BY id FOR UPDATE")
            ->execute($lockIds);
        return $lockIds;
    } catch (Throwable $e) {
        if (function_exists('rh_is_lock_conflict') && rh_is_lock_conflict($e)) {
            throw $e;
        }
        error_log('rh_stock_lock_ingredients_for_lines: ' . $e->getMessage());
        return [];
    }
}

/**
 * rh_stock_lock_ingredients_for_lines() for whole orders: every line of the given orders plus their
 * folio (room-service) charges. For paths that close / void several orders in one transaction.
 */
function rh_stock_lock_ingredients_for_orders(PDO $pdo, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
    if (!$orderIds || !$pdo->inTransaction()) {
        return [];
    }
    $lines = [];
    $in = implode(',', array_fill(0, count($orderIds), '?'));
    try {
        $q = $pdo->prepare("SELECT id, menu_item_id FROM stock_order_items WHERE order_id IN ($in)");
        $q->execute($orderIds);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $lines[] = ['menu_item_id' => (int)$r['menu_item_id'], 'source_type' => 'pos_order', 'source_id' => (int)$r['id']];
        }
    } catch (Throwable $e) {
        if (rh_is_lock_conflict($e)) {
            throw $e;
        }
        error_log('rh_stock_lock_ingredients_for_orders lines: ' . $e->getMessage());
    }
    try {
        $q = $pdo->prepare("SELECT id, source_item_id FROM booking_charges WHERE stock_order_id IN ($in)");
        $q->execute($orderIds);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $lines[] = ['menu_item_id' => (int)$r['source_item_id'], 'source_type' => 'room_service', 'source_id' => (int)$r['id']];
        }
    } catch (Throwable $e) {
        if (rh_is_lock_conflict($e)) {
            throw $e;
        }
        // booking_charges.stock_order_id missing on a legacy schema: no linked charges.
    }
    return rh_stock_lock_ingredients_for_lines($pdo, $lines);
}

/**
 * Ensure the batch ledger has enough active quantity to cover a deduction.
 *
 * Legacy/manual flows can leave ingredient totals ahead of active batches.
 * Counts every active batch with stock, including one past its expiry date that the expiry
 * sweep has not written off yet (it is still on the shelf and FIFO takes it first).
 * This helper mints a reconciliation batch for the uncovered gap WITHOUT
 * changing ingredient.current_quantity, so FIFO deductions stay batch-consistent.
 *
 * @return float Quantity added to reconciliation batches.
 */
function ensureStockBatchCoverageForDeduction(int $ingredientId, float $requiredQty, float $costPerUnit, ?int $doneBy, string $note = 'Auto stock batch reconciliation'): float
{
    global $pdo;
    if (!ensureStockTablesExist() || $requiredQty <= 0) {
        return 0.0;
    }

    $ownTx = !$pdo->inTransaction();

    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }

        // Lock order (every stock write path): the ingredient row before any of its batches.
        $pdo->prepare("SELECT id FROM stock_ingredients WHERE id = ? FOR UPDATE")->execute([$ingredientId]);

        $batchSel = $pdo->prepare("\n            SELECT quantity_remaining\n            FROM stock_batches\n            WHERE ingredient_id = ?\n              AND status = 'active'\n              AND quantity_remaining > 0.0001\n            FOR UPDATE\n        ");
        $batchSel->execute([$ingredientId]);

        $available = 0.0;
        foreach ($batchSel->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $available += (float)$row['quantity_remaining'];
        }

        $gap = round($requiredQty - $available, 6);
        if ($gap > 0.0001) {
            $tmpBatchNumber = 'TMP-R-' . date('YmdHis') . '-' . strtoupper(substr(str_replace('.', '', uniqid('', true)), -8));
            $ins = $pdo->prepare("\n                INSERT INTO stock_batches (\n                    ingredient_id, batch_number, quantity_received, quantity_remaining, cost_per_unit,\n                    supplier_name, supplier_contact, received_date, expiry_date, expiry_alert_days, status, notes, created_by\n                ) VALUES (?, ?, ?, ?, ?, NULL, NULL, CURDATE(), NULL, 7, 'active', ?, ?)\n            ");
            $ins->execute([
                $ingredientId,
                $tmpBatchNumber,
                $gap,
                $gap,
                max(0, $costPerUnit),
                mb_substr($note, 0, 500),
                $doneBy,
            ]);

            $batchId = (int)$pdo->lastInsertId();
            $batchNumber = 'R' . date('Ymd') . '-' . str_pad((string)$batchId, 6, '0', STR_PAD_LEFT);
            $pdo->prepare('UPDATE stock_batches SET batch_number = ? WHERE id = ?')->execute([$batchNumber, $batchId]);
        } else {
            $gap = 0.0;
        }

        if ($ownTx) {
            $pdo->commit();
        }
        return $gap;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("ensureStockBatchCoverageForDeduction error (ingredient {$ingredientId}, qty {$requiredQty}): " . $e->getMessage());
        return 0.0;
    }
}

/**
 * Deduct a quantity from a single ingredient's batches using FIFO.
 *
 * - Locks active batches (including expired-but-not-yet-swept ones) with
 *   SELECT ... FOR UPDATE to prevent races between concurrent orders.
 * - Walks oldest expiry first (NULL expiry = treated as last).
 * - If all batches exhausted, allows current_quantity to go negative (kitchen
 *   reality) but flags via stock_adjustments. UI surfaces this as a warning.
 * - Records each batch-level deduction in stock_batch_deductions so a later
 *   void/restore can put the stock back into the same batches.
 *
 * Honours an outer transaction if one already exists.
 *
 * @return int|null Returns the stock_adjustments.id created, or null on failure.
 */
function deductStockBatchFIFO(int $ingredientId, float $qty, string $sourceType, ?int $sourceId, ?int $doneBy): ?int
{
    global $pdo;
    if (!ensureStockTablesExist()) return null;
    $qty = round($qty, 6); // the columns hold 6 decimals: record exactly what is taken off
    if ($qty <= 0) return null;

    $ownTx = !$pdo->inTransaction();

    try {
        if ($ownTx) $pdo->beginTransaction();

        // Snapshot current cost for adjustment row
        $costStmt = $pdo->prepare("SELECT cost_per_unit FROM stock_ingredients WHERE id = ? FOR UPDATE");
        $costStmt->execute([$ingredientId]);
        $costRow = $costStmt->fetch(PDO::FETCH_ASSOC);
        if (!$costRow) {
            if ($ownTx) $pdo->rollBack();
            error_log("deductStockBatchFIFO: ingredient {$ingredientId} not found");
            return null;
        }
        $costAtTime = (float)$costRow['cost_per_unit'];

        // Lock active batches with stock remaining, oldest expiry first. A batch past its expiry date
        // stays 'active' until runStockExpiryCheck() sweeps it, so it is used first here: units sold
        // before the sweep leave that batch, and the sweep writes off only what is really left.
        // (Skipping it made those units leave stock twice: once by the sale, again by the sweep.)
        $batchStmt = $pdo->prepare("
            SELECT id, quantity_remaining, cost_per_unit
            FROM stock_batches
            WHERE ingredient_id = ?
              AND status = 'active'
              AND quantity_remaining > 0.0001
            ORDER BY (expiry_date IS NULL) ASC, expiry_date ASC, id ASC
            FOR UPDATE
        ");
        $batchStmt->execute([$ingredientId]);
        $batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);

        // Plan deductions
        $remaining = $qty;
        $plan = [];
        foreach ($batches as $b) {
            if ($remaining <= 0.0001) break;
            $take = min((float)$b['quantity_remaining'], $remaining);
            if ($take <= 0) continue;
            $plan[] = ['batch_id' => (int)$b['id'], 'qty' => $take, 'batch_remaining_after' => (float)$b['quantity_remaining'] - $take, 'cost' => (float)$b['cost_per_unit']];
            $remaining -= $take;
        }
        // Unallocated portion (negative stock allowed; no batch attribution)
        $unallocated = $remaining > 0.0001 ? $remaining : 0.0;

        // Compute weighted average cost from the actual batches consumed (not ingredient average)
        $planTotal = 0.0;
        $planCost = 0.0;
        foreach ($plan as $p) {
            $planTotal += $p['qty'];
            $planCost  += $p['qty'] * $p['cost'];
        }
        if ($unallocated > 0.0001) {
            // Unallocated portion falls back to ingredient average cost
            $planTotal += $unallocated;
            $planCost  += $unallocated * $costAtTime;
        }
        $weightedCostAtTime = ($planTotal > 0) ? round($planCost / $planTotal, 4) : $costAtTime;

        // Insert the adjustment row first
        $adjStmt = $pdo->prepare("
            INSERT INTO stock_adjustments (ingredient_id, quantity_change, reason, source_type, source_id, cost_at_time, adjusted_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $reason = match ($sourceType) {
            'pos_order'    => 'POS order deduction',
            'room_service' => 'Room service charge deduction',
            'wastage'      => 'Wastage deduction',
            'variance'     => 'Stock count variance',
            'expiry'       => 'Expired batch removed',
            'recall'       => 'Batch recalled',
            'void_restore' => 'Restore from voided charge',
            'stock_in'     => 'Stock received',
            default        => 'Manual adjustment',
        };
        $adjStmt->execute([$ingredientId, -$qty, $reason, $sourceType, $sourceId, $weightedCostAtTime, $doneBy]);
        $adjustmentId = (int)$pdo->lastInsertId();

        // Apply batch deductions
        $bdStmt = $pdo->prepare("INSERT INTO stock_batch_deductions (batch_id, adjustment_id, quantity_deducted, created_at) VALUES (?, ?, ?, NOW())");
        $bUpd = $pdo->prepare("UPDATE stock_batches SET quantity_remaining = ?, status = ?, updated_at = NOW() WHERE id = ?");
        foreach ($plan as $p) {
            $newRemaining = $p['batch_remaining_after'];
            $newStatus = ($newRemaining < 0.0001) ? 'depleted' : 'active';
            $bUpd->execute([max(0, $newRemaining), $newStatus, $p['batch_id']]);
            $bdStmt->execute([$p['batch_id'], $adjustmentId, $p['qty']]);
        }

        // Update aggregate quantity on ingredient (subtracts the FULL qty including unallocated)
        $ingUpd = $pdo->prepare("UPDATE stock_ingredients SET current_quantity = current_quantity - ?, updated_at = NOW() WHERE id = ?");
        $ingUpd->execute([$qty, $ingredientId]);

        if ($unallocated > 0.0001) {
            error_log(sprintf(
                "deductStockBatchFIFO: ingredient %d went negative by %.6f units (source=%s/%s)",
                $ingredientId,
                $unallocated,
                $sourceType,
                $sourceId ?? '-'
            ));
            rh_log_event('stock', 'warning', sprintf(
                'Ingredient #%d went negative by %.6f units — stock needs reconciliation.',
                $ingredientId,
                $unallocated
            ), ['ingredient_id' => $ingredientId, 'shortfall' => $unallocated, 'source_type' => $sourceType, 'source_id' => $sourceId]);
        }

        if ($ownTx) $pdo->commit();
        return $adjustmentId;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
        error_log("deductStockBatchFIFO error (ingredient {$ingredientId}, qty {$qty}): " . $e->getMessage());
        return null;
    }
}

/**
 * Restore stock for a previously-deducted menu item charge/order.
 *
 * Strategy:
 *   1. Find the original stock_adjustments rows for this charge (matched by
 *      source_type + source_id).
 *   2. Walk stock_batch_deductions linked to those adjustments and restore
 *      quantity_remaining to those exact batches (reactivating from depleted).
 *   3. Insert a void_restore stock_adjustments row.
 *   4. Update stock_ingredients.current_quantity.
 *
 * If we cannot trace the original (e.g. charge was placed before migration
 * but stock_tracked got set somehow), fall back to deducting by recipe and
 * adding back to general stock without batch attribution.
 */
function restoreStockForMenuItem(int $menuItemId, string $menuType, float $portions, string $reason, ?int $doneBy, ?int $originalChargeId, string $originalSourceType = 'room_service', array $opts = []): bool
{
    /* Optional behaviour (used by the order-delete helper; every other caller passes nothing):
     *  - skip_voided_wastage: deductions already reclassified as wastage ('Voided to wastage ...')
     *    count as already dealt with, so the un-wasted rest of a mixed line can still be restored.
     *  - trail_not_before: only trust adjustment rows created at/after this time, so a legacy row
     *    keyed on a reused id from an OLDER order is never mistaken for this line's trail. */
    $skipVoidedWastage = !empty($opts['skip_voided_wastage']);
    $trailNotBefore = isset($opts['trail_not_before']) && $opts['trail_not_before'] !== '' ? (string)$opts['trail_not_before'] : null;
    global $pdo;
    if ($portions <= 0) return true;
    if (!ensureStockTablesExist()) return false;
    if ($menuType === '') return false;

    $ownTx = !$pdo->inTransaction();

    try {
        if ($ownTx) $pdo->beginTransaction();

        // Step U3: read before the trail / recipe rows (same snapshot); checked again once the ingredients are locked.
        $unitMark = rh_stock_unit_change_mark($pdo);

        // Use the caller-supplied source type to find the original deduction adjustments.
        // Room-service charges use 'room_service'; POS orders use 'pos_order'.
        $sourceType = in_array($originalSourceType, ['pos_order', 'room_service', 'manual', 'variance', 'wastage'], true)
            ? $originalSourceType
            : 'room_service';

        /* Idempotency guard. A restore is written as a 'void_restore' adjustment keyed on
         * the original line id AND (restore_of_type) the kind of deduction it reverses, so a
         * pos_order line #7 and a room_service charge #7 can never mask each other. Restores
         * are paired against deductions oldest-first: a line that was restored (KDS recall,
         * 86 before prep) and then deducted again is owed one more restore, while a retried
         * or double-clicked void still cannot put the same deduction back twice.
         * Without migration 020 (no restore_of_type column) the legacy id-only check applies. */
        $hasRestoreCol = rh_stock_adjustments_has_restore_col();
        $restoredByIngredient = [];
        if ($originalChargeId !== null) {
            if ($hasRestoreCol) {
                $restCnt = $pdo->prepare("
                    SELECT ingredient_id, COUNT(*) AS n FROM stock_adjustments
                    WHERE source_type = 'void_restore' AND restore_of_type = ? AND source_id = ?" . ($trailNotBefore !== null ? " AND created_at >= ?" : "") . "
                    GROUP BY ingredient_id
                ");
                $restCnt->execute($trailNotBefore !== null ? [$sourceType, $originalChargeId, $trailNotBefore] : [$sourceType, $originalChargeId]);
                foreach ($restCnt->fetchAll(PDO::FETCH_ASSOC) as $rc) {
                    $restoredByIngredient[(int)$rc['ingredient_id']] = (int)$rc['n'];
                }
            } else {
                $restoreDupCheck = $pdo->prepare("
                    SELECT id FROM stock_adjustments
                    WHERE source_type = 'void_restore' AND source_id = ?
                    LIMIT 1
                ");
                $restoreDupCheck->execute([$originalChargeId]);
                if ($restoreDupCheck->fetchColumn()) {
                    if ($ownTx && $pdo->inTransaction()) $pdo->commit();
                    return true;
                }
            }
        }

        $byBatch = []; // batch_id => qty to add back
        $byIngredient = []; // ingredient_id => qty to add back (fallback / aggregate)
        $restCostNum = []; // ingredient_id => sum(qty x original cost_at_time) of the deductions restored
        $restCostDen = [];
        $closedWriteOffs = []; // restored quantity whose original batch is closed (recalled/wasted/expired): written off, not shelved
        $tracedQty = []; // ingredient_id => restored quantity that goes back through a batch row (shelved or written off with it)
        $tracedVal = []; // ingredient_id => that quantity x its batch cost
        $restAdjCost = []; // ingredient_id => cost_at_time written on the restore adjustment
        $hadDeductionTrail = false;

        if ($originalChargeId !== null) {
            $sel = $pdo->prepare("
                SELECT sa.id AS adjustment_id, sa.ingredient_id, sa.quantity_change, sa.cost_at_time, sbd.batch_id, sbd.quantity_deducted, COALESCE(sa.reason, '') AS adj_reason
                FROM stock_adjustments sa
                LEFT JOIN stock_batch_deductions sbd ON sbd.adjustment_id = sa.id
                WHERE sa.source_type = ? AND sa.source_id = ? AND sa.quantity_change < 0" . ($trailNotBefore !== null ? " AND sa.created_at >= ?" : "") . "
                ORDER BY sa.id ASC
            ");
            $sel->execute($trailNotBefore !== null ? [$sourceType, $originalChargeId, $trailNotBefore] : [$sourceType, $originalChargeId]);
            $hits = $sel->fetchAll(PDO::FETCH_ASSOC);
            $hadAnyHit = !empty($hits);
            if ($skipVoidedWastage && $hits) {
                // Already reclassified as wastage: treated as dealt with, and kept out of the restore pairing.
                $hits = array_values(array_filter($hits, static fn(array $h): bool => strncasecmp((string)$h['adj_reason'], 'Voided to wastage', 17) !== 0));
            }

            // Adjustments per ingredient, oldest first; the oldest N are already restored.
            $adjOrder = [];
            foreach ($hits as $h) {
                $adjOrder[(int)$h['ingredient_id']][(int)$h['adjustment_id']] = true;
            }
            $alreadyRestoredAdj = [];
            if ($hasRestoreCol) {
                foreach ($adjOrder as $ingId => $ids) {
                    $skip = $restoredByIngredient[$ingId] ?? 0;
                    foreach (array_keys($ids) as $aid) {
                        if ($skip <= 0) break;
                        $alreadyRestoredAdj[$aid] = true;
                        $skip--;
                    }
                }
            }
            if ($hits || $hadAnyHit) {
                $hadDeductionTrail = true;
            }

            // Partial void: the trace covers the whole original line, so scale the restore to the
            // voided share (portions / original line quantity). Only POS lines expose that quantity.
            $traceScale = 1.0;
            if ($hits && $sourceType === 'pos_order') {
                $oq = $pdo->prepare("SELECT quantity FROM stock_order_items WHERE id = ?");
                $oq->execute([$originalChargeId]);
                $origQty = (float)($oq->fetchColumn() ?: 0);
                if ($origQty > 0.0001 && $portions < $origQty - 0.0001) {
                    $traceScale = $portions / $origQty;
                }
            }

            /* Step U3: a deduction recorded before the item changed its main unit (bottle -> shot) is in the old unit.
             * It goes back in today's unit: quantity x factor, cost / factor (same value). Pairing above is by count. */
            $unitFactors = $hits ? rh_stock_unit_change_factors($pdo, array_keys($adjOrder)) : [];

            $seenAdj = [];
            foreach ($hits as $h) {
                $adjId = (int)$h['adjustment_id'];
                $ingId = (int)$h['ingredient_id'];
                if (isset($alreadyRestoredAdj[$adjId])) {
                    continue;
                }
                $unitScale = $unitFactors ? rh_stock_unit_change_scale($unitFactors, $ingId, $adjId) : 1.0;
                // The LEFT JOIN can multiply rows when one adjustment spans several batches.
                // Add quantity_change once per adjustment to avoid over-restoring the ingredient total.
                if (!isset($seenAdj[$adjId])) {
                    $seenAdj[$adjId] = true;
                    $restQ = abs((float)$h['quantity_change']) * $traceScale;
                    if ($unitScale !== 1.0) {
                        $restQ = round($restQ * $unitScale, 6);
                    }
                    $byIngredient[$ingId] = ($byIngredient[$ingId] ?? 0) + $restQ;
                    // The restore is valued at the FIFO cost the stock left at (not today's average),
                    // so usage minus restores nets to exactly what is still out.
                    $restCostNum[$ingId] = ($restCostNum[$ingId] ?? 0.0) + $restQ * ((float)$h['cost_at_time'] / $unitScale);
                    $restCostDen[$ingId] = ($restCostDen[$ingId] ?? 0.0) + $restQ;
                }
                if (!empty($h['batch_id'])) {
                    $bid = (int)$h['batch_id'];
                    $bq = (float)$h['quantity_deducted'] * $traceScale;
                    if ($unitScale !== 1.0) {
                        $bq = round($bq * $unitScale, 6);
                    }
                    $byBatch[$bid] = ($byBatch[$bid] ?? 0) + $bq;
                }
            }
        }

        // Every recorded deduction has already been restored: nothing left to put back.
        // (Must NOT fall through to the recipe fallback below, which would credit it again.)
        if ($hasRestoreCol && $hadDeductionTrail && empty($byIngredient)) {
            if ($ownTx && $pdo->inTransaction()) $pdo->commit();
            return true;
        }

        // Fallback: nothing found, recompute from recipe
        $usedRecipeFallback = false;
        if (empty($byIngredient)) {
            $usedRecipeFallback = true;
            $rec = $pdo->prepare("
                SELECT sri.ingredient_id, sri.quantity_per_portion, sri.yield_percent
                FROM stock_recipes sr
                INNER JOIN stock_recipe_ingredients sri ON sri.recipe_id = sr.id
                WHERE sr.menu_item_id = ? AND sr.menu_type = ?
            ");
            $rec->execute([$menuItemId, $menuType]);
            foreach ($rec->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rawNeeded = ((float)$row['quantity_per_portion'] * $portions) / rh_stock_yield_factor((float)$row['yield_percent']);
                $rawNeeded = round($rawNeeded, 6);
                if ($rawNeeded > 0) {
                    $byIngredient[(int)$row['ingredient_id']] = ($byIngredient[(int)$row['ingredient_id']] ?? 0) + $rawNeeded;
                }
            }
        }

        // Lock order: ingredient rows (by id) before any batch row, so concurrent restores / deductions
        // of overlapping ingredients cannot deadlock.
        if (!empty($byIngredient)) {
            $lockIds = array_map('intval', array_keys($byIngredient));
            sort($lockIds);
            $pdo->prepare("SELECT id FROM stock_ingredients WHERE id IN (" . implode(',', array_fill(0, count($lockIds), '?')) . ") ORDER BY id FOR UPDATE")->execute($lockIds);
            // Step U3: an item that changed its main unit since the rows above were read would be restored in the wrong unit.
            rh_stock_unit_change_guard($pdo, $lockIds, $unitMark);
        }

        if ($usedRecipeFallback && !empty($byIngredient) && empty($byBatch)) {
            $batchRestoreSel = $pdo->prepare("
                SELECT id, quantity_received, quantity_remaining
                FROM stock_batches
                WHERE ingredient_id = ?
                  AND status IN ('active', 'depleted')
                ORDER BY (expiry_date IS NULL) ASC, expiry_date ASC, id ASC
                FOR UPDATE
            ");
            foreach ($byIngredient as $ingId => $q) {
                $remainingRestore = $q;
                $batchRestoreSel->execute([$ingId]);
                foreach ($batchRestoreSel->fetchAll(PDO::FETCH_ASSOC) as $batchRow) {
                    if ($remainingRestore <= 0.0001) {
                        break;
                    }
                    $batchId = (int)$batchRow['id'];
                    $capacity = max(0.0, (float)$batchRow['quantity_received'] - (float)$batchRow['quantity_remaining']);
                    if ($capacity <= 0.0001) {
                        continue;
                    }
                    $restoreQty = min($capacity, $remainingRestore);
                    $byBatch[$batchId] = ($byBatch[$batchId] ?? 0) + $restoreQty;
                    $remainingRestore -= $restoreQty;
                }
            }
        }

        // Apply per-batch restorations (reactivate depleted batches if needed)
        if (!empty($byBatch)) {
            $bUpd = $pdo->prepare("
                UPDATE stock_batches
                SET quantity_remaining = quantity_remaining + ?,
                    status = CASE
                        WHEN status = 'depleted' THEN 'active'
                        ELSE status
                    END,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $bInfo = $pdo->prepare("SELECT ingredient_id, status, expiry_date, cost_per_unit FROM stock_batches WHERE id = ? FOR UPDATE");
            foreach ($byBatch as $batchId => $q) {
                $bInfo->execute([$batchId]);
                $info = $bInfo->fetch(PDO::FETCH_ASSOC);
                if (!$info) {
                    continue; // batch row deleted; the ingredient total below still restores
                }
                $tIng = (int)$info['ingredient_id'];
                $tracedQty[$tIng] = ($tracedQty[$tIng] ?? 0.0) + (float)$q;
                $tracedVal[$tIng] = ($tracedVal[$tIng] ?? 0.0) + (float)$q * (float)$info['cost_per_unit'];
                $bStatus = (string)$info['status'];
                $batchDatePassed = !empty($info['expiry_date']) && (string)$info['expiry_date'] < date('Y-m-d');
                // Active batch (even one past its date: the rest of it is still on the shelf and the sweep
                // writes it all off) or a used-up batch still in date: put the stock back into it.
                if ($bStatus === 'active' || ($bStatus === 'depleted' && !$batchDatePassed)) {
                    $bUpd->execute([$q, $batchId]);
                    continue;
                }
                // ASSUMPTION 2026-11-10: restored stock keeps its original batch. A batch that is not sellable
                // (recalled, written off as wasted, expired by the sweep, or used up and past its date) never
                // takes stock back and no fresh batch is minted: the quantity is written off at once at that
                // batch's own cost (the FIFO cost it left at), labelled by why the batch is closed.
                $kind = $bStatus === 'recalled' ? 'recall' : ($bStatus === 'wasted' ? 'wastage' : 'expiry');
                $closedWriteOffs[] = ['ingredient_id' => (int)$info['ingredient_id'], 'batch_id' => (int)$batchId, 'qty' => (float)$q, 'cost' => (float)$info['cost_per_unit'], 'kind' => $kind];
            }
        }

        // For each ingredient: insert restore adjustment + bump aggregate qty
        $adjStmt = $pdo->prepare($hasRestoreCol
            ? "INSERT INTO stock_adjustments (ingredient_id, quantity_change, reason, source_type, source_id, cost_at_time, adjusted_by, created_at, restore_of_type)
               VALUES (?, ?, ?, 'void_restore', ?, ?, ?, NOW(), ?)"
            : "INSERT INTO stock_adjustments (ingredient_id, quantity_change, reason, source_type, source_id, cost_at_time, adjusted_by, created_at)
               VALUES (?, ?, ?, 'void_restore', ?, ?, ?, NOW())");
        $costSel = $pdo->prepare("SELECT cost_per_unit FROM stock_ingredients WHERE id = ?");
        $ingUpd = $pdo->prepare("UPDATE stock_ingredients SET current_quantity = current_quantity + ?, updated_at = NOW() WHERE id = ?");

        foreach ($byIngredient as $ingId => $q) {
            if (!empty($restCostDen[$ingId]) && $restCostDen[$ingId] > 0.000001) {
                $costAtTime = round($restCostNum[$ingId] / $restCostDen[$ingId], 4); // column precision
            } else {
                $costSel->execute([$ingId]); // recipe fallback: no trail, today's average
                $costAtTime = (float)($costSel->fetchColumn() ?: 0);
            }
            $restAdjCost[$ingId] = $costAtTime;
            $adjArgs = [$ingId, $q, mb_substr($reason, 0, 250), $originalChargeId, $costAtTime, $doneBy];
            if ($hasRestoreCol) {
                $adjArgs[] = $sourceType;
            }
            $adjStmt->execute($adjArgs);
            $ingUpd->execute([$q, $ingId]);
        }

        // Restored quantity whose original batch is closed (recalled / wasted / expired): the void_restore
        // above still records the line as restored (idempotency), and the same quantity leaves again with
        // the writes a batch write-off makes (adjustment + stock_wastage row at the batch's cost):
        // recall -> 'recall' adjustment + 'Recall:' wastage row; wasted -> 'wastage' adjustment keyed on the
        // wastage id; expired -> 'expiry' adjustment, like the sweep.
        if ($closedWriteOffs) {
            $woAdj = $pdo->prepare("
                INSERT INTO stock_adjustments (ingredient_id, quantity_change, reason, source_type, source_id, cost_at_time, adjusted_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $woIng = $pdo->prepare("UPDATE stock_ingredients SET current_quantity = current_quantity - ?, updated_at = NOW() WHERE id = ?");
            $woBn = $pdo->prepare("SELECT batch_number FROM stock_batches WHERE id = ?");
            foreach ($closedWriteOffs as $w) {
                $wq = round($w['qty'], 6);
                if ($wq <= 0.0000005) continue;
                $woBn->execute([$w['batch_id']]);
                $bn = (string)($woBn->fetchColumn() ?: ('#' . $w['batch_id']));
                if ($w['kind'] === 'recall') {
                    $wReason = 'Recall: stock restored from voided charge (batch ' . $bn . ' was recalled)';
                    $aReason = 'Recalled batch ' . $bn . ': restored stock written off';
                } elseif ($w['kind'] === 'wastage') {
                    $wReason = 'Restored from voided charge: batch ' . $bn . ' was written off as wasted';
                    $aReason = 'Wasted batch ' . $bn . ': restored stock written off';
                } else {
                    $wReason = 'Expired batch ' . $bn . ' (restored from voided charge)';
                    $aReason = 'Expired batch removed (restored from voided charge)';
                }
                $woIng->execute([$wq, $w['ingredient_id']]);
                $wastageId = rh_insert_batch_wastage_row($pdo, $w['ingredient_id'], $w['batch_id'], $wq, $w['cost'], $wReason, $doneBy);
                $woAdj->execute([$w['ingredient_id'], -$wq, mb_substr($aReason, 0, 255), $w['kind'], $w['kind'] === 'wastage' ? $wastageId : $w['batch_id'], $w['cost'], $doneBy]);
            }
        }

        /* Step 8c S1: the part of the restore that had no batch to go back to (sold beyond the batches, or a
         * recipe-fallback leftover with no room in any batch) is added to the total above but to no batch. When a
         * delivery settled that deficit in between, the total would end above the batches. Put back an R-batch
         * (batch row only: the restore adjustment above already records the movement) of
         * min(untraced part, total - active batches) at the untraced part's OWN cost (what the sale charged for it,
         * not the blended cost_at_time); the fallback uses the restore adjustment's cost. 0 -> today's average. */
        $rGapSel = $pdo->prepare("SELECT (SELECT current_quantity FROM stock_ingredients WHERE id = ?) - COALESCE((SELECT SUM(quantity_remaining) FROM stock_batches WHERE ingredient_id = ? AND status = 'active' AND quantity_remaining > 0.0001), 0)");
        foreach ($byIngredient as $ingId => $q) {
            $untraced = round((float)$q - ($tracedQty[$ingId] ?? 0.0), 6);
            if ($untraced <= 0.0001) {
                continue;
            }
            $rGapSel->execute([$ingId, $ingId]);
            $rQty = round(min($untraced, (float)$rGapSel->fetchColumn()), 6);
            if ($rQty <= 0.0001) {
                continue;
            }
            if (!$usedRecipeFallback && !empty($restCostDen[$ingId])) {
                $rCost = ((float)($restCostNum[$ingId] ?? 0.0) - ($tracedVal[$ingId] ?? 0.0)) / $untraced;
            } else {
                $rCost = (float)($restAdjCost[$ingId] ?? 0.0);
            }
            $rCost = round($rCost, 4);
            if ($rCost <= 0.00001) {
                $costSel->execute([$ingId]);
                $rCost = (float)($costSel->fetchColumn() ?: 0);
            }
            $pdo->prepare("
                INSERT INTO stock_batches (ingredient_id, batch_number, quantity_received, quantity_remaining, cost_per_unit,
                    supplier_name, supplier_contact, received_date, expiry_date, expiry_alert_days, status, notes, created_by)
                VALUES (?, ?, ?, ?, ?, NULL, NULL, CURDATE(), NULL, 7, 'active', ?, ?)
            ")->execute([$ingId, 'TMP-R-' . strtoupper(substr(str_replace('.', '', uniqid('', true)), -12)), $rQty, $rQty, max(0.0, $rCost),
                'Restored stock: part that was sold beyond the batches', $doneBy]);
            $rBatchId = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE stock_batches SET batch_number = ? WHERE id = ?')
                ->execute(['R' . date('Ymd') . '-' . str_pad((string)$rBatchId, 6, '0', STR_PAD_LEFT), $rBatchId]);
        }

        if ($ownTx) $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
        error_log("restoreStockForMenuItem error (item {$menuItemId}/{$menuType}): " . $e->getMessage());
        return false;
    }
}

/**
 * Run lightweight expiry maintenance: mark expired active batches as 'expired'.
 * Called from stock dashboard / batch pages on each load (cheap UPDATE).
 *
 * Returns number of batches transitioned.
 */
function runStockExpiryCheck(): int
{
    global $pdo;
    if (!ensureStockTablesExist()) return 0;
    $today = date('Y-m-d'); // hotel date (PHP default tz = RH_TIMEZONE)
    $ownTx = !$pdo->inTransaction();
    try {
        // Ingredients with an expired batch still on the shelf (plain read, no lock yet).
        $idSel = $pdo->prepare("
            SELECT DISTINCT ingredient_id
            FROM stock_batches
            WHERE status = 'active'
              AND expiry_date IS NOT NULL
              AND expiry_date < ?
            ORDER BY ingredient_id
        ");
        $idSel->execute([$today]);
        $ingIds = array_map('intval', $idSel->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        error_log('runStockExpiryCheck error: ' . $e->getMessage());
        return 0;
    }

    $swept = 0;
    if (!$ownTx) {
        // Inside a caller's transaction: one pass, ingredients in ascending id order. No retry here:
        // a deadlock has already rolled the caller's transaction back.
        try {
            foreach ($ingIds as $ingId) {
                $swept += rh_stock_expiry_sweep_ingredient($pdo, $ingId, $today);
            }
            return $swept;
        } catch (Throwable $e) {
            error_log('runStockExpiryCheck error: ' . $e->getMessage());
            return 0;
        }
    }

    // Own transactions: one short transaction per ingredient, so the sweep never holds one
    // ingredient while waiting for another. A deadlock (1213) or lock wait timeout (1205) is retried once
    // after a full rollback; the retry re-reads the batches under lock (status 'active' only), so
    // nothing is ever written off twice.
    foreach ($ingIds as $ingId) {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $pdo->beginTransaction();
                $n = rh_stock_expiry_sweep_ingredient($pdo, $ingId, $today);
                $pdo->commit();
                $swept += $n;
                break;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($attempt === 0 && rh_is_lock_conflict($e)) {
                    continue;
                }
                error_log("runStockExpiryCheck error (ingredient {$ingId}): " . $e->getMessage());
                break;
            }
        }
    }
    return $swept;
}

/**
 * Write off one ingredient's expired active batches (the expiry sweep's writes). Lock order, as on
 * every stock write path: the ingredient row first, then its batches. Caller owns the transaction.
 * Returns the number of batches moved to 'expired'.
 */
function rh_stock_expiry_sweep_ingredient(PDO $pdo, int $ingredientId, string $today): int
{
    $pdo->prepare("SELECT id FROM stock_ingredients WHERE id = ? FOR UPDATE")->execute([$ingredientId]);
    $sel = $pdo->prepare("
        SELECT id, ingredient_id, batch_number, quantity_remaining, cost_per_unit
        FROM stock_batches
        WHERE ingredient_id = ?
          AND status = 'active'
          AND expiry_date IS NOT NULL
          AND expiry_date < ?
        ORDER BY id
        FOR UPDATE
    ");
    $sel->execute([$ingredientId, $today]);
    $batches = $sel->fetchAll(PDO::FETCH_ASSOC);

    $ingUpd = $pdo->prepare("UPDATE stock_ingredients SET current_quantity = current_quantity - ?, updated_at = NOW() WHERE id = ?");
    $adjIns = $pdo->prepare("
        INSERT INTO stock_adjustments (ingredient_id, quantity_change, reason, source_type, source_id, cost_at_time, adjusted_by, created_at)
        VALUES (?, ?, 'Expired batch removed', 'expiry', ?, ?, NULL, NOW())
    ");
    $batchUpd = $pdo->prepare("UPDATE stock_batches SET quantity_remaining = 0, status = 'expired', updated_at = NOW() WHERE id = ?");

    foreach ($batches as $batch) {
        $quantity = max(0.0, (float)$batch['quantity_remaining']);
        if ($quantity > 0.0001) {
            $ingUpd->execute([$quantity, (int)$batch['ingredient_id']]);
            $adjIns->execute([(int)$batch['ingredient_id'], -$quantity, (int)$batch['id'], (float)$batch['cost_per_unit']]);
            // Mirror the write-off into stock_wastage so wastage totals/dashboards include it.
            rh_insert_batch_wastage_row($pdo, (int)$batch['ingredient_id'], (int)$batch['id'], $quantity, (float)$batch['cost_per_unit'], 'Expired batch ' . (string)($batch['batch_number'] ?? ('#' . $batch['id'])), null);
        }
        $batchUpd->execute([(int)$batch['id']]);
    }
    return count($batches);
}

/**
 * Insert a stock_wastage row for a batch write-off (expiry / recall / wasted) using the
 * batch's own cost. recorded_date is the hotel date. Caller owns the transaction and writes
 * the stock_adjustments / stock_batches / stock_ingredients side. Returns the wastage id.
 */
function rh_insert_batch_wastage_row(PDO $pdo, int $ingredientId, int $batchId, float $qty, float $costPerUnit, string $reason, ?int $userId): int
{
    $pdo->prepare("
        INSERT INTO stock_wastage (ingredient_id, batch_id, quantity, cost_per_unit, wastage_cost, reason, recorded_date, recorded_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([$ingredientId, $batchId, $qty, $costPerUnit, round($qty * $costPerUnit, 4), mb_substr($reason, 0, 255), date('Y-m-d'), $userId]);
    return (int)$pdo->lastInsertId();
}

/**
 * Batch/total reconcile for receiving. Sales beyond the batches go 'unallocated' (the ingredient
 * total goes negative while batches stop at 0), so a plain receipt would leave batch sum above
 * current_quantity. Given the ingredient's quantity BEFORE the receipt (row already locked by the
 * caller), returns how much of the received quantity must settle that deficit so that
 * batch sum == current_quantity afterwards.
 *
 * @return array{remaining: float, settled: float} remaining = quantity_remaining for the new batch.
 */
function rh_stock_receipt_settlement(PDO $pdo, int $ingredientId, float $oldQty, float $receivedQty): array
{
    $st = $pdo->prepare("SELECT COALESCE(SUM(quantity_remaining), 0) FROM stock_batches WHERE ingredient_id = ? AND status = 'active' FOR UPDATE");
    $st->execute([$ingredientId]);
    $deficit = (float)$st->fetchColumn() - $oldQty;
    if ($deficit <= 0.0001) {
        return ['remaining' => $receivedQty, 'settled' => 0.0, 'deficit' => 0.0];
    }
    $settled = min($deficit, $receivedQty);
    return ['remaining' => max(0.0, round($receivedQty - $settled, 6)), 'settled' => round($settled, 6), 'deficit' => round($deficit, 6)];
}

/**
 * Late cost (owner 2026-10-22): stock sold before it had a cost (a deficit sold at 0) gets its sale
 * cost filled in by the delivery that settles the deficit, so COGS and profit become right.
 *
 * Call inside the receipt's transaction right after rh_stock_receipt_settlement() when 'settled' > 0.
 * The deficit's sold-at-zero lines are the ingredient's most recent POS deductions (source_type
 * 'pos_order' only) that went beyond the batches (unallocated) at a zero unit cost, newest first until
 * they add up to the deficit; the settled quantity is then spread over them in FIFO order (oldest sale
 * first) and never exceeds what the receipt settled. For each affected order stock_orders.total_cost
 * grows by quantity x the receipt's unit cost (stock_order_items has no cost column; revenue, VAT and
 * receipts are never touched) and a 'cost_filled' audit row is written.
 * Already-filled quantity is remembered through those audit rows (order + ingredient + quantity): it is
 * taken off the order's lines before picking, so a later deficit (wastage, count-down, room service,
 * or a settle that filled nothing) can never cost the same sale twice. Lines that were restored/voided,
 * and voided orders, are skipped.
 * Atomic: every change is worked out first, then the cost updates and audit rows are applied together
 * under a savepoint; on any failure nothing is half-applied and the delivery carries on (empty result).
 *
 * @return array{orders: int, amount: float}
 */
function rh_stock_backcost_settled_deficit(PDO $pdo, int $ingredientId, float $deficit, float $settledQty, float $unitCost, ?int $userId, string $source = 'receipt'): array
{
    $result = ['orders' => 0, 'amount' => 0.0];
    if ($settledQty <= 0.0001 || $deficit <= 0.0001 || $unitCost <= 0.00001) {
        return $result;
    }
    $settledQty = min($settledQty, $deficit);
    $perOrder = [];
    try {
        $st = $pdo->prepare("
            SELECT a.id AS adj_id, a.source_id AS line_id, (-a.quantity_change) AS qty, a.cost_at_time,
                   COALESCE((SELECT SUM(bd.quantity_deducted) FROM stock_batch_deductions bd WHERE bd.adjustment_id = a.id), 0) AS alloc_qty,
                   COALESCE((SELECT SUM(bd.quantity_deducted * b.cost_per_unit) FROM stock_batch_deductions bd INNER JOIN stock_batches b ON b.id = bd.batch_id WHERE bd.adjustment_id = a.id), 0) AS alloc_cost,
                   o.id AS order_id
            FROM stock_adjustments a
            INNER JOIN stock_order_items soi ON soi.id = a.source_id
            INNER JOIN stock_orders o ON o.id = soi.order_id
            WHERE a.ingredient_id = ? AND a.source_type = 'pos_order' AND a.quantity_change < 0
              AND o.status <> 'voided'
              AND NOT EXISTS (SELECT 1 FROM stock_adjustments r WHERE r.source_type = 'void_restore' AND r.ingredient_id = a.ingredient_id AND r.source_id = a.source_id)
            ORDER BY a.id DESC
            LIMIT 400
        ");
        $st->execute([$ingredientId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        // Main-unit change (Step U3): sales recorded up to the item's latest change are in an old unit, and a change needs
        // stock of 0 or more, so none of them is part of a deficit opened after it. They are left as they are (their cost
        // of sale never changes); fills recorded before the change belong to them and are not counted either.
        $unitChgAdj = 0;
        $unitChgAt = null;
        if ($rows && function_exists('rh_stock_unit_changes_ready') && rh_stock_unit_changes_ready($pdo)) {
            $uc = $pdo->prepare('SELECT last_adjustment_id, changed_at FROM stock_unit_changes WHERE ingredient_id = ? ORDER BY id DESC LIMIT 1 LOCK IN SHARE MODE');
            $uc->execute([$ingredientId]);
            $ucRow = $uc->fetch(PDO::FETCH_ASSOC);
            if ($ucRow) {
                $unitChgAdj = (int)$ucRow['last_adjustment_id'];
                $unitChgAt = (string)$ucRow['changed_at'];
                $rows = array_values(array_filter($rows, static fn($r) => (int)$r['adj_id'] > $unitChgAdj));
            }
        }
        if (!$rows) {
            return $result;
        }

        // Quantity already back-costed per order for this ingredient (from the 'cost_filled' audit rows).
        $orderIds = array_values(array_unique(array_map(static fn($r) => (int)$r['order_id'], $rows)));
        $filled = [];
        foreach (array_chunk($orderIds, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $as = $pdo->prepare("SELECT order_id, details FROM stock_order_audit WHERE event = 'cost_filled' AND order_id IN ($ph)"
                . ($unitChgAt !== null ? ' AND created_at >= ?' : ''));
            $as->execute($unitChgAt !== null ? array_merge($chunk, [$unitChgAt]) : $chunk);
            foreach ($as->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                $d = json_decode((string)$ar['details'], true);
                if (is_array($d) && (int)($d['ingredient_id'] ?? 0) === $ingredientId) {
                    $oid = (int)$ar['order_id'];
                    $filled[$oid] = ($filled[$oid] ?? 0.0) + (float)($d['quantity'] ?? 0);
                }
            }
        }

        // Each line's still-open portion. Filled quantity comes off the order's oldest zero-cost lines first.
        $lines = [];
        foreach ($rows as $r) {
            $unalloc = (float)$r['qty'] - (float)$r['alloc_qty'];
            if ($unalloc <= 0.0001) continue;
            // Cost the unallocated part was booked at = whole-line cost less the batch part.
            $unallocCost = (((float)$r['cost_at_time'] * (float)$r['qty']) - (float)$r['alloc_cost']) / $unalloc;
            $lines[] = ['adj_id' => (int)$r['adj_id'], 'order_id' => (int)$r['order_id'], 'unalloc' => $unalloc, 'zero' => $unallocCost <= 0.0005];
        }
        usort($lines, static fn($x, $y) => $x['adj_id'] <=> $y['adj_id']);
        foreach ($lines as &$ln) {
            if (!$ln['zero']) continue;
            $used = min($ln['unalloc'], $filled[$ln['order_id']] ?? 0.0);
            if ($used > 0) {
                $filled[$ln['order_id']] -= $used;
                $ln['unalloc'] -= $used; // already costed by an earlier delivery: not part of an open deficit
            }
        }
        unset($ln);

        // Newest first: keep the open zero-cost portions that add up to the deficit.
        $need = $deficit;
        $picked = [];
        foreach (array_reverse($lines) as $ln) {
            if ($need <= 0.0001) break;
            if ($ln['unalloc'] <= 0.0001) continue;
            $take = min($ln['unalloc'], $need);
            $need -= $take;
            if (!$ln['zero']) continue; // it was costed: nothing to fill (still part of the deficit)
            $picked[] = ['order_id' => $ln['order_id'], 'qty' => $take];
        }
        if (!$picked) {
            return $result;
        }
        // FIFO: oldest sale gets the settled quantity first.
        $picked = array_reverse($picked);
        $left = $settledQty;
        foreach ($picked as $p) {
            if ($left <= 0.0001) break;
            $q = min($p['qty'], $left);
            $left -= $q;
            $perOrder[$p['order_id']] = ($perOrder[$p['order_id']] ?? 0.0) + $q;
        }
    } catch (Throwable $e) {
        error_log('rh_stock_backcost_settled_deficit: ' . $e->getMessage());
        return ['orders' => 0, 'amount' => 0.0]; // nothing applied yet; the delivery itself carries on
    }
    if (!$perOrder) {
        return $result;
    }

    // Apply every cost update + audit row together, or none.
    $ownTx = false;
    $savepoint = false;
    try {
        if ($pdo->inTransaction()) {
            $pdo->exec('SAVEPOINT rh_backcost');
            $savepoint = true;
        } else {
            $pdo->beginTransaction();
            $ownTx = true;
        }
        $upd = $pdo->prepare("UPDATE stock_orders SET total_cost = total_cost + ? WHERE id = ?");
        $aud = $pdo->prepare("INSERT INTO stock_order_audit (order_id, actor_id, actor_name, event, details, ip_address) VALUES (?, ?, NULL, 'cost_filled', ?, ?)");
        $orders = 0;
        $amount = 0.0;
        foreach ($perOrder as $orderId => $q) {
            $add = round($q * $unitCost, 4);
            if ($add <= 0) continue;
            $upd->execute([$add, $orderId]);
            $aud->execute([$orderId, $userId, json_encode(['ingredient_id' => $ingredientId, 'quantity' => round($q, 6), 'unit_cost' => $unitCost, 'cost_added' => $add, 'source' => $source]), $_SERVER['REMOTE_ADDR'] ?? null]);
            $orders++;
            $amount += $add;
        }
        if ($savepoint) {
            $pdo->exec('RELEASE SAVEPOINT rh_backcost');
        } elseif ($ownTx) {
            $pdo->commit();
        }
        $result = ['orders' => $orders, 'amount' => round($amount, 4)];
    } catch (Throwable $e) {
        error_log('rh_stock_backcost_settled_deficit: ' . $e->getMessage());
        try {
            if ($savepoint && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT rh_backcost');
                $pdo->exec('RELEASE SAVEPOINT rh_backcost');
            } elseif ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable $e2) {
            error_log('rh_stock_backcost_settled_deficit rollback: ' . $e2->getMessage());
        }
        // A failed back-cost must not block the delivery itself (the receipt is the source of truth).
        return ['orders' => 0, 'amount' => 0.0];
    }
    if ($result['orders'] > 0 && function_exists('rh_log_event')) {
        try {
            rh_log_event('stock', 'info', sprintf('Late cost filled on %d sale(s) for ingredient #%d: +%.4f COGS at unit cost %.4f (%s).', $result['orders'], $ingredientId, $result['amount'], $unitCost, $source), ['ingredient_id' => $ingredientId, 'orders' => array_keys($perOrder)]);
        } catch (Throwable $e) {
            error_log('rh_stock_backcost_settled_deficit log: ' . $e->getMessage());
        }
    }
    return $result;
}

/**
 * SQL fragment matching stock_adjustments usage rows that were reclassified to wastage by a void/86
 * of a started line (reason tagged 'Voided to wastage ...'). Static text, no user input. Reports
 * exclude these from usage (NOT <fragment>) and count them as wastage. Alias optional ('sa').
 */
function rh_voided_wastage_sql(string $alias = 'sa'): string
{
    $col = $alias !== '' ? preg_replace('/[^A-Za-z0-9_]/', '', $alias) . '.reason' : 'reason';
    return "(COALESCE({$col}, '') LIKE 'Voided to wastage%')";
}

/**
 * Cost for a receipt: a blank/0 cost falls back to the ingredient's current average cost so a
 * zero never dilutes the weighted average. Throws when both are zero.
 */
function rh_stock_receipt_cost(float $enteredCost, float $currentAvg): float
{
    if ($enteredCost > 0.00001) return $enteredCost;
    if ($currentAvg > 0.00001) return $currentAvg;
    throw new RuntimeException('Enter a unit cost - this ingredient has no average cost yet, so a zero-cost receipt cannot be recorded.');
}

/**
 * Recalculate weighted-average cost when receiving new stock.
 * Returns new average. Does NOT persist — caller should UPDATE.
 *
 * Formula: new_avg = (max(0, current_qty) * old_avg + incoming_qty * incoming_cost)
 *                    / (max(0, current_qty) + incoming_qty)
 *
 * Negative current_quantity is clamped to 0 to prevent the average being
 * distorted by past over-consumption.
 */
function calculateWeightedAvgCost(float $currentQty, float $oldAvg, float $incomingQty, float $incomingCost): float
{
    $base = max(0.0, $currentQty);
    $denom = $base + $incomingQty;
    if ($denom <= 0.0001) return $incomingCost;
    return (($base * $oldAvg) + ($incomingQty * $incomingCost)) / $denom;
}

/* ============================================================================
 * Shared stock helpers: ONE definition each of the alert rule, the reorder
 * threshold, the yield divisor, the stock valuation and the dashboard cache key,
 * so the dashboard, stock overview, reports, emails and audit script agree.
 * ========================================================================== */

if (!defined('RH_STOCK_DASH_CACHE_KEY')) {
    define('RH_STOCK_DASH_CACHE_KEY', 'stock_dashboard_metrics_v5');
}

/** Drop the stock overview KPI cache (current key and every retired one). Safe when no cache layer is loaded. */
function rh_clear_stock_dashboard_cache(): void
{
    if (!function_exists('deleteCache')) return;
    foreach ([RH_STOCK_DASH_CACHE_KEY, 'stock_dashboard_metrics_v4', 'stock_dashboard_metrics_v3', 'stock_dashboard_metrics_v2', 'stock_dashboard_metrics_v1'] as $k) {
        try { deleteCache($k); } catch (Throwable $e) { /* cache is best effort */ }
    }
}

/**
 * Fraction of a raw ingredient that is usable (yield_percent / 100). A missing, zero or negative
 * yield means "no loss" (100%). Every deduction, restore, cost and pre-check path uses this, so
 * the same recipe line always needs the same raw quantity.
 */
function rh_stock_yield_factor(float $yieldPercent): float
{
    return $yieldPercent > 0 ? ($yieldPercent / 100.0) : 1.0;
}

/** SQL twin of rh_stock_yield_factor() for a yield_percent column (static text; $column is an identifier, never user input). */
function rh_stock_yield_sql(string $column = 'sri.yield_percent'): string
{
    $col = preg_replace('/[^A-Za-z0-9_.]/', '', $column);
    return "((CASE WHEN {$col} > 0 THEN {$col} ELSE 100 END) / 100)";
}

/**
 * Stock quantities are stored with 6 decimals (a piece out of a packet of 6 is 0.166667). For
 * screens: show up to 6 decimals but drop trailing zeros, keeping at least $minDec (12 -> "12.00",
 * 0.166667 -> "0.166667"). $thousands '' for values that go back into an input.
 */
function rh_stock_qty_fmt(float $n, int $minDec = 2, string $thousands = ','): string
{
    $s = number_format($n, 6, '.', $thousands);
    [$int, $dec] = explode('.', $s) + [1 => ''];
    $dec = rtrim($dec, '0');
    if (strlen($dec) < $minDec) {
        $dec = str_pad($dec, $minDec, '0');
    }
    $out = $dec === '' ? $int : $int . '.' . $dec;
    return $out === '-0.00' ? '0.00' : $out;
}

/* ===== Stock counted in a smaller or bigger measure (Step U1, owner 2026-11-18; migration 088) =====
 * An item may carry two count measures: a BIG one ("bottle") and a SMALL one ("shot"), N small in one big, and which of the
 * two IS the stock unit (measure_stock_side). A count line can then be typed in the stock unit, in the other measure, or in
 * both ("2 bottles + 7 shots"); the saved actual_quantity is always the stock-unit figure at 6 dp. Nothing here touches
 * pieces_per_unit (packets/dozens) - that is a separate feature. */

if (!defined('RH_STOCK_MEASURE_MAX_N')) {
    define('RH_STOCK_MEASURE_MAX_N', 1000);
}

/** True when migration 088 added all eight measure columns. Cached per request. Every reader of the new columns checks this first. */
function rh_stock_measure_ready(?PDO $db = null): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    global $pdo;
    $db = $db ?? $pdo;
    try {
        $st = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND (
              (TABLE_NAME = 'stock_ingredients' AND COLUMN_NAME IN ('measure_big_name','measure_small_name','measure_per_big','measure_stock_side'))
           OR (TABLE_NAME = 'stock_count_lines' AND COLUMN_NAME IN ('entry_mode','entry_big','entry_small','entry_per_big')))");
        $ready = ((int)$st->fetchColumn() === 8);
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/** The item's measure from a stock_ingredients row, or null when it has none (any of the four missing / N out of range). */
function rh_stock_measure_get(array $ing): ?array
{
    $big = trim((string)($ing['measure_big_name'] ?? ''));
    $small = trim((string)($ing['measure_small_name'] ?? ''));
    $n = (float)($ing['measure_per_big'] ?? 0);
    $side = (string)($ing['measure_stock_side'] ?? '');
    if ($big === '' || $small === '' || $n < 1 || $n > RH_STOCK_MEASURE_MAX_N || ($side !== 'big' && $side !== 'small')) {
        return null;
    }
    return ['big' => $big, 'small' => $small, 'n' => round($n, 4), 'side' => $side];
}

/**
 * A typed count reading converted to stock units, 6 dp. $mode: 'big' (only $big used), 'small' (only $small), 'both'.
 * side 'big' (stock unit = the big measure): big x 1 + small / N.  side 'small' (stock unit = the small one): big x N + small.
 * Returns null for a bad mode, a negative or missing value, or N outside 1..RH_STOCK_MEASURE_MAX_N.
 */
function rh_stock_measure_to_stock(string $mode, ?float $big, ?float $small, float $n, string $side): ?float
{
    if ($n < 1 || $n > RH_STOCK_MEASURE_MAX_N || ($side !== 'big' && $side !== 'small')) {
        return null;
    }
    $bigF = $side === 'big' ? 1.0 : $n;
    $smallF = $side === 'big' ? 1.0 / $n : 1.0;
    if ($mode === 'big') {
        $small = 0.0;
    } elseif ($mode === 'small') {
        $big = 0.0;
    } elseif ($mode !== 'both') {
        return null;
    }
    if ($big === null || $small === null || $big < 0 || $small < 0 || !is_finite($big) || !is_finite($small)) {
        return null;
    }
    return round($big * $bigF + $small * $smallF, 6);
}

/** "bottle" -> "bottles", "glass" -> "glasses"; one stays singular. */
function rh_stock_measure_plural(string $name, float $qty): string
{
    if (abs($qty - 1.0) < 0.0000005 || $name === '') {
        return $name;
    }
    if (preg_match('/(s|x|z|ch|sh)$/i', $name)) {
        return $name . 'es';
    }
    return $name . 's';
}

/** What the counter typed, in words: "2 bottles + 7 shots", "7 shots", "2 bottles". '' for a stock-unit reading. */
function rh_stock_measure_label(string $mode, $big, $small, array $m): string
{
    $part = static function ($q, string $name): string {
        $q = (float)$q;
        return rh_stock_qty_fmt($q, 0) . ' ' . rh_stock_measure_plural($name, $q);
    };
    if ($mode === 'big') {
        return $part($big, $m['big']);
    }
    if ($mode === 'small') {
        return $part($small, $m['small']);
    }
    if ($mode === 'both') {
        return $part($big, $m['big']) . ' + ' . $part($small, $m['small']);
    }
    return '';
}

/**
 * A stock quantity in words for screens (owner 2026-11-21: "show bottles + shots"). DISPLAY ONLY: never feed it back
 * into an input, an export or a sum. An item with a count measure ($ing carries the four measure columns; a row read
 * before migration 088 has none, so this falls back by itself) shows whole bigs + the rest in smalls, the small part
 * rounded to 1 dp ("2 bottles + 7 shots", "7 shots", "2 bottles"; 6.9999 -> 7; 29.99 of 30 -> the next bottle).
 * Below zero the whole figure is wrapped: "short by 1 bottle + 3 shots". $signed (count differences): above zero
 * "over by ...", below zero "short by ...". No measure: the number at most 2 dp, trailing zeros dropped, + $unit as
 * stored ("2.23 bottle", "-1.5 kg"; signed: "+1.5 kg").
 * When at least one whole big is shown, the total in smalls follows in brackets (owner 2026-11-22, "the bottle number then
 * what it converts to in the other unit"): "2 bottles + 7 shots (67 shots)", "2 bottles (60 shots)",
 * "short by 1 bottle + 3 shots (33 shots)". Under one big there is nothing to convert ("7 shots").
 */
function rh_stock_qty_words(float $qty, array $ing, string $unit = '', bool $signed = false): string
{
    $m = rh_stock_measure_get($ing);
    if ($m === null) {
        $r = round($qty, 2);
        if (abs($r) < 0.005) {
            $r = 0.0;
        }
        $num = rh_stock_qty_fmt($r, 0);
        if ($signed && $r > 0) {
            $num = '+' . $num;
        }
        return $unit !== '' ? $num . ' ' . $unit : $num;
    }
    $n = (float)$m['n'];
    $smalls = round(abs($m['side'] === 'big' ? $qty * $n : $qty), 1);
    $bigs = (int)floor($smalls / $n + 1e-9);
    $rest = round($smalls - $bigs * $n, 1);
    if ($rest < 0.05) {
        $rest = 0.0;
    } elseif ($rest >= round($n, 1) - 1e-9) { // e.g. 29.99 of 30 shots after rounding
        $bigs++;
        $rest = 0.0;
    }
    $part = static fn(float $q, string $name): string => rh_stock_qty_fmt($q, 0) . ' ' . rh_stock_measure_plural($name, $q);
    if ($bigs === 0 && $rest <= 0.0) {
        return $part(0.0, $m['side'] === 'big' ? $m['big'] : $m['small']);
    }
    $parts = [];
    if ($bigs > 0) {
        $parts[] = $part((float)$bigs, $m['big']);
    }
    if ($rest > 0.0) {
        $parts[] = $part($rest, $m['small']);
    }
    $text = implode(' + ', $parts);
    if ($bigs > 0) {
        $total = round($bigs * $n + $rest, 1);  // the shown parts added up, so the brackets always match the words
        $text .= ' (' . $part($total, $m['small']) . ')';
    }
    if ($qty < 0) {
        return 'short by ' . $text;
    }
    return $signed ? 'over by ' . $text : $text;
}

/**
 * rh_stock_qty_words() as escaped HTML, the exact stored figure (6 dp, trailing zeros dropped) on hover. A narrow column
 * wraps only at the "+" ("2 bottles +" / "7 shots"), never between a number and its name.
 */
function rh_stock_qty_html(float $qty, array $ing, string $unit = '', bool $signed = false): string
{
    $exact = rh_stock_qty_fmt($qty, 0) . ($unit !== '' ? ' ' . $unit : '');
    $words = str_replace(['&nbsp;+&nbsp;', '&nbsp;('], [' + ', ' ('], str_replace(' ', '&nbsp;', htmlspecialchars(rh_stock_qty_words($qty, $ing, $unit, $signed), ENT_QUOTES, 'UTF-8')));
    return '<span class="rh-qty" title="' . htmlspecialchars('Exact: ' . $exact, ENT_QUOTES, 'UTF-8') . '">' . $words . '</span>';
}

/**
 * ' data-sort-value="2.233333"' for the <td> that holds rh_stock_qty_html(): the shared table sorter (admin-main.js) then
 * sorts on the raw stock-unit figure (signed), never on the words ("2 bottles + 7 shots" would read as 27).
 */
function rh_stock_qty_sort_attr(float $qty): string
{
    return ' data-sort-value="' . number_format($qty, 6, '.', '') . '"';
}

/**
 * Adds the four count-measure fields to each row, looked up by the ingredient id in $row[$idKey], so a list can show
 * rh_stock_qty_words(). For screens only: the list queries stay as they are, so CSV exports built from them never
 * gain columns. Rows come back unchanged before migration 088 or when the lookup fails.
 */
function rh_stock_measure_attach(PDO $pdo, array $rows, string $idKey = 'id'): array
{
    if ($rows === [] || !rh_stock_measure_ready($pdo)) {
        return $rows;
    }
    $ids = [];
    foreach ($rows as $r) {
        $id = (int)($r[$idKey] ?? 0);
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if ($ids === []) {
        return $rows;
    }
    $map = [];
    try {
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $st = $pdo->prepare('SELECT id, measure_big_name, measure_small_name, measure_per_big, measure_stock_side FROM stock_ingredients WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $map[(int)$m['id']] = $m;
            }
        }
    } catch (Throwable $e) {
        return $rows;
    }
    foreach ($rows as $k => $r) {
        $m = $map[(int)($r[$idKey] ?? 0)] ?? null;
        if ($m !== null) {
            foreach (['measure_big_name', 'measure_small_name', 'measure_per_big', 'measure_stock_side'] as $f) {
                $rows[$k][$f] = $m[$f];
            }
        }
    }
    return $rows;
}

/**
 * Read and check the four measure fields from a form ($in keys measure_big_name, measure_small_name, measure_per_big,
 * measure_stock_side). All four empty = remove the measure. Returns [?array measure, ?string error].
 */
function rh_stock_measure_from_input(array $in): array
{
    $clean = static fn($v): string => trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v));
    $big = $clean($in['measure_big_name'] ?? '');
    $small = $clean($in['measure_small_name'] ?? '');
    $nRaw = trim((string)($in['measure_per_big'] ?? ''));
    $side = (string)($in['measure_stock_side'] ?? '');
    if ($big === '' && $small === '' && $nRaw === '') {
        return [null, null];
    }
    if ($big === '' || $small === '') {
        return [null, 'Type both measure names (for example bottle and shot), or clear all the measure fields to remove the measure.'];
    }
    if (mb_strlen($big) > 30 || mb_strlen($small) > 30) {
        return [null, 'Measure names can be at most 30 characters.'];
    }
    if (mb_strtolower($big) === mb_strtolower($small)) {
        return [null, 'The bigger and the smaller measure need different names.'];
    }
    if ($nRaw === '' || !is_numeric($nRaw)) {
        return [null, 'Type how many ' . rh_stock_measure_plural($small, 2) . ' make one ' . $big . ' (a number).'];
    }
    $n = round((float)$nRaw, 4);
    if ($n < 1 || $n > RH_STOCK_MEASURE_MAX_N) {
        return [null, 'How many ' . rh_stock_measure_plural($small, 2) . ' make one ' . $big . ' must be between 1 and ' . RH_STOCK_MEASURE_MAX_N . '.'];
    }
    if ($side !== 'big' && $side !== 'small') {
        return [null, 'Choose which measure is the stock unit.'];
    }
    return [['big' => $big, 'small' => $small, 'n' => $n, 'side' => $side], null];
}

/** Shot and glass sizes in ml for suggestions (settings; the Assistant's sizes as a fallback; 0 = not set). */
function rh_stock_measure_sizes(): array
{
    $get = static function (string $key, string $fallback): float {
        $v = function_exists('getSetting') ? (string)getSetting($key, '') : '';
        if (!is_numeric($v) || (float)$v <= 0) {
            $v = function_exists('getSetting') ? (string)getSetting($fallback, '') : '';
        }
        return (is_numeric($v) && (float)$v > 0) ? (float)$v : 0.0;
    };
    $out = ['shot_ml' => $get('stock_measure_shot_ml', 'ai_stock_tot_ml'), 'glass_ml' => $get('stock_measure_glass_ml', 'ai_stock_glass_ml')];
    // Step U2: the hotel's Drink measures list is the one place sizes are kept; its "shot" and "glass" win when listed.
    if (function_exists('rh_drink_measures_list')) {
        $byName = [];
        foreach (rh_drink_measures_list() as $dm) {
            $byName[mb_strtolower($dm['name'])] = (float)$dm['ml'];
        }
        if (isset($byName['shot'])) {
            $out['shot_ml'] = $byName['shot'];
        }
        if (isset($byName['glass']) || isset($byName['glass of wine'])) {
            $out['glass_ml'] = $byName['glass'] ?? $byName['glass of wine'];
        }
    }
    return $out;
}

/** Size in ml read from an item name ("Gin 750ml", "75cl", "1L", "1.5 L"), or null. */
function rh_stock_measure_name_ml(string $name): ?float
{
    if (!preg_match('/(\d+(?:[.,]\d+)?)\s*(ml|cl|l|ltr|litres?|liters?)(?![a-z])/i', $name, $m)) {
        return null;
    }
    $v = (float)str_replace(',', '.', $m[1]);
    $u = strtolower($m[2]);
    $ml = $u === 'ml' ? $v : ($u === 'cl' ? $v * 10 : $v * 1000);
    return ($ml > 0 && $ml <= 100000) ? $ml : null;
}

/** Suggested N from the size in the name: ['ml'=>750, 'shot'=>30.0, 'glass'=>4.2857] (a size is null when its setting is not set). Never saved by itself. */
function rh_stock_measure_suggest(string $name): ?array
{
    $ml = rh_stock_measure_name_ml($name);
    if ($ml === null) {
        return null;
    }
    $s = rh_stock_measure_sizes();
    return [
        'ml' => $ml,
        'shot' => $s['shot_ml'] > 0 ? round($ml / $s['shot_ml'], 4) : null,
        'glass' => $s['glass_ml'] > 0 ? round($ml / $s['glass_ml'], 4) : null,
    ];
}

/** "bottle / shot x 30 (stock unit: bottle)" or "none". */
function rh_stock_measure_describe(?array $m): string
{
    if (!$m) {
        return 'none';
    }
    return $m['big'] . ' / ' . $m['small'] . ' x ' . rh_stock_qty_fmt((float)$m['n'], 0, '') . ' (stock unit: ' . ($m['side'] === 'big' ? $m['big'] : $m['small']) . ')';
}

/**
 * SQL true for a stock adjustment that is a "counted in shots" correction of an approved count (Step U1): source_type
 * 'manual' (so shrinkage reports never count it), source_id = the count, reason "Stock count REF correction: ...".
 * Loss lists ("taken off by hand", Needs review) leave these out: they undo part of a count surplus, not a loss.
 * A stock take-off by hand always has source_id NULL (a hand ADD carries its batch id, hence quantity_change < 0), so
 * typing the same reason by hand does not hide a loss.
 */
function rh_stock_measure_fix_sql(string $alias = 'sa'): string
{
    $a = preg_replace('/[^A-Za-z0-9_]/', '', $alias);
    return "({$a}.source_type = 'manual' AND {$a}.quantity_change < 0 AND {$a}.source_id IS NOT NULL AND COALESCE({$a}.reason, '') LIKE 'Stock count % correction:%')";
}

/**
 * Save an item's measure ($new null = remove it) and re-convert, from their stored typed figures, that item's lines on
 * DRAFT and SUBMITTED (not yet decided) counts, all in one transaction. Approved and rejected counts are never rewritten.
 * A re-converted line keeps its expected figure: variance moves by exactly the change in the counted quantity.
 * Removing the measure is refused while an open count line was typed in it. Logs who, old -> new ('stock_measure_changed').
 * @return array{changed:bool, old:?array, new:?array, lines:int, counts:int}
 * @throws RuntimeException with a plain message when refused.
 */
function rh_stock_measure_save(PDO $pdo, int $ingId, ?array $new, int $userId, string $where = 'Stock Items'): array
{
    if (!rh_stock_measure_ready($pdo)) {
        throw new RuntimeException('Count measures are not set up yet (database update 088 has not run).');
    }
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $q = $pdo->prepare("SELECT id, name, unit, measure_big_name, measure_small_name, measure_per_big, measure_stock_side FROM stock_ingredients WHERE id = ? FOR UPDATE");
        $q->execute([$ingId]);
        $ing = $q->fetch(PDO::FETCH_ASSOC);
        if (!$ing) {
            throw new RuntimeException('That stock item no longer exists.');
        }
        $old = rh_stock_measure_get($ing);
        $same = ($old === null && $new === null)
            || ($old !== null && $new !== null && $old['big'] === $new['big'] && $old['small'] === $new['small']
                && abs((float)$old['n'] - (float)$new['n']) < 0.00005 && $old['side'] === $new['side']);
        $res = ['changed' => !$same, 'old' => $old, 'new' => $new, 'lines' => 0, 'counts' => 0];
        if ($same) {
            if ($ownTx) {
                $pdo->commit();
            }
            return $res;
        }

        $lq = $pdo->prepare("SELECT scl.id, scl.count_id, scl.actual_quantity, scl.variance, scl.cost_per_unit, scl.entry_mode, scl.entry_big, scl.entry_small, sc.status
            FROM stock_count_lines scl INNER JOIN stock_counts sc ON sc.id = scl.count_id
            WHERE scl.ingredient_id = ? AND sc.status IN ('draft','submitted') AND scl.entry_mode IN ('big','small','both')
            ORDER BY scl.id FOR UPDATE");
        $lq->execute([$ingId]);
        $lines = $lq->fetchAll(PDO::FETCH_ASSOC);
        if ($new === null && $lines) {
            throw new RuntimeException('The measure of ' . $ing['name'] . ' can’t be removed: ' . count($lines) . ' line' . (count($lines) === 1 ? ' on an open count was' : 's on open counts were')
                . ' counted in it. Change those lines to the stock unit first, or finish those counts.');
        }

        $pdo->prepare("UPDATE stock_ingredients SET measure_big_name = ?, measure_small_name = ?, measure_per_big = ?, measure_stock_side = ?, updated_at = NOW() WHERE id = ?")
            ->execute($new === null ? [null, null, null, null, $ingId] : [$new['big'], $new['small'], $new['n'], $new['side'], $ingId]);

        $upd = $pdo->prepare("UPDATE stock_count_lines SET actual_quantity = ?, variance = ?, variance_cost = ?, entry_per_big = ? WHERE id = ?");
        $submitted = [];
        $counts = [];
        foreach ($lines as $l) {
            $act = rh_stock_measure_to_stock((string)$l['entry_mode'], $l['entry_big'] !== null ? (float)$l['entry_big'] : null,
                $l['entry_small'] !== null ? (float)$l['entry_small'] : null, (float)$new['n'], $new['side']);
            if ($act === null) {
                throw new RuntimeException('A counted line of ' . $ing['name'] . ' could not be re-worked with the new measure. Nothing was changed.');
            }
            $var = round((float)$l['variance'] + ($act - (float)$l['actual_quantity']), 6);
            $upd->execute([$act, $var, round($var * (float)$l['cost_per_unit'], 4), $new['n'], (int)$l['id']]);
            $counts[(int)$l['count_id']] = true;
            if ($l['status'] === 'submitted') {
                $submitted[(int)$l['count_id']] = true;
            }
        }
        if ($submitted) {
            $tots = $pdo->prepare("UPDATE stock_counts sc
                INNER JOIN (SELECT count_id, COALESCE(SUM(variance_cost),0) AS t, COALESCE(SUM(CASE WHEN variance_cost<0 THEN variance_cost ELSE 0 END),0) AS s,
                                   COALESCE(SUM(CASE WHEN variance_cost>0 THEN variance_cost ELSE 0 END),0) AS p
                            FROM stock_count_lines WHERE count_id = ? GROUP BY count_id) x ON x.count_id = sc.id
                SET sc.total_variance_cost = x.t, sc.shortage_cost = x.s, sc.surplus_cost = x.p, sc.updated_at = NOW()
                WHERE sc.id = ? AND sc.status = 'submitted'");
            foreach (array_keys($submitted) as $cid) {
                $tots->execute([$cid, $cid]);
            }
        }
        $res['lines'] = count($lines);
        $res['counts'] = count($counts);
        if (function_exists('logActivity')) {
            logActivity($userId, 'stock_measure_changed', 'Count measure of stock item ' . $ing['name'] . ' (#' . $ingId . ') changed in ' . $where . ': '
                . rh_stock_measure_describe($old) . ' -> ' . rh_stock_measure_describe($new)
                . ($lines ? '; re-worked ' . count($lines) . ' counted line' . (count($lines) === 1 ? '' : 's') . ' on ' . count($counts) . ' open count' . (count($counts) === 1 ? '' : 's') : ''));
        }
        if ($ownTx) {
            $pdo->commit();
        }
        return $res;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* ===== Change main unit (Step U3, owner 2026-11-19; migration 090) =====
 * An item with a count measure (bottle of 30 shots) can switch its stock unit between the two measures. The switch
 * (admin/includes/stock-unit-change-lib.php) rescales the live numbers at once and writes one stock_unit_changes row.
 * The movement trail (stock_adjustments, stock_batch_deductions) is never rewritten: a row recorded up to that change's
 * last_adjustment_id is in the OLD unit, so anything that puts such a row back (restoreStockForMenuItem) scales it with
 * rh_stock_unit_change_scale(). Without the table everything here is a no-op (factor 1). */
function rh_stock_unit_changes_ready(?PDO $db = null): bool
{
    global $pdo;
    $db = $db ?? $pdo;
    return rh_stock_measure_ready($db) && rh_stock_table_present($db, 'stock_unit_changes');
}

/** Factor of one change: new side small = quantities x N, new side big = quantities / N. */
function rh_stock_unit_change_factor(float $n, string $newSide): float
{
    if ($n <= 0) {
        return 1.0;
    }
    return $newSide === 'small' ? $n : 1.0 / $n;
}

/** Changes of these items, oldest first: [ingredient_id => [[last_adjustment_id, factor], ...]]. A plain read: call it in the
 *  same transaction snapshot as the trail rows it scales. $lock = a locking read (latest commit; waits for a change being
 *  saved and holds off a new one until this transaction ends), for callers that write in today's unit. */
function rh_stock_unit_change_factors(PDO $db, array $ingIds, bool $lock = false): array
{
    $ingIds = array_values(array_unique(array_filter(array_map('intval', $ingIds), static fn(int $i): bool => $i > 0)));
    if (!$ingIds || !rh_stock_unit_changes_ready($db)) {
        return [];
    }
    $st = $db->prepare('SELECT ingredient_id, last_adjustment_id, measure_n, new_side FROM stock_unit_changes WHERE ingredient_id IN ('
        . implode(',', array_fill(0, count($ingIds), '?')) . ') ORDER BY id ASC' . ($lock ? ' LOCK IN SHARE MODE' : ''));
    $st->execute($ingIds);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['ingredient_id']][] = [(int)$r['last_adjustment_id'], rh_stock_unit_change_factor((float)$r['measure_n'], (string)$r['new_side'])];
    }
    return $out;
}

/** Multiplier that turns a trail row (stock_adjustments id $adjId) of the item into today's unit: the product of every later
 *  change's factor (a row recorded before two changes passes through both). */
function rh_stock_unit_change_scale(array $factors, int $ingId, int $adjId): float
{
    $f = 1.0;
    foreach ($factors[$ingId] ?? [] as $chg) {
        if ($adjId <= $chg[0]) {
            $f *= $chg[1];
        }
    }
    return $f;
}

/** Newest change id of ALL items (0 = none), a plain read. Read it FIRST, before the recipe / trail rows a deduction or restore
 *  uses, so it belongs to the same snapshot; then, holding the ingredient row locks, pass it to rh_stock_unit_change_guard(). */
function rh_stock_unit_change_mark(PDO $db): int
{
    if (!rh_stock_unit_changes_ready($db)) {
        return 0;
    }
    return (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM stock_unit_changes')->fetchColumn();
}

/** Throws when one of these items changed its main unit after $mark was read (the numbers read with it would be in the old
 *  unit). A locking read, so it sees the latest commit: call it while holding the ingredient row locks (a change holds them
 *  until it commits). */
function rh_stock_unit_change_guard(PDO $db, array $ingIds, int $mark): void
{
    $ingIds = array_values(array_unique(array_filter(array_map('intval', $ingIds), static fn(int $i): bool => $i > 0)));
    if (!$ingIds || !rh_stock_unit_changes_ready($db)) {
        return;
    }
    $st = $db->prepare('SELECT COUNT(*) FROM stock_unit_changes WHERE ingredient_id IN ('
        . implode(',', array_fill(0, count($ingIds), '?')) . ') AND id > ? LOCK IN SHARE MODE');
    $st->execute(array_merge($ingIds, [$mark]));
    if ((int)$st->fetchColumn() > 0) {
        throw new RuntimeException('stock item changed its main unit while this was being worked out; please try again');
    }
}

/* ===== Drink measures (Step U2, owner 2026-11-19; migration 089) =====
 * The hotel keeps ONE list of measures with their size in ml (shot 30 ml, glass of wine 175 ml...), site setting
 * stock_measures_list (JSON). With an item's size per stock unit (a volume unit itself, else stock_ingredients.volume_ml,
 * else a size in the name) a recipe line can be typed as "2 shots" or "50 ml": it is worked out here, ONCE, into the
 * stock unit at 6 dp and saved in quantity_per_portion, so the till, room service, the kitchen screens and cost of sale
 * read the same figure as before. Measures and sizes never change a stored stock quantity or cost.
 * Same maths as admin/js/stock-drink-measures.js (keep the two in step). */

if (!defined('RH_DRINK_MEASURES_MAX')) {
    define('RH_DRINK_MEASURES_MAX', 20);
}
if (!defined('RH_DRINK_MEASURE_MAX_ML')) {
    define('RH_DRINK_MEASURE_MAX_ML', 5000);
}

/** True when migration 089 added volume_ml and the three recipe-line entry columns. Cached per request. */
function rh_stock_drink_ready(?PDO $db = null): bool
{
    // Tests only: $GLOBALS['rh_drink_ready_force'] = false acts as a hotel that has not run 089 yet.
    if (isset($GLOBALS['rh_drink_ready_force']) && is_bool($GLOBALS['rh_drink_ready_force'])) {
        return $GLOBALS['rh_drink_ready_force'];
    }
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    global $pdo;
    $db = $db ?? $pdo;
    try {
        $st = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND (
              (TABLE_NAME = 'stock_ingredients' AND COLUMN_NAME = 'volume_ml')
           OR (TABLE_NAME = 'stock_recipe_ingredients' AND COLUMN_NAME IN ('entry_measure','entry_qty','entry_ml')))");
        $ready = ((int)$st->fetchColumn() === 4);
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/**
 * Check a typed list of measures (rows with name + ml). Blank rows are skipped. Returns [list, ?error]; list rows are
 * ['name' => string, 'ml' => float]. Names 1-30 characters, unique (any case), not "ml" (always offered on its own);
 * ml above 0 and at most RH_DRINK_MEASURE_MAX_ML; at most RH_DRINK_MEASURES_MAX rows.
 */
function rh_drink_measures_clean(array $rows): array
{
    $out = [];
    $seen = [];     // lower-case name AND its plural => the lower-case name it belongs to
    $names = [];    // lower-case name => the name as typed
    foreach ($rows as $r) {
        if (!is_array($r)) {
            continue;
        }
        $name = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($r['name'] ?? ''))));
        $mlRaw = trim(str_replace(',', '', (string)($r['ml'] ?? '')));
        if ($name === '' && $mlRaw === '') {
            continue;
        }
        if ($name === '') {
            return [[], 'Type a name for every measure that has a size (for example shot).'];
        }
        if (mb_strlen($name) > 30) {
            return [[], 'Measure names can be at most 30 characters.'];
        }
        if (preg_match('/[<>&"]/u', $name)) {
            return [[], 'Measure names cannot use the signs < > & or ". Use letters, numbers and spaces.'];
        }
        $key = mb_strtolower($name);
        if (preg_match('/^(ml|mls|millilit(re|er)s?)$/u', $key)) {
            return [[], 'ml is always offered on its own. Give this measure another name.'];
        }
        if (isset($seen[$key]) && $seen[$key] === $key) {
            return [[], '"' . $name . '" is in the list twice. Keep one.'];
        }
        // "shot" and "shots" (or "glass" and "glasses") are one measure: "2 shots" must find exactly one of them.
        $plKey = mb_strtolower(rh_drink_plural($name, 2));
        foreach ([$key, $plKey] as $k) {
            if (isset($seen[$k])) {
                return [[], '"' . $name . '" is the same measure as "' . $names[$seen[$k]] . '" (one is the plural of the other). Keep one.'];
            }
        }
        if ($mlRaw === '' || !is_numeric($mlRaw)) {
            return [[], 'Type the size of one ' . $name . ' in ml (a number).'];
        }
        $ml = round((float)$mlRaw, 2);
        if ($ml <= 0 || $ml > RH_DRINK_MEASURE_MAX_ML) {
            return [[], 'The size of one ' . $name . ' must be above 0 and at most ' . number_format(RH_DRINK_MEASURE_MAX_ML) . ' ml.'];
        }
        $seen[$key] = $key;
        $seen[$plKey] = $seen[$plKey] ?? $key;
        $names[$key] = $name;
        $out[] = ['name' => $name, 'ml' => $ml];
    }
    if (count($out) > RH_DRINK_MEASURES_MAX) {
        return [[], 'Keep the list to ' . RH_DRINK_MEASURES_MAX . ' measures or fewer.'];
    }
    return [$out, null];
}

/** The hotel's measures list from settings, each entry checked on its own (a bad entry is left out). [] when not set. */
function rh_drink_measures_list(): array
{
    if (!function_exists('getSetting')) {
        return [];
    }
    $rows = json_decode((string)getSetting('stock_measures_list', ''), true);
    if (!is_array($rows)) {
        return [];
    }
    $out = [];
    $seen = [];
    foreach ($rows as $r) {
        [$one, $err] = rh_drink_measures_clean([$r]);
        if ($err !== null || !$one) {
            continue;
        }
        $k = mb_strtolower($one[0]['name']);
        if (!isset($seen[$k])) {
            $seen[$k] = true;
            $out[] = $one[0];
        }
    }
    return array_slice($out, 0, RH_DRINK_MEASURES_MAX);
}

/** "shot 30 ml, glass of wine 175 ml" or "none" (History wording). */
function rh_drink_measures_describe(array $list): string
{
    if (!$list) {
        return 'none';
    }
    return implode(', ', array_map(static fn(array $m): string => $m['name'] . ' ' . rh_stock_qty_fmt((float)$m['ml'], 0, '') . ' ml', $list));
}

/**
 * Save the hotel's measures list (already checked by rh_drink_measures_clean). Returns true when it changed.
 * Logs who, old -> new ('stock_measures_list_changed'). Recipes keep their saved stock figures.
 * @throws RuntimeException when the setting could not be written.
 */
function rh_drink_measures_save(PDO $pdo, array $list, int $userId): bool
{
    $old = rh_drink_measures_list();
    if (rh_drink_measures_describe($old) === rh_drink_measures_describe($list)) {
        return false;
    }
    $st = $pdo->prepare("INSERT INTO site_settings (setting_key, setting_value, setting_group) VALUES ('stock_measures_list', ?, 'stock')
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP");
    $st->execute([json_encode(array_values($list))]);
    global $_SITE_SETTINGS;
    unset($_SITE_SETTINGS['stock_measures_list']);
    if (function_exists('deleteCache')) {
        deleteCache('setting_stock_measures_list');
    }
    if (function_exists('logActivity')) {
        logActivity($userId, 'stock_measures_list_changed', 'Drink measures list changed on Stock Items: ' . rh_drink_measures_describe($old) . ' -> ' . rh_drink_measures_describe($list));
    }
    return true;
}

/** ml in ONE of a stock unit that is itself a volume (ml 1, cl 10, litre 1000), else null. */
function rh_drink_unit_ml(string $unit): ?float
{
    $u = mb_strtolower(trim($unit));
    if (preg_match('/^(ml|mls|millilit(re|er)s?)$/u', $u)) {
        return 1.0;
    }
    if (preg_match('/^(cl|centilit(re|er)s?)$/u', $u)) {
        return 10.0;
    }
    if (preg_match('/^(l|ltrs?|litres?|liters?)$/u', $u)) {
        return 1000.0;
    }
    return null;
}

/** A weight unit (g, kg, lb, oz...): drink measures never apply. */
function rh_drink_unit_is_weight(string $unit): bool
{
    return (bool)preg_match('/^(mg|g|gm|grams?|kgs?|kilograms?|kilos?|lbs?|pounds?|oz|ounces?)$/iu', trim($unit));
}

/**
 * How many ml one stock unit holds, from (1) a stock unit that is a volume (always wins: 1 L is 1,000 ml whatever the
 * name says), else (2) the item's volume_ml, else (3) a size in its name. When the stock unit is the SMALL side of a count
 * measure (stock kept in shots), one stock unit is the bottle size / N.
 * @return ?array{per_unit:float, container:?float, source:string} source 'unit' | 'item' | 'name'; null when not known.
 */
function rh_drink_item_ml(array $ing): ?array
{
    $unit = (string)($ing['unit'] ?? '');
    $u = rh_drink_unit_ml($unit);
    if ($u !== null) {
        return ['per_unit' => $u, 'container' => null, 'source' => 'unit'];
    }
    if (rh_drink_unit_is_weight($unit) || rh_stock_unit_is_container($unit)) {
        // Weights have no ml. A crate / case / pack holds many bottles, so a size (typed or in the name, "Beer 330ml")
        // is one bottle, never the whole stock unit: no ml measures (the item's own count measure still works).
        return null;
    }
    $vol = (isset($ing['volume_ml']) && is_numeric($ing['volume_ml']) && (float)$ing['volume_ml'] > 0) ? (float)$ing['volume_ml'] : null;
    $src = 'item';
    if ($vol === null) {
        $vol = rh_stock_measure_name_ml((string)($ing['name'] ?? ''));
        $src = 'name';
    }
    if ($vol === null) {
        return null;
    }
    $m = rh_stock_measure_get($ing);
    $per = ($m !== null && $m['side'] === 'small') ? $vol / (float)$m['n'] : $vol;
    return ['per_unit' => $per, 'container' => $vol, 'source' => $src];
}

/**
 * The measures a recipe line of this item can be typed in, keyed by lower-case name:
 *  - the item's own count measure (Step U1, stock kept in the bigger one): "shot", N in one bottle - works with no size;
 *  - when the item's size is known: every measure on the hotel's list (same name as the item's own = the item's own wins)
 *    and "ml" (not for stock already kept in ml).
 * Each: name, kind 'item' | 'list' | 'ml', ml (size of one, null when unknown), n (item kind only).
 */
function rh_drink_measure_options(array $ing, ?array $list = null): array
{
    if (rh_drink_unit_is_weight((string)($ing['unit'] ?? ''))) {
        return [];
    }
    $list = $list ?? rh_drink_measures_list();
    $opts = [];
    $m = rh_stock_measure_get($ing);
    $size = rh_drink_item_ml($ing);
    if ($m !== null && $m['side'] === 'big') {
        $opts[mb_strtolower($m['small'])] = [
            'name' => $m['small'], 'kind' => 'item', 'n' => (float)$m['n'],
            'ml' => ($size !== null && $size['container'] !== null) ? round($size['container'] / (float)$m['n'], 4) : null,
        ];
    }
    if ($size !== null) {
        foreach ($list as $dm) {
            $k = mb_strtolower($dm['name']);
            if (!isset($opts[$k])) {
                $opts[$k] = ['name' => $dm['name'], 'kind' => 'list', 'ml' => (float)$dm['ml'], 'n' => null];
            }
        }
        if (!($size['source'] === 'unit' && abs($size['per_unit'] - 1.0) < 1e-9)) {
            $opts['ml'] = ['name' => 'ml', 'kind' => 'ml', 'ml' => 1.0, 'n' => null];
        }
    }
    return $opts;
}

/**
 * "2 shots" of an item -> stock units, 6 dp. Item kind: qty / N. List / ml: qty x ml of one / ml in one stock unit.
 * @return array{qty:float, name:string, ml:?float} qty = stock units; name = the measure's own spelling; ml = size of one
 * @throws RuntimeException with a plain message (bad amount, a measure this item cannot use, too small to record).
 */
function rh_drink_measure_to_stock(float $qty, string $measure, array $ing, ?array $list = null): array
{
    if (!is_finite($qty) || $qty <= 0 || $qty > 100000) {
        throw new RuntimeException('Type an amount greater than 0 (at most 100,000).');
    }
    $opts = rh_drink_measure_options($ing, $list);
    $key = rh_drink_option_key($opts, $measure);
    if ($key === null) {
        throw new RuntimeException('"' . trim($measure) . '" can’t be used for this item. Set its bottle size in Stock, or type the amount in ' . (string)($ing['unit'] ?? 'its stock unit') . '.');
    }
    $o = $opts[$key];
    if ($o['kind'] === 'item') {
        $stock = $qty / (float)$o['n'];
    } else {
        $size = rh_drink_item_ml($ing);
        $stock = $qty * (float)$o['ml'] / (float)$size['per_unit'];
    }
    $stock = round($stock, 6);
    if ($stock <= 0) {
        throw new RuntimeException('That amount is too small to record (smallest is 0.000001 of the stock unit).');
    }
    if ($stock > 99999999) {
        throw new RuntimeException('That amount is too large.');
    }
    return ['qty' => $stock, 'name' => $o['name'], 'ml' => $o['ml']];
}

/**
 * Cost of ONE serving of a stock item, from the item's CURRENT main unit and cost (one shared helper: the import's "Drinks for the
 * menu" list and the drinks profit view use it). $measure '' or the main unit itself (any capitals, plural) = one main unit; the big
 * side of the item's own count measure when stock is kept in the small one (a bottle of 25 shots) = N; anything else = a drink
 * measure this item can use (rh_drink_measure_options). The money is never rounded here beyond 4 dp.
 * @return ?array{qty:float, cost:?float, name:string, kind:string} qty = stock units in one serving (6 dp); cost = qty x cost_per_unit,
 *         null when the item has no cost yet; kind 'unit' | 'measure'. null when that measure cannot be worked out for this item.
 */
function rh_drink_measure_cost(array $ing, string $measure = '', ?array $list = null): ?array
{
    $unit = trim((string)($ing['unit'] ?? ''));
    $m = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $measure)));
    $costPer = (isset($ing['cost_per_unit']) && is_numeric($ing['cost_per_unit']) && (float)$ing['cost_per_unit'] > 0) ? (float)$ing['cost_per_unit'] : null;
    $same = function (string $name) use ($m): bool {
        $n = mb_strtolower(trim($name));
        return $n !== '' && ($m === $n || $m === mb_strtolower(rh_drink_plural($name, 2)));
    };
    $own = rh_stock_measure_get($ing);
    if ($m === '' || $same($unit)) {
        $qty = 1.0;
        $name = $unit;
        $kind = 'unit';
    } elseif ($own !== null && $own['side'] === 'small' && $same($own['big'])) {
        $qty = round((float)$own['n'], 6);
        $name = $own['big'];
        $kind = 'unit';
    } else {
        if (rh_drink_unit_is_weight($unit)) {
            return null;
        }
        try {
            $c = rh_drink_measure_to_stock(1.0, $measure, $ing, $list);
        } catch (RuntimeException $e) {
            return null;
        }
        $qty = (float)$c['qty'];
        $name = (string)$c['name'];
        $kind = 'measure';
    }
    return ['qty' => $qty, 'cost' => $costPer !== null ? round($qty * $costPer, 4) : null, 'name' => $name, 'kind' => $kind];
}

/** Extra stock_ingredients columns the measure maths reads, for a SELECT list (", i.volume_ml, i.measure_..."); '' before 088/089. */
function rh_drink_ing_cols(string $alias = 'i'): string
{
    $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
    $p = $a === '' ? '' : $a . '.';
    $cols = '';
    if (rh_stock_drink_ready()) {
        $cols .= ", {$p}volume_ml";
    }
    if (function_exists('rh_stock_measure_ready') && rh_stock_measure_ready()) {
        $cols .= ", {$p}measure_big_name, {$p}measure_small_name, {$p}measure_per_big, {$p}measure_stock_side";
    }
    return $cols;
}

/** "shot" -> "shots", "glass of wine" -> "glasses of wine", "ml" stays "ml". */
function rh_drink_plural(string $name, float $qty): string
{
    if (preg_match('/^(ml|mls)$/i', $name)) {
        return 'ml';
    }
    if (preg_match('/^(.+?)(\s+of\s+.+)$/iu', $name, $mm)) {
        return rh_stock_measure_plural($mm[1], $qty) . $mm[2];
    }
    return rh_stock_measure_plural($name, $qty);
}

/**
 * The key in rh_drink_measure_options() that a typed measure means, or null: the name itself (any case, spaces tidied), else
 * the measure whose plural it is ("2 jiggers" -> jigger, "glasses of wine" -> glass of wine). The list never holds a name
 * and its plural together (rh_drink_measures_clean), so there is at most one match.
 */
function rh_drink_option_key(array $opts, string $typed): ?string
{
    $key = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $typed)));
    if ($key === '') {
        return null;
    }
    if (isset($opts[$key])) {
        return $key;
    }
    foreach ($opts as $k => $o) {
        if (mb_strtolower(rh_drink_plural((string)$o['name'], 2)) === $key) {
            return (string)$k;
        }
    }
    return null;
}

/**
 * A saved recipe line's typed measure to show again: ['measure' => 'shot', 'qty' => 2.0], or null when there is none or
 * it no longer gives the saved figure (a size changed since): the line is then shown in the stock unit, unchanged.
 */
function rh_drink_line_entry(array $line, array $ing, ?array $list = null): ?array
{
    $name = trim((string)($line['entry_measure'] ?? ''));
    $q = $line['entry_qty'] ?? null;
    if ($name === '' || $q === null || !is_numeric($q) || (float)$q <= 0) {
        return null;
    }
    try {
        $r = rh_drink_measure_to_stock((float)$q, $name, $ing, $list);
    } catch (Throwable $e) {
        return null;
    }
    return abs($r['qty'] - (float)($line['quantity_per_portion'] ?? 0)) <= 0.0000015 ? ['measure' => $r['name'], 'qty' => (float)$q] : null;
}

/** Bottle size typed on the item form: [?float ml, ?string error]. Blank or 0 = not set. */
function rh_drink_volume_from_input($raw): array
{
    $s = trim(str_replace(',', '', (string)$raw));
    if ($s === '' || (is_numeric($s) && (float)$s == 0.0)) {
        return [null, null];
    }
    if (!is_numeric($s) || (float)$s < 0 || (float)$s > 100000) {
        return [null, 'Bottle size must be a number of ml above 0 (at most 100,000).'];
    }
    return [round((float)$s, 2), null];
}

/**
 * Save an item's bottle size (ml, null = not set). Logs who, old -> new ('stock_volume_changed') when it changed.
 * Stock quantities, cost and saved recipe figures are not touched. Returns true when it changed.
 */
function rh_drink_volume_save(PDO $pdo, int $ingId, ?float $new, int $userId, string $where = 'Stock Items'): bool
{
    $q = $pdo->prepare("SELECT name, volume_ml FROM stock_ingredients WHERE id = ?");
    $q->execute([$ingId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('That stock item no longer exists.');
    }
    $old = ($row['volume_ml'] !== null && (float)$row['volume_ml'] > 0) ? (float)$row['volume_ml'] : null;
    if (($old === null && $new === null) || ($old !== null && $new !== null && abs($old - $new) < 0.005)) {
        return false;
    }
    $pdo->prepare("UPDATE stock_ingredients SET volume_ml = ?, updated_at = NOW() WHERE id = ?")->execute([$new, $ingId]);
    if (function_exists('logActivity')) {
        $fmt = static fn(?float $v): string => $v === null ? 'not set' : rh_stock_qty_fmt($v, 0, '') . ' ml';
        logActivity($userId, 'stock_volume_changed', 'Bottle size of stock item ' . $row['name'] . ' (#' . $ingId . ') changed in ' . $where . ': ' . $fmt($old) . ' -> ' . $fmt($new));
    }
    return true;
}

/** Units that are a container of smaller pieces (a packet of 6, a box, a dozen...). Same list as Menu Management's pieces entry. */
function rh_stock_unit_is_container(string $unit): bool
{
    return (bool)preg_match('/^(packets?|packs?|packages?|boxe?s?|tins?|trays?|crates?|cartons?|bags?|sachets?|buckets?|containers?|bunch(es)?|bundles?|cases?|punnets?|dozens?|dz|doz)$/i', trim($unit));
}

function rh_stock_unit_is_dozen(string $unit): bool
{
    return (bool)preg_match('/^(dozens?|dz|doz)$/i', trim($unit));
}

/** Pieces in one stock unit: 12 for a dozen, the stored pieces_per_unit for other containers, else null (not known / not a container). */
function rh_stock_pieces_per_unit(string $unit, $stored): ?float
{
    if (rh_stock_unit_is_dozen($unit)) {
        return 12.0;
    }
    if (!rh_stock_unit_is_container($unit)) {
        return null;
    }
    return ($stored !== null && (float)$stored > 0) ? (float)$stored : null;
}

/** Reorder threshold: reorder_point when set, otherwise min_quantity. */
function rh_stock_threshold_sql(string $alias = ''): string
{
    $p = $alias !== '' ? preg_replace('/[^A-Za-z0-9_]/', '', $alias) . '.' : '';
    return "(CASE WHEN {$p}reorder_point > 0 THEN {$p}reorder_point ELSE {$p}min_quantity END)";
}

function rh_stock_table_present(PDO $pdo, string $table): bool
{
    static $cache = [];
    if (!array_key_exists($table, $cache)) {
        try {
            $st = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
            $st->execute([$table]);
            $cache[$table] = (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            $cache[$table] = false;
        }
    }
    return $cache[$table];
}

/**
 * SQL condition: this ingredient has a stock history, meaning any stock_in_log row, any batch, or
 * a line on an APPROVED stock count. An ingredient with none of these has never had its opening
 * stock recorded. $alias is the stock_ingredients alias in the caller's query.
 */
function rh_stock_history_sql(PDO $pdo, string $alias = 'i'): string
{
    $a = preg_replace('/[^A-Za-z0-9_]/', '', $alias);
    $parts = [];
    if (rh_stock_table_present($pdo, 'stock_in_log')) {
        $parts[] = "EXISTS (SELECT 1 FROM stock_in_log hx1 WHERE hx1.ingredient_id = {$a}.id)";
    }
    if (rh_stock_table_present($pdo, 'stock_batches')) {
        $parts[] = "EXISTS (SELECT 1 FROM stock_batches hx2 WHERE hx2.ingredient_id = {$a}.id)";
    }
    if (rh_stock_table_present($pdo, 'stock_count_lines') && rh_stock_table_present($pdo, 'stock_counts')) {
        $parts[] = "EXISTS (SELECT 1 FROM stock_count_lines hx3 INNER JOIN stock_counts hx4 ON hx4.id = hx3.count_id WHERE hx3.ingredient_id = {$a}.id AND hx4.status = 'approved')";
    }
    return $parts ? '(' . implode(' OR ', $parts) . ')' : '(0 = 1)';
}

/**
 * The ONE stock alert rule (dashboard, stock overview, reorder page, reports, emails, audit script).
 *   never_stocked : qty <= 0 and no stock history        -> one "opening stock not recorded" line, adds 0 to badges
 *   out           : has history and qty <= 0             -> alert (negative stock is a subset, "needs reconciliation")
 *   low           : qty > 0 and qty <= threshold (> 0)   -> alert; threshold = reorder_point if > 0 else min_quantity
 *   attention     : out + low (the number alert badges use)
 * Counts are real totals; only the returned lists are capped at $listLimit.
 *
 * @return array{never_stocked:int,out:int,low:int,negative:int,attention:int,out_items:array,low_items:array,negative_items:array,never_items:array}
 */
function rh_stock_alert_summary(PDO $pdo, int $listLimit = 10): array
{
    $res = ['never_stocked' => 0, 'out' => 0, 'low' => 0, 'negative' => 0, 'attention' => 0,
            'out_items' => [], 'low_items' => [], 'negative_items' => [], 'never_items' => []];
    $listLimit = max(1, min(500, $listLimit));
    try {
        $thr  = rh_stock_threshold_sql('i');
        $hist = rh_stock_history_sql($pdo, 'i');
        $row = $pdo->query("
            SELECT
              SUM(CASE WHEN i.current_quantity <= 0.0001 AND NOT {$hist} THEN 1 ELSE 0 END) AS never_n,
              SUM(CASE WHEN i.current_quantity <= 0.0001 AND {$hist} THEN 1 ELSE 0 END) AS out_n,
              SUM(CASE WHEN i.current_quantity < -0.0001 AND {$hist} THEN 1 ELSE 0 END) AS neg_n,
              SUM(CASE WHEN i.current_quantity > 0.0001 AND {$thr} > 0 AND i.current_quantity <= {$thr} THEN 1 ELSE 0 END) AS low_n
            FROM stock_ingredients i WHERE i.is_archived = 0
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $res['never_stocked'] = (int)($row['never_n'] ?? 0);
        $res['out']           = (int)($row['out_n'] ?? 0);
        $res['negative']      = (int)($row['neg_n'] ?? 0);
        $res['low']           = (int)($row['low_n'] ?? 0);
        $res['attention']     = $res['out'] + $res['low'];

        $res['out_items'] = $pdo->query("SELECT i.id, i.name, i.unit, i.current_quantity, i.min_quantity, {$thr} AS threshold
            FROM stock_ingredients i WHERE i.is_archived = 0 AND i.current_quantity <= 0.0001 AND {$hist}
            ORDER BY i.current_quantity ASC, i.name ASC LIMIT {$listLimit}")->fetchAll(PDO::FETCH_ASSOC);
        $res['negative_items'] = $pdo->query("SELECT i.id, i.name, i.unit, i.current_quantity
            FROM stock_ingredients i WHERE i.is_archived = 0 AND i.current_quantity < -0.0001 AND {$hist}
            ORDER BY i.current_quantity ASC, i.name ASC LIMIT {$listLimit}")->fetchAll(PDO::FETCH_ASSOC);
        $res['low_items'] = $pdo->query("SELECT i.id, i.name, i.unit, i.current_quantity, i.min_quantity, {$thr} AS threshold
            FROM stock_ingredients i WHERE i.is_archived = 0 AND i.current_quantity > 0.0001 AND {$thr} > 0 AND i.current_quantity <= {$thr}
            ORDER BY (i.current_quantity / {$thr}) ASC, i.name ASC LIMIT {$listLimit}")->fetchAll(PDO::FETCH_ASSOC);
        $res['never_items'] = $pdo->query("SELECT i.id, i.name, i.unit, i.current_quantity, i.min_quantity, {$thr} AS threshold
            FROM stock_ingredients i WHERE i.is_archived = 0 AND i.current_quantity <= 0.0001 AND NOT {$hist}
            ORDER BY i.name ASC LIMIT {$listLimit}")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('rh_stock_alert_summary: ' . $e->getMessage());
    }
    return $res;
}

/** Stock on hand at cost, negative quantities counted as nothing. The single valuation query. */
function rh_stock_valuation(PDO $pdo): float
{
    try {
        return (float)$pdo->query("SELECT COALESCE(SUM(GREATEST(0, current_quantity) * cost_per_unit), 0) FROM stock_ingredients WHERE is_archived = 0")->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Unit cost to value a stock_adjustments movement at: the cost recorded when it happened, else the ingredient current cost. */
function rh_stock_movement_cost_sql(string $adjAlias = 'sa', string $ingAlias = 'i'): string
{
    $a = preg_replace('/[^A-Za-z0-9_]/', '', $adjAlias);
    $i = preg_replace('/[^A-Za-z0-9_]/', '', $ingAlias);
    return "COALESCE(NULLIF({$a}.cost_at_time, 0), {$i}.cost_per_unit, 0)";
}

/** Link target for the "Opening stock not recorded" line. */
function rh_stock_opening_count_url(): string
{
    return 'stock-count.php?opening=1';
}

/**
 * Escape the LIKE metacharacters in a user-typed search term.
 *
 * A prepared statement stops injection but not wildcards: typing "%" into an
 * autocomplete box otherwise matches every row in the table.
 */
function rhEscapeLike(string $term): string
{
    return addcslashes($term, '\%_');
}

/**
 * Canonical form of a scanned barcode.
 *
 * Wedge scanners and camera decoders do not agree on what they hand us for the
 * same physical label: a USB scanner may append CR/LF or a tab, some prefix a
 * configured character, and a decoder reading a UPC-A label often reports the
 * 13-digit EAN form (same digits, one leading zero). Storing and matching the
 * raw string therefore makes the same product scan as "not registered"
 * depending on which device read it.
 *
 * Normalising: strip whitespace and control characters, upper-case, and drop
 * anything that is not alphanumeric. Digit-length differences are handled by
 * rhBarcodeVariants(), not here, so the stored value stays recognisable.
 */
function rhNormalizeBarcode(string $raw): string
{
    $clean = preg_replace('/[^A-Za-z0-9]/', '', $raw);
    return strtoupper((string)$clean);
}

/**
 * Every GTIN spelling that refers to the same article, longest first.
 *
 * UPC-E is deliberately NOT expanded here — that needs the zero-suppression
 * rules and a check-digit recompute, which belongs in its own helper if the
 * hotel ever stocks UPC-E labelled goods.
 *
 * @return string[] Unique candidates, always including the normalised input.
 */
function rhBarcodeVariants(string $raw): array
{
    $code = rhNormalizeBarcode($raw);
    if ($code === '') return [];

    $out = [$code];
    if (ctype_digit($code)) {
        // GTIN-14 / EAN-13 / UPC-A are the same number zero-padded to width.
        $trimmed = ltrim($code, '0');
        if ($trimmed === '') $trimmed = '0';
        foreach ([12, 13, 14] as $width) {
            if (strlen($trimmed) <= $width) {
                $out[] = str_pad($trimmed, $width, '0', STR_PAD_LEFT);
            }
        }
        $out[] = $trimmed;
    }

    return array_values(array_unique($out));
}

/**
 * Resolve a scanned barcode to whatever it is registered against.
 *
 * Checked in one place so the Receive Stock page, the POS till and any future
 * scanner surface all answer the same question the same way, and so every one
 * of them matches the same set of GTIN spellings.
 *
 * $scope decides which registries are consulted, and in what order. A retail
 * product deliberately holds the SAME barcode in both — menu_items so the till
 * can sell it, stock_ingredient_barcodes so Receive Stock can book the same
 * unit in (see pm_syncProductStockLink). So "registered in the other table" is
 * not a conflict, and which table wins depends on who is asking:
 *   'stock_first' — the store room: an ingredient mapping is the answer.
 *   'sale_first'  — the till: the sellable item is the answer.
 *   'ingredient' / 'menu_item' — one registry only, for uniqueness checks.
 *
 * @param string $scope One of stock_first, sale_first, ingredient, menu_item.
 * @return array{kind:string,barcode:string,row:array}|null
 *         kind is 'ingredient' or 'menu_item'; null when unregistered.
 *         An ingredient row carries is_archived (archived items are still found, for uniqueness checks;
 *         screens that move stock refuse them).
 */
function rhLookupBarcode(PDO $pdo, string $raw, string $scope = 'stock_first'): ?array
{
    $variants = rhBarcodeVariants($raw);
    if (!$variants) return null;

    $place = implode(',', array_fill(0, count($variants), '?'));
    $args  = array_merge($variants, $variants);

    $findIngredient = static function () use ($pdo, $place, $args): ?array {
        $stmt = $pdo->prepare("
            SELECT sib.id AS mapping_id, sib.barcode, sib.pack_size, sib.pack_label,
                   si.id AS ingredient_id, si.name, si.unit, si.current_quantity, si.cost_per_unit, si.is_archived
            FROM stock_ingredient_barcodes sib
            JOIN stock_ingredients si ON si.id = sib.ingredient_id
            WHERE sib.barcode IN ($place)
            ORDER BY FIELD(sib.barcode, $place)
            LIMIT 1
        ");
        $stmt->execute($args);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? ['kind' => 'ingredient', 'barcode' => (string)$row['barcode'], 'row' => $row] : null;
    };

    $findMenuItem = static function () use ($pdo, $place, $args): ?array {
        $stmt = $pdo->prepare("
            SELECT mi.id, mi.item_name AS name, mi.price, mi.barcode, mi.is_available,
                   mc.name AS category_name, mc.slug AS menu_type
            FROM menu_items mi
            JOIN menu_categories mc ON mc.id = mi.category_id
            WHERE mi.barcode IN ($place)
            ORDER BY FIELD(mi.barcode, $place)
            LIMIT 1
        ");
        $stmt->execute($args);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? ['kind' => 'menu_item', 'barcode' => (string)$row['barcode'], 'row' => $row] : null;
    };

    switch ($scope) {
        case 'ingredient': return $findIngredient();
        case 'menu_item':  return $findMenuItem();
        case 'sale_first': return $findMenuItem() ?? $findIngredient();
        default:           return $findIngredient() ?? $findMenuItem();
    }
}

/**
 * Generate the next POS order reference: ORD-YYYYMMDD-NNN
 */
function generateStockOrderReference(): string
{
    global $pdo;
    $prefix = 'ORD-' . date('Ymd') . '-';
    // Retry up to 5 times to handle concurrent inserts that grab the same candidate number
    for ($attempt = 0; $attempt < 5; $attempt++) {
        try {
            $stmt = $pdo->prepare("SELECT reference FROM stock_orders WHERE reference LIKE ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$prefix . '%']);
            $last = $stmt->fetchColumn();
            if ($last) {
                $n = (int)substr($last, strlen($prefix));
                $candidate = $prefix . str_pad((string)($n + 1), 3, '0', STR_PAD_LEFT);
            } else {
                $candidate = $prefix . '001';
            }
            // Confirm candidate is still unused before returning it
            $chk = $pdo->prepare("SELECT 1 FROM stock_orders WHERE reference = ? LIMIT 1");
            $chk->execute([$candidate]);
            if (!$chk->fetchColumn()) {
                return $candidate;
            }
        } catch (Throwable $e) {
            error_log('generateStockOrderReference error: ' . $e->getMessage());
            break;
        }
    }
    // Last-resort: append microseconds to ensure uniqueness
    return $prefix . 'X' . substr((string)round(microtime(true) * 1000), -6);
}
