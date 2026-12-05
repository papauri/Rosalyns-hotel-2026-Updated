<?php
/**
 * Reactivate an expired booking (FEATURE, owner 2026-11-29: "re-activating an expired automatic booking if the room and
 * dates are available" + "get re-priced at today's rate"). Spec: .claude/REACTIVATE_EXPIRED_PLAN.md (BUILD SPEC).
 *
 * An expired booking (and every other expired room of its group, all or nothing) goes back to 'pending' with the same
 * reference, guest and history, after a fresh availability check under the room-type locks, re-priced with the guest
 * booking's own pricing (rh_guest_price_row: today's rate plans, VAT, tourism levy, child rule, packages). Its hold clock
 * restarts (bookings.reactivated_at, migration 093). Without that column the feature is off ("Run migration 093 first.").
 *
 * Owner 2026-12-06: a room whose old room is taken (or that had none) gets a free room of its type; the review lists
 * every room of the group with its own outcome ('blocked' + the reason when it cannot come back). All or nothing stays.
 *
 *   rh_reactivate_quote($pdo, $id)                              read only: the review (old vs new total, plans, rooms)
 *   rh_reactivate_apply($pdo, $id, $expectedNewTotal, $user)    the save; throws RuntimeException with a plain message
 *
 * No email is sent. Quotations the expiry marked expired stay as history. A group no-show / expiry charge is voided.
 */

require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/guest-allocation.php';
require_once __DIR__ . '/guest-booking-quote.php';
require_once __DIR__ . '/booking-timeline.php';

