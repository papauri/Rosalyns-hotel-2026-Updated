<?php
/**
 * Group booking icon (owner 2026-12-06: "a little group icon for every group booking anywhere in the system").
 *
 * A group booking = the Groups tab rule (rh_bk_group_sql, admin/includes/bookings-list-filters.php): a row with
 * primary_booking_id set (a member), or a row a not-deleted row points at through primary_booking_id (the lead).
 * Rooms = every not-deleted row of the group, any status (the Groups tab lists any status too).
 *
 *   rh_group_info_batch($pdo, $ids)  booking id => ['root','rooms','lead_ref','is_lead'] for the group rows only,
 *                                    ONE read-only query for the whole list.
 *   rh_group_icon_html($info)        the small fa-users icon (title + aria-label), '' when not a group.
 *   rh_group_icon_for($map, $id)     shortcut: rh_group_icon_html($map[$id] ?? null).
 *
 * The JS twin for lists drawn in the browser is admin/js/group-icon.js (window.rhGroupIcon), same markup; JSON
 * endpoints send the same array as a "grp" field (null when not a group). Style: .rh-group-icon in admin-styles.css.
 */

require_once __DIR__ . '/bookings-list-filters.php'; // rh_bk_group_sql: the one group rule

if (!function_exists('rh_group_info_batch')) {
    /**
     * @param int[] $ids booking ids (any order, duplicates and zeros ignored)
     * @return array<int, array{root:int, rooms:int, lead_ref:string, is_lead:bool}> only the ids that are in a group
     */
    function rh_group_info_batch(PDO $pdo, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        if (!$ids) {
            return [];
        }
        $out = [];
        try {
            $root = 'COALESCE(NULLIF(b.primary_booking_id, 0), b.id)';
            $st = $pdo->prepare("
                SELECT b.id, COALESCE(b.primary_booking_id, 0) AS pid, {$root} AS root,
                       COALESCE(l.booking_reference, '') AS lead_ref,
                       (SELECT COUNT(*) FROM bookings g
                         WHERE (g.id = {$root} OR g.primary_booking_id = {$root}) AND g.deleted_at IS NULL) AS rooms
                FROM bookings b
                LEFT JOIN bookings l ON l.id = {$root}
                WHERE b.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                  AND " . rh_bk_group_sql());
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int)$r['id']] = [
                    'root' => (int)$r['root'],
                    'rooms' => max(1, (int)$r['rooms']),
                    'lead_ref' => (string)$r['lead_ref'],
                    'is_lead' => (int)$r['pid'] <= 0,
                ];
            }
        } catch (Throwable $e) {
            error_log('rh_group_info_batch: ' . $e->getMessage());
        }
        return $out;
    }
}

if (!function_exists('rh_group_icon_label')) {
    /** The plain words the icon says: "Group lead: 3 rooms" / "Group booking: 3 rooms, lead RBH-123". */
    function rh_group_icon_label(array $info): string
    {
        $n = max(1, (int)($info['rooms'] ?? 1));
        $rooms = $n . ' room' . ($n === 1 ? '' : 's');
        if (!empty($info['is_lead'])) {
            return 'Group lead: ' . $rooms;
        }
        $ref = trim((string)($info['lead_ref'] ?? ''));
        return 'Group booking: ' . $rooms . ($ref !== '' ? ', lead ' . $ref : '');
    }
}

if (!function_exists('rh_group_icon_html')) {
    /** The icon for one booking ($info from rh_group_info_batch), '' when null (not a group). */
    function rh_group_icon_html(?array $info): string
    {
        if (!$info) {
            return '';
        }
        $label = htmlspecialchars(rh_group_icon_label($info), ENT_QUOTES, 'UTF-8');
        return '<span class="rh-group-icon' . (!empty($info['is_lead']) ? ' rh-group-icon--lead' : '') . '" role="img" title="'
            . $label . '" aria-label="' . $label . '"><i class="fas fa-users" aria-hidden="true"></i></span>';
    }
}

if (!function_exists('rh_group_icon_for')) {
    /** rh_group_icon_html for booking $id out of a rh_group_info_batch map. */
    function rh_group_icon_for(array $map, $id): string
    {
        return rh_group_icon_html($map[(int)$id] ?? null);
    }
}
