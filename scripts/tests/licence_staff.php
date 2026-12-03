<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); } // never runnable over the web
/**
 * Licence modules and staff changes from the licence panel (owner 2026-11-10). Pure: no database, no network, no email.
 * Usage (from the repo root): php scripts/tests/licence_staff.php
 *  1. which modules a licence allows (no list = nothing limited, finance always on, other switches never limited);
 *  2. the staff changes read from a verified answer (malformed ones dropped), which still need running (newer than the last
 *     one run, only from a fresh answer), when the staff report goes, where it goes, and the results kept until confirmed;
 *  3. the files: the gates use the licence for administrators too, the guard signs out deactivated accounts first, the
 *     staff code never reads a password or sends one, and module licensing stays off the guest website.
 */
$root = dirname(__DIR__, 2);
chdir($root);
$pass = 0; $fail = 0;
function check(bool $c, string $l, string $d = ''): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL $l" . ($d !== '' ? ": $d" : '') . "\n"; } }
function eq($want, $got, string $l): void { check($want === $got, $l, 'expected ' . var_export($want, true) . ' got ' . var_export($got, true)); }

require $root . '/includes/licence-staff.php';

// ---- 1. modules
eq(true, rh_licence_module_in(null, 'gym'), 'no licensed list: nothing is limited');
eq(false, rh_licence_module_in(['bookings', 'pos'], 'gym'), 'a module not listed is off');
eq(true, rh_licence_module_in(['bookings'], 'bookings'), 'a listed module is on');
eq(true, rh_licence_module_in([], 'finance'), 'finance is always on');
eq(true, rh_licence_module_in([], 'restaurant_page'), 'switches the licence does not control are never limited');
eq(false, rh_licence_module_in(['pos'], 'station_kds'), 'a station needs its own licence');
eq(false, rh_licence_module_in(['bookings'], 'ai_assistant'), 'the Assistant follows the licence too');
eq(true, rh_licence_module_in([], 'bookings'), 'an empty list limits nothing (a slip on the panel never switches a hotel off)');
eq(13, count(rh_licence_module_keys()), 'the 13 module keys the panel sells');
eq(true, rh_licence_module_allowed('gym'), 'licensing off in this test run: everything allowed');

// ---- 2. staff changes
$payload = ['issued_at' => 1000, 'staff_commands' => [
    ['id' => 5, 'kind' => 'role', 'username' => ' jbanda ', 'user_id' => 2, 'data' => ['role' => 'manager']],
    ['id' => 3, 'kind' => 'deactivate', 'username' => 'old', 'user_id' => 9, 'data' => []],
    ['id' => 4, 'kind' => 'drop_table', 'username' => 'x', 'data' => []],
    ['id' => '6', 'kind' => 'activate', 'username' => 'x'],
    ['id' => 7, 'kind' => 'activate', 'username' => ''],
    ['id' => 8, 'kind' => 'invite', 'username' => str_repeat('a', 101)],
    ['id' => 9, 'kind' => 'create', 'username' => 'newbie', 'data' => 'not an object'],
    'junk',
]];
$cmds = rh_licence_staff_commands($payload);
eq([3, 5, 9], array_column($cmds, 'id'), 'only well-formed changes, oldest first');
eq('jbanda', $cmds[1]['username'], 'username trimmed');
eq([], $cmds[2]['data'], 'data that is not an object becomes empty');
eq(0, $cmds[2]['user_id'], 'missing user id = 0');
eq([], rh_licence_staff_commands(null), 'no payload, no changes');
eq([], rh_licence_staff_commands(['staff_commands' => 'x']), 'not a list, no changes');

eq([5, 9], array_column(rh_licence_staff_todo($cmds, 3, 1000, 1500), 'id'), 'only changes newer than the last one run');
eq([], rh_licence_staff_todo($cmds, 0, 1000, 1000 + 601), 'an answer older than 10 minutes never replays changes');
eq([], rh_licence_staff_todo($cmds, 0, 0, 10), 'no issued time, nothing runs');
eq([], rh_licence_staff_todo($cmds, 9, 1000, 1000), 'all run already');

