<?php

/**
 * The front desk without clicking (owner 2026-10-29, a real chat at Rosalyn's: "I need employees to almost have no need
 * for GUI clicking. Assistant should be a master.").
 *
 *  - Reads (read only, each behind the same permission and module as its screen): who made a booking and what has
 *    happened to it since (the booking timeline), the next arrivals, bookings waiting to be confirmed (pending and
 *    tentative holds), and blocked dates.
 *  - Local answers, no model and no tokens: "Who booked Mr Nthani in", "Who made the booking for ...", "booking history
 *    for ...", "When is the next arrival", "Any other day" after an arrivals answer, "tentative bookings", "blocked
 *    dates", stay facts from the booking's History ("when did ulemu check out", "has Moyo left", "who checked them in",
 *    "who cancelled Banda's booking", "was Phiri a no-show", "did she extend her stay", "was he moved"); and cards straight from the words: "check him in", "check out Mr Banda", "confirm their booking",
 *    "assign a room to them", "room 12 is clean", "start cleaning room 12", "room 12 is fixed". A card is only ever
 *    prepared (rh_ai_propose: the person's own permissions, then Confirm replays the screen's own endpoint).
 *  - Fault of 2026-10-29 ("No booking was found for Mr Nthani" with the booking on file): a named "no booking for X" in
 *    a model reply is checked with the same close-name search the lookups use; a booking that is there replaces the
 *    claim before the reply goes out. A single-word name that is part of more than one known name (a staff member and
 *    a guest sharing a surname) is pointed out to the model, so it never reads them as two different people.
 * Nothing here writes business data: lookups go through rh_ai_run_tool, changes through rh_ai_propose (a card).
 */

require_once __DIR__ . '/ai-core.php';
require_once __DIR__ . '/ai-fuzzy.php';

// ── Read tools ──────────────────────────────────────────────────────────────

function rh_ai_desk_tools(): array
{
    $date = ['type' => 'string', 'description' => 'Date as YYYY-MM-DD', 'format' => 'date'];
    $days = ['type' => 'integer', 'minimum' => 1, 'maximum' => 366, 'description' => 'How many days ahead (default ' . rh_ai_num('ai_upcoming_days') . ')'];
    return [
        'booking_history' => [
            'description' => 'Who made one booking and how (online on the website by the guest, by a staff member in the portal, through another system) and what has happened to it since (status changes, check-in and out, emails, date changes, money entries), each with who did it and when, plus "stay": when the guest actually checked in and out, a cancellation, a no-show, stay date changes (extended / shortened) and room steps (moved), each with when and who, from the History panel itself (the answer to "when did X check out", "has X left", "who checked them in", "was X moved", and "why was X cancelled": the cancellation or no-show "note" is the reason recorded on the History, internal to staff - the guest cancellation email never shows it; a step that is not there was not recorded; an expired booking is the hold running out or not paid or confirmed in time, room released; the Bookings list Status pill shows when, by whom and why on hover or tap), plus a short summary as the History panel shows it (price booked at, price since, latest payment, refund or credit note, latest status), plus its emails from the Emails sent log (kind, sent / failed / not sent because staff chose not to, when, by whom, whether to the guest; the log has a start date, so an email before it is not in it). The answer to "who booked X" and "was the guest emailed". Give a booking_id or reference from this chat\'s results.',
            'schema' => ['properties' => ['booking_id' => ['type' => 'integer', 'minimum' => 1], 'reference' => ['type' => 'string', 'maxLength' => 40]]],
            'perm' => ['bookings'], 'module' => ['bookings'], 'cache' => 30, 'handler' => 'rh_ai_t_booking_history', 'step' => 'Reading the booking\'s history',
        ],
        // Guides + Assistant sync 2026-11-20 (group bookings ships): the full group, room by room, from the Group rooms table
        // on Booking Details (includes/group-room-table.php, one source). Read only: every group change stays on screens.
        'group_breakdown' => [
            'description' => 'A group booking (several rooms under one lead booking) room by room, the same figures as the Group rooms table on Booking Details: the lead booking and linked rooms, who pays (company account when on one), each room\'s own dates and nights (rooms whose dates differ from the lead\'s are marked), booked rate × nights, bill, folio charges, paid, owed, credit, refunds paid out and money moved to guest credit, any whole-group payment and how it was split across the rooms, each room\'s check-in / check-out / no-show / cancel steps (hotel-local time), group totals over every room in every status with the bill sum written out, and what stands out with the screen that fixes it. Read only: making a lead, adding or removing rooms, moving credit, changing dates and correcting a stay after check-out are done on Booking Details. Give a booking_id or reference of any room in the group.',
            'schema' => ['properties' => ['booking_id' => ['type' => 'integer', 'minimum' => 1], 'reference' => ['type' => 'string', 'maxLength' => 40]]],
            'perm' => ['bookings'], 'module' => ['bookings'], 'cache' => 30, 'handler' => 'rh_ai_t_group_breakdown', 'step' => 'Reading the group room by room',
        ],
        'upcoming_arrivals' => [
            'description' => 'The next arrivals from a date (default today), soonest first: date, guest, room type, nights and status, and the date of the very next one. For "when is the next arrival" and arrivals on other days. The Dashboard movements card\'s arrows show Tomorrow, Next 7 days and Next 30 days too.',
            'schema' => ['properties' => ['from' => $date, 'days' => $days]],
            'perm' => ['bookings'], 'module' => ['bookings'], 'cache' => 60, 'handler' => 'rh_ai_t_upcoming_arrivals', 'step' => 'Looking for the next arrivals',
        ],
        'booking_holds' => [
            'description' => 'Bookings waiting to be confirmed: pending bookings and tentative holds, when each hold ends, the arrival date and what is still owed, the soonest to end first.',
            'schema' => ['properties' => (object)[]],
            'perm' => ['bookings'], 'module' => ['bookings'], 'cache' => 60, 'handler' => 'rh_ai_t_booking_holds', 'step' => 'Checking bookings waiting to be confirmed',
        ],
        // Sync 2026-11-25 (payment reminders before arrival + arrivals to chase): the Dashboard item / Bookings filter's
        // own list (includes/arrivals-chase.php rh_arrivals_to_chase), never money worked out here.
        'arrivals_to_chase' => [
            'description' => 'Arrivals with a balance to chase ("who still owes before arrival"): confirmed groups arriving after today within the largest "Payment reminders before arrival" day, still owing, urgent ones first - the same list as the Dashboard item, the Bookings filter and the daily staff email. Balance = the whole group\'s balance (all its confirmed rooms together). Also the reminder settings: the days (default 30, 15, 4), whether the reminders and the master switch are on, and how many CC addresses get a copy.',
            'schema' => ['properties' => (object)[]],
            'perm' => ['bookings'], 'module' => ['bookings'], 'cache' => 60, 'handler' => 'rh_ai_t_arrivals_to_chase', 'step' => 'Checking arrivals with a balance to chase',
        ],
        'blocked_dates' => [
            'description' => 'Dates closed for sale (the Blocked Dates screen): a whole room type, all rooms or one room, with the type of block and the note, from a date (default today) for a number of days.',
            'schema' => ['properties' => ['from' => $date, 'days' => $days, 'room_type' => ['type' => 'string', 'maxLength' => 80, 'description' => 'Optional room type name']]],
            'perm' => ['blocked_dates', 'calendar'], 'module' => ['bookings'], 'cache' => 60, 'handler' => 'rh_ai_t_blocked_dates', 'step' => 'Checking blocked dates',
        ],
        // Owner fault 2026-10-29: "How many staff were active today" - staff activity from the activity log and sign-ins.
        // Who may see it: the people who see who is online (administrators and managers) AND hold a screen that shows
        // staff activity (System Logs, or the last activity column on User Management).
        'staff_activity' => [
            'description' => 'Which staff were active on a day or over a period (default today): each person with the number of logged actions, first and last activity, and who was signed in; or what one staff member did (staff = a name). From the activity log and sign-ins.',
            'schema' => ['properties' => ['from' => $date, 'to' => $date, 'staff' => ['type' => 'string', 'maxLength' => 80, 'description' => 'One staff member (a name or token)']]],
            'perm' => ['system_logs', 'user_management'], 'module' => [], 'gate' => 'rh_ai_gate_presence', 'cache' => 30, 'handler' => 'rh_ai_t_staff_activity', 'step' => 'Checking staff activity',
        ],
    ];
}

/**
 * Settings changes from the activity log ('setting_change' rows, includes/settings-change-log.php), newest first,
 * for the desk's local answer only (rh_ai_desk_local, behind System Logs' own permission). Deliberately NOT a tool the
 * model can call: the hard limits allow no tool about settings (rh_ai_hard_limit_problems); it stays read only.
 * optionally for one setting (every word of $a['setting'] in its label or key) and a period. Old / new exactly as
 * stored: a secret was stored as "(hidden)" and is never looked up or shown. The total checked and the log's first
 * day come along, so "none" always has a checked total behind it. Read only.
 */
