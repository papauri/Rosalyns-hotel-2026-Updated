<?php

/**
 * Admin -> Hotel Settings -> "Hotel details & policies".
 *
 * Settings that the system reads but that had no editor anywhere in admin. One registry
 * drives the form, the validation and the save, so the default shown here is the same
 * default every consumer uses. Payment/document fields need finance_settings on top of
 * the page's booking_settings permission.
 *
 * Deliberately NOT here: restaurant_tax_pct (F&B prices are gross - owner rule),
 * invoice_start_number (live finance sequence), legacy alias keys (hotel_email, site_phone,
 * logo_url ...), and switches owned by other pages (modules, WhatsApp, Facebook).
 */

if (!function_exists('rh_hotel_details_fields')) {

    /** @return array<string,array<string,array>> group => key => spec */
    function rh_hotel_details_fields(): array
    {
        return [
            'Hotel identity & contact' => [
                // Used where no browser request says which domain we are on: links and logos in
                // emails and PDFs, password-reset links, the {{site_url}} template tag. Website
                // pages themselves detect their own domain and ignore this.
                'site_url'                 => ['label' => 'Website address (used in emails, documents and password-reset links)', 'type' => 'siteurl', 'default' => ''],
                'site_short_name'          => ['label' => 'Short name (app icon / home screen)', 'type' => 'text', 'max' => 30, 'default' => ''],
                'hotel_star_rating'        => ['label' => 'Star rating (0 = not rated)', 'type' => 'int', 'min' => 0, 'max' => 5, 'default' => '5'],
                'price_range_indicator'    => ['label' => 'Price range (search engines)', 'type' => 'select', 'options' => ['$', '$$', '$$$', '$$$$'], 'default' => '$$$'],
                'hotel_address'            => ['label' => 'Full postal address (documents)', 'type' => 'textarea', 'max' => 255, 'default' => ''],
                'address_region'           => ['label' => 'Region / district (contact page)', 'type' => 'text', 'max' => 100, 'default' => ''],
                'phone_secondary'          => ['label' => 'Second phone number', 'type' => 'phone', 'max' => 30, 'default' => ''],
                'admin_notification_email' => ['label' => 'Staff notification email', 'type' => 'email', 'default' => '', 'help' => 'Gets new website booking alerts only when "New website booking alerts go to" (Hotel Settings, Booking alerts and guest reminders) is blank. Also gets alerts when an unconfirmed or unpaid booking expires.'],
                'google_maps_embed'        => ['label' => 'Google Maps embed (link or iframe code from Google Maps > Share > Embed)', 'type' => 'maps', 'default' => ''],
            ],
            'Stay policies' => [
                'check_in_time'                  => ['label' => 'Check-in from', 'type' => 'time12', 'default' => '2:00 PM'],
                'check_out_time'                 => ['label' => 'Check-out by', 'type' => 'time12', 'default' => '11:00 AM'],
                'cancellation_notice_days'       => ['label' => 'Guest self-cancel notice (days before arrival, 0 = any time)', 'type' => 'int', 'min' => 0, 'max' => 60, 'default' => '0'],
                'booking_time_buffer_minutes'    => ['label' => 'Booking time buffer (minutes)', 'type' => 'int', 'min' => 0, 'max' => 720, 'default' => '60'],
                'booking_child_price_multiplier' => ['label' => 'Default child % for new room types', 'type' => 'int', 'min' => 0, 'max' => 100, 'default' => '50', 'mirror' => 'child_guest_price_multiplier', 'help' => 'Not the child price itself: that is set on each room type (and on a room where it differs) on the Rooms page. This % fills in a room type saved with its child % box left empty; changing it does not change room types that already have their own %.'],
            ],
            // Booking expiry (owner 2026-12-06): every hold timer per hotel in days + hours, and one switch that stops
            // every lapse. Read through rh_tentative_duration_hours(), rh_tentative_reminder_hours(), rh_pending_expiry_hours(),
            // rh_unpaid_release_hours(), rh_unpaid_reminder_hours() and rh_bookings_never_expire() (config/database.php).
            // Not copied by the Liwonde mirror: each hotel keeps its own.
            'Booking expiry' => [
                'bookings_never_expire'           => ['label' => 'Bookings never expire', 'type' => 'select', 'options' => ['0', '1'], 'labels' => ['0' => 'Off - bookings expire on the timers below', '1' => 'On - nothing expires'], 'default' => '0', 'activity' => 'bookings_never_expire_changed', 'help' => 'On: no booking lapses. Tentative holds and unpaid bookings stay until staff confirm or cancel them, and guests and staff see no expiry time, countdown or reminder. Acts at once, also on the holds and unpaid bookings open now. The timers below are kept for when you switch it off. Off: the timers below apply again, and open holds get a fresh hold period from that moment.'],
                'tentative_duration_hours'        => ['label' => 'Tentative hold lasts', 'type' => 'duration', 'min' => 1, 'max' => 720, 'default' => '48', 'tentative' => true, 'help' => 'How long a new tentative hold keeps the room before it lapses (1 hour to 30 days). Acts on new holds only: a hold made earlier keeps its own expiry time (use Extend on the Tentative bookings page).'],
                'tentative_reminder_hours'        => ['label' => 'Tentative hold reminder, sent this long before it lapses', 'type' => 'duration', 'min' => 1, 'max' => 168, 'default' => '24', 'tentative' => true, 'help' => 'When the guest gets the reminder email, counted back from the hold\'s expiry (1 hour to 7 days). Must be shorter than the hold. Acts at once on open holds that have not had their reminder yet.'],
                'pending_expiry_hours'            => ['label' => 'Unpaid pending bookings lapse after (since booked, 0 = never)', 'type' => 'duration', 'min' => 0, 'max' => 720, 'default' => '48', 'warn_lower' => 'pending', 'help' => 'An unpaid pending booking lapses this long after it was booked (or reactivated) and frees its room. 0 = never. Acts at once on the bookings open now: lowering it, or turning it on, expires older unpaid bookings on the next page load.'],
                'unpaid_confirmed_release_hours'  => ['label' => 'Confirmed bookings with no payment are released after (since booked, 0 = never)', 'type' => 'duration', 'min' => 0, 'max' => 2160, 'default' => '0', 'warn_lower' => 'release', 'help' => 'A confirmed booking with no payment at all is released this long after it was booked (up to 90 days). 0 = never (off). Acts at once on the bookings open now: lowering it, or turning it on, releases older unpaid bookings on the next automated run.'],
                'unpaid_confirmed_reminder_hours' => ['label' => 'Remind the guest to pay, this long before that release (0 = no reminder)', 'type' => 'duration', 'min' => 0, 'max' => 720, 'default' => '24', 'help' => 'How long before the release above the guest is reminded to pay. 0 = no reminder. Must be shorter than the release time. Only used while the release is on.'],
            ],
            'Payments & documents' => [
                'bank_name'                 => ['label' => 'Bank name', 'type' => 'text', 'max' => 100, 'default' => '', 'finance' => true, 'lock' => 'bank'],
                'bank_account_name'         => ['label' => 'Account name', 'type' => 'text', 'max' => 150, 'default' => '', 'finance' => true, 'lock' => 'bank'],
                'bank_account_number'       => ['label' => 'Account number', 'type' => 'account', 'max' => 50, 'default' => '', 'finance' => true, 'lock' => 'bank'],
                'bank_branch'               => ['label' => 'Branch', 'type' => 'text', 'max' => 100, 'default' => '', 'finance' => true, 'lock' => 'bank'],
                'payment_method_note'       => ['label' => 'Payment methods note', 'type' => 'text', 'max' => 255, 'default' => 'We accept cash payments only.', 'finance' => true],
                'payment_info'              => ['label' => 'Payment info in arrival reminders', 'type' => 'textarea', 'max' => 500, 'default' => 'Payment will be collected at the hotel reception upon check-in.', 'finance' => true],
                'invoice_terms'             => ['label' => 'Invoice terms', 'type' => 'textarea', 'max' => 1000, 'default' => '', 'finance' => true],
                'invoice_footer'            => ['label' => 'Invoice footer', 'type' => 'text', 'max' => 255, 'default' => '', 'finance' => true],
                'receipt_footer'            => ['label' => 'Receipt footer', 'type' => 'text', 'max' => 255, 'default' => '', 'finance' => true],
                'quotation_footer_text'     => ['label' => 'Quotation footer', 'type' => 'text', 'max' => 255, 'default' => '', 'finance' => true],
                'credit_note_expiry_months' => ['label' => 'Credit notes expire after (months, 0 = never)', 'type' => 'int', 'min' => 0, 'max' => 120, 'default' => '12', 'finance' => true],
                // Who receives the End of Day report (the Email button and the timed daily report email; owner 2026-11-13).
                'eod_report_recipients'     => ['label' => 'End-of-day report recipients (comma-separated emails)', 'type' => 'emails', 'default' => '', 'finance' => true, 'help' => 'Who gets the End of Day email (the Email button) and the daily report email the timer sends after each trading day. Empty = the staff copy email in Email server and sender.'],
                'eod_report_cc_emails'      => ['label' => 'End-of-day report CC (comma-separated emails)', 'type' => 'emails', 'default' => '', 'finance' => true, 'help' => 'What adding an address here does: it gets a copy (CC) of every End of Day email (the Email button) and of the daily report email the timer sends after each trading day. Staff only: these reports never go to guests. Kitchen, bar and coffee bar reports have their own copy list on Automated Emails.'],
                'eod_whatsapp_number'       => ['label' => 'End of Day WhatsApp number', 'type' => 'phone', 'max' => 30, 'default' => '', 'finance' => true, 'help' => 'Where the End of Day WhatsApp button sends the summary. Empty = the hotel WhatsApp number, else the main phone number.'],
            ],
            'Restaurant & stock' => [
                'restaurant_tagline'            => ['label' => 'Restaurant tagline', 'type' => 'text', 'max' => 100, 'default' => 'Fresh. Local. Inspired.'],
                'restaurant_receipt_footer'     => ['label' => 'Restaurant receipt footer', 'type' => 'text', 'max' => 160, 'default' => 'Thank you for dining with us!'],
                'restaurant_menu_pdf_url'       => ['label' => 'Menu PDF link (optional)', 'type' => 'url', 'default' => ''],
                'restaurant_service_charge_pct' => ['label' => 'Restaurant service charge (%)', 'type' => 'decimal', 'min' => 0, 'max' => 25, 'default' => '0', 'finance' => true, 'lock' => 'service_charge'],
                'stock_variance_alert_pct'      => ['label' => 'Stock count: alert at variance (%)', 'type' => 'decimal', 'min' => 0, 'max' => 100, 'default' => '2', 'help' => 'A counted shortage this size or bigger is shaded orange and counted as "over the alert level".'],
                'stock_variance_block_pct'      => ['label' => 'Stock count: needs approval above (%)', 'type' => 'decimal', 'min' => 0, 'max' => 100, 'default' => '10', 'help' => 'A shortage this size or bigger is shaded red and the count needs a second approver.'],
                'stock_variance_min_cost'       => ['label' => 'Stock count: ignore variances worth less than', 'type' => 'decimal', 'min' => 0, 'max' => 100000000, 'default' => '5000', 'help' => 'Small shortages below this value are never shaded or flagged.'],
                // Administrator-only (role 'admin'): hidden from everyone else and ignored if anyone else posts it.
                'stock_count_second_approver'   => ['label' => 'Stock count: a second person must approve', 'type' => 'select', 'options' => ['1', '0'], 'labels' => ['1' => 'On (recommended)', '0' => 'Off - whoever counts can approve'], 'default' => '1', 'admin_only' => true, 'activity' => 'stock_count_second_approver_changed', 'help' => 'On: an opening count, or a count with big shortages, must be approved by someone other than the person who counted it. Off: whoever counted can approve or reject their own count, so one person can count and approve and losses can be hidden. Only administrators see this setting.'],
                'stock_count_reminder_days'    => ['label' => 'Remind to count stock after (days, 0 = off)', 'type' => 'int', 'min' => 0, 'max' => 365, 'default' => '7', 'help' => 'Shows a notice on the Stock dashboard and Stock count pages when no count has been approved for this many days.'],
            ],
        ];
    }

    /** Is this user an active global admin (role 'admin')? Read from the database, not the session. */
    function rh_hotel_details_is_admin(int $userId): bool
    {
        global $pdo;
        try {
            $q = $pdo->prepare("SELECT role FROM admin_users WHERE id = ? AND is_active = 1");
            $q->execute([$userId]);
            return (string)$q->fetchColumn() === 'admin';
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Current value as the consumers see it (stored value, else the shared default). */
    function rh_hotel_details_value(string $key, array $spec): string
    {
        $v = getSetting($key, null);
        return ($v === null || $v === false) ? (string)$spec['default'] : (string)$v;
    }

    /**
     * The "save only what changed" spec (task 19): every field => its shared default. A map is compared by its embed
     * link (the form shows the link, the row stores the iframe built from it). The mirror key is never decided.
     * $canFinance / $isAdmin false: leave out the fields that person cannot change, so the page never carries their
     * names or hashed values (the save only decides fields the person may change).
     */
    function rh_hotel_details_base_spec(bool $canFinance = true, bool $isAdmin = true): array
    {
        $spec = [];
        foreach (rh_hotel_details_fields() as $fields) {
            foreach ($fields as $key => $f) {
                if ((!empty($f['finance']) && !$canFinance) || (!empty($f['admin_only']) && !$isAdmin)) {
                    continue;
                }
                $spec[$key] = $f['type'] === 'maps'
                    ? ['default' => (string)$f['default'], 'norm' => static function (string $v): string {
                        return preg_match('/src\s*=\s*"([^"]+)"/i', $v, $m) ? html_entity_decode($m[1]) : $v;
                    }]
                    : (string)$f['default'];
            }
        }
        return $spec;
    }

    /**
     * Validate one posted value. @return array{0:?string,1:?string} [normalised value, error]
     */
    function rh_hotel_details_clean(string $key, array $spec, string $raw): array
    {
        $raw = trim(str_replace("\0", '', $raw));
        $label = $spec['label'];
        $max = (int)($spec['max'] ?? 255);
        switch ($spec['type']) {
            case 'text':
            case 'textarea':
                $raw = $spec['type'] === 'text' ? preg_replace('/\s+/u', ' ', $raw) : preg_replace("/\r\n?/", "\n", $raw);
                return mb_strlen($raw) > $max ? [null, "$label: at most $max characters."] : [$raw, null];
            case 'int':
                if ($raw === '' || !preg_match('/^-?\d+$/', $raw) || (int)$raw < $spec['min'] || (int)$raw > $spec['max']) {
                    return [null, "$label: a whole number from {$spec['min']} to {$spec['max']}."];
                }
                return [(string)(int)$raw, null];
            case 'duration':
                // Stored in whole hours. The form posts days + hours (composed by rh_hotel_details_compose_durations); plain hours work too.
                if ($raw === '' || !preg_match('/^\d+$/', $raw) || (int)$raw < $spec['min'] || (int)$raw > $spec['max']) {
                    return [null, "$label: from " . rh_hotel_details_duration_text((int)$spec['min']) . ' to ' . rh_hotel_details_duration_text((int)$spec['max']) . '.'];
                }
                return [(string)(int)$raw, null];
            case 'decimal':
                $n = str_replace(',', '', $raw);
                if ($n === '' || !is_numeric($n) || (float)$n < $spec['min'] || (float)$n > $spec['max']) {
                    return [null, "$label: a number from {$spec['min']} to {$spec['max']}."];
                }
                return [rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.'), null];
            case 'select':
                return in_array($raw, $spec['options'], true) ? [$raw, null] : [null, "$label: choose one of the options."];
            case 'time12':
                // Strict shape first: DateTime would silently roll 25:99 over to the next day.
                if (!preg_match('/^(([01]?\d|2[0-3]):[0-5]\d|(1[0-2]|0?[1-9]):[0-5]\d ?[AaPp][Mm])$/', $raw)) {
                    return [null, "$label: a time such as 2:00 PM or 14:00."];
                }
                $t = DateTime::createFromFormat('!H:i', $raw) ?: DateTime::createFromFormat('!g:i A', strtoupper($raw)) ?: DateTime::createFromFormat('!g:iA', strtoupper(str_replace(' ', '', $raw)));
                return $t ? [$t->format('g:i A'), null] : [null, "$label: a time such as 2:00 PM or 14:00."];
            case 'phone':
                if ($raw === '') return ['', null];
                return (preg_match('/^\+?[0-9 ()-]{6,}$/', $raw) && strlen($raw) <= $max) ? [$raw, null] : [null, "$label: digits, spaces, ( ) - and a leading + only."];
            case 'account':
                if ($raw === '') return ['', null];
                return (preg_match('/^[A-Za-z0-9 -]{3,}$/', $raw) && strlen($raw) <= $max) ? [$raw, null] : [null, "$label: letters, digits, spaces and dashes only."];
            case 'email':
                if ($raw === '') return ['', null];
                return (filter_var($raw, FILTER_VALIDATE_EMAIL) && strlen($raw) <= 255) ? [strtolower($raw), null] : [null, "$label: not a valid email address."];
            case 'emails':
                $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;\s]+/', strtolower($raw))))));
                foreach ($list as $e) {
                    if (!filter_var($e, FILTER_VALIDATE_EMAIL)) return [null, "$label: '$e' is not a valid email address."];
                }
                $out = implode(',', $list);
                return strlen($out) > 1000 ? [null, "$label: too many addresses."] : [$out, null];
            case 'siteurl':
                if ($raw === '') return ['', null];
                if (!filter_var($raw, FILTER_VALIDATE_URL) || !preg_match('#^https?://[^/?\#]+(/[^?\#]*)?$#i', $raw) || strlen($raw) > 255) {
                    return [null, "$label: the full address of the site, e.g. https://www.yourhotel.com (no ? or #)."];
                }
                return [rtrim($raw, '/'), null]; // stored without a trailing slash; consumers append /admin/... or /booking.php
            case 'url':
                if ($raw === '') return ['', null];
                return (filter_var($raw, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $raw) && strlen($raw) <= 500) ? [$raw, null] : [null, "$label: must be a full http(s) link."];
            case 'maps':
                if ($raw === '') return ['', null];
                // Accept the embed link or the whole <iframe> code; keep only a Google Maps embed URL
                // and store an iframe we build ourselves (contact-us.php prints this value as HTML).
                $src = preg_match('/src\s*=\s*["\']([^"\']+)["\']/i', $raw, $m) ? html_entity_decode($m[1]) : $raw;
                $parts = parse_url($src);
                $okHost = isset($parts['host']) && preg_match('/(^|\.)google\.[a-z.]+$/i', $parts['host']);
                if (!$okHost || ($parts['scheme'] ?? '') !== 'https' || strpos($parts['path'] ?? '', '/maps/embed') !== 0 || strlen($src) > 2000) {
                    return [null, "$label: paste the link or iframe code from Google Maps > Share > Embed a map."];
                }
                return ['<iframe src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" width="100%" height="380" style="border:0;" allowfullscreen loading="lazy" referrerpolicy="no-referrer-when-downgrade" title="Map"></iframe>', null];
        }
        return [null, "$label: unsupported field."];
    }

    /** "2 days 4 hours" / "0 hours" for a whole number of hours (messages and the live total). */
    function rh_hotel_details_duration_text(int $hours): string
    {
        if ($hours <= 0) {
            return '0 hours';
        }
        $d = intdiv($hours, 24);
        $h = $hours % 24;
        $parts = [];
        if ($d > 0) {
            $parts[] = $d . ($d === 1 ? ' day' : ' days');
        }
        if ($h > 0) {
            $parts[] = $h . ($h === 1 ? ' hour' : ' hours');
        }
        return implode(' ', $parts);
    }

    /**
     * Duration fields post {key}__days + {key}__hours; fold them into {key} (whole hours) before anything reads the post.
     * A post that already carries {key} (plain hours, older forms and tests) is left as it is. A part that is not a
     * whole number makes {key} invalid on purpose, so the clean step refuses it by name.
     */
    function rh_hotel_details_compose_durations(array $post): array
    {
        foreach (rh_hotel_details_fields() as $fields) {
            foreach ($fields as $key => $spec) {
                if ($spec['type'] !== 'duration' || array_key_exists($key, $post)) {
                    continue;
                }
                $hasD = array_key_exists($key . '__days', $post);
                $hasH = array_key_exists($key . '__hours', $post);
                if (!$hasD && !$hasH) {
                    continue;
                }
                $d = trim((string)($post[$key . '__days'] ?? ''));
                $h = trim((string)($post[$key . '__hours'] ?? ''));
                if ($d === '' && $h === '') {
                    $post[$key] = '';
                } elseif (($d !== '' && !preg_match('/^\d{1,4}$/', $d)) || ($h !== '' && !preg_match('/^\d{1,5}$/', $h))) {
                    $post[$key] = 'x';
                } else {
                    $post[$key] = (string)((int)$d * 24 + (int)$h);
                    // Untouched (the total the form showed came back): not posted at all, so a stored blank or
                    // out-of-range value is never rewritten by a save of other fields.
                    if (array_key_exists($key . '__shown', $post) && $post[$key] === trim((string)$post[$key . '__shown'])) {
                        unset($post[$key]);
                    }
                }
            }
        }
        return $post;
    }

    /**
     * The timer pairs must make sense together (owner 2026-12-06): the tentative reminder shorter than the hold, the pay
     * reminder shorter than the release. Checked only when this save changes one of the pair, so a save of other fields
     * is never refused for values already stored. @param array<string,string> $posted cleaned values
     * @return string '' = fine, else the refusal (nothing is saved)
     */
    function rh_hotel_details_expiry_crosscheck(array $posted): string
    {
        $all = [];
        foreach (rh_hotel_details_fields() as $fields) {
            $all += $fields;
        }
        $cur = static function (string $k) use ($all): int {
            return (int)rh_hotel_details_value($k, $all[$k]);
        };
        $changed = static function (string $k) use ($posted, $cur): bool {
            return array_key_exists($k, $posted) && (int)$posted[$k] !== $cur($k);
        };
        $val = static function (string $k) use ($posted, $cur): int {
            return array_key_exists($k, $posted) ? (int)$posted[$k] : $cur($k);
        };
        if ($changed('tentative_duration_hours') || $changed('tentative_reminder_hours')) {
            $hold = $val('tentative_duration_hours');
            $rem = $val('tentative_reminder_hours');
            if ($rem >= $hold) {
                return 'The tentative hold reminder (' . rh_hotel_details_duration_text($rem) . ') must be shorter than the hold itself ('
                    . rh_hotel_details_duration_text($hold) . '), or the guest is reminded before the hold even starts. Nothing was saved.';
            }
        }
        if ($changed('unpaid_confirmed_release_hours') || $changed('unpaid_confirmed_reminder_hours')) {
            $rel = $val('unpaid_confirmed_release_hours');
            $rem = $val('unpaid_confirmed_reminder_hours');
            if ($rel > 0 && $rem >= $rel) {
                return 'The reminder to pay (' . rh_hotel_details_duration_text($rem) . ' before the release) must be shorter than the release time ('
                    . rh_hotel_details_duration_text($rel) . '). Set a shorter reminder, or 0 for none. Nothing was saved.';
            }
        }
        return '';
    }

    /**
     * Handle the form post. @return array{0:string,1:string} [message, error]
     */
    function rh_hotel_details_save(array $post, array $user): array
    {
        $post = rh_hotel_details_compose_durations($post); // days + hours -> whole hours, before the lock and clean loops
        $uid = (int)($user['id'] ?? 0);
        $canFinance = hasPermission($uid, 'finance_settings');
        $isAdmin = rh_hotel_details_is_admin($uid);
        // High-value fields ('lock' => group, owner 2026-11-25): posted at all (changed or not) without an unlock
        // token for that group = the whole save is refused, before anything is read. The screen keeps them in a
        // disabled fieldset until unlocked, so a normal save of the other fields never posts them.
        require_once __DIR__ . '/../../includes/settings-lock.php';
        $lockedPosted = [];
        foreach (rh_hotel_details_fields() as $fields) {
            foreach ($fields as $key => $spec) {
                if (!empty($spec['lock']) && array_key_exists($key, $post) && (empty($spec['finance']) || $canFinance)) {
                    $lockedPosted[(string)$spec['lock']] = true;
                }
            }
        }
        foreach (array_keys($lockedPosted) as $lockGroup) {
            if (!rh_settings_lock_is_open($lockGroup, $uid)) {
                return ['', rh_settings_lock_refusal($lockGroup)];
            }
        }
        $errors = [];
        $posted = [];
        $rawPosted = [];
        $specs = [];
        foreach (rh_hotel_details_fields() as $fields) {
            foreach ($fields as $key => $spec) {
                if (!array_key_exists($key, $post) || (!empty($spec['finance']) && !$canFinance)) {
                    continue; // finance fields are read-only without finance_settings
                }
                if (!empty($spec['admin_only']) && !$isAdmin) {
                    continue; // administrator-only settings: ignored for everyone else
                }
                [$val, $err] = rh_hotel_details_clean($key, $spec, (string)$post[$key]);
                if ($err !== null) {
                    $errors[] = $err;
                    continue;
                }
                $posted[$key] = $val;
                $rawPosted[$key] = (string)$post[$key];
                $specs[$key] = $spec;
            }
        }
        if ($errors) {
            return ['', implode(' ', $errors) . ' Nothing was saved.']; // unlock kept: fix the value and save again
        }
        $crossErr = rh_hotel_details_expiry_crosscheck($posted);
        if ($crossErr !== '') {
            return ['', $crossErr];
        }
        // Save only what this person changed (task 19): each field is decided against the copy the page was opened
        // with; a field someone else changed meanwhile is refused by name, the rest is saved.
        if (!$posted) {
            return ['No changes to save.', '']; // nothing this person may change was posted
        }
        global $pdo;
        require_once __DIR__ . '/../../includes/settings-save-changed.php';
        $base = rh_settings_base_parse($post['_settings_base'] ?? null);
        if ($base === null) {
            return ['', rh_settings_base_reload_message()]; // unlock kept: nothing was saved
        }
        $own = !$pdo->inTransaction();
        $changes = [];
        $conflicts = [];
        try {
            if ($own) {
                $pdo->beginTransaction();
            }
            $labels = [];
            foreach ($specs as $key => $spec) {
                $labels[$key] = (string)$spec['label'];
            }
            $d = rh_settings_base_decide_all($pdo, $base, $posted, rh_hotel_details_base_spec(), $rawPosted, ['labels' => $labels]);
            if ($d['error'] !== '') {
                if ($own) {
                    $pdo->rollBack();
                }
                return ['', $d['error']];
            }
            foreach ($d['write'] as $key => $new) {
                $changes[$key] = [(string)$d['decisions'][$key]['current'], (string)$new, $specs[$key]];
            }
            $conflicts = $d['conflicts'];
            foreach ($changes as $key => [$old, $new, $spec]) {
                if (updateSetting($key, $new) === false) {
                    throw new RuntimeException('Could not save ' . $key);
                }
                if (!empty($spec['mirror'])) {
                    updateSetting($spec['mirror'], $new); // read under both names by older code
                }
            }
            if (function_exists('rh_expiry_cache_reset')) {
                rh_expiry_cache_reset(); // the readers below see this save's values (new hold length included)
            }
            if (isset($changes['bookings_never_expire']) && function_exists('rh_hold_times_apply_switch')) {
                // Same transaction: On clears the expiry time of every open hold (nothing lapses, the room stays held);
                // Off gives each open hold a fresh hold period from now. Audited per booking.
                $neOn = $changes['bookings_never_expire'][1] === '1';
                rh_hold_times_apply_switch($pdo, $neOn, 'Bookings never expire switched ' . ($neOn ? 'on' : 'off') . ' by ' . (string)($user['username'] ?? ('user #' . $uid)));
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (function_exists('rh_expiry_cache_reset')) {
                rh_expiry_cache_reset();
            }
            error_log('hotel details save: ' . $ex->getMessage());
            return ['', 'The settings could not be saved. Nothing was saved.'];
        }
        foreach (array_keys($lockedPosted) as $lockGroup) {
            rh_settings_lock_use($lockGroup); // used up: the card comes back locked
        }
        foreach ($changes as $key => [$old, $new, $spec]) {
            if (!empty($spec['activity']) && function_exists('logActivity')) {
                $lbl = $spec['labels'] ?? [];
                logActivity($uid, (string)$spec['activity'], $spec['label'] . ' changed from "' . ($lbl[$old] ?? $old) . '" to "' . ($lbl[$new] ?? $new) . '" by ' . (string)($user['username'] ?? ('user #' . $uid)));
            }
        }
        if ($changes && function_exists('rh_log_event')) {
            $mask = static fn(string $k, string $v): string => ($k === 'bank_account_number' && strlen($v) > 4)
                ? str_repeat('*', strlen($v) - 4) . substr($v, -4) : mb_substr($v, 0, 120);
            $logged = [];
            foreach ($changes as $k => [$old, $new]) {
                $logged[$k] = ['from' => $mask($k, $old), 'to' => $mask($k, $new)];
            }
            rh_log_event('admin/booking-settings', 'info', 'Hotel details & policies changed', [
                'user' => $user['username'] ?? '', 'user_id' => $uid, 'changes' => $logged,
            ]);
        }
        if ($conflicts) {
            return ['', implode(' ', $conflicts) . ($changes ? ' Your other changes were saved (' . count($changes) . ' setting(s)).' : '')];
        }
        return [$changes ? count($changes) . ' setting(s) saved.' : 'No changes to save.', ''];
    }

    /** Render the card. */
    function rh_hotel_details_render(array $user, string $csrf): void
    {
        $canFinance = hasPermission((int)($user['id'] ?? 0), 'finance_settings');
        $isAdmin = rh_hotel_details_is_admin((int)($user['id'] ?? 0));
        $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        // Group + search words for the Hotel Settings filter; keep in step with $bsCards in booking-settings.php and admin/api/global-search.php.
        echo '<div class="rh-panel settings-card" id="hotel-details" data-bs-group="web" data-bs-keywords="Hotel details &amp; policies hotel name address phone check-in check-out time bank details policy vat booking expiry expire expired hold lapse tentative never expire timer reminder unpaid release"><div class="rh-panel__head"><h2 class="rh-panel__title">Hotel details &amp; policies</h2></div>';
        echo '<form method="POST" action="booking-settings.php#hotel-details">';
        echo '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '"><input type="hidden" name="save_hotel_details" value="1">';
        global $pdo;
        require_once __DIR__ . '/../../includes/settings-save-changed.php';
        echo rh_settings_base_field($pdo, rh_hotel_details_base_spec($canFinance, $isAdmin)); // save only what changed (task 19)
        $uid = (int)($user['id'] ?? 0);
        require_once __DIR__ . '/../../includes/settings-lock.php';
        // One plain line under each sub-heading (owner 2026-11-25: sections properly labelled).
        $intros = [
            'Hotel identity & contact' => 'Web address, postal address, phone numbers and the map shown on the website and documents.',
            'Stay policies'            => 'Check-in and check-out times, the booking time buffer, the guest self-cancel notice and the default child % for new room types.',
            'Booking expiry'           => 'How long tentative holds and unpaid bookings are kept before they lapse, set for this hotel in days and hours. Or switch expiry off so no booking ever lapses.',
            'Payments & documents'     => 'Bank details printed on invoices, payment notes and footers, and who gets the End of Day report.',
            'Restaurant & stock'       => 'Restaurant receipt wording, the service charge and the stock count alert levels.',
        ];
        $sub = 0;
        // Booking expiry: the switch hides the timers (values kept); the tentative timers say when tentative holds are off.
        $neOn = (string)getSetting('bookings_never_expire', '0') === '1';
        $tentOff = (string)getSetting('tentative_bookings_enabled', '1') === '0';
        foreach (rh_hotel_details_fields() as $group => $fields) {
            // Booking expiry keeps a stable anchor (#booking-expiry, linked from other screens); the others keep hd-sub-N.
            $secId = $group === 'Booking expiry' ? 'booking-expiry' : 'hd-sub-' . (++$sub);
            echo '<section class="bs-sub" id="' . $secId . '"><h3 class="bs-sub__title">' . $e($group) . '</h3>';
            echo '<div class="bs-sub__body" id="' . $secId . '-body">';
            if (isset($intros[$group])) {
                echo '<p class="bs-sub__intro">' . $e($intros[$group]) . '</p>';
            }
            if ($group === 'Booking expiry') {
                echo '<p class="help-text" data-expiry-on-note' . ($neOn ? '' : ' style="display:none"') . '><i class="fas fa-circle-info"></i> Bookings never expire is on, so the hold timers are hidden. Their values are kept for when you switch it off.</p>';
            }
            if ($group === 'Payments & documents' && !$canFinance) {
                echo '<p class="help-text"><i class="fas fa-lock"></i> Only users with the "Change VAT &amp; refund settings" permission can change these.</p>';
            }
            echo '<div class="bs-field-grid">';
            $openLock = '';
            foreach ($fields as $key => $spec) {
                if (!empty($spec['admin_only']) && !$isAdmin) {
                    continue; // only administrators see this setting
                }
                // High-value fields sit in their own disabled fieldset until unlocked with the password (owner 2026-11-25).
                $lock = (string)($spec['lock'] ?? '');
                if ($lock !== $openLock) {
                    if ($openLock !== '') {
                        echo '</div></fieldset><div class="bs-field-grid">';
                    }
                    if ($lock !== '') {
                        $fsId = 'hd-lock-' . $lock;
                        $mayChange = empty($spec['finance']) || $canFinance;
                        $isOpen = $mayChange && rh_settings_lock_is_open($lock, $uid);
                        echo '</div>' . rh_settings_lock_bar($lock, $fsId, $mayChange, $uid);
                        echo '<fieldset class="rh-lock" id="' . $e($fsId) . '" data-lock-group="' . $e($lock) . '"' . ($isOpen ? '' : ' disabled') . '>';
                        echo '<legend class="rh-lock__legend">' . $e(ucfirst(rh_settings_lock_groups()[$lock] ?? $lock)) . '</legend>';
                        echo '<div class="bs-field-grid">';
                    }
                    $openLock = $lock;
                }
                $id = 'hd_' . $key;
                $val = rh_hotel_details_value($key, $spec);
                if ($spec['type'] === 'maps' && preg_match('/src="([^"]+)"/', $val, $m)) {
                    $val = html_entity_decode($m[1]);
                }
                $dis = (!empty($spec['finance']) && !$canFinance) ? ' disabled' : '';
                $wide = in_array($spec['type'], ['textarea', 'maps'], true) ? ' data-wide="1"' : '';
                if ($spec['type'] === 'duration') {
                    // Days + hours, stored as whole hours. Shows the value the system uses now (a blank or out-of-range
                    // stored value reads as its clamped default); __shown lets the save skip a field nobody touched.
                    $eff = rh_expiry_hours_value(getSetting($key, null), (int)$spec['default'], (int)$spec['min'], (int)$spec['max']);
                    $warn = (string)($spec['warn_lower'] ?? '');
                    echo '<div class="form-group" data-expiry-timer data-dur="' . $e($key) . '" data-initial="' . $eff . '"' . ($warn !== '' ? ' data-warn="' . $e($warn) . '"' : '') . ($neOn ? ' style="display:none"' : '') . '>';
                    echo '<label for="' . $id . '__days">' . $e($spec['label']) . '</label>';
                    echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';
                    echo '<input type="number" id="' . $id . '__days" name="' . $key . '__days" min="0" max="' . intdiv((int)$spec['max'], 24) . '" step="1" inputmode="numeric" value="' . intdiv($eff, 24) . '" style="width:6em;" aria-label="' . $e($spec['label'] . ': days') . '"' . $dis . '><span>days</span>';
                    echo '<input type="number" id="' . $id . '__hours" name="' . $key . '__hours" min="0" max="23" step="1" inputmode="numeric" value="' . ($eff % 24) . '" style="width:6em;" aria-label="' . $e($spec['label'] . ': hours') . '"' . $dis . '><span>hours</span>';
                    echo '<input type="hidden" name="' . $key . '__shown" value="' . $eff . '">';
                    echo '</div>';
                    // One wrapper for every help line: the field grid gives each field 3 rows (label, inputs, help).
                    echo '<div>';
                    echo '<small class="help-text" data-dur-total aria-live="polite" style="display:block">= ' . $eff . ($eff === 1 ? ' hour' : ' hours') . '</small>';
                    if (!empty($spec['help'])) {
                        echo '<small class="help-text" style="display:block">' . $e($spec['help']) . '</small>';
                    }
                    if (!empty($spec['tentative']) && $tentOff) {
                        echo '<small class="help-text" style="display:block"><i class="fas fa-toggle-off"></i> Tentative holds are switched off (<a href="#tentative">Tentative card</a>), so this is only used once they are switched back on.</small>';
                    }
                    echo '</div>';
                    echo '</div>';
                    continue;
                }
                echo '<div class="form-group"' . $wide . '><label for="' . $id . '">' . $e($spec['label']) . '</label>';
                if ($spec['type'] === 'textarea') {
                    echo '<textarea id="' . $id . '" name="' . $key . '" rows="3" maxlength="' . (int)$spec['max'] . '"' . $dis . '>' . $e($val) . '</textarea>';
                } elseif ($spec['type'] === 'select') {
                    echo '<select id="' . $id . '" name="' . $key . '" data-initial="' . $e($val) . '"' . $dis . '>';
                    foreach ($spec['options'] as $o) {
                        echo '<option value="' . $e($o) . '"' . ($o === $val ? ' selected' : '') . '>' . $e($spec['labels'][$o] ?? $o) . '</option>';
                    }
                    echo '</select>';
                } else {
                    $type = ['int' => 'number', 'decimal' => 'number', 'email' => 'email', 'url' => 'url', 'siteurl' => 'url'][$spec['type']] ?? 'text';
                    $attrs = '';
                    if (in_array($spec['type'], ['int', 'decimal'], true)) {
                        $attrs = ' min="' . $spec['min'] . '" max="' . $spec['max'] . '" step="' . ($spec['type'] === 'int' ? '1' : '0.01') . '"';
                    } elseif (isset($spec['max'])) {
                        $attrs = ' maxlength="' . (int)$spec['max'] . '"';
                    }
                    if ($spec['type'] === 'time12') {
                        $attrs .= ' placeholder="2:00 PM"';
                    }
                    echo '<input type="' . $type . '" id="' . $id . '" name="' . $key . '" value="' . $e($val) . '"' . $attrs . $dis . '>';
                }
                if (!empty($spec['help'])) {
                    echo '<small class="help-text">' . $e($spec['help']) . '</small>';
                }
                echo '</div>';
            }
            echo $openLock !== '' ? '</div></fieldset>' : '</div>';
            echo '</div></section>';
        }
        echo '<p class="help-text">Time zone: <strong>' . $e(date_default_timezone_get()) . '</strong> (set per installation with HOTEL_TIMEZONE in .env).</p>';
        echo '<button type="submit" class="btn-submit"><i class="fas fa-save"></i> Save hotel details</button></form></div>';
        // Booking expiry: live "= N hours" total, the switch hides the timers, and a confirm before a save that makes
        // open bookings lapse (a timer lowered or turned on, the switch turned off) or stops all expiry (switch on).
        echo <<<'HDJS'
<script>
(function () {
    var card = document.getElementById('hotel-details');
    var form = card ? card.querySelector('form') : null;
    if (!form || form.dataset.expiryBound === '1') { return; }
    form.dataset.expiryBound = '1';
    var sw = form.querySelector('select[name="bookings_never_expire"]');
    function txt(h) {
        if (h <= 0) { return '0 hours'; }
        var d = Math.floor(h / 24), r = h % 24, p = [];
        if (d) { p.push(d + (d === 1 ? ' day' : ' days')); }
        if (r) { p.push(r + (r === 1 ? ' hour' : ' hours')); }
        return p.join(' ');
    }
    function total(box) {
        var d = box.querySelector('input[name$="__days"]'), h = box.querySelector('input[name$="__hours"]');
        var dv = d ? d.value.trim() : '', hv = h ? h.value.trim() : '';
        if (dv === '' && hv === '') { return null; }
        if (!/^\d*$/.test(dv) || !/^\d*$/.test(hv)) { return null; }
        return (parseInt(dv || '0', 10) * 24) + parseInt(hv || '0', 10);
    }
    function paint(box) {
        var out = box.querySelector('[data-dur-total]');
        if (!out) { return; }
        var t = total(box);
        out.textContent = t === null ? 'Enter days and/or hours' : '= ' + t + (t === 1 ? ' hour' : ' hours') + (t >= 24 ? ' (' + txt(t) + ')' : '');
    }
    Array.prototype.forEach.call(form.querySelectorAll('[data-dur]'), function (box) {
        paint(box);
        box.addEventListener('input', function () { paint(box); });
    });
    function showTimers() {
        var on = !!sw && sw.value === '1';
        Array.prototype.forEach.call(form.querySelectorAll('[data-expiry-timer]'), function (el) { el.style.display = on ? 'none' : ''; });
        var note = form.querySelector('[data-expiry-on-note]');
        if (note) { note.style.display = on ? '' : 'none'; }
    }
    if (sw) { sw.addEventListener('change', showTimers); }
    function warnings() {
        var swInit = sw ? sw.getAttribute('data-initial') : '0', swNow = sw ? sw.value : '0', msgs = [];
        if (swInit !== '1' && swNow === '1') {
            return ['Bookings will no longer expire, including the holds and unpaid bookings open now.'];
        }
        if (swNow === '1') { return msgs; }
        var reopen = swInit === '1' && swNow === '0';
        if (reopen) { msgs.push('Bookings will expire again on these timers, and open tentative holds get a fresh hold period from now.'); }
        Array.prototype.forEach.call(form.querySelectorAll('[data-dur][data-warn]'), function (box) {
            var now = total(box);
            if (now === null || now <= 0) { return; }
            var init = parseInt(box.getAttribute('data-initial'), 10) || 0;
            if (!(reopen || init <= 0 || now < init)) { return; }
            msgs.push(box.getAttribute('data-warn') === 'release'
                ? 'Confirmed bookings with no payment already older than ' + txt(now) + ' will be released on the next automated run.'
                : 'Unpaid bookings already older than ' + txt(now) + ' will expire on the next page load.');
        });
        return msgs;
    }
    form.addEventListener('submit', function (e) {
        if (form.dataset.expiryOk === '1') { delete form.dataset.expiryOk; return; }
        var msgs = warnings();
        if (!msgs.length) { return; }
        e.preventDefault();
        var sub = e.submitter && e.submitter.form === form ? e.submitter : null;
        var msg = msgs.join(' ') + ' Continue?';
        function go(ok) {
            if (!ok) { return; }
            form.dataset.expiryOk = '1';
            if (form.requestSubmit) { if (sub) { form.requestSubmit(sub); } else { form.requestSubmit(); } } else { form.submit(); }
        }
        if (window.AdminConfirm && window.AdminConfirm.request) {
            window.AdminConfirm.request({ title: 'Booking expiry', message: msg, confirmText: 'Continue', cancelText: 'Cancel', tone: 'warning', icon: 'fa-hourglass-half' }).then(go);
        } else {
            go(window.confirm(msg));
        }
    });
    showTimers();
})();
</script>
HDJS;
    }
}