eq(false, rh_licence_staff_report_due(false, false, 0, 0, 'h', 'h', 1000, 1000 + 3600), 'nothing new: no report');
eq(true, rh_licence_staff_report_due(true, false, 0, 0, 'h', 'h', 1000, 1001), 'after changes: report');
eq(true, rh_licence_staff_report_due(false, true, 0, 0, 'h', 'h', 1000, 1001), 'results waiting: report');
eq(true, rh_licence_staff_report_due(false, false, 50, 40, 'h', 'h', 1000, 1001), 'the panel asked for a fresh list: report');
eq(false, rh_licence_staff_report_due(false, false, 50, 50, 'h', 'h', 1000, 1001), 'a request already answered: no report');
eq(true, rh_licence_staff_report_due(false, false, 0, 0, 'new', 'old', 1000, 1001), 'the list changed: report');
eq(true, rh_licence_staff_report_due(false, false, 0, 0, 'h', 'h', 1000, 1000 + 86400), 'once a day anyway');

eq('https://licence.example.com/api/hms-staff.php', rh_licence_staff_report_url('https://licence.example.com/api/licence.php'), 'report address next to the licence address');
eq('', rh_licence_staff_report_url('https://licence.example.com/api/licence.php?x=1'), 'odd licence address: no report');
eq('', rh_licence_staff_report_url(''), 'no licence address: no report');

$kept = rh_licence_staff_merge_results([['id' => 3, 'ok' => true, 'message' => '']], [['id' => 5, 'ok' => false, 'message' => 'last admin']]);
eq([3, 5], array_column($kept, 'id'), 'results kept until confirmed');
eq([5], array_column(rh_licence_staff_merge_results($kept, [], [3]), 'id'), 'confirmed results dropped');
$many = [];
for ($i = 1; $i <= 60; $i++) { $many[] = ['id' => $i, 'ok' => true, 'message' => '']; }
eq(50, count(rh_licence_staff_merge_results([], $many)), 'at most 50 kept');
eq(11, rh_licence_staff_merge_results([], $many)[0]['id'], 'the newest are kept');

eq(['grants' => ['reports'], 'denies' => ['bookings']], rh_licence_staff_own_changes(['dashboard' => true, 'bookings' => false, 'reports' => true], ['dashboard', 'bookings']),
    'own changes: only what differs from the role (a row per permission from the Users page shrinks to the real changes)');
eq(['grants' => [], 'denies' => []], rh_licence_staff_own_changes(['dashboard' => true, 'reports' => false], ['dashboard']), 'rows equal to the role set are no change');

// ---- 3. the files
$src = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
check(strpos($src('admin/admin-init.php'), "rh_module_licence_allows((string)\$_requiredModuleKey)") !== false, 'page gate: administrators follow the licence');
check(strpos($src('admin/includes/permissions.php'), '$isAdmin ? rh_module_licence_allows(') !== false, 'API gate: administrators follow the licence');
check(strpos($src('admin/includes/permissions.php'), "\$role === 'admin' ? rh_module_licence_allows(") !== false, 'second-surface gate: administrators follow the licence');
check(strpos($src('config/database.php'), '&& rh_module_licence_allows($module)') !== false, 'moduleEnabled() applies the licence ceiling');
check((bool)preg_match("/function rh_module_licence_allows.*?PHP_SAPI === 'cli' \\|\\| !isset\\(\\\$_SESSION\\).*?empty\\(\\\$_SESSION\\['admin_user_id'\\]\\)/s", $src('config/database.php')),
    'the licence ceiling applies only to signed-in staff (never the guest website or cron jobs)');
$guard = $src('includes/licence-guard.php');
check(strpos($guard, "rh_staff_session_guard(); // first, and whether or not licensing is on") !== false
    && strpos($guard, "rh_staff_session_guard();") < strpos($guard, "if (PHP_SAPI === 'cli' || !rh_licence_enabled())", strpos($guard, 'function rh_licence_guard_request')),
    'the guard signs out deactivated accounts before anything else, licensed or not');