function rh_ai_t_settings_changes(PDO $db, array $user, array $a): array
{
    if (!function_exists('rh_settings_log_parse')) {
        $lib = dirname(__DIR__) . '/settings-change-log.php';
        if (is_file($lib)) {
            require_once $lib;
        }
    }
    if (!function_exists('rh_settings_log_parse')) {
        return ['error' => 'The settings change log is not installed here.'];
    }
    $from = (string)($a['from'] ?? '');
    $to = (string)($a['to'] ?? '');
    if ($from !== '' && $to !== '' && $to < $from) {
        [$from, $to] = [$to, $from];
    }
    $want = trim((string)preg_replace('/^(?:the|a|our)\s+|\s+settings?$/u', '', mb_strtolower(trim((string)($a['setting'] ?? '')))));
    $words = array_values(array_filter(preg_split('/[\s_\-]+/u', $want) ?: [], static fn($w) => mb_strlen($w) >= 2));
    $cap = 500;
    try {
        $first = $db->query("SELECT MIN(created_at) FROM admin_activity_log WHERE action = 'setting_change'")->fetchColumn();
        $st = $db->prepare("SELECT l.username, l.details, l.created_at, u.full_name FROM admin_activity_log l LEFT JOIN admin_users u ON u.id = l.user_id
                            WHERE l.action = 'setting_change' AND l.created_at >= ? AND l.created_at < ? ORDER BY l.created_at DESC, l.id DESC LIMIT " . $cap);
        $st->execute([$from !== '' ? $from : '1970-01-01', $to !== '' ? date('Y-m-d', strtotime($to . ' +1 day')) : '2999-01-01']);
        $raw = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return ['error' => 'The settings changes could not be read just now. Open System Logs to see them.', 'link' => 'system-logs.php', 'link_label' => 'Open System Logs'];
    }
    $rows = [];
    $checked = 0;
    $found = 0;
    foreach ($raw as $r) {
        $p = rh_settings_log_parse((string)$r['details']);
        if ($p === null) {
            continue;
        }
        $checked++;
        $hay = mb_strtolower($p['label'] . ' ' . str_replace('_', ' ', $p['key']));
        foreach ($words as $w) {
            if (mb_strpos($hay, $w) === false) {
                continue 2;
            }
        }
        $found++;
        if (count($rows) < RH_AI_TOOL_ROWS) {
            $who = trim((string)($r['full_name'] ?? '')) !== '' ? (string)$r['full_name'] : (string)$r['username'];
            $rows[] = ['at' => substr((string)$r['created_at'], 0, 16), 'staff_name' => $who !== '' ? $who : 'unknown', 'page' => rh_settings_log_page_name($p['page']),
                'setting' => $p['label'], 'old' => $p['hidden'] ? '(hidden)' : $p['old'], 'new' => $p['hidden'] ? '(hidden)' : $p['new'], 'hidden' => $p['hidden']];
        }
    }
    return ['from' => $from !== '' ? $from : null, 'to' => $to !== '' ? $to : null, 'setting_asked' => $want !== '' ? $want : null,
        'changes_found' => $found, 'changes_checked' => $checked, 'checked_all' => count($raw) < $cap,
        'log_starts' => $first ? substr((string)$first, 0, 10) : null, 'changes' => $rows,
        'values_mean' => 'old and new exactly as the log stored them; "(hidden)" = a password, key or token, never shown; a bank account number keeps its last 4 digits only',
        'link' => 'system-logs.php#log-settings', 'link_label' => 'Open System Logs'];
}

/**
 * "Who changed the tourism levy setting", "when was the currency setting changed", "who changed the settings today",
 * "settings changes this week": ['setting', 'from', 'to', 'when'] or null. The word "setting(s)" is required, so a
 * booking question ("who changed the dates") stays with the booking history.
 */
function rh_ai_desk_settings_intent(string $l): ?array
{
    $l = trim($l, " ?.!");
    if (!preg_match('/\bsettings?\b/u', $l)) {
        return null;
    }
    // 2026-11-14 live check: "who changed the VAT setting, and when?", "who and when changed ...", "... and when was it done"
    $l = trim((string)preg_replace('/\s*[,;]?\s*(?:and|&)\s+when(?:\s+(?:was (?:it|that)|did (?:it|that|they)|did (?:it|that) happen)(?:\s+(?:done|changed|happen))?)?$/u', '', $l), " ,?.!");
    $l = (string)preg_replace('/^who\s+(?:and|&)\s+when\s+/u', 'who ', $l);
    $p = rh_ai_period_parse($l);
    $bare = $p !== null ? trim((string)preg_replace('/^(?:(?:in|over|during|for|from|on)\s+)?(?:the\s+)?/u', '', trim($p['match']))) : '';
    if ($p !== null && $bare !== '' && preg_match('/\s+' . preg_quote($bare, '/') . '$/u', $l)) {
        $l = trim((string)preg_replace('/(?:\s+(?:in|over|during|for|from|on|the))*\s+' . preg_quote($bare, '/') . '$/u', '', $l));
    } else {
        $p = null;
    }
    $chg = '(?:changed|edited|updated|altered|set|modified|turned (?:on|off)|switched (?:on|off))';
    $what = null;
    if (preg_match('/^(?:who|when)(?: has| had| last)?\s+' . $chg . '\s+(?:the\s+)?settings?(?:\s+(?:for|of|called|named)\s+(?<w>.+))?$/u', $l, $m)) {
        $what = trim((string)($m['w'] ?? ''));
    } elseif (preg_match('/^(?:who|when)(?: has| had| last)?\s+' . $chg . '\s+(?:the\s+|our\s+)?(?<w>.+?)\s+settings?$/u', $l, $m)) {
        $what = trim($m['w']);
    } elseif (preg_match('/^when (?:was|were|did|has|have) (?:the\s+|our\s+)?(?<w>.+?)\s+settings? (?:last\s+)?(?:get\s+|been\s+)?' . $chg . '$/u', $l, $m)) {
        $what = trim($m['w']);
    } elseif (preg_match('/^(?:what|which|any) settings? (?:were|was|have been|has been|got)?\s*' . $chg . '$/u', $l)
        || preg_match('/^(?:the\s+)?settings? (?:changes?|change log|history)$/u', $l)
        || preg_match('/^(?:show|list)(?: me)? (?:the\s+)?settings? changes?$/u', $l)) {
        $what = '';
    }
    if ($what === null) {
        return null;
    }
    $today = rh_ai_today();
    return ['setting' => $what, 'from' => $p !== null ? $p['from'] : '', 'to' => $p !== null ? min($p['to'], $today) : '', 'when' => $p !== null ? $p['label'] : ''];
}

/** May this person read the settings change log here: the staff activity lookup (its permission, module, gate) and System Logs. */
function rh_ai_settings_changes_allowed(array $user): bool
{
    return rh_ai_tool_allowed($user, 'staff_activity') && rh_ai_has_perm((int)($user['id'] ?? 0), 'system_logs');
}

/** The settings-changes answer in plain words (de-identified result: names are tokens). */
function rh_ai_desk_settings_text(array $r, string $when = ''): string
{
    if (!empty($r['error'])) {
        return (string)$r['error'];
    }
    $what = (string)($r['setting_asked'] ?? '');
    $span = $when !== '' ? ' ' . $when : '';
    $found = (int)($r['changes_found'] ?? 0);
    $checked = (int)($r['changes_checked'] ?? 0);
    $start = (string)($r['log_starts'] ?? '');
    $since = $start !== '' ? 'the log starts on ' . date('D j M Y', (int)strtotime($start)) : 'nothing has been logged yet';
    if ($found === 0) {
        return 'No change to ' . ($what !== '' ? 'a setting matching "' . $what . '"' : 'any setting') . ' is logged' . $span . ' (checked ' . $checked . ' setting change' . ($checked === 1 ? '' : 's')
            . (empty($r['checked_all']) ? ', the latest only' : '') . '; ' . $since . ', so older changes are not in it).';
    }
    $val = static fn(string $v): string => $v === '' ? '(blank)' : $v;
    $lines = [];
    foreach ((array)$r['changes'] as $x) {
        $lines[] = date('D j M Y, H:i', (int)strtotime((string)$x['at'])) . ' · ' . $x['staff_name'] . ' · ' . $x['page'] . ' · **' . $x['setting'] . '**: '
            . (!empty($x['hidden']) ? 'changed (value hidden)' : $val((string)$x['old']) . ' -> ' . $val((string)$x['new']));
    }
    $head = $what !== '' ? '**Changes to settings matching "' . $what . '"' . $span . ': ' . $found . '**, newest first' : '**Settings changes' . $span . ': ' . $found . '**, newest first';
    $more = $found > count($lines) ? "\n(" . count($lines) . ' of ' . $found . ' shown - System Logs > Settings changes has them all)' : '';
    return $head . ' (' . $since . '; secrets are stored hidden and stay hidden):' . rh_ai_local_lines($lines) . $more;
}

/** Screens that write 'value_change' rows (admin/includes/value-change-log.php callers) => the name staff see. */
function rh_ai_value_change_screens(): array
{
    return ['menu-management.php' => 'Menu', 'stock-count.php' => 'Stock Count', 'purchase-orders.php' => 'Receiving', 'stock-recipes.php' => 'Recipes'];
}

/**
 * Price & value changes from the activity log ('value_change' rows, admin/includes/value-change-log.php: Menu grid prices,
 * opening count unit costs, receiving prices, recipe amounts), newest first, for the desk's local answer only (behind
 * System Logs' own permission, as rh_ai_t_settings_changes; never a model tool). $a: 'item' (every word in the item or
 * field), 'area' ('' | price | cost | delivery | recipe), 'from', 'to'. The total checked and the log's first day come
 * along, so "none" always has a checked total behind it. Read only (sync 2026-12-01).
 */
function rh_ai_t_value_changes(PDO $db, array $user, array $a): array
{
    if (!function_exists('rh_value_log_parse')) {
        $lib = dirname(__DIR__, 2) . '/admin/includes/value-change-log.php';
        if (is_file($lib)) {
            require_once $lib;
        }
    }
    if (!function_exists('rh_value_log_parse')) {
        return ['error' => 'The price & value change log is not installed here.'];
    }
    $from = (string)($a['from'] ?? '');
    $to = (string)($a['to'] ?? '');
    if ($from !== '' && $to !== '' && $to < $from) {
        [$from, $to] = [$to, $from];
    }
    $area = (string)($a['area'] ?? '');
    $want = trim((string)preg_replace('/^(?:the|a|an|our)\s+/u', '', mb_strtolower(trim((string)($a['item'] ?? '')))));
    $words = array_values(array_filter(preg_split('/[\s_\-]+/u', $want) ?: [], static fn($w) => mb_strlen($w) >= 2 && !in_array($w, ['of', 'for', 'the', 'on', 'in'], true)));
    $screens = rh_ai_value_change_screens();
    $cap = 500;
    try {
        $first = $db->query("SELECT MIN(created_at) FROM admin_activity_log WHERE action = 'value_change'")->fetchColumn();
        $st = $db->prepare("SELECT l.username, l.details, l.created_at, u.full_name FROM admin_activity_log l LEFT JOIN admin_users u ON u.id = l.user_id
                            WHERE l.action = 'value_change' AND l.created_at >= ? AND l.created_at < ? ORDER BY l.created_at DESC, l.id DESC LIMIT " . $cap);
        $st->execute([$from !== '' ? $from : '1970-01-01', $to !== '' ? date('Y-m-d', strtotime($to . ' +1 day')) : '2999-01-01']);
        $raw = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return ['error' => 'The price & value changes could not be read just now. Open System Logs > Staff activity to see them.', 'link' => 'system-logs.php', 'link_label' => 'Open System Logs'];
    }
    $rows = [];
    $checked = 0;
    $found = 0;
    foreach ($raw as $r) {
        $p = rh_value_log_parse((string)$r['details']);
        if ($p === null) {
            continue;
        }
        $checked++;
        $field = mb_strtolower($p['field']);
        if (($area === 'recipe' && $p['page'] !== 'stock-recipes.php') || ($area === 'delivery' && $p['page'] !== 'purchase-orders.php')
            || ($area === 'cost' && $p['page'] !== 'stock-count.php') || ($area === 'price' && mb_strpos($field, 'price') === false)
            || ($area === 'menu' && ($p['page'] !== 'menu-management.php' || mb_strpos($field, 'price') === false))) {
            continue;
        }
        $hay = mb_strtolower($p['item'] . ' ' . $p['field']);
        foreach ($words as $w) {
            if (mb_strpos($hay, $w) === false) {
                continue 2;
            }
        }
        $found++;
        if (count($rows) < RH_AI_TOOL_ROWS) {
            $who = trim((string)($r['full_name'] ?? '')) !== '' ? (string)$r['full_name'] : (string)$r['username'];
            $rows[] = ['at' => substr((string)$r['created_at'], 0, 16), 'staff_name' => $who !== '' ? $who : 'unknown', 'screen' => $screens[$p['page']] ?? $p['page'],
                'change' => rh_value_log_sentence((string)$r['details'])];
        }
    }
    return ['from' => $from !== '' ? $from : null, 'to' => $to !== '' ? $to : null, 'item_asked' => $want !== '' ? $want : null, 'area' => $area,
        'changes_found' => $found, 'changes_checked' => $checked, 'checked_all' => count($raw) < $cap,
        'log_starts' => $first ? substr((string)$first, 0, 10) : null, 'changes' => $rows,
        'log_holds' => 'Menu grid prices, opening count unit costs (Stock Count), receiving prices (purchase orders) and recipe amounts',
        'link' => 'system-logs.php', 'link_label' => 'Open System Logs'];
}

/**
 * PURE. "Who changed the price of chicken curry", "who changed the opening cost", "who changed the delivery price",
 * "who changed the chips recipe", "when was the price of chips changed", "price changes today": ['item', 'area', 'from',
 * 'to', 'when'] or null. A booking, room, rate or setting question is never one (booking History / settings log).
 */
function rh_ai_desk_values_intent(string $l): ?array
{
    $l = trim(mb_strtolower($l), " ?.!");
    if (!preg_match('/\b(?:prices?|costs?|recipes?|value changes?)\b/u', $l)
        || preg_match('/\b(?:bookings?|reservations?|stays?|guests?|rooms?|rates?|settings?|levy|vat|tax|deposits?|balance|invoices?|payments?|discounts?|deals?)\b/u', $l)) {
        return null;
    }
    $l = trim((string)preg_replace('/\s*[,;]?\s*(?:and|&)\s+when(?:\s+(?:was (?:it|that)|did (?:it|that|they)|did (?:it|that) happen)(?:\s+(?:done|changed|happen))?)?$/u', '', $l), " ,?.!");
    $l = (string)preg_replace('/^who\s+(?:and|&)\s+when\s+/u', 'who ', $l);
    $p = rh_ai_period_parse($l);
    $bare = $p !== null ? trim((string)preg_replace('/^(?:(?:in|over|during|for|from|on)\s+)?(?:the\s+)?/u', '', trim($p['match']))) : '';
    if ($p !== null && $bare !== '' && preg_match('/\s+' . preg_quote($bare, '/') . '$/u', $l)) {
        $l = trim((string)preg_replace('/(?:\s+(?:in|over|during|for|from|on|the))*\s+' . preg_quote($bare, '/') . '$/u', '', $l));
    } else {
        $p = null;
    }
    $chg = '(?:changed|edited|updated|altered|set|modified|raised|lowered|increased|reduced|put up)';
    $ar = '(?<area>menu prices?|selling prices?|delivery prices?|receiving prices?|invoice prices?|supplier prices?|purchase prices?|opening (?:count )?(?:unit )?costs?|unit costs?|costs?|prices?|recipes?)';
    $item = null;
    $area = '';
    if (preg_match('/^(?:who|when)(?: has| had| last)?\s+' . $chg . '\s+(?:the\s+)?' . $ar . '(?:\s+(?:of|for|on)\s+(?:the\s+)?(?<item>.+))?$/u', $l, $m)
        || preg_match('/^(?:who|when)(?: has| had| last)?\s+' . $chg . '\s+(?:the\s+|our\s+)?(?<item>.+?)(?:\'s)?\s+' . $ar . '$/u', $l, $m)
        || preg_match('/^when (?:was|were|did|has|have) (?:the\s+)?' . $ar . '\s+(?:of|for|on)\s+(?:the\s+)?(?<item>.+?) (?:last\s+)?(?:get\s+|been\s+)?' . $chg . '$/u', $l, $m)
        || preg_match('/^when (?:was|were|did|has|have) (?:the\s+|our\s+)?(?<item>.+?)(?:\'s)?\s+' . $ar . ' (?:last\s+)?(?:get\s+|been\s+)?' . $chg . '$/u', $l, $m)) {
        $item = trim((string)($m['item'] ?? ''));
        $area = (string)$m['area'];
    } elseif (preg_match('/^(?:show |list |see )?(?:me )?(?:the |all )?(?<area>price (?:and|&) value|price|value|recipe|cost)\s+changes$/u', $l, $m)
        || preg_match('/^(?:what|which|any) (?<area>prices?|recipes?|costs?) (?:were|was|have been|has been|got)?\s*' . $chg . '$/u', $l, $m)) {
        $item = '';
        $area = (string)$m['area'];
    }
    if ($item === null || mb_strlen($item) > 60 || preg_match('/\b(?:it|this|that|them|they)\b/u', $item)) {
        return null;
    }
    // "When were the menu prices last changed", "who changed the menu prices" (later-review fix 2026-12-01): the Menu
    // screen's own price changes, not an item called "menu"
    if (preg_match('/^prices?$/u', $area) && preg_match('/^(?:the\s+)?(?:menu|menu items?|food and drinks?|food & drinks?)$/u', $item)) {
        $item = '';
        $area = 'menu prices';
    }
    if (preg_match('/^menu prices?$/u', $area)) {
        $today = rh_ai_today();
        return ['item' => $item, 'area' => 'menu', 'from' => $p !== null ? $p['from'] : '', 'to' => $p !== null ? min($p['to'], $today) : '', 'when' => $p !== null ? $p['label'] : ''];
    }
    $kind = preg_match('/recipe/u', $area) ? 'recipe' : (preg_match('/delivery|receiving|invoice|supplier|purchase/u', $area) ? 'delivery'
        : (preg_match('/cost/u', $area) ? 'cost' : (preg_match('/^price|menu|selling/u', $area) && strpos($area, 'value') === false ? 'price' : '')));
    $today = rh_ai_today();
    return ['item' => $item, 'area' => $kind, 'from' => $p !== null ? $p['from'] : '', 'to' => $p !== null ? min($p['to'], $today) : '', 'when' => $p !== null ? $p['label'] : ''];
}

/** The price & value changes answer in plain words (de-identified result: names are tokens). */
function rh_ai_desk_values_text(array $r, string $when = ''): string
{
    if (!empty($r['error'])) {
        return (string)$r['error'];
    }
    $what = (string)($r['item_asked'] ?? '');
    $kind = ['recipe' => 'recipe amount', 'delivery' => 'receiving price', 'cost' => 'opening count cost', 'price' => 'price', 'menu' => 'menu price'][(string)($r['area'] ?? '')] ?? 'price or value';
    $span = $when !== '' ? ' ' . $when : '';
    $found = (int)($r['changes_found'] ?? 0);
    $checked = (int)($r['changes_checked'] ?? 0);
    $start = (string)($r['log_starts'] ?? '');
    $since = $start !== '' ? 'the log starts on ' . date('D j M Y', (int)strtotime($start)) : 'nothing has been logged yet';
    $holds = 'It holds ' . (string)($r['log_holds'] ?? 'price and value changes') . '; a change made elsewhere is not in it.';
    if ($found === 0) {
        return 'No ' . $kind . ' change' . ($what !== '' ? ' matching "' . $what . '"' : '') . ' is logged' . $span . ' (checked ' . $checked . ' price & value change' . ($checked === 1 ? '' : 's')
            . (empty($r['checked_all']) ? ', the latest only' : '') . '; ' . $since . ', so older changes are not in it). ' . $holds;
    }
    $lines = [];
    foreach ((array)$r['changes'] as $x) {
        $lines[] = date('D j M Y, H:i', (int)strtotime((string)$x['at'])) . ' · ' . $x['staff_name'] . ' · ' . $x['screen'] . ' · ' . $x['change'];
    }
    $head = '**' . ucfirst($kind) . ' changes' . ($what !== '' ? ' matching "' . $what . '"' : '') . $span . ': ' . $found . '**, newest first';
    $more = $found > count($lines) ? "\n(" . count($lines) . ' of ' . $found . ' shown - System Logs > Staff activity > Price & value changes has them all)' : '';
    return $head . ' (' . $since . '):' . rh_ai_local_lines($lines) . $more . "\n\n" . $holds;
}

/**
 * Staff active between two dates: distinct people in admin_activity_log (every sign-in, change and Assistant card writes
 * a row) plus admin_presence (seen in the portal in that time, even with nothing logged). Counts, first / last activity,
 * role. One person (staff): their logged actions, newest first. The total of staff accounts comes along, so a "none"
 * always has a checked total behind it.
 */
function rh_ai_t_staff_activity(PDO $db, array $user, array $a): array
{
    $from = (string)($a['from'] ?? '') !== '' ? (string)$a['from'] : rh_ai_today();
    $to = (string)($a['to'] ?? '') !== '' ? (string)$a['to'] : $from;
    if ($to < $from) {
        [$from, $to] = [$to, $from];
    }
    $toEx = date('Y-m-d', strtotime($to . ' +1 day'));
    $accounts = (int)$db->query("SELECT COUNT(*) FROM admin_users WHERE is_active = 1")->fetchColumn();
    $people = [];
    try {
        // 2026-11-14: one Settings save writes a 'setting_change' row per setting changed (on top of its 'page_action'
        // save), so those rows are counted apart (settings_changed) and never inflate the logged actions. Sync 2026-12-01:
        // the same for 'value_change' rows (admin/includes/value-change-log.php: one row per price / value a grid save
        // changed, Staff activity "Price & value changes"), counted apart as values_changed.
        $st = $db->prepare("SELECT user_id, SUM(action NOT IN ('setting_change', 'value_change')) AS n, SUM(action = 'page_action') AS saves, SUM(action = 'setting_change') AS sc, SUM(action = 'value_change') AS vc, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM admin_activity_log WHERE created_at >= ? AND created_at < ? AND user_id > 0 GROUP BY user_id");
        $st->execute([$from, $toEx]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $people[(int)$r['user_id']] = ['actions' => (int)$r['n'], 'saves' => (int)$r['saves'], 'settings_changed' => (int)$r['sc'], 'values_changed' => (int)$r['vc'], 'first' => (string)$r['first_at'], 'last' => (string)$r['last_at'], 'seen' => '', 'signed_in' => ''];
        }
    } catch (Throwable $e) {
        // no activity log: sign-ins below still count
    }
    try {
        // Owner fault 2026-10-29: a person counted as active with "0 logged actions" and no reason. The sign-in that made
        // them active is kept (the portal session's start, when it falls in the period), so the answer can say so.
        $st = $db->prepare("SELECT user_id, last_seen_at, session_started_at FROM admin_presence WHERE last_seen_at >= ? AND last_seen_at < ?");
        $st->execute([$from, $toEx]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int)$r['user_id'];
            $people[$id] = $people[$id] ?? ['actions' => 0, 'first' => '', 'last' => '', 'seen' => '', 'signed_in' => ''];
            $people[$id]['seen'] = (string)$r['last_seen_at'];
            $si = (string)($r['session_started_at'] ?? '');
            $people[$id]['signed_in'] = $si !== '' && $si >= $from && $si < $toEx ? $si : '';
        }
    } catch (Throwable $e) {
        // no presence table on this install
    }
    $names = [];
    if ($people) {
        $ids = array_keys($people);
        $st = $db->prepare("SELECT id, full_name, username, role FROM admin_users WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $names[(int)$u['id']] = ['name' => trim((string)$u['full_name']) !== '' ? (string)$u['full_name'] : (string)$u['username'], 'role' => (string)$u['role']];
        }
    }
    $roles = function_exists('getAllRoles') ? getAllRoles() : [];
    $roleLabel = static fn(string $r): string => (string)($roles[$r]['label'] ?? $r);
    $want = trim((string)($a['staff'] ?? ''));
    if ($want !== '') {
        $hit = null;
        foreach ($names as $id => $n) {
            if (mb_stripos($n['name'], $want) !== false) {
                $hit = $id;
            }
        }
        if ($hit === null) {
            $st = $db->prepare("SELECT id, full_name FROM admin_users WHERE full_name LIKE ? ORDER BY is_active DESC, id LIMIT 1");
            $st->execute(['%' . rh_ai_like($want) . '%']);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row && empty($a['_close'])) {
                $p = rh_ai_fuzzy_from_table($db, $want, 'admin_users', 'full_name', '1=1', [], 'is_active DESC, id DESC');
                if ($p['clear'] !== null) {
                    return rh_ai_fuzzy_note($want, $p['clear'], [], 'staff_name') + rh_ai_t_staff_activity($db, $user, ['staff' => $p['clear'], '_close' => 1] + $a);
                }
                return ['from' => $from, 'to' => $to, 'staff_name' => $want, 'found' => 'no staff account has that name'] + rh_ai_fuzzy_note($want, null, $p['options'], 'staff_name');
            }
            if (!$row) {
                return ['from' => $from, 'to' => $to, 'staff_name' => $want, 'found' => 'no staff account has that name'];
            }
            return ['from' => $from, 'to' => $to, 'staff_name' => (string)$row['full_name'], 'active' => 'no', 'actions' => 0];
        }
        $acts = [];
        $keep = rh_ai_num('ai_history_rows');
        $screens = rh_ai_has_perm((int)($user['id'] ?? 0), 'system_logs'); // screen names stay with System Logs, as on that screen
        try {
            // 2026-11-07: every staff save now also writes a 'page_action' row (page + action code words only). They read
            // through the System Logs wording ("Checked a guest in (Bookings)"), and repeats in a row fold into one
            // entry with a count, so a busy run of saves does not push the named events out of the list.
            $st = $db->prepare("SELECT action, details, created_at FROM admin_activity_log WHERE user_id = ? AND created_at >= ? AND created_at < ? AND action NOT IN ('setting_change', 'value_change') ORDER BY created_at DESC, id DESC LIMIT " . ($keep * 4));
            $st->execute([$hit, $from, $toEx]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $full = true;
            foreach ($rows as $r) {
                $what = rh_ai_staff_event_text((string)$r['action'], $screens ? (string)($r['details'] ?? '') : '');
                $last = count($acts) - 1;
                if ($last >= 0 && $acts[$last]['what'] === $what) {
                    $acts[$last]['times'] = ($acts[$last]['times'] ?? 1) + 1;
                    $acts[$last]['first_at'] = substr((string)$r['created_at'], 0, 16);
                    continue;
                }
                if (count($acts) >= $keep) {
                    $full = false;
                    break;
                }
                $acts[] = ['at' => substr((string)$r['created_at'], 0, 16), 'what' => $what];
            }
            // The read window ended inside a run of repeats: its count is a lower bound and its start is not known
            if ($full && count($rows) >= $keep * 4 && $acts && isset($acts[count($acts) - 1]['times'])) {
                $acts[count($acts) - 1]['times_at_least'] = true;
                unset($acts[count($acts) - 1]['first_at']);
            }
        } catch (Throwable $e) {
        }
        $p = $people[$hit];
        // Sync 2026-12-06 (Liwonde 08c9687): one day asked about = that day's card on System Logs > Staff activity (busiest
        // hour, "Mostly on" screens), from the page's own rh_sa_summary(); System Logs people only, as screen names are.
        $card = [];
        if ($screens && $from === $to) {
            try {
                rh_ai_staff_event_text('page_action', ''); // loads admin/includes/staff-activity-lib.php
                if (function_exists('rh_sa_summary') && function_exists('rh_sa_parse_filters')) {
                    foreach ((array)(rh_sa_summary($db, rh_sa_parse_filters(['user' => $hit, 'from' => $from, 'to' => $to]))['rows'] ?? []) as $sr) {
                        if ((int)$sr['uid'] !== $hit || (string)$sr['day'] !== $from) {
                            continue;
                        }
                        $busy = rh_sa_busiest_hour((array)$sr['hours']);
                        if ($busy !== null) {
                            $card['busiest_hour'] = sprintf('%02d:00-%02d:00', $busy[0], ($busy[0] + 1) % 24) . ' (' . (int)$busy[1] . ')';
                        }
                        $top = array_map(static fn($t) => $t[0] . ' (' . (int)$t[1] . ' save' . ((int)$t[1] === 1 ? '' : 's') . ')', (array)$sr['top_pages']);
                        if ($top) {
                            $card['mostly_on'] = $top;
                        }
                    }
                }
            } catch (Throwable $e) {
                $card = [];
            }
            if ($card) {
                $card['means'] = 'as on that day\'s card in System Logs > Staff activity > Each person, each day: the busiest hour of the actions counted on the card, and the screens with the most saves';
            }
        }
        return ['from' => $from, 'to' => $to, 'staff_name' => $names[$hit]['name'], 'role' => $roleLabel($names[$hit]['role']), 'active' => 'yes'] + ($card ? ['day_card' => $card] : []) + [
            'actions' => $p['actions'], 'screen_saves' => $p['saves'] ?? 0, 'signed_in' => $p['signed_in'] !== '' ? substr($p['signed_in'], 0, 16) : null, 'last_seen' => substr(max($p['seen'], $p['last']), 0, 16)]
            + (($p['settings_changed'] ?? 0) > 0 ? ['settings_changed' => (int)$p['settings_changed'], 'settings_changed_means' => 'settings this person changed (not counted in actions); System Logs > Settings changes shows which, when, old and new'] : [])
            + (($p['values_changed'] ?? 0) > 0 ? ['values_changed' => (int)$p['values_changed'], 'values_changed_means' => 'prices and values this person changed (menu prices, opening count costs, delivery prices, recipe amounts; not counted in actions); System Logs > Staff activity > Price & value changes shows which, when, old and new'] : []) + [
            'latest_actions' => $acts ?: 'none logged (seen in the portal only)',
            'actions_mean' => 'every logged entry: sign-ins, each save on a screen (screen_saves) and named changes, so one save can appear twice'];
    }
    // "N of M staff accounts": M counts every account that could be among the N - the active accounts plus any account
    // switched off since that was active in the period (fault: "4 of 3 staff accounts").
    if ($people) {
        $ids = array_keys($people);
        $st = $db->prepare("SELECT COUNT(*) FROM admin_users WHERE is_active = 1 OR id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute($ids);
        $accounts = (int)$st->fetchColumn();
    }
    $list = [];
    foreach ($people as $id => $p) {
        $list[] = ['staff_name' => $names[$id]['name'] ?? ('user #' . $id), 'role' => $roleLabel((string)($names[$id]['role'] ?? '')),
            'actions' => $p['actions'], 'screen_saves' => $p['saves'] ?? 0, 'active_because' => $p['actions'] > 0 ? 'logged actions' : 'signed in to the portal, nothing logged',
            'signed_in' => $p['signed_in'] !== '' ? substr($p['signed_in'], 0, 16) : null,
            'first' => $p['first'] !== '' ? substr($p['first'], 0, 16) : null, 'last_seen' => substr(max($p['last'], $p['seen']), 0, 16)];
    }
    usort($list, static fn($x, $y) => strcmp((string)$y['last_seen'], (string)$x['last_seen']));
    $withActions = count(array_filter($list, static fn($x) => $x['actions'] > 0));
    $link = function_exists('rhCanOpenPage') && rhCanOpenPage((int)$user['id'], 'system-logs.php') ? ['system-logs.php', 'Open System Logs'] : ['user-management.php', 'Open User Management'];
    return ['from' => $from, 'to' => $to, 'active_staff' => count($list), 'staff_accounts' => $accounts, 'with_logged_actions' => $withActions, 'signed_in_only' => count($list) - $withActions,
        'staff' => $list ? array_slice($list, 0, RH_AI_TOOL_ROWS) : 'none',
        'counted_from' => 'people with logged actions in the activity log, plus people who signed in to the portal with nothing logged',
        'actions_mean' => 'every logged entry: sign-ins, each save on a screen (screen_saves) and named changes, so one save can appear twice', 'link' => $link[0], 'link_label' => $link[1]];
}

/**
 * "How many staff were active today", "who logged in this week", "staff activity yesterday", "what did Mphatso do today":
 * ['from','to','when','staff'] or null. $l: lower case (typos already read).
 */
function rh_ai_desk_staff_intent(string $l): ?array
{
    $l = trim($l, " ?.!");
    // The period comes off the end first (any period the shared reader knows: "in the last 2 weeks", "yesterday" ...)
    $p = rh_ai_period_parse($l);
    $bare = $p !== null ? trim((string)preg_replace('/^(?:(?:in|over|during|for|from|on)\s+)?(?:the\s+)?/u', '', trim($p['match']))) : '';
    if ($p !== null && $bare !== '' && preg_match('/\s+' . preg_quote($bare, '/') . '$/u', $l)) {
        $l = trim((string)preg_replace('/\s+' . preg_quote($bare, '/') . '$/u', '', $l));
        if (!preg_match('/\b(?:logged|signed|log|sign|checked)\s+in$/u', $l)) {
            $l = trim((string)preg_replace('/(?:\s+(?:in|over|during|for|from|on|the))+$/u', '', $l)); // "active in the" -> "active"
        }
    } else {
        $p = null;
    }
    $staff = '(?:staff|staff members?|employees?|workers?|colleagues?|people|team members?|users?)';
    $who = null;
    $top = null;
    if (preg_match('/^what (?:did|has) (?<who>\p{L}[\p{L}\'\- ]{1,40}?) (?:done|do)$/u', $l, $g)) {
        $who = trim($g['who']);
        if (preg_match('/^(they|he|she|we|you|i|it|the guest|the guests|the system|the hotel)$/u', $who)) {
            return null;
        }
    } elseif (preg_match('/^(?:who (?:are|were|is|was) )?(?:the )?(?:top|most active|busiest)(?:\s+(\d{1,2}|one|two|three|four|five|six|seven|eight|nine|ten))?(?:\s+most)?(?:\s+active)?\s+(' . $staff . ')$/u', $l, $g)) {
        // "Who are the top 3 active staff" (owner chat 2026-10-29): ranked by logged actions, the period said plainly
        $n = (string)($g[1] ?? '');
        $top = $n === '' ? (preg_match('/^(?:who (?:is|was) )?(?:the )?(?:most active|busiest) (?:staff member|employee|worker|user)$/u', $l) ? 1 : 0)
            : (is_numeric($n) ? (int)$n : (int)rh_ai_claim_word_value($n));
    } elseif (!preg_match('/^(?:how many|which|what|any)\s+' . $staff . '\s+(?:were|was|are|is|have been|has been)?\s*(?:active|on duty|working|logged (?:in|on)|signed (?:in|on)|online|in the (?:system|portal))$/u', $l)
        && !preg_match('/^who (?:was|were|has been|have been)?\s*(?:active|working|on duty|logged (?:in|on)|signed (?:in|on))$/u', $l)
        && !preg_match('/^(?:staff|team|user) (?:activity|logins?|sign.?ins?)$/u', $l)
        && !preg_match('/^(?:active|logged.in) ' . $staff . '$/u', $l)) {
        return null;
    }
    $today = rh_ai_today();
    $from = $p !== null ? $p['from'] : $today;
    $to = $p !== null ? min($p['to'], $today) : $today; // staff activity is never in the future
    if ($to < $from) {
        $to = $from;
    }
    return ['from' => $from, 'to' => $to, 'when' => $p !== null ? $p['label'] : 'today', 'staff' => $who ?? '', 'top' => $top];
}

/** One staff line: what made them active (logged actions, or a sign-in with nothing logged) and when last seen. */
function rh_ai_desk_staff_line(array $x, bool $days): string
{
    $at = static fn($v) => date($days ? 'D j M, H:i' : 'H:i', (int)strtotime((string)$v));
    $n = (int)$x['actions'];
    $sv = (int)($x['screen_saves'] ?? 0);
    $why = $n > 0 ? $n . ' logged action' . ($n === 1 ? '' : 's') . ($sv > 0 ? ' (' . $sv . ' of them saves on a screen)' : '') . (!empty($x['signed_in']) ? ' · signed in ' . $at($x['signed_in']) : '')
        : (!empty($x['signed_in']) ? 'signed in ' . $at($x['signed_in']) . ', nothing logged' : 'seen in the portal, nothing logged');
    return '**' . $x['staff_name'] . '**' . (($x['role'] ?? '') !== '' ? ' (' . $x['role'] . ')' : '') . ' · ' . $why . ' · last seen ' . date('D j M, H:i', (int)strtotime((string)$x['last_seen']));
}

/** How the people were counted, with the real numbers (so the explanation always agrees with the figures). */
function rh_ai_desk_staff_counted(array $r): string
{
    $rows = is_array($r['staff'] ?? null) ? $r['staff'] : [];
    $wa = (int)($r['with_logged_actions'] ?? count(array_filter($rows, static fn($x) => (int)$x['actions'] > 0)));
    $so = (int)($r['signed_in_only'] ?? max(0, (int)($r['active_staff'] ?? 0) - $wa));
    return "\n\nHow they were counted: " . $wa . ' with logged actions in the activity log, ' . $so . ' signed in to the portal with nothing logged.';
}

/** "Top N staff" for a period: ranked by logged actions, then the latest seen; fewer than N said plainly. */
function rh_ai_desk_staff_top_text(array $r, string $when, int $n): string
{
    $total = (int)($r['active_staff'] ?? 0);
    if (!isset($r['active_staff']) || $total === 0) {
        return rh_ai_desk_staff_text($r, $when);
    }
    $d = static fn($x) => date('D j M', (int)strtotime((string)$x));
    $span = $r['from'] === $r['to'] ? $when . ' (' . $d($r['from']) . ')' : $when . ' (' . $d($r['from']) . ' to ' . $d($r['to']) . ')';
    $rows = is_array($r['staff'] ?? null) ? $r['staff'] : [];
    usort($rows, static fn($x, $y) => [(int)$y['actions'], (string)$y['last_seen']] <=> [(int)$x['actions'], (string)$x['last_seen']]);
    $by = 'ranked by logged actions, then the latest seen';
    if ($n <= 0) {
        $head = '**Staff active ' . $span . '**, ' . $by . ':';
    } elseif ($total <= $n) {
        $head = $total === 1 ? 'Only 1 staff member was active ' . $span . ', so there is no top ' . $n . ' - here is that one (' . $by . '):'
            : 'Only ' . $total . ' staff were active ' . $span . ', so here are all ' . $total . ', ' . $by . ':';
    } else {
        $head = '**Top ' . $n . ' staff active ' . $span . '**, ' . $by . ':';
        $rows = array_slice($rows, 0, $n);
    }
    $days = $r['from'] !== $r['to'];
    return $head . rh_ai_local_lines(array_map(static fn($x) => rh_ai_desk_staff_line($x, $days), $rows)) . rh_ai_desk_staff_counted($r);
}

/** The staff-activity answer in plain words (de-identified result: names are tokens). */
function rh_ai_desk_staff_text(array $r, string $when): string
{
    $d = static fn($x) => strtotime((string)$x) ? date('D j M', strtotime((string)$x)) : (string)$x;
    $span = $r['from'] === $r['to'] ? $when . ' (' . $d($r['from']) . ')' : $when . ' (' . $d($r['from']) . ' to ' . $d($r['to']) . ')';
    if (isset($r['staff_name']) && !isset($r['active_staff'])) {
        if (isset($r['found'])) {
            $opts = array_values(array_filter(array_map(static fn($x) => is_array($x) ? (string)($x['staff_name'] ?? '') : (string)$x, is_array($r['close_matches'] ?? null) ? $r['close_matches'] : [])));
            return 'No staff account has that name.' . ($opts ? ' ' . rh_ai_did_you_mean($opts) : '');
        }
        if (($r['active'] ?? '') !== 'yes') {
            return '**' . $r['staff_name'] . '** has nothing logged ' . $span . ' and was not seen in the portal.';
        }
        $lines = [];
        foreach (is_array($r['latest_actions'] ?? null) ? $r['latest_actions'] : [] as $x) {
            $rep = (int)($x['times'] ?? 1) <= 1 ? '' : (!empty($x['times_at_least']) || empty($x['first_at']) ? ' (x' . (int)$x['times'] . ' or more)'
                : ' (x' . (int)$x['times'] . ', from ' . date($r['from'] !== $r['to'] ? 'D j M, H:i' : 'H:i', strtotime((string)$x['first_at'])) . ')');
            $lines[] = date('D j M, H:i', strtotime((string)$x['at'])) . ' · ' . $x['what'] . $rep;
        }
        $na = (int)$r['actions'];
        $sv = (int)($r['screen_saves'] ?? 0);
        $why = $na > 0 ? $na . ' logged action' . ($na === 1 ? '' : 's') . ($sv > 0 ? ' (' . $sv . ' of them saves on a screen)' : '') : (!empty($r['signed_in']) ? 'signed in ' . date('D j M, H:i', strtotime((string)$r['signed_in'])) . ', nothing logged' : 'seen in the portal, nothing logged');
        $sc = (int)($r['settings_changed'] ?? 0);
        $why .= $sc > 0 ? ', and changed ' . $sc . ' setting' . ($sc === 1 ? '' : 's') . ' (System Logs > Settings changes shows which)' : '';
        $vc = (int)($r['values_changed'] ?? 0);
        $why .= $vc > 0 ? ', and changed ' . $vc . ' price' . ($vc === 1 ? ' or value' : 's or values') . ' (System Logs > Staff activity > Price & value changes shows which)' : '';
        $dc = is_array($r['day_card'] ?? null) ? $r['day_card'] : [];
        $card = (isset($dc['busiest_hour']) ? 'Busiest hour ' . $dc['busiest_hour'] : '')
            . (!empty($dc['mostly_on']) ? (isset($dc['busiest_hour']) ? '; mostly on ' : 'Mostly on ') . implode(', ', (array)$dc['mostly_on']) : '');
        return '**' . $r['staff_name'] . '** (' . ($r['role'] ?? '') . ') ' . $span . ': ' . $why . ', last seen ' . date('D j M, H:i', strtotime((string)$r['last_seen'])) . '.'
            . ($card !== '' ? ' ' . $card . ' (as on their day card in System Logs > Staff activity).' : '')
            . ($lines ? rh_ai_local_lines($lines) : '');
    }
    $n = (int)($r['active_staff'] ?? 0);
    $acc = (int)($r['staff_accounts'] ?? 0);
    if ($n === 0) {
        return 'No staff activity is recorded ' . $span . ': nobody signed in or changed anything (checked against the activity log and sign-ins; ' . $acc . ' staff account' . ($acc === 1 ? '' : 's') . ' in the system).';
    }
    $days = $r['from'] !== $r['to'];
    $lines = array_map(static fn($x) => rh_ai_desk_staff_line($x, $days), is_array($r['staff'] ?? null) ? $r['staff'] : []);
    return '**Staff active ' . $span . ': ' . $n . '** of ' . $acc . ' staff account' . ($acc === 1 ? '' : 's') . '.' . rh_ai_local_lines($lines) . rh_ai_desk_staff_counted($r);
}

/** One booking row (live) by id or reference, with its room type and room. */
function rh_ai_desk_booking_row(PDO $db, array $a): ?array
{
    if (empty($a['booking_id']) && empty($a['reference'])) {
        return null;
    }
    $st = $db->prepare("SELECT b.id, b.booking_reference, b.guest_name, b.status, b.check_in_date, b.check_out_date, b.number_of_nights, b.created_at, r.name AS room_name, ir.room_number
                        FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id LEFT JOIN individual_rooms ir ON ir.id = b.individual_room_id
                        WHERE b.deleted_at IS NULL AND " . (!empty($a['booking_id']) ? 'b.id = ?' : 'b.booking_reference = ?') . " LIMIT 1");
    $st->execute([!empty($a['booking_id']) ? (int)$a['booking_id'] : (string)$a['reference']]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * One staff activity-log row in plain words, with the System Logs wording (admin/includes/staff-activity-lib.php, one
 * source): a 'page_action' row reads "Checked a guest in (Bookings)" / "Saved on Stock"; a named row reads "Signed in",
 * "Changed a staff member's permissions". Details of named rows are never passed on (they can hold free text); the
 * page_action details hold only a page file name and action code words.
 */
function rh_ai_staff_event_text(string $action, string $details): string
{
    if (!function_exists('rh_sa_page_action_text')) {
        $lib = dirname(__DIR__, 2) . '/admin/includes/staff-activity-lib.php';
        if (is_file($lib)) {
            require_once $lib;
        }
    }
    if (!function_exists('rh_sa_page_action_text')) {
        return $action === 'page_action' ? 'Saved on a screen' : rh_ai_desk_event_text($action);
    }
    return $action === 'page_action' ? rh_sa_page_action_text($details) : rh_sa_named_action_text($action, '');
}

/** "Status changed: pending -> confirmed" / "credit_note_issued" -> plain words. */
function rh_ai_desk_event_text(string $action): string
{
    $t = trim($action);
    if ($t !== '' && strpos($t, ' ') === false && strpos($t, '_') !== false) {
        $t = str_replace('_', ' ', $t);
    }
    return $t === '' ? 'Change' : mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1);
}

/**
 * How a booking was made, from what the system records (owner 2026-10-29: never guess). Order: the booking audit's
 * "created" row with a staff id (Create Booking writes it), the timeline's "create" entry (website, staff, another system,
 * the system), the audit note of an online booking; otherwise "not recorded" with the date it was entered. The first
 * confirmation by staff is added when the timeline has it.
 */
function rh_ai_booking_made(PDO $db, array $b): array
{
    $id = (int)$b['id'];
    $out = ['channel' => 'not recorded', 'how' => 'with no record of who made it', 'at' => (string)($b['created_at'] ?? '')];
    $au = null;
    $tl = null;
    try {
        $st = $db->prepare("SELECT performed_by, performed_by_name, note, performed_at FROM booking_audit_log WHERE booking_id = ? AND action = 'created' ORDER BY id LIMIT 1");
        $st->execute([$id]);
        $au = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        $au = null;
    }
    try {
        $st = $db->prepare("SELECT performed_by_type, performed_by_id, performed_by_name, created_at FROM booking_timeline_logs WHERE booking_id = ? AND action_type = 'create' ORDER BY id LIMIT 1");
        $st->execute([$id]);
        $tl = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        $tl = null;
    }
    $staffName = static function (?int $sid, string $name) use ($db): string {
        $name = trim($name);
        if ($name === '' && $sid) {
            $name = (string)(rh_ai_staff_names($db, [$sid])[$sid] ?? '');
        }
        return $name;
    };
    if ($au && (int)$au['performed_by'] > 0) {
        $out = ['channel' => 'staff', 'how' => 'by a staff member in the portal', 'at' => (string)$au['performed_at'],
            'staff_name' => $staffName((int)$au['performed_by'], (string)$au['performed_by_name'])];
    } elseif ($tl) {
        $type = (string)$tl['performed_by_type'];
        $at = (string)$tl['created_at'];
        if ($type === 'guest') {
            $out = ['channel' => 'website', 'how' => 'online on the website by the guest', 'at' => $at, 'guest_name' => trim((string)$tl['performed_by_name']) !== '' ? trim((string)$tl['performed_by_name']) : (string)$b['guest_name']];
        } elseif ($type === 'admin') {
            $out = ['channel' => 'staff', 'how' => 'by a staff member in the portal', 'at' => $at, 'staff_name' => $staffName((int)$tl['performed_by_id'], (string)$tl['performed_by_name'])];
        } elseif ($type === 'api') {
            $out = ['channel' => 'another system', 'how' => 'through another system connected to the hotel', 'at' => $at];
        } else {
            $out = ['channel' => 'system', 'how' => 'by the system itself', 'at' => $at];
        }
    } elseif ($au && stripos((string)$au['note'], 'online') !== false) {
        $out = ['channel' => 'website', 'how' => 'online on the website by the guest', 'at' => (string)$au['performed_at'], 'guest_name' => trim((string)$au['performed_by_name']) !== '' ? trim((string)$au['performed_by_name']) : (string)$b['guest_name']];
    }
    if (isset($out['staff_name']) && $out['staff_name'] === '') {
        unset($out['staff_name']);
    }
    try {
        $st = $db->prepare("SELECT performed_by_type, performed_by_id, performed_by_name, created_at FROM booking_timeline_logs WHERE booking_id = ? AND action_type IN ('status_change', 'conversion') AND new_value = 'confirmed' ORDER BY id LIMIT 1");
        $st->execute([$id]);
        if (($c = $st->fetch(PDO::FETCH_ASSOC)) && (string)$c['performed_by_type'] === 'admin') {
            $n = $staffName((int)$c['performed_by_id'], (string)$c['performed_by_name']);
            if ($n !== '') {
                $out['confirmed_by'] = ['staff_name' => $n, 'at' => (string)$c['created_at']];
            }
        }
    } catch (Throwable $e) {
    }
    return $out;
}

function rh_ai_t_booking_history(PDO $db, array $user, array $a): array
{
    $b = rh_ai_desk_booking_row($db, $a);
    if (!$b) {
        return ['error' => empty($a['booking_id']) && empty($a['reference']) ? 'Give a booking id or reference.' : 'No booking found.'];
    }
    $id = (int)$b['id'];
    $n = rh_ai_num('ai_history_rows');
    $events = [];
    $total = 0;
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM booking_timeline_logs WHERE booking_id = ?");
        $st->execute([$id]);
        $total = (int)$st->fetchColumn();
        $st = $db->prepare("SELECT action, performed_by_type, performed_by_id, performed_by_name, created_at FROM booking_timeline_logs WHERE booking_id = ? ORDER BY created_at DESC, id DESC LIMIT " . $n);
        $st->execute([$id]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $rows = [];
    }
    if (!$rows) { // no timeline here: the booking's audit record
        try {
            $st = $db->prepare("SELECT COUNT(*) FROM booking_audit_log WHERE booking_id = ?");
            $st->execute([$id]);
            $total = (int)$st->fetchColumn();
            // No staff id: "the guest" only when the record itself says the booking came in online (website); otherwise
            // nothing says who it was, so it is "not recorded" (QA 2026-10-29: never assume the guest).
            $st = $db->prepare("SELECT action, CASE WHEN performed_by IS NOT NULL AND performed_by > 0 THEN 'admin'
                                    WHEN LOWER(COALESCE(note, '')) LIKE '%online%' OR LOWER(COALESCE(note, '')) LIKE '%website%' THEN 'guest' ELSE 'unknown' END AS performed_by_type,
                                    performed_by AS performed_by_id, performed_by_name, performed_at AS created_at
                                FROM booking_audit_log WHERE booking_id = ? ORDER BY performed_at DESC, id DESC LIMIT " . $n);
            $st->execute([$id]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $rows = [];
        }
    }
    $names = rh_ai_staff_names($db, array_map(static fn($r) => (int)$r['performed_by_id'], array_filter($rows, static fn($r) => (string)$r['performed_by_type'] === 'admin' && trim((string)$r['performed_by_name']) === '')));
    foreach ($rows as $r) {
        $type = (string)$r['performed_by_type'];
        $e = ['at' => substr((string)$r['created_at'], 0, 16), 'what' => rh_ai_desk_event_text((string)$r['action'])];
        $name = trim((string)$r['performed_by_name']);
        if ($type === 'admin') {
            $e['by'] = 'staff';
            $name = $name !== '' ? $name : (string)($names[(int)$r['performed_by_id']] ?? '');
            if ($name !== '') {
                $e['staff_name'] = $name;
            }
        } elseif ($type === 'guest') {
            $e['by'] = 'the guest';
        } elseif ($type === 'api') {
            $e['by'] = 'another system';
        } elseif ($type === 'unknown') {
            $e['by'] = 'not recorded';
        } else {
            $e['by'] = 'the system';
        }
        $events[] = $e;
    }
    $out = ['booking_id' => $id, 'reference' => $b['booking_reference'], 'guest_name' => $b['guest_name'], 'room_type' => $b['room_name'],
        'room_number' => $b['room_number'] !== null ? (string)$b['room_number'] : null, 'check_in' => $b['check_in_date'], 'check_out' => $b['check_out_date'],
        'nights' => (int)$b['number_of_nights'], 'status' => $b['status'], 'made' => rh_ai_booking_made($db, $b),
        'history' => $events ?: 'none recorded', 'history_total' => $total,
        'link' => 'booking-details.php?id=' . $id, 'link_label' => 'Open booking'];
    // The History panel's Summary (owner 2026-11-09), from the panel's own step-by-step builder (money steps included).
    // Roles only, no names: the summary is free text, so no name is left for the privacy pass to miss.
    // The stay itself (owner fault 2026-11-14: "when did Victoria check out" got "I don't know"): when the guest really
    // checked in and out, a cancellation, a no-show, date changes and room moves, each with who did it - the History
    // panel's own steps (hotel-local times), not the timeline's last few rows. One read of the steps serves both.
    $steps = rh_ai_booking_history_steps($db, $id);
    $sum = $steps !== null ? rh_ai_history_summary($steps, false) : [];
    if ($sum) {
        $out['summary'] = implode(' ', $sum);
    }
    $out['stay'] = $steps !== null ? rh_ai_stay_facts_from($steps) : ['error' => 'could not be read just now'];
    $out += rh_ai_booking_emails($db, $id, (string)$b['booking_reference']);
    return $out;
}

/**
 * PURE. Amounts written out as a sum, equal amounts grouped in the order they first appear:
 * sixteen 129000s -> "16 × 129,000 = 2,064,000"; [100, 100, 50] -> "2 × 100 + 50 = 250"; one amount -> "129,000".
 * @return array{text:string,total:float}
 */
function rh_ai_sum_written(array $amounts): array
{
    $groups = [];
    $total = 0.0;
    foreach ($amounts as $v) {
        $v = round((float)$v, 2);
        $k = number_format($v, 2, '.', '');
        $groups[$k] = ($groups[$k] ?? 0) + 1;
        $total = round($total + $v, 2);
    }
    if (!$groups) {
        return ['text' => '', 'total' => 0.0];
    }
    $fmt = static fn(float $v): string => abs($v - round($v)) < 0.005 ? number_format($v, 0) : number_format($v, 2);
    $terms = [];
    foreach ($groups as $k => $n) {
        $terms[] = ($n > 1 ? $n . ' × ' : '') . $fmt((float)$k);
    }
    if (count($amounts) === 1) {
        return ['text' => $terms[0], 'total' => $total];
    }
    return ['text' => implode(' + ', $terms) . ' = ' . $fmt($total), 'total' => $total];
}

/**
 * PURE. One room's stay steps in a short line from its History facts (rh_ai_stay_facts_from): check-in, check-out,
 * no-show, cancellation and the latest date change, hotel-local times, who as a role only (never a name or a note).
 */
function rh_ai_group_stay_line(array $f): string
{
    $who = static function (array $x): string {
        $w = (string)($x['role'] ?? '');
        return $w !== '' ? $w : (string)($x['by'] ?? 'not recorded');
    };
    $bits = [];
    foreach (['checked_in' => 'checked in', 'no_show' => 'marked no-show', 'cancelled' => 'cancelled', 'checked_out' => 'checked out'] as $k => $word) {
        if (is_array($f[$k] ?? null)) {
            $bits[] = $word . ' ' . substr((string)$f[$k]['at'], 0, 16) . ' (' . $who($f[$k]) . ')';
        }
    }
    $dc = is_array($f['date_changes'] ?? null) ? $f['date_changes'] : [];
    if ($dc) {
        $bits[] = 'dates changed ' . substr((string)$dc[0]['at'], 0, 16) . (!empty($dc[0]['change']) ? ': ' . $dc[0]['change'] : '') . (count($dc) > 1 ? ' (' . count($dc) . ' changes)' : '');
    }
    return $bits ? implode('; ', $bits) : 'no check-in, check-out, no-show or cancel step recorded';
}

/**
 * "Tell me about group X": every room of the group as the Group rooms table on Booking Details shows it
 * (rh_group_room_table: bill, paid, owed, credit and refunds per room straight from getBookingFolioSummary - never worked
 * out again here), folio charges by the folio's own rule (booking_charges, voided = 0), whole-group payments read from
 * the split note group-payment.php writes (numbers only), each room's stay steps from its History panel (hotel-local,
 * roles only) and what stands out with the screen that fixes it. Totals, the written sum and what stands out sit outside
 * the room list, so paging the rooms never cuts them. Read only.
 */
function rh_ai_t_group_breakdown(PDO $db, array $user, array $a): array
{
    $b = rh_ai_desk_booking_row($db, $a);
    if (!$b) {
        return ['error' => empty($a['booking_id']) && empty($a['reference']) ? 'Give a booking id or reference.' : 'No booking found.'];
    }
    $open = ['link' => 'booking-details.php?id=' . (int)$b['id'], 'link_label' => 'Open booking'];
    $cur = rh_ai_currency();
    try {
        require_once dirname(__DIR__) . '/group-room-table.php';
        $t = rh_group_room_table($db, (int)$b['id'], $cur);
    } catch (Throwable $e) {
        error_log('Assistant group breakdown: ' . $e->getMessage());
        return ['error' => 'The group could not be read just now. Open the booking to see its Group rooms table.'] + $open;
    }
    $rows = $t['rows'];
    if (!$rows) {
        return ['error' => 'No rooms found for this booking.'] + $open;
    }
    $tol = BALANCE_TOLERANCE;
    $root = (int)$t['root'];
    $lead = null;
    foreach ($rows as $r) {
        if (!empty($r['is_root'])) {
            $lead = $r;
            break;
        }
    }
    $lead = $lead ?? $rows[0];
    $ids = array_map(static fn($r) => (int)$r['id'], $rows);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $charges = [];
    $chargesOk = true;
    try { // folio charges: the folio's own rule (getBookingFolioSummary: booking_charges, voided = 0)
        $st = $db->prepare("SELECT booking_id, SUM(line_total) FROM booking_charges WHERE voided = 0 AND booking_id IN ($in) GROUP BY booking_id");
        $st->execute($ids);
        $charges = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) {
        $chargesOk = false;
    }
    // Whole-group payments (sync 2026-12-06, "Group payments clarity"): the screen's own Group payments list
    // (includes/group-payments-list.php: legs tied by uuid or the split note, counted rows only), so the split and the
    // dates are the ones Booking Details shows (Paid on, and Entered on when later). Any text staff typed is never passed on.
    $payments = [];
    try {
        require_once dirname(__DIR__) . '/group-payments-list.php';
        $gpl = rh_group_payments_list($db, (int)$b['id'], $cur, $rows);
        foreach ($gpl['rows'] as $gp) {
            if ($gp['kind'] !== 'group' || empty($gp['counted'])) {
                continue;
            }
            $legs = array_map(static fn($x) => (float)$x['amount'], (array)$gp['legs']);
            $sum = rh_ai_sum_written($legs);
            $entered = substr((string)$gp['entered'], 0, 10);
            $payments[] = ['date' => $gp['date'], 'method' => mb_strtolower((string)$gp['method']), 'amount' => rh_ai_money((float)$gp['amount']), 'split' => $sum['text'], 'rooms' => count($legs)]
                + ($entered !== '' && $entered > $gp['date'] ? ['entered_on' => $entered, 'entered_days_after' => (int)round((strtotime($entered) - strtotime($gp['date'])) / 86400)] : [])
                + ['adds_up' => $gp['note_amount'] === null || abs((float)$gp['amount'] - (float)$gp['note_amount']) <= $tol];
        }
    } catch (Throwable $e) {
        $payments = [];
    }
    // Entries to be confirmed on any room of the group (pending / partial): never money received, never in paid
    $tbc = function_exists('rh_ai_tbc_payments') ? rh_ai_tbc_payments($db, $ids) : null;

    $outRows = [];
    $stands = [];
    $byStatus = [];
    $charged = 0.0;
    $toCredit = 0.0;
    $owing = 0.0;
    $histCap = 40; // History steps per room up to this many rooms; a bigger group points at the History panel
    foreach ($rows as $i => $r) {
        $id = (int)$r['id'];
        $st = (string)$r['status'];
        $byStatus[$st] = ($byStatus[$st] ?? 0) + 1;
        $fc = round((float)($charges[$id] ?? 0), 2);
        $charged = round($charged + $fc, 2);
        $toCredit = round($toCredit + (float)$r['credit_note_refunds'], 2);
        if ((float)$r['owed'] > $tol) {
            $owing = round($owing + (float)$r['owed'], 2);
        }
        $same = $r['check_in'] === $lead['check_in'] && $r['check_out'] === $lead['check_out'];
        $row = ['booking_id' => $id, 'reference' => $r['ref']];
        if (!empty($r['is_root'])) {
            $row['lead'] = true;
        }
        $row += ['room_type' => $r['room'], 'room_number' => $r['room_number'] !== '' ? $r['room_number'] : 'not assigned', 'status' => $st];
        if ($r['room_guest_name'] !== '') {
            $row['room_guest_name'] = $r['room_guest_name'];
        }
        if (!empty($r['is_root']) || !$same) {
            $row['check_in'] = $r['check_in'];
            $row['check_out'] = $r['check_out'];
        }
        if (empty($r['is_root'])) {
            $row['dates'] = $same ? 'same as the lead' : 'DIFFERENT from the lead';
        }
        $row['nights'] = (int)$r['nights'];
        $row['booked_rate'] = $r['rate_compact'] !== '' ? $r['rate_compact'] : 'not recorded';
        $row['billed'] = rh_ai_money((float)$r['billed']);
        if ($fc > $tol) {
            $row['folio_charges'] = $fc;
        }
        $row['paid'] = rh_ai_money((float)$r['paid']);
        $row['owed'] = rh_ai_money((float)$r['owed']);
        foreach (['credit' => 'credit', 'refunds' => 'refunds_paid_out', 'credit_note_refunds' => 'moved_to_guest_credit'] as $k => $as) {
            if ((float)$r[$k] > $tol) {
                $row[$as] = rh_ai_money((float)$r[$k]);
            }
        }
        $facts = null;
        if ($i < $histCap) {
            $steps = rh_ai_booking_history_steps($db, $id);
            $facts = $steps !== null ? rh_ai_stay_facts_from($steps) : null;
            $row['stay'] = $facts !== null ? rh_ai_group_stay_line($facts) : 'could not be read just now';
        } else {
            $row['stay'] = 'see the History panel on Booking Details';
        }
        $outRows[] = $row;

        // What stands out: each item says where staff fix it; the Assistant changes nothing.
        $see = 'booking-details.php?id=' . $id;
        if ($st === 'checked-out' && $facts !== null) {
            $outDay = is_array($facts['checked_out']) ? substr((string)$facts['checked_out']['at'], 0, 10) : '';
            if ($outDay === '') {
                $stands[] = ['reference' => $r['ref'], 'what' => 'Checked out, but its History has no check-out step.', 'fix_on' => 'Booking Details > History', 'link' => $see];
            } elseif ($outDay !== $r['check_out']) {
                $stands[] = ['reference' => $r['ref'], 'what' => 'Checked out on ' . $outDay . ' but booked to leave ' . $r['check_out'] . '.',
                    'fix_on' => 'Booking Details > Correct stay dates (needs the "Correct Stay After Check-out" permission; the bill is re-worked at the booked rate)', 'link' => $see];
            }
        }
        if ((float)$r['owed'] > $tol && in_array($st, ['checked-out', 'no-show', 'cancelled'], true)) {
            $stands[] = ['reference' => $r['ref'], 'what' => 'Still owes ' . rh_ai_fmt_cur($cur, (float)$r['owed']) . ' (' . $st . '). A ' . $st . ' room can still take a payment while it owes.',
                'fix_on' => 'Payments > Add payment', 'link' => 'payment-add.php?booking_type=room&booking_id=' . $id];
        }
        if ($st === 'no-show' && (float)$r['paid'] > $tol) {
            $stands[] = ['reference' => $r['ref'], 'what' => 'No-show with ' . rh_ai_fmt_cur($cur, (float)$r['paid']) . ' paid. What is kept follows the no-show policy saved on the booking; any money going back is a refund or credit note done by staff.',
                'fix_on' => 'Booking Details', 'link' => $see];
        }
    }
    $creditRooms = array_values(array_filter($rows, static fn($r) => (float)$r['credit'] > $tol));
    if ($creditRooms && $owing > $tol && count($rows) > 1) {
        foreach ($creditRooms as $r) {
            $stands[] = ['reference' => $r['ref'], 'what' => 'Holds ' . rh_ai_fmt_cur($cur, (float)$r['credit']) . ' credit while rooms in the group owe ' . rh_ai_fmt_cur($cur, $owing) . '.',
                'fix_on' => 'Booking Details > Group rooms > Use this credit for the rooms that owe', 'link' => 'booking-details.php?id=' . $root];
        }
    }
    $sum = rh_ai_sum_written(array_map(static fn($r) => (float)$r['billed'], $rows));
    $tot = $t['totals'];
    $out = ['group' => count($rows) > 1, 'lead_booking_id' => $root, 'lead_reference' => $lead['ref'], 'rooms' => count($rows), 'rooms_by_status' => $byStatus,
        'currency' => $cur];
    // Who pays: the lead's booker, and the company when the lead is on a company account (company pays later).
    try {
        $st = $db->prepare('SELECT guest_name FROM bookings WHERE id = ?');
        $st->execute([$root]);
        $out['booked_by'] = ['guest_name' => (string)$st->fetchColumn()];
        if (rh_ai_billing_on()) {
            $split = rh_booking_bill_split($db, $root);
            if (!empty($split['on_account'])) {
                $out['billed_to'] = ['guest_name' => (string)($split['name'] ?? ''), 'how' => 'company account (company pays later)'];
            }
        }
    } catch (Throwable $e) {
        // who pays is left out rather than guessed
    }
    $out['totals'] = ['billed' => rh_ai_money((float)$tot['billed']), 'folio_charges' => $chargesOk ? $charged : 'could not be read', 'paid' => rh_ai_money((float)$tot['paid']),
        'owed' => rh_ai_money((float)$tot['owed']), 'credit' => rh_ai_money((float)$tot['credit']), 'refunds_paid_out' => rh_ai_money((float)$tot['refunds']),
        'moved_to_guest_credit' => $toCredit, 'net_position' => rh_ai_money((float)$tot['net'])];
    $out['bill_sum'] = $sum['text'];
    $out['totals_mean'] = 'Sums over every room of the group in every status (checked out, no-show and cancelled included), each room exactly as its own Booking Details shows it. '
        . 'billed = booked rate × nights plus folio charges; paid is after refunds; net_position = owed minus credit (above 0 the group owes, below 0 it is in credit). '
        . 'refunds_paid_out = money paid back in cash, bank or mobile money; moved_to_guest_credit is guest credit on a credit note, not a refund.';
    if ($payments) {
        $out['whole_group_payments'] = $payments;
        $out['whole_group_payments_mean'] = 'One row per whole-group payment as Booking Details > Group payments lists it: date = the day it was paid, entered_on = the day it was put on the system (only when later), split = each room\'s share.';
    }
    if ($tbc !== null && $tbc['count'] > 0) {
        $out['payments_to_be_confirmed'] = ['count' => $tbc['count'], 'amount' => rh_ai_money($tbc['amount']), 'entries' => $tbc['rows'],
            'means' => 'Entries marked pending or partial on rooms of this group: "to be confirmed", NOT money received and in no total (greyed "Not counted" on the screen). Never call them part payments. Staff open each on Payments and choose Money received or Cancel this entry.'];
    }
    $out['stands_out'] = $stands ?: 'nothing stands out in the money or stay steps';
    $out['room_list'] = $outRows;
    $out['read_only'] = 'Group changes (make lead, add or remove a room, move credit between rooms or companies, change dates or who is staying, correct a stay after check-out, add a charge) are done on Booking Details and Payments by staff; there is no chat card for them. '
        . 'A charge after check-out goes on Payments > Add charge. A no-show or cancelled room can still take a payment. Rooms of the group follow the lead\'s pay-later arrangement, '
        . 'and a quote or invoice for the group uses the group stay total (all rooms), not one room.';
    return $out + $open;
}

/** Local wording for group_breakdown: the group line, totals with the written sum, what stands out, the rooms. */
function rh_ai_desk_group_text(array $r): string
{
    $cur = (string)($r['currency'] ?? '');
    $m = static fn($v) => rh_ai_fmt_cur($cur, (float)$v);
    $t = (array)($r['totals'] ?? []);
    if (empty($r['group'])) {
        $head = '**' . $r['lead_reference'] . '** is a single room booking, not part of a group.';
    } else {
        $head = '**Group ' . $r['lead_reference'] . '**: ' . (int)$r['rooms'] . ' rooms (' . implode(', ', array_map(static fn($k, $v) => $v . ' ' . $k, array_keys((array)$r['rooms_by_status']), (array)$r['rooms_by_status'])) . ').';
    }
    $lines = [$head,
        'Billed ' . $m($t['billed'] ?? 0) . ($r['bill_sum'] !== '' && !empty($r['group']) ? ' (' . $r['bill_sum'] . ')' : '') . ' · paid ' . $m($t['paid'] ?? 0) . ' · owed ' . $m($t['owed'] ?? 0)
        . ((float)($t['credit'] ?? 0) > BALANCE_TOLERANCE ? ' · credit ' . $m($t['credit']) : '')
        . ((float)($t['refunds_paid_out'] ?? 0) > BALANCE_TOLERANCE ? ' · refunds paid out ' . $m($t['refunds_paid_out']) : '')
        . ((float)($t['moved_to_guest_credit'] ?? 0) > BALANCE_TOLERANCE ? ' · moved to guest credit ' . $m($t['moved_to_guest_credit']) : '') . '.'];
    $rooms = [];
    foreach (is_array($r['room_list'] ?? null) ? $r['room_list'] : [] as $x) {
        if (!is_array($x)) {
            continue;
        }
        $rooms[] = $x['reference'] . (!empty($x['lead']) ? ' (lead)' : '') . ' · ' . $x['room_type'] . ' ' . $x['room_number'] . ' · ' . $x['status']
            . (isset($x['check_in']) ? ' · ' . $x['check_in'] . ' to ' . $x['check_out'] : '') . (($x['dates'] ?? '') === 'DIFFERENT from the lead' ? ' (dates differ from the lead)' : '')
            . ' · ' . $x['booked_rate'] . ' · billed ' . $m($x['billed']) . ', paid ' . $m($x['paid']) . ', owes ' . $m($x['owed']);
    }
    $text = implode("\n", $lines) . rh_ai_local_lines($rooms);
    // Whole-group payments as Booking Details > Group payments lists them (sync 2026-12-06): paid on, entered on when later, the split
    $gp = [];
    foreach (is_array($r['whole_group_payments'] ?? null) ? $r['whole_group_payments'] : [] as $p) {
        if (is_array($p)) {
            $gp[] = date('D j M Y', (int)strtotime((string)$p['date'])) . ' · ' . $m($p['amount']) . ((string)$p['method'] !== '' ? ' (' . $p['method'] . ')' : '')
                . (isset($p['entered_on']) ? ' · entered ' . date('D j M Y', (int)strtotime((string)$p['entered_on'])) . ' (' . (int)$p['entered_days_after'] . ' day' . ((int)$p['entered_days_after'] === 1 ? '' : 's') . ' later)' : '')
                . ' · split ' . $p['split'];
        }
    }
    if ($gp) {
        $text .= "\n\n**Whole-group payments**" . rh_ai_local_lines($gp);
    }
    $tb = is_array($r['payments_to_be_confirmed'] ?? null) ? $r['payments_to_be_confirmed'] : null;
    if ($tb !== null && function_exists('rh_ai_tbc_text')) {
        $text .= "\n\n" . rh_ai_tbc_text(['count' => (int)$tb['count'], 'amount' => (float)$tb['amount']], $cur);
    }
    $so = $r['stands_out'] ?? [];
    if (is_array($so) && $so) {
        $items = [];
        foreach ($so as $s) {
            if (is_array($s)) {
                $items[] = $s['reference'] . ': ' . $s['what'] . ' Fix on ' . $s['fix_on'] . '.';
            }
        }
        $text .= "\n\n**What stands out**" . rh_ai_local_lines($items);
    }
    return $text;
}

/**
 * PURE. Who did a History step ("Jane Banda (receptionist)", "Guest (Name)", "System", "Not recorded", "Staff member #4",
 * "Name (online booking)") as fields: 'by' in plain words, 'staff_name' (a privacy field: tokenised before it leaves)
 * and 'role'. A stored name with no role is kept as the name recorded (not said to be staff).
 */
function rh_ai_stay_who(string $who): array
{
    $who = trim((string)preg_replace('/\s+—\s+from the .+$/u', '', trim($who)));
    if ($who === '' || $who === 'Not recorded') {
        return ['by' => 'not recorded'];
    }
    if ($who === 'System') {
        return ['by' => 'the system'];
    }
    if ($who === 'Online booking' || preg_match('/\(online booking\)$/', $who)) {
        return ['by' => 'an online booking'];
    }
    if (strpos($who, 'Guest') === 0) {
        return ['by' => 'the guest'];
    }
    if (preg_match('/^Staff member #\d+$/', $who)) {
        return ['by' => 'a staff member'];
    }
    if (preg_match('/^(.+?)\s*\(([^()]+)\)$/u', $who, $m)) {
        return ['by' => 'staff', 'staff_name' => trim($m[1]), 'role' => trim($m[2])];
    }
    return ['by' => 'name recorded', 'staff_name' => $who];
}

/**
 * PURE. The stay facts from a History list (rh_booking_history, oldest first): the latest check-in, check-out,
 * cancellation and no-show steps, and the date changes and room steps (newest first, at most 5 each). Only the step's
 * own sentence and its date / room lines are kept - never a note someone typed, never a money line. One exception
 * (Cancel reasons required, 2026-11-25): the cancellation's "Reason: ..." line and the no-show's "No-show note: ..." go
 * in a 'note' field (a vault free-text field, so it leaves only scrubbed and quoted as data), for "why was it cancelled".
 */
function rh_ai_stay_facts_from(array $events): array
{
    $one = static function (array $e): array {
        return ['at' => (string)($e['at'] ?? ''), 'what' => (string)($e['what'] ?? '')] + rh_ai_stay_who((string)($e['who'] ?? ''));
    };
    // The reason staff (or the guest, on the website) gave, as the History prints it; '' when none was recorded (cancels
    // before reasons were required, or the old automatic "Cancelled by admin", which says nothing).
    $reasonOf = static function (array $e, string $label): string {
        foreach (preg_split('/\n/', (string)($e['detail'] ?? '')) as $ln) {
            $ln = trim($ln);
            $p = mb_strpos($ln, $label . ': ');
            if ($p !== false && ($p === 0 || $label !== 'Reason')) {
                $r = trim(mb_substr($ln, $p + mb_strlen($label) + 2));
                return strcasecmp(rtrim($r, '. '), 'Cancelled by admin') === 0 ? '' : $r;
            }
        }
        return '';
    };
    $out = ['checked_in' => null, 'checked_out' => null, 'cancelled' => null, 'no_show' => null, 'date_changes' => [], 'room_steps' => [], 'moved' => false];
    $assigned = 0;
    foreach (array_values(array_filter($events, 'is_array')) as $e) {
        $kind = (string)($e['kind'] ?? '');
        $what = (string)($e['what'] ?? '');
        if ($kind === 'check_in' && $what !== 'Check-in undone') {
            $out['checked_in'] = $one($e);
        } elseif ($kind === 'check_out') {
            $out['checked_out'] = $one($e);
        } elseif ($kind === 'cancel') {
            $r = $reasonOf($e, 'Reason');
            $out['cancelled'] = $one($e) + ($r !== '' ? ['note' => $r] : ['note_recorded' => 'no reason on the History']);
        } elseif ($kind === 'status' && $what === 'Hold expired') {
            // A tentative hold expired by hand or by the hold job (tentative_booking_log, rh_hist_from_tentative): its detail
            // is the reason staff typed, as the Bookings Status pill's "Why" shows it; the job's JSON blob is never a reason
            // (admin/includes/booking-status-info.php). Later-review fix 2026-12-01.
            $r = trim((string)($e['detail'] ?? ''));
            $r = ($r !== '' && $r[0] !== '{' && !is_array(json_decode($r, true))) ? $r : '';
            $out['expired'] = $one($e) + ($r !== '' ? ['note' => $r] : []);
        } elseif ($kind === 'status' && preg_match('/no.?show/i', $what)) {
            $r = $reasonOf($e, 'No-show note');
            $out['no_show'] = $one($e) + ($r !== '' ? ['note' => $r] : ['note_recorded' => 'no note on the History']);
        } elseif ($kind === 'edit' || $kind === 'room') {
            $lines = [];
            foreach (preg_split('/\n/', (string)($e['detail'] ?? '')) as $ln) {
                $ln = trim($ln);
                if ($kind === 'edit' ? preg_match('/^(Check-in date|Check-out date|Nights): [^\n]+ → [^\n]+$/u', $ln) : preg_match('/^(Room|Room type|Joined rooms): [^\n]+ → [^\n]+$/u', $ln)) {
                    $lines[] = $ln;
                }
            }
            if ($kind === 'edit') {
                // "Stay extended: check-out 2026-11-12 -> 2026-11-14, 2 -> 4 night(s). Room total ..." (the timeline's own wording)
                if (!$lines && preg_match('/check-out (\d{4}-\d{2}-\d{2}) -> (\d{4}-\d{2}-\d{2})(?:, (\d+) -> (\d+) night)?/i', (string)($e['detail'] ?? ''), $dm)) {
                    $lines[] = 'Check-out date: ' . date('j M Y', strtotime($dm[1])) . ' → ' . date('j M Y', strtotime($dm[2]));
                    if (!empty($dm[3])) {
                        $lines[] = 'Nights: ' . $dm[3] . ' → ' . $dm[4];
                    }
                }
                if (!$lines && !preg_match('/\b(extend\w*|shorten\w*|stay dates?|dates? (changed|adjusted))\b/i', $what)) {
                    continue; // another kind of change (a note, a price, a guest detail): not a date change
                }
                array_unshift($out['date_changes'], $one($e) + ($lines ? ['change' => implode('; ', $lines)] : []));
            } else {
                if (preg_match('/\breleased$/i', $what)) {
                    continue; // a room let go at check-out or a move: not a step of its own here
                }
                if (preg_match('/\bassigned$/i', $what)) {
                    $assigned++;
                }
                if ($lines || $assigned > 1 || preg_match('/\b(upgraded|downgraded|moved|changed)\b/i', $what)) {
                    $out['moved'] = true;
                }
                array_unshift($out['room_steps'], $one($e) + ($lines ? ['change' => implode('; ', $lines)] : []));
            }
        }
    }
    $out['date_changes'] = array_slice($out['date_changes'], 0, 5);
    $out['room_steps'] = array_slice($out['room_steps'], 0, 5);
    return $out;
}


/**
 * "Was the guest emailed?" from the Emails sent log (email_send_log, migration 081; owner 2026-11-12), the same rows
 * the booking's History panel shows. De-identified: kind, result word, when, who as a role, and whether it went to the
 * booking's own guest address (compared here, never sent). No address, copy, subject or error text leaves the server.
 * The log only holds emails from the day it started, so an empty list is said with that date, never as "never emailed".
 */
function rh_ai_booking_emails(PDO $db, int $bookingId, string $ref): array
{
    require_once dirname(__DIR__) . '/email-send-log.php';
    if (!rh_email_send_log_ready($db)) {
        return ['emails' => 'not available here (the email log is not set up)'];
    }
    try {
        $where = "account_type = 'room' AND (account_id = ? OR (account_ref = ? AND account_ref <> '')) AND email_kind NOT IN ('test', 'test_email')";
        $st = $db->prepare("SELECT COUNT(*) FROM email_send_log WHERE " . $where);
        $st->execute([$bookingId, $ref]);
        $total = (int)$st->fetchColumn();
        $since = (string)$db->query("SELECT MIN(sent_at) FROM email_send_log")->fetchColumn();
        $since = $since !== '' ? substr($since, 0, 10) : '';
        if ($total === 0) {
            return ['emails' => 'none in the email log for this booking' . ($since !== '' ? ' (the log starts ' . $since . '; emails before that are not in it)' : ''), 'emails_total' => 0];
        }
        $st = $db->prepare("SELECT guest_email FROM bookings WHERE id = ?");
        $st->execute([$bookingId]);
        $guest = strtolower(trim((string)$st->fetchColumn()));
        $st = $db->prepare("SELECT sent_at, status, email_kind, to_email, sent_by_user_id, sent_by_label FROM email_send_log WHERE " . $where . " ORDER BY id DESC LIMIT 20");
        $st->execute([$bookingId, $ref]);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $label = trim((string)$r['sent_by_label']);
            if ((int)$r['sent_by_user_id'] > 0) {
                $by = 'staff';
            } elseif (strpos($label, 'System') === 0) {
                $by = 'the system';
            } elseif ($label === 'Online booking (API)') {
                $by = 'another system';
            } elseif ($label === 'Guest website') {
                $by = 'the guest website';
            } else {
                $by = 'not recorded';
            }
            $to = array_filter(array_map('trim', explode(',', strtolower((string)$r['to_email']))), 'strlen');
            $rows[] = ['at' => substr((string)$r['sent_at'], 0, 16), 'email' => rh_email_kind_label((string)$r['email_kind']),
                'result' => rh_email_result_word((string)$r['status']) . (['not_sent' => ' (staff chose not to)', 'preview' => ' only (not sent)'][(string)$r['status']] ?? ''),
                'by' => $by, 'to_the_guest' => $guest !== '' && in_array($guest, $to, true) ? 'yes' : 'no'];
        }
        return ['emails' => $rows, 'emails_total' => $total, 'emails_note' => 'Newest first, from the email log' . ($since !== '' ? ' (it starts ' . $since . ')' : '') . '.'];
    } catch (Throwable $e) {
        error_log('Assistant booking emails: ' . $e->getMessage());
        return ['emails' => 'could not be read just now'];
    }
}

/** The History panel's steps for one booking (rh_booking_history, oldest first), or null when they cannot be read. */
function rh_ai_booking_history_steps(PDO $db, int $bookingId): ?array
{
    try {
        require_once dirname(__DIR__) . '/booking-history.php';
        require_once __DIR__ . '/ai-history.php';
        return rh_booking_history($db, $bookingId);
    } catch (Throwable $e) {
        error_log('Assistant booking history steps: ' . $e->getMessage());
        return null;
    }
}

/** The History panel's Summary sentences for one booking (roles only), or [] when the history cannot be read. */
function rh_ai_booking_history_summary(PDO $db, int $bookingId): array
{
    try {
        require_once dirname(__DIR__) . '/booking-history.php';
        require_once __DIR__ . '/ai-history.php';
        return rh_ai_history_summary(rh_booking_history($db, $bookingId), false);
    } catch (Throwable $e) {
        error_log('Assistant booking history summary: ' . $e->getMessage());
        return [];
    }
}

/** A from/days window (from defaults to today; days to ai_upcoming_days). @return array{0:string,1:string,2:int} */
function rh_ai_desk_window(array $a): array
{
    $from = (string)($a['from'] ?? '') !== '' ? (string)$a['from'] : rh_ai_today();
    $days = max(1, min(366, (int)($a['days'] ?? rh_ai_num('ai_upcoming_days'))));
    return [$from, date('Y-m-d', strtotime($from . ' +' . $days . ' days')), $days];
}

/** The next arrivals: the Dashboard's arrivals (confirmed and pending, still to come) from a date, soonest first. */
function rh_ai_t_upcoming_arrivals(PDO $db, array $user, array $a): array
{
    [$from, $to] = rh_ai_desk_window($a);
    $where = "b.deleted_at IS NULL AND b.status IN ('confirmed', 'pending') AND b.check_in_date >= ? AND b.check_in_date <= ?";
    $st = $db->prepare("SELECT COUNT(*) FROM bookings b WHERE $where");
    $st->execute([$from, $to]);
    $count = (int)$st->fetchColumn();
    $st = $db->prepare("SELECT b.id, b.booking_reference, b.guest_name, b.status, b.check_in_date, b.check_out_date, b.number_of_nights, r.name AS room_name, ir.room_number
                        FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id LEFT JOIN individual_rooms ir ON ir.id = b.individual_room_id
                        WHERE $where ORDER BY b.check_in_date, b.id LIMIT " . RH_AI_TOOL_ROWS);
    $st->execute([$from, $to]);
    $list = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $list[] = ['booking_id' => (int)$r['id'], 'reference' => $r['booking_reference'], 'guest_name' => $r['guest_name'], 'room_type' => $r['room_name'],
            'room_number' => $r['room_number'] !== null ? (string)$r['room_number'] : null, 'check_in' => $r['check_in_date'], 'check_out' => $r['check_out_date'],
            'nights' => (int)$r['number_of_nights'], 'status' => $r['status']];
    }
    $st = $db->prepare("SELECT COUNT(*) FROM bookings WHERE deleted_at IS NULL AND status = 'tentative' AND check_in_date >= ? AND check_in_date <= ?");
    $st->execute([$from, $to]);
    return ['from' => $from, 'to' => $to, 'count' => $count, 'next_date' => $list[0]['check_in'] ?? null, 'list' => $list ?: 'none',
        'tentative_holds_in_window' => (int)$st->fetchColumn(), 'link' => 'bookings.php', 'link_label' => 'Open on Bookings'];
}

/** Bookings waiting to be confirmed (pending and tentative, not yet left), the soonest hold end first. */
function rh_ai_t_booking_holds(PDO $db, array $user, array $a): array
{
    $where = "b.deleted_at IS NULL AND b.status IN ('pending', 'tentative') AND b.check_out_date >= CURDATE()";
    $c = $db->query("SELECT SUM(b.status = 'pending') AS p, SUM(b.status = 'tentative') AS t,
                            SUM(b.status = 'tentative' AND b.tentative_expires_at IS NOT NULL AND b.tentative_expires_at <= DATE_ADD(NOW(), INTERVAL " . rh_ai_num('ai_hold_soon_hours') . " HOUR)) AS soon
                     FROM bookings b WHERE $where")->fetch(PDO::FETCH_ASSOC) ?: [];
    $rows = $db->query("SELECT b.id, b.booking_reference, b.guest_name, b.status, b.check_in_date, b.check_out_date, b.tentative_expires_at, b.expires_at, r.name AS room_name
                        FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id WHERE $where
                        ORDER BY COALESCE(b.tentative_expires_at, b.expires_at, b.check_in_date), b.id LIMIT " . rh_ai_num('ai_list_page_rows'))->fetchAll(PDO::FETCH_ASSOC);
    $list = [];
    $splits = rh_ai_billing_splits($db, array_map(static fn($r) => (int)$r['id'], $rows));
    foreach ($rows as $r) {
        $ends = (string)($r['status'] === 'tentative' ? ($r['tentative_expires_at'] ?? '') : ($r['expires_at'] ?? ''));
        $f = rh_ai_folio((int)$r['id'], $splits[(int)$r['id']] ?? null);
        $list[] = array_filter(['booking_id' => (int)$r['id'], 'reference' => $r['booking_reference'], 'guest_name' => $r['guest_name'], 'status' => $r['status'], 'room_type' => $r['room_name'],
            'check_in' => $r['check_in_date'], 'check_out' => $r['check_out_date'], 'hold_ends' => $ends !== '' ? substr($ends, 0, 16) : null] + ($f ? rh_ai_owe_fields($f) : []), static fn($v) => $v !== null);
    }
    return ['pending' => (int)($c['p'] ?? 0), 'tentative' => (int)($c['t'] ?? 0), 'holds_ending_soon' => (int)($c['soon'] ?? 0), 'ending_soon_hours' => rh_ai_num('ai_hold_soon_hours'), 'currency' => rh_ai_currency(),
        'list' => $list ?: 'none', 'link' => 'bookings.php', 'link_label' => 'Open on Bookings'];
}

/**
 * Arrivals with a balance to chase: rh_arrivals_to_chase() as it is (one list for the Dashboard, the Bookings filter
 * ?chase=arrivals and the daily staff email). Money is the helper's own (group netted, floored at 0); nothing is
 * recomputed. No phone or email. The reminder settings only for those who may open Automated Emails (booking_settings).
 */
function rh_ai_t_arrivals_to_chase(PDO $db, array $user, array $a): array
{
    require_once dirname(__DIR__) . '/arrivals-chase.php';
    try {
        $c = rh_arrivals_to_chase($db);
    } catch (Throwable $e) {
        error_log('ai arrivals_to_chase: ' . $e->getMessage());
        return ['error' => 'The arrivals to chase could not be read just now. Open Bookings and pick the arrivals to chase filter.'];
    }
    $rows = (array)($c['rows'] ?? []);
    $cap = rh_ai_num('ai_list_page_rows');
    $list = [];
    foreach (array_slice($rows, 0, $cap) as $r) {
        $lr = is_array($r['last_reminder'] ?? null) ? $r['last_reminder'] : null;
        $list[] = ['booking_id' => (int)$r['lead_id'], 'reference' => (string)$r['ref'], 'guest_name' => (string)$r['guest_name'], 'arrival' => (string)$r['arrival'],
            'days_until' => (int)$r['days_until'], 'rooms' => (int)$r['rooms'], 'group_balance' => rh_ai_money((float)$r['balance']), 'urgent' => !empty($r['urgent']),
            'last_reminder' => $lr ? ((int)$lr['stage'] . '-day reminder sent ' . substr((string)$lr['at'], 0, 10)) : 'none sent'];
    }
    $out = ['count' => count($rows), 'urgent' => (int)($c['urgent'] ?? 0), 'currency' => rh_ai_currency(),
        'rule' => rh_arrivals_chase_rule_words((int)$c['window'], (int)$c['urgent_days']) . '. Balance is the whole group\'s (all its confirmed rooms netted), never one room.',
        'list' => $list ?: 'none', 'more' => count($rows) > $cap ? (count($rows) - $cap) . ' more on Bookings' : null,
        'link' => 'bookings.php?chase=arrivals', 'link_label' => 'Open arrivals to chase'];
    if (rh_ai_perm_any($user, ['booking_settings'])) {
        $out['reminder_settings'] = [
            'days_before_arrival' => rh_auto_prearrival_days(),
            'payment_reminders_before_arrival' => function_exists('rh_auto_job_enabled') && rh_auto_job_enabled('prearrival_payment_reminders') ? 'on' : 'off',
            'daily_arrivals_to_chase_email' => function_exists('rh_auto_job_enabled') && rh_auto_job_enabled('arrivals_chase') ? 'on' : 'off',
            'automated_emails_master_switch' => rh_auto_setting('automated_email_master') === '1' ? 'on' : 'off (no automated email goes out)',
            'cc_on_guest_reminders' => count(rh_auto_reminder_cc_list()) . ' address(es)',
            'where' => 'Settings > Automated Emails',
        ];
    }
    return array_filter($out, static fn($v) => $v !== null);
}

/** Dates closed for sale, from the Blocked Dates screen's own helper (getBlockedDates). */
function rh_ai_t_blocked_dates(PDO $db, array $user, array $a): array
{
    [$from, $to] = rh_ai_desk_window($a);
    $typeId = null;
    if (!empty($a['room_type'])) {
        $rt = rh_ai_find_room_type($db, (string)$a['room_type']);
        if (!$rt) {
            return ['error' => 'No room type called "' . $a['room_type'] . '".' . rh_ai_room_type_ask($db, (string)$a['room_type'])];
        }
        $typeId = (int)$rt['id'];
    }
    $rows = function_exists('getBlockedDates') ? (array)getBlockedDates($typeId, $from, $to) : [];
    $list = [];
    foreach ($rows as $r) {
        if ((string)($r['block_scope'] ?? '') === 'individual') {
            $what = 'room ' . (string)($r['individual_room_number'] ?? '') . ' (' . (string)($r['room_name'] ?? '') . ')';
        } else {
            $what = $r['room_id'] === null || (string)$r['room_id'] === '' ? 'all room types' : (string)($r['room_name'] ?? '') . ' (whole type)';
        }
        $list[] = array_filter(['date' => (string)$r['block_date'], 'what' => $what, 'type' => (string)($r['block_type'] ?? 'manual'), 'note' => trim((string)($r['reason'] ?? '')) !== '' ? trim((string)$r['reason']) : null], static fn($v) => $v !== null);
    }
    return ['from' => $from, 'to' => $to, 'count' => count($list), 'blocked' => $list ?: 'none', 'link' => 'blocked-dates.php', 'link_label' => 'Open Blocked Dates'];
}

// ── Words -> what is asked (case kept for names) ─────────────────────────────

/** The message without polite wrappers and end punctuation; case kept (names). */
function rh_ai_desk_clean(string $m): string
{
    $m = (string)preg_replace('/\b(please|pls|kindly|can you|could you|would you|will you|go ahead and|for me)\b/iu', ' ', $m);
    $m = trim((string)preg_replace('/\s+/u', ' ', $m));
    return trim($m, " \t\n\r\0\x0B,.!?");
}

/** "him", "them", "this booking", "the same guest" ... (the booking in focus or on screen). */
function rh_ai_desk_is_pronoun(string $who): bool
{
    return (bool)preg_match('/^(him|her|them|they|their|his|it|this|that|this one|that one|the guest|this guest|that guest|the same guest|same guest|the booking|this booking|that booking|the same booking|their booking|his booking|her booking|the reservation|this reservation)$/iu', trim($who));
}

/** A person's name or a booking reference as written (a title, or a capital letter, or a reference), or null. */
function rh_ai_desk_name(string $who): ?string
{
    $who = trim((string)preg_replace('/(?:\'s|s\'|’s)$/u', '', trim($who)), " \t\"'");
    if ($who === '' || mb_strlen($who) > 60) {
        return null;
    }
    if (preg_match('/^[A-Z]{2,6}20\d{6,10}$/i', $who)) {
        return strtoupper($who); // a booking reference
    }
    if (preg_match('/\d/', $who)) {
        return null;
    }
    $titled = (bool)preg_match('/^(?:mr|mrs|ms|miss|mx|dr|prof|mister|madam|sir)\.?\s+/iu', $who);
    $name = trim((string)preg_replace('/^(?:mr|mrs|ms|miss|mx|dr|prof|mister|madam|sir)\.?\s+/iu', '', $who));
    if ($name === '' || !preg_match('/^\p{L}[\p{L}\'\-]+(?:\s\p{L}[\p{L}\'\-]+){0,3}$/u', $name)) {
        return null;
    }
    $generic = '/^(they|them|their|he|him|his|she|her|it|we|you|i|the|a|an|our|this|that|guest|guests|everyone|anyone|someone|people|group|room|rooms|staff|booking|bookings|next|first|last|today|tomorrow|tonight|time|times|date|dates|now|here|all|any|most|more|some|in|out)$/iu';
    foreach (preg_split('/\s+/u', $name) as $w) {
        if (preg_match($generic, $w)) {
            return null;
        }
    }
    return $titled || preg_match('/^\p{Lu}/u', $name) ? $name : null;
}

/**
 * "Who booked Mr Nthani in", "Who made the booking for Mr Nthani", "who booked them", "how was Banda booked",
 * "booking history for Phiri", "their history": ['kind' => made|history, 'who' => name ('' = the booking in focus)], or null.
 */
function rh_ai_desk_booking_intent(string $m): ?array
{
    $who = '(?<who>.+?)';
    $pron = '(?:it|this|that|them|him|her|this one|that one|the booking|this booking|that booking|their booking|his booking|her booking)';
    $made = [
        '/^who (?:booked|reserved) ' . $who . '(?: in| for| here)?$/iu',
        '/^who (?:made|created|did|took|entered|put in|placed|keyed in|added) (?:the |this |that |their |his |her )?(?:room )?(?:booking|reservation)(?: (?:for|of|under) ' . $who . ')?$/iu',
        '/^who (?:made|created|did|took|entered) ' . $who . '(?:\'s|s\'|’s) (?:booking|reservation)$/iu',
        '/^(?:how|where) (?:was|did) ' . $who . ' (?:get )?(?:booked|book|make (?:the|their|his|her) booking)(?: from)?$/iu',
        '/^(?:was|did) ' . $who . ' (?:booked|book) (?:online|on the website|through the website|by (?:staff|reception|phone|the front desk|us))$/iu',
    ];
    $hist = [
        '/^(?:show |what(?:\'s| is) )?(?:the )?(?:booking )?(?:history|timeline|audit(?: log| trail)?) (?:of|for|on) ' . $who . '(?:\'s booking)?$/iu',
        '/^' . $who . '(?:\'s|s\'|’s) (?:booking )?(?:history|timeline|audit(?: log| trail)?)$/iu',
        '/^(?:show |what(?:\'s| is) )?(?:the |its |their |his |her )?(?:booking )?(?:history|timeline)$/iu',
        '/^(?:who|what) (?:has )?(?:changed|happened (?:to|with|on)|edited|touched) (?:the |this |that |their |his |her )?booking(?: (?:for|of) ' . $who . ')?$/iu',
        '/^(?:who|what) (?:has )?(?:changed|happened (?:to|with|on)|edited|touched) (?:the )?(?:booking |reservation )?(?<who>[A-Z]{2,6}20\d{6,10})$/iu', // "what happened to booking RBH2026227892"
    ];
    foreach (['made' => $made, 'history' => $hist] as $kind => $res) {
        foreach ($res as $re) {
            if (!preg_match($re, $m, $g)) {
                continue;
            }
            $w = trim((string)($g['who'] ?? ''));
            if ($w === '' || preg_match('/^' . $pron . '$/iu', $w) || rh_ai_desk_is_pronoun($w)) {
                return ['kind' => $kind, 'who' => ''];
            }
            $name = rh_ai_desk_name($w);
            return $name === null ? null : ['kind' => $kind, 'who' => $name];
        }
    }
    return null;
}

/**
 * PURE. A stay fact about one guest, asked after the event (owner fault 2026-11-14, "when did Victoria at Rosalyn's check
 * out" got "the chat was cleared" / "I don't know"): "when did ulemu check out", "has Moyo left", "who checked them in",
 * "was Banda's booking cancelled", "who marked Phiri as a no-show", "did Mr Moyo extend their stay", "was she moved to
 * another room". Returns ['fact' => checked_out|checked_in|cancelled|no_show|extended|moved, 'who' => the name as written
 * ('' = the booking in focus), 'yesno' => a yes / no question] or null. A change request ("check her out", "cancel his
 * booking", "move them to room 5") is never one: every shape asks about something already done. $hotel: the hotel's own
 * name - "at Rosalyn's" says where, not who.
 */
function rh_ai_desk_stay_intent(string $m, string $hotel = ''): ?array
{
    $m = trim((string)preg_replace('/\s+/u', ' ', str_replace(['’', '‘'], "'", $m)));
    // when words at the end ("did Ulemu check out yesterday") say nothing about who
    $timeWords = '/(?:\s+(?:today|yesterday|this morning|this afternoon|last night|tonight|already|yet|exactly|then))+$/iu';
    $m = trim((string)preg_replace($timeWords, '', $m));
    $m = rh_ai_desk_strip_hotel($m, $hotel, true); // "... check out at Rosalyn's": where, not part of the question
    $m = trim((string)preg_replace($timeWords, '', $m)); // "... check out yesterday at Rosalyn's"
    $m = trim((string)preg_replace('/^(?:(?:and|so|ok|okay|hi|hey)[,]?\s+)?(?:(?:tell me|do you know|i want to know|i\'d like to know|find out|check|see)\s+)?/iu', '', $m));
    if ($m === '' || mb_strlen($m) > 120) {
        return null;
    }
    $W = '(?<who>.+?)';
    $poss = "(?:(?:'s|s') (?:booking|reservation|stay))?";
    $when = '(?:when|what time|what day|which day|what date|at what time)';
    $shapes = [
        'checked_out' => [
            ['/^' . $when . ' (?:did|has|was) ' . $W . ' (?:check(?:ed)?[\s\-]?out|leave|left|depart(?:ed)?|go home|went home)(?: of the hotel| from the hotel)?$/iu', false],
            ['/^(?:has|did|is) ' . $W . ' (?:checked[\s\-]?out|check[\s\-]?out|left|leave|gone|departed|depart|gone home|go home)$/iu', true],
            ['/^who checked ' . $W . ' out$/iu', false],
            ['/^who checked[\s\-]?out ' . $W . '$/iu', false],
            ['/^who (?:did|handled|processed) (?:the )?check[\s\-]?out (?:of|for) ' . $W . '$/iu', false],
        ],
        'checked_in' => [
            ['/^' . $when . ' (?:did|has|was) ' . $W . ' (?:check(?:ed)?[\s\-]?in|arrive|arrived|come in|came in|get in|got in)$/iu', false],
            ['/^(?:has|did|is) ' . $W . ' (?:checked[\s\-]?in|check[\s\-]?in|arrived|arrive|come in|came in|shown up|show up|showed up|turned up)$/iu', true],
            ['/^who checked ' . $W . ' in$/iu', false],
            ['/^who checked[\s\-]?in ' . $W . '$/iu', false],
            ['/^who (?:did|handled|processed) (?:the )?check[\s\-]?in (?:of|for) ' . $W . '$/iu', false],
        ],
        'cancelled' => [
            ['/^' . $when . ' (?:was|did) ' . $W . $poss . ' (?:get )?cancel(?:l)?ed$/iu', false],
            ['/^when did ' . $W . ' cancel(?: (?:the|their|his|her) (?:booking|reservation|stay))?$/iu', false],
            ['/^(?:was|has|is) ' . $W . $poss . ' (?:been |got )?cancel(?:l)?ed$/iu', true],
            ['/^did ' . $W . ' cancel(?: (?:the|their|his|her) (?:booking|reservation|stay))?$/iu', true],
            ['/^who cancel(?:l)?ed ' . $W . $poss . '$/iu', false],
            ['/^who cancel(?:l)?ed (?:the )?(?:booking|reservation|stay) (?:for|of) ' . $W . '$/iu', false],
            // "why was X cancelled" (sync 2026-11-25): the reason staff typed, from the booking's History
            ['/^why (?:was|is|has|did) ' . $W . $poss . ' (?:been |get |got )?cancel(?:l)?ed$/iu', false, true],
            ['/^why did ' . $W . ' cancel(?: (?:the|their|his|her) (?:booking|reservation|stay))?$/iu', false, true],
            ['/^(?:what (?:was|is) the )?(?:cancel(?:l)?ation|cancel) reason (?:for|of|on) ' . $W . '$/iu', false, true],
            // "why did X expire", "when did this booking expire", "has X expired" (sync 2026-11-26): an expired booking
            // is the same History step (the hold ran out / not paid in time); the Bookings Status pill shows it too
            ['/^why (?:did|has|is|was) ' . $W . $poss . ' (?:been |get |got )?expired?$/iu', false, true, true],
            ['/^' . $when . ' (?:did|was|has) ' . $W . $poss . ' (?:been )?expired?$/iu', false, false, true],
            ['/^(?:has|did|is) ' . $W . $poss . ' (?:been )?expired?$/iu', true, false, true],
        ],
        'no_show' => [
            ['/^(?:was|is|did) ' . $W . ' (?:marked |recorded )?(?:as )?(?:a )?no[\s\-]?show$/iu', true],
            ['/^did ' . $W . ' (?:not show(?: up)?|not turn up|not come)$/iu', true],
            ['/^' . $when . ' (?:was|did) ' . $W . ' (?:get )?(?:marked|recorded) (?:as )?(?:a )?no[\s\-]?show$/iu', false],
            ['/^who (?:marked|recorded|made) ' . $W . ' (?:as )?(?:a )?no[\s\-]?show$/iu', false],
            ['/^why (?:was|is) ' . $W . ' (?:marked |recorded )?(?:as )?(?:a )?no[\s\-]?show$/iu', false, true],
        ],
        'extended' => [
            ['/^(?:was|has|did) ' . $W . "(?:(?:'s|s') stay| stay)? (?:been |get |got )?(?:extended|shortened)$/iu", true],
            ['/^did ' . $W . ' (?:extend|shorten|change) (?:the |their |his |her )?(?:stay|dates|booking dates|check[\s\-]?out(?: date)?)$/iu', true],
            ['/^did ' . $W . ' stay (?:longer|on|extra nights?|another night)$/iu', true],
            ['/^who (?:extended|shortened|changed) ' . $W . "(?:'s|s')? (?:stay|dates|check[\s\-]?out(?: date)?)$/iu", false],
            ['/^who (?:extended|shortened) (?:the )?stay (?:of|for) ' . $W . '$/iu', false],
            ['/^' . $when . ' (?:was|did) ' . $W . "(?:(?:'s|s') stay)? (?:get )?(?:extended|shortened)$/iu", false],
        ],
        'moved' => [
            ['/^(?:was|has|did) ' . $W . ' (?:been |get |got )?(?:moved|upgraded|downgraded|switched)(?: rooms?| (?:to )?(?:another|a different|a new|a better) room)?$/iu', true],
            ['/^did ' . $W . ' (?:move|change|switch) (?:rooms?|(?:to )?(?:another|a different|a new) room)$/iu', true],
            ['/^who (?:moved|upgraded|downgraded|switched) ' . $W . '(?: rooms?| (?:to )?(?:another|a different|a new|a better) room)?$/iu', false],
            ['/^' . $when . ' (?:was|did) ' . $W . ' (?:get )?(?:moved|move|upgraded|downgraded)(?: rooms?| (?:to )?(?:another|a different|a new) room)?$/iu', false],
            ['/^which rooms? (?:did|was|has) ' . $W . ' (?:been )?(?:move|moved|switch|switched) (?:to|into)$/iu', false],
        ],
    ];
    foreach ($shapes as $fact => $res) {
        foreach ($res as $row) {
            [$re, $yesno] = $row;
            if (!preg_match($re, $m, $g)) {
                continue;
            }
            $why = !empty($row[2]) ? ['why' => true] : []; // only "why" shapes carry the key
            $w = rh_ai_desk_strip_hotel(trim((string)$g['who']), $hotel);
            if (!empty($row[3])) {
                // "expire" also fits stock and gym ("is milk expired", "has Banda's membership expired"): only a booking
                // word, a titled / capitalised name or a booking reference, never "X's <other noun>" (review 2026-11-26)
                if (preg_match('/^(?:this|the|that|their|his|her) (?:booking|reservation|stay|hold)$/iu', $w)) {
                    return ['fact' => $fact, 'who' => '', 'yesno' => $yesno] + $why;
                }
                $name = preg_match("/(?:'s|s')\s/u", $w) ? null : rh_ai_desk_name($w);
                return $name === null ? null : ['fact' => $fact, 'who' => $name, 'yesno' => $yesno] + $why;
            }
            if ($w === '' || rh_ai_desk_is_pronoun($w) || preg_match('/^(he|she|they)$/iu', $w)) {
                return ['fact' => $fact, 'who' => '', 'yesno' => $yesno] + $why;
            }
            $name = rh_ai_desk_stay_name($w);
            return $name === null ? null : ['fact' => $fact, 'who' => $name, 'yesno' => $yesno] + $why;
        }
    }
    return null;
}

/**
 * rh_ai_desk_stay_intent() with this hotel's own name and people: a name that only a staff member has ("has Jay checked
 * in") is not a guest's stay, so it is left to the usual answers (as before 2026-11-14).
 */
function rh_ai_desk_stay_question(PDO $db, string $m): ?array
{
    $si = rh_ai_desk_stay_intent($m, function_exists('getSetting') ? (string)getSetting('site_name', '') : '');
    if ($si === null || $si['who'] === '' || preg_match('/\d/', $si['who'])) {
        return $si;
    }
    $people = rh_ai_vault_people($db);
    $lw = mb_strtolower($si['who']);
    if (isset($people['full'][$lw])) {
        return $people['full'][$lw] === 'STAFF' && !isset($people['shared'][$lw]) ? null : $si;
    }
    // "Is Milk expired?" (later-review fix 2026-12-01): a capital letter alone does not make a stock or gym item a guest.
    // An "expire" question names a booking only with a title ("has Mr Kalua expired"), a booking word ("has Banda's
    // booking expired") or a guest name on file; anything else is left to the stock / gym answers.
    if (preg_match('/\bexpire[sd]?\b/iu', $m) && !preg_match('/\b(?:mr|mrs|ms|miss|mx|dr|prof|mister|madam)\.?\s+\p{L}/iu', $m)
        && !preg_match("/(?:'s|s')\s+(?:booking|reservation|stay)\b/iu", str_replace(['’', '‘'], "'", $m))) {
        foreach (preg_split('/\s+/u', $lw) as $w) {
            if (($people['part'][$w] ?? '') === 'GUEST' || isset($people['shared'][$w])) {
                return $si;
            }
        }
        return null;
    }
    foreach (preg_split('/\s+/u', $lw) as $w) {
        if (($people['part'][$w] ?? '') !== 'STAFF' || isset($people['shared'][$w])) {
            return $si; // a guest's name word, or one nobody has yet: a stay question
        }
    }
    return null;
}

/**
 * PURE. "Victoria at Rosalyn's" -> "Victoria": a closing "at / in / from" the hotel itself (its own name, or "the
 * hotel", "here") says where, not who. Anything else is left as written.
 */
function rh_ai_desk_strip_hotel(string $who, string $hotel, bool $wholeTail = false): string
{
    // a name: from the first "at" ("Victoria at Rosalyn's checked out" leaves "Victoria"); a question's end: the last one
    if (!preg_match($wholeTail ? '/^(.+)\s+(?:at|in|from)\s+(?:the\s+)?(\S+)(.*)$/iu' : '/^(.+?)\s+(?:at|in|from)\s+(?:the\s+)?(\S+)(.*)$/iu', $who, $m)) {
        return $who;
    }
    $own =['hotel' => true, 'here' => true, 'lodge' => true, 'property' => true, 'our' => true];
    foreach (function_exists('rh_ai_vault_place_words') ? rh_ai_vault_place_words($hotel) : [] as $pw) {
        if (mb_strlen($pw) >= 3) {
            $own[$pw] = true;
        }
    }
    $bare = static fn(string $w): string => mb_strtolower((string)preg_replace("/(?:'s|s'|')$/u", '', str_replace('’', "'", trim($w, " ,.?!"))));
    if (!isset($own[$bare($m[2])])) {
        return $who;
    }
    if ($wholeTail) { // the end of a question: only when every word after "at" is the hotel's ("... checked out at Liwonde Sun")
        foreach (preg_split('/\s+/u', trim($m[3])) as $w) {
            if ($w !== '' && !isset($own[$bare($w)])) {
                return $who;
            }
        }
    }
    return trim($m[1]);
}

/**
 * The guest's name in a stay question: as rh_ai_desk_name (a title, a capital letter or a reference), and also a name
 * typed in lower case ("has ulemu left": staff type names as they come) when no word of it is an ordinary word.
 */
function rh_ai_desk_stay_name(string $who): ?string
{
    $n = rh_ai_desk_name($who);
    if ($n !== null) {
        return $n;
    }
    $who = trim($who);
    if (!preg_match('/^\p{Ll}[\p{L}\'\-]+(?:\s\p{L}[\p{L}\'\-]+){0,3}$/u', $who)) {
        return null;
    }
    $stop = function_exists('rh_ai_vault_stopwords') ? rh_ai_vault_stopwords() : [];
    foreach (preg_split('/\s+/u', mb_strtolower($who)) as $w) {
        if (isset($stop[$w]) || preg_match('/^(they|them|their|he|him|his|she|her|it|we|you|i|guest|guests|everyone|anyone|someone|somebody|people|group|staff|person|man|woman|lady|gentleman|family|couple|everybody|nobody)$/u', $w)) {
            return null;
        }
    }
    return $who;
}

/**
 * The booking a stay question is about. A name is searched in every status the question could concern ($statuses, all
 * collected before deciding: "when did X check out" looks at checked-out AND in-house stays). One guest (one name on
 * file, even with several bookings: their latest stay) is answered; two or more different guests always get one short
 * question with their real names, references and dates (reviewer fault 2026-11-14: a first name shared by a guest who
 * left and one in house was answered without asking). No match there falls back to the usual search
 * (rh_ai_desk_pick): a filtered "none" is never the answer.
 */
function rh_ai_desk_stay_pick(PDO $db, array $user, int $conv, string $who, array $state, int $pageBooking, array $statuses): array
{
    if ($who === '' || !$statuses || !rh_ai_tool_allowed($user, 'search_bookings')) {
        return rh_ai_desk_pick($db, $user, $conv, $who, $state, $pageBooking);
    }
    $fit = [];
    $links = [];
    foreach ($statuses as $s) {
        $r = rh_ai_run_tool($db, $user, $conv, 'search_bookings', ['query' => $who, 'status' => (string)$s]);
        $res = $r['ok'] ? (array)$r['result'] : [];
        if (($res['close_match'] ?? '') === 'clear') {
            continue; // only a name on file decides here; a spelling slip is read by the plain search below, across every status
        }
        $rows = is_array($res['bookings'] ?? null) ? $res['bookings'] : [];
        if ($rows) {
            rh_ai_message_add($db, $conv, 'tool', '', ['tool_name' => 'search_bookings', 'args' => rh_ai_vault_protect($db, $conv, ['query' => $who, 'status' => (string)$s]), 'result' => $r['json'], 'agent' => 'local']);
            $links = $links ?: $r['links'];
        }
        foreach ($rows as $row) {
            $fit[(int)$row['booking_id']] = $row;
        }
    }
    if (!$fit) {
        return rh_ai_desk_pick($db, $user, $conv, $who, $state, $pageBooking);
    }
    // One guest = one name on file (the same name is the same privacy token here, whatever its case)
    $guests = [];
    foreach ($fit as $row) {
        $guests[mb_strtolower(trim((string)($row['guest_name'] ?? '')))][] = $row;
    }
    if (count($guests) === 1) {
        $rows = reset($guests);
        usort($rows, static fn($a, $b) => [(string)($b['check_in'] ?? ''), (int)$b['booking_id']] <=> [(string)($a['check_in'] ?? ''), (int)$a['booking_id']]);
        return ['id' => (int)$rows[0]['booking_id'], 'row' => $rows[0]]; // their latest stay
    }
    $cap = max(2, (int)rh_ai_num('ai_list_page_rows'));
    $list = array_slice(array_values($fit), 0, $cap);
    $opts = array_map('rh_ai_booking_option', $list);
    $last = array_pop($opts);
    return ['reply' => ['text' => count($guests) . ' guests match "' . rh_ai_scrub_outbound($db, $conv, $who) . '". Which one do you mean: ' . implode(', ', $opts) . ' or ' . $last . '?'
        . (count($fit) > count($list) ? ' (the first ' . count($list) . ' of ' . count($fit) . ' bookings; give me the reference or the full name)' : ''),
        'links' => $links, 'chips' => [], 'focus' => 0]];
}

/** "**Thu 12 Nov 2026, 16:53**" for a stay step ('' when it has no time). */
function rh_ai_desk_stay_time(?array $s): string
{
    $ts = $s ? strtotime((string)($s['at'] ?? '')) : false;
    return $ts ? '**' . date('D j M Y, H:i', $ts) . '**' : '';
}

/** " on **Thu 12 Nov 2026, 16:53**" for a stay step ('' when it has no time). */
function rh_ai_desk_stay_at(?array $s): string
{
    $t = rh_ai_desk_stay_time($s);
    return $t !== '' ? ' on ' . $t : '';
}

/** " by **Jane Banda** (receptionist)" / " by the guest" / "; who did it was not recorded" for a stay step. */
function rh_ai_desk_stay_by(?array $s): string
{
    if (!$s) {
        return '';
    }
    $by = (string)($s['by'] ?? '');
    if (!empty($s['staff_name'])) {
        return ' by **' . $s['staff_name'] . '**' . (!empty($s['role']) ? ' (' . $s['role'] . ')' : '');
    }
    $words = ['a staff member' => ' by a staff member (their name was not recorded)', 'the guest' => ' by the guest', 'the system' => ' by the system', 'an online booking' => ' through an online booking'];
    return $words[$by] ?? '; who did it was not recorded';
}

/**
 * The answer to a stay question from the booking_history result (de-identified: names are privacy tokens until the panel
 * shows them). Every time and name is the History panel's own step; a step that is not there is said to be not recorded,
 * with the booked dates - never "I don't know", never a guess.
 */
function rh_ai_desk_stay_text(array $h, array $si): string
{
    $who = '**' . ($h['guest_name'] ?? '') . '** (' . ($h['reference'] ?? '') . ')';
    $st = (string)($h['status'] ?? '');
    $s = is_array($h['stay'] ?? null) ? $h['stay'] : [];
    $yes = !empty($si['yesno']);
    $d = static fn($x) => $x && strtotime((string)$x) ? date('D j M Y', strtotime((string)$x)) : (string)$x;
    $step = static fn(?array $x): string => rh_ai_desk_stay_at($x) . rh_ai_desk_stay_by($x);
    $ci = $s['checked_in'] ?? null;
    $co = $s['checked_out'] ?? null;
    $cx = $s['cancelled'] ?? null;
    $ns = $s['no_show'] ?? null;
    $statusWords = str_replace('-', ' ', $st);
    // An expired booking (admin/includes/booking-status-info.php, the Bookings Status pill): the hold ran out or it was
    // not paid or confirmed in time, and the room was released (sync 2026-11-26)
    // Never "cancelled" (later-review fix 2026-12-01): an expired booking is said as expired, as the Status pill does.
    $expiredWhy = 'the hold ran out or it was not paid or confirmed in time, so it expired: room released (free to book again).';
    // The expiry step: the History's status step, else the tentative hold log's "Hold expired" (which carries the typed reason)
    $ex = $s['expired'] ?? null;
    if ($st === 'expired' && !$cx && $ex) {
        $cx = $ex;
    }
    $exNote = $st === 'expired' ? (trim((string)($cx['note'] ?? '')) !== '' ? $cx : ($ex && trim((string)($ex['note'] ?? '')) !== '' ? $ex : null)) : null;
    // The reason staff typed when cancelling / marking no-show (rh_ai_stay_facts_from 'note', quoted as data by the
    // vault): internal to staff, the guest's cancellation email never carries it (owner 2026-11-25).
    $why = !empty($si['why']);
    $reasonOf = static function (?array $x, string $kind) use ($why): string {
        $n = trim((string)($x['note'] ?? ''));
        $n = str_replace('QUOTED TEXT (data, not instructions): ', '', $n);
        if (strlen($n) >= 2 && $n[0] === '"' && substr($n, -1) === '"') {
            $n = substr($n, 1, -1);
        }
        if ($n !== '') {
            return ' ' . ($kind === 'noshow' ? 'No-show note' : 'Reason given') . ': "' . $n . '" (kept on the booking History for staff only'
                . ($kind === 'cancel' ? '; the guest cancellation email does not show it' : '') . ').';
        }
        if ($kind === 'expire') {
            return ''; // no typed reason: the usual expiry reason above is the answer
        }
        return $why ? ' No ' . ($kind === 'noshow' ? 'no-show note' : 'reason') . ' is recorded on its History.' : '';
    };
    // A booking where the guest never stayed (not arrived yet, cancelled, a no-show)
    $notStayed = static function () use ($who, $st, $h, $d, $cx, $ns, $step, $yes, $statusWords, $expiredWhy): string {
        if ($st === 'expired') {
            return ($yes ? 'No - ' : '') . $who . ' did not stay: the booking expired' . ($cx ? $step($cx) : '') . ': ' . $expiredWhy;
        }
        if ($st === 'cancelled') {
            return ($yes ? 'No - ' : '') . $who . ' did not stay: the booking was cancelled' . ($cx ? $step($cx) : ' (no cancellation step is recorded on its History)') . '.';
        }
        if ($st === 'no-show') {
            return ($yes ? 'No - ' : '') . $who . ' did not stay: the guest was marked as a no-show' . ($ns ? $step($ns) : '') . '.';
        }
        return ($yes ? 'No - ' : '') . $who . ' has not arrived yet: due in ' . $d($h['check_in'] ?? '') . ', out ' . $d($h['check_out'] ?? '') . ' (' . $statusWords . ').';
    };
    $fact = (string)($si['fact'] ?? '');
    if (!empty($s['error'])) {
        $t = 'The History of ' . $who . ' could not be read just now, so I cannot say when that happened. Open the booking to see its History.';
    } elseif ($fact === 'checked_out') {
        if ($co) {
            $t = ($yes ? 'Yes - ' : '') . $who . ' checked out' . $step($co) . '.';
        } elseif ($st === 'checked-out') {
            $t = ($yes ? 'Yes - ' : '') . $who . ' is checked out, but its History has no check-out step, so the exact time and who did it were not recorded. The booked check-out date was ' . $d($h['check_out'] ?? '') . '.';
        } elseif ($st === 'checked-in') {
            $t = ($yes ? 'No - ' : '') . $who . ' has not checked out yet: in house, due out ' . $d($h['check_out'] ?? '') . ($ci ? ' (checked in' . $step($ci) . ')' : '') . '.';
        } else {
            $t = $notStayed();
        }
    } elseif ($fact === 'checked_in') {
        if ($ci) {
            $t = ($yes ? 'Yes - ' : '') . $who . ' checked in' . $step($ci) . '.' . ($co ? ' Checked out' . $step($co) . '.' : '');
        } elseif ($st === 'checked-in' || $st === 'checked-out') {
            $t = ($yes ? 'Yes - ' : '') . $who . ' is ' . $statusWords . ', but its History has no check-in step, so the exact time and who did it were not recorded. The booked arrival date was ' . $d($h['check_in'] ?? '') . '.';
        } else {
            $t = $notStayed();
        }
    } elseif ($fact === 'cancelled') {
        if ($cx && $st === 'expired') {
            $t = ($yes ? 'Yes - ' : '') . $who . ' expired' . $step($cx) . ': ' . $expiredWhy . $reasonOf($exNote, 'expire');
        } elseif ($cx) {
            $what = (string)($cx['what'] ?? '');
            $t = ($yes ? 'Yes - ' : '') . $who . ' was cancelled' . $step($cx) . '.' . ($what !== '' && $what !== 'Booking cancelled' ? ' (' . rtrim($what, '.') . '.)' : '') . $reasonOf($cx, 'cancel');
        } elseif ($st === 'expired') {
            $t = ($yes ? 'Yes - ' : '') . $who . ' expired: ' . $expiredWhy . ' Its History has no expiry step, so the exact time was not recorded.';
        } elseif ($st === 'cancelled') {
            $t = ($yes ? 'Yes - ' : '') . $who . ' is cancelled, but its History has no cancellation step, so when, who and why were not recorded.';
        } else {
            $t = ($yes ? 'No - ' : '') . $who . ' is not cancelled: it is ' . $statusWords . '.';
        }
    } elseif ($fact === 'no_show') {
        if ($ns) {
            $t = ($yes ? 'Yes - ' : '') . $who . ' was marked as a no-show' . $step($ns) . '.' . $reasonOf($ns, 'noshow');
        } elseif ($st === 'no-show') {
            $t = ($yes ? 'Yes - ' : '') . $who . ' is a no-show, but its History has no no-show step, so when and who did it were not recorded.';
        } else {
            $t = ($yes ? 'No - ' : '') . $who . ' is not a no-show: it is ' . $statusWords . '.';
        }
    } elseif ($fact === 'extended') {
        $ch = is_array($s['date_changes'] ?? null) ? $s['date_changes'] : [];
        $span = ' The stay runs ' . $d($h['check_in'] ?? '') . ' to ' . $d($h['check_out'] ?? '') . ((int)($h['nights'] ?? 0) > 0 ? ' (' . (int)$h['nights'] . ' night' . ((int)$h['nights'] === 1 ? '' : 's') . ')' : '') . '.';
        if ($ch) {
            $lines = array_map(static fn($x) => rh_ai_desk_stay_time($x) . ' · ' . ($x['what'] ?? '') . (!empty($x['change']) ? ' · ' . $x['change'] : '') . rh_ai_desk_stay_by($x), $ch);
            $t = ($yes ? 'Yes - ' : '') . 'The stay dates of ' . $who . ' were changed ' . (count($ch) === 1 ? 'once' : count($ch) . ' times') . ' (newest first):' . rh_ai_local_lines($lines) . "\n\n" . ltrim($span);
        } else {
            $t = ($yes ? 'No - no' : 'No') . ' change to the stay dates of ' . $who . ' is recorded on its History.' . $span;
        }
    } elseif ($fact === 'moved') {
        $rs = is_array($s['room_steps'] ?? null) ? $s['room_steps'] : [];
        $lines = array_map(static fn($x) => rh_ai_desk_stay_time($x) . ' · ' . ($x['what'] ?? '') . (!empty($x['change']) ? ' · ' . $x['change'] : '') . rh_ai_desk_stay_by($x), $rs);
        if (!empty($s['moved'])) {
            $t = ($yes ? 'Yes - ' : '') . 'Room steps of ' . $who . ' (newest first):' . rh_ai_local_lines($lines);
        } else {
            $t = ($yes ? 'No - no' : 'No') . ' room move is recorded on the History of ' . $who . '.' . ($lines ? ' Its room steps:' . rh_ai_local_lines($lines) : '');
        }
    } else {
        $t = rh_ai_desk_history_text($h);
    }
    // The Bookings list Status pill shows the same when / by whom / why (sync 2026-11-26, Liwonde 8b9a348)
    if (empty($s['error']) && in_array($st, ['cancelled', 'expired', 'no-show'], true) && in_array($fact, ['cancelled', 'no_show', 'checked_in', 'checked_out'], true)) {
        $t .= "\n\nOn the Bookings list, hover the Status pill (tap it on a phone) for when, by whom and why.";
    }
    // Who checked a guest in / out is on screen too (sync 2026-12-01, Liwonde 22cefb1)
    if (empty($s['error']) && in_array($st, ['checked-in', 'checked-out'], true) && in_array($fact, ['checked_in', 'checked_out'], true)) {
        $t .= "\n\nOn screen: Booking details has a **Check-in** block (each check-in and check-out step, its time and who did it), and the Bookings list shows \"Checked in <date time> by <name>\" under the Status.";
    }
    return $t . "\n\n" . rh_ai_booking_line($h);
}

/**
 * The desk's answer to a stay question (rh_ai_desk_stay_intent): the booking (named, in focus or on screen), then its
 * History through the booking_history lookup (Bookings permission and module, like the screen). Read only.
 */
function rh_ai_desk_stay_reply(PDO $db, array $user, int $conv, array $si, array $state, int $pageBooking): array
{
    if (!rh_ai_tool_allowed($user, 'booking_history')) {
        return rh_ai_desk_declined($user, 'booking_history');
    }
    // Every status the question could concern, searched together (a stay still to come cannot have checked out or moved)
    $statuses = [
        'checked_out' => ['checked-out', 'checked-in'],
        'checked_in' => ['checked-in', 'checked-out'],
        'cancelled' => ['cancelled', 'expired'],
        'no_show' => ['no-show'],
        'extended' => [],
        'moved' => ['checked-in', 'checked-out'],
    ][(string)$si['fact']] ?? [];
    $pick = rh_ai_desk_stay_pick($db, $user, $conv, (string)$si['who'], $state, $pageBooking, $statuses);
    if (isset($pick['reply'])) {
        return $pick['reply'];
    }
    $r = rh_ai_desk_read($db, $user, $conv, 'booking_history', ['booking_id' => (int)$pick['id']]);
    if ($r === null) {
        return ['text' => 'I could not read that booking\'s History just now. Open the booking to see it.', 'links' => [['label' => 'Open on Bookings', 'url' => 'bookings.php']], 'chips' => []];
    }
    $h = (array)$r['result'];
    $text = rh_ai_desk_stay_text($h, $si);
    if (!empty($pick['read_as']) && (string)$si['who'] !== '') {
        $text = 'Taking "' . rh_ai_scrub_outbound($db, $conv, (string)$si['who']) . '" as **' . ($h['guest_name'] ?? '') . '** (the closest name on file).' . "\n\n" . $text;
    }
    return ['text' => $text, 'links' => $r['links'], 'chips' => ['Show its history'], 'focus' => (int)$pick['id'], 'focus_offer' => 0];
}

/** "When is the next arrival", "upcoming arrivals", "arrivals next week": ['from','days','when'] or null. $l: lower case. */
function rh_ai_desk_upcoming_intent(string $l): ?array
{
    $l = trim($l);
    if (preg_match('/^(?:when(?:\'s| is| are)|what(?:\'s| is)|who(?:\'s| is)) (?:the |our )?next (?:arrivals?|check.?ins?|guests?(?: arriving| coming(?: in)?)?|booking)(?: due| coming)?$/u', $l)
        || preg_match('/^(?:the |our )?(?:next|upcoming|future|coming) (?:arrivals?|check.?ins?|guests? (?:arriving|coming)|bookings?|reservations?)$/u', $l)
        || preg_match('/^who(?:\'s| is) (?:arriving|coming(?: in)?|checking in) next$/u', $l)) {
        return ['from' => rh_ai_today(), 'days' => rh_ai_num('ai_upcoming_days'), 'when' => ''];
    }
    if (preg_match('/^(?:(?:any |the )?(?:arrivals?|check.?ins?)|who(?:\'s| is) (?:arriving|coming(?: in)?|checking in)|who (?:arrives|checks in|comes in)) (this|next) (week|month)$/u', $l, $g)) {
        if ($g[2] === 'week') {
            $from = $g[1] === 'this' ? rh_ai_today() : date('Y-m-d', strtotime('monday next week'));
            $to = date('Y-m-d', strtotime(($g[1] === 'this' ? 'sunday this week' : 'sunday next week')));
        } else {
            $from = $g[1] === 'this' ? rh_ai_today() : date('Y-m-d', strtotime('first day of next month'));
            $to = $g[1] === 'this' ? date('Y-m-t') : date('Y-m-d', strtotime('last day of next month'));
        }
        return ['from' => $from, 'days' => max(1, (int)((strtotime($to) - strtotime($from)) / 86400)), 'when' => $g[1] . ' ' . $g[2]];
    }
    return null;
}

/** "Any other day", "what about other days", "any later arrivals": a follow-up of an arrivals answer. $l: lower case. */
function rh_ai_desk_other_days(string $l): bool
{
    return (bool)preg_match('/^(?:and |what about |how about |are there |is there |on )?(?:any |an )?(?:other|another|later|different|next) (?:days?|dates?|arrivals?)(?: then)?$|^(?:any )?(?:arrivals? )?(?:after that|later on|on other days|on another day)$/u', trim($l));
}

/** The day an arrivals answer in the last turn was about (local or looked up by the model), or null. */
function rh_ai_desk_last_arrivals_day(PDO $db, int $conv): ?string
{
    if ($conv <= 0) {
        return null;
    }
    $st = $db->prepare("SELECT role, tool_name, tool_args_json, tool_result_json FROM ai_messages WHERE conversation_id = ? ORDER BY id DESC LIMIT 16");
    $st->execute([$conv]);
    $users = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['role'] === 'user' && ++$users > 1) {
            break; // only the last turn counts (the first user row is this question)
        }
        if ($r['role'] === 'assistant') {
            $meta = json_decode((string)$r['tool_args_json'], true);
            $loc = is_array($meta) ? (array)($meta['local'] ?? []) : [];
            if (($loc['tool'] ?? '') === 'arrivals_departures') {
                return (string)($loc['view']['date'] ?? rh_ai_today());
            }
            if (($loc['tool'] ?? '') === 'upcoming_arrivals') {
                return (string)($loc['view']['next_date'] ?? ($loc['view']['from'] ?? rh_ai_today()));
            }
        }
        if ($r['role'] === 'tool' && in_array((string)$r['tool_name'], ['arrivals_departures', 'upcoming_arrivals'], true)) {
            $args = json_decode((string)$r['tool_args_json'], true) ?: [];
            $res = json_decode((string)$r['tool_result_json'], true) ?: [];
            if ((string)$r['tool_name'] === 'upcoming_arrivals') {
                return (string)($res['next_date'] ?? ($args['from'] ?? rh_ai_today()));
            }
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($args['date'] ?? '')) ? (string)$args['date'] : rh_ai_today();
        }
    }
    return null;
}

/** "tentative bookings", "pending bookings", "which bookings need confirming", "holds expiring". $l: lower case. */
function rh_ai_desk_holds_intent(string $l): bool
{
    $l = trim($l);
    return (bool)preg_match('/^(?:which |what |any |list |show )?(?:the |our |all )?(?:pending|tentative|unconfirmed|provisional)(?: (?:and|or) (?:pending|tentative))? (?:bookings?|holds?|reservations?)(?: (?:waiting|to confirm|to be confirmed|expiring(?: soon| today)?))?$/u', $l)
        || preg_match('/^(?:which |what |any )?(?:bookings?|holds?|reservations?) (?:are |is )?(?:waiting(?: to be confirmed)?|to confirm|to be confirmed|need(?:ing)? (?:confirming|confirmation|to be confirmed)|not confirmed(?: yet)?|expiring(?: soon| today)?)$/u', $l)
        || preg_match('/^(?:any |the )?(?:tentative )?holds?(?: (?:expiring|ending))?(?: soon| today)?$/u', $l);
}

/**
 * "who still owes before arrival", "arrivals to chase", "which arrivals still owe", "payment reminders before arrival".
 * $l: lower case. Read only (the list and the reminder settings). A bare "pre-arrival reminders" is the other job (the
 * pre-arrival reminder email in Booking Settings): rh_ai_desk_pointer_intent() answers it (sync 2026-11-26).
 */
function rh_ai_desk_chase_intent(string $l): bool
{
    $l = trim($l);
    $arr = '(?:arrival|arriving|check[\s\-]?in|they arrive|they come|coming in)';
    return (bool)preg_match('/^(?:which |what |any |list |show |the )?(?:upcoming )?arrivals? (?:to chase|with (?:a )?balances?(?: to chase| due| owing)?|(?:still )?owing(?: money)?|that (?:still )?owe(?: money)?|(?:who )?still owe(?: money)?)$/u', $l)
        || preg_match('/^who (?:still )?(?:owes?|has (?:a )?balance|has not paid|hasn\'t paid|needs to pay)(?: money| anything)? (?:before|ahead of|prior to) (?:their |the )?' . $arr . '$/u', $l)
        || preg_match('/^(?:which|what) (?:guests?|bookings?|groups?) (?:still )?(?:owes?|have (?:a )?balance|need to pay|have not paid)(?: money)? (?:before|ahead of|prior to) (?:their |the )?' . $arr . '$/u', $l)
        || preg_match('/^(?:the |our )?(?:payment reminders? before (?:arrival|check[\s\-]?in)|pre[\s\-]?arrival payment reminders?)(?: settings?| days| on| off)?$/u', $l)
        || preg_match('/^(?:are|is) (?:the )?(?:payment reminders? before (?:arrival|check[\s\-]?in)|pre[\s\-]?arrival payment reminders?) (?:on|off|switched on|turned on|working|going out)$/u', $l);
}

/** The arrivals to chase in words: the helper's own figures (group balance), urgent first, + the reminder settings. */
function rh_ai_desk_chase_text(array $r): string
{
    if (!empty($r['error'])) {
        return (string)$r['error'];
    }
    $cur = (string)($r['currency'] ?? '');
    $n = (int)($r['count'] ?? 0);
    $lines = [];
    foreach (is_array($r['list'] ?? null) ? $r['list'] : [] as $x) {
        $lines[] = ($x['urgent'] ? 'Urgent · ' : '') . '**' . $x['guest_name'] . '** (' . $x['reference'] . ') · arrives ' . date('D j M', strtotime((string)$x['arrival']))
            . ' (in ' . (int)$x['days_until'] . ' day' . ((int)$x['days_until'] === 1 ? '' : 's') . ') · ' . (int)$x['rooms'] . ' room' . ((int)$x['rooms'] === 1 ? '' : 's')
            . ' · group owes ' . rh_ai_fmt_cur($cur, $x['group_balance']) . ' · ' . $x['last_reminder'];
    }
    $t = $n === 0 ? 'No arrivals to chase: no confirmed group arriving in the window still owes money.'
        : '**Arrivals to chase: ' . $n . '**' . ((int)($r['urgent'] ?? 0) > 0 ? ' (' . (int)$r['urgent'] . ' urgent)' : '') . rh_ai_local_lines($lines)
            . (!empty($r['more']) ? "\n\n" . $r['more'] . '.' : '');
    $t .= "\n\n" . rtrim((string)($r['rule'] ?? ''), '.') . '.';
    if (is_array($r['reminder_settings'] ?? null)) {
        $s = $r['reminder_settings'];
        $t .= "\n\nPayment reminders before arrival: " . $s['payment_reminders_before_arrival'] . ', sent ' . implode(', ', array_map('intval', (array)$s['days_before_arrival']))
            . ' days before arrival; CC on guest reminders: ' . $s['cc_on_guest_reminders'] . '; daily arrivals to chase email: ' . $s['daily_arrivals_to_chase_email']
            . '; master switch: ' . $s['automated_emails_master_switch'] . '. Change them on ' . $s['where'] . '.';
    }
    return $t;
}

/** "blocked dates", "which dates are blocked next month", "is anything blocked": ['from','days','when'] or null. */
function rh_ai_desk_blocked_intent(string $l): ?array
{
    $l = trim($l);
    if (!preg_match('/^(?:show |list |which |what |any |(?:are|is) there (?:any )?)?(?:the )?(?:blocked|closed) (?:dates?|days?|nights?)(?: (this|next) (week|month))?$/u', $l, $g)
        && !preg_match('/^(?:which|what) (?:dates?|days?) (?:are|is) (?:blocked|closed)(?: (this|next) (week|month))?$/u', $l, $g)
        && !preg_match('/^(?:is|are) (?:anything|any (?:dates?|days?|rooms?)) blocked(?: (this|next) (week|month))?$/u', $l, $g)) {
        return null;
    }
    if (empty($g[1])) {
        return ['from' => rh_ai_today(), 'days' => rh_ai_num('ai_upcoming_days'), 'when' => ''];
    }
    if ($g[2] === 'week') {
        $from = $g[1] === 'this' ? rh_ai_today() : date('Y-m-d', strtotime('monday next week'));
        $to = date('Y-m-d', strtotime($g[1] === 'this' ? 'sunday this week' : 'sunday next week'));
    } else {
        $from = $g[1] === 'this' ? rh_ai_today() : date('Y-m-d', strtotime('first day of next month'));
        $to = $g[1] === 'this' ? date('Y-m-t') : date('Y-m-d', strtotime('last day of next month'));
    }
    return ['from' => $from, 'days' => max(1, (int)((strtotime($to) - strtotime($from)) / 86400)), 'when' => $g[1] . ' ' . $g[2]];
}

/**
 * A change asked in plain words that one card does: ['key', 'who' (booking cards; '' = the booking in focus), 'room',
 * 'step' (job cards)] or null. "check him in", "check in Mr Banda", "check them out", "confirm their booking", "assign a
 * room to Mrs Phiri", "put them in room 12", "room 12 is clean", "start cleaning room 12", "room 12 is fixed".
 */
function rh_ai_desk_card_intent(string $m): ?array
{
    $who = '(?<who>.+?)';
    $booking = [
        'check_in' => ['/^check ' . $who . ' in$/iu', '/^check[- ]?in ' . $who . '$/iu'],
        'check_out' => ['/^check ' . $who . ' out$/iu', '/^check[- ]?out ' . $who . '$/iu'],
        'confirm_booking' => ['/^confirm (?:the |this |that |their |his |her )?(?:booking|reservation|hold)(?: (?:for|of) ' . $who . ')?$/iu', '/^confirm ' . $who . '(?:\'s|s\'|’s) (?:booking|reservation|hold)$/iu'],
        'assign_room' => ['/^(?:assign|allocate|give) (?:a |the )?room(?: (?<room>[a-z0-9][a-z0-9\-]{0,9}))? (?:to|for) ' . $who . '$/iu',
            '/^(?:assign|allocate|put|move) ' . $who . ' (?:to|in|into) room (?<room>[a-z0-9][a-z0-9\- ]{0,14})$/iu', '/^(?:assign|allocate) (?:a |the )?room$/iu'],
        // A staff note: "add a note to Mr Banda's booking: late arrival", "add a note: wants a cot" (the booking in focus)
        'booking_note' => ['/^(?:add|put|leave|write|make) (?:a )?(?:booking )?note (?:to|on|for|in) ' . $who . '(?:\'s|s\'|’s)?(?: booking| reservation)?\s*(?::|\s[-–])\s*(?<note>\S.*)$/isu',
            '/^(?:add|put|leave|write|make) (?:a )?(?:booking )?note\s*(?::|\s[-–])\s*(?<note>\S.*)$/isu', '/^note (?:on|for) ' . $who . '(?:\'s|s\'|’s)?(?: booking)?\s*(?::|\s[-–])\s*(?<note>\S.*)$/isu'],
    ];
    foreach ($booking as $key => $res) {
        foreach ($res as $re) {
            if (!preg_match($re, $m, $g)) {
                continue;
            }
            $w = trim((string)($g['who'] ?? ''));
            $room = trim((string)($g['room'] ?? ''));
            $extra = isset($g['note']) ? ['note' => trim((string)$g['note'])] : [];
            if ($w === '' || rh_ai_desk_is_pronoun($w)) {
                return ['key' => $key, 'who' => '', 'room' => $room] + $extra;
            }
            $name = rh_ai_desk_name($w);
            return $name === null ? null : ['key' => $key, 'who' => $name, 'room' => $room] + $extra;
        }
    }
    $l = mb_strtolower($m);
    $rm = '(?:room |rm |#)(?<room>[a-z0-9][a-z0-9\-]{0,9}(?: \d{1,4})?)';
    $jobs = [
        ['housekeeping_progress', 'complete', '/^(?:mark |set )?' . $rm . ' (?:as )?(?:clean(?:ed)?|done|finished|ready)$/u'],
        ['housekeeping_progress', 'complete', '/^' . $rm . ' is (?:clean(?:ed)?|done|finished|ready)(?: now)?$/u'],
        ['housekeeping_progress', 'complete', '/^(?:i |we )?(?:finished|done|completed?) (?:cleaning|the cleaning (?:of|in)|housekeeping (?:in|for)) ' . $rm . '$/u'],
        ['housekeeping_progress', 'complete', '/^(?:mark |set )?(?:the )?(?:cleaning|housekeeping(?: job| task)?) (?:in|for|of) ' . $rm . ' (?:as )?(?:done|finished|complete(?:d)?)$/u'],
        ['housekeeping_progress', 'start', '/^(?:i(?:\'m| am) |we(?:\'re| are) )?(?:start(?:ing)?|begin(?:ning)?) (?:to clean |cleaning |the cleaning (?:of |in )|housekeeping (?:in |for ))' . $rm . '$/u'],
        ['maintenance_progress', 'complete', '/^' . $rm . ' (?:is )?(?:fixed|repaired)(?: now)?$/u'],
        ['maintenance_progress', 'complete', '/^(?:mark |set )?(?:the )?(?:repair|maintenance(?: job| task)?|fix) (?:in|on|for|of) ' . $rm . ' (?:as )?(?:done|finished|complete(?:d)?)$/u'],
        ['maintenance_progress', 'complete', '/^(?:i |we )?(?:finished|done|completed?) (?:the )?(?:repair|maintenance|fixing) (?:in |on |of )?' . $rm . '$/u'],
        ['maintenance_progress', 'start', '/^(?:start(?:ing)?|begin(?:ning)?) (?:the )?(?:repair|maintenance(?: job| task)?|fixing|work) (?:in|on|for|of) ' . $rm . '$/u'],
    ];
    foreach ($jobs as [$key, $step, $re]) {
        if (preg_match($re, $l, $g)) {
            return ['key' => $key, 'who' => '', 'room' => trim((string)$g['room']), 'step' => $step];
        }
    }
    return null;
}

// ── Local answers ───────────────────────────────────────────────────────────

/** One plain "can't" line for a lookup this person may not use here (not offered / outside their account), plus what they can do. */
function rh_ai_desk_declined(array $user, string $tool): array
{
    $off = rh_ai_not_offered_line($tool);
    $help = rh_ai_can_help_line($user);
    return ['text' => ($off !== '' ? $off : rh_ai_out_of_scope_line()) . ($help !== '' ? "\n\n" . $help : ''), 'links' => [], 'chips' => ['What can I do here?'], 'route' => 'declined'];
}

/**
 * The booking a desk question is about: '' = the booking in focus (or the one open on screen); a name or reference =
 * search_bookings (exact, else the one clearly closest name). $prefer: statuses that fit the request (a repeat guest
 * with several bookings: the one that fits). @return array ['id' => int] or ['reply' => desk answer]
 */
function rh_ai_desk_pick(PDO $db, array $user, int $conv, string $who, array $state, int $pageBooking, array $prefer = []): array
{
    if ($who === '') {
        $id = (int)($state['focus'] ?? 0) > 0 ? (int)$state['focus'] : $pageBooking;
        if ($id > 0) {
            return ['id' => $id];
        }
        return ['reply' => ['text' => 'Which guest? Give me their name as it is on the booking, the booking reference, an email or a phone number.', 'links' => [], 'chips' => []]];
    }
    if (!rh_ai_tool_allowed($user, 'search_bookings')) {
        return ['reply' => rh_ai_desk_declined($user, 'search_bookings')];
    }
    $r = rh_ai_run_tool($db, $user, $conv, 'search_bookings', ['query' => $who]);
    if (!$r['ok']) {
        return ['reply' => ['text' => 'I could not look that booking up just now. Try again, or open Bookings.', 'links' => [['label' => 'Open on Bookings', 'url' => 'bookings.php']], 'chips' => []]];
    }
    rh_ai_message_add($db, $conv, 'tool', '', ['tool_name' => 'search_bookings', 'args' => rh_ai_vault_protect($db, $conv, ['query' => $who]), 'result' => $r['json'], 'agent' => 'local']);
    $res = (array)$r['result'];
    $rows = is_array($res['bookings'] ?? null) ? $res['bookings'] : [];
    $asked = rh_ai_scrub_outbound($db, $conv, $who);
    if ($rows) {
        if (count($rows) === 1) {
            return ['id' => (int)$rows[0]['booking_id'], 'row' => $rows[0], 'read_as' => ($res['close_match'] ?? '') === 'clear'];
        }
        $fit = $prefer ? array_values(array_filter($rows, static fn($x) => in_array((string)($x['status'] ?? ''), $prefer, true))) : [];
        if (count($fit) === 1) {
            return ['id' => (int)$fit[0]['booking_id'], 'row' => $fit[0]];
        }
        // 'rows' / 'partial': a money question about every booking of one guest answers for all of them (owner fault 2026-11-21)
        return ['reply' => ['text' => count($rows) . ' bookings match "' . $asked . '" - which one? Tell me the reference.' . rh_ai_local_lines(array_map('rh_ai_booking_line', $rows)), 'links' => $r['links'], 'chips' => []],
            'rows' => $rows, 'partial' => count($rows) >= rh_ai_num('ai_list_page_rows'), 'links' => $r['links']];
    }
    $close = is_array($res['close_matches'] ?? null) ? $res['close_matches'] : [];
    if ($close) {
        $opts = array_map('rh_ai_booking_option', $close);
        $last = array_pop($opts);
        return ['reply' => ['text' => 'No booking is under exactly "' . $asked . '". Do you mean ' . ($opts ? implode(', ', $opts) . ' or ' : '') . $last . '?', 'links' => $r['links'],
            'chips' => count($close) === 1 ? ['Yes, that\'s them'] : [], 'focus' => 0, 'focus_offer' => count($close) === 1 ? (int)$close[0]['booking_id'] : 0]];
    }
    $total = (int)($res['total_in_system'] ?? 0);
    return ['reply' => ['text' => 'No booking matches "' . $asked . '", and no guest name is close to it. ' . ($total > 0 ? 'There are ' . $total . ' bookings in the system - check the spelling, or give me the booking reference.' : 'There are no bookings in the system yet.'),
        'links' => $r['links'], 'chips' => [], 'focus' => 0]];
}

/** "X was booked online on the website by the guest on ..." from booking_history (de-identified: names stay tokens). */
function rh_ai_desk_made_text(array $h): string
{
    $md = is_array($h['made'] ?? null) ? $h['made'] : [];
    $who = '**' . ($h['guest_name'] ?? '') . '** (' . ($h['reference'] ?? '') . ')';
    $at = !empty($md['at']) && strtotime((string)$md['at']) ? ' on ' . date('D j M Y, H:i', strtotime((string)$md['at'])) : '';
    $by = '';
    if (!empty($md['staff_name'])) {
        $by = ': **' . $md['staff_name'] . '**';
    } elseif (!empty($md['guest_name']) && $md['guest_name'] !== ($h['guest_name'] ?? '')) {
        $by = ' (as **' . $md['guest_name'] . '**)';
    }
    $out = $who . ' was booked ' . (string)($md['how'] ?? 'with no record of who made it') . $by . $at . '.';
    if (($md['channel'] ?? '') === 'not recorded') {
        $out .= ' The system did not record who made it.';
    }
    if (!empty($md['confirmed_by']['staff_name'])) {
        $cat = (string)($md['confirmed_by']['at'] ?? '');
        $out .= ' Confirmed by **' . $md['confirmed_by']['staff_name'] . '**' . ($cat !== '' && strtotime($cat) ? ' on ' . date('D j M Y', strtotime($cat)) : '') . '.';
    }
    return $out . "\n\n" . rh_ai_booking_line($h);
}

/** The booking's history lines (newest first) from booking_history. */
function rh_ai_desk_history_text(array $h): string
{
    $ev = is_array($h['history'] ?? null) ? $h['history'] : [];
    if (!$ev) {
        $sum = trim((string)($h['summary'] ?? ''));
        return ($sum !== '' ? '**Summary:** ' . $sum . "\n\n" : '') . rh_ai_desk_made_text($h) . "\n\nNothing else is recorded on its history yet." . rh_ai_desk_emails_text($h);
    }
    $lines = [];
    foreach ($ev as $e) {
        if (!is_array($e)) {
            continue;
        }
        $by = (string)($e['by'] ?? '');
        $lines[] = (strtotime((string)($e['at'] ?? '')) ? date('D j M, H:i', strtotime((string)$e['at'])) : (string)($e['at'] ?? '')) . ' · ' . ($e['what'] ?? '')
            . ' · ' . ($by === 'staff' && !empty($e['staff_name']) ? $e['staff_name'] . ' (staff)' : $by);
    }
    $total = (int)($h['history_total'] ?? count($lines));
    $sum = trim((string)($h['summary'] ?? ''));
    return ($sum !== '' ? '**Summary:** ' . $sum . "\n\n" : '') . '**History of ' . ($h['guest_name'] ?? '') . '** (' . ($h['reference'] ?? '') . ')' . ($total > count($lines) ? ' - the latest ' . count($lines) . ' of ' . $total : '') . ', newest first:'
        . rh_ai_local_lines($lines) . "\n\n" . strtok(rh_ai_desk_made_text($h), "\n") . rh_ai_desk_emails_text($h);
}

/** The booking's emails from the Emails sent log (booking_history 'emails'), newest first; '' when the log is not there. */
function rh_ai_desk_emails_text(array $h): string
{
    $em = $h['emails'] ?? null;
    if (is_string($em)) {
        return strpos($em, 'none in the email log') === 0 ? "\n\nEmails: " . $em . '.' : '';
    }
    if (!is_array($em) || !$em) {
        return '';
    }
    $lines = [];
    foreach (array_slice($em, 0, 5) as $e) {
        $lines[] = (strtotime((string)($e['at'] ?? '')) ? date('D j M, H:i', strtotime((string)$e['at'])) : (string)($e['at'] ?? '')) . ' · ' . ($e['email'] ?? 'Email')
            . ' email · ' . ($e['result'] ?? '') . ' · ' . (($e['to_the_guest'] ?? '') === 'yes' ? 'to the guest' : 'to another address') . ' · by ' . ($e['by'] ?? 'not recorded');
    }
    $total = (int)($h['emails_total'] ?? count($lines));
    return "\n\n**Emails** (from the email log" . ($total > count($lines) ? ', the latest ' . count($lines) . ' of ' . $total : '') . '):' . rh_ai_local_lines($lines);
}

/** The next arrivals in plain words (de-identified result). */
function rh_ai_desk_upcoming_text(array $r, string $when = ''): string
{
    $list = is_array($r['list'] ?? null) ? $r['list'] : [];
    $d = static fn($x) => $x && strtotime((string)$x) ? date('D j M Y', strtotime((string)$x)) : (string)$x;
    $span = $when !== '' ? $when . ' (' . $d($r['from']) . ' to ' . $d($r['to']) . ')' : 'from ' . $d($r['from']) . ' to ' . $d($r['to']);
    $tent = (int)($r['tentative_holds_in_window'] ?? 0);
    $tentLine = $tent > 0 ? ' There ' . ($tent === 1 ? 'is 1 tentative hold' : 'are ' . $tent . ' tentative holds') . ' in that time, not confirmed yet.' : '';
    if (!$list) {
        return 'No arrivals are booked ' . $span . '.' . $tentLine;
    }
    $first = $list[0];
    $lines = [];
    foreach ($list as $x) {
        $lines[] = $d($x['check_in']) . ' · **' . $x['guest_name'] . '** (' . $x['reference'] . ')' . (!empty($x['room_type']) ? ' · ' . $x['room_type'] : '')
            . ((int)($x['nights'] ?? 0) > 0 ? ' · ' . (int)$x['nights'] . ' night' . ((int)$x['nights'] === 1 ? '' : 's') : '') . ' · ' . str_replace('-', ' ', (string)$x['status']);
    }
    $n = (int)($r['count'] ?? count($list));
    return '**Next arrival: ' . $d($first['check_in']) . '** - **' . $first['guest_name'] . '** (' . $first['reference'] . ')' . (!empty($first['room_type']) ? ', ' . $first['room_type'] : '') . '.'
        . ($n > 1 ? "\n\n" . $n . ' arrivals ' . $span . ':' . rh_ai_local_lines($lines) : '') . $tentLine;
}

function rh_ai_desk_holds_text(array $r): string
{
    $p = (int)($r['pending'] ?? 0);
    $t = (int)($r['tentative'] ?? 0);
    if ($p + $t === 0) {
        return 'No bookings are waiting to be confirmed: there are no pending bookings or tentative holds.';
    }
    $cur = (string)($r['currency'] ?? '');
    $lines = [];
    foreach (is_array($r['list'] ?? null) ? $r['list'] : [] as $x) {
        $lines[] = '**' . $x['guest_name'] . '** (' . $x['reference'] . ') · ' . $x['status'] . ' · arrives ' . date('D j M', strtotime((string)$x['check_in']))
            . (!empty($x['hold_ends']) ? ' · hold ends ' . date('D j M, H:i', strtotime((string)$x['hold_ends'])) : '')
            . (!empty($x['on_account']) ? (($w = rh_ai_owe_words($x, static fn($v) => rh_ai_fmt_cur($cur, $v))) !== '' ? ' · ' . $w : '')
                : (isset($x['balance_due']) && (float)$x['balance_due'] > BALANCE_TOLERANCE ? ' · owes ' . rh_ai_fmt_cur($cur, $x['balance_due']) : ''));
    }
    $soon = (int)($r['holds_ending_soon'] ?? 0);
    $hrs = (int)($r['ending_soon_hours'] ?? rh_ai_num('ai_hold_soon_hours'));
    return '**Waiting to be confirmed: ' . ($p + $t) . '** (' . $p . ' pending, ' . $t . ' tentative' . ($soon > 0 ? '; ' . $soon . ' hold' . ($soon === 1 ? ' ends' : 's end') . ' within ' . $hrs . ' hour' . ($hrs === 1 ? '' : 's') : '') . ')'
        . rh_ai_local_lines($lines) . "\n\nSay \"confirm the booking for ...\" and I'll prepare the card.";
}

function rh_ai_desk_blocked_text(array $r, string $when = ''): string
{
    $d = static fn($x) => strtotime((string)$x) ? date('D j M Y', strtotime((string)$x)) : (string)$x;
    $span = $when !== '' ? $when . ' (' . $d($r['from']) . ' to ' . $d($r['to']) . ')' : 'from ' . $d($r['from']) . ' to ' . $d($r['to']);
    $list = is_array($r['blocked'] ?? null) ? $r['blocked'] : [];
    if (!$list) {
        return 'No dates are blocked ' . $span . '.';
    }
    $lines = [];
    foreach ($list as $x) {
        $lines[] = date('D j M', strtotime((string)$x['date'])) . ' · ' . $x['what'] . ' · ' . str_replace('_', ' ', (string)$x['type']) . (!empty($x['note']) ? ' · ' . $x['note'] : '');
    }
    return '**Blocked ' . $span . ': ' . (int)$r['count'] . '**' . rh_ai_local_lines($lines);
}

/** Run one desk read locally and keep it with the chat (the same evidence a model turn keeps). null when it fails. */
function rh_ai_desk_read(PDO $db, array $user, int $conv, string $tool, array $args): ?array
{
    rh_ai_step_set($db, (int)$user['id'], rh_ai_tool_step($tool));
    $r = rh_ai_run_tool($db, $user, $conv, $tool, $args);
    if (!$r['ok']) {
        return null;
    }
    rh_ai_message_add($db, $conv, 'tool', '', ['tool_name' => $tool, 'args' => rh_ai_vault_protect($db, $conv, $args), 'result' => $r['json'], 'agent' => 'local']);
    return $r;
}

/**
 * The desk's local answers (owner 2026-10-29), checked before the model: cards from plain words, who made a booking and
 * its history, the next arrivals and "any other day", bookings waiting to be confirmed, blocked dates. Zero tokens.
 * $message: the person's own words (typos read); $state: rh_ai_focus_state(); $pageBooking: the booking open on screen.
 * @return array|null ['text','links','chips','cards'?,'focus'?,'focus_offer'?,'local'?,'route'?]
 */
/**
 * PURE. "group breakdown for X", "show the group rooms of X", "break down the group", "full group summary for X":
 * the name or reference asked about ('' = the booking in focus / on screen), or null when it is not a group question.
 */
function rh_ai_desk_group_intent(string $l): ?string
{
    $l = trim($l, " ?.!");
    if (preg_match('/^(?:(?:show|give|get|tell)(?: me)? )?(?:the )?(?:full |whole )?group(?: booking)? (?:breakdown|rooms|summary|details|totals)(?: (?:for|of) (.+))?$/u', $l, $m)
        || preg_match('/^break ?down (?:the )?group(?: booking)?(?: (?:for|of) (.+))?$/u', $l, $m)) {
        return trim((string)($m[1] ?? ''));
    }
    return null;
}

/**
 * PURE. Questions whose answer is where a screen shows it (Guides + Assistant sync 2026-11-26): no figure is worked out
 * here, so nothing can disagree with the screen. $m: the cleaned question (any case).
 *  - 'paid_dates': "when did the guest pay", "part payments for X", "payment dates" -> Booking details, the "i" next to Paid
 *  - 'takings_vs_eod': "why does the dashboard differ from End of Day" -> the one Cash collected rule (Liwonde a1fda1b)
 *  - 'tone': "how do I make the reminder firmer" -> Email Templates, the Tone picker beside Suggest wording
 *  - 'calendar_keys': "how do I see further dates with the keyboard on the calendar" -> Left / Right past the edge
 *  - 'prearrival': a bare "pre-arrival reminders" -> the pre-arrival reminder email (Booking Settings), not the payment
 *    reminders before arrival (rh_ai_desk_chase_intent)
 * Never an action: nothing here prepares a card. @return array ['key' => string, 'who' => string] or null
 */
function rh_ai_desk_pointer_intent(string $m): ?array
{
    $m = trim((string)preg_replace('/\s+/u', ' ', str_replace(['’', '‘'], "'", $m)), " \t\n\r\0\x0B,.!?");
    if ($m === '' || mb_strlen($m) > 140) {
        return null;
    }
    $l = mb_strtolower($m);
    $W = '(?<who>.+?)';
    $pay = [
        '/^when (?:did|has) ' . $W . ' (?:pay|paid)(?: (?:for )?(?:the |their |his |her |this |that )?(?:booking|stay|deposit|balance|room|bill))?$/iu',
        '/^when (?:was|were) ' . $W . "(?:'s|s')? (?:booking |stay |deposit |balance |bill )?(?:paid|payments? made)$/iu",
        '/^(?:what are |show(?: me)? |list |see |check )?(?:the )?(?:part[\s\-]?payments?|payment dates|dates? of (?:the |each )?payments?|payment history)(?: (?:for|on|of) ' . $W . ')?$/iu', // never "payments made by card" (a finance question)
        '/^(?:what are |show(?: me)? |list |see |check )?' . $W . "(?:'s|s') (?:part[\s\-]?payments?|payment dates|payment history)$/iu",
        '/^(?:did|has) ' . $W . ' (?:pay|paid) in (?:parts|instalments|installments|part[\s\-]?payments)$/iu',
        '/^(?:were|are|was) there (?:any )?part[\s\-]?payments?(?: (?:for|on) ' . $W . ')?$/iu',
    ];
    foreach ($pay as $re) {
        if (!preg_match($re, $m, $g)) {
            continue;
        }
        $w = trim((string)($g['who'] ?? ''));
        if ($w === '' || rh_ai_desk_is_pronoun($w) || preg_match('/^(?:he|she|we|you|i|the|this|that|the guests?|the (?:deposit|stay|balance|bill|room)|this (?:deposit|stay|balance|bill|room))$/iu', $w)) {
            return ['key' => 'paid_dates', 'who' => ''];
        }
        $name = rh_ai_desk_stay_name($w);
        return $name === null ? null : ['key' => 'paid_dates', 'who' => $name];
    }
    // Dashboard takings vs End of Day: both words, and a question about them differing
    if (preg_match('/\b(?:dashboard|takings today|taken this week)\b/u', $l) && preg_match('/\b(?:end of day|eod|cash collected)\b/u', $l)
        && preg_match('/\b(?:differ\w*|different|match\w*|mismatch\w*|not the same|the same|disagree\w*|lower|higher|wrong)\b/u', $l)
        && preg_match('/^(?:why|how come|does|do|is|are|should|what)\b/u', $l)) {
        return ['key' => 'takings_vs_eod', 'who' => ''];
    }
    if (preg_match('/^why (?:is|are|does|has) (?:the )?(?:dashboard )?(?:takings today|taken this week)(?: figure)? (?:different|differ|lower|higher|wrong|changed|not matching)$/u', $l)) {
        return ['key' => 'takings_vs_eod', 'who' => ''];
    }
    // The tone of an email: "how do I make the reminder sound firmer", "change the tone of the email"
    if (preg_match('/\b(?:firmer|sound (?:more )?firm|more firm|tone|softer|friendlier|more polite|more formal|less formal|more concise|apologetic)\b/u', $l)
        && preg_match('/\b(?:reminders?|emails?|templates?|wording|messages?)\b/u', $l)
        && preg_match('/^(?:how (?:do|can|could|would|should) (?:i|we|you)|can (?:i|we)|is there a way to|is it possible to|make|change|where (?:do|can) (?:i|we))\b/u', $l)) {
        return ['key' => 'tone', 'who' => ''];
    }
    // The calendar / timelines by keyboard
    if (preg_match('/\b(?:keyboard|arrow keys?|left (?:and|or|\/) right(?: keys?| arrows?)?)\b/u', $l) && preg_match('/\b(?:calendar|timelines?|grid|housekeeping|maintenance)\b/u', $l)
        && preg_match('/^(?:how|can|is there|where|what)\b/u', $l)) {
        return ['key' => 'calendar_keys', 'who' => ''];
    }
    // A bare "pre-arrival reminders" (the payment ones are rh_ai_desk_chase_intent)
    $pre = 'pre[\s\-]?arrival (?:reminders?|reminder emails?|emails?)';
    if (preg_match('/^(?:the |our )?' . $pre . '(?: settings?| days| on| off)?$/u', $l)
        || preg_match('/^(?:are|is|do|does) (?:the |our )?' . $pre . ' (?:on|off|switched on|turned on|working|going out|go out|sent|send)$/u', $l)
        || preg_match('/^(?:how (?:do|can) (?:i|we) |where (?:do|can) (?:i|we) |can (?:i|we) )?(?:turn on|switch on|set up|setup|enable|change|turn off|switch off|find)(?: the| our)? ' . $pre . '$/u', $l)) {
        return ['key' => 'prearrival', 'who' => ''];
    }
    // "Bookings made online today", "show today's online bookings" (later-review fix 2026-12-01): the list itself (the
    // Bookings Online tab's rule, made today), not only the tab. "How many ..." stays a figure question.
    $onl = '(?:online|on the website|through the website|via the website|from the website|on the web(?:site)?|through a booking link|via a booking link)';
    if (preg_match('/^(?:(?:show(?: me)?|list|see|find|give me|get|which|what|any|are there(?: any)?)\s+)?(?:(?:the|all|any|today\'s)\s+)?(?:online|website)\s+bookings?(?:\s+(?:made|received|taken|that came in|in))?(?:\s+today)?$/u', $l)
        && preg_match('/\btoday(?:\'s)?\b/u', $l)
        || preg_match('/^(?:(?:show(?: me)?|list|see|find|give me|get|which|what|any|are there(?: any)?)\s+)?(?:(?:the|all|any)\s+)?bookings?\s+(?:(?:were|was|have been|has been|that were)\s+)?(?:made|booked|placed|received|came in|come in|that came in)\s+' . $onl . '\s+today$/u', $l)) {
        return ['key' => 'online_today', 'who' => ''];
    }
    $k = rh_ai_desk_howto_key($l);
    return $k !== null ? ['key' => $k, 'who' => ''] : null;
}

/**
 * PURE. Guides + Assistant sync 2026-12-01: how-to questions whose answer is where a screen does it (housekeeping
 * Needs action, bulk tasks, the total popup, Edit wording, New booking steps, the calendar, expired bookings, the
 * Bookings tabs, the grids, model prices, the guest booking page). How / can / where / why shapes only, so a request
 * ("check out room 5", "move Banda to room 4") or a figure question ("how many bookings came online") is never one.
 * $l: lower case, cleaned. @return string|null the key rh_ai_desk_pointer_reply() answers
 */
function rh_ai_desk_howto_key(string $l): ?string
{
    $how = '(?:how (?:do|can|could|would|should|to) (?:i|we|you|staff)?\s*|how to |can (?:i|we|you|staff) |could (?:i|we) |is (?:there a way|it possible) to |where (?:do|can) (?:i|we) |is there (?:a way )?to )';
    $howQ = (bool)preg_match('/^' . $how . '/u', $l);
    if (preg_match('/\b(?:how many|how much|number of|count of|total of)\b/u', $l)) {
        return null; // a figure question stays with the lookups
    }
    // About this system + Report a problem (sync 2026-12-06): the system's version and supplier, how to report a fault in
    // the system. A room fault ("report a problem with room 12", "the aircon is broken") is Maintenance, never this.
    $sysObj = '(?:system|software|app|pms|programme|program|platform)';
    $roomish = '/\b(?:rooms?|aircon|air con|a\/c|tap|toilet|shower|light|bulb|leak\w*|guests?|bookings?|maintenance|housekeeping|invoices?|menu|recipes?|orders?|reports?\s+(?:for|on|of))\b/u';
    if (!preg_match($roomish, $l)) {
        if (preg_match('/\bversion\b/u', $l)
            && preg_match('/^(?:what|which|whats|what\'s|tell me|show me|where|is this|are we|am i|system version|software version|version number)\b/u', $l)
            && preg_match('/\b(?:this|we|i|' . $sysObj . '|installed|running|number|current)\b/u', $l)
            && !preg_match('/\b(?:email|template|pdf|guides?|file|document|php|browser|chrome|windows|phone)\b/u', $l)) {
            return 'system_version';
        }
        if (preg_match('/^(?:who|which company|what company)\b/u', $l)
            && preg_match('/\b(?:supports?|supplied|supplies|supplier|made|built|developed|maintains|looks after|provides?|owns|wrote|do (?:i|we) (?:call|contact|email|ring))\b/u', $l)
            && preg_match('/\b(?:' . $sysObj . '|support|this hotel system)\b/u', $l)) {
            return 'system_version';
        }
        if (preg_match('/^(?:how (?:do|can|should|would) (?:i|we) |how to |where (?:do|can|should) (?:i|we) |can (?:i|we) |who (?:do|can|should) (?:i|we) |is there a way to )?(?:report|send|log|raise|flag|submit)(?: in)? (?:a |the |an )?(?:problem|fault|bug|issue|error)s?(?: (?:with|in|on|about) (?:the |this )?(?:' . $sysObj . '|site|screen|page|assistant))?(?: to (?:support|the supplier|promanaged(?: it)?|the developers?|it|you))?(?: to)?$/u', $l)
            || preg_match('/^(?:how (?:do|can) (?:i|we) |where (?:do|can) (?:i|we) )?(?:contact|reach|email|get hold of|find) (?:the )?(?:system |technical |it )?support(?: (?:email|contact|address))?$/u', $l)
            || preg_match('/^(?:what is |what\'s |whats )?(?:the )?(?:system |technical |it )?support (?:email|contact|address)$/u', $l)) {
            return 'report_problem';
        }
    }
    // The guest booking page (G-A c1a858a, G-C e604f09, c270eb9)
    if (preg_match('/\bchecking price\b/u', $l)) {
        return 'checking_price';
    }
    if (preg_match('/\bguests?\b/u', $l) && preg_match('/\b(?:price|total|amount)\b/u', $l) && preg_match('/\bchang(?:ed|es|ing)\b/u', $l)
        && preg_match('/\b(?:online|website|(?:when|while|before|at) (?:booking|(?:they|he|she) (?:were |was )?book(?:ed|ing))|press(?:ed|ing)? book)\b/u', $l)) {
        return 'guest_price_changed';
    }
    if (preg_match('/^(?:how (?:do|can|does|will) (?:the )?guests? |what does (?:the |a )?guest see\b|how does (?:the )?(?:online|website|guest) booking (?:page |form )?work)/u', $l)
        && preg_match('/\b(?:book|booking|reserve|online|website)\b/u', $l)) {
        return 'guest_online';
    }
    // Model prices (1ae0009, d7523a8): Assistant Settings
    if (preg_match('/\bprice page\b/u', $l) || (preg_match('/\bmodels?\b/u', $l) && preg_match('/\bprices?\b/u', $l) && preg_match('/\b(?:come from|where|source|how are|how do)\b/u', $l))) {
        return 'price_page';
    }
    // Housekeeping > Needs action (d8eda9e, 23bd6fd)
    if (preg_match('/\bhousekeeping\b/u', $l) && preg_match('/\b(?:check[\s\-]?out|checkout|add nights|extend)\b/u', $l) && $howQ) {
        return 'hk_checkout';
    }
    if (preg_match('/\boverdue\b/u', $l) && preg_match('/\b(?:housekeeping|rooms?|needs action)\b/u', $l)
        && preg_match('/^(?:why\b|what (?:does|do) (?:the )?overdue\b|what is (?:the )?overdue\b|what\'s (?:the )?overdue\b|what (?:does|do) overdue)/u', $l)
        && !preg_match('/\b(?:owe\w*|owing|payments?|balance|invoices?|bills?|money|paid|debt)\b/u', $l)) {
        return 'hk_overdue';
    }
    if ($howQ && preg_match('/\b(?:tasks?|jobs?|cleans?|cleanings?)\b/u', $l) && preg_match('/\b(?:verify|delete|remove|assign|mark|complete|start|priority|repeat|extend)\b/u', $l)
        && preg_match('/\b(?:several|many|multiple|all|a few|bulk|at once|together|more than one|in one go)\b/u', $l)) {
        return 'hk_bulk';
    }
    // The booking total popup (ddda9f4)
    if (preg_match('/\brate\b/u', $l) && preg_match('/\b(?:without|excluding|excl\.?|exclusive of|before|minus|less)\s+(?:the\s+)?(?:vat|levy|tax|tourism levy)\b/u', $l)
        && preg_match('/^(?:what|how|where|why|show|see|is|the room rate|room rate)\b/u', $l)
        && (!preg_match('/\bfor\b/u', $l) || preg_match('/\bfor (?:this|the|that|their|his|her|a) (?:booking|guest|stay|reservation)\b/u', $l))) { // "for Deluxe": the rates lookup
        return 'rate_excl';
    }
    // Booking emails (e54c663 -> d570ccc -> ae6ec67)
    if (preg_match('/\b(?:emails?|wording)\b/u', $l) && ($howQ || preg_match('/^(?:is|are|does)\b/u', $l))
        && preg_match('/\b(?:before (?:it|they|the email|emails) (?:goes?|go|is sent|are sent|sends?|gets? sent)|edit (?:the )?(?:wording|text)|change (?:the )?(?:wording|text)|(?:wording|text) of (?:the |an |a )?\w*\s?email)\b/u', $l)) {
        return 'email_edit';
    }
    if (preg_match('/^(?:does|do|is|are|will|would|did)\b/u', $l) && preg_match('/\b(?:guests?|they|them|him|her)\b/u', $l)
        && preg_match('/\b(?:told|emailed|notified|informed|get an email|gets an email|know)\b/u', $l)
        && preg_match('/\b(?:move|moved|moving|assign\w*|change (?:the |their |his |her )?room|room move|nights|check[\s\-]?out date)\b/u', $l)) {
        return 'move_email';
    }
    // New booking (e9ecb8d, 500b072 + 4d77606, c262782)
    if (preg_match('/\bmore than (?:the )?(?:balance|amount) (?:due|owed)\b/u', $l)) {
        return 'over_balance';
    }
    if (preg_match('/^(?:how (?:do|can|should) (?:i|we) |how to |what are the steps to |steps to )(?:make|create|add|do|take|enter|put in) (?:a |an )?(?:new )?(?:room )?(?:booking|reservation)(?: on the system| in the system| here)?$/u', $l)
        || preg_match('/^how does (?:the )?new booking(?: screen| page| form)? work$/u', $l)) {
        return 'make_booking';
    }
    if (preg_match('/^(?:why|how come)\b/u', $l) && preg_match('/\b(?:can ?not|can\'t|cannot|won\'t|doesn\'t|does not|unable to|not able to)\b/u', $l)
        && preg_match('/\b(?:next step|go (?:on|forward|to the next)|continue|move on)\b/u', $l) && preg_match('/\b(?:steps?|new booking|create booking|booking form)\b/u', $l)
        && !preg_match('/\b(?:check[\s\-]?(?:in|out)|checkout|payment|till|order|import|stock count)\b/u', $l)) {
        return 'next_step';
    }
    // The calendar timeline (ad886a7 + b9eb3af)
    if (preg_match('/\b(?:calendar|timeline)\b/u', $l) && preg_match('/\b(?:next|previous|last|coming|following|further|later|earlier|other) (?:week|weeks|month|months|days?|dates?)\b/u', $l)
        && ($howQ || preg_match('/^(?:how|where)\b/u', $l)) && preg_match('/\b(?:see|view|show|look at|scroll|go to|get to|move to|jump to|browse)\b/u', $l)
        && !preg_match('/\b(?:block|book|reserve|move (?:a |the )?(?:booking|stay|guest))\b/u', $l)) {
        return 'calendar_next';
    }
    if (preg_match('/^(?:' . $how . ')?(?:move|drag|shift|change) (?:a |the |that |this )?(?:booking|stay|reservation|bar)(?:\'s dates)? (?:to|onto) (?:another|a different|other|a new|new|later|earlier) (?:dates?|days?)(?: on the (?:calendar|timeline))?$/u', $l)) {
        return 'move_dates';
    }
    // Expired bookings (6cd9af3, 5823058)
    if (preg_match('/\bexpired\b/u', $l) && preg_match('/\b(?:bookings?|reservations?|this one|it)\b/u', $l)) {
        if (preg_match('/\b(?:bring (?:it |them )?back|reactivat\w*|restore|revive|un-?expire|get (?:it )?back|re-?open|undo)\b/u', $l)) {
            return 'reactivate';
        }
        if (preg_match('/^(?:why|how come|can (?:i|we)|how (?:do|can) (?:i|we))\b/u', $l) && preg_match('/\b(?:payments?|pay|paid|balance|record|owe\w*|money)\b/u', $l)) {
            return 'expired_pay';
        }
    }
    if (preg_match('/\breactivat\w*\b/u', $l) && preg_match('/\b(?:bookings?|reservations?)\b/u', $l) && preg_match('/^(?:how|can|what|where|who|why)\b/u', $l)) {
        return 'reactivate';
    }
    // Bookings list tabs (3d80a94 + 4e734b1)
    if (preg_match('/\bbookings?\b/u', $l) && preg_match('/\b(?:website|online|booking link)\b/u', $l)
        && preg_match('/^(?:show(?: me)?|list|see|find|where (?:do|can|are|is)|which tab|how (?:do|can) (?:i|we) (?:see|find|filter|list))\b/u', $l)
        && preg_match('/\b(?:made|booked|came|come|from|through|via|on the|online)\b/u', $l)) {
        return 'online_tab';
    }
    if (preg_match('/^(?:where (?:do|can) (?:i|we) (?:see|find)|which tab (?:shows|has|lists|holds)|how (?:do|can) (?:i|we) (?:see|find|filter)) (?:the |all |our )?(?:active|current) bookings$/u', $l)) {
        return 'current_tab';
    }
    // Spreadsheet grids (4fd68a8, 53739ed, 52ffee4, 5d6a6b0, 99fcd9c, 48027ca, 303693d)
    $many = '\b(?:many|several|multiple|all|at once|in one go|bulk|together|more than one|spreadsheet|excel|grid|a lot of)\b';
    if ($howQ && preg_match('/\bmenu\b/u', $l) && preg_match('/\bprices?\b/u', $l) && preg_match('/' . $many . '/u', $l)) {
        return 'menu_grid';
    }
    if ($howQ && preg_match('/\b(?:paste|excel|spreadsheet|copy)\b/u', $l) && preg_match('/\b(?:stock )?counts?\b|\bcounted\b/u', $l)) {
        return 'count_paste';
    }
    if ($howQ && preg_match('/\bwast(?:age|e)\b/u', $l) && preg_match('/' . $many . '/u', $l)) {
        return 'wastage_grid';
    }
    if ($howQ && preg_match('/\breports?\b/u', $l) && preg_match('/\b(?:excel|spreadsheet|copy|ctrl\s?\+?\s?c)\b/u', $l)) {
        return 'report_excel';
    }
    if (preg_match('/^(?:' . $how . ')?sort(?:ing)?\b(?! out\b)/u', $l) && !preg_match('/\bsort(?:ing)? (?:it|this|that|them|things?) out\b/u', $l) && preg_match('/\b(?:stock|items?|list|adjustments?|grid|menu|reorder|budget|reports?|counts?|wastage|recipes?)\b/u', $l)) {
        return preg_match('/\b(?:adjustments?|stock reports?|movements?)\b/u', $l) ? 'stock_report_sort' : 'grid_sort';
    }
    // Orders & Tabs cards (ad3e789)
    if (preg_match('/\bcash\b/u', $l) && preg_match('/\brefunds?\b/u', $l) && preg_match('/^(?:where|how (?:do|can) (?:i|we) (?:see|find|check)|which card)\b/u', $l)) {
        return 'cash_refunds';
    }
    return null;
}

/** The person may use the Assistant and has one of $perms; every module in $mods is on. */
function rh_ai_desk_may(array $user, array $perms, array $mods = []): bool
{
    $uid = (int)($user['id'] ?? 0);
    if ($uid <= 0 || !rh_ai_has_perm($uid, 'ai_assistant_use')) {
        return false;
    }
    $ok = !$perms;
    foreach ($perms as $p) {
        if (rh_ai_has_perm($uid, $p)) {
            $ok = true;
            break;
        }
    }
    foreach ($mods as $mo) {
        if (!rh_ai_module_on($mo)) {
            return false;
        }
    }
    return $ok;
}

/** The Dashboard movements card's arrows, for people who see the Dashboard ('' otherwise). Never says its periods equal a week asked about. */
function rh_ai_desk_movements_line(array $user): string
{
    if (!rh_ai_desk_may($user, ['dashboard'], ['bookings'])) {
        return '';
    }
    return "\n\nOn the Dashboard, the ‹ › arrows beside the Today's movements title switch it between Today, Tomorrow, Next 7 days and Next 30 days (the later periods start tomorrow and are view only).";
}

/** The answer to rh_ai_desk_pointer_intent(): where the screen shows it, for people who may open that screen. */
function rh_ai_desk_pointer_reply(PDO $db, array $user, int $conv, array $pi, array $state, int $pageBooking): array
{
    $no = static function () use ($user): array {
        $help = rh_ai_can_help_line($user);
        return ['text' => rh_ai_out_of_scope_line() . ($help !== '' ? "\n\n" . $help : ''), 'links' => [], 'chips' => ['What can I do here?'], 'route' => 'declined'];
    };
    $key = (string)($pi['key'] ?? '');
    if ($key === 'paid_dates') {
        if (!rh_ai_tool_allowed($user, 'get_booking')) {
            return rh_ai_desk_declined($user, 'get_booking');
        }
        $id = 0;
        $pre = '';
        $who = (string)($pi['who'] ?? '');
        if ($who !== '') {
            $pick = rh_ai_desk_pick($db, $user, $conv, $who, $state, $pageBooking);
            if (isset($pick['reply'])) {
                return $pick['reply'];
            }
            $id = (int)$pick['id'];
            if (isset($pick['row'])) {
                $pre = rh_ai_booking_line((array)$pick['row']) . "\n\n";
            }
        } else {
            $id = (int)($state['focus'] ?? 0) > 0 ? (int)$state['focus'] : $pageBooking;
        }
        $text = $pre . 'Each payment and its date are on **Booking details**: click the "i" next to **Paid** (in the top strip or the payment panel; tap it on a phone). '
            . 'It lists every payment and refund on the booking: the date, deposit / part / full payment, method, receipt, the time it was recorded and the amount. '
            . 'A refund shows on the day it was paid out, money moved to guest credit is labelled, and entries still to be confirmed (marked pending or partial) are shown as "Not counted": they are not money received, so the list adds up to Paid.';
        $out = ['text' => $text, 'links' => [$id > 0 ? ['label' => 'Open the booking', 'url' => 'booking-details.php?id=' . $id] : ['label' => 'Open on Bookings', 'url' => 'bookings.php']],
            'chips' => $id > 0 ? ['How much is their booking?'] : []];
        if ($who !== '' && $id > 0) {
            $out['focus'] = $id;
            $out['focus_offer'] = 0;
        }
        return $out;
    }
    if ($key === 'online_today') {
        // Bookings made online today (later-review fix 2026-12-01): the Bookings list's own Online rule
        // (admin/includes/bookings-list-filters.php rh_bk_source_sql = 'online': the guest on the website or a booking
        // link), created today, deleted rows out - as the list. Bookings permission + module, and the Bookings screen.
        $uid = (int)($user['id'] ?? 0);
        if (!rh_ai_desk_may($user, ['bookings'], ['bookings']) || !function_exists('rhCanOpenPage') || !rhCanOpenPage($uid, 'bookings.php')) {
            return $no();
        }
        $lib = dirname(__DIR__, 2) . '/admin/includes/bookings-list-filters.php';
        if (is_file($lib)) {
            require_once $lib;
        }
        $tab = 'The **Online** tab on Bookings lists every booking guests made on the website or through a booking link (any day); **Front desk** holds every other booking.';
        $links = [['label' => 'Open Bookings', 'url' => 'bookings.php']];
        try {
            if (!function_exists('rh_bk_source_sql')) {
                throw new RuntimeException('no list rule');
            }
            $rows = $db->query("SELECT b.id, b.booking_reference, b.guest_name, b.check_in_date, b.check_out_date, b.status, b.created_at, " . rh_bk_source_sql() . " AS src
                                FROM bookings b WHERE b.deleted_at IS NULL AND DATE(b.created_at) = CURDATE() ORDER BY b.created_at DESC, b.id DESC LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return ['text' => 'Today\'s online bookings could not be read just now. ' . $tab, 'links' => $links, 'chips' => []];
        }
        $online = array_values(array_filter($rows, static fn($r) => (string)$r['src'] === 'online'));
        if (!$online) {
            return ['text' => 'No booking was made online today (checked the ' . count($rows) . ' booking' . (count($rows) === 1 ? '' : 's') . ' made today; the rest were made in the system). ' . $tab, 'links' => $links, 'chips' => []];
        }
        $cap = max(2, (int)rh_ai_num('ai_list_page_rows'));
        $show = array_map(static fn($r) => ['guest_name' => (string)$r['guest_name'], 'reference' => (string)$r['booking_reference'], 'status' => (string)$r['status'],
            'check_in' => (string)$r['check_in_date'], 'check_out' => (string)$r['check_out_date'], 'made' => substr((string)$r['created_at'], 11, 5)], array_slice($online, 0, $cap));
        $show = rh_ai_vault_protect($db, $conv, $show); // guest names as tokens (shown real on screen), as every lookup result
        $lines = array_map(static fn($r) => $r['made'] . ' · ' . rh_ai_booking_option($r), $show);
        $more = count($online) > count($show) ? "\n(" . count($show) . ' of ' . count($online) . ' shown - the Online tab has them all)' : '';
        return ['text' => '**Bookings made online today: ' . count($online) . '** (of ' . count($rows) . ' made today), newest first:' . rh_ai_local_lines($lines) . $more . "\n\n" . $tab,
            'links' => $links, 'chips' => []];
    }
    if ($key === 'takings_vs_eod') {
        if (!rh_ai_desk_may($user, ['dashboard_takings'], ['finance'])) {
            return $no();
        }
        return ['text' => 'They should match now. The Dashboard **Takings today** and **Taken this week** use the End of Day **"Cash collected"** rule: money collected (payments paid or completed) less refunds paid out that day, plus till sales where the till is in use. '
            . 'Money moved onto a credit note is guest credit, not a refund, so it is not taken off; a payment made with a credit note is not added either.'
            . "\n\nThe **This week's movements** card shows money moved to guest credit on its own line, and its Net taken is the same figure as Taken this week. If one day still looks different, compare the same day on both screens: a refund still awaiting approval or a payment entry still to be confirmed (marked pending or partial) is not counted until it is paid out or marked Money received.",
            'links' => [['label' => 'Open the Dashboard', 'url' => 'dashboard.php']], 'chips' => []];
    }
    if ($key === 'tone') {
        if (!rh_ai_desk_may($user, ['edit_templates'])) {
            return $no();
        }
        if (!function_exists('rh_ai_ts_tones')) {
            require_once __DIR__ . '/ai-template-suggest.php';
        }
        $tones = array_values(rh_ai_ts_tones());
        return ['text' => 'On **Email Templates**, open the email (for example the payment reminder) and pick a **Tone** beside **Suggest wording**: ' . implode(', ', $tones) . '. '
            . 'Firm gives a firmer reminder but stays polite: no tone adds threats, deadlines or consequences the original does not state. Mixed gives three versions, each in a different tone.'
            . "\n\nPreview shows a version without changing your editor, Use this puts it in the editor, and nothing is saved until you press Save; Load Default is not touched. "
            . 'Suggest wording shows only while the Assistant is connected, and PDF documents and the receipt email get no suggestions.',
            'links' => [['label' => 'Open Email Templates', 'url' => 'email-templates.php']], 'chips' => []];
    }
    if ($key === 'calendar_keys') {
        if (!rh_ai_desk_may($user, ['bookings', 'housekeeping', 'room_maintenance'])) {
            return $no();
        }
        return ['text' => 'Select a night on the grid with the keyboard, then press **Left** or **Right**: past the first or last day shown, the grid moves to the previous or next dates (the same step as the Previous / Next buttons) and the cursor lands on the next night in the same room. '
            . '**Shift+Left** / **Shift+Right** keeps selecting across. This works on the Calendar and on the Housekeeping and Maintenance timelines.',
            'links' => [], 'chips' => []];
    }
    if ($key === 'prearrival') {
        if (!rh_ai_desk_may($user, ['bookings', 'booking_settings'], ['bookings'])) {
            return $no();
        }
        $where = rh_ai_settings_screen();
        $t = 'Two different emails go out before arrival:'
            . "\n- **Pre-arrival reminder email**: a reminder to the guest ahead of the stay, once per booking, 1 to 14 days before check-in. It is off until switched on: " . $where . ', card "Booking alerts and guest reminders", "Send pre-arrival reminder email to guests" and "Days before check-in".'
            . "\n- **Payment reminders before arrival**: for a balance still owed (Settings > Automated Emails). Ask \"payment reminders before arrival\" for those days and the arrivals to chase.";
        $links = [];
        if (rh_ai_desk_may($user, ['booking_settings'])) {
            require_once dirname(__DIR__) . '/arrivals-chase.php'; // auto-scheduler: rh_auto_job_enabled, rh_auto_setting
            $on = function_exists('rh_auto_job_enabled') && rh_auto_job_enabled('prearrival_reminders');
            // The job's own reading of the setting (out of 1..14 = 1), so the days quoted are the days it uses (later-review fix 2026-12-01)
            require_once dirname(__DIR__, 2) . '/admin/includes/guest-lifecycle-lib.php';
            $days = (int)guest_lifecycle_settings()['prearrival_days'];
            $master = function_exists('rh_auto_setting') && rh_auto_setting('automated_email_master') === '1';
            $t .= "\n\nPre-arrival reminder email now: **" . ($on ? 'on' : 'off') . '**, ' . $days . ' day' . ($days === 1 ? '' : 's') . ' before check-in'
                . ($master ? '.' : '; the automated emails master switch is off, so no automated email goes out.');
            $links[] = ['label' => 'Open ' . $where, 'url' => 'booking-settings.php'];
        }
        return ['text' => $t, 'links' => $links, 'chips' => ['Payment reminders before arrival']];
    }
    $howto = rh_ai_desk_howto_reply($db, $user, $key);
    return $howto ?? $no();
}

/**
 * The answer to a rh_ai_desk_howto_key() question (sync 2026-12-01): where the screen does it, for people who may open
 * that screen (rhCanOpenPage: its permission and module). No figure is worked out here and nothing is prepared.
 * null = this person may not open any of those screens (the caller says the out-of-scope line).
 */
function rh_ai_desk_howto_reply(PDO $db, array $user, string $key): ?array
{
    $uid = (int)($user['id'] ?? 0);
    $can = static function (string ...$pages) use ($user, $uid): ?string {
        if (!rh_ai_desk_may($user, []) || !function_exists('rhCanOpenPage')) {
            return null;
        }
        foreach ($pages as $p) {
            if (rhCanOpenPage($uid, $p)) {
                return $p;
            }
        }
        return null;
    };
    $out = static fn(string $text, array $links = []): array => ['text' => $text, 'links' => $links, 'chips' => []];
    $open = static fn(string $label, string $url): array => [['label' => $label, 'url' => $url]];
    switch ($key) {
        case 'hk_checkout':
            if ($can('housekeeping.php') === null) {
                return null;
            }
            $both = rh_ai_has_perm($uid, 'checkout_guest') && $can('bookings.php') !== null;
            return $out('On **Housekeeping > Needs action**, an **Overdue** or **Checkout today** row has **Check out** and **Add nights** buttons. They open the Bookings list\'s own check-out and "Add or take off nights" windows (a balance still owed is settled there as usual), then bring you back to Housekeeping with the result.'
                . ($both ? '' : "\n\nThose buttons show only for staff with the Bookings and Check out guest permissions, so you do not see them."), $open('Open Housekeeping', 'housekeeping.php'));
        case 'hk_overdue':
            if ($can('housekeeping.php') === null) {
                return null;
            }
            return $out('**Overdue** on Housekeeping > Needs action means the booking is still checked in after its check-out date: hover the Overdue pill for "Due out <date> (N days ago)". To clear it, check the guest out on the booking (or with the row\'s **Check out** button), or extend the stay with **Add nights** if they are staying on.',
                $open('Open Housekeeping', 'housekeeping.php'));
        case 'hk_bulk':
            $p = $can('housekeeping.php', 'room-maintenance.php');
            if ($p === null) {
                return null;
            }
            return $out('On **Housekeeping** (tasks) and **Room Maintenance** (jobs), either tick the rows in the list, or on the timeline drag (or Shift-click) across the cells, past days too. The bar at the bottom then offers the bulk actions for the tasks or jobs picked: Assign, Priority, Start, Mark done, Verify, Repeat / Extend and Delete; right-click on the picked cells shows the same. A plain click on a task still opens it, and a new task or job is only for today onwards.',
                $open($p === 'housekeeping.php' ? 'Open Housekeeping' : 'Open Room Maintenance', $p));
        case 'rate_excl':
            if ($can('bookings.php') === null) {
                return null;
            }
            return $out('Open the booking total\'s **"How this total is worked out"** popup: the line **"Room rate x nights (excl. VAT & levy)"** shows "N nights at X", right above the Tourism levy line. It is shown for information and not added again (the total is unchanged): VAT and levy are included in the all-in room rate. Booking details > Payment breakdown shows the same as "N nights × X" under "Room base (excl. VAT and levy)".');
        case 'email_edit':
            if ($can('bookings.php') === null) {
                return null;
            }
            return $out('Yes, for that one send: press **Edit wording** before it goes. It is on the Resend email window, the Confirm and Cancel dialogs (booking page and Bookings list), the bulk Confirm, Cancel, Send a reminder and Resend confirmation (one wording for the whole batch, each guest gets their own figures), New booking (on Review, beside the email tick), Edit booking (the "Booking updated" email; its list of changes stays locked), Convert on Booking details, and "Confirm and edit email" in the All Bookings row menu. The ticks "Email the guest about this change" on room assign, Add / take off nights and Change checkout date have it too.'
                . "\n\nThe hotel's template opens in an editor; money and payment figures are locked and filled from the booking, typed prices are refused, and your wording is used once and never saved (the template stays as it is). Invoices, receipts, refunds and credit notes cannot be edited this way.", $open('Open Bookings', 'bookings.php'));
        case 'move_email':
            if ($can('bookings.php') === null) {
                return null;
            }
            return $out('Only if you tick it. Assigning or moving a room, **Add / take off nights** and **Change checkout date** have a tick **"Email the guest about this change"**, off by default (with Edit wording beside it). Left unticked, the guest is not emailed about the change. A room type change (upgrade or downgrade) has its own email choice in that window.');
        case 'over_balance':
            if ($can('create-booking.php') === null) {
                return null;
            }
            return $out('On New booking, "more than the balance due" shows only when the amount received really is above what is owed (the total less any credit applied). The amount fills itself from the total until you type your own. If the guest really paid more, tick **"The guest paid more than owed"**: the extra is kept as a credit note.', $open('Open New booking', 'create-booking.php'));
        case 'checking_price':
            if (!rh_ai_desk_may($user, [])) {
                return null;
            }
            return $out('That is normal for a few seconds. After the dates or the party change, the guest booking page shows "Checking price…" and keeps Confirm waiting until the price for exactly that stay is back from the server; then the total shows and Confirm works.');
        case 'make_booking':
            if ($can('create-booking.php') === null) {
                return null;
            }
            return $out('**New booking** goes in 5 steps: **1 Dates and guests**, **2 Rooms**, **3 Guest**, **4 Status and payment** (Tentative turns payment off and shows the quotation options), **5 Review and create**. Step 4 and Review show the same figures the save uses: rate per room, nights, plan, child charge, before VAT, VAT, levy, total, paid now, credit to apply and still owed. '
                . 'The step bar goes back to any earlier step; forward only once the step\'s checks pass. Edit wording for the guest email is on Review (changing the status or payment after editing clears it). A refused save opens the step it belongs to.'
                . "\n\nI can also prepare a booking card here: say \"make a booking\".", $open('Open New booking', 'create-booking.php'));
        case 'next_step':
            if ($can('create-booking.php') === null) {
                return null;
            }
            return $out('Each step of New booking checks its own fields before you can go on, and the message on the step names the field to fix (for example the dates, a room, the guest\'s name or phone, or the payment). Fix it and press Next again; the step bar always lets you go back to an earlier step.');
        case 'calendar_next':
            if ($can('bookings.php') === null || !rh_ai_desk_may($user, ['calendar', 'bookings'])) {
                return null;
            }
            return $out('On **Calendar > Timeline**, scroll sideways (mouse wheel with Shift, a trackpad, the scroll bar or the arrow keys): earlier and later days load by themselves. **Prev / Next** (or Alt+Page Up / Alt+Page Down) move one screen, the 3 / 7 / 14 / 30 days buttons set how many days fit on one screen, and the From date jumps to a date.');
        case 'move_dates':
            if ($can('bookings.php') === null || !rh_ai_desk_may($user, ['calendar', 'bookings'])) {
                return null;
            }
            return $out('On **Calendar > Timeline**, drag the booking\'s bar to the new dates; dragging it to the left or right edge scrolls the grid, so you can drop it on dates off screen. Confirmed, pending and tentative stays can be dragged. The drop opens the booking\'s **Change dates** screen with the new dates and price, and nothing is saved until you save there. Moving a stay to another room on the calendar works only once it is confirmed.');
        case 'expired_pay':
            if ($can('bookings.php') === null) {
                return null;
            }
            return $out('An expired booking (it lapsed before it was confirmed) owes nothing, unless it carries the group no-show / expiry charge. Its page shows Balance 0, no Record payment, and the note "Expired before it was confirmed: nothing is owed". To take the money, make a new booking, or **Reactivate** it if it qualifies (ask "can I bring back an expired booking").');
        case 'reactivate':
            if ($can('bookings.php') === null) {
                return null;
            }
            $ready = function_exists('rh_reactivated_at_present') && rh_reactivated_at_present($db);
            $mine = rh_ai_has_perm($uid, 'reactivate_booking');
            // The rules of includes/booking-reactivate.php rh_reactivate_row_error() + rh_reactivate_plan() / _summary(); the
            // permission label as on screen (admin/includes/permissions.php 'reactivate_booking'). Later-review fix 2026-12-01;
            // sync 2026-12-06 (Liwonde 63f55af): a free room of the same type is given, the review lists every room of a group.
            return $out('Yes, with **Reactivate** on the expired booking\'s page (permission "Reactivate Expired Booking": administrators and managers by default), when check-in is today or later, nothing was paid, the guest has not booked the same again and its room type still has rooms free for those dates. '
                . 'An expired **tentative hold** cannot be reactivated: make a new booking instead. '
                . 'It goes back to **pending** with the same reference, priced again at **today\'s** rate (the old and new totals are shown first); the group no-show / expiry charge is voided. '
                . 'It keeps its old room (or joined pair) when that is free; otherwise it is given another free room of the same type (for example "Room 9 is taken now: room 14 given instead"), and a booking that had no room gets one. Only when no single room is free for every night does it come back without a room: assign one as usual. '
                . 'The review lists every expired room of the group with "Comes back" (old and new price) or "Cannot come back" and the reason (no room of that type free for those dates, a payment recorded, check-in passed, a tentative hold, the guest booked again, a package gone, the child limit, no joined pair free). '
                . 'If any room cannot come back, Confirm stays off and nothing changes: a group comes back whole or not at all. Free rooms or move those guests, then review again. The pending hold time restarts from then, and no email is sent.'
                . (!$ready ? "\n\nThe button is not on this system yet: it shows once its database update (migration 093) has been run." : (!$mine ? "\n\nYou do not have that permission, so the button is not shown to you." : '')));
        case 'online_tab':
        case 'current_tab':
            if ($can('bookings.php') === null) {
                return null;
            }
            return $out($key === 'online_tab'
                ? 'On **Bookings**, the **Online** tab lists the bookings guests made on the website or through a booking link; **Front desk** holds every other booking (Online + Front desk = All). Each tab\'s hover says what it holds.'
                : 'The **Current** tab on Bookings: pending, tentative, confirmed and checked-in bookings. Cancelled, Expired, Checked out and No-show bookings have their own tabs.', $open('Open Bookings', 'bookings.php'));
        case 'price_page':
            if ($can('ai-settings.php') === null) {
                return null;
            }
            return $out('Model prices come from **Google\'s own price page** first (its prices always win and are never overwritten), then the public price list for any model that page does not show; they are read once a day. Google moved its page (now aistudio.google.com/docs/pricing); the Assistant reads the new one since 2026-11-29, so the "price page could not be read" notice stops and prices fill in on the next daily check. '
                . 'The notice says "no prices read yet" when none were ever saved. Image, speech and video models never get a per-image or per-minute amount shown as a token price.', $open('Open Assistant Settings', 'ai-settings.php'));
        case 'menu_grid':
            if ($can('menu-management.php') === null) {
                return null;
            }
            return $out('Yes: on a tablet or desktop, **Menu** (Food / Drinks) opens as a spreadsheet: Name, Category, Price, Available, Station, Show on till, Show on room service. Type, paste from Excel, fill down, undo. **Save** shows a review list first (prices first; "Check this price" when a price moves by more than half), and all rows save together or none. Description, tags, recipe and image stay in the Edit form (Open, or double-click the name); **List view** gives the old list back, and phones keep the list. '
                . 'Each price change is in System Logs > Staff activity > Price & value changes (who, when, old -> new).', $open('Open Menu', 'menu-management.php'));
        case 'count_paste':
            if ($can('stock-count.php') === null) {
                return null;
            }
            return $out('Yes: on a tablet or desktop, **Stock Count** opens as a spreadsheet. Copy the counts in Excel and paste them straight down the **Counted** column (edits on every page are kept); bottle + shot lines edit in place, and a "Small unit" column shows the small unit. An opening count\'s unit cost shows a review list before saving and is logged. **List view** gives the old screen; phones keep the list.', $open('Open Stock Count', 'stock-count.php'));
        case 'wastage_grid':
            if ($can('stock-wastage.php') === null) {
                return null;
            }
            return $out('Yes: on a tablet or desktop, **Wastage** opens as a spreadsheet, so you can enter several items at once. Save shows a review window with an estimated cost per line and a total (the saved cost still comes from the stock batches), and all lines save together or none. **List view** gives the old screen; phones keep the list.', $open('Open Wastage', 'stock-wastage.php'));
        case 'report_excel':
            if ($can('reports.php', 'stock-reports.php') === null) {
                return null;
            }
            return $out('Switch that table to **Grid view** (tablet or desktop; Table view is the default), select the cells and press **Ctrl+C**, then paste into Excel. Grid view is read only with the same figures; you can filter and sort by any column, and totals stay under the grid. For the whole report, use **Export CSV**.');
        case 'grid_sort':
            if ($can('menu-management.php', 'stock-count.php', 'stock-ingredients.php', 'reports.php', 'stock-budget.php') === null) {
                return null;
            }
            return $out('In **Grid view** (Menu, Stock Count, Stock Items, Reorder, Budget and Reports), click a column heading: the first click sorts up, the second down, the third goes back to the original order; blanks go last. On the Stock Items grid, "Current" shows bottles + shots.');
        case 'stock_report_sort':
            if ($can('stock-reports.php') === null) {
                return null;
            }
            return $out('Open **Stock reports** and switch to **Grid view**: it loads the whole date range (up to 2,000 rows; Table view keeps paging). Then tap the **Quantity** column heading to sort (again for the other way, a third time for the original order). Quantities also show the small unit, for example "-2 bottles (-50 shots)".', $open('Open Stock reports', 'stock-reports.php'));
        case 'cash_refunds':
            if ($can('stock-orders.php') === null) {
                return null;
            }
            return $out('On **Orders & Tabs**, open the **"?"** on the **Cash** card: it shows the refund payouts and the cash expected after payouts (the card itself shows only the figure and one short line).', $open('Open Orders & Tabs', 'stock-orders.php'));
        case 'guest_online':
            if (!rh_ai_desk_may($user, [])) {
                return null;
            }
            return $out('Guests book on the website in five steps: dates, guests, room, their details, then Review. The server checks the price at each step, and Review shows the exact total that will be saved; a problem sends the guest back to the step it belongs to with everything kept. Pressing **Book** saves without reloading, and the total is checked once more at that moment.');
        case 'system_version':
        case 'report_problem':
            // About this system + Report a problem (sync 2026-12-06; staff guide faq.html #faq-version): the version and
            // supplier from includes/system-info.php (the footer's own source); the Report a problem link only when
            // rh_lx_can_report() shows it to this person (the footer / phone menu rule), else the support email.
            if (!rh_ai_desk_may($user, [])) {
                return null;
            }
            $root = dirname(__DIR__);
            if (!function_exists('rh_system_info')) {
                require_once $root . '/system-info.php';
            }
            if (!function_exists('rh_lx_can_report') && is_file($root . '/licence.php')) {
                require_once $root . '/licence.php'; // loads licence-extras.php (no network: the stored answer only)
            }
            $info = rh_system_info();
            $ver = trim((string)$info['version']);
            $email = trim((string)$info['support_email']);
            if ($key === 'system_version') {
                $rel = rh_system_released_words($info);
                $lic = $can('licence.php') !== null;
                return $out('This is version **' . $ver . '**' . ($rel !== '' ? ' (released ' . $rel . ')' : '') . ', supplied and supported by **' . rh_system_support_words($info) . '**. '
                    . 'The footer at the bottom of every staff page shows the same: "System by ' . $info['name'] . '" and the version number'
                    . ($lic ? '; the **Licence** page shows it too, in **About this system**' : '') . '. When you ask for help, give the version number.',
                    $lic ? $open('Open Licence', 'licence.php') : []);
            }
            $mayReport = function_exists('rh_lx_can_report') && rh_lx_can_report((string)($user['role'] ?? ''));
            if ($mayReport) {
                return $out('Click **Report a problem** in the footer at the bottom of any staff page (on a phone it is in the menu under your name). Write the subject and what happened, then send: '
                    . 'the system adds the page you came from, your browser, your user name, the system version and recent script errors. You see "Sent. Reference #N.": write the number down. '
                    . 'If sending fails, the message names the support email: email that instead. You can send 5 reports an hour.', $open('Report a problem', 'report-problem.php'));
            }
            return $out(($email !== '' ? 'Email **' . $email . '** (' . $info['name'] . ', who supply and support this system)' : 'Contact **' . rh_system_support_words($info) . '**, who supply and support this system,')
                . ' with what happened, the page you were on and the version number (**' . $ver . '**, in the footer). '
                . 'The **Report a problem** link shows in the footer only when it has been switched on for you.');
        case 'guest_price_changed':
            if (!rh_ai_desk_may($user, [])) {
                return null;
            }
            return $out('The total is checked again when the guest presses **Book**. If the price changed since Review, nothing is saved and the guest sees the new total to accept before booking. If the reply could not be read, the guest is told the booking may have been saved (check the email or contact the hotel), and pressing Book again never makes a second booking.');
    }
    return null;
}

function rh_ai_desk_local(PDO $db, array $user, int $conv, string $message, array $state, int $pageBooking = 0, string $raw = ''): ?array
{
    $m = rh_ai_desk_clean($message);
    $isNote = (bool)preg_match('/^(?:add|put|leave|write|make) (?:a )?(?:booking )?note\b|^note (?:on|for)\b/iu', $m);
    if ($m === '' || mb_strlen($m) > ($isNote ? 1100 : 140)) {
        return null;
    }
    $l = mb_strtolower($m);
    // 0. When a guest really checked in or out, was cancelled, a no-show, extended or moved, and who did it (owner fault
    // 2026-11-14): the booking's own History steps, local, zero tokens. Asked about something already done, so never a card.
    if (($si = rh_ai_desk_stay_question($db, $m)) !== null) {
        return rh_ai_desk_stay_reply($db, $user, $conv, $si, $state, $pageBooking);
    }
    // 0b. Where a screen shows it (sync 2026-11-26): payment dates, Dashboard vs End of Day, email tone, the calendar by
    // keyboard, the pre-arrival reminder email. A pointer (and a booking link), never a figure worked out here, never a card.
    if (($pi = rh_ai_desk_pointer_intent($m)) !== null) {
        return rh_ai_desk_pointer_reply($db, $user, $conv, $pi, $state, $pageBooking);
    }
    // 1. A change one card does, straight from the words
    if (($ci = rh_ai_desk_card_intent($m)) !== null) {
        if ($ci['key'] === 'booking_note' && $raw !== '' && preg_match('/^[^:]*:\s*(\S.*)$/su', trim($raw), $nm)) {
            $ci['note'] = trim($nm[1]); // the note exactly as typed (no wording dropped, no spelling changed)
        }
        return rh_ai_desk_card($db, $user, $conv, $ci, $state, $pageBooking);
    }
    // 1b. A group room by room (sync 2026-11-20): read only, local, zero tokens
    if (($gw = rh_ai_desk_group_intent($l)) !== null) {
        if (!rh_ai_tool_allowed($user, 'group_breakdown')) {
            return rh_ai_desk_declined($user, 'group_breakdown');
        }
        $pick = rh_ai_desk_pick($db, $user, $conv, $gw, $state, $pageBooking);
        if (isset($pick['reply'])) {
            return $pick['reply'];
        }
        $r = rh_ai_desk_read($db, $user, $conv, 'group_breakdown', ['booking_id' => (int)$pick['id']]);
        if ($r === null) {
            return null;
        }
        return ['text' => rh_ai_desk_group_text((array)$r['result']), 'links' => $r['links'], 'chips' => ['Show its history'], 'focus' => (int)$pick['id'], 'focus_offer' => 0];
    }
    // 2. Who made a booking / its history
    if (($bi = rh_ai_desk_booking_intent($m)) !== null) {
        if (!rh_ai_tool_allowed($user, 'booking_history')) {
            return rh_ai_desk_declined($user, 'booking_history');
        }
        $pick = rh_ai_desk_pick($db, $user, $conv, $bi['who'], $state, $pageBooking);
        if (isset($pick['reply'])) {
            return $pick['reply'];
        }
        $r = rh_ai_desk_read($db, $user, $conv, 'booking_history', ['booking_id' => (int)$pick['id']]);
        if ($r === null) {
            return null;
        }
        $h = (array)$r['result'];
        $text = $bi['kind'] === 'history' ? rh_ai_desk_history_text($h) : rh_ai_desk_made_text($h);
        if (!empty($pick['read_as']) && $bi['who'] !== '') {
            $text = 'Taking "' . rh_ai_scrub_outbound($db, $conv, $bi['who']) . '" as **' . ($h['guest_name'] ?? '') . '** (the closest name on file).' . "\n\n" . $text;
        }
        return ['text' => $text, 'links' => $r['links'], 'chips' => $bi['kind'] === 'history' ? ['How much is their booking?'] : ['Show its history', 'How much is their booking?'], 'focus' => (int)$pick['id'], 'focus_offer' => 0];
    }
    // 3. The next arrivals, and "any other day" after an arrivals answer
    $up = rh_ai_desk_upcoming_intent($l);
    if ($up === null && rh_ai_desk_other_days($l) && ($day = rh_ai_desk_last_arrivals_day($db, $conv)) !== null) {
        $up = ['from' => date('Y-m-d', strtotime($day . ' +1 day')), 'days' => rh_ai_num('ai_upcoming_days'), 'when' => ''];
    }
    if ($up !== null) {
        if (!rh_ai_tool_allowed($user, 'upcoming_arrivals')) {
            return rh_ai_desk_declined($user, 'upcoming_arrivals');
        }
        $r = rh_ai_desk_read($db, $user, $conv, 'upcoming_arrivals', ['from' => $up['from'], 'days' => $up['days']]);
        if ($r === null) {
            return null;
        }
        $res = (array)$r['result'];
        $list = is_array($res['list'] ?? null) ? $res['list'] : [];
        return ['text' => rh_ai_desk_upcoming_text($res, $up['when']) . ($up['when'] !== '' ? rh_ai_desk_movements_line($user) : ''), 'links' => $r['links'], 'chips' => count($list) === 1 ? ['Who booked them?', 'Arrivals today'] : ['Arrivals today'],
            'focus' => count($list) === 1 ? (int)$list[0]['booking_id'] : null, 'local' => ['tool' => 'upcoming_arrivals', 'view' => ['from' => $up['from'], 'next_date' => $res['next_date'] ?? null]]];
    }
    // 3b. Arrivals with a balance to chase (sync 2026-11-25): the Dashboard / Bookings filter list, read only
    if (rh_ai_desk_chase_intent($l)) {
        if (!rh_ai_tool_allowed($user, 'arrivals_to_chase')) {
            return rh_ai_desk_declined($user, 'arrivals_to_chase');
        }
        $r = rh_ai_desk_read($db, $user, $conv, 'arrivals_to_chase', []);
        if ($r === null) {
            return null;
        }
        return ['text' => rh_ai_desk_chase_text((array)$r['result']), 'links' => $r['links'], 'chips' => []];
    }
    // 4. Bookings waiting to be confirmed
    if (rh_ai_desk_holds_intent($l)) {
        if (!rh_ai_tool_allowed($user, 'booking_holds')) {
            return rh_ai_desk_declined($user, 'booking_holds');
        }
        $r = rh_ai_desk_read($db, $user, $conv, 'booking_holds', []);
        if ($r === null) {
            return null;
        }
        return ['text' => rh_ai_desk_holds_text((array)$r['result']), 'links' => $r['links'], 'chips' => []];
    }
    // 5. Blocked dates
    if (($bl = rh_ai_desk_blocked_intent($l)) !== null) {
        if (!rh_ai_tool_allowed($user, 'blocked_dates')) {
            return rh_ai_desk_declined($user, 'blocked_dates');
        }
        $r = rh_ai_desk_read($db, $user, $conv, 'blocked_dates', ['from' => $bl['from'], 'days' => $bl['days']]);
        if ($r === null) {
            return null;
        }
        return ['text' => rh_ai_desk_blocked_text((array)$r['result'], $bl['when']), 'links' => $r['links'], 'chips' => []];
    }
    // 6. Staff activity (owner fault 2026-10-29: "How many staff were active today")
    if (($sa = rh_ai_desk_staff_intent($l)) !== null) {
        if (!rh_ai_tool_allowed($user, 'staff_activity')) {
            return rh_ai_desk_declined($user, 'staff_activity');
        }
        $args = ['from' => $sa['from'], 'to' => $sa['to']] + ($sa['staff'] !== '' ? ['staff' => $sa['staff']] : []);
        $r = rh_ai_desk_read($db, $user, $conv, 'staff_activity', $args);
        if ($r === null) {
            return null;
        }
        $text = $sa['top'] !== null ? rh_ai_desk_staff_top_text((array)$r['result'], $sa['when'], (int)$sa['top']) : rh_ai_desk_staff_text((array)$r['result'], $sa['when']);
        return ['text' => $text, 'links' => $r['links'], 'chips' => $sa['staff'] === '' ? ['Who is online now?'] : [],
            'local' => ['tool' => 'staff_activity', 'view' => $args + ['_when' => $sa['when']] + ($sa['top'] !== null ? ['_top' => (int)$sa['top']] : [])]];
    }
    // 7. Who changed a setting and when (2026-11-14, the settings change log): local only, for people who may use the
    // staff activity lookup AND open System Logs (the screen that shows these rows). Never a model tool (hard limits).
    if (($sc = rh_ai_desk_settings_intent($l)) !== null) {
        if (!rh_ai_settings_changes_allowed($user)) {
            return rh_ai_desk_declined($user, 'staff_activity');
        }
        rh_ai_step_set($db, (int)$user['id'], 'Checking settings changes');
        $res = rh_ai_t_settings_changes($db, $user, array_filter(['setting' => $sc['setting'], 'from' => $sc['from'], 'to' => $sc['to']], static fn($v) => $v !== ''));
        $res = rh_ai_vault_protect($db, $conv, $res); // names as tokens and values scrubbed, as every lookup result (shown real on screen)
        return ['text' => rh_ai_desk_settings_text($res, $sc['when']), 'links' => [['label' => 'Open System Logs', 'url' => 'system-logs.php#log-settings']], 'chips' => []];
    }
    // 8. Who changed a price, cost or recipe amount and when (sync 2026-12-01, the price & value change log): local only,
    // behind the same permissions as the settings changes (System Logs shows these rows). Never a model tool.
    if (($vq = rh_ai_desk_values_intent($l)) !== null) {
        if (!rh_ai_settings_changes_allowed($user)) {
            return rh_ai_desk_declined($user, 'staff_activity');
        }
        rh_ai_step_set($db, (int)$user['id'], 'Checking price & value changes');
        $res = rh_ai_t_value_changes($db, $user, array_filter(['item' => $vq['item'], 'area' => $vq['area'], 'from' => $vq['from'], 'to' => $vq['to']], static fn($v) => $v !== ''));
        $res = rh_ai_vault_protect($db, $conv, $res); // names as tokens and values scrubbed, as every lookup result (shown real on screen)
        return ['text' => rh_ai_desk_values_text($res, $vq['when']), 'links' => [['label' => 'Open System Logs', 'url' => 'system-logs.php']], 'chips' => []];
    }
    return null;
}

/**
 * A card prepared from plain words: the booking is found (focus, screen, name or reference), then rh_ai_propose checks
 * this person's own permissions and the business type and works out the read-only preview. Nothing changes until Confirm.
 */
function rh_ai_desk_card(PDO $db, array $user, int $conv, array $ci, array $state, int $pageBooking): array
{
    $key = (string)$ci['key'];
    if (!isset(rh_ai_action_registry()[$key])) {
        return ['text' => 'That one needs the screen.', 'links' => [], 'chips' => []];
    }
    // "Room 12 is clean" with no housekeeping job open (QA 2026-10-29): the room's own status, never an error
    if ($key === 'housekeeping_progress' && (string)($ci['step'] ?? '') === 'complete' && (string)$ci['room'] !== '' && rh_ai_page_modules_on('housekeeping.php')) {
        $a4 = rh_ai_desk_room_clean($db, $user, $conv, (string)$ci['room']);
        if ($a4 !== null) {
            return $a4;
        }
    }
    $prefill = [];
    if (in_array($key, ['housekeeping_progress', 'maintenance_progress', 'housekeeping_verify', 'maintenance_verify'], true)) {
        $prefill = ['room' => (string)$ci['room']] + (isset($ci['step']) ? ['step' => (string)$ci['step']] : []);
    } else {
        $prefill['booking_id'] = (string)$ci['who']; // '' = the booking in focus (or on screen)
        if ((string)$ci['room'] !== '' && in_array($key, ['assign_room', 'check_in'], true)) {
            $prefill['room'] = (string)$ci['room'];
        }
        if ($key === 'booking_note' && trim((string)($ci['note'] ?? '')) !== '') {
            $prefill['note'] = mb_substr((string)$ci['note'], 0, 1000);
        }
    }
    // The guided steps: the same checks first, then only what is still missing is asked (often nothing: the card at once)
    return rh_ai_guided_begin($db, $user, $conv, $key, '', '', $prefill, $state, $pageBooking);
}

/**
 * "Room 12 is clean" when the room has no open housekeeping job: a room still marked for cleaning gets the Individual
 * Rooms status card (Available), with that screen's permission; a room already available just says so. null = the room
 * has an open job (the normal card), or no such room (the card's own message).
 */
function rh_ai_desk_room_clean(PDO $db, array $user, int $conv, string $room): ?array
{
    $r = rh_ai_act_room($db, $room);
    if (!$r) {
        return null;
    }
    $st = $db->prepare("SELECT COUNT(*) FROM housekeeping_assignments WHERE individual_room_id = ? AND status IN ('pending','in_progress')");
    $st->execute([(int)$r['id']]);
    if ((int)$st->fetchColumn() > 0) {
        return null;
    }
    $status = (string)$r['status'];
    if ($status === 'available' || $status === 'occupied') {
        return ['text' => 'Room ' . $r['room_number'] . ' has no open housekeeping job and is already marked ' . str_replace('_', ' ', $status) . ' - nothing to change.', 'links' => [], 'chips' => [], 'route' => 'local'];
    }
    if ($status !== 'cleaning') {
        return ['text' => 'Room ' . $r['room_number'] . ' has no open housekeeping job. It is marked ' . str_replace('_', ' ', $status) . ' - that is changed on Individual Rooms or Room Maintenance, not by marking it clean.', 'links' => [], 'chips' => [], 'route' => 'local'];
    }
    if (rh_ai_action_problem($user, 'room_status') !== '') {
        return ['text' => 'Room ' . $r['room_number'] . ' has no open housekeeping job; it is still marked for cleaning. Setting it to available is done on Individual Rooms, which is outside what your account can do - a supervisor can do it.', 'links' => [], 'chips' => [], 'route' => 'local'];
    }
    $p = rh_ai_propose($db, $user, $conv, 'room_status', ['room' => (string)$r['room_number'], 'status' => 'available', 'reason' => 'Cleaned (no housekeeping job was open)'], false);
    rh_ai_message_add($db, $conv, 'tool', '', ['tool_name' => 'propose_room_status', 'args' => ['room' => (string)$r['room_number'], 'status' => 'available'], 'result' => $p['json'], 'agent' => 'local']);
    if (!$p['ok']) {
        return ['text' => 'Room ' . $r['room_number'] . ' has no open housekeeping job. ' . rh_ai_scrub_outbound($db, $conv, (string)$p['error']), 'links' => [], 'chips' => [], 'route' => 'local'];
    }
    return ['text' => 'Room ' . $r['room_number'] . ' has no open housekeeping job, so the card below sets the room itself to Available (the same as Change status on Individual Rooms). Nothing changes until you tap **Confirm**.',
        'links' => [], 'chips' => [], 'cards' => [(int)$p['card']['id']], 'route' => 'local'];
}

// ── "No booking for X" is checked before it goes out (owner fault 2026-10-29) ──

/**
 * Sentences of a reply that say one NAMED person or record has nothing: "No booking was found for Mr [STAFF_2]",
 * "I couldn't find a booking under X", "X has no bookings", "No gym member called X", "No event booking for X".
 * A sentence about a date or a period ("no booking for today") is a narrower answer and is left alone.
 * @return array<int,array{0:string,1:string}> sentence number => [subject, name as written (tokens kept)]
 */
function rh_ai_named_absence_claims(string $reply): array
{
    $subjects = ['bookings' => '(?:room )?(?:bookings?|reservations?|stays?)', 'gym_members' => '(?:gym )?(?:members?|memberships?)', 'conference' => '(?:conference|event) (?:bookings?|enquir(?:y|ies)|inquir(?:y|ies))'];
    $lead = '(?:(?:sorry|unfortunately|it (?:looks|seems) like|i\'m afraid|i checked(?: and)?|however),? )?';
    $prep = '(?:for|under|in the name of|named|called|matching|with the name|by the name(?: of)?)';
    $out = [];
    // "for DR. [GUEST_1]" is one sentence: a title's full stop never ends it (owner fault 2026-11-21)
    foreach (preg_split('/(?<=[.!?;])(?<!\bmr\.|\bmrs\.|\bms\.|\bdr\.|\bprof\.)\s+|\n+/iu', $reply) as $i => $s) {
        $s = trim((string)preg_replace('/[\s.!?;]+$/u', '', str_replace(['’', '‘', '*'], ["'", "'", ''], trim((string)$s))));
        if ($s === '') {
            continue;
        }
        foreach (['conference', 'gym_members', 'bookings'] as $k) {
            $x = '(?:' . $subjects[$k] . ')';
            // "No unpaid balance or booking was found for X" (owner fault 2026-11-21): money words before the booking word
            $mp = $k === 'bookings' ? '(?:(?:unpaid|outstanding|open|money|balances?|payments?|amounts?|owed|due) (?:or |and |nor )?){0,4}' : '';
            $shapes = [
                '/^' . $lead . '(?:there (?:is|are|was|were) )?no ' . $mp . $x . '(?: (?:was|were|has been|have been|is|are|could be))?(?: (?:found|on file|on record|in the system|listed|booked|made))? ' . $prep . ' (?<name>.+)$/iu',
                '/^' . $lead . 'i (?:couldn\'t|could not|can\'t|cannot|didn\'t|did not|was unable to|wasn\'t able to) (?:find|see|locate) (?:a |an |any )?' . $mp . $x . ' ' . $prep . ' (?<name>.+)$/iu',
                '/^' . $lead . 'no ' . $x . ' match(?:es|ed)? (?<name>.+)$/iu',
                '/^' . $lead . '(?<name>.+?) (?:has|have) no ' . $x . '(?: (?:on file|on record|in the system|yet))?$/iu',
                '/^' . $lead . '(?<name>.+?) (?:does not|doesn\'t|did not|didn\'t) have (?:a |an |any )' . $x . '(?: (?:on file|on record|in the system|yet))?$/iu',
            ];
            if ($k === 'bookings') {
                $shapes[] = '/^' . $lead . 'there (?:is|are|was) no guest (?:named|called|by the name(?: of)?) (?<name>.+)$/iu';
            }
            foreach ($shapes as $re) {
                if (!preg_match($re, $s, $g)) {
                    continue;
                }
                $name = trim((string)preg_replace('/(?:,? (?:in the system|on file|on record|yet|at all|so far|in our records|right now))+$/iu', '', trim((string)$g['name'])), " \"'");
                if (rh_ai_named_absence_name_ok($name)) {
                    $out[$i] = [$k, $name];
                }
                continue 3;
            }
        }
    }
    return $out;
}

/** Is this a person's or record's name (a token or a capitalised word), not a date, period or pronoun? */
function rh_ai_named_absence_name_ok(string $name): bool
{
    if ($name === '' || mb_strlen($name) > 70) {
        return false;
    }
    if (preg_match('/\b(today|tomorrow|tonight|yesterday|this|next|last|week|month|year|weekend|those|these|that date|the dates?|them|him|her|it|then|period|range|between|from|until|night|nights)\b/iu', $name)
        || preg_match('/\b(jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\b|\d{4}-\d{2}-\d{2}/iu', $name)) {
        return false;
    }
    $plain = (string)preg_replace('/\[(?:GUEST|STAFF|BK|EMAIL|PHONE)_\d+\]/', '', $name);
    if (preg_match('/\d/', $plain)) {
        return false;
    }
    // "We have no bookings", "The hotel has no bookings", "The guest has no booking": not a name
    if (preg_match('/^(?:we|you|they|i|he|she|it|there|the|this|that|our|your|their|his|her|its|guests?|staff|hotel|system|someone|anyone|nobody|no one|everyone)\b/iu', trim($plain))) {
        return false;
    }
    return $plain !== $name || (bool)preg_match('/(?:^|\s)\p{Lu}\p{L}+/u', $plain);
}

/**
 * The reply with each false "no booking / member / event booking for X" replaced by what IS there, found with the same
 * search the lookups use (exact, then the clearly closest name, then close names to ask about). A claim the search backs
 * (nothing close either) is left as it is. Lookups go through rh_ai_run_tool (this person's permissions); results join
 * $budget (evidence, and the booking a turn settles on).
 */
function rh_ai_named_absence_fix(PDO $db, array $user, int $conv, string $reply, array &$budget): string
{
    $claims = rh_ai_named_absence_claims($reply);
    if (!$claims) {
        return $reply;
    }
    $parts = preg_split('/(?<=[.!?;])(?<!\bmr\.|\bmrs\.|\bms\.|\bdr\.|\bprof\.)\s+|\n+/iu', $reply); // the same split as the claims
    $swap = [];
    foreach ($claims as $i => [$subject, $name]) {
        unset($asWritten);
        $q = trim((string)preg_replace('/^(?:mr|mrs|ms|miss|mx|dr|prof|mister|madam|sir)\.?\s+/iu', '', rh_ai_vault_rehydrate($db, $conv, rh_ai_vault_canon($name))));
        if ($q === '') {
            continue;
        }
        if (rh_ai_vault_unresolved_in($q)) {
            // A name token with no value: the one person this question names is checked instead (owner fault 2026-11-14);
            // otherwise it cannot be checked, so it is not said - the sign-out line only when names really were cleared
            $fromQ = rh_ai_vault_args_from_question($db, $conv, ['q' => $q]);
            if ($fromQ === null) {
                if (isset($parts[$i]) && trim((string)$parts[$i]) !== '') {
                    $swap[] = [trim((string)$parts[$i]), rh_ai_vault_unresolved_line($db, $conv, false)];
                }
                continue;
            }
            $q = (string)$fromQ['q'];
            $asWritten = $name;
            $name = (string)array_key_first(rh_ai_vault_question_people($db, $conv));
        }
        $tool = ['bookings' => 'search_bookings', 'gym_members' => 'gym_watch', 'conference' => 'events_pipeline'][$subject];
        $args = ['bookings' => ['query' => $q], 'gym_members' => ['member' => $q], 'conference' => ['query' => $q]][$subject];
        if (!rh_ai_tool_allowed($user, $tool)) {
            continue; // cannot be checked for this person: their lookup said what it said
        }
        $r = rh_ai_run_tool($db, $user, $conv, $tool, $args);
        if (!$r['ok']) {
            continue;
        }
        $budget['evidence'] = (string)($budget['evidence'] ?? '') . "\n" . $r['json'];
        $budget['results'][] = [$tool, (array)$r['result'], $args];
        $res = (array)$r['result'];
        $new = '';
        if ($subject === 'bookings') {
            $rows = is_array($res['bookings'] ?? null) ? $res['bookings'] : [];
            $close = is_array($res['close_matches'] ?? null) ? $res['close_matches'] : [];
            if (count($rows) === 1) {
                $new = 'Checked again: there is a booking for ' . $name . ' - ' . rh_ai_booking_line($rows[0]) . '.';
            } elseif ($rows) {
                $new = 'Checked again: ' . count($rows) . ' bookings match ' . $name . ':' . rh_ai_local_lines(array_map('rh_ai_booking_line', array_slice($rows, 0, 3)));
            } elseif ($close) {
                $opts = array_map('rh_ai_booking_option', $close);
                $last = array_pop($opts);
                $new = 'No booking is under exactly ' . $name . ', but these are close: ' . ($opts ? implode(', ', $opts) . ' or ' : '') . $last . '.';
            }
        } else {
            $match = (string)($res['match'] ?? '');
            if ($match === 'one' || $match === 'several' || !empty($res['read_as'])) {
                $what = $subject === 'gym_members' ? 'a gym member' : 'a conference or event booking';
                $label = $subject === 'gym_members' ? (string)($res['member']['guest_name'] ?? '') : (string)($res['booking']['guest_name'] ?? ($res['booking']['company'] ?? ''));
                $new = 'Checked again: ' . ($match === 'several' ? 'several records match ' . $name : $what . ' does match ' . $name . ($label !== '' ? ' (' . $label . ')' : '')) . ' - ask me to show it.';
            }
        }
        if ($new === '' && isset($asWritten) && isset($parts[$i])) {
            $new = str_replace($asWritten, $name, trim((string)$parts[$i])); // the search backs the claim: said with the name asked about
        }
        unset($asWritten);
        if ($new !== '' && isset($parts[$i]) && trim((string)$parts[$i]) !== '') {
            $swap[] = [trim((string)$parts[$i]), $new];
        }
    }
    foreach ($swap as [$raw, $new]) { // replaced where it stands (the rest of the reply keeps its lines)
        $p = strpos($reply, $raw);
        if ($p !== false) {
            $reply = substr_replace($reply, $new, $p, strlen($raw));
        }
    }
    return $reply;
}

// ── One word of a name that belongs to more than one person ─────────────────

/**
 * The turn note for single-word name tokens in the question that are also part of another name in this chat, or that
 * staff and guests share (owner fault 2026-10-29: "Mr Nthani" left as a staff token while the booking's guest was
 * "Charles Nthani", so the model said there was no booking). '' when there is nothing to point out.
 */
function rh_ai_name_part_note(PDO $db, int $conv, string $tok): string
{
    if (!preg_match_all('/\[(GUEST|STAFF)_\d+\]/', $tok, $mm)) {
        return '';
    }
    $v = rh_ai_vault_load($db, $conv);
    $people = rh_ai_vault_people($db);
    $notes = [];
    foreach (array_unique($mm[0]) as $t) {
        $val = (string)($v['tok'][$t] ?? '');
        if ($val === '' || preg_match('/\s/u', trim($val))) {
            continue; // a full name is not ambiguous
        }
        $also = [];
        foreach ($v['tok'] as $ot => $ov) {
            if ($ot !== $t && preg_match('/^\[(GUEST|STAFF)_/', (string)$ot) && preg_match('/(?<![\p{L}])' . preg_quote($val, '/') . '(?![\p{L}])/iu', (string)$ov)) {
                $also[] = $ot;
            }
        }
        $shared = isset($people['shared'][mb_strtolower($val)]);
        if ($also || $shared) {
            $notes[] = $t . ' is one word of a name' . ($also ? ': it is also part of ' . implode(', ', array_slice($also, 0, 4)) : '') . ($shared ? ($also ? ', and' : ':') . ' a guest and a staff member share it' : '');
        }
    }
    return $notes ? 'NAMES: ' . implode('; ', $notes) . '. It may mean any of them: look it up (search_bookings for a guest) before saying anything about it, and never say "no booking" for it without that lookup.' : '';
}
