<?php

/**
 * System identity: who supplies this system, how to reach them, and which version is installed (owner 2026-12-03).
 *
 * CONTROLLED FROM THE MSP CONTROL PANEL (owner 2026-12-03): the signed licence answer may carry
 *   "system_version" ("2026.12.1"), "system_released" ("2026-12-03") and
 *   "vendor": {"name", "website", "support_email", "sales_email", "phone", "support_hours"}.
 * Each field the panel sends (and that passes the checks in rh_system_info()) wins over the constants below.
 * The constants are the fallback for an unlicensed build, a licence answer without these fields, or a fault.
 * Raise RH_SYSTEM_VERSION / RH_SYSTEM_RELEASED here too at each release (Liwonde first; the port copies this file).
 * An empty value is not shown. Not editable from hotel Settings, on purpose.
 *
 * Shown in: the staff footer (admin/includes/admin-footer.php), the About section of the Licence page (admin/licence.php)
 * and the "please contact ..." words of the licence messages (includes/licence-guard.php, includes/view-only.php).
 */

if (!defined('RH_SYSTEM_VERSION')) {
    define('RH_SYSTEM_VERSION', '2026.12.1');
    define('RH_SYSTEM_RELEASED', '2026-12-03');

    define('RH_VENDOR_NAME', 'ProManaged IT');
    define('RH_VENDOR_WEBSITE', 'https://promanaged-it.com');
    define('RH_VENDOR_SUPPORT_EMAIL', 'support@promanaged-it.com');
    define('RH_VENDOR_SALES_EMAIL', 'sales@promanaged-it.com');
    define('RH_VENDOR_SUPPORT_PHONE', ''); // owner 2026-12-03: no telephone numbers
    define('RH_VENDOR_SUPPORT_HOURS', '');
}

if (!function_exists('rh_system_info')) {
    /**
     * The supplier details and version to show: constants, overridden field by field by the licence payload.
     * Pass $payload in tests; null reads the current licence status (cached per request). Never throws.
     *
     * @return array{version:string,released:string,name:string,website:string,support_email:string,sales_email:string,phone:string,support_hours:string,from_panel:bool}
     */
    function rh_system_info(?array $payload = null): array
    {
        $info = [
            'version' => RH_SYSTEM_VERSION, 'released' => RH_SYSTEM_RELEASED,
            'name' => RH_VENDOR_NAME, 'website' => RH_VENDOR_WEBSITE,
            'support_email' => RH_VENDOR_SUPPORT_EMAIL, 'sales_email' => RH_VENDOR_SALES_EMAIL,
            'phone' => RH_VENDOR_SUPPORT_PHONE, 'support_hours' => RH_VENDOR_SUPPORT_HOURS, 'from_panel' => false,
        ];
        try {
            if ($payload === null && function_exists('rh_licence_status')) {
                $st = rh_licence_status();
                $payload = (isset($st['payload']) && is_array($st['payload'])) ? $st['payload'] : null;
            }
            if (!is_array($payload)) {
                return $info;
            }
            $str = static function ($v, int $max): ?string {
                if (!is_string($v)) {
                    return null;
                }
                $v = trim($v);
                return ($v === '' || strlen($v) > $max || preg_match('/[\x00-\x1F\x7F]/', $v)) ? null : $v;
            };
            $set = static function (string $key, ?string $v) use (&$info): void {
                if ($v !== null) {
                    $info[$key] = $v;
                    $info['from_panel'] = true;
                }
            };
            $ver = $str($payload['system_version'] ?? null, 20);
            $set('version', ($ver !== null && preg_match('/^[0-9A-Za-z][0-9A-Za-z.\-]*$/', $ver)) ? $ver : null);
            $rel = $str($payload['system_released'] ?? null, 10);
            $set('released', ($rel !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $rel, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) ? $rel : null);
            $v = (isset($payload['vendor']) && is_array($payload['vendor'])) ? $payload['vendor'] : [];
            $set('name', $str($v['name'] ?? null, 80));
            $web = $str($v['website'] ?? null, 200);
            $set('website', ($web !== null && preg_match('#^https://[^\s<>"\']+$#i', $web)) ? $web : null);
            foreach (['support_email', 'sales_email'] as $k) {
                $e = $str($v[$k] ?? null, 120);
                $set($k, ($e !== null && filter_var($e, FILTER_VALIDATE_EMAIL)) ? $e : null);
            }
            // phone and hours: the panel may also clear them by sending "" (owner: no telephone numbers)
            foreach (['phone' => 40, 'support_hours' => 120] as $k => $max) {
                if (array_key_exists($k, $v) && is_string($v[$k])) {
                    $p = $v[$k] === '' ? '' : $str($v[$k], $max);
                    if ($p !== null) {
                        $info[$k] = $p;
                        $info['from_panel'] = true;
                    }
                }
            }
        } catch (Throwable $e) {
            // identity text must never break a page
        }
        return $info;
    }
}

if (!function_exists('rh_system_support_words')) {
    /** "ProManaged IT (support@..., +265 ...)" or just the name when no contact is set. Plain text. */
    function rh_system_support_words(?array $info = null): string
    {
        $info = $info ?? rh_system_info();
        $bits = array_values(array_filter([trim($info['support_email']), trim($info['phone'])], 'strlen'));
        return $info['name'] . ($bits ? ' (' . implode(', ', $bits) . ')' : '');
    }
}

if (!function_exists('rh_system_released_words')) {
    /** "3 December 2026", or '' when the date is not set or not valid. */
    function rh_system_released_words(?array $info = null): string
    {
        $info = $info ?? rh_system_info();
        $t = strtotime($info['released'] . ' 12:00:00');
        return $t ? date('j F Y', $t) : '';
    }
}
