<?php

/**
 * Automated email jobs run by includes/auto-scheduler.php (and scripts/auto-scheduler-run.php).
 *
 *  - overdue_payment_reminders  checked-out room balances + conference / event / gym accounts
 *                               past their due date; stages from automated_email_reminder_stages
 *                               (default 1,3,7 days overdue, max 3), invoice PDF attached.
 *                               A GROUP booking is chased ONCE per group and payer for the whole group
 *                               balance, with the group invoice (owner 2026-11-13; rh_auto_group_reminders).
 *  - quotation_expiry_reminder  sent quotations that expire within automated_email_quotation_days.
 *  - tentative_hold_reminder    one reminder per hold, tentative_reminder_hours before it lapses.
 *  - tentative_expired_notice   guest + hotel notice once a hold has lapsed (last 24 h).
 *  - prearrival_payment_reminders  confirmed bookings that still owe money before arrival; stages from
 *                               prearrival_payment_reminder_days (default 30,15,4 days before check-in),
 *                               only the current stage, once per stage, once per group (owner 2026-11-25).
 *  - nightly_backup             runs the backup engine (includes/db-backup.php) once a day after 01:00;
 *                               rh_backup_alert() emails the administrator when it fails, when no good
 *                               backup exists for 36 hours, or when no off-site copy was downloaded for 7 days.
 *  - prearrival_reminders / poststay_review_requests / gym_membership_renewal
 *                               the former cron senders; they call the SAME library functions the
 *                               scripts/ wrappers call and keep their original settings and dedupe
 *                               tables (guest_communication_log, gym_reminder_log).
 *
 * Every job returns ['checked','sent','skipped','errors'[,'deferred']]. Sends are idempotent via
 * automated_email_log (UNIQUE job/account_type/account_id/stage, claimed BEFORE sending) and
 * re-check the live balance immediately before sending, so a payment made a second ago stops the email.
 * While automated_email_test_recipient is set, dedupe rows use a 'test:' stage prefix so test sends
 * never block the real ones.
 */

require_once __DIR__ . '/auto-scheduler.php';
require_once __DIR__ . '/../config/email.php';
require_once __DIR__ . '/arrivals-chase.php'; // rh_auto_prearrival_days + the shared owing-arrivals WHERE + job 'arrivals_chase'