$staffSrc = $src('includes/licence-staff.php');
check(strpos($staffSrc, 'password_hash, full_name') === false || strpos($staffSrc, 'rh_staff_invite_placeholder_hash()') !== false, 'new accounts get only an unusable placeholder password');
check(!preg_match('/SELECT[^;]*password_hash[^;]*FROM admin_users/i', $staffSrc), 'the staff report never reads a password hash');
check(strpos($staffSrc, "'last active administrator") !== false || strpos($staffSrc, 'This is the last active administrator.') !== false, 'the last active administrator is protected');
check(strpos($src('includes/licence.php'), 'rh_licence_staff_after_check(); // staff changes from the panel') !== false, 'staff changes run after the reply on the hourly check');
check(substr_count($src('includes/licence.php'), 'rh_licence_staff_after_check();') === 2, 'and after the panel\'s nudge');
check(substr_count($src('includes/licence.php'), "!empty(\$chk['ok'])") === 2, 'staff changes run only after a check-in that succeeded');
check(strpos($staffSrc, "\$GLOBALS['rh_staff_invite_base_url'] = \$base;") !== false && strpos($src('admin/includes/staff-invite-lib.php'), "\$GLOBALS['rh_staff_invite_base_url']") !== false,
    'provider invitations link to the site\'s own address, never the request Host header');
check(substr_count($staffSrc, 'rh_staff_invite_send(') === 1, 'every provider invitation goes through that one helper');
check(strpos($staffSrc, '$username = rh_clean_text(') !== false, 'new staff details are cleaned as on the Users page');
check(strpos($src('includes/licence.php'), "'staff_done_id'") !== false, 'the check-in tells the panel the last change run');
check(strpos($staffSrc, "'super_admin' => (function_exists('rh_is_super_admin_account') && rh_is_super_admin_account(\$id)) ? 1 : 0]") !== false,
    'the staff report flags each super admin (0 before migration 080), so the panel shows them and refuses changes to them');

// ---- 4. Sign out now and Delete (keep history) (owner 2026-12-04). Pure: a fake PDO in memory, never a database.
eq(true, in_array('signout', RH_LICENCE_STAFF_KINDS, true) && in_array('remove', RH_LICENCE_STAFF_KINDS, true), 'signout and remove are known kinds');
eq([1, 2], array_column(rh_licence_staff_commands(['staff_commands' => [['id' => 1, 'kind' => 'signout', 'username' => 'a'], ['id' => 2, 'kind' => 'remove', 'username' => 'b']]]), 'id'),
    'signout and remove changes are read from the answer');
eq(true, in_array('licence_staff_signout', rh_licence_staff_setting_keys(), true) && in_array('licence_staff_removed', rh_licence_staff_setting_keys(), true),
    'both new rows are writable (rh_licence_staff_set ignores keys not listed)');
eq([], rh_licence_staff_marks_parse(''), 'no row: nobody');
eq([], rh_licence_staff_marks_parse('{}'), 'empty object: nobody');
eq([], rh_licence_staff_marks_parse('[]'), 'empty list: nobody');
eq(null, rh_licence_staff_marks_parse('{"5":1'), 'broken JSON: unreadable');
eq(null, rh_licence_staff_marks_parse('null'), 'JSON null: unreadable');
eq(null, rh_licence_staff_marks_parse('"x"'), 'a string: unreadable');
eq([5 => 100], rh_licence_staff_marks_parse('{"5":100,"x":1,"6":"t","0":3,"-2":4}'), 'bad entries dropped, good ones kept');
$now = 1_800_000_000;
eq('{"4":' . ($now - 172800) . ',"7":' . $now . '}', rh_licence_staff_signout_add('{"3":' . ($now - 172801) . ',"4":' . ($now - 172800) . '}', 7, $now),
    'sign-out stamp added, stamps older than 2 days pruned (exactly 2 days kept)');
eq('{"7":' . $now . '}', rh_licence_staff_signout_add('', 7, $now), 'first sign-out stamp written as an object');
eq(null, rh_licence_staff_signout_add('garbage', 7, $now), 'unreadable sign-out row: never overwritten');
eq(null, rh_licence_staff_signout_add('', 0, $now), 'no user id: nothing written');
eq('{"1":' . ($now - 9999999) . ',"2":' . $now . '}', rh_licence_staff_removed_add('{"1":' . ($now - 9999999) . '}', 2, $now), 'removed row keeps everyone deleted earlier (never pruned)');
eq('{"2":5}', rh_licence_staff_removed_add('{"2":5}', 2, $now), 'removed again: the first time is kept');
eq(null, rh_licence_staff_removed_add('{"1":', 2, $now), 'unreadable removed row: never overwritten');
eq(true, rh_licence_staff_signed_out(0, $now), 'a session with no sign-in time (from before this release) is signed out by a stamp');
eq(true, rh_licence_staff_signed_out($now - 60, $now), 'signed in before the stamp: signed out');
eq(true, rh_licence_staff_signed_out($now, $now), 'signed in in the very second of the stamp: signed out (fails closed)');
eq(false, rh_licence_staff_signed_out($now + 1, $now), 'signed in after the stamp: stays signed in');
eq(false, rh_licence_staff_signed_out(0, null), 'no stamp: stays signed in');

