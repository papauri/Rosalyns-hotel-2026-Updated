<?php

/**
 * System identity: who supplies this system, how to reach them, and which version is installed (owner 2026-12-03).
 *
 * THE VERSION NUMBER LIVES HERE. Raise RH_SYSTEM_VERSION (and RH_SYSTEM_RELEASED) once per release, in Liwonde first;
 * the port copies this file to Rosalyn's so both hotels show the same version. Format: YEAR.MONTH.RELEASE, e.g. the
 * second release in January 2027 is 2027.01.2.
 *
 * Support details: fill RH_VENDOR_SUPPORT_EMAIL / RH_VENDOR_SUPPORT_PHONE / RH_VENDOR_SUPPORT_HOURS; an empty value is
 * simply not shown. A contact sent by the licence panel (licence payload "contact") is shown before these.
 *
 * Shown in: the staff footer (admin/includes/admin-footer.php), the About section of the Licence page (admin/licence.php)
 * and the "please contact ..." words of the licence messages (includes/licence-guard.php). Not editable from Settings,
 * on purpose: a hotel cannot remove the supplier's name or change the version.
 */

if (!defined('RH_SYSTEM_VERSION')) {
    define('RH_SYSTEM_VERSION', '2026.12.1');
    define('RH_SYSTEM_RELEASED', '2026-12-03');

    define('RH_VENDOR_NAME', 'ProManaged IT');
    define('RH_VENDOR_WEBSITE', 'https://promanaged-it.com');
    define('RH_VENDOR_SUPPORT_EMAIL', '');
    define('RH_VENDOR_SUPPORT_PHONE', '');
    define('RH_VENDOR_SUPPORT_HOURS', '');
}

if (!function_exists('rh_system_support_words')) {
    /** "ProManaged IT (support@..., +265 ...)" or just "ProManaged IT" when no details are filled in. Plain text. */
    function rh_system_support_words(): string
    {
        $bits = array_values(array_filter([trim(RH_VENDOR_SUPPORT_EMAIL), trim(RH_VENDOR_SUPPORT_PHONE)], 'strlen'));
        return RH_VENDOR_NAME . ($bits ? ' (' . implode(', ', $bits) . ')' : '');
    }
}

if (!function_exists('rh_system_released_words')) {
    /** "3 December 2026", or '' when the date is not set or not valid. */
    function rh_system_released_words(): string
    {
        $t = strtotime(RH_SYSTEM_RELEASED . ' 12:00:00');
        return $t ? date('j F Y', $t) : '';
    }
}
