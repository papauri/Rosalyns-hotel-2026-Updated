<?php
/**
 * Group payments list (owner 2026-12-04, display only): one row per real-world payment for a whole group, as staff
 * took it, instead of the per-room half-amount lines. Read-only: no amount, balance, receipt or row changes.
 *
 * Rows: payments of every room of the group (root = COALESCE(NULLIF(primary_booking_id, 0), id), deleted rooms left
 * out like rh_group_room_table), booking_type 'room', not deleted, not refund rows (refunds stay in the rooms table).
 *
 * Counted = the canonical net-paid rule of recalculateBookingFinancials() (what rh_sync_account_payments runs for a
 * room): a non-refund row counts when payment_status is completed / paid / refunded / partially_refunded. Anything
 * else is "Not counted" and is never part of the total.
 *
 * Legs of one whole-group payment (admin/includes/group-payment.php rh_group_pay_record) are tied together only when
 * the evidence is clear, otherwise each payment stays its own row (never merge two separate payments):
 *   1. client_uuid: the first leg carries the base uuid, every other leg base:g{its own booking id} (or
 *      md5(base)[0..40]:g{id} when that would pass 64 chars); that suffix is written only by the recorder. Legs need the
 *      same payment date, method and processed_by, different rooms and entry within 60 seconds of the first leg.
 *   2. No uuid: the same "Part of a whole-group payment of {cur} {amount} split across {N} rooms." note (same amount,
 *      same N), payment date, method and processed_by, different rooms, entered within 60 seconds of the first leg,
 *      at most N legs (taken in entry order).
 * Only counted rows can be legs (the recorder refuses anything but completed / paid).
 */