/** A fake database in memory: answers the few queries rh_licence_staff_apply / _snapshot make and records every write. */
class LsFakeStmt extends PDOStatement
{
    public $db; public $sql; public $rows = [];
    public function execute(?array $p = null): bool { $this->rows = $this->db->run($this->sql, $p ?? []); return true; }
    public function fetch(int $m = PDO::FETCH_DEFAULT, int $o = PDO::FETCH_ORI_NEXT, int $off = 0): mixed { return array_shift($this->rows) ?? false; }
    public function fetchAll(int $m = PDO::FETCH_DEFAULT, mixed ...$a): array { return $this->rows; }
    public function fetchColumn(int $c = 0): mixed { $r = array_shift($this->rows); return $r === null ? false : array_values($r)[$c]; }
}
class LsFakePdo extends PDO
{
    public $users = []; public $settings = []; public $writes = [];
    public function __construct() {}
    public function prepare(string $q, array $o = []): PDOStatement|false { $s = new LsFakeStmt(); $s->db = $this; $s->sql = $q; return $s; }
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false { $s = $this->prepare($q); $s->execute(); return $s; }
    public function run(string $q, array $p): array
    {
        if (strpos($q, 'FROM admin_users WHERE username = ?') !== false) {
            return array_values(array_filter($this->users, static fn($u) => $u['username'] === $p[0]));
        }
        if (strpos($q, "SELECT COUNT(*) FROM admin_users WHERE role = 'admin' AND is_active = 1") !== false) {
            return [[count(array_filter($this->users, static fn($u) => $u['role'] === 'admin' && (int)$u['is_active'] === 1))]];
        }
        if (strpos($q, 'FROM admin_users ORDER BY id') !== false) {
            return array_values($this->users);
        }
        if (strpos($q, 'SELECT setting_key, setting_value FROM site_settings') !== false) {
            $out = [];
            foreach ($p as $k) { if (isset($this->settings[$k])) { $out[] = ['setting_key' => $k, 'setting_value' => $this->settings[$k]]; } }
            return $out;
        }
        if (strpos($q, 'INSERT INTO site_settings') !== false) {
            $this->settings[$p[0]] = $p[1];
            $this->writes[] = 'set ' . $p[0];
            return [];
        }
        if (preg_match('/^\s*(UPDATE|DELETE|INSERT)\s+(?:FROM\s+|INTO\s+)?(\w+)/i', $q, $mm)) {
            $this->writes[] = strtolower($mm[1]) . ' ' . $mm[2];
            return [];
        }
        return [];
    }
}
if (!function_exists('getAllRoles')) { function getAllRoles(): array { return ['admin' => ['label' => 'Administrator'], 'receptionist' => ['label' => 'Receptionist']]; } }
if (!function_exists('getAllPermissions')) { function getAllPermissions(): array { return []; } }
if (!function_exists('getDefaultPermissionsForRole')) { function getDefaultPermissionsForRole(string $r): array { return []; } }
$mk = static function (array $settings = []): LsFakePdo {
    $f = new LsFakePdo();
    $f->users = [1 => ['id' => 1, 'username' => 'boss', 'email' => 'b@x.invalid', 'full_name' => 'Boss', 'role' => 'admin', 'is_active' => 1, 'last_login' => null],
        2 => ['id' => 2, 'username' => 'ann', 'email' => 'a@x.invalid', 'full_name' => 'Ann', 'role' => 'receptionist', 'is_active' => 1, 'last_login' => null],
        3 => ['id' => 3, 'username' => 'old', 'email' => 'o@x.invalid', 'full_name' => 'Old', 'role' => 'receptionist', 'is_active' => 0, 'last_login' => null]];
    $f->settings = $settings;
    return $f;
};
$cmd = static fn(string $kind, string $who, int $id): array => ['id' => 1, 'kind' => $kind, 'username' => $who, 'user_id' => $id, 'data' => []];