if (!function_exists('rh_job_overdue_payment_reminders')) {

    /* ── helpers ─────────────────────────────────────────────────────── */

    function rh_auto_module_on(string $key): bool
    {
        if ($key === 'events') {
            return !function_exists('isEventsEnabled') || isEventsEnabled();
        }
        return !function_exists('moduleEnabled') || moduleEnabled($key);
    }

    /** @return int[] ascending, 1..3 distinct day thresholds. */
    function rh_auto_reminder_stages(): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', rh_auto_setting('automated_email_reminder_stages')) as $p) {
            $n = (int)$p;
            if ($n >= 1 && $n <= 365) {
                $out[$n] = $n;
            }
        }
        $out = array_values($out);
        sort($out);
        $out = array_slice($out, 0, 3);
        return $out ?: [1, 3, 7];
    }

    function rh_auto_terms_days(): int
    {
        return max(0, min(120, (int)rh_auto_setting('automated_email_payment_terms_days')));
    }

    function rh_auto_lookback_days(): int
    {
        return max(1, min(365, (int)rh_auto_setting('automated_email_lookback_days')));
    }

    function rh_auto_site_base(): string
    {
        $base = trim((string)getSetting('site_url', ''));
        if ($base === '' && defined('BASE_URL')) {
            $base = (string)BASE_URL;
        }
        return rtrim($base, '/');
    }

    function rh_auto_money(float $v): string
    {
        return number_format($v, 2);
    }

    /** "How to pay" block (HTML) for the reminder templates. */
    function rh_auto_pay_instructions(string $reference, string $type): string
    {
        $e = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $html = '<p style="margin:0 0 8px;"><strong>How to pay</strong> &mdash; please quote <strong>' . $e($reference) . '</strong> as your payment reference.</p>';
        $bank = [
            'Bank'         => trim((string)getSetting('bank_name', '')),
            'Account name' => trim((string)getSetting('bank_account_name', '')),
            'Account no.'  => trim((string)getSetting('bank_account_number', '')),
            'Branch'       => trim((string)getSetting('bank_branch', '')),
        ];
        $lines = [];
        foreach ($bank as $label => $val) {
            if ($val !== '') {
                $lines[] = $e($label) . ': <strong>' . $e($val) . '</strong>';
            }
        }
        if ($lines) {
            $html .= '<p style="margin:0 0 8px;">' . implode('<br>', $lines) . '</p>';
        }
        $html .= '<p style="margin:0 0 8px;">You can also pay at reception or by mobile money / card by arrangement';
        $phone = trim((string)getSetting('phone_main', ''));
        if ($phone !== '') {
            $html .= ' &mdash; call us on ' . $e($phone);
        }
        $html .= '.</p>';
        $base = rh_auto_site_base();
        if ($type === 'room' && $base !== '') {
            $html .= '<p style="margin:0;">View your booking online: <a href="' . $e($base . '/booking-lookup.php') . '" style="color:#524b3f;">' . $e($base . '/booking-lookup.php') . '</a></p>';
        }
        return $html;
    }

    /** Template variables for the reminder / quotation templates (shell vars come from buildBookingEmailVariables). */
    function rh_auto_template_vars(string $name, string $email, array $extra): array
    {
        return buildBookingEmailVariables(['guest_name' => $name, 'guest_email' => $email], null, $extra);
    }

    /* ── overdue account loading ─────────────────────────────────────── */

    /**
     * Load ONE account fresh from the DB with every eligibility rule applied
     * (status, balance above BALANCE_TOLERANCE, valid e-mail). Null = not chaseable right now.
     */
    function rh_auto_load_account(PDO $pdo, string $type, int $id, int $terms): ?array
    {
        $tol = BALANCE_TOLERANCE;
        if ($type === 'room') {
            $st = $pdo->prepare("SELECT b.*, r.name AS room_name, r.image_url FROM bookings b JOIN rooms r ON r.id = b.room_id
                WHERE b.id = ? AND b.status = 'checked-out' AND b.primary_booking_id IS NULL AND b.amount_due > ?" . rh_checkin_arrangement_exclude_sql('b'));
            $st->execute([$id, $tol]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                return null;
            }
            $due = !empty($r['checkout_completed_at']) ? substr((string)$r['checkout_completed_at'], 0, 10) : (string)$r['check_out_date'];
            $a = ['name' => $r['guest_name'], 'email' => $r['guest_email'], 'ref' => $r['booking_reference'], 'due' => $due,
                'invoice_no' => trim((string)($r['final_invoice_number'] ?? '')) !== '' ? (string)$r['final_invoice_number'] : 'STMT-' . $r['booking_reference']];
        } elseif ($type === 'conference') {
            $st = $pdo->prepare("SELECT ci.*, cr.name AS room_name FROM conference_inquiries ci LEFT JOIN conference_rooms cr ON ci.conference_room_id = cr.id
                WHERE ci.id = ? AND ci.status IN ('confirmed','completed') AND ci.amount_due > ?");
            $st->execute([$id, $tol]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                return null;
            }
            $base = !empty($r['event_date']) ? (string)$r['event_date'] : substr((string)$r['created_at'], 0, 10);
            $a = ['name' => $r['contact_person'] ?: $r['company_name'], 'email' => $r['email'], 'ref' => $r['inquiry_reference'],
                'due' => date('Y-m-d', strtotime($base . ' +' . $terms . ' days')), 'invoice_no' => 'STMT-' . $r['inquiry_reference']];
        } elseif ($type === 'gym') {
            $st = $pdo->prepare("SELECT gi.* FROM gym_inquiries gi WHERE gi.id = ? AND gi.status IN ('confirmed','converted','completed') AND gi.amount_due > ?");
            $st->execute([$id, $tol]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                return null;
            }
            $a = ['name' => $r['name'], 'email' => $r['email'], 'ref' => $r['reference_number'],
                'due' => date('Y-m-d', strtotime(substr((string)$r['created_at'], 0, 10) . ' +' . $terms . ' days')), 'invoice_no' => 'STMT-' . $r['reference_number']];
        } elseif ($type === 'event') {
            $st = $pdo->prepare("SELECT ei.*, e.title AS event_title, e.event_date AS event_date FROM event_inquiries ei LEFT JOIN events e ON e.id = ei.event_id
                WHERE ei.id = ? AND ei.status IN ('confirmed','completed') AND ei.amount_due > ?");
            $st->execute([$id, $tol]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                return null;
            }
            $base = !empty($r['event_date']) ? (string)$r['event_date'] : substr((string)$r['created_at'], 0, 10);
            $a = ['name' => $r['name'], 'email' => $r['email'], 'ref' => $r['reference_number'],
                'due' => date('Y-m-d', strtotime($base . ' +' . $terms . ' days')), 'invoice_no' => 'STMT-' . $r['reference_number']];
        } else {
            return null;
        }
        $email = trim((string)$a['email']);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $days = (int)floor((strtotime(date('Y-m-d')) - strtotime($a['due'])) / 86400);
        return $a + ['type' => $type, 'id' => $id, 'email' => $email, 'amount_due' => (float)$r['amount_due'], 'days_overdue' => $days, 'row' => $r];
    }

    /** Candidate ids per account type (cheap SQL pre-filter; each is re-loaded fresh before sending). */
    function rh_auto_overdue_candidates(PDO $pdo, int $minDays, int $lookback, int $terms): array
    {
        $tol = BALANCE_TOLERANCE;
        $out = [];
        $run = static function (string $sql, array $p) use ($pdo): array {
            $st = $pdo->prepare($sql);
            $st->execute($p);
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        };
        if (rh_auto_module_on('bookings')) {
            // Pay-later arrangements (checkin_without_payment) are agreed accounts: never chased automatically.
            // Single rooms only: a group's lead (it has member rooms) is chased once for the whole group
            // (rh_auto_overdue_group_roots / rh_auto_group_reminders), never for its own balance alone.
            $out['room'] = $run("SELECT b.id FROM bookings b WHERE b.status = 'checked-out' AND b.primary_booking_id IS NULL AND b.amount_due > ?" . rh_checkin_arrangement_exclude_sql('b') . "
                AND NOT EXISTS (SELECT 1 FROM bookings grp_m WHERE grp_m.primary_booking_id = b.id)
                AND b.guest_email <> '' AND COALESCE(DATE(b.checkout_completed_at), b.check_out_date) BETWEEN (CURDATE() - INTERVAL ? DAY) AND (CURDATE() - INTERVAL ? DAY)
                ORDER BY b.id LIMIT 200", [$tol, $lookback, $minDays]);
        }
        if (rh_auto_module_on('conference')) {
            $out['conference'] = $run("SELECT ci.id FROM conference_inquiries ci WHERE ci.status IN ('confirmed','completed') AND ci.amount_due > ? AND ci.email <> ''
                AND DATE_ADD(COALESCE(ci.event_date, DATE(ci.created_at)), INTERVAL ? DAY) BETWEEN (CURDATE() - INTERVAL ? DAY) AND (CURDATE() - INTERVAL ? DAY)
                ORDER BY ci.id LIMIT 200", [$tol, $terms, $lookback, $minDays]);
        }
        if (rh_auto_module_on('events')) {
            $out['event'] = $run("SELECT ei.id FROM event_inquiries ei LEFT JOIN events e ON e.id = ei.event_id WHERE ei.status IN ('confirmed','completed') AND ei.amount_due > ? AND ei.email <> ''
                AND DATE_ADD(COALESCE(e.event_date, DATE(ei.created_at)), INTERVAL ? DAY) BETWEEN (CURDATE() - INTERVAL ? DAY) AND (CURDATE() - INTERVAL ? DAY)
                ORDER BY ei.id LIMIT 200", [$tol, $terms, $lookback, $minDays]);
        }
        if (rh_auto_module_on('gym')) {
            $out['gym'] = $run("SELECT gi.id FROM gym_inquiries gi WHERE gi.status IN ('confirmed','converted','completed') AND gi.amount_due > ? AND gi.email <> ''
                AND DATE_ADD(DATE(gi.created_at), INTERVAL ? DAY) BETWEEN (CURDATE() - INTERVAL ? DAY) AND (CURDATE() - INTERVAL ? DAY)
                ORDER BY gi.id LIMIT 200", [$tol, $terms, $lookback, $minDays]);
        }
        return $out;
    }

    /* ── group bookings: ONE reminder per group and payer (owner 2026-11-13) ── */

    /**
     * PURE. Whether every LIVE room of a group is finished. $rows: the group's bookings rows (status, deleted_at,
     * checkout_completed_at, check_out_date). Live = not deleted and not cancelled / expired; a no-show room counts as
     * finished (it still owes its bill). Finished = no live room is pending / confirmed / checked-in AND at least one room
     * is checked out (an all-no-show group has no checkout to count from and is not chased, like a single no-show).
     * last_out: the latest checkout day of the checked-out rooms (checkout_completed_at, else check_out_date).
     * @return array{finished:bool,last_out:string,open:int,checked_out:int}
     */
    function rh_auto_group_finished(array $rows): array
    {
        $last = '';
        $open = 0;
        $out = 0;
        foreach ($rows as $r) {
            if (!empty($r['deleted_at'])) {
                continue;
            }
            $s = strtolower((string)($r['status'] ?? ''));
            if (in_array($s, ['cancelled', 'expired', 'no-show'], true)) {
                continue;
            }
            if ($s !== 'checked-out') {
                $open++;
                continue;
            }
            $out++;
            $d = !empty($r['checkout_completed_at']) ? substr((string)$r['checkout_completed_at'], 0, 10) : substr((string)($r['check_out_date'] ?? ''), 0, 10);
            if ($d > $last) {
                $last = $d;
            }
        }
        return ['finished' => $open === 0 && $out > 0 && $last !== '', 'last_out' => $last, 'open' => $open, 'checked_out' => $out];
    }

    /** PURE. The highest reminder stage (1-based) $days overdue has reached; 0 = none yet. */
    function rh_auto_stage_for_days(int $days, array $stages): int
    {
        $s = 0;
        foreach (array_values($stages) as $i => $threshold) {
            if ($days >= (int)$threshold) {
                $s = $i + 1;
            }
        }
        return $s;
    }

    /**
     * Group roots (the id the members point at through primary_booking_id) worth checking: a group with a room checked
     * out inside the chase window that still has a room owing money (rh_receivable_status_sql). A superset; the exact
     * rule is applied per group by rh_auto_group_reminders(). Newest groups first, so a long backlog never starves this
     * week's groups.
     * @return int[]
     */
    function rh_auto_overdue_group_roots(PDO $pdo, int $minDays, int $lookback): array
    {
        if (!rh_auto_module_on('bookings')) {
            return [];
        }
        if (!function_exists('rh_receivable_status_sql')) {
            require_once __DIR__ . '/../admin/includes/receivables.php';
        }
        $rootX = 'COALESCE(NULLIF(x.primary_booking_id, 0), x.id)';
        $outX = 'COALESCE(DATE(x.checkout_completed_at), x.check_out_date)';
        $p = [$lookback, $minDays, BALANCE_TOLERANCE];
        $st = $pdo->prepare("SELECT DISTINCT $rootX AS root FROM bookings x
            WHERE x.status = 'checked-out' AND x.deleted_at IS NULL
              AND $outX BETWEEN (CURDATE() - INTERVAL ? DAY) AND (CURDATE() - INTERVAL ? DAY)
              AND (COALESCE(x.primary_booking_id, 0) > 0 OR EXISTS (SELECT 1 FROM bookings grp_m WHERE grp_m.primary_booking_id = x.id))
              AND EXISTS (SELECT 1 FROM bookings o WHERE (o.id = $rootX OR o.primary_booking_id = $rootX)
                    AND o.amount_due > ? AND " . rh_receivable_status_sql('room', 'o') . ")
            ORDER BY root DESC LIMIT 200");
        $st->execute($p);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The reminders ONE group owes right now (read-only: SELECTs only, nothing claimed or sent). Rule (owner 2026-11-13,
     * accounting lead's proposal): one reminder per group and payer, for the group's whole balance, once every live room
     * is finished (rh_auto_group_finished). Amount = the amount_due of every room that counts as owed under the one
     * receivables rule (rh_receivable_status_sql('room'): live rooms, owing no-shows, a cancelled room only for what it
     * kept, an expired room only under the group no-show charge) - the same basis as Still owed and the group invoice.
     * Payers: the guest (booker on the group's effective lead) for every room not on a company account; on a company
     * account ONLY the guest's own share (guest_due) - the company share is chased solely by the weekly company statement
     * (rh_job_company_statements), as for single company bookings. Days overdue: from the last room's checkout. A
     * pay-later arrangement on any room = the group is not chased.
     *
     * Dedupe key: account_type 'room' (guest-paid rooms; the SAME key the old per-lead reminder used, so a group chased
     * before keeps its stages) or 'room_g:<company id>' (guest share of a company group); account_id = the group ROOT (the original lead: never changes, even when the lead is cancelled later).
     * Recipient, reference and invoice follow the effective lead (rh_booking_group_effective_lead / rh_billing_doc_scope).
     *
     * @param int[] $stages ascending day thresholds (rh_auto_reminder_stages)
     * @return array{root:int,reason:string,entries:array<int,array<string,mixed>>}
     */
    function rh_auto_group_reminders(PDO $pdo, int $root, array $stages, int $lookback): array
    {
        $out = ['root' => $root, 'reason' => '', 'entries' => []];
        $tol = BALANCE_TOLERANCE;
        if (!function_exists('rh_receivable_status_sql')) {
            require_once __DIR__ . '/../admin/includes/receivables.php';
        }
        if (!function_exists('rh_billing_ready')) {
            require_once __DIR__ . '/billing-accounts.php';
        }
        $st = $pdo->prepare('SELECT b.*, CASE WHEN ' . rh_receivable_status_sql('room', 'b') . ' THEN 1 ELSE 0 END AS rh_owed
            FROM bookings b WHERE b.id = ? OR b.primary_booking_id = ? ORDER BY b.id');
        $st->execute([$root, $root]);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[(int)$r['id']] = $r;
        }
        if (count($rows) <= 1 || !isset($rows[$root])) {
            $out['reason'] = 'not a group';
            return $out;
        }
        if (rh_checkin_arrangement_columns_present($pdo)) {
            foreach ($rows as $r) {
                if (empty($r['deleted_at']) && (int)($r['checkin_without_payment'] ?? 0) === 1) {
                    $out['reason'] = 'pay-later arrangement';
                    return $out;
                }
            }
        }
        $fin = rh_auto_group_finished(array_values($rows));
        if (!$fin['finished']) {
            $out['reason'] = $fin['open'] > 0 ? 'rooms still open' : 'no room checked out';
            return $out;
        }
        $today = date('Y-m-d');
        $daysOf = static function (string $due) use ($today): int {
            return (int)floor((strtotime($today) - strtotime($due)) / 86400);
        };
        $owed = [];
        foreach ($rows as $id => $r) {
            if ((int)$r['rh_owed'] === 1 && (float)$r['amount_due'] > $tol) {
                $owed[$id] = $r;
            }
        }
        if (!$owed) {
            $out['reason'] = 'nothing owed';
            return $out;
        }
        // Who pays each owed room: its company (own, or the group primary's), 0 = the guest.
        $splits = rh_billing_ready($pdo) ? rh_billing_splits_for_rows($pdo, array_values($owed)) : [];
        $sets = [];
        foreach ($owed as $id => $r) {
            $sp = $splits[$id] ?? [];
            $sets[!empty($sp['on_account']) ? (int)$sp['account_id'] : 0][] = $id;
        }
        ksort($sets);
        $eff = rh_booking_group_effective_lead($pdo, $root);
        $booker = $rows[$eff] ?? $rows[$root];
        $email = trim((string)($booker['guest_email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = trim((string)($rows[$root]['guest_email'] ?? ''));
        }
        $guestEmail = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
        foreach ($sets as $accId => $ids) {
            // The document lead of this payer's rooms: the room the group invoice for them is built from.
            $docLead = (int)rh_billing_doc_scope($pdo, (int)$ids[0])['lead'];
            $lead = $rows[$docLead] ?? $booker;
            $ref = (string)$lead['booking_reference'];
            $inv = trim((string)($lead['final_invoice_number'] ?? ''));
            // Attachment: the group invoice for this payer's rooms. The guest share of a company group gets the guest EXTRAS
            // document of each room it owes on
            // (rh_guest_extras_invoice_html: balance = that room's guest_due), never the company's invoice.
            $base = ['root' => $root, 'lead_id' => (int)$lead['id'], 'doc_id' => (int)$ids[0], 'ids' => $ids, 'ref' => $ref,
                'invoice_no' => $inv !== '' ? $inv : 'STMT-' . $ref, 'account_id' => (int)$accId, 'last_out' => $fin['last_out'],
                'docs' => [['kind' => 'group', 'id' => (int)$ids[0]]]];
            $guestDue = $fin['last_out'];
            if ($accId === 0) {
                $amt = 0.0;
                foreach ($ids as $id) {
                    $amt += (float)$owed[$id]['amount_due'];
                }
                $parts = [['payer' => 'guest', 'key_type' => 'room', 'amount' => round($amt, 2), 'due' => $guestDue,
                    'name' => (string)$booker['guest_name'], 'email' => $guestEmail]];
            } else {
                // The company share is NEVER chased here (decision 2026-11-13): the weekly company statement
                // (rh_job_company_statements) is the only chase for company money, as for a single company booking.
                $split = rh_billing_split_for_ids($pdo, $ids, $docLead);
                $extDocs = [];
                $extNos = [];
                foreach ($ids as $id) {
                    if ((float)($splits[$id]['guest_due'] ?? 0) > $tol) {
                        $extDocs[] = ['kind' => 'extras', 'id' => (int)$id];
                        $extNos[] = 'EXT-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$owed[$id]['booking_reference']);
                    }
                }
                $parts = [
                    ['payer' => 'guest', 'key_type' => 'room_g:' . $accId, 'amount' => round((float)$split['guest_due'], 2), 'due' => $guestDue,
                        'name' => (string)$booker['guest_name'], 'email' => $guestEmail, 'docs' => $extDocs,
                        'invoice_no' => $extNos ? implode(', ', $extNos) : $base['invoice_no']],
                ];
            }
            foreach ($parts as $p) {
                if ($p['amount'] <= $tol) {
                    continue;
                }
                $days = $daysOf($p['due']);
                if ($days > $lookback) {
                    continue; // past "Stop chasing after (days overdue)"
                }
                $out['entries'][] = $p + $base + ['days_overdue' => $days, 'stage' => rh_auto_stage_for_days($days, $stages)];
            }
        }
        if (!$out['entries']) {
            $out['reason'] = 'outside the chase window';
        }
        return $out;
    }

    /**
     * Read-only list of what the overdue job would chase now (singles + groups): nothing is claimed, logged or sent.
     * Each row: type, key_type, key_id, ref, payer, name, email, amount, days_overdue, stage (0 = not due yet) and
     * log (the automated_email_log status of that stage, '' = not sent yet). Used by the tests and the dry-run proof.
     */
    function rh_auto_overdue_preview(PDO $pdo, bool $testMode = false): array
    {
        $stages = rh_auto_reminder_stages();
        $terms = rh_auto_terms_days();
        $lookback = rh_auto_lookback_days();
        $prefix = $testMode ? 'test:' : '';
        $logSt = $pdo->prepare("SELECT status FROM automated_email_log WHERE job = 'overdue_payment_reminders' AND account_type = ? AND account_id = ? AND stage = ?");
        $log = static function (string $type, int $id, int $s) use ($logSt, $prefix): string {
            if ($s <= 0) {
                return '';
            }
            $logSt->execute([$type, $id, $prefix . 'r' . $s]);
            return (string)($logSt->fetchColumn() ?: '');
        };
        $rows = [];
        foreach (rh_auto_overdue_candidates($pdo, $stages[0], $lookback, $terms) as $type => $ids) {
            foreach ($ids as $id) {
                $a = rh_auto_load_account($pdo, $type, $id, $terms);
                if (!$a) {
                    continue;
                }
                $s = rh_auto_stage_for_days((int)$a['days_overdue'], $stages);
                $rows[] = ['type' => $type, 'key_type' => $type, 'key_id' => $id, 'ref' => $a['ref'], 'payer' => 'guest', 'name' => $a['name'],
                    'email' => $a['email'], 'amount' => round((float)$a['amount_due'], 2), 'days_overdue' => (int)$a['days_overdue'], 'stage' => $s,
                    'log' => $log($type, $id, $s), 'group' => false];
            }
        }
        foreach (rh_auto_overdue_group_roots($pdo, $stages[0], $lookback) as $root) {
            foreach (rh_auto_group_reminders($pdo, $root, $stages, $lookback)['entries'] as $e) {
                $rows[] = ['type' => 'room', 'key_type' => $e['key_type'], 'key_id' => $root, 'ref' => $e['ref'], 'payer' => $e['payer'], 'name' => $e['name'],
                    'email' => $e['email'], 'amount' => $e['amount'], 'days_overdue' => $e['days_overdue'], 'stage' => $e['stage'],
                    'log' => $log($e['key_type'], $root, (int)$e['stage']), 'group' => true, 'ids' => $e['ids']];
            }
        }
        return $rows;
    }

    /* ── invoice PDF (no new invoice number is ever consumed) ─────────── */

    function rh_auto_require_invoice(): void
    {
        require_once __DIR__ . '/../config/invoice.php';
    }

    /** @return array{0:string,1:string} [filename, pdf bytes] */
    function rh_auto_invoice_pdf(array $a): array
    {
        global $pdo;
        rh_auto_require_invoice();
        $site = (string)getSetting('site_name');
        $mail = rh_guest_contact_email();
        $phone = (string)getSetting('phone_main');
        $addr = getSetting('address_line1') . ', ' . getSetting('address_line2') . ', ' . getSetting('address_country');
        $cur = (string)getSetting('currency_symbol');
        $no = (string)$a['invoice_no'];
        $row = $a['row'];
        if ($a['type'] === 'room') {
            if (function_exists('getBookingRoomLabel')) {
                $lbl = getBookingRoomLabel((int)$row['id']);
                if ($lbl !== '') {
                    $row['room_name'] = trim((string)$row['room_name'] . ' - ' . $lbl);
                }
            }
            $st = $pdo->prepare("SELECT b.id, b.booking_reference, b.total_amount, b.child_supplement_total, b.tourism_levy_amount, b.vat_amount, b.total_with_vat,
                    b.occupancy_type, b.number_of_nights, r.name AS room_name FROM bookings b JOIN rooms r ON b.room_id = r.id
                    WHERE (b.id = ? OR b.primary_booking_id = ?) ORDER BY b.id ASC");
            $st->execute([(int)$row['id'], (int)$row['id']]);
            $group = $st->fetchAll(PDO::FETCH_ASSOC);
            if (count($group) <= 1) {
                $group = [];
            } elseif (function_exists('getBookingRoomLabel')) {
                foreach ($group as &$g) {
                    $lbl = getBookingRoomLabel((int)$g['id']);
                    if ($lbl !== '') {
                        $g['room_name'] = trim((string)$g['room_name'] . ' - ' . $lbl);
                    }
                }
                unset($g);
            }
            $html = buildInvoiceHTML($row, $no, $site, $mail, $phone, $addr, $cur, $group);
        } elseif ($a['type'] === 'conference') {
            $html = buildConferenceInvoiceHTML($row, $no, $site, $mail, $phone, $addr, $cur);
        } elseif ($a['type'] === 'gym') {
            $html = buildGymInvoiceHTML($row, $no, $site, $mail, $phone, $addr, $cur);
        } else {
            $html = buildEventInvoiceHTML($row, $no, $site, $mail, $phone, $addr, $cur);
        }
        $file = preg_replace('/[^A-Za-z0-9_-]+/', '-', $no) . '.pdf';
        return [$file, bookingRenderPdfFromHtml($html, 'Invoice ' . $no)];
    }

    /**
     * HTML of the GROUP invoice for one payer's rooms: exactly the document config/invoice.php builds for $docId
     * (rh_invoice_doc_rows: the group from its effective lead, or only the rooms billed to the same payer). Never
     * consumes an invoice number and writes no file. $totals: the invoice's own total / paid / balance.
     */
    function rh_auto_group_invoice_html(PDO $pdo, int $docId, string $no, ?array &$totals = null): string
    {
        rh_auto_require_invoice();
        $doc = rh_invoice_doc_rows($pdo, $docId);
        if ($doc === null) {
            throw new RuntimeException('group invoice: booking not found');
        }
        $addr = getSetting('address_line1') . ', ' . getSetting('address_line2') . ', ' . getSetting('address_country');
        return buildInvoiceHTML($doc['booking'], $no, (string)getSetting('site_name'), rh_guest_contact_email(), (string)getSetting('phone_main'), $addr,
            (string)getSetting('currency_symbol'), $doc['group_bookings'], null, false, $totals);
    }

    /**
     * The documents of ONE group reminder entry (rh_auto_group_reminders 'docs'), as [number, html, balance] each:
     * 'group' = the group invoice for that payer's rooms (balance = the invoice's own balance), 'extras' = the guest extras
     * document of one room on a company account (balance = that room's guest_due). Read-only, no number consumed.
     * @return array<int,array{0:string,1:string,2:float}>
     */
    function rh_auto_group_entry_docs(PDO $pdo, array $e): array
    {
        rh_auto_require_invoice();
        $out = [];
        foreach ($e['docs'] ?? [] as $d) {
            if (($d['kind'] ?? '') === 'extras') {
                $st = $pdo->prepare('SELECT b.*, r.name AS room_name FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id WHERE b.id = ?');
                $st->execute([(int)$d['id']]);
                $b = $st->fetch(PDO::FETCH_ASSOC);
                $no = $b ? 'EXT-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$b['booking_reference']) : '';
                $html = $b ? rh_guest_extras_invoice_html($b, $no) : '';
                if ($html !== '') {
                    $out[] = [$no, $html, (float)rh_booking_bill_split($pdo, (int)$d['id'])['guest_due']];
                }
                continue;
            }
            $t = null;
            $html = rh_auto_group_invoice_html($pdo, (int)$d['id'], (string)$e['invoice_no'], $t);
            $out[] = [(string)$e['invoice_no'], $html, (float)($t['balance'] ?? 0)];
        }
        return $out;
    }

    /** @return array<int,array{0:string,1:string}> [filename, pdf bytes] of each document of a group reminder entry. */
    function rh_auto_group_entry_pdfs(PDO $pdo, array $e): array
    {
        $out = [];
        foreach (rh_auto_group_entry_docs($pdo, $e) as [$no, $html]) {
            $out[] = [preg_replace('/[^A-Za-z0-9_-]+/', '-', $no) . '.pdf', bookingRenderPdfFromHtml($html, 'Invoice ' . $no)];
        }
        return $out;
    }

    /* ── job: overdue payment reminders ──────────────────────────────── */

    /**
     * Company statements (owner D6 2026-11-13, migration 084): once a week per company (stage = ISO week), its account
     * statement to the company billing email (+ the company CC + automated_job_company_statements_cc) while at least one
     * of its bookings is past its due date. A company with no billing email is skipped and logged (never sent anywhere
     * else). Off by default (rh_scheduler_jobs). The guest is never emailed by this job.
     */
    function rh_job_company_statements(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        if (!function_exists('rh_billing_ready')) {
            require_once __DIR__ . '/billing-accounts.php';
        }
        if (!rh_billing_ready($pdo)) {
            return $res;
        }
        $job = 'company_statements';
        $stage = (!empty($o['test_mode']) ? 'test:' : '') . 'w' . date('oW');
        $cc = rh_billing_email_list((string)rh_auto_setting('automated_job_company_statements_cc'));
        foreach (rh_billing_accounts($pdo, true) as $acc) {
            if (!rh_scheduler_budget_ok()) {
                $res['deferred'] = true;
                break;
            }
            $res['checked']++;
            $t = rh_billing_account_totals($pdo, (int)$acc['id']);
            if ($t['overdue'] <= BALANCE_TOLERANCE) {
                $res['skipped']++;
                continue;
            }
            $to = (string)(rh_billing_email_list((string)($acc['billing_email'] ?? ''))[0] ?? '');
            if ($to === '') {
                rh_auto_log_skip($pdo, $job, 'company', (int)$acc['id'], $stage, 'no billing email');
                $res['skipped']++;
                continue;
            }
            // Test mode: the statement goes only to the test address, no copies (rh_billing_send_pdf applies the same rule).
            $route = rh_billing_mail_route($to, $cc, 'Account statement - ' . $acc['name'], rh_billing_test_recipient());
            if (!$route['send']) {
                rh_auto_log_skip($pdo, $job, 'company', (int)$acc['id'], $stage, $route['note']);
                $res['skipped']++;
                continue;
            }
            if (!rh_auto_log_claim($pdo, $job, 'company', (int)$acc['id'], $stage, $route['to'], $route['subject'])) {
                $res['skipped']++;
                continue;
            }
            try {
                rh_scheduler_budget_spend();
                $r = rh_billing_send_statement($pdo, (int)$acc['id'], $cc);
                if (!empty($r['success'])) {
                    rh_auto_log_finish($pdo, $job, 'company', (int)$acc['id'], $stage, 'sent');
                    $res['sent']++;
                } else {
                    rh_auto_log_finish($pdo, $job, 'company', (int)$acc['id'], $stage, 'failed', (string)$r['message']);
                    $res['errors'][] = $acc['name'] . ': ' . $r['message'];
                }
            } catch (Throwable $e) {
                rh_auto_log_finish($pdo, $job, 'company', (int)$acc['id'], $stage, 'failed', $e->getMessage());
                $res['errors'][] = $acc['name'] . ': ' . $e->getMessage();
            }
        }
        return $res;
    }

    /**
     * Send ONE overdue reminder stage: supersede the earlier stages, render the template, claim the never-twice row
     * (job, $type, $id, stage) and send with the invoice PDF ($pdf() => list of [file, bytes]; a PDF failure still sends).
     * $a: name, email, amount_due, due, days_overdue, invoice_no, ref, pay_type ('room' / 'conference' / ...),
     * ctx_type, ctx_id (the account the Emails-sent log names).
     */
    function rh_auto_overdue_send(PDO $pdo, array &$res, string $job, string $type, int $id, int $s, string $prefix, array $a, callable $pdf): void
    {
        for ($i = 1; $i < $s; $i++) {
            rh_auto_log_skip($pdo, $job, $type, $id, $prefix . 'r' . $i, 'superseded by stage ' . $s);
        }
        $stage = $prefix . 'r' . $s;

        $vars = rh_auto_template_vars((string)$a['name'], $a['email'], [
            'amount_due' => rh_auto_money($a['amount_due']),
            'due_date' => date('F j, Y', strtotime($a['due'])),
            'days_overdue' => (string)$a['days_overdue'],
            'invoice_number' => $a['invoice_no'],
            'account_reference' => $a['ref'],
            'pay_instructions' => rh_auto_pay_instructions((string)$a['ref'], (string)$a['pay_type']),
        ]);
        $tpl = renderBookingEmailTemplate('payment_reminder_' . min($s, 3), $vars);
        if (!$tpl) {
            $res['skipped']++; // template switched off in the editor = stage switched off
            return;
        }
        if (!rh_auto_log_claim($pdo, $job, $type, $id, $stage, $a['email'], $tpl['subject'])) {
            $res['skipped']++; // already sent / being sent
            return;
        }
        try {
            $attach = [];
            try {
                foreach ($pdf() as [$file, $bytes]) {
                    $attach[] = ['content' => $bytes, 'name' => $file, 'mime' => 'application/pdf'];
                }
            } catch (Throwable $e) {
                error_log('auto-email invoice pdf ' . $type . '#' . $id . ': ' . $e->getMessage());
            }
            rh_scheduler_budget_spend();
            $emailCtx = null; // end any earlier guard before the next one is built on top of it
            $emailCtx = function_exists('rh_email_context') ? rh_email_context(['kind' => 'payment_reminder'] + rh_email_ctx_account((string)$a['ctx_type'], (int)$a['ctx_id'], (string)($a['ref'] ?? ''))) : null;
            try {
                $r = sendEmailWithAttachments($a['email'], (string)$a['name'], $tpl['subject'], $tpl['html_body'], $attach, (string)$tpl['text_body']);
            } finally {
                $emailCtx = null;
            }
            if (!empty($r['success'])) {
                rh_auto_log_finish($pdo, $job, $type, $id, $stage, 'sent');
                $res['sent']++;
            } else {
                rh_auto_log_finish($pdo, $job, $type, $id, $stage, 'failed', (string)($r['message'] ?? 'unknown'));
                $res['errors'][] = $a['ref'] . ': ' . (string)($r['message'] ?? 'send failed');
            }
        } catch (Throwable $e) {
            rh_auto_log_finish($pdo, $job, $type, $id, $stage, 'failed', $e->getMessage());
            $res['errors'][] = $a['ref'] . ': ' . $e->getMessage();
        }
    }

    function rh_job_overdue_payment_reminders(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        $job = 'overdue_payment_reminders';
        $stages = rh_auto_reminder_stages();
        $terms = rh_auto_terms_days();
        $lookback = rh_auto_lookback_days();
        $prefix = !empty($o['test_mode']) ? 'test:' : '';
        $cands = rh_auto_overdue_candidates($pdo, $stages[0], $lookback, $terms);

        foreach ($cands as $type => $ids) {
            foreach ($ids as $id) {
                if (!rh_scheduler_budget_ok()) {
                    $res['deferred'] = true;
                    break 2;
                }
                $res['checked']++;
                $a = rh_auto_load_account($pdo, $type, $id, $terms); // fresh balance re-check
                if (!$a) {
                    $res['skipped']++;
                    continue;
                }
                $s = rh_auto_stage_for_days((int)$a['days_overdue'], $stages);
                if ($s === 0) {
                    $res['skipped']++;
                    continue;
                }
                rh_auto_overdue_send($pdo, $res, $job, $type, $id, $s, $prefix, $a + ['pay_type' => $type, 'ctx_type' => $type, 'ctx_id' => $id],
                    static function () use ($a): array {
                        return [rh_auto_invoice_pdf($a)];
                    });
            }
        }
        if (!empty($res['deferred'])) {
            return $res;
        }

        // Group bookings (owner 2026-11-13): ONE reminder per group and payer for the whole group balance, with the group
        // invoice. Each group is re-read just before its send (rh_auto_group_reminders), so a payment made a second ago or a
        // room still in the house stops it.
        foreach (rh_auto_overdue_group_roots($pdo, $stages[0], $lookback) as $root) {
            if (!rh_scheduler_budget_ok()) {
                $res['deferred'] = true;
                break;
            }
            $plan = rh_auto_group_reminders($pdo, $root, $stages, $lookback);
            if (!$plan['entries']) {
                $res['checked']++;
                $res['skipped']++;
                continue;
            }
            foreach ($plan['entries'] as $e) {
                if (!rh_scheduler_budget_ok()) {
                    $res['deferred'] = true;
                    break 2;
                }
                $res['checked']++;
                // No valid address (guest without a valid email): skipped and NOT logged, so the
                // stage goes out once an address is added. Never sent to anyone else.
                if ((int)$e['stage'] === 0 || !filter_var((string)$e['email'], FILTER_VALIDATE_EMAIL)) {
                    $res['skipped']++;
                    continue;
                }
                $a = ['name' => $e['name'], 'email' => (string)$e['email'], 'amount_due' => (float)$e['amount'], 'due' => $e['due'],
                    'days_overdue' => (int)$e['days_overdue'], 'invoice_no' => $e['invoice_no'], 'ref' => $e['ref'], 'pay_type' => 'room',
                    'ctx_type' => 'room', 'ctx_id' => (int)$e['lead_id']];
                rh_auto_overdue_send($pdo, $res, $job, (string)$e['key_type'], $root, (int)$e['stage'], $prefix, $a,
                    static function () use ($pdo, $e): array {
                        return rh_auto_group_entry_pdfs($pdo, $e);
                    });
            }
        }
        return $res;
    }

    /* ── job: quotation expiry ───────────────────────────────────────── */

    function rh_auto_days_left_text(string $validUntil): string
    {
        $d = (int)floor((strtotime(substr($validUntil, 0, 10)) - strtotime(date('Y-m-d'))) / 86400);
        return $d <= 0 ? 'today' : ($d === 1 ? 'tomorrow' : 'in ' . $d . ' days');
    }

    function rh_job_quotation_expiry_reminder(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        $job = 'quotation_expiry_reminder';
        $prefix = !empty($o['test_mode']) ? 'test:' : '';
        $days = max(1, min(30, (int)rh_auto_setting('automated_email_quotation_days')));

        $st = $pdo->prepare("SELECT q.id FROM quotations q WHERE q.status = 'sent' AND q.valid_until IS NOT NULL AND q.guest_email <> ''
            AND DATE(q.valid_until) BETWEEN CURDATE() AND (CURDATE() + INTERVAL ? DAY) ORDER BY q.valid_until LIMIT 100");
        $st->execute([$days]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

        $get = $pdo->prepare("SELECT * FROM quotations WHERE id = ? AND status = 'sent' AND valid_until IS NOT NULL AND DATE(valid_until) >= CURDATE()");
        foreach ($ids as $id) {
            if (!rh_scheduler_budget_ok()) {
                $res['deferred'] = true;
                break;
            }
            $res['checked']++;
            $get->execute([$id]);
            $q = $get->fetch(PDO::FETCH_ASSOC);
            $email = $q ? trim((string)$q['guest_email']) : '';
            if (!$q || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $res['skipped']++;
                continue;
            }
            if (($q['booking_type'] ?? 'room') === 'room' && !empty($q['booking_id'])) {
                $b = $pdo->prepare('SELECT status FROM bookings WHERE id = ?');
                $b->execute([(int)$q['booking_id']]);
                $bs = $b->fetchColumn();
                if ($bs !== false && !in_array((string)$bs, ['pending', 'tentative'], true)) {
                    $res['skipped']++; // already confirmed / cancelled / expired - nothing to chase
                    continue;
                }
            }
            if (($q['booking_type'] ?? '') === 'conference' && !empty($q['booking_id'])) {
                $c = $pdo->prepare('SELECT status FROM conference_inquiries WHERE id = ?');
                $c->execute([(int)$q['booking_id']]);
                $cs = $c->fetchColumn();
                if ($cs === false || (string)$cs !== 'pending') {
                    $res['skipped']++; // enquiry confirmed / cancelled / completed / gone - nothing to chase
                    continue;
                }
            }
            $vars = rh_auto_template_vars((string)$q['guest_name'], $email, [
                'quote_reference' => $q['quote_reference'],
                'valid_until' => date('F j, Y', strtotime((string)$q['valid_until'])),
                'days_left' => rh_auto_days_left_text((string)$q['valid_until']),
                'quote_total' => rh_auto_money((float)$q['total_amount']),
            ]);
            $tpl = renderBookingEmailTemplate('quotation_expiry_reminder', $vars);
            if (!$tpl) {
                $res['skipped']++;
                continue;
            }
            $stage = $prefix . 'expiry:' . substr((string)$q['valid_until'], 0, 10);
            if (!rh_auto_log_claim($pdo, $job, 'quotation', $id, $stage, $email, $tpl['subject'])) {
                $res['skipped']++;
                continue;
            }
            try {
                rh_scheduler_budget_spend();
                $r = sendEmail($email, (string)$q['guest_name'], $tpl['subject'], $tpl['html_body'], (string)$tpl['text_body']);
                if (!empty($r['success'])) {
                    rh_auto_log_finish($pdo, $job, 'quotation', $id, $stage, 'sent');
                    $res['sent']++;
                } else {
                    rh_auto_log_finish($pdo, $job, 'quotation', $id, $stage, 'failed', (string)($r['message'] ?? 'unknown'));
                    $res['errors'][] = $q['quote_reference'] . ': ' . (string)($r['message'] ?? 'send failed');
                }
            } catch (Throwable $e) {
                rh_auto_log_finish($pdo, $job, 'quotation', $id, $stage, 'failed', $e->getMessage());
                $res['errors'][] = $q['quote_reference'] . ': ' . $e->getMessage();
            }
        }
        return $res;
    }

    /* ── jobs: tentative holds (replaces scripts/expire_tentative_bookings.php) ─ */

    function rh_auto_tentative_on(): bool
    {
        return (string)getSetting('tentative_bookings_enabled', '1') !== '0' && rh_auto_module_on('bookings');
    }

    /** Remind the guest once, tentative_reminder_hours before the hold lapses (same email as the manual button). */
    function rh_job_tentative_hold_reminder(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        if (!rh_auto_tentative_on() || rh_bookings_never_expire($pdo)) { // never expire: no lapse, so no reminder
            return $res;
        }
        $job = 'tentative_hold_reminder';
        $testMode = !empty($o['test_mode']);
        $prefix = $testMode ? 'test:' : '';
        $hours = rh_tentative_reminder_hours(); // Hotel Settings > Booking expiry (1..168, default 24)

        // Skip holds made in the last hour: the guest has just had the confirmation email.
        $st = $pdo->prepare("SELECT b.id FROM bookings b WHERE b.is_tentative = 1 AND b.status = 'tentative' AND COALESCE(b.reminder_sent, 0) = 0
            AND b.guest_email <> '' AND b.tentative_expires_at > NOW() AND b.tentative_expires_at <= (NOW() + INTERVAL ? HOUR)
            AND b.created_at <= (NOW() - INTERVAL 1 HOUR) ORDER BY b.tentative_expires_at LIMIT 100");
        $st->execute([$hours]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

        $get = $pdo->prepare("SELECT b.*, r.name AS room_name FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id
            WHERE b.id = ? AND b.is_tentative = 1 AND b.status = 'tentative' AND COALESCE(b.reminder_sent, 0) = 0 AND b.tentative_expires_at > NOW()");
        foreach ($ids as $id) {
            if (!rh_scheduler_budget_ok()) {
                $res['deferred'] = true;
                break;
            }
            $res['checked']++;
            $get->execute([$id]);
            $b = $get->fetch(PDO::FETCH_ASSOC);
            $email = $b ? trim((string)$b['guest_email']) : '';
            if (!$b || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $res['skipped']++;
                continue;
            }
            $stage = $prefix . 'hold:' . substr((string)$b['tentative_expires_at'], 0, 16);
            if (!rh_auto_log_claim($pdo, $job, 'room', $id, $stage, $email, 'Tentative hold reminder ' . $b['booking_reference'])) {
                $res['skipped']++;
                continue;
            }
            try {
                rh_scheduler_budget_spend();
                $r = sendTentativeBookingReminderEmail($b);
                if (!empty($r['success'])) {
                    rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'sent');
                    if (!$testMode) {
                        $pdo->prepare('UPDATE bookings SET reminder_sent = 1, reminder_sent_at = NOW() WHERE id = ?')->execute([$id]);
                        logTentativeBookingAction($id, 'reminder_sent', ['source' => 'automatic reminder']);
                    }
                    $res['sent']++;
                } else {
                    rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'failed', (string)($r['message'] ?? 'unknown'));
                    $res['errors'][] = $b['booking_reference'] . ': ' . (string)($r['message'] ?? 'send failed');
                }
            } catch (Throwable $e) {
                rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'failed', $e->getMessage());
                $res['errors'][] = $b['booking_reference'] . ': ' . $e->getMessage();
            }
        }
        return $res;
    }

    /**
     * Tell the guest (and the hotel) once that a hold lapsed. config/database.php expires stale holds on
     * every page load, so this looks for holds that became 'expired' in the last 24 hours.
     */
    function rh_job_tentative_expired_notice(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        if (!rh_auto_tentative_on() || rh_bookings_never_expire($pdo)) { // never expire: no expiry notices
            return $res;
        }
        $job = 'tentative_expired_notice';
        $prefix = !empty($o['test_mode']) ? 'test:' : '';

        $st = $pdo->prepare("SELECT b.id FROM bookings b WHERE b.status = 'expired' AND b.tentative_expires_at IS NOT NULL
            AND b.tentative_expires_at BETWEEN (NOW() - INTERVAL 24 HOUR) AND NOW() AND b.guest_email <> '' ORDER BY b.id LIMIT 100");
        $st->execute();
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

        $get = $pdo->prepare("SELECT b.*, r.name AS room_name FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id WHERE b.id = ? AND b.status = 'expired'");
        foreach ($ids as $id) {
            if (!rh_scheduler_budget_ok()) {
                $res['deferred'] = true;
                break;
            }
            $res['checked']++;
            $get->execute([$id]);
            $b = $get->fetch(PDO::FETCH_ASSOC);
            $email = $b ? trim((string)$b['guest_email']) : '';
            if (!$b || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $res['skipped']++;
                continue;
            }
            $stage = $prefix . 'expired';
            if (!rh_auto_log_claim($pdo, $job, 'room', $id, $stage, $email, 'Tentative hold expired ' . $b['booking_reference'])) {
                $res['skipped']++;
                continue;
            }
            try {
                rh_scheduler_budget_spend();
                $r = sendTentativeBookingExpiredEmail($b);
                if (!empty($r['success'])) {
                    rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'sent');
                    $res['sent']++;
                    try {
                        sendAdminBookingExpiredNotification($b, 'tentative');
                    } catch (Throwable $e) {
                        error_log('auto-email tentative admin notice #' . $id . ': ' . $e->getMessage());
                    }
                } else {
                    rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'failed', (string)($r['message'] ?? 'unknown'));
                    $res['errors'][] = $b['booking_reference'] . ': ' . (string)($r['message'] ?? 'send failed');
                }
            } catch (Throwable $e) {
                rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'failed', $e->getMessage());
                $res['errors'][] = $b['booking_reference'] . ': ' . $e->getMessage();
            }
        }
        return $res;
    }

    /* ── jobs: unpaid pending lapse + confirmed-but-unpaid pay-by deadline ─ */

    /**
     * Guest + hotel notice once an unpaid 'pending' booking lapsed (config/database.php
     * _expireStalePendingBookings() sets status 'expired' on every page load). Pending lapses are the
     * expired bookings that were never tentative holds (no tentative_expires_at), expired in the last 24 h.
     */
    function rh_job_pending_expired_notice(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        if (!rh_auto_module_on('bookings') || rh_bookings_never_expire($pdo)) { // never expire: no expiry notices
            return $res;
        }
        $job = 'pending_expired_notice';
        $prefix = !empty($o['test_mode']) ? 'test:' : '';

        $st = $pdo->prepare("SELECT b.id FROM bookings b WHERE b.status = 'expired' AND b.tentative_expires_at IS NULL AND COALESCE(b.is_tentative, 0) = 0
            AND b.expired_at >= (NOW() - INTERVAL 24 HOUR) AND b.guest_email <> '' ORDER BY b.id LIMIT 100");
        $st->execute();
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

        $get = $pdo->prepare("SELECT b.*, r.name AS room_name FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id WHERE b.id = ? AND b.status = 'expired'");
        foreach ($ids as $id) {
            if (!rh_scheduler_budget_ok()) {
                $res['deferred'] = true;
                break;
            }
            $res['checked']++;
            $get->execute([$id]);
            $b = $get->fetch(PDO::FETCH_ASSOC);
            $email = $b ? trim((string)$b['guest_email']) : '';
            if (!$b || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $res['skipped']++;
                continue;
            }
            // One notice per lapse: a reactivated booking that lapses again gets its own key (migration 093).
            $stage = rh_pending_expired_notice_stage($b, $prefix);
            if (!rh_auto_log_claim($pdo, $job, 'room', $id, $stage, $email, 'Pending booking expired ' . $b['booking_reference'])) {
                $res['skipped']++;
                continue;
            }
            try {
                rh_scheduler_budget_spend();
                $r = sendPendingBookingExpiredEmail($b);
                if (!empty($r['success'])) {
                    rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'sent');
                    $res['sent']++;
                    try {
                        sendAdminBookingExpiredNotification($b, 'pending');
                    } catch (Throwable $e) {
                        error_log('auto-email pending admin notice #' . $id . ': ' . $e->getMessage());
                    }
                } else {
                    rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'failed', (string)($r['message'] ?? 'unknown'));
                    $res['errors'][] = $b['booking_reference'] . ': ' . (string)($r['message'] ?? 'send failed');
                }
            } catch (Throwable $e) {
                rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'failed', $e->getMessage());
                $res['errors'][] = $b['booking_reference'] . ': ' . $e->getMessage();
            }
        }
        return $res;
    }

    /** Candidate ids: confirmed, nothing paid, check-in in the future, confirmed at least $minAgeHours ago.
     *  Bookings with an approved pay-later arrangement (checkin_without_payment) are never candidates. */
    function rh_auto_unpaid_candidates(PDO $pdo, int $minAgeHours): array
    {
        $noPay = rh_booking_has_payment_sql('b');
        $noArr = rh_checkin_arrangement_exclude_sql('b');
        $st = $pdo->prepare("SELECT b.id FROM bookings b WHERE b.status = 'confirmed' AND b.check_in_date > CURDATE()
            AND GREATEST(b.created_at, COALESCE(b.converted_to_confirmed_at, b.created_at)) <= (NOW() - INTERVAL ? HOUR)
            AND NOT {$noPay}{$noArr} ORDER BY b.check_in_date, b.id LIMIT 100");
        $st->execute([$minAgeHours]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Remind the guest once that payment is due before the room is released. */
    function rh_job_unpaid_confirmed_reminder(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        $release = rh_unpaid_release_hours();
        $lead = rh_unpaid_reminder_hours();
        if ($release <= 0 || $lead <= 0 || !rh_auto_module_on('bookings')) {
            return $res;
        }
        if (!function_exists('logBookingEvent')) {
            require_once __DIR__ . '/booking-timeline.php';
        }
        $job = 'unpaid_confirmed_reminder';
        $prefix = !empty($o['test_mode']) ? 'test:' : '';

        $ids = rh_auto_unpaid_candidates($pdo, max(1, $release - $lead));
        $get = $pdo->prepare("SELECT b.*, r.name AS room_name FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id WHERE b.id = ? AND b.status = 'confirmed'");
        foreach ($ids as $id) {
            if (!rh_scheduler_budget_ok()) {
                $res['deferred'] = true;
                break;
            }
            $res['checked']++;
            $get->execute([$id]);
            $b = $get->fetch(PDO::FETCH_ASSOC);
            $email = $b ? trim((string)$b['guest_email']) : '';
            $deadline = $b ? rh_unpaid_confirmed_deadline($b) : null;
            if (!$b || $deadline === null || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $res['skipped']++;
                continue;
            }
            // The deadline the guest is told: never earlier than one reminder-lead from now.
            $told = date('Y-m-d H:i:s', max(strtotime($deadline), time() + $lead * 3600));
            $stage = $prefix . 'reminder';
            if (!rh_auto_log_claim($pdo, $job, 'room', $id, $stage, $email, 'Payment reminder ' . $b['booking_reference'])) {
                $res['skipped']++;
                continue;
            }
            try {
                rh_scheduler_budget_spend();
                $r = sendUnpaidConfirmedReminderEmail($b, date('F j, Y g:i A', strtotime($told)));
                if (!empty($r['success'])) {
                    rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'sent');
                    if ($prefix === '' && function_exists('logBookingEvent')) {
                        logBookingEvent($id, (string)$b['booking_reference'], 'Payment reminder sent', 'reminder',
                            'Confirmed booking has no payment; guest told to pay by ' . date('j M Y H:i', strtotime($told)) . ' or the room is released.',
                            null, null, 'system', null, 'Scheduler', ['pay_by' => $told]);
                    }
                    $res['sent']++;
                } else {
                    rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'failed', (string)($r['message'] ?? 'unknown'));
                    $res['errors'][] = $b['booking_reference'] . ': ' . (string)($r['message'] ?? 'send failed');
                }
            } catch (Throwable $e) {
                rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'failed', $e->getMessage());
                $res['errors'][] = $b['booking_reference'] . ': ' . $e->getMessage();
            }
        }
        return $res;
    }

    /* ── payment reminders before arrival (owner 2026-11-25) ─────────── */

    // rh_auto_prearrival_days(): includes/arrivals-chase.php (shared with the arrivals-to-chase list).

    /**
     * PURE. The stage due now for a stay $daysUntil days away: the smallest stage D with $daysUntil <= D, so a booking
     * made 10 days out gets the 15-day stage now and never the 30-day one. 0 = none (arrival today or past, or further
     * away than the largest stage).
     */
    function rh_auto_prearrival_stage(int $daysUntil, array $days): int
    {
        if ($daysUntil <= 0) {
            return 0;
        }
        $pick = 0;
        foreach ($days as $d) {
            $d = (int)$d;
            if ($d >= $daysUntil && ($pick === 0 || $d < $pick)) {
                $pick = $d;
            }
        }
        return $pick;
    }

    /**
     * Groups (by lead id: primary_booking_id, else the booking itself) with a confirmed room arriving within the largest
     * stage that still owes money. Leaves out pay-later arrangements and company-billed bookings (own or lead's).
     * With $days: only the groups whose stage due now (earliest confirmed arrival, as rh_auto_prearrival_plan works it
     * out) is not done yet under $prefix ('' live / 'test:'), nearest arrival first, at most $limit. "Done" = sent or
     * skipped, or failed 3 times, under any room of the group (so a group whose root moved by "Make primary" is not
     * reminded twice). Groups already reminded at their stage never take the $limit slots, so every due group is reached
     * (QA 2026-11-25). Small hotels: two extra light queries per run. $today (midnight timestamp) for tests.
     *
     * @return int[]
     */
    function rh_auto_prearrival_candidates(PDO $pdo, int $maxDays, array $days = [], string $prefix = '', ?int $today = null, int $limit = 200): array
    {
        $limit = max(1, $limit);
        $roots = rh_prearrival_owing_roots($pdo, $maxDays, 5000); // includes/arrivals-chase.php: the WHERE the chase list shares
        if (!$roots || !$days) {
            return array_slice($roots, 0, $limit);
        }
        $rootSet = array_flip($roots);
        $in = implode(',', array_fill(0, count($roots), '?'));
        $st = $pdo->prepare("SELECT id, COALESCE(NULLIF(primary_booking_id, 0), id) AS root, status, check_in_date, deleted_at
            FROM bookings WHERE id IN ({$in}) OR primary_booking_id IN ({$in})");
        $st->execute(array_merge($roots, $roots));
        $first = [];
        $rootOf = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $root = (int)$r['root'];
            if (!isset($rootSet[$root])) {
                continue;
            }
            $rootOf[(int)$r['id']] = $root;
            if (strtolower((string)$r['status']) === 'confirmed' && $r['deleted_at'] === null) {
                $ci = (string)$r['check_in_date'];
                if (!isset($first[$root]) || $ci < $first[$root]) {
                    $first[$root] = $ci;
                }
            }
        }
        $done = [];
        if ($rootOf && rh_auto_log_table_ready($pdo)) {
            $stages = array_map(static fn($d) => $prefix . 'pre:' . (int)$d, array_values($days));
            $ids = array_keys($rootOf);
            $lg = $pdo->prepare("SELECT account_id, stage FROM automated_email_log
                WHERE job = 'prearrival_payment_reminders' AND account_type = 'room'
                  AND account_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                  AND stage IN (" . implode(',', array_fill(0, count($stages), '?')) . ")
                  AND (status IN ('sent', 'skipped') OR (status = 'failed' AND attempts >= 3))");
            $lg->execute(array_merge($ids, $stages));
            $cut = strlen($prefix . 'pre:');
            foreach ($lg->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $done[$rootOf[(int)$l['account_id']]][(int)substr((string)$l['stage'], $cut)] = true;
            }
        }
        return rh_auto_prearrival_due_roots($first, $done, $days, $today ?? strtotime(date('Y-m-d')), $limit);
    }

    /**
     * PURE. Which groups still have their stage due now: $firstByRoot = root => earliest confirmed arrival (Y-m-d),
     * $doneByRoot = root => [stage => true] already done. Nearest arrival first (then root), at most $limit.
     * @return int[]
     */
    function rh_auto_prearrival_due_roots(array $firstByRoot, array $doneByRoot, array $days, int $today, int $limit): array
    {
        $due = [];
        foreach ($firstByRoot as $root => $date) {
            $ci = strtotime((string)$date);
            if ($ci === false) {
                continue;
            }
            $stage = rh_auto_prearrival_stage((int)round(($ci - $today) / 86400), $days);
            if ($stage === 0 || isset($doneByRoot[$root][$stage])) {
                continue;
            }
            $due[] = [$ci, (int)$root];
        }
        sort($due);
        return array_slice(array_column($due, 1), 0, max(1, $limit));
    }

    /**
     * Read-only, fresh from the database: what the reminder for group/booking $root would say right now.
     * ['send' => false, 'why' => ...] when nothing is due, else ['send' => true, 'stage' => D, 'days_until', 'total',
     * 'paid', 'balance', 'lead' => booking row (with room_name), 'email', 'name', 'rooms' => confirmed room count].
     * Rules: confirmed rooms only; the whole group is left out when any live room is checked in, has a pay-later
     * arrangement or is on a company account, or when a room was created / confirmed less than 24 hours ago;
     * money = rh_prearrival_group_money (the confirmed rooms netted, floored at 0 for the group); the stage and 'arrival'
     * follow the earliest confirmed arrival; 'lead' = rh_prearrival_group_lead (the chase list's pick).
     */
    function rh_auto_prearrival_plan(PDO $pdo, int $root, array $days, ?int $today = null): array
    {
        $today = $today ?? strtotime(date('Y-m-d'));
        $st = $pdo->prepare("SELECT b.*, COALESCE(r.name, '') AS room_name,
                (GREATEST(b.created_at, COALESCE(b.converted_to_confirmed_at, b.created_at)) > (NOW() - INTERVAL 24 HOUR)) AS is_recent
            FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id
            WHERE (b.id = ? OR b.primary_booking_id = ?) AND b.deleted_at IS NULL
              AND b.status NOT IN ('cancelled', 'no-show', 'expired', 'checked-out')
            ORDER BY b.id");
        $st->execute([$root, $root]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return ['send' => false, 'why' => 'gone'];
        }
        $noArr = rh_checkin_arrangement_exclude_sql('b');
        $chk = $pdo->prepare("SELECT COUNT(*) FROM bookings b WHERE (b.id = ? OR b.primary_booking_id = ?) AND b.deleted_at IS NULL
              AND b.status NOT IN ('cancelled', 'no-show', 'expired', 'checked-out'){$noArr}");
        $chk->execute([$root, $root]);
        if ((int)$chk->fetchColumn() !== count($rows)) {
            return ['send' => false, 'why' => 'pay_later_or_company'];
        }
        // Staff "Confirm" on a pending booking does not set converted_to_confirmed_at; it logs a status change on the
        // booking timeline. A room confirmed that way in the last 24 hours also counts as recent (QA 2026-11-25).
        $justConfirmed = false;
        try {
            $ids = array_map(static fn($r) => (int)$r['id'], $rows);
            $tl = $pdo->prepare("SELECT COUNT(*) FROM booking_timeline_logs WHERE booking_id IN ("
                . implode(',', array_fill(0, count($ids), '?')) . ") AND action_type = 'status_change' AND new_value = 'confirmed'
                AND created_at > (NOW() - INTERVAL 24 HOUR)");
            $tl->execute($ids);
            $justConfirmed = (int)$tl->fetchColumn() > 0;
        } catch (Throwable $e) {
            $justConfirmed = false; // no timeline table: the 24-hour rule falls back to created / converted dates
        }
        $confirmed = [];
        foreach ($rows as $r) {
            $s = strtolower((string)$r['status']);
            if ($s === 'checked-in') {
                return ['send' => false, 'why' => 'arrived'];
            }
            if ($s === 'confirmed') {
                if (!empty($r['is_recent']) || $justConfirmed) {
                    return ['send' => false, 'why' => 'recent'];
                }
                $confirmed[] = $r;
            }
        }
        if (!$confirmed) {
            return ['send' => false, 'why' => 'not_confirmed'];
        }
        // The group netted (an overpaid room offsets the others), floored at 0: the chase list's own rule.
        $money = rh_prearrival_group_money($confirmed);
        $first = $money['first'];
        $paid = $money['paid'];
        $balance = $money['balance'];
        if ($balance <= BALANCE_TOLERANCE) {
            return ['send' => false, 'why' => 'paid'];
        }
        $daysUntil = $first === null ? 0 : (int)round(($first - $today) / 86400);
        $stage = rh_auto_prearrival_stage($daysUntil, $days);
        if ($stage === 0) {
            return ['send' => false, 'why' => 'no_stage', 'days_until' => $daysUntil];
        }
        // Sent to the group's lead (the lead room, or the room that stands in for a cancelled lead): the chase list's pick.
        $lead = rh_prearrival_group_lead($pdo, $root, $rows, $confirmed);
        $email = trim((string)($lead['guest_email'] ?? ''));
        $name = (string)($lead['guest_name'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            foreach ($confirmed as $r) {
                if (filter_var(trim((string)$r['guest_email']), FILTER_VALIDATE_EMAIL)) {
                    $email = trim((string)$r['guest_email']);
                    $name = (string)$r['guest_name'];
                    break;
                }
            }
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['send' => false, 'why' => 'no_email'];
        }
        unset($lead['is_recent']);
        return ['send' => true, 'stage' => $stage, 'days_until' => $daysUntil, 'paid' => round($paid, 2),
            'balance' => round($balance, 2), 'arrival' => date('Y-m-d', (int)$first), 'total' => $money['total'], 'lead' => $lead, 'email' => $email,
            'name' => $name, 'rooms' => count($confirmed)];
    }

    /**
     * Payment reminders before arrival (owner 2026-11-25): a confirmed booking (a group once, to its lead, for the whole
     * group's balance) that still owes money gets the reminder of the stage due now, each stage at most once, never the
     * missed earlier ones; it stops by itself once paid. Pending bookings are left out (they lapse unpaid on their own).
     */
    function rh_job_prearrival_payment_reminders(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        if (!rh_auto_module_on('bookings')) {
            return $res;
        }
        if (!function_exists('logBookingEvent')) {
            require_once __DIR__ . '/booking-timeline.php';
        }
        $job = 'prearrival_payment_reminders';
        $prefix = !empty($o['test_mode']) ? 'test:' : '';
        $days = rh_auto_prearrival_days();

        foreach (rh_auto_prearrival_candidates($pdo, max($days), $days, $prefix) as $root) {
            if (!rh_scheduler_budget_ok()) {
                $res['deferred'] = true;
                break;
            }
            $res['checked']++;
            $plan = rh_auto_prearrival_plan($pdo, $root, $days); // fresh: a payment made a second ago stops the email
            if (empty($plan['send'])) {
                $res['skipped']++;
                continue;
            }
            $lead = $plan['lead'];
            $ref = (string)$lead['booking_reference'];
            // arrival = the earliest confirmed arrival the days count from (a group's lead may arrive later).
            $info = ['days_until' => $plan['days_until'], 'arrival' => $plan['arrival'], 'total' => $plan['total'], 'paid' => $plan['paid'], 'balance' => $plan['balance']];
            $tpl = rh_prearrival_payment_email_build($lead, $info);
            if ($tpl === null) {
                $res['skipped']++; // template switched off in the editor = job sends nothing
                continue;
            }
            $stage = $prefix . 'pre:' . $plan['stage'];
            if (!rh_auto_log_claim($pdo, $job, 'room', $root, $stage, $plan['email'], (string)$tpl['subject'])) {
                $res['skipped']++; // this stage was already sent / is being sent
                continue;
            }
            try {
                rh_scheduler_budget_spend();
                $r = sendPrearrivalPaymentReminderEmail($lead, $info, $plan['email'], $plan['name'], $tpl);
                if (!empty($r['success'])) {
                    rh_auto_log_finish($pdo, $job, 'room', $root, $stage, 'sent');
                    if ($prefix === '' && function_exists('logBookingEvent')) {
                        logBookingEvent((int)$lead['id'], $ref, 'Payment reminder before arrival sent (' . $plan['days_until'] . ((int)$plan['days_until'] === 1 ? ' day' : ' days') . ' before)', 'reminder',
                            'Guest reminded to pay ' . getSetting('currency_symbol', 'MWK') . ' ' . number_format($plan['balance'], 2)
                                . ' before arriving on ' . date('j M Y', strtotime($plan['arrival']))
                                . ($plan['rooms'] > 1 ? ' (whole group, ' . $plan['rooms'] . ' rooms)' : '') . '. Sent to ' . $plan['email'] . '.',
                            null, null, 'system', null, 'Scheduler',
                            ['email_type' => 'prearrival_payment_reminder', 'stage_days' => $plan['stage'], 'balance' => $plan['balance']]);
                    }
                    $res['sent']++;
                } else {
                    rh_auto_log_finish($pdo, $job, 'room', $root, $stage, 'failed', (string)($r['message'] ?? 'unknown'));
                    $res['errors'][] = $ref . ': ' . (string)($r['message'] ?? 'send failed');
                }
            } catch (Throwable $e) {
                rh_auto_log_finish($pdo, $job, 'room', $root, $stage, 'failed', $e->getMessage());
                $res['errors'][] = $ref . ': ' . $e->getMessage();
            }
        }
        return $res;
    }

    /**
     * Release a confirmed booking that still has no payment: re-check under a row lock, cancel it with nothing
     * retained (nothing was ever paid), free the room stock and any assigned unit, and write the reason to the
     * status timeline and cancellation_log. @return bool true when this call released it.
     */
    function rh_release_unpaid_confirmed_booking(PDO $pdo, int $id, int $hours): bool
    {
        $reason = 'Auto-released: no payment received within ' . $hours . ' hours of booking (pay-by deadline passed)';
        $noPay = rh_booking_has_payment_sql('b');
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare("SELECT b.* FROM bookings b WHERE b.id = ? FOR UPDATE");
            $lock->execute([$id]);
            $b = $lock->fetch(PDO::FETCH_ASSOC);
            // Re-checked under the lock: an arrangement switched on a second ago still saves the booking.
            $still = $pdo->prepare("SELECT 1 FROM bookings b WHERE b.id = ? AND b.status = 'confirmed' AND b.check_in_date > CURDATE() AND NOT {$noPay}" . rh_checkin_arrangement_exclude_sql('b'));
            $still->execute([$id]);
            if (!$b || !$still->fetchColumn()) {
                $pdo->rollBack();
                return false;
            }
            $pdo->prepare("UPDATE bookings SET status = 'cancelled', is_tentative = 0, tentative_expires_at = NULL, cancellation_retained_amount = 0, updated_at = NOW() WHERE id = ? AND status = 'confirmed'")
                ->execute([$id]);
            // Same stock/unit release cancelRoomBookingSettled() performs for a confirmed booking.
            $pdo->prepare("UPDATE rooms SET rooms_available = rooms_available + 1 WHERE id = ? AND rooms_available < total_rooms")->execute([$b['room_id']]);
            updateBookingRoomsStatus($id, 'available', 'Booking auto-released (unpaid): ' . $b['booking_reference'], null);
            // Check-in is still in the future, so no orders can exist; release the room holds and open quotations.
            rh_release_booking_holds($pdo, $id, 0, 'unpaid booking auto-released');
            if (!recalculateBookingFinancials($id)) {
                throw new RuntimeException('could not recalculate balance');
            }
            if (function_exists('logBookingStatusChange')) {
                logBookingStatusChange($id, (string)$b['booking_reference'], 'confirmed', 'cancelled', 'system', null, 'Scheduler', $reason);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('unpaid release #' . $id . ': ' . $e->getMessage());
            return false;
        }
        logCancellationToDatabase($id, (string)$b['booking_reference'], 'room', (string)($b['guest_email'] ?? ''), 0, $reason, false, 'auto-release');
        return true;
    }

    /** Release confirmed bookings still unpaid once the pay-by deadline (and the reminder notice period) passed. */
    function rh_job_unpaid_confirmed_release(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        $hours = rh_unpaid_release_hours();
        // Test runs never change booking state.
        if ($hours <= 0 || !empty($o['test_mode']) || !rh_auto_module_on('bookings')) {
            return $res;
        }
        if (!function_exists('logBookingEvent')) {
            require_once __DIR__ . '/booking-timeline.php';
        }
        $job = 'unpaid_confirmed_release';
        $lead = rh_unpaid_reminder_hours();

        $ids = rh_auto_unpaid_candidates($pdo, $hours);
        $get = $pdo->prepare("SELECT b.*, r.name AS room_name FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id WHERE b.id = ?");
        // The guest must have had the reminder (sent or given up after 3 tries) and a full notice period.
        $rem = $pdo->prepare("SELECT 1 FROM automated_email_log WHERE job = 'unpaid_confirmed_reminder' AND account_type = 'room' AND account_id = ? AND stage = 'reminder'
            AND ((status = 'sent' AND updated_at <= (NOW() - INTERVAL ? HOUR)) OR (status = 'failed' AND attempts >= 3))");
        foreach ($ids as $id) {
            $res['checked']++;
            $get->execute([$id]);
            $b = $get->fetch(PDO::FETCH_ASSOC);
            if (!$b) {
                $res['skipped']++;
                continue;
            }
            $email = trim((string)$b['guest_email']);
            $hasEmail = filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
            if ($lead > 0 && $hasEmail) {
                $rem->execute([$id, max(1, $lead)]);
                if (!$rem->fetchColumn()) {
                    $res['skipped']++;
                    continue;
                }
            }
            if (!rh_release_unpaid_confirmed_booking($pdo, $id, $hours)) {
                $res['skipped']++;
                continue;
            }
            $res['sent']++;
            try {
                if ($hasEmail && rh_scheduler_budget_ok()) {
                    $stage = 'released';
                    if (rh_auto_log_claim($pdo, $job, 'room', $id, $stage, $email, 'Booking released ' . $b['booking_reference'])) {
                        rh_scheduler_budget_spend();
                        $r = sendUnpaidConfirmedReleasedEmail($b);
                        if (!empty($r['success'])) {
                            rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'sent');
                        } else {
                            rh_auto_log_finish($pdo, $job, 'room', $id, $stage, 'failed', (string)($r['message'] ?? 'unknown'));
                            $res['errors'][] = $b['booking_reference'] . ': ' . (string)($r['message'] ?? 'send failed');
                        }
                    }
                }
                sendAdminBookingExpiredNotification($b, 'unpaid_confirmed');
            } catch (Throwable $e) {
                $res['errors'][] = $b['booking_reference'] . ': ' . $e->getMessage();
            }
        }
        return $res;
    }

    /* ── migrated cron senders (same library functions the scripts/ wrappers call) ─ */

    function rh_auto_normalise_legacy(array $r): array
    {
        return ['checked' => (int)($r['checked'] ?? 0), 'sent' => (int)($r['sent'] ?? 0), 'skipped' => (int)($r['skipped'] ?? 0),
            'errors' => (array)($r['errors'] ?? []), 'disabled' => !empty($r['disabled'])];
    }

    function rh_job_prearrival_reminders(PDO $pdo, array $o = []): array
    {
        require_once __DIR__ . '/../admin/includes/guest-lifecycle-lib.php';
        $r = rh_auto_normalise_legacy(guest_run_prearrival_reminders($pdo));
        rh_auto_log_run_summary($pdo, 'prearrival_reminders', $r);
        return $r;
    }

    function rh_job_poststay_review_requests(PDO $pdo, array $o = []): array
    {
        require_once __DIR__ . '/../admin/includes/guest-lifecycle-lib.php';
        $r = rh_auto_normalise_legacy(guest_run_poststay_review_requests($pdo));
        rh_auto_log_run_summary($pdo, 'poststay_review_requests', $r);
        return $r;
    }

    function rh_job_gym_membership_renewal(PDO $pdo, array $o = []): array
    {
        require_once __DIR__ . '/../admin/includes/gym-reminders-lib.php';
        $raw = gym_run_expiry_reminders($pdo);
        $r = rh_auto_normalise_legacy($raw);
        if (!empty($raw['pending_migration'])) {
            $r['errors'][] = 'gym_reminder_log table missing';
        }
        rh_auto_log_run_summary($pdo, 'gym_membership_renewal', $r);
        return $r;
    }

    /* ── job: nightly database backup (replaces the backup crontab line) ─ */

    /** CLI php binary: under PHP-FPM / LiteSpeed, PHP_BINARY is the server binary, not the CLI. */
    function rh_auto_php_cli(): string
    {
        $bin = (string)PHP_BINARY;
        $base = strtolower(basename($bin));
        if (PHP_SAPI !== 'cli' && ($bin === '' || strpos($base, 'fpm') !== false || strpos($base, 'lsphp') !== false || strpos($base, 'cgi') !== false)) {
            foreach ([PHP_BINDIR . '/php', '/usr/local/bin/php', '/usr/bin/php'] as $cand) {
                if (@is_file($cand) && @is_executable($cand)) {
                    return $cand;
                }
            }
        }
        return $bin !== '' ? $bin : 'php';
    }

    /** Run a project PHP script in a child process. @return array{ok:bool,exit:int,output:string} */
    function rh_auto_run_php_script(string $script, array $args = []): array
    {
        $disabled = array_map('trim', explode(',', strtolower((string)ini_get('disable_functions'))));
        $can = static function (string $f) use ($disabled): bool {
            return function_exists($f) && !in_array($f, $disabled, true);
        };
        if (!$can('escapeshellarg') || (!$can('proc_open') && !$can('exec'))) {
            return ['ok' => false, 'exit' => 127, 'output' => 'proc_open and exec are disabled on this server'];
        }
        $cmd = escapeshellarg(rh_auto_php_cli()) . ' ' . escapeshellarg($script);
        foreach ($args as $a) {
            $cmd .= ' ' . escapeshellarg((string)$a);
        }
        if ($can('proc_open')) {
            $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($script, 2));
            if (is_resource($proc)) {
                $out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = (int)proc_close($proc);
                return ['ok' => $exit === 0, 'exit' => $exit, 'output' => trim($out)];
            }
        }
        if ($can('exec')) {
            $lines = [];
            $exit = 1;
            @exec($cmd . ' 2>&1', $lines, $exit);
            return ['ok' => $exit === 0, 'exit' => (int)$exit, 'output' => trim(implode("\n", $lines))];
        }
        return ['ok' => false, 'exit' => 127, 'output' => 'proc_open and exec are disabled on this server'];
    }

    /**
     * Tell the hotel administrator about a backup problem, in plain words. Kinds:
     *   failed            the nightly backup did not work
     *   stale             no good backup for over 36 hours
     *   offsite_reminder  no copy has been downloaded off the server for over 7 days
     * At most one email per kind per 24 hours (offsite_reminder: per 7 days), tracked in
     * site_settings 'last_backup_alert_<kind>_at'. Never attaches the dump. With no admin email
     * set it logs that once a day and carries on.
     *
     * @param string $detail technical line for the administrator (shown small, escaped)
     * @param array  $opts   dry_run (bool): decide and build the message but send/stamp nothing
     * @return array{sent:bool,reason:string,subject?:string,to?:string,html?:string,text?:string}
     */
    function rh_backup_alert(PDO $pdo, string $kind, string $detail, array $opts = []): array
    {
        require_once __DIR__ . '/db-backup.php';
        $windows = ['failed' => 86400, 'stale' => 86400, 'offsite_reminder' => 7 * 86400];
        if (!isset($windows[$kind])) {
            return ['sent' => false, 'reason' => 'unknown_kind'];
        }
        $dry  = !empty($opts['dry_run']);
        $root = dirname(__DIR__);
        $read = static function (string $key) use ($pdo): int {
            try {
                $st = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = ?');
                $st->execute([$key]);
                $v = $st->fetchColumn();
                return $v === false ? 0 : (int)(strtotime((string)$v) ?: 0);
            } catch (Throwable $e) {
                return 0;
            }
        };
        $key = 'last_backup_alert_' . $kind . '_at';
        $lastSent = $read($key);
        if ($lastSent > 0 && (time() - $lastSent) < $windows[$kind]) {
            return ['sent' => false, 'reason' => 'recently_sent'];
        }

        $to = trim((string)getEmailSetting('email_admin_email', ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $lastNote = $read('last_backup_alert_noemail_at');
            if (!$dry && ($lastNote === 0 || (time() - $lastNote) >= 86400)) {
                rh_db_backup_log($root, 'ALERT not sent (' . $kind . '): no administrator email address is set in Email Settings.');
                rh_db_backup_stamp($pdo, ['last_backup_alert_noemail_at' => date('Y-m-d H:i:s')], $root);
            }
            return ['sent' => false, 'reason' => 'no_admin_email'];
        }

        $lastAt  = strtotime((string)rh_auto_setting_fresh($pdo, 'last_backup_at')) ?: 0;
        $hours   = $lastAt > 0 ? (int)floor((time() - $lastAt) / 3600) : 0;
        $site    = trim((string)getSetting('site_name', 'Hotel')) ?: 'Hotel';
        if ($kind === 'failed') {
            [$what, $means, $todo] = rh_db_backup_explain(rh_db_backup_code_from_error($detail));
            $subject = $site . ': last night\'s data backup did not work';
        } elseif ($kind === 'stale') {
            $what  = $lastAt > 0
                ? 'Your hotel data has not been backed up for ' . $hours . ' hours (the last good backup was on ' . date('j M Y \a\t H:i', $lastAt) . ').'
                : 'Your hotel data has no backup recorded yet.';
            $means = 'If the system failed now, recent bookings and payments could be lost.';
            $todo  = 'Open Backups and press Run Backup Now. If it does not work, contact your IT support.';
            $subject = $site . ': your hotel data has not been backed up for ' . ($lastAt > 0 ? $hours . ' hours' : 'a while');
        } else {
            $what  = 'No copy of your hotel data has been saved away from the server in over a week.';
            $means = 'All backups sit on the same server as the hotel system. If that server were lost or damaged, the backups would be lost with it.';
            $todo  = 'Open Backups, press Download beside the newest backup, and keep the file somewhere safe (a USB drive or cloud storage you control).';
            $subject = $site . ': please save a copy of your backup off the server';
        }
        $link = rh_auto_site_base() . '/admin/backup-management.php';
        $e = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:0 auto;color:#1f2937;line-height:1.5;">'
            . '<h2 style="margin:0 0 12px;font-size:20px;color:#111827;">' . $e($subject) . '</h2>'
            . '<p style="margin:0 0 6px;"><strong>What happened</strong><br>' . $e($what) . '</p>'
            . '<p style="margin:0 0 6px;"><strong>What it means</strong><br>' . $e($means) . '</p>'
            . '<p style="margin:0 0 14px;"><strong>What to do</strong><br>' . $e($todo) . '</p>'
            . '<p style="margin:0 0 16px;"><a href="' . $e($link) . '" style="display:inline-block;background:#8B7355;color:#ffffff;padding:11px 22px;text-decoration:none;border-radius:6px;font-weight:bold;">Open Backups</a></p>'
            . ($detail !== '' ? '<p style="margin:0;font-size:12px;color:#6b7280;">Details for the administrator: ' . $e($detail) . '</p>' : '')
            . '</div>';
        $text = $subject . "\n\nWhat happened\n" . $what . "\n\nWhat it means\n" . $means . "\n\nWhat to do\n" . $todo
            . "\n\nOpen Backups: " . $link . ($detail !== '' ? "\n\nDetails for the administrator: " . $detail : '') . "\n";

        if ($dry) {
            return ['sent' => false, 'reason' => 'would_send', 'subject' => $subject, 'to' => $to, 'html' => $html, 'text' => $text];
        }
        $r = sendEmail($to, 'Administrator', $subject, $html, $text);
        $ok = !empty($r['success']);
        // A failed send is retried in about 3 hours, not on every scheduler run.
        $stampAt = $ok ? time() : (time() - $windows[$kind] + 3 * 3600);
        rh_db_backup_stamp($pdo, [$key => date('Y-m-d H:i:s', $stampAt)], $root);
        rh_db_backup_log($root, 'ALERT ' . $kind . ($ok ? ' emailed' : ' could not be emailed: ' . (string)($r['message'] ?? '')));
        return ['sent' => $ok, 'reason' => $ok ? 'sent' : 'send_failed', 'subject' => $subject, 'to' => $to];
    }

    /**
     * Run on every scheduler run (before the per-job interval gate): warn when the last good
     * backup is older than 36 hours, and remind about an off-site copy after 7 days.
     * Never throws. A local copy (Windows / localhost) stays silent.
     */
    function rh_backup_health_check(PDO $pdo): void
    {
        try {
            $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
            if (PHP_OS_FAMILY === 'Windows' || preg_match('/localhost|127\.0\.0\.1|\.local$/', $host)) {
                return;
            }
            require_once __DIR__ . '/db-backup.php';
            // Quiet while a restore is running (the settings it reads are being replaced).
            $restoring = $pdo->query("SELECT IS_USED_LOCK('rh_db_restore')")->fetchColumn();
            if ($restoring !== null && $restoring !== false) {
                return;
            }
            $lastAt = strtotime(rh_auto_setting_fresh($pdo, 'last_backup_at')) ?: 0;
            if ($lastAt <= 0 || (time() - $lastAt) > 36 * 3600) {
                $err = trim(rh_auto_setting_fresh($pdo, 'last_backup_error'));
                $errAt = trim(rh_auto_setting_fresh($pdo, 'last_backup_error_at'));
                rh_backup_alert($pdo, 'stale', $err !== '' ? 'Last attempt' . ($errAt !== '' ? ' (' . $errAt . ')' : '') . ' failed: ' . $err : '');
            }
            $files = rh_db_backup_list(dirname(__DIR__));
            if ($files) {
                $dl = strtotime(rh_auto_setting_fresh($pdo, 'last_backup_downloaded_at')) ?: 0;
                $ref = $dl > 0 ? $dl : (int)end($files)['ts']; // never downloaded: count from the oldest backup
                if ((time() - $ref) > 7 * 86400) {
                    rh_backup_alert($pdo, 'offsite_reminder', '');
                }
            }
        } catch (Throwable $e) {
            error_log('rh_backup_health_check: ' . $e->getMessage());
        }
    }

    /**
     * One backup a day: at the first scheduler run after 01:00 once the last backup
     * (last_backup_at, written by includes/db-backup.php) is over 20 hours old.
     * The engine keeps its own lock, rotation (14 daily / 8 weekly / 12 monthly) and log.
     * Another backup holding the lock is a skip, not a failure; after a real failure the job
     * waits 3 hours before it tries again.
     */
    function rh_job_nightly_backup(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 1, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        // Only on the server: a local copy (Windows, or a localhost request) would dump the live
        // database onto a laptop and stamp last_backup_at, so the server would skip its own backup.
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        if (PHP_OS_FAMILY === 'Windows' || preg_match('/localhost|127\.0\.0\.1|\.local$/', $host)) {
            $res['skipped'] = 1;
            return $res;
        }
        $last = strtotime(rh_auto_setting_fresh($pdo, 'last_backup_at')) ?: 0;
        if ((time() - $last) < 20 * 3600 || (int)date('G') < 1) {
            $res['skipped'] = 1;
            return $res;
        }
        $errAt = strtotime(rh_auto_setting_fresh($pdo, 'last_backup_error_at')) ?: 0;
        if ($errAt > $last && (time() - $errAt) < 3 * 3600) {
            $res['skipped'] = 1; // a real failure just happened; try again in a few hours
            return $res;
        }
        @set_time_limit(900);
        @ignore_user_abort(true);
        // In-process: no child process, so it works where shell functions are disabled.
        require_once __DIR__ . '/db-backup.php';
        $r = rh_db_backup_run($pdo, dirname(__DIR__));
        if ($r['ok']) {
            $res['sent'] = 1; // shown as "1 of 1" on Admin -> Automated Emails
        } elseif (!empty($r['skipped'])) {
            $res['skipped'] = 1; // another backup is running right now
        } else {
            $res['errors'][] = 'backup failed: ' . mb_substr((string)$r['error'], 0, 300);
            error_log('auto-scheduler nightly backup: ' . $r['error']);
            $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
            try {
                // A laptop / localhost copy never emails the live administrator.
                if (PHP_OS_FAMILY !== 'Windows' && !preg_match('/localhost|127\.0\.0\.1|\.local$/', $host)) {
                    rh_backup_alert($pdo, 'failed', (string)$r['error']);
                }
            } catch (Throwable $e) {
                error_log('rh_backup_alert: ' . $e->getMessage());
            }
        }
        rh_auto_log_run_summary($pdo, 'nightly_backup', $res);
        return $res;
    }

    /** Create the next occurrence of due recurring maintenance series. No email; 'sent' = schedules created. */
    function rh_job_recurring_maintenance(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 1, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        require_once __DIR__ . '/maintenance-recurring.php';
        try {
            $res['sent'] = rh_create_recurring_maintenance($pdo, null);
        } catch (Throwable $e) {
            $res['errors'][] = $e->getMessage();
            error_log('auto-scheduler recurring maintenance: ' . $e->getMessage());
        }
        return $res;
    }

    /** Write off batches past their expiry date (runStockExpiryCheck). No email; 'sent' = batches written off. */
    function rh_job_stock_expiry_sweep(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 1, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        if (!rh_auto_module_on('stock') || !function_exists('ensureStockTablesExist') || !ensureStockTablesExist()) {
            $res['skipped'] = 1;
            return $res;
        }
        try {
            $res['sent'] = (int)runStockExpiryCheck();
        } catch (Throwable $e) {
            $res['errors'][] = $e->getMessage();
            error_log('auto-scheduler stock expiry: ' . $e->getMessage());
        }
        return $res;
    }

    /**
     * Daily Operations Report e-mail, once per trading day soon after it ends (includes/daily-reports-send.php):
     * every dated section = the last ENDED trading day (opening -> next opening). Claimed per trading day in
     * automated_email_log (shared with scripts/daily_reports.php), so it is never sent twice. 'sent' = 1 e-mail.
     */
    function rh_job_daily_reports(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 1, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        require_once __DIR__ . '/daily-reports-send.php';
        require_once __DIR__ . '/station-hours.php';
        $testMode = !empty($o['test_mode']);
        $plan = rh_daily_reports_auto_plan(new DateTimeImmutable('now', rh_site_timezone()), rh_eod_report_recipients(),
            rh_auto_setting('automated_email_test_recipient'), $testMode);
        $k = $plan['key'];
        if ($plan['action'] !== 'send') {
            // No recipients / bad test address: NO log row (owner 2026-11-13, L2), so recipients added later the same
            // trading day still get it - exactly like the station report emails.
            $res['skipped'] = 1;
            return $res;
        }
        if (!rh_scheduler_budget_ok()) {
            $res['deferred'] = true;
            return $res;
        }
        $emails = implode(', ', array_column($plan['recipients'], 'email'));
        if (!rh_auto_log_claim($pdo, $k['job'], $k['type'], $k['id'], $k['stage'], $emails, 'Daily Operations Report - trading day ' . $plan['date'])) {
            $res['skipped'] = 1; // already sent (or being sent) for this trading day
            return $res;
        }
        $r = null;
        $msg = '';
        try {
            rh_scheduler_budget_spend();
            // CC = daily reports copy + End of Day copy (owner B1), none on test sends; the End of Day PDF of the same
            // trading day rides along in this ONE e-mail (same claim, never a second e-mail).
            $r = rh_daily_reports_build_and_send($plan['recipients'], $plan['start'], $plan['end'], $plan['station_start'], $plan['station_end'], false,
                ['subject_prefix' => $plan['subject_prefix'], 'cc' => $testMode ? [] : rh_daily_reports_cc_all($plan['recipients']),
                 'eod' => ['date' => $plan['date'], 'by' => 'System (scheduler)']]);
            $msg = (string)($r['result']['message'] ?? 'send failed');
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            error_log('auto-scheduler daily reports: ' . $msg);
        }
        rh_auto_record_send($pdo, $k, $r !== null && !empty($r['result']['success']), $msg,
            ($r !== null && !$r['any_ok']) ? 'every report section failed (see System Logs)' : '', $res, $plan['date']);
        if ($r !== null && !empty($r['result']['success']) && !$r['any_ok']) {
            $res['errors'][] = 'every report section failed (the e-mail saying so was sent)';
        }
        return $res;
    }

    /**
     * Record the outcome of ONE claimed report send (L3, owner 2026-11-13). Delivered = 'sent' and it is never marked
     * failed afterwards, even if writing 'sent' fails (one retry; then the row stays 'sending' and only the 15-minute
     * crash recovery can pick it up). Not delivered = 'failed' (retried after an hour, at most 3 attempts).
     * $res['sent'] / ['errors'] are updated.
     */
    function rh_auto_record_send(PDO $pdo, array $k, bool $delivered, string $msg, string $note, array &$res, string $label): void
    {
        if ($delivered) {
            $res['sent'] = (int)($res['sent'] ?? 0) + 1;
            for ($try = 1; $try <= 2; $try++) {
                try {
                    rh_auto_log_finish($pdo, $k['job'], $k['type'], $k['id'], $k['stage'], 'sent', $note);
                    return;
                } catch (Throwable $e) {
                    error_log('auto-scheduler: sent, but recording it failed (' . $label . ', try ' . $try . '): ' . $e->getMessage());
                }
            }
            $res['errors'][] = $label . ': sent, but the send could not be recorded';
            return;
        }
        try {
            rh_auto_log_finish($pdo, $k['job'], $k['type'], $k['id'], $k['stage'], 'failed', $msg);
        } catch (Throwable $e) {
            error_log('auto-scheduler: could not record a failed send (' . $label . '): ' . $e->getMessage());
        }
        $res['errors'][] = $label . ': ' . $msg;
    }

    /**
     * Station report emails (owner 2026-11-12 "time the email on the KDS stations"): for each ENABLED station, the
     * Station Report of its OWN last ended trading day (its opening -> its next opening), the same email as the
     * Email button on admin/kds-report.php (includes/kds-report-data.php), one per station per day.
     * To: automated_job_station_reports_to (empty = End of Day report recipients); CC: automated_job_station_reports_cc
     * (none on test sends). No recipients / bad test address: skipped with NO log row, so recipients added later the
     * same day still get it. A day with no tickets: one 'skipped' row, nothing sent. 'sent' = emails sent.
     */
    function rh_job_station_reports(PDO $pdo, array $o = []): array
    {
        $res = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'errors' => []];
        if (!rh_auto_module_on('pos')) {
            $res['skipped'] = 1;
            return $res;
        }
        require_once __DIR__ . '/kds-report-data.php';
        require_once __DIR__ . '/daily-reports-send.php';
        require_once __DIR__ . '/station-hours.php';
        $testMode = !empty($o['test_mode']);
        $now = new DateTimeImmutable('now', rh_site_timezone());
        $recipients = rh_station_reports_recipients(rh_auto_setting('automated_job_station_reports_to'), static fn(): array => rh_eod_report_recipients());
        $redirect = rh_auto_setting('automated_email_test_recipient');
        $siteName = (string)(getSetting('site_name') ?: 'Hotel');
        $currency = (string)(getSetting('currency_symbol') ?: 'MWK');
        $labels = [];
        foreach (rh_station_definitions() as $s => $def) {
            $labels[$s] = (string)$def['label'];
        }
        $done = $pdo->prepare('SELECT status FROM automated_email_log WHERE job = ? AND account_type = ? AND account_id = ? AND stage = ?');

        foreach (array_keys(rh_station_definitions()) as $station) {
            if (!rh_station_enabled($station)) {
                continue;
            }
            $res['checked']++;
            $plan = rh_station_reports_auto_plan($now, $station, $recipients, $redirect, $testMode);
            if ($plan['action'] !== 'send') {
                $res['skipped']++; // no log row on purpose (see above)
                continue;
            }
            if (!rh_scheduler_budget_ok()) {
                $res['deferred'] = true;
                break;
            }
            $k = $plan['key'];
            $date = $plan['date'];
            $label = $labels[$station];
            try {
                $done->execute([$k['job'], $k['type'], $k['id'], $k['stage']]);
                $prev = $done->fetchColumn();
                $done->closeCursor();
                if ($prev === 'sent' || $prev === 'skipped') {
                    $res['skipped']++; // this station's day is already done
                    continue;
                }
                $w = rh_station_window_for_date($station, $date); // same window as the Station Report page for that date
                $rows = rh_kds_report_fetch($pdo, $station, $w['start_sql'], $w['end_sql']);
            } catch (Throwable $e) {
                $res['errors'][] = $label . ' ' . $date . ': ' . $e->getMessage();
                error_log('auto-scheduler station reports: ' . $e->getMessage());
                continue;
            }
            if (!$rows) {
                rh_auto_log_skip($pdo, $k['job'], $k['type'], $k['id'], $k['stage'], 'No tickets at the ' . $label . ' on this trading day, so no report was sent.');
                $res['skipped']++;
                continue;
            }
            $subject = $plan['subject_prefix'] . sprintf('[%s] Station Report — %s — %s', $siteName, $label, $date);
            $emails = implode(', ', array_column($plan['recipients'], 'email'));
            if (!rh_auto_log_claim($pdo, $k['job'], $k['type'], $k['id'], $k['stage'], $emails, $subject)) {
                $res['skipped']++; // already sent (or being sent) for this station's day
                continue;
            }
            $r = null;
            $msg = '';
            try {
                rh_scheduler_budget_spend();
                require_once __DIR__ . '/report-mailer.php';
                $html = rh_kds_report_render_email([
                    'reqStation' => $station, 'reqDate' => $date,
                    'STATION_OPTIONS' => ['all' => 'All Stations', $station => $label], 'STATION_LABEL' => $labels,
                    'rows' => $rows, 'currency_symbol' => $currency, 'site_name' => $siteName,
                ] + rh_kds_report_aggregate($rows));
                $cc = $testMode ? [] : rh_daily_reports_cc($plan['recipients'], rh_auto_setting('automated_job_station_reports_cc')); // no CC on test sends
                $emailCtx = null;
                $emailCtx = function_exists('rh_email_context') ? rh_email_context(['kind' => 'station_report']) : null; // System Logs > Emails sent
                try {
                    $r = sendReportEmail($plan['recipients'], $subject, $html, [], '', $cc);
                } finally {
                    $emailCtx = null;
                }
                $msg = (string)($r['message'] ?? 'send failed');
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                error_log('auto-scheduler station reports: ' . $msg);
            }
            // Delivered = 'sent' and never 'failed' afterwards; not delivered = 'failed' (retried) - rh_auto_record_send.
            rh_auto_record_send($pdo, $k, is_array($r) && !empty($r['success']), $msg, '', $res, $label . ' ' . $date);
        }
        return $res;
    }

    /* ── sample sends ("Send test to me" on Automated Emails) ─ */

    /** @return array<string,string> template/job key => label */
    function rh_auto_sample_keys(): array
    {
        return [
            'payment_reminder_1' => 'Payment reminder 1 (friendly)',
            'payment_reminder_2' => 'Payment reminder 2 (firm)',
            'payment_reminder_3' => 'Payment reminder 3 (final)',
            'quotation_expiry_reminder' => 'Quotation expiry reminder',
            'tentative_booking_reminder' => 'Tentative hold reminder',
            'tentative_booking_expired' => 'Tentative hold expired',
            'prearrival_payment_reminder' => 'Payment reminder before arrival',
            'prearrival_reminders' => 'Pre-arrival reminder',
            'poststay_review_requests' => 'Post-stay review request',
            'gym_membership_renewal' => 'Gym membership renewal',
        ];
    }

    /** SAMPLE-watermarked invoice PDF built from fixed sample data (reads/writes nothing). */
    function rh_auto_sample_invoice_pdf(string $to): array
    {
        rh_auto_require_invoice();
        $site = (string)getSetting('site_name');
        $addr = getSetting('address_line1') . ', ' . getSetting('address_line2') . ', ' . getSetting('address_country');
        $booking = [
            'id' => 0, 'booking_reference' => 'SAMPLE-1001', 'guest_name' => 'Sample Guest', 'guest_email' => $to, 'guest_phone' => '+265 999 000 000',
            'room_name' => 'Deluxe Lake View - Room 204', 'check_in_date' => date('Y-m-d', strtotime('-6 days')),
            'check_out_date' => date('Y-m-d', strtotime('-3 days')), 'number_of_nights' => 3, 'adult_guests' => 2, 'child_guests' => 0,
            'total_amount' => 480000, 'package_total' => 30000, 'child_supplement_total' => 0, 'tourism_levy_amount' => 12000,
            'tourism_levy_percent' => 2.5, 'rate_plan_discount' => 0, 'rate_plan_label' => '', 'primary_booking_id' => null,
        ];
        $grand = vat_components(480000.0)['total'] + 12000;
        // Stored VAT / gross like a real booking, so the sample's printed lines foot to its total.
        $booking['vat_amount'] = vat_components(480000.0)['vat'];
        $booking['total_with_vat'] = $grand;
        $pay = [['payment_date' => date('Y-m-d', strtotime('-8 days')), 'payment_method' => 'mobile_money', 'payment_type' => 'deposit', 'total_amount' => 200000, 'payment_reference' => 'PAY-SAMPLE-1']];
        $preload = ['packages' => [], 'folio_charges' => [], 'payments' => $pay,
            'summary' => ['grand_total' => $grand, 'amount_paid' => 200000.0, 'balance_due' => $grand - 200000]];
        $html = buildInvoiceHTML($booking, 'STMT-SAMPLE-1001', $site, rh_guest_contact_email(), (string)getSetting('phone_main'), $addr, (string)getSetting('currency_symbol'), [], $preload);
        return ['STMT-SAMPLE-1001.pdf', bookingRenderPdfFromHtml($html, 'Invoice STMT-SAMPLE-1001', ['watermark' => 'SAMPLE'])];
    }

    /**
     * Render + send one sample email with SAMPLE data to $to. Creates no DB records; the automated
     * send context forces the recipient to $to, so no real guest can ever receive it.
     *
     * @return array{success:bool,message:string}
     */
    function rh_auto_send_sample(string $key, string $to): array
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'No valid recipient address.'];
        }
        if (!isset(rh_auto_sample_keys()[$key])) {
            return ['success' => false, 'message' => 'Unknown template.'];
        }
        $GLOBALS['rh_automated_ctx'] = ['redirect' => $to, 'bcc' => false];
        // A staff member pressed "Send test to me": the log credits them (session), not the scheduler, and records it
        // as a test (kind 'test', no account), never under the real kind or SAMPLE-1001.
        $emailCtx = function_exists('rh_email_context') ? rh_email_context(['is_test' => 1, 'test_of' => rh_auto_sample_keys()[$key]]) : null;
        try {
            if (strpos($key, 'payment_reminder_') === 0) {
                $n = (int)substr($key, -1);
                $pay = rh_auto_pay_instructions('SAMPLE-1001', 'room');
                $vars = rh_auto_template_vars('Sample Guest', $to, [
                    'amount_due' => rh_auto_money(292000), 'due_date' => date('F j, Y', strtotime('-' . [1 => 1, 2 => 3, 3 => 7][$n] . ' days')),
                    'days_overdue' => (string)[1 => 1, 2 => 3, 3 => 7][$n], 'invoice_number' => 'STMT-SAMPLE-1001',
                    'account_reference' => 'SAMPLE-1001', 'pay_instructions' => $pay,
                ]);
                $tpl = renderBookingEmailTemplate($key, $vars);
                if (!$tpl) {
                    return ['success' => false, 'message' => 'Template is switched off or missing.'];
                }
                [$file, $bytes] = rh_auto_sample_invoice_pdf($to);
                return sendEmailWithAttachments($to, 'Sample Guest', $tpl['subject'], $tpl['html_body'],
                    [['content' => $bytes, 'name' => $file, 'mime' => 'application/pdf']], (string)$tpl['text_body']);
            }
            if ($key === 'quotation_expiry_reminder') {
                $vars = rh_auto_template_vars('Sample Guest', $to, [
                    'quote_reference' => 'QT-SAMPLE-1001', 'valid_until' => date('F j, Y', strtotime('+2 days')),
                    'days_left' => 'in 2 days', 'quote_total' => rh_auto_money(480000),
                ]);
                $tpl = renderBookingEmailTemplate($key, $vars);
                if (!$tpl) {
                    return ['success' => false, 'message' => 'Template is switched off or missing.'];
                }
                return sendEmail($to, 'Sample Guest', $tpl['subject'], $tpl['html_body'], (string)$tpl['text_body']);
            }
            if ($key === 'tentative_booking_reminder' || $key === 'tentative_booking_expired') {
                $roomId = (int)$GLOBALS['pdo']->query('SELECT id FROM rooms ORDER BY id LIMIT 1')->fetchColumn();
                $b = ['id' => 0, 'booking_reference' => 'SAMPLE-1001', 'guest_name' => 'Sample Guest', 'guest_email' => $to, 'room_id' => $roomId,
                    'check_in_date' => date('Y-m-d', strtotime('+10 days')), 'check_out_date' => date('Y-m-d', strtotime('+13 days')),
                    'number_of_nights' => 3, 'total_amount' => 480000,
                    'tentative_expires_at' => date('Y-m-d H:i:s', strtotime($key === 'tentative_booking_reminder' ? '+20 hours' : '-1 hour'))];
                return $key === 'tentative_booking_reminder' ? sendTentativeBookingReminderEmail($b) : sendTentativeBookingExpiredEmail($b);
            }
            if ($key === 'prearrival_payment_reminder') {
                $roomId = (int)$GLOBALS['pdo']->query('SELECT id FROM rooms ORDER BY id LIMIT 1')->fetchColumn();
                $b = ['id' => 0, 'booking_reference' => 'SAMPLE-1001', 'guest_name' => 'Sample Guest', 'guest_email' => $to, 'room_id' => $roomId,
                    'check_in_date' => date('Y-m-d', strtotime('+15 days')), 'check_out_date' => date('Y-m-d', strtotime('+18 days')),
                    'number_of_nights' => 3, 'total_amount' => 480000];
                return sendPrearrivalPaymentReminderEmail($b, ['days_until' => 15, 'total' => 480000, 'paid' => 200000, 'balance' => 280000], $to, 'Sample Guest');
            }
            if ($key === 'prearrival_reminders') {
                return sendPreArrivalReminderEmail(['guest_email' => $to, 'guest_name' => 'Sample Guest', 'booking_reference' => 'SAMPLE-1001',
                    'room_id' => 0, 'check_in_date' => date('Y-m-d', strtotime('+1 day'))]);
            }
            if ($key === 'poststay_review_requests') {
                return sendPostStayReviewRequestEmail(['guest_email' => $to, 'guest_name' => 'Sample Guest', 'booking_reference' => 'SAMPLE-1001', 'room_id' => 0]);
            }
            return sendGymRenewalReminderEmail(['email' => $to, 'full_name' => 'Sample Member', 'membership_type' => 'Monthly - Full Access',
                'expiry_date' => date('Y-m-d', strtotime('+3 days')), 'monthly_fee' => 60000], 3);
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        } finally {
            unset($GLOBALS['rh_automated_ctx']);
        }
    }
}