if (!function_exists('rh_group_payments_list')) {

    /** The statuses that count toward Paid (recalculateBookingFinancials / rh_sum_account_paid). */
    function rh_gpl_counted_statuses(): array
    {
        return ['completed', 'paid', 'refunded', 'partially_refunded'];
    }

    /** A non-refund payments row counts toward Paid. */
    function rh_gpl_counts(array $p): bool
    {
        return (string)($p['payment_type'] ?? '') !== 'refund'
            && in_array((string)($p['payment_status'] ?? ''), rh_gpl_counted_statuses(), true);
    }

    /** The whole-group note on a leg: ['text' => the sentence, 'amount' => float, 'n' => int] or null. */
    function rh_gpl_marker(?string $notes): ?array
    {
        if ($notes === null || strpos($notes, 'Part of a whole-group payment of') === false) {
            return null;
        }
        if (!preg_match('/Part of a whole-group payment of (.*?)\s*([\d,]+(?:\.\d+)?) split across (\d+) rooms\./', $notes, $m)) {
            return null;
        }
        return ['text' => $m[0], 'amount' => round((float)str_replace(',', '', $m[2]), 2), 'n' => (int)$m[3]];
    }

    /** Plain words for a payment method code ('mobile_money' -> 'Mobile money'). */
    function rh_gpl_method_word(string $m): string
    {
        $map = ['cash' => 'Cash', 'mobile_money' => 'Mobile money', 'credit_card' => 'Credit card', 'debit_card' => 'Debit card',
            'bank_transfer' => 'Bank transfer', 'cheque' => 'Cheque', 'credit_note' => 'Credit note', 'other' => 'Other'];
        $k = strtolower(trim($m));
        if ($k === '') {
            return 'Not recorded';
        }
        return $map[$k] ?? ucfirst(str_replace(['_', '-'], ' ', $k));
    }

    /** The status word staff see on a row that does not count: the legacy status ("pending") unless it says less. */
    function rh_gpl_status_word(array $p): string
    {
        $ps = strtolower(trim((string)($p['payment_status'] ?? '')));
        $st = strtolower(trim((string)($p['status'] ?? '')));
        if (in_array($ps, ['pending', 'failed', 'cancelled'], true) || $st === '') {
            $w = $ps;
        } else {
            $w = $st;
        }
        return $w === '' ? 'not recorded' : str_replace(['_', '-'], ' ', $w);
    }

    /** A not-counted row waits for staff (pending, partial ...); failed / cancelled ones are already settled. */
    function rh_gpl_needs_action(array $p): bool
    {
        return !in_array(strtolower(trim((string)($p['payment_status'] ?? ''))), ['failed', 'cancelled'], true);
    }

    /** "{cur} 1,000.00" (same look as the rooms table). */
    function rh_gpl_money(float $v, string $cur): string
    {
        return trim($cur . ' ' . number_format($v, 2));
    }

    /**
     * @param array $roomRows optional rh_group_room_table()['rows'] (id, room, room_number, ref) to label the rooms
     *                        without another query.
     * @return array{root:int, rows:array<int,array>, total_received:float, receipts:array<int,string>,
     *               uncounted:array<int,array>, uncounted_open:array<int,array>, uncounted_total:float}
     *   rows (oldest first): kind (group|single|credit_note), counted, date (payment_date), entered (created_at),
     *   method (words), method_code, amount (sum of the legs), note_amount (whole-group figure in the note, or null),
     *   legs [payment_id, payment_reference, booking_id, room, ref, amount, receipt], receipts, status (words),
     *   not_counted_text ('' on counted rows), needs_action, credit_note_number.
     */
    function rh_group_payments_list(PDO $pdo, int $bookingId, string $cur = '', array $roomRows = []): array
    {
        $tol = defined('BALANCE_TOLERANCE') ? (float)BALANCE_TOLERANCE : 0.01;
        $window = 60;
        if ($cur === '') {
            $cur = function_exists('getSetting') ? trim((string)getSetting('currency_symbol', 'MWK')) : 'MWK';
        }
        $out = ['root' => 0, 'rows' => [], 'total_received' => 0.0, 'receipts' => [], 'uncounted' => [], 'uncounted_open' => [], 'uncounted_total' => 0.0];
        $rs = $pdo->prepare('SELECT COALESCE(NULLIF(primary_booking_id, 0), id) FROM bookings WHERE id = ?');
        $rs->execute([$bookingId]);
        $root = (int)$rs->fetchColumn();
        if ($root <= 0) {
            return $out;
        }
        $out['root'] = $root;

        // The group's rooms (every status, never a deleted booking: the same rows as the rooms table).
        $rooms = [];
        foreach ($roomRows as $r) {
            $id = (int)($r['id'] ?? 0);
            if ($id > 0) {
                $no = trim((string)($r['room_number'] ?? ''));
                $rooms[$id] = ['room' => trim((string)($r['room'] ?? '') . ($no !== '' ? ' ' . $no : '')), 'ref' => (string)($r['ref'] ?? '')];
            }
        }
        $bs = $pdo->prepare("SELECT b.id, b.booking_reference, COALESCE(r.name, 'Unknown') AS room_name, ir.room_number AS ir_number
            FROM bookings b
            LEFT JOIN rooms r ON r.id = b.room_id
            LEFT JOIN individual_rooms ir ON ir.id = b.individual_room_id
            WHERE (b.id = ? OR b.primary_booking_id = ?) AND b.deleted_at IS NULL
            ORDER BY (b.id = ?) DESC, b.id ASC");
        $bs->execute([$root, $root, $root]);
        $ids = [];
        foreach ($bs->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $id = (int)$b['id'];
            $ids[] = $id;
            if (!isset($rooms[$id])) {
                $no = trim((string)($b['ir_number'] ?? ''));
                $rooms[$id] = ['room' => trim((string)$b['room_name'] . ($no !== '' ? ' ' . $no : '')), 'ref' => (string)$b['booking_reference']];
            }
        }
        if (!$ids) {
            return $out;
        }

        $ph = implode(',', array_fill(0, count($ids), '?'));
        $ps = $pdo->prepare("SELECT p.id, p.booking_id, p.payment_reference, p.payment_date, p.payment_method, p.processed_by,
                p.total_amount, p.payment_status, p.status, p.payment_type, p.receipt_number, p.client_uuid, p.notes, p.created_at,
                p.credit_note_id, cn.credit_note_number
            FROM payments p
            LEFT JOIN credit_notes cn ON cn.id = p.credit_note_id
            WHERE p.booking_type = 'room' AND p.booking_id IN ($ph) AND p.deleted_at IS NULL
              AND COALESCE(p.payment_type, '') <> 'refund'
            ORDER BY p.created_at ASC, p.id ASC");
        $ps->execute($ids);
        $pays = $ps->fetchAll(PDO::FETCH_ASSOC);

        $leg = static function (array $p) use ($rooms): array {
            $bid = (int)$p['booking_id'];
            return [
                'payment_id' => (int)$p['id'], 'payment_reference' => (string)$p['payment_reference'], 'booking_id' => $bid,
                'room' => (string)($rooms[$bid]['room'] ?? ''), 'ref' => (string)($rooms[$bid]['ref'] ?? ''),
                'amount' => round((float)$p['total_amount'], 2), 'receipt' => trim((string)($p['receipt_number'] ?? '')),
            ];
        };
        $ts = static function (array $p): int {
            return (int)strtotime((string)($p['created_at'] ?? ''));
        };
        $sameTake = static function (array $a, array $b): bool {
            return (string)$a['payment_date'] === (string)$b['payment_date']
                && (string)$a['payment_method'] === (string)$b['payment_method']
                && (string)($a['processed_by'] ?? '') === (string)($b['processed_by'] ?? '');
        };

        // ---- 1. legs tied by client_uuid ------------------------------------------------------------------------
        $byId = [];
        foreach ($pays as $p) {
            $byId[(int)$p['id']] = $p;
        }
        $groups = [];   // list of lists of payment ids
        $used = [];
        $buckets = [];  // uuid base => ['first' => id|null, 'others' => [ids]]
        $alias = [];    // md5 alias (long uuids) => base
        foreach ($pays as $p) {
            $u = trim((string)($p['client_uuid'] ?? ''));
            if ($u === '' || !rh_gpl_counts($p) || (string)$p['payment_method'] === 'credit_note') {
                continue;
            }
            if (!preg_match('/:g(\d+)$/', $u, $m)) {
                $buckets[$u]['first'][] = (int)$p['id'];
                $alias[substr(md5($u), 0, 40)] = $u;
            }
        }
        foreach ($pays as $p) {
            $u = trim((string)($p['client_uuid'] ?? ''));
            if ($u === '' || !rh_gpl_counts($p) || (string)$p['payment_method'] === 'credit_note') {
                continue;
            }
            if (preg_match('/^(.*):g(\d+)$/', $u, $m) && (int)$m[2] === (int)$p['booking_id']) {
                $base = $m[1];
                if (!isset($buckets[$base]) && isset($alias[$base])) {
                    $base = $alias[$base];
                }
                $buckets[$base]['others'][] = (int)$p['id'];
            }
        }
        foreach ($buckets as $b) {
            $first = $b['first'] ?? [];
            $others = $b['others'] ?? [];
            if (count($first) !== 1 || !$others) {
                continue; // no clear first leg, or nothing tied to it: leave every row alone
            }
            $lead = $byId[$first[0]];
            $set = array_merge($first, $others);
            // Every other leg carries the recorder's own :g{its booking id} suffix on the first leg's uuid (checked above);
            // the legs must also be one take: same date, method and person, different rooms, within the window.
            $roomsSeen = [];
            $okSet = true;
            foreach ($set as $pid) {
                $p = $byId[$pid];
                if (!$sameTake($lead, $p) || abs($ts($p) - $ts($lead)) > $window || isset($roomsSeen[(int)$p['booking_id']])) {
                    $okSet = false;
                    break;
                }
                $roomsSeen[(int)$p['booking_id']] = true;
            }
            if ($okSet) {
                $groups[] = $set;
                foreach ($set as $pid) {
                    $used[$pid] = true;
                }
            }
        }

        // ---- 2. legs without a uuid tied by the whole-group note -------------------------------------------------
        $open = []; // marker key => list of open groups [ids]
        foreach ($pays as $p) {
            $pid = (int)$p['id'];
            if (isset($used[$pid]) || trim((string)($p['client_uuid'] ?? '')) !== '' || !rh_gpl_counts($p) || (string)$p['payment_method'] === 'credit_note') {
                continue;
            }
            $mk = rh_gpl_marker($p['notes'] ?? null);
            if ($mk === null) {
                continue;
            }
            $key = $mk['text'] . '|' . $p['payment_date'] . '|' . $p['payment_method'] . '|' . (string)($p['processed_by'] ?? '');
            $placed = false;
            foreach ($open[$key] ?? [] as $gi => $g) {
                $lead = $byId[$g[0]];
                $roomsIn = array_map(static fn ($x) => (int)$byId[$x]['booking_id'], $g);
                if (count($g) < $mk['n'] && abs($ts($p) - $ts($lead)) <= $window && !in_array((int)$p['booking_id'], $roomsIn, true)) {
                    $open[$key][$gi][] = $pid;
                    $placed = true;
                    break;
                }
            }
            if (!$placed) {
                $open[$key][] = [$pid];
            }
        }
        foreach ($open as $list) {
            foreach ($list as $g) {
                if (count($g) >= 2) {
                    $groups[] = $g;
                    foreach ($g as $pid) {
                        $used[$pid] = true;
                    }
                }
            }
        }

        // ---- 3. rows ------------------------------------------------------------------------------------------------
        $rows = [];
        foreach ($groups as $g) {
            $legs = [];
            foreach ($g as $pid) {
                $legs[] = $leg($byId[$pid]);
            }
            usort($legs, static fn ($a, $b) => $a['payment_id'] <=> $b['payment_id']);
            $lead = $byId[$g[0]];
            $mk = rh_gpl_marker($lead['notes'] ?? null);
            $rows[] = [
                'kind' => 'group', 'counted' => true, 'date' => substr((string)$lead['payment_date'], 0, 10), 'entered' => (string)$lead['created_at'],
                'method' => rh_gpl_method_word((string)$lead['payment_method']), 'method_code' => (string)$lead['payment_method'],
                'amount' => round(array_sum(array_column($legs, 'amount')), 2), 'note_amount' => $mk ? $mk['amount'] : null,
                'legs' => $legs, 'receipts' => array_values(array_filter(array_column($legs, 'receipt'), 'strlen')),
                'status' => '', 'not_counted_text' => '', 'needs_action' => false, 'credit_note_number' => '',
                '_sort' => [$ts($lead), (int)$lead['id']],
            ];
        }
        foreach ($pays as $p) {
            $pid = (int)$p['id'];
            if (isset($used[$pid])) {
                continue;
            }
            $counted = rh_gpl_counts($p);
            $l = $leg($p);
            $mk = rh_gpl_marker($p['notes'] ?? null);
            $isCn = (string)$p['payment_method'] === 'credit_note';
            $status = $counted ? '' : rh_gpl_status_word($p);
            $text = '';
            if (!$counted) {
                $entered = strtotime((string)($p['created_at'] ?? ''));
                $text = 'Not counted: ' . rh_gpl_money($l['amount'], $cur) . ', ' . $status . ', '
                    . ($l['receipt'] !== '' ? 'receipt ' . $l['receipt'] : 'no receipt')
                    . ($entered ? ' (entered ' . date('j M Y', $entered) . ')' : '') . '. Not part of what has been paid.'
                    . (rh_gpl_needs_action($p) ? ' Confirm it or cancel it.' : '');
            }
            $rows[] = [
                'kind' => $isCn ? 'credit_note' : 'single', 'counted' => $counted, 'date' => substr((string)$p['payment_date'], 0, 10),
                'entered' => (string)$p['created_at'], 'method' => rh_gpl_method_word((string)$p['payment_method']), 'method_code' => (string)$p['payment_method'],
                'amount' => $l['amount'], 'note_amount' => $mk ? $mk['amount'] : null, 'legs' => [$l],
                'receipts' => $l['receipt'] !== '' ? [$l['receipt']] : [], 'status' => $status, 'not_counted_text' => $text,
                'needs_action' => !$counted && rh_gpl_needs_action($p), 'credit_note_number' => trim((string)($p['credit_note_number'] ?? '')),
                '_sort' => [$ts($p), $pid],
            ];
        }
        usort($rows, static function ($a, $b) {
            return [$a['date'], $a['_sort'][0], $a['_sort'][1]] <=> [$b['date'], $b['_sort'][0], $b['_sort'][1]];
        });
        foreach ($rows as &$r) {
            unset($r['_sort']);
            if ($r['counted']) {
                $out['total_received'] = round($out['total_received'] + $r['amount'], 2);
                foreach ($r['receipts'] as $rc) {
                    $out['receipts'][] = $rc;
                }
            } else {
                $out['uncounted'][] = $r;
                $out['uncounted_total'] = round($out['uncounted_total'] + $r['amount'], 2);
                if ($r['needs_action']) {
                    $out['uncounted_open'][] = $r;
                }
            }
        }
        unset($r);
        $out['rows'] = $rows;
        $out['receipts'] = array_values(array_unique($out['receipts']));
        return $out;
    }
}