$f = $mk(['licence_staff_removed' => '{"9":']);
$r = rh_licence_staff_apply($f, $cmd('remove', 'old', 3));
check(!$r['ok'] && strpos($r['message'], 'cannot be read') !== false, 'remove: an unreadable removed row FAILS', $r['message']);
eq('{"9":', $f->settings['licence_staff_removed'], 'remove: the unreadable row is left as it was (nobody deleted earlier comes back)');
eq([], $f->writes, 'remove: nothing at all written when the removed row is unreadable');
$r = rh_licence_staff_apply($f, $cmd('activate', 'old', 3));
check(!$r['ok'] && $f->writes === [], 'any change refused while the removed row is unreadable (a deleted person is never reactivated by a guess)');

$f = $mk(['licence_staff_removed' => '{"9":100}']);
$r = rh_licence_staff_apply($f, $cmd('remove', 'ann', 2));
check(!$r['ok'] && strpos($r['message'], 'deactivate them first') !== false && $f->writes === [], 'remove refused while the person is active', $r['message']);
$r = rh_licence_staff_apply($f, $cmd('remove', 'old', 3));
eq(['ok' => true, 'message' => ''], $r, 'remove of a deactivated person runs');
$rm = rh_licence_staff_marks_parse($f->settings['licence_staff_removed']);
check(isset($rm[9], $rm[3]) && $rm[9] === 100, 'removed row: the new person added, the earlier one kept');
check(isset(rh_licence_staff_marks_parse($f->settings['licence_staff_signout'])[3]), 'remove also stamps a sign-out');
$iVoid = array_search('update password_resets', $f->writes, true);
$iRm = array_search('set licence_staff_removed', $f->writes, true);
check($iVoid !== false && $iRm !== false && $iVoid < $iRm && in_array('delete admin_presence', $f->writes, true), 'remove: links voided and presence cleared BEFORE the deleted mark', implode(', ', $f->writes));
check(!in_array('delete admin_users', $f->writes, true) && !in_array('update admin_users', $f->writes, true) && !in_array('delete user_permissions', $f->writes, true),
    'remove never deletes or changes the account row or its permissions (history kept)');
$f->writes = [];
$r = rh_licence_staff_apply($f, $cmd('remove', 'old', 3));
check($r['ok'] && $r['message'] === 'Was already deleted.' && $f->writes === ['update password_resets'], 'remove again: ok, links voided again, nothing else', implode(', ', $f->writes));
foreach (['activate', 'deactivate', 'signout', 'invite', 'role', 'permissions'] as $k) {
    $f->writes = [];
    $r = rh_licence_staff_apply($f, $cmd($k, 'old', 3));
    check(!$r['ok'] && $r['message'] === 'This person was deleted; their history is kept.' && $f->writes === [], "$k refused for a deleted person", $r['message']);
}
[$listed, $cat] = rh_licence_staff_snapshot($f);
eq([1, 2], array_column($listed, 'id'), 'the staff report leaves out deleted people');
eq(RH_LICENCE_STAFF_KINDS, $cat['kinds'] ?? null, 'the catalog carries kinds (the panel offers only those)');

$f = $mk(['licence_staff_signout' => '{"5":' . (time() - 172801) . '}']);
$r = rh_licence_staff_apply($f, $cmd('signout', 'ann', 2));
$so = rh_licence_staff_marks_parse($f->settings['licence_staff_signout']);
check($r['ok'] && isset($so[2]) && abs($so[2] - time()) <= 2 && !isset($so[5]), 'signout stamps now and prunes old stamps');
check(!in_array('update admin_users', $f->writes, true), 'signout leaves the account active (they may sign straight back in)');
$f->writes = [];
$r = rh_licence_staff_apply($f, $cmd('signout', 'boss', 1));
check(!$r['ok'] && $r['message'] === 'This is the last active administrator.' && $f->writes === [], 'signout refused for the last active administrator');
$r = rh_licence_staff_apply($f, $cmd('signout', 'old', 3));
check($r['ok'] && $f->writes === [], 'signout of a deactivated person: nothing to do (already signed out)');
$f = $mk(['licence_staff_signout' => 'garbage']);
$r = rh_licence_staff_apply($f, $cmd('signout', 'ann', 2));
check(!$r['ok'] && $f->settings['licence_staff_signout'] === 'garbage' && $f->writes === [], 'signout: an unreadable sign-out row fails and is never overwritten');
$r = rh_licence_staff_apply($f, $cmd('remove', 'old', 3));
check(!$r['ok'] && $f->writes === [], 'remove: an unreadable sign-out row fails before anything is written');

