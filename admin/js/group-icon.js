/**
 * Group booking icon, browser twin of rh_group_icon_html (admin/includes/group-icon.php): same markup, built with
 * attributes and textContent only. info = the "grp" field JSON endpoints send ({rooms, lead_ref, is_lead}) or null.
 *   window.rhGroupIcon(info)        -> <span class="rh-group-icon"> element, or null when not a group
 *   window.rhGroupIconLabel(info)   -> the words ("Group lead: 3 rooms" / "Group booking: 3 rooms, lead REF")
 * Loaded once from admin-header.php (not deferred); guarded against a second load.
 */
(function () {
    'use strict';
    if (window.rhGroupIcon) return;

    function label(info) {
        var n = Math.max(1, parseInt(info && info.rooms, 10) || 1);
        var rooms = n + ' room' + (n === 1 ? '' : 's');
        if (info && info.is_lead) return 'Group lead: ' + rooms;
        var ref = String((info && info.lead_ref) || '').trim();
        return 'Group booking: ' + rooms + (ref ? ', lead ' + ref : '');
    }

    function icon(info) {
        if (!info || typeof info !== 'object') return null;
        var words = label(info);
        var span = document.createElement('span');
        span.className = 'rh-group-icon' + (info.is_lead ? ' rh-group-icon--lead' : '');
        span.setAttribute('role', 'img');
        span.setAttribute('title', words);
        span.setAttribute('aria-label', words);
        var i = document.createElement('i');
        i.className = 'fas fa-users';
        i.setAttribute('aria-hidden', 'true');
        span.appendChild(i);
        return span;
    }

    window.rhGroupIcon = icon;
    window.rhGroupIconLabel = label;
})();