if (!function_exists('rh_reactivate_row_error')) {
    /**
     * Why this one bookings row cannot be reactivated, or '' when it can (status, deleted, tentative hold, check-in date,
     * money). Read only. $short = the reason for that row's line in the review (no reference, it is shown beside it).
     */
    function rh_reactivate_row_error(PDO $pdo, array $b, bool $short = false): string
    {
        $ref = (string)($b['booking_reference'] ?? ('#' . (int)($b['id'] ?? 0)));
        if ((string)($b['status'] ?? '') !== 'expired') {
            $st = (string)($b['status'] ?? 'unknown');
            return $short ? "it is {$st}, not expired" : "Only an expired booking can be reactivated ({$ref} is {$st}).";
        }
        if (!empty($b['deleted_at'])) {
            return $short ? 'it has been deleted: restore it first' : "{$ref} has been deleted. Restore it first.";
        }
        // ASSUMPTION (spec 2026-11-29): an expired tentative hold is not reactivated.
        if (!empty($b['tentative_expires_at'])) {
            return $short ? 'it was a tentative hold: expired holds are not reactivated, make a new booking'
                : "{$ref} was a tentative hold. Expired holds are not reactivated: make a new booking.";
        }
        $ci = substr((string)($b['check_in_date'] ?? ''), 0, 10);
        if ($ci === '' || $ci < date('Y-m-d')) {
            $d = $ci !== '' ? date('j M Y', strtotime($ci)) : 'none';
            return $short ? "the check-in date ({$d}) has passed: make a new booking instead"
                : "{$ref}: the check-in date ({$d}) has passed. Make a new booking instead.";
        }
        // ASSUMPTION (spec 2026-11-29): any money on the booking = refused (never turned into a credit here).
        $st = $pdo->prepare('SELECT ' . rh_booking_has_payment_sql('b') . ' FROM bookings b WHERE b.id = ?');
        $st->execute([(int)$b['id']]);
        if ((int)$st->fetchColumn() === 1) {
            return $short ? 'a payment is recorded on it: make a new booking and move the money'
                : "{$ref} has a payment recorded. It cannot be reactivated here: make a new booking and move the money.";
        }
        return '';
    }

    /** The expired, not deleted rows of the booking's group (root = primary_booking_id ?: id), by id. Plain read. */
    function rh_reactivate_group_rows(PDO $pdo, array $target): array
    {
        $root = (int)($target['primary_booking_id'] ?? 0) ?: (int)$target['id'];
        $st = $pdo->prepare("SELECT * FROM bookings WHERE (id = ? OR primary_booking_id = ?) AND status = 'expired' AND deleted_at IS NULL ORDER BY id");
        $st->execute([$root, $root]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** The rooms the booking held when it was released: the latest released booking_rooms rows (primary first). */
    function rh_reactivate_released_rooms(PDO $pdo, int $bookingId): array
    {
        if (!bookingAvailabilityTableExists('booking_rooms')) {
            return [];
        }
        $st = $pdo->prepare("SELECT br.individual_room_id, br.room_combination_id, br.is_primary, ir.room_number
            FROM booking_rooms br LEFT JOIN individual_rooms ir ON ir.id = br.individual_room_id
            WHERE br.booking_id = ? AND br.released_at IS NOT NULL
              AND br.released_at = (SELECT MAX(x.released_at) FROM booking_rooms x WHERE x.booking_id = ? AND x.released_at IS NOT NULL)
            ORDER BY br.is_primary DESC, br.individual_room_id");
        $st->execute([$bookingId, $bookingId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The whole plan for $rows (the expired rows of the group, $target among them): checks, room outcome and the new
     * price of every row. Writes nothing. Run under the room-type locks by rh_reactivate_apply(), without them by
     * rh_reactivate_quote().
     * Whole-booking failures (migration 093 missing, a room type deleted, the target not expired) throw a
     * RuntimeException. A problem of ONE row never throws: that row gets 'blocked' => the plain reason and
     * $plan['blocked'] counts them (owner 2026-12-06: the review lists every room; all or nothing stays, so a plan with
     * any blocked row is never applied).
     * Rooms (owner 2026-12-06): a normal room type keeps its old room when it is still free, else a free room of the
     * same type is given (getAvailableIndividualRooms, best first, child-friendly when there are children); only when no
     * room is free at all is it reactivated without a room. Joined rooms: the old pair when free, else a free pair.
     */
    function rh_reactivate_plan(PDO $pdo, array $target, array $rows): array
    {
        if (!rh_reactivated_at_present($pdo)) {
            throw new RuntimeException('Run migration 093 first.');
        }
        $ids = array_map(static function ($r) { return (int)$r['id']; }, $rows);
        if (!in_array((int)$target['id'], $ids, true)) {
            throw new RuntimeException(rh_reactivate_row_error($pdo, $target) ?: 'This booking cannot be reactivated.');
        }
        $fmt = static function (string $d): string { return date('j M Y', strtotime($d)); };
        $block = []; // booking id => why that row cannot come back
        foreach ($rows as $r) {
            $err = rh_reactivate_row_error($pdo, $r, true);
            if ($err !== '') {
                $block[(int)$r['id']] = $err;
            }
        }
        // The guest booked again meanwhile (same email, room type and dates, still active: the booking.php rule).
        $in = implode(',', array_fill(0, count($ids), '?'));
        $dup = $pdo->prepare("SELECT booking_reference FROM bookings WHERE guest_email = ? AND room_id = ? AND check_in_date = ? AND check_out_date = ?
            AND status IN ('pending', 'tentative', 'confirmed', 'checked-in') AND deleted_at IS NULL AND id NOT IN ($in) ORDER BY id LIMIT 1");
        foreach ($rows as $r) {
            $email = trim((string)($r['guest_email'] ?? ''));
            if ($email === '' || isset($block[(int)$r['id']])) {
                continue; // ASSUMPTION (2026-11-29, reactivate): no email = nothing to match on
            }
            $dup->execute(array_merge([$email, (int)$r['room_id'], (string)$r['check_in_date'], (string)$r['check_out_date']], $ids));
            $other = $dup->fetchColumn();
            if ($other !== false) {
                $block[(int)$r['id']] = 'the guest has booked again: ' . $other . ' has the same room type and dates, use that booking';
            }
        }

        $typeSt = $pdo->prepare('SELECT * FROM rooms WHERE id = ?');
        $types = [];
        $groups = [];
        foreach ($rows as $r) {
            $t = (int)$r['room_id'];
            if (!isset($types[$t])) {
                $typeSt->execute([$t]);
                $types[$t] = $typeSt->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$types[$t]) {
                    throw new RuntimeException('The room type of ' . $r['booking_reference'] . ' no longer exists.');
                }
            }
            $groups[$t . '|' . $r['check_in_date'] . '|' . $r['check_out_date']][] = $r;
        }

        $pkOld = $pdo->prepare('SELECT * FROM booking_packages WHERE booking_id = ? ORDER BY id');
        $out = [];          // booking id => plan row
        $claimedRooms = []; // individual rooms already given to another row of this group
        foreach ($groups as $g) {
            $first = $g[0];
            $typeId = (int)$first['room_id'];
            $type = $types[$typeId];
            $typeName = (string)$type['name'];
            $ci = (string)$first['check_in_date'];
            $co = (string)$first['check_out_date'];
            $nights = max(1, (int)round((strtotime($co) - strtotime($ci)) / 86400));
            $childRule = rh_child_rule_for($pdo, $typeId);
            $policy = ga_resolve_policy($type);
            $joined = roomTypeHasActiveCombinations($typeId);
            $combos = $joined ? getAvailableRoomCombinations($typeId, $ci, $co) : [];
            $pairFree = static function (array $c) use (&$claimedRooms): bool {
                return !in_array((int)$c['room_a_id'], $claimedRooms, true) && !in_array((int)$c['room_b_id'], $claimedRooms, true);
            };

            // 1. Checks that need no stock: child limit, packages (re-priced at today's price).
            $info = [];
            foreach ($g as $r) {
                $rid = (int)$r['id'];
                $kids = (int)($r['child_guests'] ?? 0);
                $info[$rid] = ['kids' => $kids, 'new_packages' => [], 'old_packages' => [], 'pkg_total' => 0.0, 'keeps_old' => false,
                    'old_room' => 0, 'old_no' => '', 'old_combo' => 0];
                if (isset($block[$rid])) {
                    continue;
                }
                $childErr = rh_child_limit_error($childRule, $kids, !empty($policy['children_allowed']), $typeName);
                if ($childErr !== '') {
                    $block[$rid] = rtrim($childErr, '.');
                    continue;
                }
                // Packages: only on the row holding booking_packages rows, each re-priced at today's price.
                $pkOld->execute([$rid]);
                $oldPkgs = $pkOld->fetchAll(PDO::FETCH_ASSOC);
                $newPkgs = [];
                $missing = [];
                $pkgTotal = 0.0;
                foreach ($oldPkgs as $op) {
                    // ASSUMPTION (2026-11-29, reactivate): a per-person package keeps the head count it was sold for.
                    $persons = (string)$op['price_type'] === 'per_person_per_night'
                        ? max(1, intdiv(rh_pkg_row_units($op), max(1, (int)($r['number_of_nights'] ?? $nights))))
                        : max(1, (int)($r['adult_guests'] ?? 1));
                    $pk = rh_packages_for_booking($pdo, $typeId, [(int)$op['package_id']], $nights, $persons);
                    if ($pk['missing']) {
                        $missing = array_merge($missing, $pk['missing']);
                        continue;
                    }
                    $nr = $pk['rows'][0];
                    $nr['old_total_cost'] = (float)$op['total_cost'];
                    $nr['booking_package_id'] = (int)$op['id'];
                    $newPkgs[] = $nr;
                    $pkgTotal += (float)$nr['total_cost'];
                }
                if ($missing) {
                    $block[$rid] = rtrim(rh_package_unavailable_message($missing), '.');
                    continue;
                }
                $info[$rid]['old_packages'] = $oldPkgs;
                $info[$rid]['new_packages'] = $newPkgs;
                $info[$rid]['pkg_total'] = round($pkgTotal, 2);
                // Is its old room (pair) still free? Decides who fits first when the type is short.
                $released = rh_reactivate_released_rooms($pdo, $rid);
                foreach ($released as $rel) {
                    if ($joined && (int)$rel['room_combination_id'] > 0) {
                        $info[$rid]['old_combo'] = (int)$rel['room_combination_id'];
                        break;
                    }
                    if (!$joined && (int)$rel['individual_room_id'] > 0) {
                        $info[$rid]['old_room'] = (int)$rel['individual_room_id'];
                        $info[$rid]['old_no'] = (string)($rel['room_number'] ?? '');
                        break;
                    }
                }
                if ($joined) {
                    foreach ($combos as $c) {
                        if ((int)$c['id'] === $info[$rid]['old_combo'] && $pairFree($c)) {
                            $info[$rid]['keeps_old'] = true;
                        }
                    }
                } elseif ($info[$rid]['old_room'] > 0 && !in_array($info[$rid]['old_room'], $claimedRooms, true)) {
                    $oid = $info[$rid]['old_room'];
                    $ia = checkIndividualRoomAvailability($oid, $ci, $co, $rid);
                    // A member room an unassigned joined-room booking still needs is not given back either.
                    $info[$rid]['keeps_old'] = !empty($ia['available']) && rh_room_needed_for_joined($oid, $ci, $co, $rid) === null;
                }
            }

            // 2. Stock: same check as a new booking (inventory, blocked dates, joined rooms, every night). When the type
            //    is short, the rows whose old room is still free fit first, then by id; the rest cannot come back.
            $cands = [];
            foreach ($g as $r) {
                if (!isset($block[(int)$r['id']])) {
                    $cands[] = $r;
                }
            }
            usort($cands, static function ($a, $b) use ($info) {
                $ka = $info[(int)$a['id']]['keeps_old'] ? 1 : 0;
                $kb = $info[(int)$b['id']]['keeps_old'] ? 1 : 0;
                return $ka !== $kb ? $kb <=> $ka : ((int)$a['id'] <=> (int)$b['id']);
            });
            $fit = [];
            $stockWhy = '';
            for ($k = count($cands); $k >= 1; $k--) {
                $sub = array_slice($cands, 0, $k);
                $children = 0;
                $childRooms = 0;
                foreach ($sub as $r) {
                    $children += (int)($r['child_guests'] ?? 0);
                    $childRooms += (int)($r['child_guests'] ?? 0) > 0 ? 1 : 0;
                }
                $av = checkRoomAvailability($typeId, $ci, $co, null, $children, $childRooms);
                $invErr = ga_inventory_error($av, $k, $typeName, $ci, $co);
                if ($invErr === '') {
                    $fit = $sub;
                    break;
                }
                if ($stockWhy === '') {
                    $free = max(0, (int)($av['remaining_rooms'] ?? 0));
                    $extra = trim((string)($av['blocked_message'] ?? ''));
                    $stockWhy = 'no ' . $typeName . ' free for ' . $fmt($ci) . ' to ' . $fmt($co)
                        . (!empty($av['available']) ? ' (' . $free . ' free, ' . count($cands) . ' needed)' : ' (' . rtrim($invErr, '. ') . ')')
                        . ($extra !== '' ? ' (' . rtrim($extra, '. ') . ')' : '');
                }
            }
            $fitIds = array_map(static function ($r) { return (int)$r['id']; }, $fit);
            foreach ($cands as $r) {
                if (!in_array((int)$r['id'], $fitIds, true)) {
                    $block[(int)$r['id']] = $stockWhy !== '' ? $stockWhy : 'no ' . $typeName . ' free for ' . $fmt($ci) . ' to ' . $fmt($co);
                }
            }

            // 3. Rooms. Pass 1: rows keeping their old room / pair claim it first, so no other row of the group takes it.
            $rooms = [];
            $chosenCombos = [];
            $joinedRows = [];
            foreach ($fit as $r) {
                $rid = (int)$r['id'];
                $i = $info[$rid];
                if ($joined) {
                    foreach ($combos as $c) {
                        if ($i['keeps_old'] && (int)$c['id'] === $i['old_combo'] && $pairFree($c)) {
                            $claimedRooms[] = (int)$c['room_a_id'];
                            $claimedRooms[] = (int)$c['room_b_id'];
                            $chosenCombos[] = $c;
                            $joinedRows[] = $rid;
                            $pairName = trim((string)($c['room_a_number'] ?? '') . ' + ' . (string)($c['room_b_number'] ?? ''), ' +');
                            $rooms[$rid] = ['kind' => 'pair', 'combination' => $c, 'individual_room_id' => 0, 'text' => 'Same joined rooms ' . $pairName . ' kept'];
                            break;
                        }
                    }
                } elseif ($i['keeps_old'] && !in_array($i['old_room'], $claimedRooms, true)) {
                    $claimedRooms[] = $i['old_room'];
                    $rooms[$rid] = ['kind' => 'room', 'combination' => null, 'individual_room_id' => $i['old_room'], 'text' => 'Same room ' . $i['old_no'] . ' kept'];
                }
            }
            // Pass 2: the others get a free room / pair of the same type, never one another row of the group was given.
            foreach ($fit as $r) {
                $rid = (int)$r['id'];
                if (isset($rooms[$rid])) {
                    continue;
                }
                $i = $info[$rid];
                if ($joined) {
                    $pick = null;
                    foreach ($combos as $c) {
                        if ($pairFree($c)) {
                            $pick = $c;
                            break;
                        }
                    }
                    if ($pick === null) {
                        $block[$rid] = 'no joined room pair of ' . $typeName . ' is free for ' . $fmt($ci) . ' to ' . $fmt($co);
                        continue;
                    }
                    $claimedRooms[] = (int)$pick['room_a_id'];
                    $claimedRooms[] = (int)$pick['room_b_id'];
                    $chosenCombos[] = $pick;
                    $joinedRows[] = $rid;
                    $pairName = trim((string)($pick['room_a_number'] ?? '') . ' + ' . (string)($pick['room_b_number'] ?? ''), ' +');
                    $rooms[$rid] = ['kind' => 'pair', 'combination' => $pick, 'individual_room_id' => 0,
                        'text' => ($i['old_combo'] > 0 ? 'Its joined rooms are taken: rooms ' : 'Joined rooms ') . $pairName . ' given instead'];
                    continue;
                }
                $pick = null;
                foreach (getAvailableIndividualRooms($typeId, $ci, $co, $rid, $i['kids'] > 0) as $cand) {
                    if (!in_array((int)$cand['id'], $claimedRooms, true)) {
                        $pick = $cand;
                        break;
                    }
                }
                if ($pick !== null) {
                    $claimedRooms[] = (int)$pick['id'];
                    $no = (string)$pick['room_number'];
                    $rooms[$rid] = ['kind' => 'room', 'combination' => null, 'individual_room_id' => (int)$pick['id'],
                        'text' => $i['old_room'] > 0 ? 'Room ' . $i['old_no'] . ' is taken now: room ' . $no . ' given instead' : 'Room ' . $no . ' given'];
                } else {
                    // The type count allows it but no single room is free for every night: back without a room, said so.
                    $rooms[$rid] = ['kind' => 'none', 'combination' => null, 'individual_room_id' => 0,
                        'text' => $i['old_room'] > 0 ? 'Room ' . $i['old_no'] . ' is taken now and no other room is free for every night: left without a room, assign one as usual'
                            : 'No room is free for every night yet: left without a room, assign one as usual'];
                }
            }
            if ($joined && $chosenCombos) {
                $stockErr = rh_joined_members_stock_error($chosenCombos, $ci, $co);
                if ($stockErr !== '') {
                    foreach ($joinedRows as $rid) {
                        $block[$rid] = rtrim($stockErr, '. ');
                    }
                }
            }

            // 4. Price at today's rate: the guest booking's own helper (rate plans re-evaluated today, VAT, levy).
            foreach ($g as $r) {
                $rid = (int)$r['id'];
                $row = [
                    'id' => $rid, 'ref' => (string)$r['booking_reference'], 'room_type' => $typeName, 'room_type_id' => $typeId,
                    'check_in' => $ci, 'check_out' => $co, 'nights' => $nights, 'old' => $r, 'old_total' => rh_booking_full_total($r),
                    'old_plan' => trim((string)($r['rate_plan_label'] ?? '')), 'blocked' => (string)($block[$rid] ?? ''),
                    'old_packages' => $info[$rid]['old_packages'], 'new_packages' => [], 'room' => null, 'new_total' => null, 'new_plan' => '',
                ];
                if ($row['blocked'] === '') {
                    $kids = $info[$rid]['kids'];
                    $occ = trim((string)($r['occupancy_type'] ?? ''));
                    if ($occ === '') {
                        $gp = ga_plan($type, max(1, (int)$r['number_of_guests']), $kids);
                        $occ = (string)($gp['allocation'][0]['occupancy_type'] ?? 'double');
                    }
                    $room = $rooms[$rid];
                    $priced = rh_guest_price_row($pdo, $type, $type, $room['combination'], $typeId, $ci, $co, $nights, $occ, $kids, $childRule, $info[$rid]['pkg_total']);
                    $row = array_merge($row, [
                        'occupancy' => $occ, 'new_total' => (float)$priced['total_with_vat'], 'new_plan' => trim((string)($priced['dynamic']['rate_plan_label'] ?? '')),
                        'priced' => $priced, 'child_snapshot' => rh_child_rule_snapshot($childRule), 'new_packages' => $info[$rid]['new_packages'], 'room' => $room,
                    ]);
                }
                $out[$rid] = $row;
            }
        }

        $plan = ['rows' => [], 'old_total' => 0.0, 'new_total' => 0.0, 'ids' => $ids, 'blocked' => 0];
        foreach ($ids as $rid) {
            $p = $out[$rid];
            $plan['rows'][] = $p;
            $plan['old_total'] += $p['old_total'];
            if ($p['blocked'] !== '') {
                $plan['blocked']++;
            } else {
                $plan['new_total'] += $p['new_total'];
            }
        }
        $plan['old_total'] = round($plan['old_total'], 2);
        $plan['new_total'] = round($plan['new_total'], 2);
        return $plan;
    }

    /** The top line of the review: everything comes back, or how many rooms cannot. */
    function rh_reactivate_summary(array $plan): string
    {
        $n = count($plan['rows']);
        $x = (int)$plan['blocked'];
        if ($x === 0) {
            return $n === 1 ? 'The booking can come back.' : 'All ' . $n . ' rooms can come back.';
        }
        if ($n === 1) {
            return 'This booking cannot come back: see the reason below.';
        }
        return $x . ' of ' . $n . ' rooms cannot come back: free rooms or move those guests, then review again.';
    }

    /** The refusal when any row cannot come back (all or nothing): every such row with its reason. */
    function rh_reactivate_blocked_message(array $plan): string
    {
        $why = [];
        foreach ($plan['rows'] as $p) {
            if ($p['blocked'] !== '') {
                $why[] = $p['ref'] . ': ' . $p['blocked'];
            }
        }
        $n = count($plan['rows']);
        return 'Cannot reactivate' . ($n > 1 ? ' (' . count($why) . ' of ' . $n . ' rooms cannot come back; the rooms of a group come back together or not at all)' : '')
            . '. ' . implode('. ', $why) . '. Nothing was changed.';
    }

    /** The review, safe for the browser (no row dumps). new_total is null while any row cannot come back. */
    function rh_reactivate_public(array $plan): array
    {
        $rows = [];
        foreach ($plan['rows'] as $p) {
            $pk = [];
            foreach ($p['new_packages'] as $n) {
                $pk[] = ['name' => (string)$n['package_name'], 'old' => round((float)$n['old_total_cost'], 2), 'new' => round((float)$n['total_cost'], 2)];
            }
            $ok = $p['blocked'] === '';
            $rows[] = ['ref' => $p['ref'], 'room_type' => $p['room_type'], 'check_in' => $p['check_in'], 'check_out' => $p['check_out'], 'nights' => $p['nights'],
                'ok' => $ok, 'reason' => $p['blocked'],
                'old_total' => round($p['old_total'], 2), 'new_total' => $ok ? round((float)$p['new_total'], 2) : null,
                'old_plan' => $p['old_plan'], 'new_plan' => $p['new_plan'], 'packages' => $pk, 'room' => $ok ? (string)$p['room']['text'] : ''];
        }
        $blocked = (int)$plan['blocked'];
        return ['rows' => $rows, 'count' => count($rows), 'blocked' => $blocked > 0, 'blocked_count' => $blocked, 'summary' => rh_reactivate_summary($plan),
            'old_total' => $plan['old_total'], 'new_total' => $blocked > 0 ? null : $plan['new_total']];
    }

    /** Read-only review of reactivating booking $id: ['ok' => bool, 'error' => string] + rh_reactivate_public(). */
    function rh_reactivate_quote(PDO $pdo, int $id): array
    {
        try {
            if (!rh_reactivated_at_present($pdo)) {
                throw new RuntimeException('Run migration 093 first.');
            }
            $st = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
            $st->execute([$id]);
            $target = $st->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                throw new RuntimeException('Booking not found.');
            }
            $plan = rh_reactivate_plan($pdo, $target, rh_reactivate_group_rows($pdo, $target));
            return ['ok' => true, 'error' => ''] + rh_reactivate_public($plan);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            error_log('[reactivate] quote failed for #' . $id . ': ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not check this booking. Reload the page and try again.'];
        }
    }

    /**
     * Reactivate booking $id (and the other expired rooms of its group). $expectedNewTotal = the new total the staff
     * member reviewed; a different price now is refused. $user = ['id', 'full_name' / 'username'].
     * Throws RuntimeException with a plain message; nothing is changed then.
     * @return array rh_reactivate_public() + ['room_notes' => string[]]
     */
    function rh_reactivate_apply(PDO $pdo, int $id, $expectedNewTotal, array $user): array
    {
        $uid = (int)($user['id'] ?? 0);
        $uname = trim((string)($user['full_name'] ?? '')) ?: (string)($user['username'] ?? 'Staff');
        if (!function_exists('hasPermission')) {
            require_once __DIR__ . '/../admin/includes/permissions.php';
        }
        if ($uid <= 0 || !hasPermission($uid, 'reactivate_booking')) {
            throw new RuntimeException('You do not have permission to reactivate bookings.');
        }
        if (!rh_reactivated_at_present($pdo)) {
            throw new RuntimeException('Run migration 093 first.');
        }
        if ($expectedNewTotal === null || $expectedNewTotal === '' || !is_numeric($expectedNewTotal)) {
            throw new RuntimeException('Review the new price first.');
        }
        $expected = round((float)$expectedNewTotal, 2);

        // Plain reads BEFORE the transaction (rh_related_room_type_ids rule): the group's ids and room types.
        $st = $pdo->prepare('SELECT id, primary_booking_id FROM bookings WHERE id = ?');
        $st->execute([$id]);
        $pre = $st->fetch(PDO::FETCH_ASSOC);
        if (!$pre) {
            throw new RuntimeException('Booking not found.');
        }
        $root = (int)($pre['primary_booking_id'] ?? 0) ?: $id;
        $st = $pdo->prepare('SELECT id, room_id FROM bookings WHERE id = ? OR primary_booking_id = ? ORDER BY id');
        $st->execute([$root, $root]);
        $preRows = $st->fetchAll(PDO::FETCH_ASSOC);
        $lockIds = array_map('intval', array_column($preRows, 'id'));
        if (!in_array($id, $lockIds, true)) {
            $lockIds[] = $id;
        }
        sort($lockIds, SORT_NUMERIC);
        $lockTypes = rh_related_room_type_ids($pdo, array_map('intval', array_column($preRows, 'room_id')));

        $pdo->beginTransaction();
        try {
            // Lock order: booking rows (ascending id), then room types (ascending id) - the booking-creation order.
            $lock = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $locked = [];
            foreach ($lockIds as $lid) {
                $lock->execute([$lid]);
                $row = $lock->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $locked[$lid] = $row;
                }
            }
            rh_lock_room_types($pdo, $lockTypes);
            $target = $locked[$id] ?? null;
            if (!$target) {
                throw new RuntimeException('Booking not found.');
            }
            if ((string)$target['status'] !== 'expired') {
                throw new RuntimeException('Already reactivated');
            }
            $rows = [];
            foreach ($locked as $row) {
                if ((string)$row['status'] === 'expired' && empty($row['deleted_at'])) {
                    $rows[] = $row;
                }
            }
            foreach ($rows as $row) {
                if (!in_array((int)$row['room_id'], $lockTypes, true)) {
                    throw new RuntimeException('The booking changed while it was being reactivated. Reload the page and try again.');
                }
            }
            $plan = rh_reactivate_plan($pdo, $target, $rows);
            // All or nothing (owner 2026-12-06): any room that cannot come back = nothing changes. Before the price
            // check, so the refusal names the real reason.
            if ($plan['blocked'] > 0) {
                throw new RuntimeException(rh_reactivate_blocked_message($plan));
            }
            if (abs($plan['new_total'] - $expected) > BALANCE_TOLERANCE) {
                throw new RuntimeException('Price changed, review again.');
            }

            // 1. Status back to pending; the hold clock restarts.
            $upd = $pdo->prepare("UPDATE bookings SET status = 'pending', is_tentative = 0, expired_at = NULL, reactivated_at = NOW(), updated_at = NOW()
                WHERE id = ? AND status = 'expired' AND deleted_at IS NULL");
            foreach ($plan['rows'] as $p) {
                $upd->execute([$p['id']]);
                if ($upd->rowCount() !== 1) {
                    throw new RuntimeException('Already reactivated');
                }
            }
            // 2. Rooms back (joined pair must be given, else nothing changes; a single room may be left unassigned).
            $notes = [];
            foreach ($plan['rows'] as $p) {
                $room = $p['room'];
                if ($room['kind'] === 'pair') {
                    $res = assignRoomCombinationToBooking($p['id'], (int)$room['combination']['id'], $uid ?: null);
                    if (empty($res['success'])) {
                        throw new RuntimeException('Cannot reactivate ' . $p['ref'] . ': ' . ((string)($res['message'] ?? '') ?: 'its joined rooms could not be given.') . ' Nothing was changed.');
                    }
                    $notes[] = $p['ref'] . ': ' . $room['text'] . '.';
                } elseif ($room['kind'] === 'room') {
                    if (assignIndividualRoomToBooking($p['id'], (int)$room['individual_room_id'], false, null, $uid ?: null) === false) {
                        $assignErr = function_exists('rh_room_assign_last_error') ? (string)rh_room_assign_last_error() : '';
                        // A database error / lock conflict inside the assign (it swallows the PDOException) may have
                        // aborted our transaction: never carry on, roll everything back. Only a business refusal falls through.
                        if (!$pdo->inTransaction() || $assignErr === 'Database error while assigning the room'
                            || (function_exists('rh_lock_conflict_message') && $assignErr === rh_lock_conflict_message())) {
                            throw new RuntimeException('Cannot reactivate ' . $p['ref'] . ': ' . ($assignErr !== '' ? $assignErr : 'the room could not be given') . '. Nothing was changed.');
                        }
                        $notes[] = $p['ref'] . ': left without a room (' . ($assignErr !== '' ? $assignErr : 'room not free') . '), assign one as usual.';
                    } else {
                        $notes[] = $p['ref'] . ': ' . $room['text'] . '.';
                    }
                } else {
                    $notes[] = $p['ref'] . ': ' . $room['text'] . '.';
                }
            }
            // 3. Today's price.
            $price = $pdo->prepare('UPDATE bookings SET total_amount = ?, vat_amount = ?, tourism_levy_amount = ?, total_with_vat = ?, vat_rate = ?,
                tourism_levy_percent = ?, child_supplement_total = ?, child_price_multiplier = ?, child_charge_mode = ?, child_charge_amount = ?,
                free_children = ?, rate_plan_id = ?, rate_plan_label = ?, rate_plan_discount = ?, package_total = ? WHERE id = ?');
            $pkUpd = $pdo->prepare('UPDATE booking_packages SET price_amount = ?, quantity = ?, total_cost = ? WHERE id = ? AND booking_id = ?');
            foreach ($plan['rows'] as $p) {
                $pr = $p['priced'];
                $cs = $p['child_snapshot'];
                $price->execute([$pr['total_amount'], $pr['vat'], $pr['levy'], $pr['total_with_vat'], $pr['vat_rate'], $pr['levy_rate'],
                    $pr['child_supplement'], $cs['child_price_multiplier'], $cs['child_charge_mode'], $cs['child_charge_amount'], $cs['free_children'],
                    $pr['dynamic']['rate_plan_id'] ?? null, ($pr['dynamic']['rate_plan_label'] ?? '') ?: null, ($pr['dynamic']['discount_amount'] ?? 0) ?: null,
                    $pr['package_total'], $p['id']]);
                foreach ($p['new_packages'] as $n) {
                    $pkUpd->execute([$n['price_amount'], max(1, (int)$n['quantity']), $n['total_cost'], $n['booking_package_id'], $p['id']]);
                }
            }
            // 4. The group no-show / expiry charge goes (inline: voidBookingCharge opens its own transaction).
            $void = $pdo->prepare("UPDATE booking_charges SET voided = 1, voided_at = NOW(), void_reason = 'Booking reactivated', voided_by = ?
                WHERE booking_id = ? AND voided = 0 AND description LIKE ?");
            $voided = [];
            foreach ($plan['rows'] as $p) {
                $void->execute([$uid ?: null, $p['id'], '%' . rh_noshow_fee_tag($p['id'])]);
                $voided[$p['id']] = $void->rowCount();
            }
            // 5. The stored balance follows.
            foreach ($plan['rows'] as $p) {
                if (!recalculateBookingFinancials($p['id'])) {
                    throw new RuntimeException('Could not recalculate the booking balance. Nothing was changed.');
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (function_exists('rh_is_lock_conflict') && rh_is_lock_conflict($e)) {
                throw new RuntimeException(rh_lock_conflict_message());
            }
            if ($e instanceof RuntimeException) {
                throw $e;
            }
            error_log('[reactivate] apply failed for #' . $id . ': ' . $e->getMessage());
            throw new RuntimeException('Nothing was changed: the booking could not be reactivated. Reload the page and try again.');
        }

        // History (after the commit: a logging failure never undoes the reactivation). No email is sent.
        $m = static function (float $v): string { return number_format($v, 2); };
        foreach ($plan['rows'] as $p) {
            $why = 'Reactivated by ' . $uname . '; price ' . $m($p['old_total']) . ' -> ' . $m($p['new_total']);
            try {
                logBookingStatusChange($p['id'], $p['ref'], 'expired', 'pending', 'admin', $uid, $uname, $why);
                $pr = $p['priced'];
                logBookingEvent($p['id'], $p['ref'], 'Booking reactivated', 'financial',
                    $why . ' (re-priced at today\'s rate' . ($p['old_plan'] !== $p['new_plan'] ? ', rate plan ' . ($p['old_plan'] ?: 'none') . ' -> ' . ($p['new_plan'] ?: 'none') : '')
                    . (!empty($voided[$p['id']]) ? '; expiry charge voided' : '') . '). ' . $p['room']['text'] . '.',
                    $m($p['old_total']), $m($p['new_total']), 'admin', $uid, $uname,
                    ['price_snapshot' => ['source' => 'reactivate', 'rate' => round((float)$pr['rate'], 2), 'list_rate' => round((float)$pr['base_rate'], 2),
                        'nights' => $p['nights'], 'occupancy' => $p['occupancy'], 'room_type_id' => $p['room_type_id'], 'room_type' => $p['room_type'],
                        'rate_plan_id' => $pr['dynamic']['rate_plan_id'] ?? null, 'rate_plan_label' => $p['new_plan'] ?: null,
                        'child_supplement' => $pr['child_supplement'], 'vat_rate' => $pr['vat_rate'], 'vat_amount' => $pr['vat'],
                        'levy_rate' => $pr['levy_rate'], 'levy_amount' => $pr['levy'], 'package_total' => $pr['package_total'],
                        'total_with_vat' => $pr['total_with_vat'], 'old_total_with_vat' => $p['old_total'],
                        'joined_rooms_id' => $p['room']['kind'] === 'pair' ? (int)$p['room']['combination']['id'] : null]]);
                if (function_exists('logBookingAudit') && function_exists('auditTableExists') && auditTableExists($pdo, 'booking_audit_log')) {
                    logBookingAudit($p['id'], 'reactivated',
                        ['status' => 'expired', 'total_with_vat' => $m($p['old_total']), 'rate_plan_label' => $p['old_plan']],
                        ['status' => 'pending', 'total_with_vat' => $m($p['new_total']), 'rate_plan_label' => $p['new_plan']], $why, $p['ref']);
                }
            } catch (Throwable $e) {
                error_log('[reactivate] history log failed for ' . $p['ref'] . ': ' . $e->getMessage());
            }
        }
        return rh_reactivate_public($plan) + ['room_notes' => $notes];
    }
}