// the guard, sign-in and the Users page (source checks)
$guard = $src('includes/licence-guard.php');
check(strpos($guard, "rh_licence_staff_signed_out((int)(\$_SESSION['admin_signed_in_at'] ?? 0), \$marks['signout'][\$uid] ?? null)") !== false,
    'the guard compares the session sign-in time with the sign-out stamp');
check(strpos($guard, "isset(\$marks['removed'][\$uid])") !== false, 'the guard treats a deleted person as deactivated');
check(strpos($guard, "'signed_out' : 'account_disabled'") !== false && strpos($guard, 'You were signed out by your administrator. Sign in again to continue.') !== false,
    'signed-out pages land on login.php?error=signed_out, APIs get a 401 with the same words');
check(strpos($guard, "require_once __DIR__ . '/licence-staff.php';") !== false, 'the guard loads the sign-out helpers');
$login = str_replace("\r\n", "\n", $src('admin/login.php')); // this file has CRLF line ends
check(strpos($login, "\$_SESSION['admin_signed_in_at'] = time();") !== false && strpos($login, "\$_SESSION['admin_signed_in_at']") > strpos($login, 'session_regenerate_id(true);'),
    'sign-in records when the session was made');
check(strpos($login, "rh_licence_staff_removed_ids(\$pdo), true)) {\n                        \$user['is_active'] = 0;") !== false
    && strpos($login, "\$user['is_active'] = 0;") < strpos($login, 'password_verify($password, $rh_dummy_hash)'),
    'sign-in refuses a deleted person as deactivated, before the equal-time dummy check');
check(strpos($login, "(\$_GET['error'] ?? '') === 'signed_out'") !== false && strpos($login, 'echo $_GET') === false, 'the sign-in page shows the signed-out words (fixed text)');
$um = $src('admin/user-management.php');
check(strpos($um, "\$rh_removed_ids = rh_licence_staff_removed_ids(\$pdo);") !== false
    && strpos($um, "\$rh_removed_ids = rh_licence_staff_removed_ids(\$pdo);") < strpos($um, "if (\$_SERVER['REQUEST_METHOD'] === 'POST')"), 'Users page reads the deleted people first');
check(strpos($um, "in_array(\$action, ['update_user', 'save_permissions', 'reset_permissions', 'resend_welcome', 'delete_user'], true)\n            && in_array((int)(\$_POST['user_id'] ?? 0), \$rh_removed_ids, true)") !== false
    && strpos($um, "// ---- ADD NEW USER ----\n        elseif (\$action === 'add_user')") !== false,
    'edit, permissions, reset permissions, resend invitation and delete refuse a deleted person');
check(strpos($um, "\$user_ids = array_values(array_diff(\$user_ids, \$rh_removed_ids));") !== false, 'bulk role change skips deleted people');
check(strpos($um, "\$all_users = array_values(array_filter(\$all_users, static fn(\$u) => !in_array((int)\$u['id'], \$rh_removed_ids, true)));") !== false
    && strpos($um, '$all_users = array_values(array_filter(') < strpos($um, 'unset($rh_u[\'password_hash\']'), 'the Users list leaves out deleted people');
check(strpos($src('admin/includes/permissions.php'), "AND id NOT IN (' . implode(',', array_fill(0, count(\$removed), '?'))") !== false, 'role counts leave out deleted people');
$rp = $src('admin/reset-password.php');
check(strpos($rp, "if (\$reset && in_array((int)\$reset['user_id'], rh_licence_staff_removed_ids(\$pdo), true)) {\n            \$reset = false;") !== false, 'a reset or invitation link of a deleted person never works');
check(substr_count($staffSrc, 'DELETE FROM admin_users') === 0, 'the panel\'s Delete never hard-deletes the account row');

echo "licence_staff: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
