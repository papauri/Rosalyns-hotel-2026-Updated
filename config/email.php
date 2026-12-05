<?php

/**
 * Database-Driven Email Configuration for any hotel
 * All settings stored in database - no hardcoded files
 */

// Require base URL configuration first (needed for absolute logo URLs)
require_once __DIR__ . '/base-url.php';

// Require database connection for settings
require_once __DIR__ . '/database.php';

// Shared document theme + PDF kit (brand tokens, rh_pdf_* helpers)
require_once __DIR__ . '/document-theme.php';
require_once __DIR__ . '/../includes/conference-pricing.php';
// Room package wording (rh_pkg_label): "MWK 50,000 per night × 2 nights"
require_once __DIR__ . '/../includes/pricing.php';
// Email identity: From = SMTP mailbox, Reply-To/contact = hotel address, hidden copies, alert recipients
require_once __DIR__ . '/../includes/email-identity.php';
// Email send log (System Logs > Emails sent, booking History): who sent what, when, to whom
require_once __DIR__ . '/../includes/email-send-log.php';
// Test platform guard: on the test hotel every email goes only to the test recipient (security 2026-11-14)
require_once __DIR__ . '/../includes/test-platform-mail.php';
require_once __DIR__ . '/../includes/group-room-list.php'; // rh_grl_*: the rooms of a group in every group email (Bundle B)

// WhatsApp notification functions
if (file_exists(__DIR__ . '/../includes/whatsapp-functions.php')) {
    require_once __DIR__ . '/../includes/whatsapp-functions.php';
}

// Load PHPMailer
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Load PHPMailer from local directory
if (file_exists(__DIR__ . '/../PHPMailer/src/PHPMailer.php')) {
    require_once __DIR__ . '/../PHPMailer/src/PHPMailer.php';
    require_once __DIR__ . '/../PHPMailer/src/SMTP.php';
    require_once __DIR__ . '/../PHPMailer/src/Exception.php';
} elseif (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    // Fallback to Composer autoloader
    require_once __DIR__ . '/../vendor/autoload.php';
}

// The mail functions below read these settings with `global`. This file is sometimes loaded
// for the first time from inside a function (the automated-email scheduler, reminder libraries),
// where plain assignments would stay local and every send would fail with an empty From
// ("Invalid address: (From)"). Declaring them global first makes both cases work; at file
// scope the declaration changes nothing.
global $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url,
    $smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_secure, $smtp_timeout, $smtp_debug,
    $email_bcc_admin, $email_development_mode, $email_log_enabled, $email_preview_enabled, $development_mode;

// Get email settings from database - NO HARCODED DEFAULTS
$email_from_name = getEmailSetting('email_from_name', '');
// The address guests see as Reply-To and as the printed contact email: Email Settings
// "Reply-to and contact email", else the Hotel Details main email, never the sending mailbox.
$email_from_email = rh_guest_contact_email();
$email_admin_email = getEmailSetting('email_admin_email', '');
$email_site_name = getSetting('site_name', '');
$email_site_url = getSetting('site_url', '');

// SMTP Configuration - From database only
$smtp_host = getEmailSetting('smtp_host', '');
$smtp_port = (int)getEmailSetting('smtp_port', 0);
$smtp_username = getEmailSetting('smtp_username', '');
$smtp_password = getEmailSetting('smtp_password', '');
$smtp_secure = getEmailSetting('smtp_secure', '');
$smtp_timeout = (int)getEmailSetting('smtp_timeout', 30);
$smtp_debug = (int)getEmailSetting('smtp_debug', 0);

// Email settings
$email_bcc_admin = (bool)getEmailSetting('email_bcc_admin', 0);
$email_development_mode = (bool)getEmailSetting('email_development_mode', 0);
$email_log_enabled = (bool)getEmailSetting('email_log_enabled', 0);
$email_preview_enabled = (bool)getEmailSetting('email_preview_enabled', 0);

// Check if we're on localhost
// Host header is client-supplied: match the whole host name (port stripped), not a substring,
// so "localhost.example.com" / "x.localdomain.com" never count as local.
$rh_host_only = isset($_SERVER['HTTP_HOST']) ? strtolower(preg_replace('/:\d+$/', '', (string)$_SERVER['HTTP_HOST'])) : '';
$is_localhost = $rh_host_only !== '' && (
    $rh_host_only === 'localhost' ||
    $rh_host_only === '127.0.0.1' ||
    $rh_host_only === '[::1]' ||
    substr($rh_host_only, -6) === '.local' ||
    substr($rh_host_only, -10) === '.localhost'
);

// Development mode: show previews on localhost unless explicitly disabled
$development_mode = $is_localhost && $email_development_mode;

/**
 * Automated-send policy hook (includes/auto-scheduler.php).
 *
 * Only acts while the scheduler / a test run has set $GLOBALS['rh_automated_ctx']
 * (['redirect' => string, 'bcc' => bool]); manual admin and guest-triggered emails
 * are never touched. A non-empty 'redirect' sends EVERYTHING to that address instead
 * (subject prefixed [TEST], no BCC) so the full pipeline can be proven without
 * contacting a real guest. Otherwise 'bcc' decides whether the hotel is BCC'd.
 */
function rh_automated_email_adjust(string &$to, string &$subject, bool &$bccAdmin): void
{
    unset($GLOBALS['rh_tp_redirected_from']);
    $ctx = $GLOBALS['rh_automated_ctx'] ?? null;
    if (!is_array($ctx)) {
        return;
    }
    $redirect = trim((string)($ctx['redirect'] ?? ''));
    if ($redirect !== '' && !filter_var($redirect, FILTER_VALIDATE_EMAIL)) {
        // Test mode is on but the test address is unusable: fail closed (an empty recipient is
        // rejected by the mailer) instead of falling through to the real guest.
        $to = '';
        $bccAdmin = false;
        return;
    }
    if ($redirect !== '') {
        if (function_exists('rh_test_platform_active') && rh_test_platform_active()) {
            $GLOBALS['rh_tp_redirected_from'] = [$to]; // listed as the original To in the test-platform notice
        }
        $to = $redirect;
        if (strpos($subject, '[TEST]') !== 0) {
            $subject = '[TEST] ' . $subject;
        }
        $bccAdmin = false;
        return;
    }
    $bccAdmin = !empty($ctx['bcc']);
}

/**
 * Visible copies (CC) on a guest reminder the scheduler sends (owner 2026-11-25). A guest-reminder job puts the
 * "Copy (CC) on guest reminders" list in $GLOBALS['rh_automated_ctx']['cc'] (includes/auto-scheduler.php). Nothing
 * outside the scheduler, nothing while the test recipient redirect is set (test mode and "Send test to me"), never
 * the To address, valid addresses only, each once. An address that is also the hotel's hidden copy gets the CC only:
 * the hidden-copy helpers skip addresses already on the message.
 *
 * @return string[]
 */
function rh_automated_email_cc(string $to): array
{
    $ctx = $GLOBALS['rh_automated_ctx'] ?? null;
    if (!is_array($ctx) || trim((string)($ctx['redirect'] ?? '')) !== '') {
        return [];
    }
    $seen = [strtolower(trim($to)) => true];
    $out = [];
    foreach ((array)($ctx['cc'] ?? []) as $addr) {
        $addr = trim((string)$addr);
        if ($addr === '' || !filter_var($addr, FILTER_VALIDATE_EMAIL) || isset($seen[strtolower($addr)])) {
            continue;
        }
        $seen[strtolower($addr)] = true;
        $out[] = $addr;
    }
    return $out;
}

/**
 * Send email using PHPMailer
 *
 * @param string $to Recipient email
 * @param string $toName Recipient name
 * @param string $subject Email subject
 * @param string $htmlBody HTML email body
 * @param string $textBody Plain text body (optional)
 * @return array Result array with success status and message
 */
function sendEmail(string $to, ?string $toName, string $subject, string $htmlBody, string $textBody = '')
{
    global $email_from_name, $email_from_email, $email_admin_email, $email_site_name;
    global $smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_secure, $smtp_timeout, $smtp_debug;
    global $email_bcc_admin, $development_mode, $email_log_enabled, $email_preview_enabled;

    $subject = rh_email_plain($subject); // a subject is plain text: no entities from an edited template, no header break

    // Automated (scheduler) sends: optional test-recipient redirect + BCC policy.
    $bccAdmin = (bool)$email_bcc_admin;
    rh_automated_email_adjust($to, $subject, $bccAdmin);

    // If in development mode and no password or preview enabled, show preview
    if ($development_mode && (empty($smtp_password) || $email_preview_enabled)) {
        return createEmailPreview($to, $toName, $subject, $htmlBody, $textBody);
    }

    // 1 initial attempt + 2 retries for transient SMTP failures. A caller that is answering a
    // person (e.g. the staff invitation) sets $GLOBALS['rh_email_fast_fail'] to try only once so a
    // dead SMTP host cannot run the page past the web server's time limit (3 x timeout + pauses).
    $maxAttempts = empty($GLOBALS['rh_email_fast_fail']) ? 3 : 1;
    $lastException = null;
    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        try {
            // Create PHPMailer instance
            $mail = new PHPMailer(true);

            $smtpSecureNormalized = strtolower(trim((string)$smtp_secure));
            if ($smtpSecureNormalized === '' && (int)$smtp_port === 587) {
                $smtpSecureNormalized = 'tls';
            } elseif ($smtpSecureNormalized === '' && (int)$smtp_port === 465) {
                $smtpSecureNormalized = 'ssl';
            }
            // Many SMTP relays require From to match authenticated mailbox.
            $fromAddress = $smtp_username;

            // Server settings
            $mail->isSMTP();
            $mail->Host = $smtp_host;
            $mail->SMTPAuth = true;
            $mail->Username = $smtp_username;
            $mail->Password = $smtp_password;
            if ($smtpSecureNormalized !== '') {
                $mail->SMTPSecure = $smtpSecureNormalized;
            }
            $mail->Port = $smtp_port;
            $mail->Timeout = $smtp_timeout;

            if ($smtp_debug > 0) {
                $mail->SMTPDebug = $smtp_debug;
            }

            // Recipients: From = SMTP mailbox, Reply-To = hotel contact (includes/email-identity.php)
            rh_mail_apply_identity($mail, (string)$fromAddress, (string)($email_from_name ?: $email_site_name));
            $mail->addAddress($to, $toName ?? '');
            // Guest reminders from the scheduler: the reminder copy list as visible copies (never on test sends)
            foreach (rh_automated_email_cc($to) as $ccAddr) {
                $mail->addCC($ccAddr);
            }

            // One hidden copy to the staff copy email when the switch is on (never when it is the To)
            rh_mail_add_staff_bcc($mail, $to, $bccAdmin);

            // Content — force UTF-8 so em-dashes (—), currency, and accented chars render correctly
            $mail->CharSet  = PHPMailer::CHARSET_UTF8;
            $mail->Encoding = PHPMailer::ENCODING_BASE64;
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = hotel_embed_logo_cid($mail, wrapEmailTemplate($htmlBody, $subject));
            $mail->AltBody = $textBody ?: rh_email_html_to_text($htmlBody);

            rh_test_platform_mail_apply($mail); // test platform: only the test recipient
            $mail->send();

            // Log email if enabled
            if ($email_log_enabled) {
                logEmail($to, $toName, $subject, 'sent');
            }
            rh_email_send_log_mail('sent', $mail, $subject, '', $to, $toName);

            return [
                'success' => true,
                'message' => 'Email sent successfully via SMTP'
            ];
        } catch (\Throwable $e) {
            // Any non-PHPMailer error (template build, logging, a TypeError) is a failed send,
            // never a fatal that aborts the caller after its data was already saved.
            if (!($e instanceof Exception)) {
                error_log('sendEmail error: ' . $e->getMessage());
                rh_email_send_log_mail('failed', $mail ?? null, $subject, $e->getMessage(), $to, $toName);
                return ['success' => false, 'message' => 'Failed to send email: ' . $e->getMessage()];
            }
            // PHPMailer exception: retry / report below.
            $lastException = $e;
            if ($attempt < $maxAttempts) {
                // Brief pause before retry to allow transient SMTP issues to resolve
                usleep(500000 * $attempt); // 0.5s, then 1s
                error_log("PHPMailer transient error (attempt {$attempt}/{$maxAttempts}): " . $e->getMessage() . " — retrying…");
                continue;
            }
            // All attempts exhausted
            error_log("PHPMailer Error (all {$maxAttempts} attempts failed): " . $e->getMessage());

            // Log error if enabled
            if ($email_log_enabled) {
                logEmail($to, $toName, $subject, 'failed', $e->getMessage());
            }
            if (!$development_mode) { // one send = one row: the preview below logs it as 'preview'
                rh_email_send_log_mail('failed', $mail ?? null, $subject, $e->getMessage(), $to, $toName);
            }

            // If development mode, show preview instead of failing
            if ($development_mode) {
                return createEmailPreview($to, $toName, $subject, $htmlBody, $textBody);
            }

            return [
                'success' => false,
                'message' => 'Failed to send email: ' . $e->getMessage()
            ];
        }
    }
    // Should not reach here, but satisfy static analysis
    return ['success' => false, 'message' => 'Unexpected error in sendEmail'];
}

/**
 * Send email with optional attachments using the shared SMTP configuration.
 *
 * Each attachment may include either:
 * - ['path' => '/abs/file.pdf', 'name' => 'file.pdf', 'mime' => 'application/pdf']
 * - ['content' => '<binary>', 'name' => 'file.pdf', 'mime' => 'application/pdf']
 */
function sendEmailWithAttachments(string $to, ?string $toName, string $subject, string $htmlBody, array $attachments = [], string $textBody = '', array $options = []): array
{
    global $email_from_name, $email_from_email, $email_admin_email, $email_site_name;
    global $smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_secure, $smtp_timeout, $smtp_debug;
    global $email_bcc_admin, $development_mode, $email_log_enabled, $email_preview_enabled;

    $subject = rh_email_plain($subject); // a subject is plain text: no entities from an edited template, no header break

    // Automated (scheduler) sends: optional test-recipient redirect + BCC policy.
    $bccAdmin = (bool)$email_bcc_admin;
    rh_automated_email_adjust($to, $subject, $bccAdmin);

    if ($development_mode && (empty($smtp_password) || $email_preview_enabled)) {
        $preview = createEmailPreview($to, $toName, $subject, $htmlBody, $textBody);
        if (!empty($preview['success'])) {
            $preview['attachment_names'] = array_values(array_filter(array_map(static function (array $attachment): string {
                return trim((string)($attachment['name'] ?? ''));
            }, $attachments)));
        }
        return $preview;
    }

    $maxAttempts = 3; // 1 initial attempt + 2 retries for transient SMTP failures
    $lastExceptionAttach = null;
    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        try {
            $mail = new PHPMailer(true);

            $smtpSecureNormalized = strtolower(trim((string)$smtp_secure));
            if ($smtpSecureNormalized === '' && (int)$smtp_port === 587) {
                $smtpSecureNormalized = 'tls';
            } elseif ($smtpSecureNormalized === '' && (int)$smtp_port === 465) {
                $smtpSecureNormalized = 'ssl';
            }
            $fromAddress = $smtp_username;

            $mail->isSMTP();
            $mail->Host = $smtp_host;
            $mail->SMTPAuth = true;
            $mail->Username = $smtp_username;
            $mail->Password = $smtp_password;
            if ($smtpSecureNormalized !== '') {
                $mail->SMTPSecure = $smtpSecureNormalized;
            }
            $mail->Port = $smtp_port;
            $mail->Timeout = $smtp_timeout;

            if ($smtp_debug > 0) {
                $mail->SMTPDebug = $smtp_debug;
            }

            rh_mail_apply_identity($mail, (string)$fromAddress, (string)($email_from_name ?: $email_site_name));
            $mail->addAddress($to, $toName ?? '');
            // Guest reminders from the scheduler: the reminder copy list as visible copies (never on test sends).
            // Added first, so an address also given as a hidden copy below is not copied twice.
            foreach (rh_automated_email_cc($to) as $ccAddr) {
                $mail->addCC($ccAddr);
            }
            // Copy addresses (receipts: invoice copies + "CC emails" from the payment form) are hidden
            // copies: the guest never sees the hotel's internal addresses.
            rh_mail_add_hidden_copies($mail, array_map('strval', (array)($options['cc'] ?? [])), $to);
            rh_mail_add_staff_bcc($mail, $to, $bccAdmin);

            foreach ($attachments as $attachment) {
                $attachmentName = trim((string)($attachment['name'] ?? 'attachment.bin'));
                $attachmentMime = trim((string)($attachment['mime'] ?? 'application/octet-stream'));
                $attachmentPath = trim((string)($attachment['path'] ?? ''));
                if ($attachmentPath !== '') {
                    $mail->addAttachment($attachmentPath, $attachmentName, PHPMailer::ENCODING_BASE64, $attachmentMime);
                    continue;
                }

                if (array_key_exists('content', $attachment)) {
                    $mail->addStringAttachment((string)$attachment['content'], $attachmentName, PHPMailer::ENCODING_BASE64, $attachmentMime);
                }
            }

            $mail->CharSet  = PHPMailer::CHARSET_UTF8;
            $mail->Encoding = PHPMailer::ENCODING_BASE64;
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = hotel_embed_logo_cid($mail, wrapEmailTemplate($htmlBody, $subject));
            $mail->AltBody = $textBody !== '' ? $textBody : rh_email_html_to_text($htmlBody);
            rh_test_platform_mail_apply($mail); // test platform: only the test recipient
            $mail->send();

            if ($email_log_enabled) {
                logEmail($to, $toName, $subject, 'sent', '', 'attachments=' . count($attachments));
            }
            rh_email_send_log_mail('sent', $mail, $subject, '', $to, $toName);

            return [
                'success' => true,
                'message' => 'Email sent successfully via SMTP',
            ];
        } catch (Exception $e) {
            $lastExceptionAttach = $e;
            if ($attempt < $maxAttempts) {
                usleep(500000 * $attempt);
                error_log("PHPMailer (attachments) transient error (attempt {$attempt}/{$maxAttempts}): " . $e->getMessage() . " — retrying…");
                continue;
            }
            error_log('PHPMailer Error (attachments, all ' . $maxAttempts . ' attempts failed): ' . $e->getMessage());

            if ($email_log_enabled) {
                logEmail($to, $toName, $subject, 'failed', $e->getMessage(), 'attachments=' . count($attachments));
            }
            if (!$development_mode) { // one send = one row: the preview below logs it as 'preview'
                rh_email_send_log_mail('failed', $mail ?? null, $subject, $e->getMessage(), $to, $toName);
            }

            if ($development_mode) {
                return createEmailPreview($to, $toName, $subject, $htmlBody, $textBody);
            }

            return [
                'success' => false,
                'message' => 'Failed to send email: ' . $e->getMessage(),
            ];
        }
    }
    return ['success' => false, 'message' => 'Unexpected error in sendEmailWithAttachments'];
}

/**
 * Send simple status update email for booking status changes.
 * Consolidated here so all email logic uses a single runtime file.
 */
function sendSimpleStatusUpdateEmail(array $booking, string $status)
{
    $emailCtx = rh_email_context(['kind' => 'booking_status_update'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_site_name, $email_from_email, $email_site_url;

    try {
        global $pdo;
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Room not found");
        }

        $statusMessages = [
            'checked-in' => [
                'subject' => 'Check-in Confirmed',
                'title' => 'Welcome! You are Checked In',
                'message' => 'You have been successfully checked in. We hope you enjoy your stay!',
                'color' => '#28a745'
            ],
            'confirmed' => [
                'subject' => 'Booking Status Updated',
                'title' => 'Booking Status: Confirmed',
                'message' => 'Your booking status has been updated to confirmed.',
                'color' => '#8B7355'
            ],
            'cancelled' => [
                'subject' => 'Booking Cancelled',
                'title' => 'Booking Cancelled',
                'message' => 'Your booking has been cancelled.',
                'color' => '#dc3545'
            ]
        ];

        if (!isset($statusMessages[$status])) {
            throw new Exception("Unknown status: $status");
        }

        $msg = $statusMessages[$status];

        $htmlBody = '
        <h1 style="color: ' . $msg['color'] . '; text-align: center;">' . htmlspecialchars($msg['title']) . '</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>' . $msg['message'] . '</p>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Status:</td><td style="padding:10px 0 10px 6px;color: ' . $msg['color'] . '; font-weight: bold; text-transform: uppercase;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . htmlspecialchars($status) . '</td></tr></table>
        </div>
        ' . rh_email_group_rooms_html($booking, false) . '

        <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        return sendEmail(
            $booking['guest_email'],
            $booking['guest_name'],
            $msg['subject'] . ' - ' . rh_email_plain($email_site_name) . ' [' . $booking['booking_reference'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Simple Status Update Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * After a staff check-in (owner 2026-11-12, "A tick box"): $send = true emails the guest the check-in confirmation
 * (sendSimpleStatusUpdateEmail, logged in Emails sent as booking_status_update); a failure is only error_logged and never
 * undoes the check-in. $send = false writes the History line "Check-in email not sent (staff choice)" instead.
 * Never throws. Returns true when the email went out.
 */
function rh_checkin_guest_email(PDO $pdo, int $bookingId, bool $send, ?int $userId = null, ?string $userName = null): bool
{
    try {
        $st = $pdo->prepare("SELECT b.*, r.name AS room_name FROM bookings b LEFT JOIN rooms r ON b.room_id = r.id WHERE b.id = ?");
        $st->execute([$bookingId]);
        $booking = $st->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            return false;
        }
        if (!$send) {
            if (!function_exists('logBookingEvent')) {
                require_once __DIR__ . '/../includes/booking-timeline.php';
            }
            logBookingEvent($bookingId, (string)$booking['booking_reference'], 'Check-in email not sent (staff choice)', 'email',
                'Staff unticked "Email the guest a check-in confirmation", so no check-in email went to the guest.',
                null, null, 'admin', $userId, $userName, ['email_type' => 'checkin_confirmation', 'sent' => false]);
            return false;
        }
        $res = sendSimpleStatusUpdateEmail($booking, 'checked-in');
        if (empty($res['success'])) {
            error_log('Check-in email failed for booking ' . $bookingId . ': ' . (string)($res['message'] ?? 'unknown'));
            return false;
        }
        return true;
    } catch (Throwable $e) {
        error_log('Check-in email step failed for booking ' . $bookingId . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Create email preview for development mode
 */
function createEmailPreview(string $to, ?string $toName, string $subject, string $htmlBody, string $textBody = '')
{
    global $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;
    global $email_log_enabled;

    // Log email if enabled
    if ($email_log_enabled) {
        logEmail($to, $toName, $subject, 'preview');
    }
    rh_email_send_log_write(['status' => 'preview', 'to' => $to, 'to_name' => (string)$toName, 'subject' => $subject]);

    // Create email preview file
    $previewDir = __DIR__ . '/../logs/email-previews';
    if (!file_exists($previewDir)) {
        mkdir($previewDir, 0755, true);
    }

    $previewFile = $previewDir . '/' . date('Y-m-d-His') . '-' . preg_replace('/[^a-z0-9]/i', '-', strtolower($subject)) . '.html';
    $previewContent = '<!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <title>Email Preview: ' . htmlspecialchars($subject) . '</title>
        <style>
            body { font-family: Arial, sans-serif; padding: 20px; background: #f5f5f5; }
            .email-preview { max-width: 800px; margin: 0 auto; background: white; padding: 30px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
            .email-info { background: #e3f2fd; padding: 15px; border-radius: 5px; margin-bottom: 20px; }
            .email-info h3 { margin-top: 0; color: #1565c0; }
            .email-info p { margin: 5px 0; }
            .email-content { border: 1px solid #ddd; padding: 20px; border-radius: 5px; }
            .dev-note { background: #fff3cd; padding: 10px; border-left: 4px solid #ffc107; margin-top: 20px; border-radius: 5px; }
        </style>
    </head>
    <body>
        <div class="email-preview">
            <div class="email-info">
                <h3>📧 Email Preview (Development Mode)</h3>
                <p><strong>From:</strong> ' . htmlspecialchars((string)$email_from_name) . ' <' . htmlspecialchars((string)($GLOBALS['smtp_username'] ?? '')) . '></p>
                <p><strong>To:</strong> ' . htmlspecialchars($toName) . ' <' . htmlspecialchars($to) . '></p>
                <p><strong>Subject:</strong> ' . htmlspecialchars($subject) . '</p>
                <p><strong>Time:</strong> ' . date('Y-m-d H:i:s') . '</p>
                <p><strong>Status:</strong> Preview only - email would be sent via SMTP in production</p>
            </div>
            <div class="email-content">' . $htmlBody . '</div>
            <div class="dev-note">
                <p><strong>💡 Development Note:</strong> This is a preview. In production, emails will be sent automatically using SMTP.</p>
            </div>
        </div>
    </body>
    </html>';

    file_put_contents($previewFile, $previewContent);

    return [
        'success' => true,
        'message' => 'Email preview created (development mode)',
        'preview_url' => str_replace(__DIR__ . '/../', '', $previewFile)
    ];
}

/**
 * Log email activity
 */
function logEmail(string $to, ?string $toName, string $subject, string $status, string $error = '', string $meta = '')
{
    $logDir = __DIR__ . '/../logs';
    if (!file_exists($logDir)) {
        mkdir($logDir, 0755, true);
    }

    $logFile = $logDir . '/email-log.txt';
    $logEntry = "[" . date('Y-m-d H:i:s') . "] [$status] $subject to $to ($toName)";
    if ($error) {
        $logEntry .= " - Error: $error";
    }
    if ($meta) {
        $logEntry .= " - Meta: $meta";
    }
    $logEntry .= "\n";
    file_put_contents($logFile, $logEntry, FILE_APPEND);
}

if (!function_exists('hotel_inline_image_src')) {
    function hotel_inline_image_src(string $filePath): string
    {
        if ($filePath === '' || !is_file($filePath) || !is_readable($filePath)) {
            return '';
        }

        $bytes = @file_get_contents($filePath);
        if ($bytes === false) {
            return '';
        }

        $extension = strtolower((string)pathinfo($filePath, PATHINFO_EXTENSION));
        $mime = match ($extension) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => function_exists('mime_content_type') ? (string)mime_content_type($filePath) : 'application/octet-stream',
        };

        return 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }
}

if (!function_exists('hotel_invoice_logo_src')) {
    function hotel_invoice_logo_src(): string
    {
        $siteUrl = trim((string)getSetting('site_url', ''));
        $remoteFallback = '';
        $relativeFallback = '';
        $candidates = [
            (string)getSetting('site_logo', ''),
            (string)getSetting('logo_url', ''),
            (string)getSetting('hotel_logo', ''),
            'images/logo/logo.png',
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '') {
                continue;
            }

            if (preg_match('#^https?://#i', $candidate)) {
                if ($remoteFallback === '') {
                    $remoteFallback = $candidate;
                }
                continue;
            }

            $relativePath = ltrim($candidate, '/');
            $localPath = __DIR__ . '/../' . $relativePath;
            if (is_file($localPath)) {
                $inlineSrc = hotel_inline_image_src($localPath);
                if ($inlineSrc !== '') {
                    return $inlineSrc;
                }

                return $siteUrl !== ''
                    ? rtrim($siteUrl, '/') . '/' . $relativePath
                    : $relativePath;
            }

            if ($relativeFallback === '') {
                $relativeFallback = $relativePath;
            }
        }

        if ($remoteFallback !== '') {
            return $remoteFallback;
        }

        if ($relativeFallback !== '') {
            return $siteUrl !== ''
                ? rtrim($siteUrl, '/') . '/' . $relativeFallback
                : $relativeFallback;
        }

        return '';
    }
}

/**
 * Returns a public HTTPS URL for the hotel logo suitable for use in emails.
 * Email clients (Gmail, Outlook) block data: URIs so base64 embedding does not work.
 */
if (!function_exists('hotel_email_logo_url')) {
    function hotel_email_logo_url(): string
    {
        $siteUrl = trim((string)getSetting('site_url', ''));
        $candidates = [
            (string)getSetting('site_logo', ''),
            (string)getSetting('logo_url', ''),
            (string)getSetting('hotel_logo', ''),
            'images/logo/logo.png',
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '') {
                continue;
            }
            if (preg_match('#^https?://#i', $candidate)) {
                return $candidate;
            }
            $relative  = ltrim($candidate, '/');
            $localPath = __DIR__ . '/../' . $relative;
            if (is_file($localPath)) {
                $base = $siteUrl !== '' ? $siteUrl : (defined('BASE_URL') ? (string)BASE_URL : '');
                return $base !== '' ? rtrim($base, '/') . '/' . $relative : $relative;
            }
        }

        return '';
    }
}

/**
 * Embed the hotel logo as a CID inline attachment in the PHPMailer instance.
 *
 * Replaces every occurrence of the logo HTTPS URL in $html with cid:hotel_logo_cid
 * so the image renders in all email clients (Gmail, Outlook, Apple Mail) without
 * requiring the recipient to "Load images". Works from localhost and production alike.
 *
 * @param PHPMailer $mail  The mailer instance (before send()).
 * @param string    $html  The fully-wrapped HTML body.
 * @return string          HTML with logo src replaced to cid: when successful.
 */
if (!function_exists('rh_email_logo_host_blocks_images')) {
    /**
     * True when the logo's public address is on a host that refuses image requests from email
     * clients. cPanel temporary domains (*.cpanel.site) answer browsers and Gmail's image proxy
     * with HTTP 428, so a linked logo shows as broken there.
     */
    function rh_email_logo_host_blocks_images(string $url): bool
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        return $host !== '' && substr($host, -12) === '.cpanel.site';
    }
}

if (!function_exists('rh_email_logo_small_png')) {
    /**
     * A small PNG of the hotel logo for embedding in emails (220px wide: sharp at the 110px the
     * templates display it). Made from the site's own logo file and cached in cache/; null when
     * there is no local logo file or GD cannot read it.
     */
    function rh_email_logo_small_png(): ?string
    {
        static $memo = false;
        if ($memo !== false) {
            return $memo;
        }
        $memo = null;
        $source = '';
        foreach ([(string)getSetting('site_logo', ''), (string)getSetting('logo_url', ''), (string)getSetting('hotel_logo', ''), 'images/logo/logo.png'] as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '' || preg_match('#^https?://#i', $candidate)) {
                continue;
            }
            $path = __DIR__ . '/../' . ltrim($candidate, '/');
            if (is_file($path)) {
                $source = $path;
                break;
            }
        }
        if ($source === '' || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $cacheDir = __DIR__ . '/../cache';
        $cacheFile = $cacheDir . '/email-logo-' . md5($source . '|' . (int)@filemtime($source) . '|220') . '.png';
        if (is_file($cacheFile)) {
            $cached = @file_get_contents($cacheFile);
            if ($cached !== false && $cached !== '') {
                return $memo = $cached;
            }
        }
        $img = @imagecreatefromstring((string)@file_get_contents($source));
        if (!$img) {
            return null;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $newW = min(220, $w);
        $newH = max(1, (int)round($h * $newW / max(1, $w)));
        $small = imagecreatetruecolor($newW, $newH);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagefill($small, 0, 0, imagecolorallocatealpha($small, 0, 0, 0, 127));
        imagecopyresampled($small, $img, 0, 0, 0, 0, $newW, $newH, $w, $h);
        ob_start();
        imagepng($small, null, 9);
        $png = (string)ob_get_clean();
        imagedestroy($img);
        imagedestroy($small);
        if ($png === '') {
            return null;
        }
        if (is_dir($cacheDir) && is_writable($cacheDir)) {
            @file_put_contents($cacheFile, $png);
        }
        return $memo = $png;
    }
}

if (!function_exists('hotel_embed_logo_cid')) {
    /**
     * Every outgoing email passes through here (sendEmail, invoices, receipts, credit notes,
     * reports, reminders). The logo is normally linked by its public HTTPS address, which renders
     * inline with no attachment. CID embedding was switched off on 2026-07-08 because some mail
     * apps also list an embedded logo as an attachment.
     *
     * Exception: while the Website address is a cPanel temporary domain, that address refuses
     * Gmail's image proxy (HTTP 428) and the logo shows broken. Only then is a small copy embedded
     * instead. Setting the real domain as the Website address switches this off by itself.
     */
    function hotel_embed_logo_cid(PHPMailer $mail, string $html): string
    {
        // Test platform: recipients and subject are set by now on every path (invoices included).
        if (function_exists('rh_test_platform_mail_apply')) {
            rh_test_platform_mail_apply($mail, null, $html);
        }
        $pubUrl = function_exists('hotel_email_logo_url') ? hotel_email_logo_url() : '';
        if ($pubUrl === '' || !rh_email_logo_host_blocks_images($pubUrl)) {
            return $html;
        }
        $escapedUrl = htmlspecialchars($pubUrl, ENT_QUOTES, 'UTF-8');
        if (strpos($html, $pubUrl) === false && strpos($html, $escapedUrl) === false) {
            return $html; // no logo in this email: embedding would only add a stray attachment
        }
        $png = rh_email_logo_small_png();
        if ($png === null) {
            return $html;
        }
        try {
            $mail->addStringEmbeddedImage($png, 'hotel_logo_cid', 'logo.png', 'base64', 'image/png', 'inline');
        } catch (Throwable $e) {
            error_log('hotel_embed_logo_cid: ' . $e->getMessage());
            return $html;
        }
        return str_replace([$escapedUrl, $pubUrl], 'cid:hotel_logo_cid', $html);
    }
}

if (!function_exists('hotel_japandi_key_value_rows')) {
    /**
     * Label/value rows for the legacy placeholder-based document templates. TCPDF-safe: pt sizes, no
     * text-transform / em spacing; labels are upper-cased here. Values are inserted as given (HTML or {{placeholders}}).
     */
    function hotel_japandi_key_value_rows(array $rows, string $labelWidth = '30%', string $valueColor = '#6d6455', string $valueWeight = '500'): string
    {
        $t = hotel_brand_tokens()['colors'];
        $weight = ((int)$valueWeight >= 600) ? 'bold' : 'normal';
        $html = '<table width="100%" cellpadding="2" cellspacing="0" border="0">';
        foreach ($rows as $row) {
            $label = strtoupper((string)($row['label'] ?? ''));
            $value = (string)($row['value'] ?? '');
            $html .= '<tr>'
                . '<td width="' . htmlspecialchars($labelWidth, ENT_QUOTES, 'UTF-8') . '" style="color:' . $t['muted'] . ';font-weight:bold;letter-spacing:0.6pt;font-size:6.5pt;">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</td>'
                // letter-spacing:0: the panel cell's heading spacing must not stretch (and wrap) the value.
                . '<td style="color:' . htmlspecialchars($valueColor, ENT_QUOTES, 'UTF-8') . ';font-weight:' . $weight . ';font-size:9pt;letter-spacing:0;">' . $value . '</td>'
                . '</tr>';
        }
        $html .= '</table>';

        return $html;
    }
}

if (!function_exists('hotel_japandi_summary_table')) {
    /**
     * Two-column summary (heading row + label/value rows) in the kit look.
     * Row tones: none, accent (bold), alert (danger, bold) or total (primary-coloured bar).
     */
    function hotel_japandi_summary_table(array $rows, string $labelHeading = 'Description', string $valueHeading = 'Amount'): string
    {
        $t = hotel_brand_tokens()['colors'];
        $headStyle = 'color:' . $t['accent_text'] . ';font-size:7.5pt;font-weight:bold;letter-spacing:0.8pt;border:0.4px solid ' . $t['accent'] . ';';
        $html = '<table width="100%" cellpadding="6" cellspacing="0" border="0"><thead><tr>'
            . '<td width="60%" bgcolor="' . $t['accent'] . '" style="' . $headStyle . '">' . htmlspecialchars(strtoupper($labelHeading), ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td width="40%" align="right" bgcolor="' . $t['accent'] . '" style="' . $headStyle . '">' . htmlspecialchars(strtoupper($valueHeading), ENT_QUOTES, 'UTF-8') . '</td>'
            . '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $label = htmlspecialchars((string)($row['label'] ?? ''), ENT_QUOTES, 'UTF-8');
            $value = (string)($row['value'] ?? '');
            $tone = (string)($row['tone'] ?? '');

            if ($tone === 'total') {
                $cell = 'color:' . $t['accent_text'] . ';font-size:9.5pt;font-weight:bold;';
                $html .= '<tr nobr="true">'
                    . '<td width="60%" bgcolor="' . $t['accent'] . '" style="' . $cell . '">' . $label . '</td>'
                    . '<td width="40%" align="right" bgcolor="' . $t['accent'] . '" style="' . $cell . '">' . $value . '</td>'
                    . '</tr>';
                continue;
            }
            $labelColor = $t['muted_dark'];
            $valueColor = $t['text'];
            $weight = 'normal';
            if ($tone === 'accent') {
                $labelColor = $t['text'];
                $weight = 'bold';
            } elseif ($tone === 'alert') {
                $labelColor = $valueColor = $t['danger'];
                $weight = 'bold';
            }
            $border = 'border-bottom:0.5px solid ' . $t['rule'] . ';';
            $html .= '<tr nobr="true">'
                . '<td width="60%" style="color:' . $labelColor . ';font-size:9pt;font-weight:' . $weight . ';' . $border . '">' . $label . '</td>'
                . '<td width="40%" align="right" style="color:' . $valueColor . ';font-size:9pt;font-weight:' . $weight . ';' . $border . '">' . $value . '</td>'
                . '</tr>';
        }

        return $html . '</tbody></table>';
    }
}

if (!function_exists('hotel_japandi_document_shell')) {
    /**
     * Code-default layout for the placeholder-based *_document templates, built on the PDF kit
     * (config/document-theme.php) so it renders cleanly in TCPDF: no max-width, box-shadow, rgba or
     * border-radius. {{placeholders}} stay in the output; callers substitute them with escaped values.
     * The rh-pdf-kit marker makes bookingRenderPdfFromHtml() draw the cream card and footer.
     */
    function hotel_japandi_document_shell(
        string $documentLabel,
        string $documentNumber,
        string $dateLabel,
        string $dateValue,
        string $statusHtml,
        string $leftHeading,
        string $leftContentHtml,
        string $rightHeading,
        string $rightContentHtml,
        string $contentHeading,
        string $contentHtml,
        array $extraSections = [],
        string $footerNote = 'Thank you for choosing us',
        string $headerExtraHtml = ''
    ): string {
        $t = hotel_brand_tokens()['colors'];
        $e = static function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };
        $dateLine = trim($dateLabel . ' ' . $dateValue);
        $line = 'color:' . $t['muted_dark'] . ';font-size:8pt;';

        $out = '<!--rh-pdf-kit-->'
            . '<table width="100%" cellpadding="2" cellspacing="0" border="0">'
            . '<tr><td align="center">{{logo_html}}</td></tr>'
            . '<tr><td align="center" style="font-family:times;font-size:19pt;color:' . $t['text'] . ';letter-spacing:1pt;">{{site_name}}</td></tr>'
            . '<tr><td align="center" style="' . $line . '">{{address}}</td></tr>'
            . '<tr><td align="center" style="' . $line . '">{{contact_phone}}  |  {{contact_email}}</td></tr>';
        if (trim($headerExtraHtml) !== '') {
            $out .= '<tr><td align="center" style="' . $line . '">' . $headerExtraHtml . '</td></tr>';
        }
        $out .= '</table>'
            . rh_pdf_spacer(3)
            . '<table width="100%" cellpadding="6" cellspacing="0" border="0"><tr><td align="center" bgcolor="' . $t['accent'] . '" style="color:' . $t['accent_text'] . ';font-size:9.5pt;font-weight:bold;letter-spacing:2.5pt;">'
            . $e(strtoupper($documentLabel)) . '</td></tr></table>'
            . rh_pdf_spacer(3)
            . '<table width="100%" cellpadding="3" cellspacing="0" border="0"><tr>'
            . '<td width="50%" style="font-family:times;font-size:15pt;color:' . $t['text'] . ';">' . $documentNumber . '</td>'
            . '<td width="50%" align="right" style="color:' . $t['muted_dark'] . ';font-size:9pt;">' . $e($dateLine) . ($statusHtml !== '' ? '<br />' . $statusHtml : '') . '</td>'
            . '</tr></table>'
            . rh_pdf_spacer(3)
            . '<table width="100%" cellpadding="8" cellspacing="0" border="0" bgcolor="' . $t['panel'] . '"><tr>'
            . '<td width="50%" style="color:' . $t['muted'] . ';font-size:7pt;font-weight:bold;letter-spacing:1.2pt;">' . $e(strtoupper($leftHeading)) . '<br />' . $leftContentHtml . '</td>'
            . '<td width="50%" style="color:' . $t['muted'] . ';font-size:7pt;font-weight:bold;letter-spacing:1.2pt;">' . $e(strtoupper($rightHeading)) . '<br />' . $rightContentHtml . '</td>'
            . '</tr></table>'
            . rh_pdf_spacer(4)
            . rh_pdf_section_title($contentHeading)
            . rh_pdf_spacer(2)
            . $contentHtml;

        foreach ($extraSections as $sectionHtml) {
            $section = trim((string)$sectionHtml);
            if ($section === '') {
                continue;
            }
            $out .= rh_pdf_spacer(4) . $section;
        }

        return $out . rh_pdf_spacer(6)
            . '<table width="100%" cellpadding="3" cellspacing="0" border="0"><tr><td align="center" style="font-family:times;font-size:11pt;color:' . $t['muted_dark'] . ';">{{site_name}}</td></tr>'
            . '<tr><td align="center" style="color:' . $t['muted'] . ';font-size:7pt;letter-spacing:1.5pt;">' . $e(strtoupper($footerNote)) . '</td></tr></table>';
    }
}

if (!function_exists('hotel_default_payment_invoice_document_html')) {
    function hotel_default_payment_invoice_document_html(): string
    {
        $statusHtml = '<span style="background-color:{{status_bg}};color:{{status_fg}};font-size:8pt;font-weight:bold;letter-spacing:1pt;">&nbsp;{{status_text}}&nbsp;</span>';
        $leftContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Name', 'value' => '{{guest_name}}'],
            ['label' => 'Email', 'value' => '{{guest_email}}'],
            ['label' => 'Phone', 'value' => '{{guest_phone}}'],
        ], '30%', '#3e3930', '500');
        $rightContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Reference', 'value' => '{{booking_reference}}'],
            ['label' => 'Room', 'value' => '{{room_name}}'],
            ['label' => 'Check-in', 'value' => '{{check_in}}'],
            ['label' => 'Check-out', 'value' => '{{check_out}}'],
            ['label' => 'Guests', 'value' => '{{guests}}'],
            ['label' => 'Duration', 'value' => '{{nights}} night(s)'],
        ], '35%', '#6d6455', '500');
        $inv = hotel_brand_tokens()['colors'];
        $invHead = static function (string $width, string $align, string $label) use ($inv): string {
            return '<td width="' . $width . '" align="' . $align . '" bgcolor="' . $inv['accent'] . '" style="color:' . $inv['accent_text'] . ';font-size:7.5pt;font-weight:bold;letter-spacing:0.8pt;border:0.4px solid ' . $inv['accent'] . ';">' . $label . '</td>';
        };
        $contentHtml = '<table width="100%" cellpadding="6" cellspacing="0" border="0"><thead><tr>'
            . $invHead('50%', 'left', 'DESCRIPTION')
            . $invHead('10%', 'center', 'QTY')
            . $invHead('15%', 'right', 'UNIT RATE')
            . $invHead('25%', 'right', 'LINE TOTAL')
            . '</tr></thead><tbody>'
            . '{{charges_table_rows}}'
            . '{{totals_rows}}'
            . '</tbody></table>';
        return hotel_japandi_document_shell(
            'Invoice',
            '{{invoice_number}}',
            'Issued',
            '{{issued_date}}',
            $statusHtml,
            'Bill To',
            $leftContentHtml,
            'Stay Summary',
            $rightContentHtml,
            'Invoice Items',
            $contentHtml,
            ['{{payment_history_section}}', '{{bank_details}}', '{{invoice_terms}}'],
            'Thank you for choosing us',
            '{{vat_number_html}}'
        );
    }
}

if (!function_exists('hotel_default_conference_invoice_document_html')) {
    function hotel_default_conference_invoice_document_html(): string
    {
        $statusHtml = '<span style="background-color:#ece5db;color:#5b5246;font-size:8pt;font-weight:bold;letter-spacing:1pt;">&nbsp;{{status_text}}&nbsp;</span>';
        $leftContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Company', 'value' => '{{company_name}}'],
            ['label' => 'Contact', 'value' => '{{contact_person}}'],
            ['label' => 'Client Email', 'value' => '{{client_email}}'],
            ['label' => 'Client Phone', 'value' => '{{client_phone}}'],
        ], '34%', '#3e3930', '500');
        $rightContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Reference', 'value' => '{{inquiry_reference}}'],
            ['label' => 'Room', 'value' => '{{conference_room}}'],
            ['label' => 'Date', 'value' => '{{event_date}}'],
            ['label' => 'Time', 'value' => '{{event_time}}'],
            ['label' => 'Attendees', 'value' => '{{attendees}}'],
            ['label' => 'Type', 'value' => '{{event_type}}'],
        ], '32%', '#6d6455', '500');
        $contentHtml = hotel_japandi_summary_table([
            ['label' => 'Event Type', 'value' => '{{event_type}}'],
            ['label' => 'Total Amount', 'value' => '{{total_amount}}', 'tone' => 'accent'],
            ['label' => 'Amount Paid', 'value' => '{{amount_paid}}'],
            ['label' => 'Balance Due', 'value' => '{{balance_due}}', 'tone' => 'alert'],
        ], 'Line Item', 'Amount');

        return hotel_japandi_document_shell(
            'Invoice',
            '{{invoice_number}}',
            'Issued',
            '{{issued_date}}',
            $statusHtml,
            'Bill To',
            $leftContentHtml,
            'Event Summary',
            $rightContentHtml,
            'Invoice Summary',
            $contentHtml,
            [],
            'We appreciate your business'
        );
    }
}

if (!function_exists('hotel_default_room_quotation_document_html')) {
    function hotel_default_room_quotation_document_html(): string
    {
        $leftContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Guest', 'value' => '{{guest_name}}'],
            ['label' => 'Reference', 'value' => '{{booking_reference}}'],
            ['label' => 'Valid Until', 'value' => '{{valid_until}}'],
        ], '32%', '#3e3930', '500');
        $rightContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Room', 'value' => '{{room_name}}'],
            ['label' => 'Check-in', 'value' => '{{check_in_date}}'],
            ['label' => 'Check-out', 'value' => '{{check_out_date}}'],
            ['label' => 'Guests', 'value' => '{{guests}}'],
            ['label' => 'Duration', 'value' => '{{nights}} night(s)'],
        ], '35%', '#6d6455', '500');
        $contentHtml = hotel_japandi_summary_table([
            ['label' => 'Rate Per Night', 'value' => '{{rate_per_night}}'],
            ['label' => 'Room Subtotal', 'value' => '{{room_subtotal}}'],
            ['label' => 'VAT', 'value' => '{{vat_amount}}'],
            ['label' => 'Deposit', 'value' => '{{deposit_amount}}'],
            ['label' => 'Total Quotation', 'value' => '{{total_amount}}', 'tone' => 'total'],
            ['label' => 'Balance Due', 'value' => '{{balance_due}}', 'tone' => 'alert'],
        ], 'Line Item', 'Amount')
            . rh_pdf_spacer(4) . '<div style="font-size:9pt;color:#6d6455;">{{payment_policy}}</div>'
            . rh_pdf_spacer(3) . '<div style="font-size:9pt;color:#6d6455;">{{quotation_notes}}</div>';

        return hotel_japandi_document_shell(
            'Quotation',
            '{{quotation_reference}}',
            'Valid Until',
            '{{valid_until}}',
            '',
            'Prepared For',
            $leftContentHtml,
            'Stay Summary',
            $rightContentHtml,
            'Quotation Summary',
            $contentHtml,
            [],
            'Prepared for your review'
        );
    }
}

if (!function_exists('hotel_default_conference_quotation_document_html')) {
    function hotel_default_conference_quotation_document_html(): string
    {
        $leftContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Company', 'value' => '{{company_name}}'],
            ['label' => 'Contact', 'value' => '{{contact_person}}'],
            ['label' => 'Inquiry', 'value' => '{{inquiry_reference}}'],
            ['label' => 'Valid Until', 'value' => '{{valid_until}}'],
        ], '34%', '#3e3930', '500');
        $rightContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Room', 'value' => '{{conference_room}}'],
            ['label' => 'Date', 'value' => '{{event_date}}'],
            ['label' => 'Time', 'value' => '{{event_time}}'],
            ['label' => 'Attendees', 'value' => '{{attendees}}'],
        ], '32%', '#6d6455', '500');
        $contentHtml = hotel_japandi_summary_table([
            ['label' => 'Total Amount', 'value' => '{{total_amount}}', 'tone' => 'total'],
            ['label' => 'VAT', 'value' => '{{vat_amount}}'],
            ['label' => 'Deposit Required', 'value' => '{{deposit_amount}}', 'tone' => 'accent'],
        ], 'Line Item', 'Amount')
            . rh_pdf_spacer(4) . '<div style="font-size:9pt;color:#6d6455;">{{payment_policy}}</div>'
            . rh_pdf_spacer(3) . '<div style="font-size:9pt;color:#6d6455;">{{quotation_notes}}</div>';

        return hotel_japandi_document_shell(
            'Quotation',
            '{{quotation_reference}}',
            'Valid Until',
            '{{valid_until}}',
            '',
            'Client',
            $leftContentHtml,
            'Event Summary',
            $rightContentHtml,
            'Quotation Summary',
            $contentHtml,
            [],
            'Prepared for your review'
        );
    }
}

if (!function_exists('hotel_default_event_quotation_document_html')) {
    function hotel_default_event_quotation_document_html(): string
    {
        $leftContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Recipient', 'value' => '{{recipient_name}}'],
            ['label' => 'Reference', 'value' => '{{quotation_reference}}'],
            ['label' => 'Valid Until', 'value' => '{{valid_until}}'],
        ], '34%', '#3e3930', '500');
        $rightContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Event', 'value' => '{{event_title}}'],
            ['label' => 'Date', 'value' => '{{event_date}}'],
            ['label' => 'Time', 'value' => '{{event_time}}'],
            ['label' => 'Location', 'value' => '{{event_location}}'],
            ['label' => 'Attendees', 'value' => '{{attendee_count}}'],
        ], '32%', '#6d6455', '500');
        $contentHtml = hotel_japandi_summary_table([
            ['label' => 'Rate Per Attendee', 'value' => '{{rate_per_attendee}}'],
            ['label' => 'Attendee Count', 'value' => '{{attendee_count}} attendees'],
            ['label' => 'Total Quotation', 'value' => '{{total_amount}}', 'tone' => 'total'],
        ], 'Line Item', 'Amount')
            . rh_pdf_spacer(4) . '<div style="font-size:9pt;color:#6d6455;">{{quotation_notes}}</div>';

        return hotel_japandi_document_shell(
            'Quotation',
            '{{quotation_reference}}',
            'Valid Until',
            '{{valid_until}}',
            '',
            'Prepared For',
            $leftContentHtml,
            'Event Summary',
            $rightContentHtml,
            'Quotation Summary',
            $contentHtml,
            [],
            'Prepared for your review'
        );
    }
}

if (!function_exists('hotel_default_credit_note_document_html')) {
    function hotel_default_credit_note_document_html(): string
    {
        $leftContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Guest', 'value' => '{{guest_name}}'],
            ['label' => 'Email', 'value' => '{{guest_email}}'],
            ['label' => 'Booking Ref', 'value' => '{{booking_reference}}'],
        ], '34%', '#3e3930', '500');
        $rightContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Reason', 'value' => '{{reason}}'],
            ['label' => 'Issued', 'value' => '{{issued_date}}'],
            ['label' => 'Expires', 'value' => '{{expires_at}}'],
        ], '30%', '#6d6455', '500');
        $contentHtml = hotel_japandi_summary_table([
            ['label' => 'Original Value', 'value' => '{{amount}}'],
            ['label' => 'Amount Used', 'value' => '{{amount_used}}'],
            ['label' => 'Available Balance', 'value' => '{{balance}}', 'tone' => 'total'],
        ], 'Line Item', 'Amount')
            . rh_pdf_spacer(4) . '<div style="font-size:8pt;color:#6d6455;">{{reason_notes}}</div>';

        return hotel_japandi_document_shell(
            'Credit Note',
            '{{credit_note_number}}',
            'Issued',
            '{{issued_date}}',
            '',
            'Issued To',
            $leftContentHtml,
            'Reference',
            $rightContentHtml,
            'Credit Summary',
            $contentHtml,
            [],
            'Issued for your records'
        );
    }
}

if (!function_exists('hotel_default_receipt_document_html')) {
    function hotel_default_receipt_document_html(): string
    {
        $statusHtml = '<span style="background-color:#ece5db;color:#5b5246;font-size:8pt;font-weight:bold;letter-spacing:1pt;">&nbsp;{{payment_status}}&nbsp;</span>';
        $leftContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Guest', 'value' => '{{guest_name}}'],
            ['label' => 'Email', 'value' => '{{guest_email}}'],
            ['label' => 'Phone', 'value' => '{{guest_phone}}'],
        ], '30%', '#3e3930', '500');
        $rightContentHtml = hotel_japandi_key_value_rows([
            ['label' => 'Type', 'value' => '{{booking_type}}'],
            ['label' => 'Booking Ref', 'value' => '{{booking_reference}}'],
            ['label' => 'Payment Ref', 'value' => '{{payment_reference}}'],
            ['label' => 'Method', 'value' => '{{payment_method}}'],
        ], '34%', '#6d6455', '500');
        $contentHtml = '<div style="font-size:8pt;color:#6d6455;">{{description}}</div>' . rh_pdf_spacer(3)
            . hotel_japandi_summary_table([
                ['label' => 'Payment Amount', 'value' => '{{payment_amount}}'],
                ['label' => 'VAT Component', 'value' => '{{vat_amount}}'],
                ['label' => 'Total Received', 'value' => '{{total_amount}}', 'tone' => 'total'],
            ], 'Description', 'Amount');

        return hotel_japandi_document_shell(
            'Receipt',
            '{{receipt_number}}',
            'Received',
            '{{payment_date}}',
            $statusHtml,
            'Received From',
            $leftContentHtml,
            'Payment Summary',
            $rightContentHtml,
            'Receipt Summary',
            $contentHtml,
            ['{{bank_details_html}}', '{{receipt_terms}}'],
            'Payment received with thanks'
        );
    }
}

if (!function_exists('bookingTemplateReplaceMap')) {
    function bookingTemplateReplaceMap(array $vars): array
    {
        $replace = [];
        foreach ($vars as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            $replace['{{' . $key . '}}'] = (string)$value;
        }

        return $replace;
    }
}

if (!function_exists('renderBookingDocumentTemplate')) {
    function renderBookingDocumentTemplate(string $templateKey, array $vars, string $fallbackHtml = ''): string
    {
        $templateHtml = $fallbackHtml;
        if (function_exists('getBookingEmailTemplateConfig')) {
            $template = getBookingEmailTemplateConfig($templateKey, []);
            // A saved copy that only repeats the code default's wording (older styling) is ignored so the
            // current TCPDF-safe default renders; a template with edited wording is honoured as saved.
            if (!empty($template['html_body']) && (int)($template['is_active'] ?? 1) === 1
                && !rh_pdf_template_is_stock((string)$template['html_body'], $fallbackHtml)) {
                $templateHtml = (string)$template['html_body'];
            }
        }

        return strtr($templateHtml, bookingTemplateReplaceMap($vars));
    }
}

if (!function_exists('hotel_load_tcpdf')) {
    /**
     * Load the TCPDF PDF engine from whichever location exists on this host:
     * Composer autoload, the vendor TCPDF package directly, or a standalone
     * TCPDF/ folder in the project root. Never fatals when none are present —
     * returns false so callers can degrade or raise a clean error instead.
     */
    function hotel_load_tcpdf(): bool
    {
        if (class_exists('TCPDF')) {
            return true;
        }

        $candidates = [
            __DIR__ . '/../vendor/tecnickcom/tcpdf/tcpdf.php',
            __DIR__ . '/../vendor/autoload.php',
            __DIR__ . '/../TCPDF/tcpdf.php',
        ];
        foreach ($candidates as $file) {
            if (is_file($file)) {
                require_once $file;
                if (class_exists('TCPDF')) {
                    return true;
                }
            }
        }

        return class_exists('TCPDF');
    }
}

if (!function_exists('bookingRenderPdfFromHtml')) {
    /**
     * Render HTML to PDF bytes (A4) with the shared document chrome.
     *
     * Two modes, chosen automatically:
     *  - KIT mode (html contains the rh-pdf-kit marker, i.e. built with rh_pdf_document_shell()):
     *    sand page (token "page") with an inset cream card (token "card"), content inside the card.
     *  - LEGACY mode (older japandi shells that paint their own sand table): full-page token
     *    "page" colour, 12mm margins, as before.
     * Both get a footer: footer text, hotel name | address | phone, and "Page X of Y".
     *
     * @param array $opts 'watermark' => text drawn diagonally behind content (e.g. SAMPLE)
     */
    function bookingRenderPdfFromHtml(string $html, string $title = 'Document', array $opts = []): string
    {
        if (!hotel_load_tcpdf()) {
            throw new RuntimeException('The PDF engine (TCPDF) is not installed on this server. Upload the vendor/ folder (composer install) or a TCPDF/ folder to enable PDF documents.');
        }

        $tok = hotel_brand_tokens();
        $kit = strpos($html, '<!--rh-pdf-kit-->') !== false;
        if ($kit) {
            $html = rh_pdf_clean($html);
        }

        $pdf = new class('P', 'mm', 'A4', true, 'UTF-8', false) extends TCPDF {
            /** @var array<string,mixed> */
            public $rh = [];

            /** Drop the 1pt "Powered by TCPDF" mark TCPDF stamps in the page corner. */
            public function rhHideEngineLink(): void
            {
                if (property_exists($this, 'tcpdflink')) {
                    $this->tcpdflink = false;
                }
            }

            public function AddPage($orientation = '', $format = '', $keepmargins = false, $tocpage = false): void
            {
                parent::AddPage($orientation, $format, $keepmargins, $tocpage);
                $c = $this->rh['colors'];
                $w = $this->getPageWidth();
                $h = $this->getPageHeight();
                $page = rh_theme_rgb($c['page']);
                $this->SetFillColor($page[0], $page[1], $page[2]);
                $this->Rect(0, 0, $w, $h, 'F');
                if (!empty($this->rh['kit'])) {
                    $card = rh_theme_rgb($c['card']);
                    $rule = rh_theme_rgb($c['rule']);
                    $this->SetFillColor($card[0], $card[1], $card[2]);
                    $this->SetDrawColor($rule[0], $rule[1], $rule[2]);
                    $this->SetLineWidth(0.2);
                    $this->Rect(8, 8, $w - 16, $h - 16, 'DF');
                }
                // Table cell backgrounds are inserted at the page mark: move it above the page paint,
                // otherwise the full-page rect covers every bgcolor cell.
                $this->setPageMark();
            }

            public function Footer(): void
            {
                $c = $this->rh['colors'];
                $hotel = $this->rh['hotel'];
                $mut = rh_theme_rgb($c['muted_dark']);
                $rule = rh_theme_rgb($c['rule']);
                $kit = !empty($this->rh['kit']);
                $left = $kit ? 18 : 12;
                $width = $this->getPageWidth() - 2 * $left;
                $y = $this->getPageHeight() - ($kit ? 22 : 14);
                $this->SetDrawColor($rule[0], $rule[1], $rule[2]);
                $this->SetLineWidth(0.2);
                $this->Line($left, $y, $left + $width, $y);
                $this->SetTextColor($mut[0], $mut[1], $mut[2]);
                $this->SetFont('helvetica', '', 7);
                $y += 1.5;
                if ($this->rh['footer_text'] !== '') {
                    $this->SetXY($left, $y);
                    $this->Cell($width, 3.5, $this->rh['footer_text'], 0, 0, 'C');
                    $y += 3.5;
                }
                $parts = array_filter([$hotel['name'], $hotel['address'], $hotel['phone'] !== '' ? 'Tel ' . $hotel['phone'] : ''], 'strlen');
                $this->SetXY($left, $y);
                $this->Cell($width * 0.78, 3.5, implode('  |  ', $parts), 0, 0, 'L');
                $this->Cell($width * 0.22, 3.5, 'Page ' . $this->getAliasNumPage() . ' of ' . $this->getAliasNbPages(), 0, 0, 'R');
            }
        };
        $pdf->rh = [
            'colors'      => $tok['colors'],
            'hotel'       => array_map('rh_pdf_clean', $tok['hotel']),
            'footer_text' => rh_pdf_clean($tok['footer_text']),
            'kit'         => $kit,
            'watermark'   => (string)($opts['watermark'] ?? ''),
        ];
        $pdf->rhHideEngineLink();
        $pdf->SetCreator($tok['hotel']['name']);
        $pdf->SetAuthor($tok['hotel']['name']);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        if ($kit) {
            $pdf->SetMargins(18, 16, 18);
            $pdf->SetAutoPageBreak(true, 26);
        } else {
            $pdf->SetMargins(12, 12, 12);
            $pdf->SetAutoPageBreak(true, 18);
        }
        $pdf->SetFooterMargin(0);
        $pdf->SetTitle($title);
        $pdf->SetFont($tok['fonts']['body'], '', 9);
        $pdf->AddPage();

        // Markers emitted by the kit:
        //   <!--rh-keep=N-->      start a new page when fewer than N mm remain (heading + first rows stay together)
        //   <!--rh-th=base64-->   a table header to re-print at the top of any page the table runs onto
        //   <!--rh-th-end-->      forget that header
        $parts = preg_split('/(<!--rh-(?:keep=\d+|th=[A-Za-z0-9+\/=]+|th-end)-->)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $header = '';
        $headerNext = false;
        $pendingKeep = 0.0;
        foreach ($parts as $part) {
            if (preg_match('/^<!--rh-keep=(\d+)-->$/', $part, $m)) {
                $pendingKeep = max($pendingKeep, (float)$m[1]);
                continue;
            }
            if (preg_match('/^<!--rh-th=([A-Za-z0-9+\/=]+)-->$/', $part, $m)) {
                $header = (string)base64_decode($m[1]);
                $headerNext = true;
                continue;
            }
            if ($part === '<!--rh-th-end-->') {
                $header = '';
                continue;
            }
            if (trim($part) === '') {
                continue;
            }
            if ($pendingKeep > 0 && $pdf->GetY() + $pendingKeep > $pdf->getPageHeight() - $pdf->getBreakMargin()) {
                $pdf->AddPage();
                if ($header !== '' && strpos($part, $header) === false) {
                    $x0 = $pdf->GetX();
                    $pdf->writeHTML($header, false, false, true, false, '');
                    $pdf->SetX($x0);
                }
            }
            $isRow = $header !== '' && ($pendingKeep > 0 || $headerNext);
            $headerNext = false;
            $pendingKeep = 0.0;
            $startX = $pdf->GetX();
            $pdf->writeHTML($part, !$isRow, false, true, false, '');
            if ($isRow) {
                $pdf->SetX($startX); // table rows stack with no blank line between them
            }
        }
        // TCPDF can pre-create a following page when the last block ends at the bottom margin; the
        // cursor stays on the page that was written, so drop any pages after it (they are empty).
        while ($pdf->getNumPages() > $pdf->getPage()) {
            $pdf->deletePage($pdf->getNumPages());
        }

// Watermark is stamped on every page AFTER the content is laid out, so it can never affect pagination.
        if ((string)($opts['watermark'] ?? '') !== '') {
            $mut = rh_theme_rgb($tok['colors']['muted']);
            $pdf->SetAutoPageBreak(false);
            for ($n = 1, $total = $pdf->getNumPages(); $n <= $total; $n++) {
                $pdf->setPage($n);
                $pdf->StartTransform();
                $pdf->SetAlpha(0.13);
                $pdf->SetTextColor($mut[0], $mut[1], $mut[2]);
                $pdf->SetFont('helvetica', 'B', 80);
                $pdf->Rotate(45, $pdf->getPageWidth() / 2, $pdf->getPageHeight() / 2);
                $pdf->Text($pdf->getPageWidth() / 2 - 60, $pdf->getPageHeight() / 2 - 8, (string)$opts['watermark']);
                $pdf->SetAlpha(1);
                $pdf->StopTransform();
            }
        }

                return $pdf->Output('', 'S');
    }
}

/* ═══════════════════════════════════════════════════════════════════════
 * Premium Email Theme Helpers
 * Shared helpers that build the Japandi-premium HTML email shell used
 * by all transactional email templates.
 * ═══════════════════════════════════════════════════════════════════════ */

if (!function_exists('hotel_premium_email_summary_rows')) {
    /**
     * Build a summary box table section (a <tr> block) for the premium email shell.
     *
     * @param string  $heading  Short heading shown above the rows (all-caps label style).
     * @param array[] $rows     Each row: [label, value] or [label, value, bool $large_value].
     */
    function hotel_premium_email_summary_rows(string $heading, array $rows): string
    {
        $rowsHtml = '';
        foreach ($rows as $i => $row) {
            $label = (string)($row[0] ?? '');
            $value = (string)($row[1] ?? '');
            $large = !empty($row[2]);
            $border = $i > 0 ? 'border-top:1px solid #e1dbce;padding-top:8px;' : '';
            $valStyle = $large
                ? 'color:#3e3930;font-weight:600;font-size:14px;'
                : 'color:#6d6455;font-weight:500;';
            $rowsHtml .=
                '<tr>'
                . '<td width="40%" style="color:#9b8f7e;font-weight:600;text-transform:uppercase;'
                . 'letter-spacing:0.1em;font-size:9px;padding-bottom:8px;' . $border . '">' . $label . '</td>'
                . '<td width="60%" style="' . $valStyle . 'padding-bottom:8px;text-align:right;' . $border . '">'
                . $value . '</td>'
                . '</tr>';
        }
        return '<tr><td style="padding:0 48px 36px;">'
            . '<table width="100%" border="0" cellspacing="0" cellpadding="0"'
            . ' style="border:1px solid #d3cbc0;background:rgba(211,203,192,0.15);">'
            . '<tr><td style="padding:24px;">'
            . '<div style="font-size:9px;letter-spacing:0.2em;text-transform:uppercase;'
            . 'color:#9b8f7e;font-weight:600;margin-bottom:16px;text-align:center;">' . $heading . '</div>'
            . '<table width="100%" border="0" cellspacing="0" cellpadding="0"'
            . ' style="font-size:12px;line-height:1.8;">' . $rowsHtml . '</table>'
            . '</td></tr></table>'
            . '</td></tr>';
    }
}

if (!function_exists('hotel_premium_email_cta')) {
    /**
     * Build a CTA button row for the premium email shell.
     *
     * @param string $url_tag   A {{placeholder}} or literal URL.
     * @param string $label     Button label text.
     */
    function hotel_premium_email_cta(string $url_tag, string $label): string
    {
        return '<tr><td align="center" style="padding:0 48px 48px;">'
            . '<table border="0" cellspacing="0" cellpadding="0"><tr>'
            . '<td align="center" style="border-radius:2px;background-color:#524b3f;">'
            . '<a href="' . $url_tag . '" target="_blank" style="font-size:11px;'
            . "font-family:'DM Sans',Arial,sans-serif;"
            . 'color:#ffffff;text-decoration:none;padding:14px 28px;border:1px solid #524b3f;'
            . 'display:inline-block;letter-spacing:0.15em;text-transform:uppercase;font-weight:600;">'
            . $label . '</a>'
            . '</td></tr></table>'
            . '</td></tr>';
    }
}

if (!function_exists('hotel_premium_email_body')) {
    /**
     * Build the greeting + body text row for the premium email shell.
     *
     * @param string $name_tag    Placeholder for the recipient name, e.g. {{guest_name}}.
     * @param string $message_html Inner <p> tags with the email message.
     */
    function hotel_premium_email_body(string $name_tag, string $message_html): string
    {
        return '<tr><td style="padding:0 48px 32px;font-size:14px;line-height:1.8;color:#5c5549;">'
            . '<p style="margin:0 0 16px;">Dear ' . $name_tag . ',</p>'
            . $message_html
            . '</td></tr>';
    }
}

if (!function_exists('hotel_premium_email_html')) {
    /**
     * Wrap inner HTML rows inside the full Japandi-premium email shell.
     *
     * @param string $preheader       Hidden preview text (may contain {{placeholders}}).
     * @param string $inner_html      The <tr> blocks between the header separator and card footer.
     * @param string $guest_email_tag Placeholder for the recipient email address shown in legal footer.
     */
    function hotel_premium_email_html(
        string $preheader,
        string $inner_html,
        string $guest_email_tag = '{{guest_email}}'
    ): string {
        $fonts  = 'https://fonts.googleapis.com/css2?family=DM+Serif+Display:ital@0;1'
            . '&family=DM+Sans:ital,opsz,wght@0,9..40,300..700;1,9..40,300..700'
            . '&family=Noto+Serif+JP:wght@300;400&display=swap';
        return '<!DOCTYPE html>'
            . '<html lang="en"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1.0">'
            . '<!--[if !mso]><!-->'
            . '<link rel="preconnect" href="https://fonts.googleapis.com">'
            . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
            . '<link href="' . $fonts . '" rel="stylesheet">'
            . '<!--<![endif]-->'
            . '<style>'
            . 'body{margin:0;padding:0;background-color:#d5cfc4;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;}'
            . 'table,td{border-collapse:collapse;}'
            . 'img{border:0;height:auto;line-height:100%;outline:none;text-decoration:none;}'
            . '</style>'
            . '</head>'
            . '<body style="margin:0;padding:0;background-color:#d5cfc4;">'
            . '<div style="font-family:\'DM Sans\',Arial,Helvetica,sans-serif;color:#3e3930;'
            . 'background-color:#d5cfc4;padding:40px 20px;margin:0;">'
            . '<div style="display:none;font-size:1px;color:#d5cfc4;line-height:1px;'
            . 'max-height:0px;max-width:0px;opacity:0;overflow:hidden;">' . $preheader . '</div>'
            . '<table width="100%" border="0" cellspacing="0" cellpadding="0" style="background-color:#d5cfc4;">'
            . '<tr><td align="center" style="padding:20px 0;">'
            /* ── card ── */
            . '<table width="100%" border="0" cellspacing="0" cellpadding="0" style="max-width:600px;width:100%;'
            . 'margin:0 auto;background-color:#f5f2eb;border-radius:1px;'
            . 'box-shadow:0 16px 40px rgba(70,60,50,0.15),0 4px 12px rgba(70,60,50,0.08);'
            . 'border:1px solid rgba(190,175,155,0.5);">'
            /* ── card header ── */
            . '<tr><td align="center" style="padding:48px 48px 32px;">'
            . '<div style="margin-bottom:16px;color:#9b8f7e;">{{logo_html}}</div>'
            . '<div style="font-family:\'Noto Serif JP\',\'DM Serif Display\',Georgia,serif;'
            . 'font-size:24px;color:#3e3930;letter-spacing:0.04em;line-height:1;font-weight:400;">{{site_name}}</div>'
            . '</td></tr>'
            /* ── injected inner content ── */
            . $inner_html
            /* ── separator ── */
            . '<tr><td style="padding:0 48px;">'
            . '<div style="height:1px;background:#d3cbc0;line-height:1px;font-size:1px;">&nbsp;</div>'
            . '</td></tr>'
            /* ── card footer ── */
            . '<tr><td style="padding:32px 48px;background:rgba(211,203,192,0.25);">'
            . '<table width="100%" border="0" cellspacing="0" cellpadding="0">'
            . '<tr><td align="center" style="padding-bottom:12px;">'
            . '<span style="font-family:\'Noto Serif JP\',\'DM Serif Display\',Georgia,serif;'
            . 'font-size:14px;color:#3e3930;font-weight:400;letter-spacing:0.06em;">{{site_name}}</span>'
            . '</td></tr>'
            . '<tr><td align="center" style="font-size:10px;color:#6d6455;line-height:1.6;letter-spacing:0.04em;">'
            . '{{address}}<br>'
            . '{{contact_phone}}&nbsp;|&nbsp;'
            . '<a href="mailto:{{contact_email}}" style="color:#6d6455;text-decoration:none;">{{contact_email}}</a>'
            . '</td></tr>'
            . '</table>'
            . '</td></tr>'
            /* ── end card ── */
            . '</table>'
            /* ── outer legal footer ── */
            . '<table width="100%" border="0" cellspacing="0" cellpadding="0"'
            . ' style="max-width:600px;width:100%;margin:0 auto;">'
            . '<tr><td align="center" style="padding:24px 20px;font-size:9px;color:#8a8376;'
            . 'letter-spacing:0.06em;line-height:1.6;">'
            . 'This email was sent to ' . $guest_email_tag . '.<br>'
            . 'If you have any questions, please contact our reservations team.'
            . '</td></tr>'
            . '</table>'
            . '</td></tr></table>'
            . '</div>'
            . '</body></html>';
    }
}

/**
 * Ensure booking email template defaults exist in DB
 */
function ensureBookingEmailTemplateDefaults()
{
    if (!function_exists('ensureBookingEmailTemplatesTable') || !function_exists('upsertBookingEmailTemplateConfig')) {
        return;
    }

    if (!ensureBookingEmailTemplatesTable()) {
        return;
    }

    $defaults = [
        /* ── Room booking emails ─────────────────────────────────── */
        'booking_received' => [
            'name'    => 'Booking Received (Customer)',
            'subject' => 'Booking Received — {{site_name}} · {{booking_reference}}',
            'html'    => hotel_premium_email_html(
                'Your booking request has been received — Reference: {{booking_reference}}',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">Thank you for choosing <strong>{{site_name}}</strong>. We have received your booking request for <strong>{{room_name}}</strong> and will confirm it shortly.</p>'
                        . '<p style="margin:0;">We will be in touch within 24 hours. For immediate assistance contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a>.</p>'
                )
                    . hotel_premium_email_summary_rows('Booking Summary', [
                        ['Reference',        '{{booking_reference}}'],
                        ['Room',             '{{room_name}}'],
                        ['Occupancy',        '{{occupancy_type}}'],
                        ['Check-in',         '{{check_in_date_formatted}}'],
                        ['Check-out',        '{{check_out_date_formatted}}'],
                        ['Nights',           '{{number_of_nights}}'],
                        ['Guests',           '{{number_of_guests}}'],
                        ['Rate Plan',        '{{rate_plan_label}}'],
                        ['Total',            '{{currency_symbol}} {{total_amount_formatted}}', true],
                    ])
                    . '{{packages_html}}'
                    . '<tr><td style="padding:0 48px 48px;font-size:12px;line-height:1.8;color:#9b8f7e;text-align:center;font-style:italic;">{{payment_policy}}</td></tr>'
            ),
        ],
        'booking_confirmed' => [
            'name'    => 'Booking Confirmed (Customer)',
            'subject' => 'Booking Confirmed — {{site_name}} · {{booking_reference}}',
            'html'    => hotel_premium_email_html(
                'Your booking is confirmed — Reference: {{booking_reference}}',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">Your booking at <strong>{{site_name}}</strong> is confirmed. We look forward to welcoming you to <strong>{{room_name}}</strong>.</p>'
                        . '<p style="margin:0;">Check-in from <strong>{{check_in_time}}</strong> &middot; Check-out by <strong>{{check_out_time}}</strong>.</p>'
                )
                    . hotel_premium_email_summary_rows('Confirmed Booking', [
                        ['Reference',        '{{booking_reference}}'],
                        ['Room',             '{{room_name}}'],
                        ['Occupancy',        '{{occupancy_type}}'],
                        ['Check-in',         '{{check_in_date_formatted}}'],
                        ['Check-out',        '{{check_out_date_formatted}}'],
                        ['Nights',           '{{number_of_nights}}'],
                        ['Guests',           '{{number_of_guests}}'],
                        ['Rate Plan',        '{{rate_plan_label}}'],
                        ['Total',            '{{currency_symbol}} {{total_amount_formatted}}', true],
                    ])
                    . '{{packages_html}}'
                    . '<tr><td style="padding:0 48px 48px;font-size:12px;line-height:1.8;color:#9b8f7e;text-align:center;font-style:italic;">{{payment_policy}}</td></tr>'
            ),
        ],
        'booking_reminder' => [
            'name'    => 'Check-in Reminder (Late / Overdue)',
            'subject' => 'Reminder: Your Stay at {{site_name}} — {{booking_reference}}',
            'html'    => hotel_premium_email_html(
                'Reminder: Your booking {{booking_reference}} at {{site_name}}',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '{{urgency_notice}}'
                        . '<p style="margin:0;">If you have any questions or need to adjust your booking, please contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a> or {{phone_main}}.</p>'
                )
                    . hotel_premium_email_summary_rows('Your Reservation', [
                        ['Reference',  '{{booking_reference}}'],
                        ['Room',       '{{room_name}}'],
                        ['Check-in',   '{{check_in_date_formatted}}'],
                        ['Check-out',  '{{check_out_date_formatted}}'],
                        ['Nights',     '{{number_of_nights}}'],
                        ['Guests',     '{{number_of_guests}}'],
                        ['Total',      '{{currency_symbol}} {{total_amount_formatted}}', true],
                    ])
                    . '<tr><td style="padding:0 48px 48px;font-size:12px;line-height:1.8;color:#9b8f7e;text-align:center;font-style:italic;">{{payment_policy}}</td></tr>'
            ),
        ],
        'booking_cancelled' => [
            'name'    => 'Booking Cancelled (Customer)',
            'subject' => 'Booking Cancelled — {{booking_reference}}',
            'html'    => hotel_premium_email_html(
                'Your booking {{booking_reference}} has been cancelled',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;"><span style="color:#b0552b;font-weight:600;">Your booking has been cancelled.</span> If you believe this is an error or wish to rebook, please contact us.</p>'
                        . '<p style="margin:0;">We apologise for any inconvenience. For assistance: <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a> &middot; {{phone_main}}.</p>'
                )
                    . hotel_premium_email_summary_rows('Cancelled Booking', [
                        ['Reference',  '{{booking_reference}}'],
                        ['Room',       '{{room_name}}'],
                        ['Check-in',   '{{check_in_date_formatted}}'],
                        ['Check-out',  '{{check_out_date_formatted}}'],
                        ['Reason',     '{{cancellation_reason}}'],
                    ])
            ),
        ],
        /* ── Invoice emails ──────────────────────────────────────── */
        'payment_invoice' => [
            'name'    => 'Room Invoice Email',
            'subject' => 'Your Invoice {{invoice_number}} — {{site_name}}',
            'html'    => hotel_premium_email_html(
                'Your invoice {{invoice_number}} from {{site_name}} is ready',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">Thank you for choosing to stay with us. We hope you had a wonderful experience. Please find attached the official invoice (<strong>{{invoice_number}}</strong>) for your recent stay.</p>'
                        . '<p style="margin:0;">A brief summary is shown below. The full invoice PDF is attached to this email.</p>'
                )
                    . hotel_premium_email_summary_rows('Stay Summary', [
                        ['Booking Reference',              '{{booking_reference}}'],
                        ['Invoice Number',                 '{{invoice_number}}'],
                        ['Check-out',                      '{{check_out}}'],
                        ['Sub-total',                      '{{subtotal_amount}}'],
                        ['Tourism Levy ({{levy_rate}}%)',   '{{levy_amount}}'],
                        ['VAT ({{vat_rate}}%)',             '{{vat_amount}}'],
                        ['Invoice total',                  '{{invoice_total_amount}}'],
                        ['Amount paid',                    '{{amount_paid_amount}}'],
                        ['Balance due',                    '{{total_amount}}', true],
                    ])
                    . '<tr><td style="padding:0 48px 8px;text-align:center;">{{vat_number_html}}</td></tr>'

            ),
        ],
        'conference_invoice' => [
            'name'    => 'Conference Invoice Email',
            'subject' => 'Conference Invoice — {{site_name}} · {{inquiry_reference}}',
            'html'    => hotel_premium_email_html(
                'Conference invoice for {{inquiry_reference}} — {{site_name}}',
                hotel_premium_email_body(
                    '{{contact_person}}',
                    '<p style="margin:0 0 16px;">Thank you for hosting with us. Your conference invoice PDF is attached for your records.</p>'
                        . '<p style="margin:0;">For any adjustments, contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a> or {{contact_phone}}.</p>'
                )
                    . hotel_premium_email_summary_rows('Conference Summary', [
                        ['Reference',             '{{inquiry_reference}}'],
                        ['Company',               '{{company_name}}'],
                        ['Conference Room',        '{{conference_room}}'],
                        ['Event Date',             '{{event_date}}'],
                        ['Event Time',             '{{event_time}}'],
                        ['Sub-total',              '{{subtotal_amount}}'],
                        ['VAT ({{vat_rate}}%)',    '{{vat_amount}}'],
                        ['Total',                  '{{total_amount}}', true],
                    ])
                    . '<tr><td style="padding:0 48px 8px;text-align:center;">{{vat_number_html}}</td></tr>',
                '{{contact_email}}'
            ),
        ],
        /* ── Tentative booking emails ─────────────────────────────── */
        'tentative_booking_created' => [
            'name'    => 'Tentative Booking Created',
            'subject' => 'Tentative Hold Confirmed — {{site_name}} · {{booking_reference}}',
            'html'    => hotel_premium_email_html(
                'Your room is on tentative hold — Reference: {{booking_reference}}',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">Your room has been placed on a tentative hold with <strong>{{site_name}}</strong>. Please confirm your booking before the hold expires to secure your stay.</p>'
                        . '<p style="margin:0;">Contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a> or {{phone_main}} to confirm.</p>'
                )
                    . hotel_premium_email_summary_rows('Tentative Hold', [
                        ['Reference',    '{{booking_reference}}'],
                        ['Room',         '{{room_name}}'],
                        ['Check-in',     '{{check_in_date_formatted}}'],
                        ['Check-out',    '{{check_out_date_formatted}}'],
                        ['Nights',       '{{number_of_nights}}'],
                        ['Hold Expires', '{{tentative_expires_at_formatted}}'],
                        ['Total',        '{{currency_symbol}} {{total_amount_formatted}}', true],
                    ])
            ),
        ],
        'tentative_booking_reminder' => [
            'name'    => 'Tentative Booking Reminder',
            'subject' => 'Reminder: Your Tentative Hold Expires Soon — {{booking_reference}}',
            'html'    => hotel_premium_email_html(
                'Reminder: Your tentative hold expires soon — {{booking_reference}}',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">This is a friendly reminder that your tentative booking hold at <strong>{{site_name}}</strong> is expiring soon. Please confirm to secure your stay.</p>'
                        . '<p style="margin:0;">Contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a> or {{phone_main}} to confirm.</p>'
                )
                    . hotel_premium_email_summary_rows('Hold Reminder', [
                        ['Reference',    '{{booking_reference}}'],
                        ['Room',         '{{room_name}}'],
                        ['Hold Expires', '{{tentative_expires_at_formatted}}', true],
                    ])
            ),
        ],
        'tentative_booking_expired' => [
            'name'    => 'Tentative Booking Expired',
            'subject' => 'Tentative Hold Expired — {{booking_reference}}',
            'html'    => hotel_premium_email_html(
                'Your tentative hold for {{booking_reference}} has expired',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">Your tentative booking hold has expired and the room has been released. We hope to see you again soon.</p>'
                        . '<p style="margin:0;">To make a new booking, please contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a> or {{phone_main}}.</p>'
                )
                    . hotel_premium_email_summary_rows('Expired Hold', [
                        ['Reference',    '{{booking_reference}}'],
                        ['Room',         '{{room_name}}'],
                        ['Was Check-in', '{{check_in_date_formatted}}'],
                        ['Was Check-out', '{{check_out_date_formatted}}'],
                    ])
            ),
        ],
        'tentative_booking_converted' => [
            'name'    => 'Tentative Booking Converted',
            'subject' => 'Booking Now Confirmed — {{site_name}} · {{booking_reference}}',
            'html'    => hotel_premium_email_html(
                'Your booking is now confirmed — Reference: {{booking_reference}}',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">Great news — your tentative booking has been confirmed at <strong>{{site_name}}</strong>. We look forward to welcoming you.</p>'
                        . '<p style="margin:0;">Check-in from <strong>{{check_in_time}}</strong> &middot; Check-out by <strong>{{check_out_time}}</strong>.</p>'
                )
                    . hotel_premium_email_summary_rows('Confirmed Stay', [
                        ['Reference',  '{{booking_reference}}'],
                        ['Room',       '{{room_name}}'],
                        ['Check-in',   '{{check_in_date_formatted}}'],
                        ['Check-out',  '{{check_out_date_formatted}}'],
                        ['Nights',     '{{number_of_nights}}'],
                        ['Total',      '{{currency_symbol}} {{total_amount_formatted}}', true],
                    ])
                    . '<tr><td style="padding:0 48px 48px;font-size:12px;line-height:1.8;color:#9b8f7e;text-align:center;font-style:italic;">{{payment_policy}}</td></tr>'
            ),
        ],
        // Staff changed a booking (Edit booking / Modify, "Email the guest" ticked). {{changes_html}} is the list of
        // what changed (old -> new), filled per send; before this template existed the email was fixed wording.
        'booking_modified' => [
            'name'    => 'Booking Updated',
            'subject' => 'Booking Updated — {{site_name}} · {{booking_reference}}',
            'html'    => hotel_premium_email_html(
                'Your booking has been updated — Reference: {{booking_reference}}',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0;">Your booking with <strong>{{site_name}}</strong> has been updated by our team. Please review the details below.</p>'
                )
                    . '<tr><td style="padding:0 48px 24px;">{{changes_html}}</td></tr>'
                    . '<tr><td style="padding:0 48px 16px;">{{group_rooms_block}}</td></tr>'
                    . hotel_premium_email_summary_rows('Updated Booking Details', [
                        ['Reference',  '{{booking_reference}}'],
                        ['Room',       '{{room_name}}'],
                        ['Check-in',   '{{check_in_date_formatted}}'],
                        ['Check-out',  '{{check_out_date_formatted}}'],
                        ['Nights',     '{{number_of_nights}}'],
                        ['Guests',     '{{number_of_guests}}'],
                        ['Total',      '{{currency_symbol}} {{total_amount_formatted}}', true],
                    ])
                    // "Includes VAT and tourism levy" under the Total, as the fixed wording printed (rh_booking_tax_rows_html).
                    . '<tr><td style="padding:0 48px 16px;">{{tax_rows_html}}</td></tr>'
                    . '<tr><td style="padding:0 48px 48px;font-size:12px;line-height:1.8;color:#9b8f7e;text-align:center;font-style:italic;">Check-in from {{check_in_time}} &middot; Check-out by {{check_out_time}}. Questions about these changes? Contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a>.</td></tr>'
            ),
        ],
        /* ── Quotation emails ────────────────────────────────────── */
        'tentative_quotation' => [
            'name'    => 'Room Quotation Email',
            'subject' => 'Your Stay Quotation — {{site_name}} · {{quotation_reference}}',
            'html'    => hotel_premium_email_html(
                'Your stay quotation {{quotation_reference}} from {{site_name}} is ready',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">Please find your stay quotation from <strong>{{site_name}}</strong>. Your quotation PDF is attached for review.</p>'
                        . '<p style="margin:0;">{{quotation_notes}}</p>'
                )
                    . hotel_premium_email_summary_rows('Quotation Summary', [
                        ['Quote Reference',   '{{quotation_reference}}'],
                        ['Booking Reference', '{{booking_reference}}'],
                        ['Room',              '{{room_name}}'],
                        ['Check-in',          '{{check_in_date}}'],
                        ['Check-out',         '{{check_out_date}}'],
                        ['Valid Until',        '{{valid_until}}'],
                        ['Total',             '{{total_amount}}', true],
                    ])
            ),
        ],
        'tentative_quotation_document' => [
            'name'    => 'Room Quotation PDF',
            'subject' => 'Room Quotation Document',
            'html'    => hotel_default_room_quotation_document_html(),
        ],
        'conference_quotation' => [
            'name'    => 'Conference Quotation Email',
            'subject' => 'Conference Quotation — {{site_name}} · {{inquiry_reference}}',
            'html'    => hotel_premium_email_html(
                'Conference quotation {{quotation_reference}} from {{site_name}}',
                hotel_premium_email_body(
                    '{{contact_person}}',
                    '<p style="margin:0 0 16px;">Your conference quotation from <strong>{{site_name}}</strong> is ready. The quotation PDF is attached for your records.</p>'
                        . '<p style="margin:0;">{{quotation_notes}}</p>'
                )
                    . hotel_premium_email_summary_rows('Conference Quotation', [
                        ['Inquiry Reference', '{{inquiry_reference}}'],
                        ['Quote Reference',   '{{quotation_reference}}'],
                        ['Company',           '{{company_name}}'],
                        ['Conference Room',   '{{conference_room}}'],
                        ['Event Date',        '{{event_date}}'],
                        ['Attendees',         '{{attendees}}'],
                        ['Valid Until',        '{{valid_until}}'],
                        ['Total',             '{{total_amount}}', true],
                    ]),
                '{{guest_email}}'
            ),
        ],
        'conference_quotation_document' => [
            'name'    => 'Conference Quotation PDF',
            'subject' => 'Conference Quotation Document',
            'html'    => hotel_default_conference_quotation_document_html(),
        ],
        'event_quotation' => [
            'name'    => 'Event Quotation Email',
            'subject' => 'Event Quotation — {{site_name}} · {{quotation_reference}}',
            'html'    => hotel_premium_email_html(
                'Your event quotation {{quotation_reference}} from {{site_name}}',
                hotel_premium_email_body(
                    '{{recipient_name}}',
                    '<p style="margin:0 0 16px;">Your event quotation from <strong>{{site_name}}</strong> is ready. Please find the quotation PDF attached.</p>'
                        . '<p style="margin:0;">{{quotation_notes}}</p>'
                )
                    . hotel_premium_email_summary_rows('Event Quotation', [
                        ['Quote Reference', '{{quotation_reference}}'],
                        ['Event',           '{{event_title}}'],
                        ['Date',            '{{event_date}}'],
                        ['Time',            '{{event_time}}'],
                        ['Location',        '{{event_location}}'],
                        ['Attendees',       '{{attendee_count}}'],
                        ['Valid Until',      '{{valid_until}}'],
                        ['Total',           '{{total_amount}}', true],
                    ]),
                '{{guest_email}}'
            ),
        ],
        'event_quotation_document' => [
            'name'    => 'Event Quotation PDF',
            'subject' => 'Event Quotation Document',
            'html'    => hotel_default_event_quotation_document_html(),
        ],
        /* ── Credit note ─────────────────────────────────────────── */
        'credit_note' => [
            'name'    => 'Credit Note Email',
            'subject' => 'Credit Note {{credit_note_number}} — {{site_name}}',
            'html'    => hotel_premium_email_html(
                'Credit note {{credit_note_number}} has been issued to your account',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">A credit note has been issued to your account with <strong>{{site_name}}</strong>. The credit note PDF is attached for your records.</p>'
                        . '<p style="margin:0;">Please quote <strong>{{credit_note_number}}</strong> when making your next booking. This credit note is non-transferable and cannot be exchanged for cash.</p>'
                )
                    . hotel_premium_email_summary_rows('Credit Note Summary', [
                        ['Credit Note No.',   '{{credit_note_number}}'],
                        ['Face Value',        '{{amount}}'],
                        ['Reason',            '{{reason}}'],
                        ['Valid Until',        '{{expires_at}}'],
                        ['Available Balance', '{{balance}}', true],
                    ])
            ),
        ],
        'credit_note_document' => [
            'name'    => 'Credit Note PDF',
            'subject' => 'Credit Note Document',
            'html'    => hotel_default_credit_note_document_html(),
        ],
        /* ── Refund notification ─────────────────────────────────── */
        'refund_notification' => [
            'name'    => 'Refund Notification Email',
            'subject' => 'Refund Issued — {{site_name}} · {{refund_reference}}',
            'html'    => hotel_premium_email_html(
                'A refund of {{currency_symbol}} {{refund_amount_formatted}} has been issued — {{refund_reference}}',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">We are writing to confirm that a refund has been issued on your account with <strong>{{site_name}}</strong>.</p>'
                        . '<p style="margin:0 0 16px;">The refund will be processed through your original payment method. Please allow 3&ndash;5 business days for the funds to appear in your account.</p>'
                        . '<p style="margin:0;">If you have any questions about this refund, please contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a>.</p>'
                )
                    . hotel_premium_email_summary_rows('Refund Details', [
                        ['Refund Reference',  '{{refund_reference}}'],
                        ['Booking Reference', '{{booking_reference}}'],
                        ['Reason',            '{{refund_reason_display}}'],
                        ['Date Issued',       '{{refund_date_formatted}}'],
                        ['Refund Amount',     '{{currency_symbol}} {{refund_amount_formatted}}', true],
                    ])
            ),
        ],
        /* ── Receipt ─────────────────────────────────────────────── */
        'payment_receipt' => [
            'name'    => 'Payment Receipt Email',
            'subject' => 'Payment Receipt {{receipt_number}} — {{site_name}}',
            // The receipt_details_html tag = the receipt itself (details, VAT / levy / tip, REFUND / CORRECTED banner,
            // whole-group block, footer), built per payment by receipt_email_details_html() (owner 2026-11-26).
            'html'    => hotel_premium_email_html(
                'Your receipt {{receipt_number}} from {{site_name}}',
                hotel_premium_email_body(
                    '{{guest_name}}',
                    '<p style="margin:0 0 16px;">Here is your receipt {{receipt_number}} from <strong>{{site_name}}</strong>. A PDF copy is attached for your records.</p>'
                        . '<p style="margin:0;">Questions? Contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a>.</p>'
                )
                    . '{{receipt_details_html}}'
            ),
        ],
        'payment_receipt_document' => [
            'name'    => 'Payment Receipt PDF',
            'subject' => 'Payment Receipt Document',
            'html'    => hotel_default_receipt_document_html(),
        ],
        'payment_invoice_document' => [
            'name'    => 'Room Invoice PDF',
            'subject' => 'Invoice Document',
            'html'    => hotel_default_payment_invoice_document_html(),
        ],
        'conference_invoice_document' => [
            'name'    => 'Conference Invoice PDF',
            'subject' => 'Conference Invoice Document',
            'html'    => hotel_default_conference_invoice_document_html(),
        ],
    ];

    /* ── Automated overdue-payment reminders (includes/auto-scheduler.php) ──
       Polite -> firm -> final. Same premium shell as every other template. */
    $reminderTone = [
        1 => [
            'name'    => 'Payment Reminder 1 - Friendly',
            'subject' => 'A gentle reminder: balance due on {{account_reference}} — {{site_name}}',
            'pre'     => 'A friendly reminder about your outstanding balance of {{currency_symbol}} {{amount_due}}',
            'intro'   => '<p style="margin:0 0 16px;">Thank you for choosing <strong>{{site_name}}</strong>. We hope everything went well. Our records show an outstanding balance of <strong>{{currency_symbol}} {{amount_due}}</strong> on <strong>{{account_reference}}</strong>, which was due on <strong>{{due_date}}</strong>.</p>'
                . '<p style="margin:0 0 16px;">If you have already paid, thank you &mdash; please reply with your proof of payment so we can update our records. Otherwise, we would be grateful if you could settle the balance at your earliest convenience. Your invoice is attached for reference.</p>',
        ],
        2 => [
            'name'    => 'Payment Reminder 2 - Firm',
            'subject' => 'Second reminder: overdue balance on {{account_reference}} — {{site_name}}',
            'pre'     => 'Second reminder: {{currency_symbol}} {{amount_due}} is now {{days_overdue}} days overdue',
            'intro'   => '<p style="margin:0 0 16px;">We wrote to you recently about the outstanding balance on <strong>{{account_reference}}</strong>. We have not yet received payment, and <strong>{{currency_symbol}} {{amount_due}}</strong> is now <strong>{{days_overdue}} days</strong> past its due date of <strong>{{due_date}}</strong>.</p>'
                . '<p style="margin:0 0 16px;">Please arrange payment within the next 48 hours, or contact us right away if there is a problem we can help with. Your invoice is attached again for reference.</p>',
        ],
        3 => [
            'name'    => 'Payment Reminder 3 - Final',
            'subject' => 'Final reminder: overdue balance on {{account_reference}} — {{site_name}}',
            'pre'     => 'Final reminder: {{currency_symbol}} {{amount_due}} is {{days_overdue}} days overdue',
            'intro'   => '<p style="margin:0 0 16px;"><span style="color:#b0552b;font-weight:600;">This is our final reminder.</span> The balance of <strong>{{currency_symbol}} {{amount_due}}</strong> on <strong>{{account_reference}}</strong> is <strong>{{days_overdue}} days</strong> overdue (due {{due_date}}).</p>'
                . '<p style="margin:0 0 16px;">Unless we receive payment, or hear from you to agree a payment plan, within 7 days, we will have to refer this account to our management for further action. We would much prefer to resolve this with you directly &mdash; please get in touch today. Your invoice is attached.</p>',
        ],
    ];
    foreach ($reminderTone as $n => $tone) {
        $defaults['payment_reminder_' . $n] = [
            'name'    => $tone['name'],
            'subject' => $tone['subject'],
            'html'    => hotel_premium_email_html(
                $tone['pre'],
                hotel_premium_email_body('{{guest_name}}', $tone['intro'])
                    . hotel_premium_email_summary_rows('Account Summary', [
                        ['Account',      '{{account_reference}}'],
                        ['Invoice',      '{{invoice_number}}'],
                        ['Due date',     '{{due_date}}'],
                        ['Days overdue', '{{days_overdue}}'],
                        ['Amount due',   '{{currency_symbol}} {{amount_due}}', true],
                    ])
                    . '<tr><td style="padding:0 48px 32px;font-size:13px;line-height:1.8;color:#5c5549;">{{pay_instructions}}</td></tr>'
                    . '<tr><td style="padding:0 48px 48px;font-size:12px;line-height:1.8;color:#9b8f7e;text-align:center;font-style:italic;">Questions? Contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a> &middot; {{phone_main}}.</td></tr>'
            ),
        ];
    }
    $defaults['quotation_expiry_reminder'] = [
        'name'    => 'Quotation Expiry Reminder',
        'subject' => 'Your quotation {{quote_reference}} expires {{valid_until}} — {{site_name}}',
        'html'    => hotel_premium_email_html(
            'Your quotation {{quote_reference}} is about to expire',
            hotel_premium_email_body(
                '{{guest_name}}',
                '<p style="margin:0 0 16px;">Just a quick note that your quotation <strong>{{quote_reference}}</strong> from <strong>{{site_name}}</strong> is valid until <strong>{{valid_until}}</strong> ({{days_left}}).</p>'
                    . '<p style="margin:0;">To secure your booking at the quoted price, simply reply to this email or contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a> &middot; {{phone_main}}.</p>'
            )
                . hotel_premium_email_summary_rows('Quotation', [
                    ['Reference',   '{{quote_reference}}'],
                    ['Valid until', '{{valid_until}}'],
                    ['Total',       '{{currency_symbol}} {{quote_total}}', true],
                ])
                . '<tr><td style="padding:0 0 24px;"></td></tr>'
        ),
    ];

    // Payment reminders before arrival (owner 2026-11-25, includes/auto-email-jobs.php rh_job_prearrival_payment_reminders):
    // one per stage (days before check-in) while a confirmed booking still owes money.
    $defaults['prearrival_payment_reminder'] = [
        'name'    => 'Payment reminder before arrival',
        'subject' => 'Payment reminder: balance due before your arrival on {{check_in_date_formatted}} — {{booking_reference}}',
        'html'    => hotel_premium_email_html(
            'Your stay begins in {{days_until_arrival}}: {{balance_due}} still to pay',
            hotel_premium_email_body(
                '{{guest_name}}',
                '<p style="margin:0 0 16px;">We look forward to welcoming you to <strong>{{site_name}}</strong> in {{days_until_arrival}}, on <strong>{{check_in_date_formatted}}</strong>. Our records show a balance of <strong>{{balance_due}}</strong> still to pay on booking <strong>{{booking_reference}}</strong>.</p>'
                    . '<p style="margin:0 0 16px;">Please settle the balance before you arrive, as set out in our payment policy below. If you have already paid, thank you &mdash; please reply with your proof of payment so we can update our records.</p>'
            )
                . hotel_premium_email_summary_rows('Booking Summary', [
                    ['Booking',            '{{booking_reference}}'],
                    ['Room',               '{{room_name}}'],
                    ['Check-in',           '{{check_in_date_formatted}}'],
                    ['Days until arrival', '{{days_until_arrival}}'],
                    ['Total',              '{{total_amount}}'],
                    ['Paid so far',        '{{amount_paid}}'],
                    ['Balance due',        '{{balance_due}}', true],
                ])
                . '<tr><td style="padding:0 48px 16px;">{{group_rooms_block}}</td></tr>'
                . '<tr><td style="padding:0 48px 24px;font-size:13px;line-height:1.8;color:#5c5549;">{{pay_instructions}}</td></tr>'
                . '<tr><td style="padding:0 48px 24px;font-size:12px;line-height:1.8;color:#5c5549;">{{payment_policy}}</td></tr>'
                . '<tr><td style="padding:0 48px 48px;font-size:12px;line-height:1.8;color:#9b8f7e;text-align:center;font-style:italic;">Questions? Contact us at <a href="mailto:{{contact_email}}" style="color:#524b3f;">{{contact_email}}</a> &middot; {{phone_main}}.</td></tr>'
        ),
    ];

    // Keep an in-memory copy so admin reset/revert actions can use the exact same defaults.
    $GLOBALS['hotel_booking_template_defaults'] = $defaults;

    foreach ($defaults as $key => $def) {
        $existing = getBookingEmailTemplateConfig($key, []);
        if (empty($existing['subject']) || empty($existing['html_body'])) {
            upsertBookingEmailTemplateConfig($key, $def['name'], $def['subject'], $def['html'], '', 1);
        }
    }
}

if (!function_exists('hotel_booking_template_defaults_map')) {
    /**
     * Return the canonical booking template defaults map used for seeding and resets.
     *
     * @return array<string, array{name: string, subject: string, html: string}>
     */
    function hotel_booking_template_defaults_map(): array
    {
        $defaults = $GLOBALS['hotel_booking_template_defaults'] ?? null;
        if (is_array($defaults) && $defaults !== []) {
            return $defaults;
        }

        if (function_exists('ensureBookingEmailTemplateDefaults')) {
            ensureBookingEmailTemplateDefaults();
        }

        $seededDefaults = $GLOBALS['hotel_booking_template_defaults'] ?? [];
        return is_array($seededDefaults) ? $seededDefaults : [];
    }
}

if (!function_exists('resetBookingEmailTemplatesToDefaults')) {
    /**
     * Force reset every booking email/PDF template to the built-in defaults.
     *
     * @return array{success: bool, message: string, updated?: int}
     */
    function resetBookingEmailTemplatesToDefaults(bool $preserveActivationState = true): array
    {
        if (!function_exists('ensureBookingEmailTemplatesTable') || !function_exists('upsertBookingEmailTemplateConfig') || !function_exists('getBookingEmailTemplateConfig')) {
            return [
                'success' => false,
                'message' => 'Booking template storage is not available.',
            ];
        }

        if (!ensureBookingEmailTemplatesTable()) {
            return [
                'success' => false,
                'message' => 'Booking template table could not be prepared.',
            ];
        }

        $defaults = hotel_booking_template_defaults_map();
        if ($defaults === []) {
            return [
                'success' => false,
                'message' => 'Built-in booking template defaults were not available.',
            ];
        }

        $updatedCount = 0;
        foreach ($defaults as $templateKey => $templateDefaults) {
            $existing = getBookingEmailTemplateConfig($templateKey, []);
            $isActive = 1;
            if ($preserveActivationState && isset($existing['is_active'])) {
                $isActive = (int)$existing['is_active'] === 1 ? 1 : 0;
            }

            $saved = upsertBookingEmailTemplateConfig(
                $templateKey,
                (string)$templateDefaults['name'],
                (string)$templateDefaults['subject'],
                (string)$templateDefaults['html'],
                '',
                $isActive
            );

            if (!$saved) {
                return [
                    'success' => false,
                    'message' => 'Failed to reset template: ' . $templateKey,
                ];
            }

            $updatedCount++;
        }

        return [
            'success' => true,
            'message' => 'Booking templates reset to defaults.',
            'updated' => $updatedCount,
        ];
    }
}

/**
 * Build booking email variables
 */
function buildBookingEmailVariables(array $booking, ?array $room = null, array $extra = [])
{
    global $email_site_name, $email_site_url, $email_from_email, $pdo;

    $currency = getSetting('currency_symbol');
    $roomTypeName = $room['name'] ?? ($booking['room_name'] ?? '');
    $roomAssignment = '';
    if (!empty($booking['id']) && function_exists('getBookingRoomLabel')) {
        $roomAssignment = getBookingRoomLabel((int)$booking['id']);
    }
    $displayRoomName = $roomAssignment !== '' ? trim($roomTypeName . ' - ' . $roomAssignment) : $roomTypeName;
    // One party in rooms of different types: list every room with its type (set by includes/mixed-booking.php).
    if (!empty($booking['rooms_summary'])) {
        $displayRoomName = (string)$booking['rooms_summary'];
        $roomAssignment = '';
    }

    $occupancyType = (string)($booking['occupancy_type'] ?? '');
    $occupancyLabel = $occupancyType !== '' ? rh_occupancy_tier_label($occupancyType, isset($room['max_guests']) ? (int)$room['max_guests'] : null) : '';
    // Rate plan money vars of one booking row (also used below to fill them from the stored row of a single room).
    $planMoneyVars = static function (array $b): array {
        $n = max(1, (int)($b['number_of_nights'] ?? 1));
        return [
            'rate_plan_discount_formatted' => isset($b['rate_plan_discount']) && (float)$b['rate_plan_discount'] > 0
                ? number_format((float)$b['rate_plan_discount'] * $n, 0) : '',
            // A negative rate_plan_discount is a surcharge, already inside the room rate (shown for information only).
            'rate_plan_surcharge_formatted' => isset($b['rate_plan_discount']) && (float)$b['rate_plan_discount'] < -BALANCE_TOLERANCE
                ? number_format(-(float)$b['rate_plan_discount'] * $n, 0) : '',
            'package_total_formatted' => isset($b['package_total']) && (float)$b['package_total'] > 0
                ? number_format((float)$b['package_total'], 0) : '',
        ];
    };

    $vars = [
        'site_name' => $email_site_name,
        'site_url' => $email_site_url,
        'contact_email' => $email_from_email ?: getSetting('email_main', ''),
        'phone_main' => getSetting('phone_main', ''),
        'currency_symbol' => $currency,
        'payment_policy' => rh_email_payment_policy_html(),
        'check_in_time' => getSetting('check_in_time', '2:00 PM'),
        'check_out_time' => getSetting('check_out_time', '11:00 AM'),
        'booking_reference' => $booking['booking_reference'] ?? '',
        'guest_name' => $booking['guest_name'] ?? '',
        'guest_email' => $booking['guest_email'] ?? '',
        'guest_phone' => $booking['guest_phone'] ?? '',
        'room_name' => $displayRoomName,
        'room_assignment' => $roomAssignment,
        'room_numbers' => $roomAssignment,
        'occupancy_type' => $occupancyLabel,
        'check_in_date_formatted' => !empty($booking['check_in_date']) ? date('F j, Y', strtotime($booking['check_in_date'])) : '',
        'check_out_date_formatted' => !empty($booking['check_out_date']) ? date('F j, Y', strtotime($booking['check_out_date'])) : '',
        'number_of_nights' => (string)($booking['number_of_nights'] ?? ''),
        'number_of_guests' => (string)($booking['number_of_guests'] ?? ''),
        'adult_guests' => (string)($booking['adult_guests'] ?? max(1, ((int)($booking['number_of_guests'] ?? 1)) - (int)($booking['child_guests'] ?? 0))),
        'child_guests' => (string)($booking['child_guests'] ?? 0),
        // A live hold without a time (bookings never expire) says so in plain words instead of an empty "Hold Expires".
        'tentative_expires_at_formatted' => !empty($booking['tentative_expires_at']) ? date('F j, Y g:i A', strtotime((string)$booking['tentative_expires_at']))
            : ((string)($booking['status'] ?? '') === 'tentative' ? RH_HOLD_NO_EXPIRY_TEXT : ''),
        'tentative_status' => ucfirst((string)($booking['status'] ?? '')),
        // The % only means something for a percent rule; a fixed-amount booking has no % to print.
        'child_price_multiplier' => (($booking['child_charge_mode'] ?? 'percent') === 'fixed') ? '' : (string)($booking['child_price_multiplier'] ?? getSetting('booking_child_price_multiplier', getSetting('child_guest_price_multiplier', 50))),
        'child_charge_rule' => function_exists('rh_child_charge_label') ? rh_child_charge_label($booking, (string)getSetting('currency_symbol', 'MWK'), null, max(1, (int)($booking['rooms_in_group'] ?? 1))) : '',
        'child_supplement_total_formatted' => isset($booking['child_supplement_total']) ? number_format((float)$booking['child_supplement_total'], 0) : number_format(0, 0),
        // Guest-facing total = what is actually owed (VAT + levy included)
        'total_amount_formatted' => isset($booking['total_amount']) ? number_format((float)rh_booking_owed($booking)['owed'], 0) : '',
        'special_requests' => $booking['special_requests'] ?? '',
        'cancellation_reason' => $extra['cancellation_reason'] ?? '',
        'rate_plan_label' => $booking['rate_plan_label'] ?? '',
    ] + $planMoneyVars($booking);

    // ── Booking packages / extras ────────────────────────────────────────────
    $packagesHtml = '';
    $bookingId = (int)($booking['id'] ?? 0);
    if ($bookingId > 0 && isset($pdo)) {
        try {
            $pkgStmt = $pdo->prepare(
                'SELECT package_name, price_type, price_amount, quantity, total_cost
                 FROM booking_packages WHERE booking_id = ? ORDER BY id ASC'
            );
            $pkgStmt->execute([$bookingId]);
            $pkgRows = $pkgStmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($pkgRows)) {
                $summaryRows = [];
                // "Breakfast (MWK 50,000 per night × 2 nights)": units from the saved price and total (owner 2026-11-26).
                $pkgMoney = static function (float $v) use ($currency): string {
                    return $currency . ' ' . number_format($v, 0);
                };
                foreach ($pkgRows as $pkg) {
                    $label       = htmlspecialchars($pkg['package_name']);
                    $costFmt     = $currency . ' ' . number_format((float)$pkg['total_cost'], 0);
                    $detail      = ' (' . htmlspecialchars(rh_pkg_label($pkg, (int)($booking['number_of_nights'] ?? 0), $pkgMoney, false, (string)$currency)) . ')';
                    $summaryRows[] = [$label . $detail, $costFmt];
                }
                if (function_exists('hotel_premium_email_summary_rows')) {
                    $packagesHtml = hotel_premium_email_summary_rows('Extras & Packages', $summaryRows);
                }
            }
        } catch (\Throwable $e) {
            error_log('buildBookingEmailVariables packages query error: ' . $e->getMessage());
        }
    }
    $vars['packages_html'] = $packagesHtml;

    // ── VAT / Levy tax vars ─────────────────────────────────────────────
    $vatEnabled   = in_array(getSetting('vat_enabled'), ['1', 1, true, 'true', 'on'], true);
    $levyEnabled  = in_array(getSetting('tourism_levy_enabled'), ['1', 1, true, 'true', 'on'], true);
    $vatRateVal   = $vatEnabled ? (float)getSetting('vat_rate') : 0.0;
    $vatNumVal    = (string)getSetting('vat_number', '');
    $vatAmtVal    = (float)($booking['vat_amount'] ?? (isset($booking['total_amount']) ? vat_components((float)$booking['total_amount'])['vat'] : 0.0));
    // Use booking levy percent, fall back to site setting when levy is enabled
    $levyPctVal   = (float)($booking['tourism_levy_percent'] ?? ($levyEnabled ? (float)getSetting('tourism_levy_percent', 0) : 0.0));
    // Fallback when the booking has a rate but the stored amount was 0: total_amount
    // already INCLUDES the levy (net + levy), so extract it rather than add on top.
    $levyAmtVal   = (float)($booking['tourism_levy_amount'] ?? 0.0);
    if ($levyAmtVal === 0.0 && $levyPctVal > 0.0) {
        $taForLevy = (float)($booking['total_amount'] ?? 0);
        $levyAmtVal = round($taForLevy - $taForLevy / (1 + $levyPctVal / 100.0), 2);
    }
    $totalTaxVal  = (float)($booking['total_with_vat'] ?? (vat_mode() === 'inclusive'
        ? (float)($booking['total_amount'] ?? 0) + $levyAmtVal
        : (float)($booking['total_amount'] ?? 0) + $vatAmtVal + $levyAmtVal));
    $vars['vat_number']      = $vatNumVal;
    $vars['vat_rate']        = $vatRateVal > 0.0 ? rh_rate_label($vatRateVal) : '0';
    $vars['vat_amount']      = $vatAmtVal > 0.0 ? vat_document_value($currency . ' ' . number_format($vatAmtVal, 2)) : '—';
    $vars['levy_rate']       = $levyPctVal > 0.0 ? number_format($levyPctVal, 1) : '0';
    $vars['levy_amount']     = $levyAmtVal > 0.0 ? ($currency . ' ' . number_format($levyAmtVal, 2)) : '—';
    $vars['subtotal_amount'] = $currency . ' ' . number_format((float)($booking['total_amount'] ?? 0), 2);
    $vars['total_amount']    = $currency . ' ' . number_format($totalTaxVal, 2);
    $vars['vat_number_html'] = $vatNumVal !== ''
        ? '<p style="margin:8px 0 0;font-size:11px;color:#9b8f7e;text-align:center;">VAT Reg. No.: ' . htmlspecialchars($vatNumVal, ENT_QUOTES, 'UTF-8') . '</p>'
        : '';

    // ── Logo / address vars ─────────────────────────────────────────────
    // Use public HTTPS URL — email clients (Gmail/Outlook) block data: URIs
    $logoSrc  = function_exists('hotel_email_logo_url') ? hotel_email_logo_url() : '';
    $logoHtml = $logoSrc !== ''
        ? '<img src="' . htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars((string)$email_site_name, ENT_QUOTES, 'UTF-8') . '" style="max-width:110px;height:auto;display:block;margin:0 auto;">'
        : '';
    $vars['logo_html']     = $logoHtml;
    $vars['address']       = htmlspecialchars((string)getSetting('hotel_address', getSetting('address', '')), ENT_QUOTES, 'UTF-8');
    $vars['contact_phone'] = htmlspecialchars((string)getSetting('phone_main', ''), ENT_QUOTES, 'UTF-8');

    // Booked rate x nights, rate plan and every room's reference ({{booked_rate_block}}, escaped HTML), read from the
    // STORED rows of the booking's party: the same lines invoices and History print (includes/booked-rate.php), never
    // today's price. The public callers pass party totals without the rate plan columns, so the plan label (and, for a
    // single room, its money vars) is filled from the stored row when the caller did not pass it. '' without an id.
    $vars['booked_rate_block'] = '';
    if ($bookingId > 0 && isset($pdo) && $pdo instanceof PDO) {
        try { // information only: a fault here must never stop the email
            $brRows = rh_email_booked_rate_rows($pdo, $bookingId);
            $brSelf = null;
            foreach ($brRows as $brRow) {
                if ((int)($brRow['id'] ?? 0) === $bookingId) {
                    $brSelf = $brRow;
                }
            }
            if ($brSelf !== null) {
                if (!array_key_exists('rate_plan_label', $booking)) {
                    // Every plan in the party (rooms of a mixed party can be on different plans), e.g. "Early Bird, Corporate".
                    $vars['rate_plan_label'] = implode(', ', array_values(array_unique(array_filter(array_map(static function ($r): string {
                        return trim((string)($r['rate_plan_label'] ?? ''));
                    }, $brRows), 'strlen'))));
                }
                // One room only: a group's money vars would be one room's figure under the party's total.
                if (count($brRows) === 1) {
                    $brFill = $booking;
                    foreach (['rate_plan_discount', 'package_total'] as $brKey) {
                        if (!array_key_exists($brKey, $booking)) {
                            $brFill[$brKey] = $brSelf[$brKey] ?? null;
                        }
                    }
                    $vars = $planMoneyVars($brFill) + $vars;
                }
            }
            $vars['booked_rate_block'] = rh_email_booked_rate_block(
                $brRows,
                $bookingId,
                (float)rh_booking_owed($booking)['owed'],
                (string)$currency,
                is_array($booking['all_references'] ?? null) ? $booking['all_references'] : []
            );
        } catch (\Throwable $e) {
            $vars['booked_rate_block'] = '';
            error_log('buildBookingEmailVariables booked rate block: ' . $e->getMessage());
        }
    }

    // {{group_rooms_block}} (Bundle B, owner 2026-11-19): every room of the booking's group with its own dates, the
    // occupant's name when entered and its booked rate x nights; a cancelled / no-show room with its state and any fee
    // kept, never as payable (includes/group-room-list.php). Escaped HTML; '' for a booking outside a group.
    $vars['group_rooms_block'] = '';
    if ($bookingId > 0 && isset($pdo) && $pdo instanceof PDO) {
        $vars['group_rooms_block'] = rh_grl_block($pdo, $bookingId, ['money' => true])['html'];
    }

    // Guest-supplied text goes into HTML email bodies: escape it here once so a name or request
    // like "<a href=...>" can never inject markup/links into mail sent from the hotel's address.
    // (renderBookingEmailTemplate() decodes the entities again for the plain-text subject/body.)
    foreach (['guest_name', 'guest_email', 'guest_phone', 'room_name', 'room_assignment', 'room_numbers', 'special_requests', 'rate_plan_label'] as $userKey) {
        $vars[$userKey] = htmlspecialchars((string)$vars[$userKey], ENT_QUOTES, 'UTF-8');
    }
    if (isset($extra['cancellation_reason'])) {
        $extra['cancellation_reason'] = htmlspecialchars((string)$extra['cancellation_reason'], ENT_QUOTES, 'UTF-8');
    }

    // Cancellation policy (bookings made under one): {{cancellation_policy_text}} = the fine print STORED on the booking
    // (escaped HTML), {{cancellation_fee_charged}} = "Cancellation fee charged: MWK X" once it is cancelled with a fee.
    // Both '' for a booking without a policy, so its emails are unchanged.
    $cpText = function_exists('rh_booking_policy_text') ? rh_booking_policy_text($booking) : '';
    $vars['cancellation_policy_text'] = $cpText !== '' ? rh_cancel_policy_html($cpText) : '';
    $vars['cancellation_fee_charged'] = '';
    if ($cpText !== '' && $bookingId > 0 && isset($pdo)) {
        try {
            $cfSt = $pdo->prepare('SELECT status, cancellation_retained_amount FROM bookings WHERE id = ?');
            $cfSt->execute([$bookingId]);
            $cf = $cfSt->fetch(PDO::FETCH_ASSOC) ?: [];
            if (($cf['status'] ?? '') === 'cancelled' && round((float)($cf['cancellation_retained_amount'] ?? 0), 2) > BALANCE_TOLERANCE) {
                $vars['cancellation_fee_charged'] = htmlspecialchars('Cancellation fee charged: ' . $currency . ' ' . number_format((float)$cf['cancellation_retained_amount'], 2), ENT_QUOTES, 'UTF-8');
            }
        } catch (\Throwable $e) {
            error_log('buildBookingEmailVariables cancellation fee: ' . $e->getMessage());
        }
    }

    return array_merge($vars, $extra);
}

/**
 * Cancellation policy blocks for a booking email (HTML): the stored fine print and, on the cancelled email, the fee
 * charged. '' when the booking has no policy. $vars: buildBookingEmailVariables() result.
 */
function rh_email_cancel_policy_blocks(array $vars, bool $withFee = false): string
{
    $html = '';
    if ($withFee && (string)($vars['cancellation_fee_charged'] ?? '') !== '') {
        $html .= '<p style="margin:16px 0 0;font-weight:bold;color:#5C4A32;">' . (string)$vars['cancellation_fee_charged'] . '</p>'; // already escaped
    }
    if ((string)($vars['cancellation_policy_text'] ?? '') !== '') {
        $html .= '<div style="background:#FDF6EC;padding:15px;border-left:4px solid #8B7355;border-radius:5px;margin:20px 0;">'
            . '<h3 style="color:#5C4A32;margin-top:0;text-align:left;">Cancellation policy</h3>' . (string)$vars['cancellation_policy_text'] . '</div>';
    }
    return $html;
}

/**
 * A group's LEAD room, passed as its own stored row (Confirm, Resend confirmation / received, bulk resend), lifted to the
 * party's totals so the "your booking" emails print what the whole party owes, as the emails sent when the party was
 * booked do (booking.php / create-booking.php pass party totals) and as the group invoice does. Sums total_with_vat,
 * amount_due, total_amount, vat_amount, tourism_levy_amount, child_supplement_total and the guest counts over
 * rh_email_booked_rate_rows() (the party's live rooms) and adds all_references. Unchanged when: not a lead (a member's
 * email stays its own room), one live room, the caller already passed party totals (its owed differs from the stored
 * row's), or a read fails. Read-only. Never used for per-room emails (invoice, receipt, cancellation, reminders).
 */
function rh_email_party_booking(PDO $pdo, array $booking): array
{
    $id = (int)($booking['id'] ?? 0);
    if ($id <= 0 || !empty($booking['all_references']) || !empty($booking['primary_booking_id'])) {
        return $booking;
    }
    $rows = rh_email_booked_rate_rows($pdo, $id);
    if (count($rows) < 2) {
        return $booking;
    }
    $self = null;
    foreach ($rows as $r) {
        if ((int)($r['id'] ?? 0) === $id) {
            $self = $r;
        }
    }
    $tol = defined('BALANCE_TOLERANCE') ? (float)BALANCE_TOLERANCE : 0.01;
    if ($self === null || !empty($self['primary_booking_id'])
        || abs((float)rh_booking_owed($booking)['owed'] - (float)rh_booking_owed($self)['owed']) > $tol) {
        return $booking;
    }
    $sum = ['total_with_vat' => 0.0, 'total_amount' => 0.0, 'vat_amount' => 0.0, 'tourism_levy_amount' => 0.0, 'child_supplement_total' => 0.0];
    $guests = ['number_of_guests' => 0, 'adult_guests' => 0, 'child_guests' => 0];
    $refs = [];
    $childRooms = 0;
    foreach ($rows as $r) {
        $sum['total_with_vat'] += (float)rh_booking_owed($r)['owed'];
        foreach (['total_amount', 'vat_amount', 'tourism_levy_amount', 'child_supplement_total'] as $k) {
            $sum[$k] += (float)($r[$k] ?? 0);
        }
        $children = (int)($r['child_guests'] ?? 0);
        $guests['number_of_guests'] += (int)($r['number_of_guests'] ?? 0);
        $guests['child_guests'] += $children;
        $guests['adult_guests'] += (int)($r['adult_guests'] ?? max(1, (int)($r['number_of_guests'] ?? 1) - $children));
        $childRooms += $children > 0 ? 1 : 0;
        $refs[] = (string)($r['booking_reference'] ?? '');
    }
    foreach ($sum as $k => $v) {
        $booking[$k] = round($v, 2);
    }
    $booking['amount_due'] = $booking['total_with_vat'];
    foreach ($guests as $k => $v) {
        $booking[$k] = $v;
    }
    $booking['rooms_in_group'] = max(1, $childRooms);
    $booking['all_references'] = array_values(array_filter($refs, 'strlen'));
    return $booking;
}

/**
 * The live rooms of a booking's party, as stored bookings rows (b.*, room_name = room type, room_label = the room
 * number(s) assigned): rh_booking_group_ids() (not deleted, not cancelled / no-show / expired / checked out), the lead
 * first, then id order. A booking outside a group, or one that is no longer live, gives just its own row.
 * Read-only; a read error gives [].
 */
function rh_email_booked_rate_rows(PDO $pdo, int $bookingId): array
{
    if ($bookingId <= 0) {
        return [];
    }
    $ids = function_exists('rh_booking_group_ids') ? rh_booking_group_ids($pdo, $bookingId) : [];
    if (!$ids) {
        $ids = [$bookingId];
    }
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT b.*, r.name AS room_name FROM bookings b LEFT JOIN rooms r ON r.id = b.room_id
            WHERE b.id IN ($in) AND b.deleted_at IS NULL ORDER BY (b.primary_booking_id IS NULL) DESC, b.id ASC");
        $st->execute(array_values($ids));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        error_log('rh_email_booked_rate_rows: ' . $e->getMessage());
        return [];
    }
    foreach ($rows as $i => $r) {
        try {
            $rows[$i]['room_label'] = function_exists('getBookingRoomLabel') ? trim(getBookingRoomLabel((int)$r['id'])) : '';
        } catch (\Throwable $e) {
            $rows[$i]['room_label'] = '';
        }
    }
    return $rows;
}

/**
 * Rate plan wording of one bookings row, as the invoice words it: "Early Bird - MWK 10,000.00 a night off, already in
 * your rate" / "Festive Season - MWK 5,000.00 a night added, already in your rate" / "Early Bird". '' without a plan.
 * Plain text (not escaped).
 */
function rh_email_rate_plan_text(array $row, string $currency): string
{
    $label = trim((string)($row['rate_plan_label'] ?? ''));
    if ($label === '') {
        return '';
    }
    $d = round((float)($row['rate_plan_discount'] ?? 0), 2);
    if ($d > BALANCE_TOLERANCE) {
        return $label . ' - ' . rh_booked_rate_money($d, $currency) . ' a night off, already in your rate';
    }
    if ($d < -BALANCE_TOLERANCE) {
        return $label . ' - ' . rh_booked_rate_money(-$d, $currency) . ' a night added, already in your rate';
    }
    return $label;
}

/**
 * PURE. The "Your rate" / "Your rooms" block of a guest booking email (escaped HTML, '' when there is nothing to say).
 * $rows: rh_email_booked_rate_rows() (the party's live stored rows); $selfId: the booking the email is about; $owed: the
 * total the email prints (rh_booking_owed); $fallbackRefs: the caller's all_references, used for the room list only
 * when the rows could not be read.
 *  - Your rate: rh_booked_rate_line() guest_text of every room (rh_booked_rate_group_lines: "Room: ..." / "Room 1: ..."),
 *    only when those rooms add up to $owed (BALANCE_TOLERANCE per room); else this room's own line when it alone is
 *    $owed; else no rate line (never a figure that disagrees with the total). Then the rate plan line(s).
 *  - Your rooms: each live room's reference with its room type (and number) when the party has more than one room,
 *    then (Ship Q3, owner 2026-11-18) "Guest: <occupant>" when bookings.room_guest_name is entered and THAT room's own
 *    "d M Y to d M Y (N nights)". In a party of more than one room the rate line names the occupant too
 *    (rh_room_label_with_guest); a room without a name prints its rate line as before.
 */
function rh_email_booked_rate_block(array $rows, int $selfId, float $owed, string $currency, array $fallbackRefs = []): string
{
    if (!function_exists('rh_booked_rate_line')) {
        require_once __DIR__ . '/../includes/booked-rate.php';
    }
    $tol = defined('BALANCE_TOLERANCE') ? (float)BALANCE_TOLERANCE : 0.01;
    $esc = static function (string $s): string {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    };
    $p = static function (string $text) use ($esc): string {
        return '<p style="margin:0 0 6px;color:#5C4A32;text-align:left;">' . $esc($text) . "</p>\n";
    };
    $rows = array_values(array_filter($rows, 'is_array'));

    // Your rate
    $printed = [];
    $rateLines = [];
    if ($rows && $owed > $tol) {
        $lines = [];
        $sum = 0.0;
        $allOk = true;
        $self = null;
        $multi = count($rows) > 1;
        foreach ($rows as $i => $r) {
            $rn = (string)($r['room_name'] ?? '');
            if ($multi && function_exists('rh_room_label_with_guest')) {
                $rn = rh_room_label_with_guest($rn, $r['room_guest_name'] ?? '');
            }
            $br = rh_booked_rate_line($r, null, ['currency' => $currency, 'room_name' => $rn]);
            $lines[$i] = $br;
            $allOk = $allOk && !empty($br['ok']);
            $sum += (float)$br['total'];
            if ((int)($r['id'] ?? 0) === $selfId) {
                $self = $i;
            }
        }
        if ($allOk && abs($sum - $owed) <= $tol * count($rows)) {
            $printed = array_keys($rows);
        } elseif ($self !== null && !empty($lines[$self]['ok']) && abs((float)$lines[$self]['total'] - $owed) <= $tol) {
            $printed = [$self];
        }
        $rateLines = rh_booked_rate_group_lines(array_map(static function ($i) use ($lines) {
            return $lines[$i]['guest_text'];
        }, $printed));
    }
    // Rate plan: the printed rooms, else this booking's own row.
    $planRows = $printed;
    if (!$planRows) {
        foreach ($rows as $i => $r) {
            if ((int)($r['id'] ?? 0) === $selfId) {
                $planRows = [$i];
            }
        }
    }
    $planTexts = [];
    foreach ($planRows as $i) {
        $planTexts[$i] = rh_email_rate_plan_text($rows[$i], $currency);
    }
    $planLines = [];
    $distinct = array_values(array_unique($planTexts));
    if (count($distinct) === 1 && $distinct[0] !== '') {
        $planLines[] = (count($planTexts) > 1 ? 'Rate plan for every room: ' : 'Rate plan: ') . $distinct[0];
    } elseif (count($distinct) > 1) {
        $pos = 0;
        foreach ($planTexts as $i => $t) {
            $pos++;
            if ($t !== '') {
                $planLines[] = 'Rate plan, ' . (count($planTexts) <= 4 ? 'room ' . $pos : trim((string)($rows[$i]['room_name'] ?? 'room'))) . ': ' . $t;
            }
        }
    }

    $html = '';
    if ($rateLines || $planLines) {
        $html .= '<div style="background:#FDF6EC;padding:15px;border-left:4px solid #8B7355;border-radius:5px;margin:20px 0;">' . "\n"
            . '<h3 style="color:#5C4A32;margin-top:0;text-align:left;">Your rate</h3>' . "\n";
        foreach (array_merge($rateLines, $planLines) as $line) {
            $html .= $p($line);
        }
        $html .= "</div>\n";
    }

    // Your rooms (a party of more than one room)
    $refs = [];
    if (count($rows) > 1) {
        foreach ($rows as $r) {
            $refs[] = rh_grl_line($r); // includes/group-room-list.php: the one room line every group email uses
        }
    } elseif (!$rows) {
        $refs = array_map(static function ($r): string {
            return trim((string)$r);
        }, $fallbackRefs);
    }
    $refs = array_values(array_filter($refs, static function (string $r): bool {
        return $r !== '';
    }));
    if (count($refs) > 1) {
        $html .= '<div style="background:#FDF6EC;padding:15px;border-left:4px solid #8B7355;border-radius:5px;margin:20px 0;">' . "\n"
            . '<h3 style="color:#5C4A32;margin-top:0;text-align:left;">Your rooms</h3>' . "\n"
            . $p('Each room has its own booking reference:');
        foreach ($refs as $r) {
            $html .= $p($r);
        }
        $html .= "</div>\n";
    }
    return $html;
}

/**
 * The group room list for a hard-coded email body (Bundle B): rh_grl_block() of the booking the email is about, escaped
 * HTML; $money = add each room's booked rate x nights (only where the email already shows money). '' for a booking
 * outside a group, without an id or on a read error.
 */
function rh_email_group_rooms_html(array $booking, bool $money): string
{
    global $pdo;
    $id = (int)($booking['id'] ?? 0);
    if ($id <= 0 || !($pdo instanceof PDO) || !function_exists('rh_grl_block')) {
        return '';
    }
    return rh_grl_block($pdo, $id, ['money' => $money])['html'];
}

/** Plain-text version of an email block (one line per paragraph / heading) for the text part of the email. */
function rh_email_block_plain(string $html): string
{
    $text = (string)preg_replace('#<(br\s*/?|/p|/h[1-6]|/div|/li)>#i', "\n", $html);
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = array_filter(array_map('trim', preg_split('/\R/', $text) ?: []), static function (string $l): bool {
        return $l !== '';
    });
    return implode("\n", $lines);
}

/**
 * PURE. Whole HTML email -> readable plain text for the text part of the email (what a mail app shows when it
 * cannot show HTML). Drops <head>/<style>/<script>/comments and hidden (display:none) preheaders; paragraph,
 * heading, row and list ends become new lines, table cells a space; a link reads "Text (address)" when the
 * address adds something; entities decoded; blank runs collapsed to one blank line.
 */
function rh_email_html_to_text(string $html): string
{
    if (trim($html) === '') {
        return '';
    }
    $t = (string)preg_replace('#<!--.*?-->#s', '', $html);
    $t = (string)preg_replace('#<(head|style|script|title)\b[^>]*>.*?</\1\s*>#is', '', $t);
    $t = (string)preg_replace('#<(div|span|p|td)\b[^>]*style\s*=\s*("|\')[^"\']*display\s*:\s*none[^"\']*\2[^>]*>.*?</\1\s*>#is', '', $t);
    // Source line breaks and indentation mean nothing in HTML.
    $t = (string)preg_replace('/\s+/u', ' ', $t);
    $t = (string)preg_replace_callback('#<a\b[^>]*\bhref\s*=\s*("|\')(.*?)\1[^>]*>(.*?)</a\s*>#is', static function (array $m): string {
        $href = trim(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $label = trim(html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (!preg_match('#^(https?://|mailto:)#i', $href)) {
            return $m[3];
        }
        $bare = (string)preg_replace('#^(mailto:|tel:)#i', '', $href);
        if ($label === '') {
            return htmlspecialchars($bare, ENT_QUOTES, 'UTF-8');
        }
        if (strcasecmp($label, $href) === 0 || strcasecmp($label, $bare) === 0) {
            return $m[3];
        }
        return $m[3] . ' (' . htmlspecialchars($bare, ENT_QUOTES, 'UTF-8') . ')';
    }, $t);
    $t = (string)preg_replace('#<br\s*/?>#i', "\n", $t);
    $t = (string)preg_replace('#</(p|h[1-6]|div|tr|li|table|ul|ol|blockquote)\s*>#i', "\n", $t);
    $t = (string)preg_replace('#</t[dh]\s*>#i', ' ', $t);
    $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Non-breaking and zero-width characters (preheader padding, &nbsp;) survive trim(): drop them here.
    $t = (string)preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{034F}\x{00AD}]/u', '', $t);
    $t = (string)preg_replace('/[\x{00A0}\t ]+/u', ' ', $t);
    $lines = array_map('trim', preg_split('/\R/u', $t) ?: []);
    $out = [];
    $blank = 0;
    foreach ($lines as $line) {
        if ($line === '') {
            $blank++;
            continue;
        }
        if ($out && $blank > 1) {
            $out[] = '';
        }
        $blank = 0;
        $out[] = $line;
    }
    return implode("\n", $out);
}

/**
 * Payment policy (Hotel Settings) as HTML for an email/PDF: escaped, line breaks kept. $default when none is set.
 */
function rh_email_payment_policy_html(string $default = ''): string
{
    $policy = function_exists('getSetting') ? trim((string)getSetting('payment_policy', '')) : '';
    if ($policy === '') {
        $policy = $default;
    }
    return nl2br(htmlspecialchars($policy, ENT_QUOTES, 'UTF-8'));
}

/**
 * Render booking email template from DB
 */
function renderBookingEmailTemplate(string $templateKey, array $vars)
{
    if (!function_exists('getBookingEmailTemplateConfig')) {
        return null;
    }

    $template = getBookingEmailTemplateConfig($templateKey, []);
    if (empty($template['subject']) || empty($template['html_body']) || (int)($template['is_active'] ?? 1) !== 1) {
        return null;
    }
    // {{payment_policy}} works in every email template, also for senders whose own variables leave it out.
    if (!array_key_exists('payment_policy', $vars)) {
        $vars['payment_policy'] = rh_email_payment_policy_html();
    }
    return rh_render_booking_email_template_row($templateKey, $template, $vars);
}

/**
 * PURE. With no phone number set, a template sentence like "contact us at a@b.c or {{phone_main}}." would read
 * "a@b.c or ." once filled. Drops the joiner and the empty tag (both phone tags) before filling; a phone set = unchanged.
 */
function rh_email_drop_empty_phone(string $s, string $phone): string
{
    if (trim(html_entity_decode($phone, ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== '') {
        return $s;
    }
    return strtr($s, [
        '</a> or {{phone_main}}'         => '</a>',
        '</a> &middot; {{phone_main}}'   => '</a>',
        ' or {{phone_main}}'             => '',
        ' &middot; {{phone_main}}'       => '',
        '</a> or {{contact_phone}}'      => '</a>',
        ' or {{contact_phone}}'          => '',
        '{{contact_phone}}&nbsp;|&nbsp;' => '',
        '{{contact_phone}}  |  '         => '',
    ]);
}

/** " or call <phone>" for the hard-coded email sentences, '' when no phone is set (so no "or call ." is left). */
function rh_email_or_call(): string
{
    $phone = trim((string)getSetting('phone_main', ''));
    return $phone !== '' ? ' or call ' . htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') : '';
}

/**
 * PURE. Fill one booking email template row (subject, html_body, text_body) with $vars and add the blocks a stored
 * template does not place itself (booked rate, cancellation policy). renderBookingEmailTemplate() reads the row.
 */
function rh_render_booking_email_template_row(string $templateKey, array $template, array $vars): array
{
    $phoneSet = trim((string)($vars['phone_main'] ?? '')) !== '' ? (string)$vars['phone_main'] : (string)($vars['contact_phone'] ?? '');
    foreach (['subject', 'html_body', 'text_body'] as $part) {
        if (isset($template[$part]) && is_string($template[$part])) {
            $template[$part] = rh_email_drop_empty_phone($template[$part], $phoneSet);
        }
    }
    // Booking updated: a stored copy seeded before {{tax_rows_html}} existed still prints the VAT / levy line (after the
    // change list), as the fixed wording did. Placed in the template BEFORE the fill, so it is filled in the same pass.
    if ($templateKey === 'booking_modified' && array_key_exists('tax_rows_html', $vars)) {
        $template['html_body'] = rh_booking_modified_ensure_tax_rows((string)$template['html_body']);
        if (!empty($template['text_body']) && strpos((string)$template['text_body'], '{{tax_rows_html}}') === false) {
            $template['text_body'] .= "\n\n{{tax_rows_html}}";
        }
    }
    $replace = [];
    foreach ($vars as $k => $v) {
        $replace['{{' . $k . '}}'] = (string)$v;
    }
    // A block of HTML placed in the plain-text part goes in as plain lines.
    $textReplace = $replace;
    foreach (['{{booked_rate_block}}', '{{group_rooms_block}}', '{{payment_policy}}', '{{quotation_notes}}', '{{tax_rows_html}}'] as $blockKey) {
        if (isset($replace[$blockKey])) {
            $textReplace[$blockKey] = htmlspecialchars(rh_email_block_plain($replace[$blockKey]), ENT_QUOTES, 'UTF-8');
        }
    }

    // Variables arrive HTML-escaped (safe for the HTML body); the subject and plain-text part
    // are not HTML, so decode entities there ("O&#039;Brien" -> "O'Brien").
    $out = [
        'subject' => rh_email_subject_fill((string)$template['subject'], $replace),
        'html_body' => strtr($template['html_body'], $replace),
        'text_body' => !empty($template['text_body']) ? html_entity_decode(strtr($template['text_body'], $textReplace), ENT_QUOTES | ENT_HTML5, 'UTF-8') : ''
    ];
    // Booked rate x nights, rate plan and every room's reference (F10): stored templates are never edited (live data),
    // so when one does not place {{booked_rate_block}} itself the block is added at the end, before the cancellation
    // policy. Only the emails that confirm what was booked; '' (nothing added) when there is nothing to say.
    $brKeys = ['booking_received', 'booking_confirmed', 'tentative_booking_created', 'tentative_booking_converted', 'tentative_quotation'];
    $brBlock = (string)($vars['booked_rate_block'] ?? '');
    if ($brBlock !== '' && in_array($templateKey, $brKeys, true) && strpos((string)$template['html_body'], '{{booked_rate_block}}') === false) {
        $out['html_body'] .= $brBlock;
        if ($out['text_body'] !== '' && strpos((string)$template['text_body'], '{{booked_rate_block}}') === false) {
            $out['text_body'] .= "\n\n" . rh_email_block_plain($brBlock);
        }
    }
    // Group room list (Bundle B): the reminder, cancelled and invoice emails of a group list every room (its own dates,
    // occupant when entered, booked rate x nights; a closed room with its state). Added at the end when the stored
    // template does not place {{group_rooms_block}} itself; '' (nothing added) for a booking outside a group. The
    // booked-rate emails above already list the rooms in "Your rooms".
    $grlKeys = ['booking_reminder', 'booking_cancelled', 'payment_invoice'];
    $grlBlock = (string)($vars['group_rooms_block'] ?? '');
    if ($grlBlock !== '' && in_array($templateKey, $grlKeys, true) && strpos((string)$template['html_body'], '{{group_rooms_block}}') === false) {
        $out['html_body'] .= $grlBlock;
        if ($out['text_body'] !== '' && strpos((string)$template['text_body'], '{{group_rooms_block}}') === false) {
            $out['text_body'] .= "\n\n" . rh_email_block_plain($grlBlock);
        }
    }
    // Cancellation policy: the stored DB templates are never edited (live data). When a booking made under a policy is
    // emailed with a template that does not place {{cancellation_policy_text}} itself, the block is added at the end
    // (booking_cancelled also gets "Cancellation fee charged"). Nothing is added for a booking without a policy.
    $cpKeys = ['booking_received', 'booking_confirmed', 'tentative_booking_created', 'tentative_booking_converted', 'tentative_quotation', 'booking_cancelled'];
    if (in_array($templateKey, $cpKeys, true) && (string)($vars['cancellation_policy_text'] ?? '') !== '') {
        $withFee = $templateKey === 'booking_cancelled' && strpos((string)$template['html_body'], '{{cancellation_fee_charged}}') === false;
        $hasText = strpos((string)$template['html_body'], '{{cancellation_policy_text}}') !== false;
        $add = rh_email_cancel_policy_blocks($hasText ? ['cancellation_fee_charged' => $vars['cancellation_fee_charged'] ?? ''] : $vars, $withFee);
        if ($add !== '') {
            $out['html_body'] .= $add;
            if ($out['text_body'] !== '') {
                $plain = ($withFee && (string)($vars['cancellation_fee_charged'] ?? '') !== '' ? "\n\n" . html_entity_decode((string)$vars['cancellation_fee_charged'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '')
                    . (!$hasText ? "\n\nCancellation policy\n" . trim(html_entity_decode(strip_tags((string)$vars['cancellation_policy_text']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '');
                $out['text_body'] .= $plain;
            }
        }
    }
    // No plain-text version saved: made from the finished HTML (appended blocks included). Never stored.
    if ($out['text_body'] === '') {
        $out['text_body'] = rh_email_html_to_text($out['html_body']);
    }
    return $out;
}

ensureBookingEmailTemplateDefaults();

/**
 * Log cancellation to database
 *
 * @param int $booking_id The booking ID
 * @param string $booking_reference The booking reference
 * @param string $booking_type Type of booking (room/conference)
 * @param string $guest_email Guest email address
 * @param int $cancelled_by Admin user ID who cancelled
 * @param string $cancellation_reason Reason for cancellation
 * @param bool $email_sent Whether email was sent successfully
 * @param string $email_status Email status message
 * @return bool Success status
 */
function logCancellationToDatabase(int $booking_id, string $booking_reference, string $booking_type, string $guest_email, mixed $cancelled_by, string $cancellation_reason = '', bool $email_sent = false, string $email_status = '')
{
    global $pdo;

    // cancellation_log.booking_id is a foreign key to bookings: only room bookings can be logged here.
    // Conference/event/gym cancellations are recorded in the cancellation file log and their own history.
    if ($booking_type !== 'room') {
        return false;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO cancellation_log
            (booking_id, booking_reference, booking_type, guest_email, cancelled_by, cancellation_reason, email_sent, email_status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $booking_id,
            $booking_reference,
            $booking_type,
            $guest_email,
            $cancelled_by,
            $cancellation_reason,
            $email_sent ? 1 : 0,
            $email_status
        ]);
        return true;
    } catch (\Throwable $e) {
        error_log("Failed to log cancellation to database: " . $e->getMessage());
        return false;
    }
}

/**
 * Log cancellation to file
 *
 * @param string $booking_reference The booking reference
 * @param string $booking_type Type of booking (room/conference)
 * @param string $guest_email Guest email address
 * @param string $cancelled_by_name Name of admin who cancelled
 * @param string $cancellation_reason Reason for cancellation
 * @param bool $email_sent Whether email was sent successfully
 * @param string $email_status Email status message
 * @return bool Success status
 */
function logCancellationToFile(string $booking_reference, string $booking_type, string $guest_email, string $cancelled_by_name, string $cancellation_reason = '', bool $email_sent = false, string $email_status = '')
{
    $logDir = __DIR__ . '/../logs';
    if (!file_exists($logDir)) {
        mkdir($logDir, 0755, true);
    }

    $logFile = $logDir . '/cancellations.log';
    $timestamp = date('Y-m-d H:i:s');
    $emailStatus = $email_sent ? 'SENT' : (strpos($email_status, 'Not sent:') === 0 ? 'NOT SENT' : 'FAILED');

    $logEntry = "[$timestamp] CANCELLATION - Ref: $booking_reference | Type: $booking_type | Email: $guest_email | Cancelled by: $cancelled_by_name | Reason: $cancellation_reason | Email: $emailStatus ($email_status)\n";

    $result = file_put_contents($logFile, $logEntry, FILE_APPEND);
    return $result !== false;
}

if (!function_exists('rh_booking_owed')) {
    /**
     * Amount the guest actually owes for a booking row/group: total_with_vat
     * (VAT + tourism levy included), falling back to total_amount + vat_amount.
     * @return array{owed:float,vat:float,levy:float}
     */
    function rh_booking_owed(array $booking): array
    {
        $vat  = (float)($booking['vat_amount'] ?? 0);
        $levy = (float)($booking['tourism_levy_amount'] ?? 0);
        $owed = (float)($booking['total_with_vat'] ?? 0);
        if ($owed <= 0) {
            $owed = (float)($booking['amount_due'] ?? 0);
        }
        if ($owed <= 0) {
            $owed = (float)($booking['total_amount'] ?? 0) + $vat;
        }
        return ['owed' => round($owed, 2), 'vat' => $vat, 'levy' => $levy];
    }
}

if (!function_exists('rh_booking_tax_rows_html')) {
    /** Tourism levy + VAT rows for guest booking emails (VAT row only when the mode itemises it). */
    function rh_booking_tax_rows_html(array $booking): string
    {
        $t   = rh_booking_owed($booking);
        $cur = htmlspecialchars((string)getSetting('currency_symbol'), ENT_QUOTES, 'UTF-8');
        $row = function (string $label, float $amt) use ($cur): string {
            return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $label . ':</td><td style="padding:10px 0 10px 6px;color:#333;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $cur . ' ' . number_format($amt, 0) . '</td></tr></table>';
        };
        // All-in rate in every mode: guests are told what it includes, not the amounts (owner 2026-10-24).
        $note = function_exists('rh_guest_includes_note') ? rh_guest_includes_note() : '';
        return $note === '' ? '' : '<p style="margin:6px 0 10px;font-size:13px;color:#666;font-family:Segoe UI,Tahoma,Verdana,sans-serif;">' . htmlspecialchars($note) . '</p>';
    }
}

/**
 * Send booking received email (sent immediately when user submits booking)
 */
function sendBookingReceivedEmail(array $booking)
{
    $emailCtx = rh_email_context(['kind' => 'booking_received'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // A group lead's own stored row (Confirm / Resend): print the whole party's total, as when it was booked.
        if ($pdo instanceof PDO) {
            $booking = rh_email_party_booking($pdo, $booking);
        }
        // Get room details
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Room not found");
        }

        $templateVars = buildBookingEmailVariables($booking, $room);
        $dbTemplate = renderBookingEmailTemplate('booking_received', $templateVars);
        if ($dbTemplate) {
            return sendEmail(
                $booking['guest_email'],
                $booking['guest_name'],
                $dbTemplate['subject'],
                $dbTemplate['html_body'],
                $dbTemplate['text_body']
            );
        }

        // Prepare email content
        $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Booking Received - Awaiting Confirmation</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>Thank you for your booking request with <strong>' . htmlspecialchars($email_site_name) . '</strong>. We have received your reservation and it is currently being reviewed by our team.</p>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Nights:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_nights'] . ' night' . ($booking['number_of_nights'] != 1 ? 's' : '') . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Guests:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_guests'] . ' guest' . ($booking['number_of_guests'] != 1 ? 's' : '') . '</td></tr></table>

            ' . rh_booking_tax_rows_html($booking) . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . getSetting('currency_symbol') . ' ' . number_format(rh_booking_owed($booking)['owed'], 0) . '</td></tr></table>
        </div>

        <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">What Happens Next?</h3>
            <p style="color: #5C4A32; margin: 0;">
                <strong>Our team will review your booking and contact you within 24 hours to confirm availability.</strong><br>
                Once confirmed, you will receive a second email with final confirmation.
            </p>
        </div>

        <div style="background: #fff3cd; padding: 15px; border-left: 4px solid #ffc107; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #856404; margin-top: 0;;text-align:left;">Payment Information</h3>
            <p style="color: #856404; margin: 0;">
                ' . (trim((string)getSetting('payment_policy', '')) !== '' ? rh_email_payment_policy_html() : 'Payment will be made at the hotel upon arrival.<br>We accept cash payments only. Please bring the total amount of <strong>' . getSetting('currency_symbol') . ' ' . number_format(rh_booking_owed($booking)['owed'], 0) . '</strong> with you.') . '
            </p>
        </div>';

        if (!empty($booking['special_requests'])) {
            $htmlBody .= '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Special Requests</h3>
                <p style="color: #5C4A32; margin: 0;">' . htmlspecialchars($booking['special_requests']) . '</p>
            </div>';
        }

        $htmlBody .= (string)($templateVars['booked_rate_block'] ?? ''); // booked rate x nights, rate plan, room references ('' when none)
        $htmlBody .= rh_email_cancel_policy_blocks($templateVars); // cancellation policy ('' without one)

        $htmlBody .= '
        <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

        <p>Thank you for choosing ' . htmlspecialchars($email_site_name) . '!</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Send email
        return sendEmail(
            $booking['guest_email'],
            $booking['guest_name'],
            'Booking Received - ' . rh_email_plain($email_site_name) . ' [' . $booking['booking_reference'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Booking Received Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send booking confirmed email (sent when admin approves booking)
 */
function sendBookingConfirmedEmail(array $booking)
{
    $emailCtx = rh_email_context(['kind' => 'booking_confirmed'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // A group lead's own stored row (Confirm / Resend): print the whole party's total, as when it was booked.
        if ($pdo instanceof PDO) {
            $booking = rh_email_party_booking($pdo, $booking);
        }
        // Get room details
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Room not found");
        }

        $templateVars = buildBookingEmailVariables($booking, $room);
        $dbTemplate = renderBookingEmailTemplate('booking_confirmed', $templateVars);
        if ($dbTemplate) {
            return sendEmail(
                $booking['guest_email'],
                $booking['guest_name'],
                $dbTemplate['subject'],
                $dbTemplate['html_body'],
                $dbTemplate['text_body']
            );
        }

        // Prepare email content
        $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Booking Confirmed!</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>Great news! Your booking with <strong>' . htmlspecialchars($email_site_name) . '</strong> has been confirmed by our team.</p>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Nights:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_nights'] . ' night' . ($booking['number_of_nights'] != 1 ? 's' : '') . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Guests:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_guests'] . ' guest' . ($booking['number_of_guests'] != 1 ? 's' : '') . '</td></tr></table>

            ' . rh_booking_tax_rows_html($booking) . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . getSetting('currency_symbol') . ' ' . number_format(rh_booking_owed($booking)['owed'], 0) . '</td></tr></table>
        </div>

        <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #155724; margin-top: 0;;text-align:left;">✅ Booking Status: Confirmed</h3>
            <p style="color: #155724; margin: 0;">
                <strong>Your booking is now confirmed and guaranteed!</strong><br>
                We look forward to welcoming you to ' . htmlspecialchars($email_site_name) . '.
            </p>
        </div>

        <div style="background: #fff3cd; padding: 15px; border-left: 4px solid #ffc107; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #856404; margin-top: 0;;text-align:left;">Payment Information</h3>
            <p style="color: #856404; margin: 0;">
                ' . (trim((string)getSetting('payment_policy', '')) !== '' ? rh_email_payment_policy_html() : 'Payment will be made at the hotel upon arrival.<br>We accept cash payments only. Please bring the total amount of <strong>' . getSetting('currency_symbol') . ' ' . number_format(rh_booking_owed($booking)['owed'], 0) . '</strong> with you.') . '
            </p>
        </div>

        <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Next Steps</h3>
            <p style="color: #5C4A32; margin: 0;">
                <strong>Please save your booking reference:</strong> ' . htmlspecialchars($booking['booking_reference']) . '<br>
                <strong>Check-in time:</strong> ' . getSetting('check_in_time', '2:00 PM') . '<br>
                <strong>Check-out time:</strong> ' . getSetting('check_out_time', '11:00 AM') . '<br>
                <strong>Contact us:</strong> If you need to make any changes, please contact us at least ' . getSetting('booking_change_policy', '48 hours') . ' before your arrival.
            </p>
        </div>';

        if (!empty($booking['special_requests'])) {
            $htmlBody .= '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Special Requests</h3>
                <p style="color: #5C4A32; margin: 0;">' . htmlspecialchars($booking['special_requests']) . '</p>
            </div>';
        }

        $htmlBody .= (string)($templateVars['booked_rate_block'] ?? ''); // booked rate x nights, rate plan, room references ('' when none)
        $htmlBody .= rh_email_cancel_policy_blocks($templateVars); // cancellation policy ('' without one)

        $htmlBody .= '
        <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

        <p>We look forward to welcoming you to ' . htmlspecialchars($email_site_name) . '!</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Send email
        $emailResult = sendEmail(
            $booking['guest_email'],
            $booking['guest_name'],
            'Booking Confirmed - ' . rh_email_plain($email_site_name) . ' [' . $booking['booking_reference'] . ']',
            $htmlBody
        );

        // Send WhatsApp notification if enabled
        $whatsappResult = ['guest' => ['success' => false, 'message' => 'WhatsApp not available'], 'hotel' => ['success' => false, 'message' => 'WhatsApp not available']];
        if (function_exists('sendBookingConfirmedWhatsApp') && function_exists('isWhatsAppEnabled') && isWhatsAppEnabled()) {
            $bookingForWhatsApp = $booking;
            $bookingForWhatsApp['room_name'] = $room['name'];
            $whatsappResult = sendBookingConfirmedWhatsApp($bookingForWhatsApp, $room);
        }

        return [
            'success' => $emailResult['success'],
            'message' => $emailResult['message'],
            'whatsapp_guest_sent' => $whatsappResult['guest']['success'] ?? false,
            'whatsapp_hotel_sent' => $whatsappResult['hotel']['success'] ?? false
        ];
    } catch (Exception $e) {
        error_log("Send Booking Confirmed Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send booking modified email (sent when admin edits a booking)
 */
/**
 * PURE. The "What changed" block of the Booking Updated email ({{changes_html}}): one row per field, old value struck
 * through, new value after it. $changes = [field => ['old' => .., 'new' => ..]] (a plain value is shown as the new
 * value). Every value is escaped; '' when nothing changed.
 */
function rh_booking_modified_changes_html(array $changes): string
{
    if ($changes === []) {
        return '';
    }
    $labels = [
        'room' => 'Room', 'check_in_date' => 'Check-in', 'check_out_date' => 'Check-out', 'number_of_nights' => 'Nights',
        'number_of_guests' => 'Guests', 'occupancy_type' => 'Occupancy', 'total_amount' => 'Total',
        'guest_name' => 'Guest name', 'guest_email' => 'Email', 'guest_phone' => 'Phone', 'guest_country' => 'Country',
    ];
    $e = static function ($v): string {
        return htmlspecialchars(is_scalar($v) || $v === null ? (string)$v : '', ENT_QUOTES, 'UTF-8');
    };
    $rows = '';
    $i = 0;
    foreach ($changes as $field => $change) {
        $label = $labels[$field] ?? ucfirst(str_replace('_', ' ', (string)$field));
        $old = is_array($change) ? ($change['old'] ?? '') : '';
        $newV = is_array($change) ? ($change['new'] ?? '') : $change;
        $border = $i++ > 0 ? 'border-top:1px solid #e1dbce;' : '';
        $rows .= '<tr>'
            . '<td width="34%" style="color:#9b8f7e;font-weight:600;text-transform:uppercase;letter-spacing:0.1em;font-size:9px;padding:8px 0;' . $border . '">' . $e($label) . '</td>'
            . '<td width="33%" style="color:#9b8f7e;text-decoration:line-through;padding:8px 6px;' . $border . '">' . $e($old) . '</td>'
            . '<td width="33%" style="color:#3e3930;font-weight:600;text-align:right;padding:8px 0;' . $border . '">' . $e($newV) . '</td>'
            . '</tr>';
    }
    return '<table width="100%" border="0" cellspacing="0" cellpadding="0" style="border:1px solid #d3cbc0;">'
        . '<tr><td style="padding:20px 24px;">'
        . '<div style="font-size:9px;letter-spacing:0.2em;text-transform:uppercase;color:#9b8f7e;font-weight:600;margin-bottom:12px;text-align:center;">What changed</div>'
        . '<table width="100%" border="0" cellspacing="0" cellpadding="0" style="font-size:12px;line-height:1.6;">' . $rows . '</table>'
        . '</td></tr></table>';
}

/**
 * PURE. A booking_modified template without {{tax_rows_html}} (stored rows seeded before the tag existed; stored rows are
 * never edited) gets it straight after the change list, else before </body>, else at the end. Unchanged when it has it.
 */
function rh_booking_modified_ensure_tax_rows(string $html): string
{
    if (strpos($html, '{{tax_rows_html}}') !== false) {
        return $html;
    }
    $at = strpos($html, '{{changes_html}}');
    if ($at !== false) {
        $at += strlen('{{changes_html}}');
        return substr($html, 0, $at) . '{{tax_rows_html}}' . substr($html, $at);
    }
    $at = stripos($html, '</body>');
    return $at !== false ? substr($html, 0, $at) . '{{tax_rows_html}}' . substr($html, $at) : $html . '{{tax_rows_html}}';
}

function sendBookingModifiedEmail(array $booking, array $changes = [])
{
    $emailCtx = rh_email_context(['kind' => 'booking_modified'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Room not found");
        }

        $changesHtml = '';
        if (!empty($changes)) {
            $changesHtml = '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">What Changed</h3>
                <table style="width: 100%; border-collapse: collapse; font-size: 14px;">';

            $fieldLabels = [
                'room' => 'Room',
                'check_in_date' => 'Check-in Date',
                'check_out_date' => 'Check-out Date',
                'number_of_nights' => 'Number of Nights',
                'number_of_guests' => 'Number of Guests',
                'occupancy_type' => 'Occupancy Type',
                'total_amount' => 'Total Amount',
                'guest_name' => 'Guest Name',
                'guest_email' => 'Email',
                'guest_phone' => 'Phone',
                'guest_country' => 'Country'
            ];

            foreach ($changes as $field => $change) {
                $label = $fieldLabels[$field] ?? ucfirst(str_replace('_', ' ', $field));
                $changesHtml .= '
                    <tr style="border-bottom: 1px solid #bbdefb;">
                        <td style="padding: 8px; font-weight: bold; color: #8B7355; width: 40%;">' . htmlspecialchars($label) . '</td>
                        <td style="padding: 8px; color: #999; text-decoration: line-through;">' . htmlspecialchars($change['old']) . '</td>
                        <td style="padding: 8px; color: #155724; font-weight: 600;">' . htmlspecialchars($change['new']) . '</td>
                    </tr>';
            }
            $changesHtml .= '</table></div>';
        }

        // Stored template first (Email & PDF templates > Booking Updated); the fixed wording below is the fallback
        // when it is missing or switched off. With edited wording set, a missing template throws instead (no fallback).
        $templateVars = buildBookingEmailVariables($booking, $room);
        $templateVars['changes_html'] = rh_booking_modified_changes_html($changes);
        // The same VAT / levy line the fixed wording below prints (rh_booking_tax_rows_html; '' when both are off).
        $templateVars['tax_rows_html'] = rh_booking_tax_rows_html($booking);
        $dbTemplate = renderBookingEmailTemplate('booking_modified', $templateVars);
        if ($dbTemplate) {
            return sendEmail(
                $booking['guest_email'],
                $booking['guest_name'],
                $dbTemplate['subject'],
                $dbTemplate['html_body'],
                $dbTemplate['text_body']
            );
        }

        $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Booking Updated</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>Your booking with <strong>' . htmlspecialchars($email_site_name) . '</strong> has been updated by our team. Please review the details below.</p>
        ' . $changesHtml . rh_email_group_rooms_html($booking, true) . '
        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Updated Booking Details</h2>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td></tr></table>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Nights:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_nights'] . ' night' . ($booking['number_of_nights'] != 1 ? 's' : '') . '</td></tr></table>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Guests:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_guests'] . ' guest' . ($booking['number_of_guests'] != 1 ? 's' : '') . '</td></tr></table>
            ' . rh_booking_tax_rows_html($booking) . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . getSetting('currency_symbol') . ' ' . number_format(rh_booking_owed($booking)['owed'], 0) . '</td></tr></table>
        </div>
        <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #155724; margin-top: 0;;text-align:left;">Next Steps</h3>
            <p style="color: #155724; margin: 0;">
                <strong>Check-in time:</strong> ' . getSetting('check_in_time', '2:00 PM') . '<br>
                <strong>Check-out time:</strong> ' . getSetting('check_out_time', '11:00 AM') . '<br>
                <strong>Contact us:</strong> If you have questions about these changes, please reach out.
            </p>
        </div>
        <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>
        <p>Thank you for choosing ' . htmlspecialchars($email_site_name) . '!</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        return sendEmail(
            $booking['guest_email'],
            $booking['guest_name'],
            'Booking Updated - ' . rh_email_plain($email_site_name) . ' [' . $booking['booking_reference'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Booking Modified Email Error: " . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send admin notification email
 */
function sendAdminNotificationEmail(array $booking)
{
    $emailCtx = rh_email_context(['kind' => 'staff_new_booking_alert'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url, $pdo;

    try {
        // New website booking alerts go to -> Staff notification email (Hotel Details) -> Staff copy email
        $notificationEmail = rh_booking_alert_recipient()['email'];

        if (empty($notificationEmail) || !filter_var($notificationEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'success' => false,
                'message' => 'No valid booking notification email configured'
            ];
        }

        $adminBaseUrl = rtrim((string)$email_site_url, '/');
        $bookingId = (int)($booking['id'] ?? 0);
        $bookingReference = trim((string)($booking['booking_reference'] ?? ''));
        $adminBookingUrl = $adminBaseUrl . '/admin/bookings.php';
        if ($bookingId > 0) {
            $adminBookingUrl = $adminBaseUrl . '/admin/booking-details.php?id=' . $bookingId;
        } elseif ($bookingReference !== '') {
            $adminBookingUrl = $adminBaseUrl . '/admin/bookings.php?search=' . rawurlencode($bookingReference);
        }

        // Build admin notification using premium email shell for visual consistency
        $currency = getSetting('currency_symbol');
        $nights   = (int)($booking['number_of_nights'] ?? 0);
        $occupancyRaw = (string)($booking['occupancy_type'] ?? '');
        $occupancyLabel = $occupancyRaw !== '' ? rh_occupancy_tier_label($occupancyRaw, isset($booking['max_guests']) ? (int)$booking['max_guests'] : null) : '—';
        $ratePlan = (string)($booking['rate_plan_label'] ?? '');

        // Detect tentative booking
        $isTentative = !empty($booking['is_tentative']) || (string)($booking['status'] ?? '') === 'tentative';
        $tentativeExpiresAt = trim((string)($booking['tentative_expires_at'] ?? ''));
        $tentativeExpiresFormatted = ($isTentative && $tentativeExpiresAt !== '')
            ? date('F j, Y g:i A', strtotime($tentativeExpiresAt))
            : '';

        // Collect packages for admin view
        $adminPackageRows = [];
        if (isset($pdo) && $bookingId > 0) {
            try {
                $ap = $pdo->prepare('SELECT package_name, price_type, price_amount, quantity, total_cost FROM booking_packages WHERE booking_id = ? ORDER BY id ASC');
                $ap->execute([$bookingId]);
                $pkgMoney = static function (float $v) use ($currency): string {
                    return $currency . ' ' . number_format($v, 0);
                };
                foreach ($ap->fetchAll(PDO::FETCH_ASSOC) as $pkg) {
                    // "Breakfast (MWK 50,000 per night × 2 nights)" (owner 2026-11-26).
                    $label  = htmlspecialchars($pkg['package_name']) . ' (' . htmlspecialchars(rh_pkg_label($pkg, $nights, $pkgMoney, false, (string)$currency)) . ')';
                    $adminPackageRows[] = [$label, $currency . ' ' . number_format((float)$pkg['total_cost'], 0)];
                }
            } catch (\Throwable $ignored) {}
        }

        $summaryHeading = $isTentative ? 'Tentative Hold Details' : 'New Booking Details';
        $summaryRows = [
            ['Reference',    htmlspecialchars($booking['booking_reference'] ?? '')],
            ['Guest',        htmlspecialchars($booking['guest_name'] ?? '') . ' &lt;' . htmlspecialchars($booking['guest_email'] ?? '') . '&gt;'],
            ['Phone',        htmlspecialchars($booking['guest_phone'] ?? '')],
            ['Room',         htmlspecialchars($booking['room_name'] ?? '')],
            ['Occupancy',    $occupancyLabel],
            ['Check-in',     !empty($booking['check_in_date']) ? date('D, j M Y', strtotime($booking['check_in_date'])) : ''],
            ['Check-out',    !empty($booking['check_out_date']) ? date('D, j M Y', strtotime($booking['check_out_date'])) : ''],
            ['Nights',       $nights . ($nights === 1 ? ' night' : ' nights')],
            ['Guests',       (string)($booking['number_of_guests'] ?? '')],
        ];
        if ($ratePlan !== '') {
            $summaryRows[] = ['Rate Plan', htmlspecialchars($ratePlan)];
        }
        if ($isTentative && $tentativeExpiresFormatted !== '') {
            $summaryRows[] = ['Hold Expires', $tentativeExpiresFormatted, true];
        }
        $summaryRows[] = ['Total', $currency . ' ' . number_format((function_exists('rh_booking_full_total') ? rh_booking_full_total($booking) : (float)($booking['total_amount'] ?? 0)), 0), true];

        $adminBodyText = $isTentative
            ? '<p style="margin:0 0 16px;">A <strong>tentative hold</strong> has been placed via the website. The guest must confirm before the hold expires. Please review and follow up as needed.</p>'
                . ($tentativeExpiresFormatted !== ''
                    ? '<p style="margin:0 0 16px;background:rgba(201,169,97,0.1);border-left:3px solid #C9A961;padding:10px 14px;font-size:13px;color:#5c5549;">'
                        . '<strong>Hold expires:</strong> ' . $tentativeExpiresFormatted . '</p>'
                    : '')
            : '<p style="margin:0 0 16px;">A new booking has been submitted via the website. Please review and confirm the reservation.</p>';

        $innerHtml = hotel_premium_email_body('Reservations Team', $adminBodyText)
            . hotel_premium_email_summary_rows($summaryHeading, $summaryRows)
            . (!empty($adminPackageRows) ? hotel_premium_email_summary_rows('Extras & Packages', $adminPackageRows) : '')
            . (!empty($booking['special_requests'])
                ? '<tr><td style="padding:0 48px 24px;"><div style="background:rgba(201,169,97,0.08);border-left:3px solid #C9A961;padding:14px 16px;font-size:12px;line-height:1.7;color:#5c5549;"><strong style="font-size:9px;letter-spacing:0.15em;text-transform:uppercase;color:#9b8f7e;">Special Requests</strong><br>' . htmlspecialchars($booking['special_requests']) . '</div></td></tr>'
                : '')
            . hotel_premium_email_cta($adminBookingUrl, 'Open in Admin Panel');

        $preheader = $isTentative
            ? 'Tentative hold — ' . ($booking['booking_reference'] ?? '')
            : 'New booking received — ' . ($booking['booking_reference'] ?? '');

        $htmlBody = hotel_premium_email_html(
            $preheader,
            $innerHtml,
            '{{alert_recipient}}'
        );

        // Substitute header/footer tokens that hotel_premium_email_html() leaves as placeholders
        $logoSrc      = function_exists('hotel_email_logo_url') ? hotel_email_logo_url() : '';
        $logoHtml     = $logoSrc !== ''
            ? '<img src="' . htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8') . '" alt="'
                . htmlspecialchars($email_site_name, ENT_QUOTES, 'UTF-8')
                . '" style="max-width:110px;height:auto;display:block;margin:0 auto;">'
            : '';
        $htmlBody = strtr(rh_email_drop_empty_phone($htmlBody, (string)getSetting('phone_main', '')), [
            '{{logo_html}}'     => $logoHtml,
            '{{site_name}}'     => htmlspecialchars($email_site_name, ENT_QUOTES, 'UTF-8'),
            '{{address}}'       => htmlspecialchars((string)getSetting('hotel_address', getSetting('address', '')), ENT_QUOTES, 'UTF-8'),
            '{{contact_phone}}' => htmlspecialchars((string)getSetting('phone_main', ''), ENT_QUOTES, 'UTF-8'),
            '{{contact_email}}' => htmlspecialchars((string)($email_from_email ?: getSetting('email_main', '')), ENT_QUOTES, 'UTF-8'),
        ]);

        $adminSubject = ($isTentative ? 'Tentative Hold' : 'New Booking')
            . ' - ' . rh_email_plain($email_site_name) . ' [' . $booking['booking_reference'] . ']';

        // "Also send booking alerts to" (booking_notification_cc_emails): each address gets its own copy.
        $ccList = [];
        foreach (array_map('trim', explode(',', (string)getSetting('booking_notification_cc_emails', ''))) as $ccEmail) {
            if ($ccEmail !== '' && filter_var($ccEmail, FILTER_VALIDATE_EMAIL)
                && strcasecmp($ccEmail, $notificationEmail) !== 0 && !in_array(strtolower($ccEmail), array_map('strtolower', $ccList), true)) {
                $ccList[] = $ccEmail;
            }
        }
        $alertBody = static function (string $recipient) use ($htmlBody): string {
            return str_replace('{{alert_recipient}}', htmlspecialchars($recipient, ENT_QUOTES, 'UTF-8'), $htmlBody);
        };

        // The staff copy email and its backups get exactly one copy of this alert: a hidden copy on the
        // primary send only (when the switch is on), skipped for any address that is the primary or on
        // the CC list, because those get their own copy.
        $prevBccOff = $GLOBALS['rh_email_staff_bcc_off'] ?? null;
        $prevBccSkip = $GLOBALS['rh_email_staff_bcc_skip'] ?? null;
        try {
            $GLOBALS['rh_email_staff_bcc_off'] = false;
            $GLOBALS['rh_email_staff_bcc_skip'] = $ccList;
            $primaryResult = sendEmail(
                $notificationEmail,
                'Reservations Team',
                $adminSubject,
                $alertBody($notificationEmail)
            );

            $GLOBALS['rh_email_staff_bcc_off'] = true;
            foreach ($ccList as $ccEmail) {
                sendEmail(
                    $ccEmail,
                    'Reservations Team',
                    $adminSubject,
                    $alertBody($ccEmail)
                );
            }
        } finally {
            if ($prevBccOff === null) {
                unset($GLOBALS['rh_email_staff_bcc_off']);
            } else {
                $GLOBALS['rh_email_staff_bcc_off'] = $prevBccOff;
            }
            if ($prevBccSkip === null) {
                unset($GLOBALS['rh_email_staff_bcc_skip']);
            } else {
                $GLOBALS['rh_email_staff_bcc_skip'] = $prevBccSkip;
            }
        }

        return $primaryResult;
    } catch (Exception $e) {
        error_log("Send Admin Notification Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

if (!function_exists('rh_conf_email_packages_html')) {
    /**
     * The "Packages" block for conference emails: one row per stored package line (name, how it is charged, line
     * total) plus room hire. Every value is escaped here (loadEmailTemplate inserts this key as given). '' without packages.
     * Uses $row['package_lines'] when the caller has them (conference.php), else the stored lines by id.
     * Amounts are the stored figures: before VAT when the enquiry was priced with VAT on top.
     */
    function rh_conf_email_packages_html(array $row): string
    {
        global $pdo;
        require_once __DIR__ . '/../includes/conference-pricing.php';
        $lines = $row['package_lines'] ?? null;
        if (!is_array($lines)) {
            $lines = ($pdo instanceof PDO) ? rh_conf_package_lines($pdo, (int)($row['id'] ?? 0)) : [];
        }
        if (!$lines) {
            return '';
        }
        $e = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $cur = (string)getSetting('currency_symbol', 'MWK');
        $exclVat = (float)($row['total_with_vat'] ?? 0) > (float)($row['total_amount'] ?? 0) + BALANCE_TOLERANCE;
        $cell = 'padding:6px 0;border-top:1px solid #e1dbce;font-size:13px;color:#5c5549;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;';
        $rows = '<tr><td style="' . $cell . '">Room hire</td><td style="' . $cell . 'text-align:right;white-space:nowrap;">'
            . $e($cur . ' ' . number_format(rh_conf_venue_amount($row), 0)) . '</td></tr>';
        foreach ($lines as $pl) {
            $rows .= '<tr><td style="' . $cell . '">' . $e($pl['package_name'] ?? 'Package')
                . '<br><span style="font-size:11px;color:#9b8f7e;">' . $e(rh_conf_line_text($pl)) . '</span></td>'
                . '<td style="' . $cell . 'text-align:right;white-space:nowrap;">' . $e($cur . ' ' . number_format((float)($pl['total_cost'] ?? 0), 0)) . '</td></tr>';
        }
        return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:0;">'
            . '<tr><td colspan="2" style="padding:0 0 6px;font-size:11px;font-weight:bold;letter-spacing:0.1em;text-transform:uppercase;color:#9b8f7e;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Packages'
            . ($exclVat ? ' (before VAT)' : '') . '</td></tr>' . $rows . '</table>';
    }
}

/**
 * Send conference enquiry email (sent when customer submits enquiry)
 */
function sendConferenceEnquiryEmail(array $data)
{
    $emailCtx = rh_email_context(['kind' => 'conference_enquiry'] + rh_email_ctx_account('conference', $data['id'] ?? null, $data['inquiry_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Get conference room details
        $stmt = $pdo->prepare("SELECT * FROM conference_rooms WHERE id = ?");
        $stmt->execute([$data['conference_room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Conference room not found");
        }

        $currency_symbol = getSetting('currency_symbol');
        $total_amount = rh_conf_gross($data) > 0 ? number_format(rh_conf_gross($data), 0) : 'To be determined';

        // Prepare template data
        $template_data = [
            'contact_person' => $data['contact_person'],
            'inquiry_reference' => $data['inquiry_reference'],
            'company_name' => $data['company_name'],
            'room_name' => $room['name'],
            'event_date' => rh_conf_format_range($data['event_date'], $data['end_date'] ?? null, 'F j, Y'),
            'start_time' => date('H:i', strtotime($data['start_time'])),
            'end_time' => date('H:i', strtotime($data['end_time'])),
            'number_of_attendees' => (int)$data['number_of_attendees'],
            'total_amount' => $total_amount,
            'event_type' => $data['event_type'] ?? '',
            'catering_required' => $data['catering_required'] ?? false,
            'av_equipment' => $data['av_equipment'] ?? '',
            'special_requirements' => $data['special_requirements'] ?? '',
            'packages_html' => rh_conf_email_packages_html($data), // escaped by the helper
        ];

        // Try to load template, fall back to hardcoded HTML if template not found
        $htmlBody = loadEmailTemplate('conference-enquiry-customer.html', $template_data);

        if (empty($htmlBody)) {
            // Fallback to hardcoded HTML if template fails
            $htmlBody = '
            <h1 style="color: #8B7355; text-align: center;">Conference Enquiry Received</h1>
            <p>Dear ' . rh_email_h($data['contact_person']) . ',</p>
            <p>Thank you for your conference enquiry with <strong>' . rh_email_h($email_site_name) . '</strong>. We have received your request and it is currently being reviewed by our team.</p>

            <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
                <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Enquiry Details</h2>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Enquiry Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['inquiry_reference']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Company:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['company_name']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Conference Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($room['name']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_conf_format_range($data['event_date'], $data['end_date'] ?? null, 'F j, Y') . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Time:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('H:i', strtotime($data['start_time'])) . ' - ' . date('H:i', strtotime($data['end_time'])) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Attendees:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . (int) $data['number_of_attendees'] . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Estimated Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . $currency_symbol . ' ' . $total_amount . '</td></tr></table>
            </div>' . (($pkgHtml = rh_conf_email_packages_html($data)) !== '' ? '
            <div style="background: #FAF6F0; border: 1px solid #e1dbce; padding: 16px 20px; margin: 20px 0; border-radius: 10px;">' . $pkgHtml . '</div>' : '') . '

            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">What Happens Next?</h3>
                <p style="color: #5C4A32; margin: 0;">
                    <strong>Our team will review your enquiry and contact you within 24 hours to confirm availability and finalize details.</strong><br>
                    Once confirmed, you will receive a second email with final confirmation and payment instructions.
                </p>
            </div>';

            if (!empty($data['event_type'])) {
                $htmlBody .= '
                <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                    <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Event Type</h3>
                    <p style="color: #5C4A32; margin: 0;">' . rh_email_h($data['event_type']) . '</p>
                </div>';
            }

            if ($data['catering_required']) {
                $htmlBody .= '
                <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                    <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Catering</h3>
                    <p style="color: #5C4A32; margin: 0;">Catering services have been requested for your event.</p>
                </div>';
            }

            if (!empty($data['av_equipment'])) {
                $htmlBody .= '
                <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                    <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">AV Equipment Requirements</h3>
                    <p style="color: #5C4A32; margin: 0;">' . rh_email_h($data['av_equipment']) . '</p>
                </div>';
            }

            if (!empty($data['special_requirements'])) {
                $htmlBody .= '
                <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                    <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Special Requirements</h3>
                    <p style="color: #5C4A32; margin: 0;">' . rh_email_h($data['special_requirements']) . '</p>
                </div>';
            }

            $htmlBody .= '
            <p>If you have any questions, please contact us at <a href="mailto:' . rh_email_h($email_from_email) . '">' . rh_email_h($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

            <p>Thank you for considering ' . rh_email_h($email_site_name) . ' for your event!</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';
        }

        // Send email
        return sendEmail(
            $data['email'],
            rh_email_plain($data['contact_person']), // display name: plain text
            rh_email_plain('Conference Enquiry Received - ' . $email_site_name . ' [' . $data['inquiry_reference'] . ']'), // plain text: no entities
            $htmlBody
        );
    } catch (\Throwable $e) {
        error_log("Send Conference Enquiry Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send admin notification for conference enquiry
 */
function sendConferenceAdminNotificationEmail(array $data)
{
    $emailCtx = rh_email_context(['kind' => 'conference_staff_alert'] + rh_email_ctx_account('conference', $data['id'] ?? null, $data['inquiry_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Get conference room details
        $stmt = $pdo->prepare("SELECT * FROM conference_rooms WHERE id = ?");
        $stmt->execute([$data['conference_room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new \RuntimeException("Conference room #{$data['conference_room_id']} not found — cannot send admin notification.");
        }

        $currency_symbol = getSetting('currency_symbol');
        $total_amount = rh_conf_gross($data) > 0 ? number_format(rh_conf_gross($data), 0) : 'To be determined';

        // Conference alerts go to -> main contact email -> Staff copy email (shared resolver)
        $conference_email = rh_conference_alert_recipient()['email'];

        // Prepare template data
        $template_data = [
            'inquiry_reference' => $data['inquiry_reference'],
            'company_name' => $data['company_name'],
            'contact_person' => $data['contact_person'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'submission_date' => date('F j, Y H:i'),
            'room_name' => $room['name'],
            'event_date' => rh_conf_format_range($data['event_date'], $data['end_date'] ?? null, 'F j, Y'),
            'start_time' => date('H:i', strtotime($data['start_time'])),
            'end_time' => date('H:i', strtotime($data['end_time'])),
            'number_of_attendees' => (int)$data['number_of_attendees'],
            'event_type' => $data['event_type'] ?: 'Not specified',
            'total_amount' => $total_amount,
            'catering_required' => $data['catering_required'] ?? false,
            'av_equipment' => $data['av_equipment'] ?? '',
            'special_requirements' => $data['special_requirements'] ?? '',
            'packages_html' => rh_conf_email_packages_html($data), // escaped by the helper
        ];

        // Try to load template, fall back to hardcoded HTML if template not found
        $htmlBody = loadEmailTemplate('conference-enquiry-admin.html', $template_data);

        if (empty($htmlBody)) {
            // Fallback to hardcoded HTML if template fails
            $htmlBody = '
            <h1 style="color: #8B7355; text-align: center;">📋 New Conference Enquiry Received</h1>
            <p>A new conference enquiry has been submitted on the website.</p>

            <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
                <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Enquiry Details</h2>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Enquiry Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['inquiry_reference']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Company:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['company_name']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Contact Person:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['contact_person']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Email:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['email']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Phone:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['phone']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Conference Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($room['name']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_conf_format_range($data['event_date'], $data['end_date'] ?? null, 'F j, Y') . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Time:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('H:i', strtotime($data['start_time'])) . ' - ' . date('H:i', strtotime($data['end_time'])) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Attendees:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . (int) $data['number_of_attendees'] . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Type:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['event_type'] ?: 'Not specified') . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Estimated Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . $currency_symbol . ' ' . $total_amount . '</td></tr></table>
            </div>';
            if (($pkgHtml = rh_conf_email_packages_html($data)) !== '') {
                $htmlBody .= '
            <div style="background: #FAF6F0; border: 1px solid #e1dbce; padding: 16px 20px; margin: 20px 0; border-radius: 10px;">' . $pkgHtml . '</div>';
            }

            if ($data['catering_required']) {
                $htmlBody .= '
                <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                    <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Catering Required</h3>
                    <p style="color: #5C4A32; margin: 0;">Yes - catering services requested</p>
                </div>';
            }

            if (!empty($data['av_equipment'])) {
                $htmlBody .= '
                <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                    <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">AV Equipment Requirements</h3>
                    <p style="color: #5C4A32; margin: 0;">' . rh_email_h($data['av_equipment']) . '</p>
                </div>';
            }

            if (!empty($data['special_requirements'])) {
                $htmlBody .= '
                <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                    <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Special Requirements</h3>
                    <p style="color: #5C4A32; margin: 0;">' . rh_email_h($data['special_requirements']) . '</p>
                </div>';
            }

            $htmlBody .= '
            <div style="text-align: center; margin-top: 30px;">
                <a href="' . rh_email_h($email_site_url) . '/admin/conference-management.php" style="display: inline-block; background: #8B7355; color: #1A1A1A; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: bold; font-size: 16px;">
                    View Enquiry in Admin Panel
                </a>
            </div>';
        }

        // Send email
        return sendEmail(
            $conference_email,
            'Conference Team',
            rh_email_plain('New Conference Enquiry - ' . $email_site_name . ' [' . $data['inquiry_reference'] . ']'), // plain text: no entities
            $htmlBody
        );
    } catch (\Throwable $e) {
        error_log("Send Conference Admin Notification Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send conference payment confirmation email
 */
function sendConferencePaymentEmail(array $data)
{
    $emailCtx = rh_email_context(['kind' => 'conference_payment'] + rh_email_ctx_account('conference', $data['id'] ?? null, $data['inquiry_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Get conference room details
        $stmt = $pdo->prepare("SELECT * FROM conference_rooms WHERE id = ?");
        $stmt->execute([$data['conference_room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Conference room not found");
        }

        $currency_symbol = getSetting('currency_symbol');
        $total_amount = number_format($data['total_amount'], 0);
        $payment_amount = number_format($data['payment_amount'], 0);
        $payment_date = date('F j, Y', strtotime($data['payment_date']));

        // Prepare email content
        $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Payment Confirmation</h1>
        <p>Dear ' . htmlspecialchars($data['contact_person']) . ',</p>
        <p>We are pleased to confirm that we have received your payment for the conference booking at <strong>' . htmlspecialchars($email_site_name) . '</strong>.</p>

        <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #155724; margin-top: 0;;text-align:left;">✅ Payment Received</h3>
            <p style="color: #155724; margin: 0;">
                <strong>Payment Date:</strong> ' . $payment_date . '<br>
                <strong>Amount Paid:</strong> ' . $currency_symbol . ' ' . $payment_amount . '<br>
                <strong>Payment Method:</strong> ' . htmlspecialchars($data['payment_method'] ?: 'Cash') . '<br>
                <strong>Transaction Reference:</strong> ' . htmlspecialchars($data['payment_reference'] ?: $data['inquiry_reference']) . '
            </p>
        </div>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Final Booking Summary</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($data['inquiry_reference']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Company:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($data['company_name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Conference Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_conf_format_range($data['event_date'], $data['end_date'] ?? null, 'F j, Y') . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Time:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('H:i', strtotime($data['start_time'])) . ' - ' . date('H:i', strtotime($data['end_time'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Attendees:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . (int) $data['number_of_attendees'] . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . $currency_symbol . ' ' . $total_amount . '</td></tr></table>
        </div>

        <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #155724; margin-top: 0;;text-align:left;">✅ Booking Status: Fully Paid</h3>
            <p style="color: #155724; margin: 0;">
                <strong>Your conference booking is now fully paid and confirmed!</strong><br>
                We look forward to hosting your event at ' . htmlspecialchars($email_site_name) . '.
            </p>
        </div>';

        if ($data['catering_required']) {
            $htmlBody .= '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Catering</h3>
                <p style="color: #5C4A32; margin: 0;">Catering services have been confirmed for your event.</p>
            </div>';
        }

        if (!empty($data['av_equipment'])) {
            $htmlBody .= '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">AV Equipment</h3>
                <p style="color: #5C4A32; margin: 0;">' . htmlspecialchars($data['av_equipment']) . '</p>
            </div>';
        }

        if (!empty($data['special_requirements'])) {
            $htmlBody .= '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Special Requirements</h3>
                <p style="color: #5C4A32; margin: 0;">' . htmlspecialchars($data['special_requirements']) . '</p>
            </div>';
        }

        $htmlBody .= '
        <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Next Steps</h3>
            <p style="color: #5C4A32; margin: 0;">
                <strong>Please save your booking reference:</strong> ' . htmlspecialchars($data['inquiry_reference']) . '<br>
                <strong>Arrival:</strong> Please arrive at least 30 minutes before your event start time<br>
                <strong>Contact us:</strong> If you need to make any changes, please contact us at least ' . getSetting('booking_change_policy', '48 hours') . ' before your event.
            </p>
        </div>

        <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

        <p>Thank you for your payment! We look forward to hosting your event at ' . htmlspecialchars($email_site_name) . '.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Send email
        return sendEmail(
            $data['email'],
            $data['contact_person'],
            'Payment Confirmation - ' . rh_email_plain($email_site_name) . ' [' . $data['inquiry_reference'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Conference Payment Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send conference enquiry confirmed email
 */
function sendConferenceConfirmedEmail(array $enquiry)
{
    $emailCtx = rh_email_context(['kind' => 'conference_confirmed'] + rh_email_ctx_account('conference', $enquiry['id'] ?? null, $enquiry['inquiry_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Get conference room details
        $stmt = $pdo->prepare("SELECT * FROM conference_rooms WHERE id = ?");
        $stmt->execute([$enquiry['conference_room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Conference room not found");
        }

        $currency_symbol = getSetting('currency_symbol');
        $total_amount = rh_conf_gross($enquiry) > 0 ? number_format(rh_conf_gross($enquiry), 0) : 'To be determined';

        // Prepare email content
        $htmlBody = '
            <h1 style="color: #8B7355; text-align: center;">Conference Booking Confirmed!</h1>
            <p>Dear ' . htmlspecialchars($enquiry['contact_person']) . ',</p>
            <p>Great news! Your conference booking with <strong>' . htmlspecialchars($email_site_name) . '</strong> has been confirmed by our team.</p>

            <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
                <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Conference Details</h2>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($enquiry['inquiry_reference']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Company:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($enquiry['company_name']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Conference Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_conf_format_range($enquiry['event_date'], $enquiry['end_date'] ?? null, 'F j, Y') . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Time:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('H:i', strtotime($enquiry['start_time'])) . ' - ' . date('H:i', strtotime($enquiry['end_time'])) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Attendees:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . (int) $enquiry['number_of_attendees'] . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . $currency_symbol . ' ' . $total_amount . '</td></tr></table>
            </div>' . (($pkgHtml = rh_conf_email_packages_html($enquiry)) !== '' ? '
            <div style="background: #FAF6F0; border: 1px solid #e1dbce; padding: 16px 20px; margin: 20px 0; border-radius: 10px;">' . $pkgHtml . '</div>' : '') . '

            <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #155724; margin-top: 0;;text-align:left;">✅ Booking Status: Confirmed</h3>
                <p style="color: #155724; margin: 0;">
                    We look forward to hosting your event at ' . htmlspecialchars($email_site_name) . '.
                </p>
            </div>';

        if ($enquiry['catering_required']) {
            $htmlBody .= '
                <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                    <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Catering</h3>
                    <p style="color: #5C4A32; margin: 0;">Catering services have been requested for your event.</p>
                </div>';
        }

        if (!empty($enquiry['av_equipment'])) {
            $htmlBody .= '
                <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                    <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">AV Equipment</h3>
                    <p style="color: #5C4A32; margin: 0;">' . htmlspecialchars($enquiry['av_equipment']) . '</p>
                </div>';
        }

        if (!empty($enquiry['special_requirements'])) {
            $htmlBody .= '
                <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                    <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Special Requirements</h3>
                    <p style="color: #5C4A32; margin: 0;">' . htmlspecialchars($enquiry['special_requirements']) . '</p>
                </div>';
        }

        $htmlBody .= '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Next Steps</h3>
                <p style="color: #5C4A32; margin: 0;">
                    <strong>Please save your booking reference:</strong> ' . htmlspecialchars($enquiry['inquiry_reference']) . '<br>
                    <strong>Arrival:</strong> Please arrive at least 30 minutes before your event start time<br>
                    <strong>Contact us:</strong> If you need to make any changes, please contact us at least ' . getSetting('booking_change_policy', '48 hours') . ' before your event.
                </p>
            </div>

            <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

            <p>We look forward to hosting your event at ' . htmlspecialchars($email_site_name) . '!</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Send email
        return sendEmail(
            $enquiry['email'],
            $enquiry['contact_person'],
            'Conference Confirmed - ' . rh_email_plain($email_site_name) . ' [' . $enquiry['inquiry_reference'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Conference Confirmed Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send conference cancelled email
 */
function sendConferenceCancelledEmail(array $enquiry)
{
    $emailCtx = rh_email_context(['kind' => 'conference_cancelled'] + rh_email_ctx_account('conference', $enquiry['id'] ?? null, $enquiry['inquiry_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Get conference room details
        $stmt = $pdo->prepare("SELECT * FROM conference_rooms WHERE id = ?");
        $stmt->execute([$enquiry['conference_room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        // Prepare email content
        $htmlBody = '
            <h1 style="color: #dc3545; text-align: center;">Conference Booking Cancelled</h1>
            <p>Dear ' . htmlspecialchars($enquiry['contact_person']) . ',</p>
            <p>We regret to inform you that your conference booking with <strong>' . htmlspecialchars($email_site_name) . '</strong> has been cancelled.</p>

            <div style="background: #FAF6F0; border: 2px solid #dc3545; padding: 20px; margin: 20px 0; border-radius: 10px;">
                <h2 style="color: #dc3545; margin-top: 0;;text-align:left;">Cancelled Booking Details</h2>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Reference:</td><td style="padding:10px 0 10px 6px;color: #dc3545; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($enquiry['inquiry_reference']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Company:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($enquiry['company_name']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Conference Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name'] ?? 'N/A') . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_conf_format_range($enquiry['event_date'], $enquiry['end_date'] ?? null, 'F j, Y') . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Event Time:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . date('H:i', strtotime($enquiry['start_time'])) . ' - ' . date('H:i', strtotime($enquiry['end_time'])) . '</td></tr></table>
            </div>

            <div style="background: #f8d7da; padding: 15px; border-left: 4px solid #dc3545; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #721c24; margin-top: 0;;text-align:left;">❌ Booking Status: Cancelled</h3>
                <p style="color: #721c24; margin: 0;">
                    <strong>This booking has been cancelled.</strong><br>
                    If you believe this is an error, please contact us immediately.
                </p>
            </div>

            <p>If you have any questions or would like to reschedule, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

            <p>We hope to have the opportunity to serve you in the future.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Send email
        return sendEmail(
            $enquiry['email'],
            $enquiry['contact_person'],
            'Conference Cancelled - ' . rh_email_plain($email_site_name) . ' [' . $enquiry['inquiry_reference'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Conference Cancelled Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send gym membership confirmed email (mirrors sendConferenceConfirmedEmail).
 */
function sendGymConfirmedEmail(array $inquiry)
{
    $emailCtx = rh_email_context(['kind' => 'gym_confirmed'] + rh_email_ctx_account('gym', $inquiry['id'] ?? null, $inquiry['reference_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_from_email, $email_site_name;

    try {
        $currency_symbol = getSetting('currency_symbol');
        $total_amount = !empty($inquiry['total_amount']) ? number_format($inquiry['total_amount'], 0) : 'To be determined';

        $htmlBody = '
            <h1 style="color: #8B7355; text-align: center;">Gym Membership Confirmed!</h1>
            <p>Dear ' . htmlspecialchars($inquiry['name']) . ',</p>
            <p>Great news! Your gym membership booking with <strong>' . htmlspecialchars($email_site_name) . '</strong> has been confirmed by our team.</p>

            <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
                <h2 style="color: #8B7355; margin-top: 0;text-align:left;">Membership Details</h2>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($inquiry['reference_number']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Package:</td><td style="padding:10px 0 10px 6px;color: #333;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($inquiry['membership_type'] ?? 'N/A') . '</td></tr></table>

                ' . (!empty($inquiry['preferred_date']) ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Preferred Start Date:</td><td style="padding:10px 0 10px 6px;color: #333;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($inquiry['preferred_date'])) . '</td></tr></table>' : '') . '

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . $currency_symbol . ' ' . $total_amount . '</td></tr></table>
            </div>

            <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #155724; margin-top: 0;text-align:left;">&#9989; Booking Status: Confirmed</h3>
                <p style="color: #155724; margin: 0;">
                    <strong>Your gym membership booking is now confirmed!</strong><br>
                    We look forward to seeing you at ' . htmlspecialchars($email_site_name) . '.
                </p>
            </div>

            <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        return sendEmail(
            $inquiry['email'],
            $inquiry['name'],
            'Gym Membership Confirmed - ' . rh_email_plain($email_site_name) . ' [' . $inquiry['reference_number'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Gym Confirmed Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send gym membership cancelled email (mirrors sendConferenceCancelledEmail).
 */
function sendGymCancelledEmail(array $inquiry)
{
    $emailCtx = rh_email_context(['kind' => 'gym_cancelled'] + rh_email_ctx_account('gym', $inquiry['id'] ?? null, $inquiry['reference_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_from_email, $email_site_name;

    try {
        $htmlBody = '
            <h1 style="color: #dc3545; text-align: center;">Gym Membership Booking Cancelled</h1>
            <p>Dear ' . htmlspecialchars($inquiry['name']) . ',</p>
            <p>We regret to inform you that your gym membership booking with <strong>' . htmlspecialchars($email_site_name) . '</strong> has been cancelled.</p>

            <div style="background: #FAF6F0; border: 2px solid #dc3545; padding: 20px; margin: 20px 0; border-radius: 10px;">
                <h2 style="color: #dc3545; margin-top: 0;text-align:left;">Cancelled Booking Details</h2>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Reference:</td><td style="padding:10px 0 10px 6px;color: #dc3545; font-weight: bold; font-size: 18px;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($inquiry['reference_number']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Package:</td><td style="padding:10px 0 10px 6px;color: #333;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . htmlspecialchars($inquiry['membership_type'] ?? 'N/A') . '</td></tr></table>
            </div>

            <div style="background: #f8d7da; padding: 15px; border-left: 4px solid #dc3545; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #721c24; margin-top: 0;text-align:left;">&#10060; Booking Status: Cancelled</h3>
                <p style="color: #721c24; margin: 0;">
                    <strong>This booking has been cancelled.</strong><br>
                    If you believe this is an error, please contact us immediately.
                </p>
            </div>

            <p>If you have any questions or would like to rebook, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

            <p>We hope to have the opportunity to serve you in the future.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        return sendEmail(
            $inquiry['email'],
            $inquiry['name'],
            'Gym Membership Cancelled - ' . rh_email_plain($email_site_name) . ' [' . $inquiry['reference_number'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Gym Cancelled Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

if (!function_exists('rh_quote_email_total')) {
    /**
     * Gym / event quotation email total = the attached quotation PDF's total (generateGymQuotationPDF /
     * generateEventInquiryQuotationPDF): the locked total_with_vat, else total_amount plus VAT, the VAT derived from the
     * current mode when only the rate is stored (vat_amount missing, vat_rate above 0), as in the conference quotation.
     */
    function rh_quote_email_total(array $row): float
    {
        $base = (float)($row['total_amount'] ?? 0);
        $vat = (float)($row['vat_amount'] ?? 0);
        if ($vat <= 0 && (float)($row['vat_rate'] ?? 0) > 0) {
            $vat = vat_components($base)['vat'];
        }
        $total = (float)($row['total_with_vat'] ?? 0);
        if ($total <= 0) {
            // Inclusive mode: the priced amount already contains VAT.
            $total = vat_mode() === 'inclusive' ? $base : $base + $vat;
        }
        return $total;
    }
}

/**
 * Send gym membership quotation email (mirrors sendConferenceQuotationEmail,
 * simplified: no PDF attachment / WhatsApp — gym has no per-room booking
 * complexity that would justify the extra generator subsystem conference has).
 */
function sendGymQuotationEmail(array $inquiry, array $options = []): array
{
    $emailCtx = rh_email_context(['kind' => 'gym_quotation'] + rh_email_ctx_account('gym', $inquiry['id'] ?? null, $inquiry['reference_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_log_enabled, $email_site_name;

    try {
        $recipientEmail = trim((string)($inquiry['email'] ?? ''));
        if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Gym inquiry does not have a valid email address.');
        }

        $siteName = $email_site_name ?: getSetting('site_name', 'Hotel');
        $currency = (string)getSetting('currency_symbol', 'MWK');
        $validDays = max(1, (int)($options['valid_days'] ?? 7));
        $notes = trim((string)($options['quotation_notes'] ?? ''));
        $attachPdf = (bool)($options['attach_pdf'] ?? true);
        $sendWhatsapp = (bool)($options['send_whatsapp'] ?? true);
        $validUntil = (new DateTime())->modify('+' . $validDays . ' days');

        $quoteRef = trim((string)($options['quote_reference'] ?? ''));
        if ($quoteRef === '') {
            $quoteRef = 'GQ-' . strtoupper((string)($inquiry['reference_number'] ?? ('GYM-' . (int)($inquiry['id'] ?? 0))));
        }

        $totalAmount = rh_quote_email_total($inquiry); // same total as the attached PDF (VAT from the rate when not stored)

        $subject = 'Gym Membership Quotation - ' . $siteName . ' [' . $quoteRef . ']';
        $htmlBody = '<h1 style="color:#8B7355;text-align:center;">Gym Membership Quotation</h1>'
            . '<p>Dear ' . htmlspecialchars((string)($inquiry['name'] ?? 'Member'), ENT_QUOTES, 'UTF-8') . ',</p>'
            . '<p>Thank you for your gym membership enquiry. Please find your quotation details below.</p>'
            . '<p><strong>Inquiry Ref:</strong> ' . htmlspecialchars((string)($inquiry['reference_number'] ?? ''), ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Quotation Ref:</strong> ' . htmlspecialchars($quoteRef, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Package:</strong> ' . htmlspecialchars((string)($inquiry['membership_type'] ?? ''), ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Total:</strong> ' . htmlspecialchars(rh_pdf_money($totalAmount), ENT_QUOTES, 'UTF-8') . '<br>' // exactly as the PDF prints it (rh_pdf_money, hotel currency, "MWK 1,234.56")
            . '<strong>Valid Until:</strong> ' . $validUntil->format('F j, Y') . '</p>';

        if ($notes !== '') {
            $htmlBody .= '<p><strong>Notes:</strong><br>' . nl2br(htmlspecialchars($notes, ENT_QUOTES, 'UTF-8')) . '</p>';
        }

        $htmlBody .= '<p>To confirm this quotation, reply to this email'
            . str_replace(' or call ', ' or contact us at ', rh_email_or_call()) . '.</p>';

        $result = ['success' => false, 'message' => 'Unable to send quotation email.'];
        if ($attachPdf) {
            if (!function_exists('generateGymQuotationPDF')) {
                require_once __DIR__ . '/invoice.php';
            }
            $pdfContent = generateGymQuotationPDF($inquiry, [
                'valid_days' => $validDays,
                'quotation_notes' => $notes,
                'quote_reference' => $quoteRef,
            ]);
            $result = sendEmailWithBinaryAttachment(
                $recipientEmail,
                (string)($inquiry['name'] ?? 'Member'),
                $subject,
                $htmlBody,
                $pdfContent,
                'Gym-Quotation-' . $quoteRef . '.pdf',
                'application/pdf',
                '' // text part made from the HTML (rh_email_html_to_text)
            );
        } else {
            $result = sendEmail($recipientEmail, (string)($inquiry['name'] ?? 'Member'), $subject, $htmlBody);
        }

        if (!empty($result['success']) && $email_log_enabled) {
            logEmail($recipientEmail, (string)($inquiry['name'] ?? ''), $subject, 'sent');
        }

        if (!empty($result['success']) && $sendWhatsapp && empty($result['preview_url']) && function_exists('sendGymQuotationWhatsApp')) {
            $waResult = sendGymQuotationWhatsApp($inquiry, [
                'valid_days' => $validDays,
                'quote_reference' => $quoteRef,
                'quotation_notes' => $notes,
            ]);
            $result['whatsapp'] = $waResult;
            if (!empty($waResult['success'])) {
                $result['message'] = ($result['message'] ?? '') . ' WhatsApp quotation sent.';
            } elseif (!in_array($waResult['message'] ?? '', ['No contact phone', 'WhatsApp disabled'], true)) {
                $result['message'] = ($result['message'] ?? '') . ' WhatsApp not sent: ' . ($waResult['message'] ?? 'Unknown error');
            }
        }

        return $result;
    } catch (Exception $e) {
        error_log("Send Gym Quotation Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send guest confirmation email for a new event booking/RSVP (mirrors
 * sendGymBookingEmail — the initial guest acknowledgement, not the admin
 * "confirmed" status email below).
 */
function sendEventBookingConfirmedEmail(array $inquiry): array
{
    $emailCtx = rh_email_context(['kind' => 'event_confirmed'] + rh_email_ctx_account('event', $inquiry['id'] ?? null, $inquiry['reference_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_from_email, $email_site_name;

    try {
        $htmlBody = '
            <h1 style="color: #8B7355; text-align: center;">Event Booking Confirmed!</h1>
            <p>Dear ' . htmlspecialchars($inquiry['name']) . ',</p>
            <p>Great news! Your event booking with <strong>' . htmlspecialchars($email_site_name) . '</strong> has been confirmed by our team.</p>

            <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
                <h2 style="color: #8B7355; margin-top: 0;text-align:left;">Booking Details</h2>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($inquiry['reference_number']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event:</td><td style="padding:10px 0 10px 6px;color: #333;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($inquiry['event_title'] ?? 'N/A') . '</td></tr></table>

                ' . (!empty($inquiry['event_date']) ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Event Date:</td><td style="padding:10px 0 10px 6px;color: #333;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($inquiry['event_date'])) . '</td></tr></table>' : '') . '

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Attendees:</td><td style="padding:10px 0 10px 6px;color: #333;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . (int)($inquiry['guests'] ?? 1) . '</td></tr></table>
            </div>

            <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #155724; margin-top: 0;text-align:left;">&#9989; Booking Status: Confirmed</h3>
                <p style="color: #155724; margin: 0;">
                    <strong>Your event booking is now confirmed!</strong><br>
                    We look forward to seeing you at ' . htmlspecialchars($email_site_name) . '.
                </p>
            </div>

            <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        return sendEmail(
            $inquiry['email'],
            $inquiry['name'],
            'Event Booking Confirmed - ' . rh_email_plain($email_site_name) . ' [' . $inquiry['reference_number'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Event Booking Confirmed Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send event booking cancelled email (mirrors sendGymCancelledEmail).
 */
function sendEventCancelledEmail(array $inquiry): array
{
    $emailCtx = rh_email_context(['kind' => 'event_cancelled'] + rh_email_ctx_account('event', $inquiry['id'] ?? null, $inquiry['reference_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_from_email, $email_site_name;

    try {
        $htmlBody = '
            <h1 style="color: #dc3545; text-align: center;">Event Booking Cancelled</h1>
            <p>Dear ' . htmlspecialchars($inquiry['name']) . ',</p>
            <p>We regret to inform you that your event booking with <strong>' . htmlspecialchars($email_site_name) . '</strong> has been cancelled.</p>

            <div style="background: #FAF6F0; border: 2px solid #dc3545; padding: 20px; margin: 20px 0; border-radius: 10px;">
                <h2 style="color: #dc3545; margin-top: 0;text-align:left;">Cancelled Booking Details</h2>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Reference:</td><td style="padding:10px 0 10px 6px;color: #dc3545; font-weight: bold; font-size: 18px;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($inquiry['reference_number']) . '</td></tr></table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Event:</td><td style="padding:10px 0 10px 6px;color: #333;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . htmlspecialchars($inquiry['event_title'] ?? 'N/A') . '</td></tr></table>
            </div>

            <div style="background: #f8d7da; padding: 15px; border-left: 4px solid #dc3545; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #721c24; margin-top: 0;text-align:left;">&#10060; Booking Status: Cancelled</h3>
                <p style="color: #721c24; margin: 0;">
                    <strong>This booking has been cancelled.</strong><br>
                    If you believe this is an error, please contact us immediately.
                </p>
            </div>

            <p>If you have any questions or would like to rebook, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

            <p>We hope to have the opportunity to serve you in the future.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        return sendEmail(
            $inquiry['email'],
            $inquiry['name'],
            'Event Booking Cancelled - ' . rh_email_plain($email_site_name) . ' [' . $inquiry['reference_number'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Event Cancelled Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send event *booking* quotation email — i.e. a follow-up quotation for an
 * existing event_inquiries row (mirrors sendGymQuotationEmail, simplified:
 * no PDF attachment / WhatsApp, same rationale as gym).
 *
 * Distinct from sendEventQuotationEmail() below, which is a pre-booking
 * sales-outreach quotation admins send directly against an `events` listing
 * row (no inquiry/booking required) via events-management.php's
 * "send_event_quotation" action — keep both, they serve different flows.
 */
function sendEventInquiryQuotationEmail(array $inquiry, array $options = []): array
{
    $emailCtx = rh_email_context(['kind' => 'event_quotation'] + rh_email_ctx_account('event', $inquiry['id'] ?? null, $inquiry['reference_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_log_enabled, $email_site_name;

    try {
        $recipientEmail = trim((string)($inquiry['email'] ?? ''));
        if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Event inquiry does not have a valid email address.');
        }

        $siteName = $email_site_name ?: getSetting('site_name', 'Hotel');
        $currency = (string)getSetting('currency_symbol', 'MWK');
        $validDays = max(1, (int)($options['valid_days'] ?? 7));
        $notes = trim((string)($options['quotation_notes'] ?? ''));
        $attachPdf = (bool)($options['attach_pdf'] ?? true);
        $sendWhatsapp = (bool)($options['send_whatsapp'] ?? true);
        $validUntil = (new DateTime())->modify('+' . $validDays . ' days');

        $quoteRef = trim((string)($options['quote_reference'] ?? ''));
        if ($quoteRef === '') {
            $quoteRef = 'EQ-' . strtoupper((string)($inquiry['reference_number'] ?? ('EVT-' . (int)($inquiry['id'] ?? 0))));
        }

        $totalAmount = rh_quote_email_total($inquiry); // same total as the attached PDF (VAT from the rate when not stored)

        $subject = 'Event Booking Quotation - ' . $siteName . ' [' . $quoteRef . ']';
        $htmlBody = '<h1 style="color:#8B7355;text-align:center;">Event Booking Quotation</h1>'
            . '<p>Dear ' . htmlspecialchars((string)($inquiry['name'] ?? 'Attendee'), ENT_QUOTES, 'UTF-8') . ',</p>'
            . '<p>Thank you for your event enquiry. Please find your quotation details below.</p>'
            . '<p><strong>Inquiry Ref:</strong> ' . htmlspecialchars((string)($inquiry['reference_number'] ?? ''), ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Quotation Ref:</strong> ' . htmlspecialchars($quoteRef, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Event:</strong> ' . htmlspecialchars((string)($inquiry['event_title'] ?? ''), ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Total:</strong> ' . htmlspecialchars(rh_pdf_money($totalAmount), ENT_QUOTES, 'UTF-8') . '<br>' // exactly as the PDF prints it (rh_pdf_money, hotel currency, "MWK 1,234.56")
            . '<strong>Valid Until:</strong> ' . $validUntil->format('F j, Y') . '</p>';

        if ($notes !== '') {
            $htmlBody .= '<p><strong>Notes:</strong><br>' . nl2br(htmlspecialchars($notes, ENT_QUOTES, 'UTF-8')) . '</p>';
        }

        $htmlBody .= '<p>To confirm this quotation, reply to this email'
            . str_replace(' or call ', ' or contact us at ', rh_email_or_call()) . '.</p>';

        $result = ['success' => false, 'message' => 'Unable to send quotation email.'];
        if ($attachPdf) {
            if (!function_exists('generateEventInquiryQuotationPDF')) {
                require_once __DIR__ . '/invoice.php';
            }
            $pdfContent = generateEventInquiryQuotationPDF($inquiry, [
                'valid_days' => $validDays,
                'quotation_notes' => $notes,
                'quote_reference' => $quoteRef,
            ]);
            $result = sendEmailWithBinaryAttachment(
                $recipientEmail,
                (string)($inquiry['name'] ?? 'Attendee'),
                $subject,
                $htmlBody,
                $pdfContent,
                'Event-Quotation-' . $quoteRef . '.pdf',
                'application/pdf',
                '' // text part made from the HTML (rh_email_html_to_text)
            );
        } else {
            $result = sendEmail($recipientEmail, (string)($inquiry['name'] ?? 'Attendee'), $subject, $htmlBody);
        }

        if (!empty($result['success']) && $email_log_enabled) {
            logEmail($recipientEmail, (string)($inquiry['name'] ?? ''), $subject, 'sent');
        }

        if (!empty($result['success']) && $sendWhatsapp && empty($result['preview_url']) && function_exists('sendEventInquiryQuotationWhatsApp')) {
            $waResult = sendEventInquiryQuotationWhatsApp($inquiry, [
                'valid_days' => $validDays,
                'quote_reference' => $quoteRef,
                'quotation_notes' => $notes,
            ]);
            $result['whatsapp'] = $waResult;
            if (!empty($waResult['success'])) {
                $result['message'] = ($result['message'] ?? '') . ' WhatsApp quotation sent.';
            } elseif (!in_array($waResult['message'] ?? '', ['No contact phone', 'WhatsApp disabled'], true)) {
                $result['message'] = ($result['message'] ?? '') . ' WhatsApp not sent: ' . ($waResult['message'] ?? 'Unknown error');
            }
        }

        return $result;
    } catch (Exception $e) {
        error_log("Send Event Inquiry Quotation Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send booking cancelled email
 */
function sendBookingCancelledEmail(array $booking, string $cancellation_reason = '')
{
    $emailCtx = rh_email_context(['kind' => 'booking_cancelled'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Get room details
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Room not found");
        }

        $templateVars = buildBookingEmailVariables($booking, $room, [
            'cancellation_reason' => $cancellation_reason
        ]);
        $dbTemplate = renderBookingEmailTemplate('booking_cancelled', $templateVars);
        if ($dbTemplate) {
            $ccEmails = getCCEmails();
            $emailResult = sendEmailWithCC(
                $booking['guest_email'],
                $booking['guest_name'],
                $dbTemplate['subject'],
                $dbTemplate['html_body'],
                $dbTemplate['text_body'],
                $ccEmails
            );
            // The saved "Booking Cancelled" template replaces only the email; the guest and hotel WhatsApp still go,
            // exactly as with the built-in email below (owner 2026-11-12: a saved template used to skip both).
            $whatsappResult = ['guest' => ['success' => false, 'message' => 'WhatsApp not available'], 'hotel' => ['success' => false, 'message' => 'WhatsApp not available']];
            if (function_exists('sendBookingCancelledWhatsApp') && function_exists('isWhatsAppEnabled') && isWhatsAppEnabled()) {
                $bookingForWhatsApp = $booking;
                $bookingForWhatsApp['room_name'] = $room['name'];
                $whatsappResult = sendBookingCancelledWhatsApp($bookingForWhatsApp, $room);
            }
            $emailResult['whatsapp_guest_sent'] = $whatsappResult['guest']['success'] ?? false;
            $emailResult['whatsapp_hotel_sent'] = $whatsappResult['hotel']['success'] ?? false;
            return $emailResult;
        }

        // Prepare email content
        $htmlBody = '
        <h1 style="color: #dc3545; text-align: center;">Booking Cancelled</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>We regret to inform you that your booking with <strong>' . htmlspecialchars($email_site_name) . '</strong> has been cancelled.</p>

        <div style="background: #FAF6F0; border: 2px solid #dc3545; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #dc3545; margin-top: 0;;text-align:left;">Cancelled Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #dc3545; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Nights:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_nights'] . ' night' . ($booking['number_of_nights'] != 1 ? 's' : '') . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Guests:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_guests'] . ' guest' . ($booking['number_of_guests'] != 1 ? 's' : '') . '</td></tr></table>

            ' . rh_booking_tax_rows_html($booking) . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . getSetting('currency_symbol') . ' ' . number_format(rh_booking_owed($booking)['owed'], 0) . '</td></tr></table>
        </div>';

        if ($cancellation_reason) {
            $htmlBody .= '
            <div style="background: #fff3cd; padding: 15px; border-left: 4px solid #ffc107; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #856404; margin-top: 0;;text-align:left;">Cancellation Reason</h3>
                <p style="color: #856404; margin: 0;">' . htmlspecialchars($cancellation_reason) . '</p>
            </div>';
        }

        $htmlBody .= rh_email_group_rooms_html($booking, true); // a group: every room with its state ('' otherwise)
        $htmlBody .= rh_email_cancel_policy_blocks($templateVars, true); // cancellation policy ('' without one)

        $htmlBody .= '
        <div style="background: #f8d7da; padding: 15px; border-left: 4px solid #dc3545; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #721c24; margin-top: 0;;text-align:left;">❌ Booking Status: Cancelled</h3>
            <p style="color: #721c24; margin: 0;">
                <strong>This booking has been cancelled.</strong><br>
                If you believe this is an error, please contact us immediately.
            </p>
        </div>

        <p>If you have any questions or would like to make a new booking, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

        <p>We hope to have the opportunity to serve you in the future.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Get CC emails for invoice recipients
        $ccEmails = getCCEmails();

        // Send email with CC to admin/invoice recipients
        $emailResult = sendEmailWithCC(
            $booking['guest_email'],
            $booking['guest_name'],
            'Booking Cancelled - ' . rh_email_plain($email_site_name) . ' [' . $booking['booking_reference'] . ']',
            $htmlBody,
            '',
            $ccEmails
        );

        // Send WhatsApp notification if enabled
        $whatsappResult = ['guest' => ['success' => false, 'message' => 'WhatsApp not available'], 'hotel' => ['success' => false, 'message' => 'WhatsApp not available']];
        if (function_exists('sendBookingCancelledWhatsApp') && function_exists('isWhatsAppEnabled') && isWhatsAppEnabled()) {
            $bookingForWhatsApp = $booking;
            $bookingForWhatsApp['room_name'] = $room['name'];
            $whatsappResult = sendBookingCancelledWhatsApp($bookingForWhatsApp, $room);
        }

        return [
            'success' => $emailResult['success'],
            'message' => $emailResult['message'],
            'whatsapp_guest_sent' => $whatsappResult['guest']['success'] ?? false,
            'whatsapp_hotel_sent' => $whatsappResult['hotel']['success'] ?? false
        ];
    } catch (Exception $e) {
        error_log("Send Booking Cancelled Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * A quiet cancel (staff unticked "Email the guest", owner 2026-11-12): nothing goes to the guest, but the hotel's own
 * WhatsApp alert still goes when WhatsApp is on. Called after the cancel is saved; never throws.
 */
function sendBookingCancelledHotelAlert(array $booking): array
{
    global $pdo;
    try {
        if (!function_exists('sendBookingCancelledWhatsApp') || !function_exists('isWhatsAppEnabled') || !isWhatsAppEnabled()) {
            return ['success' => false, 'message' => 'WhatsApp disabled'];
        }
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id'] ?? 0]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $booking['room_name'] = $room['name'] ?? ($booking['room_name'] ?? '');
        $r = sendBookingCancelledWhatsApp($booking, $room, 'hotel');
        return $r['hotel'] ?? ['success' => false, 'message' => 'Unknown'];
    } catch (\Throwable $e) {
        error_log('sendBookingCancelledHotelAlert: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send booking room upgrade email
 */
function sendBookingRoomUpgradeEmail(array $booking)
{
    $emailCtx = rh_email_context(['kind' => 'booking_room_upgrade'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        $old_room_name = $booking['old_room_name'] ?? 'Previous Room';
        $new_room_name = $booking['new_room_name'] ?? 'New Room';
        $old_total = (float)($booking['old_total'] ?? 0);
        $new_total = (float)($booking['new_total'] ?? 0);
        $price_difference = (float)($booking['price_difference'] ?? 0);
        // direction: upgrade | downgrade | same ; pricing: charge | keep (set by rh_apply_room_type_change)
        $direction = (string)($booking['change_direction'] ?? 'upgrade');
        $pricing = (string)($booking['change_pricing'] ?? 'charge');
        $inHouse = ($booking['status'] ?? '') === 'checked-in';
        if ($direction === 'upgrade') {
            $heading = $pricing === 'keep' ? 'Complimentary Room Upgrade' : 'Room Upgrade Confirmed';
            $intro = $pricing === 'keep'
                ? 'We are delighted to let you know that your booking has been upgraded to a better room <strong>at no extra charge</strong>.'
                : 'Your booking has been upgraded to a better room, as arranged.';
            $closing = 'We hope you enjoy your enhanced stay with us!';
        } elseif ($direction === 'downgrade') {
            $heading = 'Change to Your Room';
            $intro = 'We have moved your booking to a different room type. We apologise for any inconvenience and thank you for your understanding.';
            $closing = 'If anything about the new room does not suit you, please speak to reception and we will do our best to help.';
        } else {
            $heading = 'Room Change Confirmed';
            $intro = 'Your booking has been moved to a different room type.';
            $closing = 'We look forward to hosting you.';
        }

        $currency_symbol = getSetting('currency_symbol');

        $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">' . $heading . '</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>' . $intro . ' (<strong>' . htmlspecialchars($email_site_name) . '</strong>)</p>

        <div style="background: #FAF6F0; border: 2px solid #8B7355; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Room Change Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>

            <div style="background: #fff3cd; padding: 12px; border-radius: 6px; margin: 16px 0;">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 6px;"><tr><td style="padding:6px 8px 6px 0;font-weight:bold;color:#666;width:44%;vertical-align:top;">Previous Room:</td><td style="padding:6px 0 6px 8px;color:#666;text-decoration:line-through;text-align:left;vertical-align:top;">' . htmlspecialchars($old_room_name) . '</td></tr></table>
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:6px 8px 6px 0;font-weight:bold;color:#28a745;font-size:16px;width:44%;vertical-align:top;">New Room:</td><td style="padding:6px 0 6px 8px;color:#28a745;font-weight:bold;font-size:16px;text-align:left;vertical-align:top;">' . htmlspecialchars($new_room_name) . '</td></tr></table>
            </div>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>

            <div style="background: #e7f3ff; padding: 12px; border-radius: 6px; margin: 16px 0;">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 6px;"><tr><td style="padding:6px 8px 6px 0;font-weight:bold;color:#666;width:44%;vertical-align:top;">Previous Total:</td><td style="padding:6px 0 6px 8px;color:#666;text-align:left;vertical-align:top;">' . $currency_symbol . ' ' . number_format($old_total, 0) . '</td></tr></table>
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:6px 8px 6px 0;font-weight:bold;color:#666;width:44%;vertical-align:top;">New Total:</td><td style="padding:6px 0 6px 8px;color:#333;text-align:left;vertical-align:top;">' . $currency_symbol . ' ' . number_format($new_total, 0) . '</td></tr></table>';

        if ($price_difference > 0) {
            $htmlBody .= '
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;border-top:1px dashed #ccc;"><tr><td style="padding:8px 8px 6px 0;font-weight:bold;color:#dc3545;width:44%;vertical-align:top;">Additional Amount:</td><td style="padding:8px 0 6px 8px;color:#dc3545;font-weight:bold;font-size:16px;text-align:left;vertical-align:top;">+' . $currency_symbol . ' ' . number_format($price_difference, 0) . '</td></tr></table>
                <p style="margin: 8px 0 0 0; font-size: 12px; color: #666;">* ' . ($inHouse ? 'This has been added to your bill and is settled at check-out.' : 'Please pay the additional amount before or at check-in.') . '</p>';
        } elseif ($price_difference < 0) {
            $htmlBody .= '
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;border-top:1px dashed #ccc;"><tr><td style="padding:8px 8px 6px 0;font-weight:bold;color:#28a745;width:44%;vertical-align:top;">Reduction:</td><td style="padding:8px 0 6px 8px;color:#28a745;font-weight:bold;font-size:16px;text-align:left;vertical-align:top;">-' . $currency_symbol . ' ' . number_format(abs($price_difference), 0) . '</td></tr></table>
                <p style="margin: 8px 0 0 0; font-size: 12px; color: #666;">* Your total has been reduced to reflect the new room. Any amount you have overpaid will be refunded or held as credit.</p>';
        } else {
            $htmlBody .= '
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;border-top:1px dashed #ccc;"><tr><td style="padding:8px 8px 6px 0;font-weight:bold;color:#8B7355;width:44%;vertical-align:top;">Price Adjustment:</td><td style="padding:8px 0 6px 8px;color:#8B7355;text-align:left;vertical-align:top;">No change in total amount</td></tr></table>';
        }

        $htmlBody .= '
            </div>
        </div>

        <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
            <p style="color: #155724; margin: 0;">
                Your room type is now <strong>' . htmlspecialchars($new_room_name) . '</strong> (previously ' . htmlspecialchars($old_room_name) . ').
                ' . $closing . '
            </p>
        </div>

        <p>If you have any questions about this change, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Get CC emails
        $ccEmails = getCCEmails();

        // Send email with CC
        $emailResult = sendEmailWithCC(
            $booking['guest_email'],
            $booking['guest_name'],
            $heading . ' - ' . $email_site_name . ' [' . $booking['booking_reference'] . ']',
            $htmlBody,
            '',
            $ccEmails
        );

        return [
            'success' => $emailResult['success'],
            'message' => $emailResult['message']
        ];
    } catch (Exception $e) {
        error_log("Send Room Upgrade Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send email with CC recipients
 */
function sendEmailWithCC(string $to, ?string $toName, string $subject, string $htmlBody, string $textBody = '', array $ccEmails = [])
{
    global $email_from_name, $email_from_email, $email_admin_email;
    global $smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_secure, $smtp_timeout, $smtp_debug;
    global $email_bcc_admin, $development_mode, $email_log_enabled, $email_preview_enabled;

    $subject = rh_email_plain($subject); // a subject is plain text: no entities from an edited template, no header break

    // If in development mode and no password or preview enabled, show preview
    if ($development_mode && (empty($smtp_password) || $email_preview_enabled)) {
        return createEmailPreview($to, $toName, $subject, $htmlBody, $textBody);
    }

    try {
        // Create PHPMailer instance
        $mail = new PHPMailer(true);

        // Server settings
        $mail->isSMTP();
        $mail->Host = $smtp_host;
        $mail->SMTPAuth = true;
        $mail->Username = $smtp_username;
        $mail->Password = $smtp_password;
        $mail->SMTPSecure = $smtp_secure;
        $mail->Port = $smtp_port;
        $mail->Timeout = $smtp_timeout;

        if ($smtp_debug > 0) {
            $mail->SMTPDebug = $smtp_debug;
        }

        // Recipients — use smtp_username as From (relay requirement); Reply-To points to hotel address
        $smtpSecureNormCC = strtolower(trim((string)$smtp_secure));
        if ($smtpSecureNormCC === '' && (int)$smtp_port === 587) {
            $smtpSecureNormCC = 'tls';
            $mail->SMTPSecure = $smtpSecureNormCC;
        } elseif ($smtpSecureNormCC === '' && (int)$smtp_port === 465) {
            $smtpSecureNormCC = 'ssl';
            $mail->SMTPSecure = $smtpSecureNormCC;
        }
        rh_mail_apply_identity($mail, (string)$smtp_username, (string)($email_from_name ?: getSetting('site_name', '')));
        $mail->addAddress($to, $toName ?? '');

        // Hotel copy addresses (getCCEmails) go as hidden copies: guests never see internal addresses
        rh_mail_add_hidden_copies($mail, array_map('strval', $ccEmails), $to);

        rh_mail_add_staff_bcc($mail, $to, (bool)$email_bcc_admin);

        // Content — force UTF-8
        $mail->CharSet  = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_BASE64;
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = hotel_embed_logo_cid($mail, wrapEmailTemplate($htmlBody, $subject));
        $mail->AltBody = $textBody ?: rh_email_html_to_text($htmlBody);

        rh_test_platform_mail_apply($mail); // test platform: only the test recipient
        $mail->send();

        // Log email if enabled
        if ($email_log_enabled) {
            logEmail($to, $toName, $subject, 'sent');
        }
        rh_email_send_log_mail('sent', $mail, $subject, '', $to, $toName);

        return [
            'success' => true,
            'message' => 'Email sent successfully via SMTP'
        ];
    } catch (Exception $e) {
        error_log("PHPMailer Error: " . $e->getMessage());

        // Log error if enabled
        if ($email_log_enabled) {
            logEmail($to, $toName, $subject, 'failed', $e->getMessage());
        }
        if (!$development_mode) { // one send = one row: the preview below logs it as 'preview'
            rh_email_send_log_mail('failed', $mail ?? null, $subject, $e->getMessage(), $to, $toName);
        }

        // If development mode, show preview instead of failing
        if ($development_mode) {
            return createEmailPreview($to, $toName, $subject, $htmlBody, $textBody);
        }

        return [
            'success' => false,
            'message' => 'Failed to send email: ' . $e->getMessage()
        ];
    }
}

/**
 * Get CC emails from settings
 */
function getCCEmails()
{
    // Never throws: a missing or unreadable setting must not break the booking action that sends the email.
    try {
        $db = $GLOBALS['pdo'] ?? null;
        if (!($db instanceof PDO)) {
            return [];
        }
        $stmt = $db->prepare("SELECT setting_value FROM email_settings WHERE setting_key = 'cc_emails' LIMIT 1");
        $stmt->execute();
        $value = $stmt->fetchColumn();

        if ($value !== false && trim((string)$value) !== '') {
            $emails = json_decode((string)$value, true);
            if (!is_array($emails)) {
                // Also accept a plain comma/semicolon separated list
                $emails = preg_split('/[,;\s]+/', (string)$value, -1, PREG_SPLIT_NO_EMPTY);
            }
            if (is_array($emails) && !empty($emails)) {
                return array_values(array_filter($emails, function ($email) {
                    return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL);
                }));
            }
        }
    } catch (Throwable $e) {
        error_log('Error getting CC emails: ' . $e->getMessage());
    }

    return [];
}

/**
 * Generate WhatsApp link with pre-filled message
 */
function generateWhatsAppLink(array $booking, array $room)
{
    $whatsapp_number = getSetting('whatsapp_number', getSetting('phone_main', ''));

    // Remove any non-numeric characters except +
    $whatsapp_number = preg_replace('/[^0-9+]/', '', $whatsapp_number);

    // Remove + if present (WhatsApp API format doesn't use +)
    $whatsapp_number = ltrim($whatsapp_number, '+');

    // Create pre-filled message
    $message = "Hello! I would like to confirm my tentative booking:\n\n";
    $message .= "📅 Booking Reference: " . $booking['booking_reference'] . "\n";
    $message .= "👤 Guest Name: " . $booking['guest_name'] . "\n";
    $message .= "🏨 Room: " . $room['name'] . "\n";
    $message .= "📆 Check-in: " . date('F j, Y', strtotime($booking['check_in_date'])) . "\n";
    $message .= "📆 Check-out: " . date('F j, Y', strtotime($booking['check_out_date'])) . "\n";
    $message .= "💰 Total Amount: " . getSetting('currency_symbol') . ' ' . number_format((function_exists('rh_booking_full_total') ? rh_booking_full_total($booking) : (float)($booking['total_amount'] ?? 0)), 0) . "\n\n";
    $message .= "Please confirm my booking. Thank you!";

    return 'https://wa.me/' . $whatsapp_number . '?text=' . urlencode($message);
}

/**
 * Send a booking reminder email.
 *
 * This single email serves two DISTINCT conditions and must never conflate them:
 *   1. Missed / upcoming check-in (a potential no-show) — driven by check_in_date.
 *   2. Overdue checkout (guest has arrived but not departed) — driven by check_out_date.
 *
 * Precedence rules (highest first):
 *   - A no-show / cancelled / checked-out / completed / expired booking NEVER
 *     receives a reminder. No-show status supersedes all time-based logic.
 *   - A booking that has NOT been checked in is always treated as a potential
 *     no-show (check-in reminder) — even if its checkout date has also elapsed.
 *     It is NEVER framed as a late checkout.
 *   - Only a genuinely checked-in booking past its checkout date is treated as
 *     an overdue checkout.
 */
function sendBookingReminderEmail(array $booking): array
{
    $emailCtx = rh_email_context(['kind' => 'booking_reminder'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_site_name;

    try {
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception('Room not found');
        }

        $status = (string)($booking['status'] ?? '');

        // ── PRECEDENCE GUARD ───────────────────────────────────────────────
        // A no-show (or otherwise closed) booking must NEVER generate a
        // late/overdue reminder. This is enforced here, independent of the
        // caller, so the rule holds no matter which code path invokes it.
        $blockedStatuses = ['no-show', 'cancelled', 'checked-out', 'completed', 'expired'];
        if (in_array($status, $blockedStatuses, true)) {
            throw new Exception('Reminder emails cannot be sent for ' . ($status !== '' ? $status : 'closed') . ' bookings.');
        }

        $today        = new DateTime('today');
        $checkInDate  = (string)($booking['check_in_date'] ?? '');
        $checkOutDate = (string)($booking['check_out_date'] ?? '');
        $checkInObj   = $checkInDate  !== '' ? (new DateTime($checkInDate))->setTime(0, 0, 0)  : null;
        $checkOutObj  = $checkOutDate !== '' ? (new DateTime($checkOutDate))->setTime(0, 0, 0) : null;

        $hasCheckedIn   = ($status === 'checked-in');
        $checkInPassed  = $checkInObj  ? ($checkInObj  < $today) : false;
        $checkOutPassed = $checkOutObj ? ($checkOutObj < $today) : false;

        if ($hasCheckedIn && $checkOutPassed) {
            // ── OVERDUE CHECKOUT ── guest arrived but has not departed.
            $daysOverdue = (int)$checkOutObj->diff($today)->days;
            $urgencyLine = '<p style="margin:0 0 16px;color:#b0552b;font-weight:600;">'
                . 'Your checkout date was ' . $daysOverdue . ' day' . ($daysOverdue === 1 ? '' : 's')
                . ' ago. Please contact reception to complete your checkout or to extend your stay.</p>';
            $referenceLabel = 'Checkout';
            $referenceDate  = $checkOutDate;
        } else {
            // ── MISSED / UPCOMING CHECK-IN (potential no-show) ──
            // Any not-yet-checked-in booking lands here, including ones whose
            // checkout date has also elapsed — it is a no-show candidate, not a
            // late checkout.
            $daysOverdue = $checkInPassed ? (int)$checkInObj->diff($today)->days : 0;
            if ($checkInPassed) {
                $urgencyLine = '<p style="margin:0 0 16px;color:#b0552b;font-weight:600;">'
                    . 'Your check-in date was ' . $daysOverdue . ' day' . ($daysOverdue === 1 ? '' : 's')
                    . ' ago. Please contact us to confirm your arrival or to reschedule.</p>';
            } elseif ($checkInObj && $checkInObj == $today) {
                $urgencyLine = '<p style="margin:0 0 16px;color:#7a5c2e;font-weight:600;">Your check-in is today. We are expecting you and your room is ready.</p>';
            } else {
                $urgencyLine = '<p style="margin:0 0 16px;">Your upcoming stay at <strong>'
                    . htmlspecialchars((string)$email_site_name, ENT_QUOTES, 'UTF-8') // a tag value is never filled again: the hotel name itself, not the site_name tag
                    . '</strong> is approaching. We wanted to remind you of your reservation details.</p>';
            }
            $referenceLabel = 'Check-in';
            $referenceDate  = $checkInDate;
        }

        $templateVars = buildBookingEmailVariables($booking, $room, [
            'days_overdue'   => (string)max(0, $daysOverdue),
            'urgency_notice' => $urgencyLine,
        ]);
        $dbTemplate = renderBookingEmailTemplate('booking_reminder', $templateVars);
        if ($dbTemplate) {
            return sendEmail(
                $booking['guest_email'],
                $booking['guest_name'],
                $dbTemplate['subject'],
                $dbTemplate['html_body'],
                $dbTemplate['text_body'] ?? ''
            );
        }

        // Fallback plain email if template not configured
        $subject = 'Reminder: Your stay at ' . getSetting('site_name', 'Hotel');
        $htmlBody = '<p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>'
            . $urgencyLine
            . '<p>Booking Reference: <strong>' . htmlspecialchars($booking['booking_reference']) . '</strong></p>'
            . '<p>Room: ' . htmlspecialchars($room['name']) . '</p>'
            . '<p>' . htmlspecialchars($referenceLabel) . ': ' . htmlspecialchars($referenceDate !== '' ? date('F j, Y', strtotime($referenceDate)) : '') . '</p>'
            . '<p>Please contact us if you have any questions.</p>';
        return sendEmail($booking['guest_email'], $booking['guest_name'], $subject, $htmlBody);
    } catch (Exception $e) {
        error_log('sendBookingReminderEmail error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send tentative booking confirmed email (sent when tentative booking is created)
 */
function sendTentativeBookingConfirmedEmail(array $booking)
{
    $emailCtx = rh_email_context(['kind' => 'tentative_confirmed'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // A group lead's own stored row (Confirm / Resend): print the whole party's total, as when it was booked.
        if ($pdo instanceof PDO) {
            $booking = rh_email_party_booking($pdo, $booking);
        }
        // Get room details
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Room not found");
        }

        // Get tentative settings
        // Booking expiry timers (Hotel Settings > Booking expiry). A hold without a time (bookings never expire)
        // promises no expiry and no reminder. {{tentative_duration_hours}} stays a plain number for owner templates.
        $tentative_duration_hours = rh_tentative_duration_hours();
        $holdHasExpiry = !empty($booking['tentative_expires_at']);
        $expires_at = $holdHasExpiry ? new DateTime((string)$booking['tentative_expires_at']) : null;
        // Whole hours left, rounded up (a 48-hour hold made a second ago reads 48, not 47); never below 0.
        $hours_until_expiry = $expires_at ? max(0, (int)ceil(($expires_at->getTimestamp() - time()) / 3600)) : 0;
        $reminderLabel = rh_hours_label(rh_tentative_reminder_hours());

        // Generate WhatsApp link
        $whatsapp_link = generateWhatsAppLink($booking, $room);

        $templateVars = buildBookingEmailVariables($booking, $room, [
            'tentative_duration_hours' => $holdHasExpiry ? (string)$tentative_duration_hours : '',
            'tentative_expires_at_formatted' => $expires_at ? $expires_at->format('F j, Y g:i A') : RH_HOLD_NO_EXPIRY_TEXT,
            'hours_until_expiry' => $expires_at ? (string)$hours_until_expiry : '',
            'whatsapp_link' => $whatsapp_link,
        ]);
        $renderedTemplate = renderBookingEmailTemplate('tentative_booking_created', $templateVars);
        if ($renderedTemplate !== null) {
            return sendEmail(
                $booking['guest_email'],
                $booking['guest_name'],
                $renderedTemplate['subject'],
                $renderedTemplate['html_body']
            );
        }

        // Prepare email content
        $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Tentative Booking Confirmed</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>Thank you for your interest in <strong>' . htmlspecialchars($email_site_name) . '</strong>. Your room has been placed on tentative hold.</p>

        <div style="background: #fff3cd; padding: 15px; border-left: 4px solid #ffc107; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #856404; margin-top: 0;;text-align:left;">⏰ Tentative Hold Period</h3>
            <p style="color: #856404; margin: 0;">
                ' . ($expires_at
                    ? '<strong>Your room is reserved until:</strong><br>
                ' . $expires_at->format('F j, Y') . ' at ' . $expires_at->format('g:i A') . '<br><br>
                You will receive a reminder email ' . $reminderLabel . ' before expiration.'
                    : '<strong>Your room is reserved:</strong><br>' . RH_HOLD_NO_EXPIRY_TEXT . '.') . '
            </p>
        </div>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Nights:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_nights'] . ' night' . ($booking['number_of_nights'] != 1 ? 's' : '') . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Guests:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_guests'] . ' guest' . ($booking['number_of_guests'] != 1 ? 's' : '') . '</td></tr></table>

            ' . rh_booking_tax_rows_html($booking) . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . getSetting('currency_symbol') . ' ' . number_format(rh_booking_owed($booking)['owed'], 0) . '</td></tr></table>
        </div>

        <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #155724; margin-top: 0;;text-align:left;">What Happens Next?</h3>
            <p style="color: #155724; margin: 0;">
                ' . ($expires_at
                    ? '<strong>1.</strong> You will receive a reminder ' . $reminderLabel . ' before expiration<br>
                <strong>2.</strong> Confirm your booking anytime before expiration via WhatsApp<br>
                <strong>3.</strong> No penalty if you decide not to book'
                    : '<strong>1.</strong> Confirm your booking with us via WhatsApp when you are ready<br>
                <strong>2.</strong> No penalty if you decide not to book') . '
            </p>
        </div>

        <div style="text-align: center; margin-top: 30px;">
            <a href="' . htmlspecialchars($whatsapp_link) . '"
               style="display: inline-block; background: #25D366; color: white; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: bold; font-size: 16px;"
               target="_blank">
                💬 Confirm My Booking Now via WhatsApp
            </a>
        </div>';

        if (!empty($booking['special_requests'])) {
            $htmlBody .= '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Special Requests</h3>
                <p style="color: #5C4A32; margin: 0;">' . htmlspecialchars($booking['special_requests']) . '</p>
            </div>';
        }

        $htmlBody .= (string)($templateVars['booked_rate_block'] ?? ''); // booked rate x nights, rate plan, room references ('' when none)

        $htmlBody .= '
        <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

        <p>Thank you for considering ' . htmlspecialchars($email_site_name) . '!</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Send email
        return sendEmail(
            $booking['guest_email'],
            $booking['guest_name'],
            'Tentative Booking Confirmed - ' . rh_email_plain($email_site_name) . ' [' . $booking['booking_reference'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Tentative Booking Confirmed Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send tentative booking reminder email (24 hours before expiration)
 */
function sendTentativeBookingReminderEmail(array $booking)
{
    $emailCtx = rh_email_context(['kind' => 'tentative_reminder'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Get room details
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Room not found");
        }

        // A hold without a time (bookings never expire) has nothing to be reminded about.
        if (empty($booking['tentative_expires_at'])) {
            return ['success' => false, 'message' => 'This hold has no expiry time, so no reminder is sent.'];
        }
        $expires_at = new DateTime((string)$booking['tentative_expires_at']);

        $templateVars = buildBookingEmailVariables($booking, $room, [
            'tentative_expires_at_formatted' => $expires_at->format('F j, Y g:i A'),
            'whatsapp_link' => generateWhatsAppLink($booking, $room),
        ]);
        $renderedTemplate = renderBookingEmailTemplate('tentative_booking_reminder', $templateVars);
        if ($renderedTemplate !== null) {
            return sendEmail(
                $booking['guest_email'],
                $booking['guest_name'],
                $renderedTemplate['subject'],
                $renderedTemplate['html_body']
            );
        }

        // Prepare email content
        $htmlBody = '
        <h1 style="color: #dc3545; text-align: center;">⏰ Your Tentative Booking Expires Soon</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>This is a friendly reminder that your tentative booking at <strong>' . htmlspecialchars($email_site_name) . '</strong> will expire in ' . rh_hours_label(rh_tentative_reminder_hours()) . '.</p>

        <div style="background: #f8d7da; padding: 15px; border-left: 4px solid #dc3545; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #721c24; margin-top: 0;;text-align:left;">Expiration Details</h3>
            <p style="color: #721c24; margin: 0;">
                <strong>Expires:</strong> ' . $expires_at->format('F j, Y') . ' at ' . $expires_at->format('g:i A') . '<br>
                <strong>Booking Reference:</strong> ' . htmlspecialchars($booking['booking_reference']) . '<br>
                <strong>Room:</strong> ' . htmlspecialchars($room['name']) . '
            </p>
        </div>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Your Booking</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>

            ' . rh_booking_tax_rows_html($booking) . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . getSetting('currency_symbol') . ' ' . number_format(rh_booking_owed($booking)['owed'], 0) . '</td></tr></table>
        </div>

        <div style="text-align: center; margin-top: 30px;">
            <a href="' . htmlspecialchars(generateWhatsAppLink($booking, $room)) . '"
               style="display: inline-block; background: #25D366; color: white; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: bold; font-size: 16px;"
               target="_blank">
                💬 Confirm My Booking Now via WhatsApp
            </a>
        </div>

        <p style="margin-top: 20px;">If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Send email
        return sendEmail(
            $booking['guest_email'],
            $booking['guest_name'],
            'Reminder: Tentative Booking Expiring Soon - ' . $booking['booking_reference'],
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Tentative Booking Reminder Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send tentative booking expired email (when booking expires)
 */
function sendTentativeBookingExpiredEmail(array $booking)
{
    $emailCtx = rh_email_context(['kind' => 'tentative_expired'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Get room details
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        $templateVars = buildBookingEmailVariables($booking, $room ?: null, [
            'tentative_expires_at_formatted' => !empty($booking['tentative_expires_at'])
                ? date('F j, Y g:i A', strtotime((string)$booking['tentative_expires_at']))
                : '',
        ]);
        $renderedTemplate = renderBookingEmailTemplate('tentative_booking_expired', $templateVars);
        if ($renderedTemplate !== null) {
            return sendEmail(
                $booking['guest_email'],
                $booking['guest_name'],
                $renderedTemplate['subject'],
                $renderedTemplate['html_body']
            );
        }

        // Prepare email content
        $htmlBody = '
        <h1 style="color: #6c757d; text-align: center;">Tentative Booking Expired</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>Your tentative booking at <strong>' . htmlspecialchars($email_site_name) . '</strong> has expired.</p>

        <div style="background: #e2e3e5; padding: 15px; border-left: 4px solid #6c757d; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #383d41; margin-top: 0;;text-align:left;">What This Means</h3>
            <p style="color: #383d41; margin: 0;">
                Your room hold has been released and is now available for other guests.<br>
                There is no penalty for an expired tentative booking.
            </p>
        </div>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Expired Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #6c757d; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name'] ?? 'N/A') . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>
        </div>

        <p>If you are still interested in booking with us, please visit our website to check availability and make a new booking.</p>

        <div style="text-align: center; margin-top: 30px;">
            <a href="' . htmlspecialchars($email_site_url) . '/booking.php"
               style="display: inline-block; background: #8B7355; color: #1A1A1A; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: bold;">
                Make a New Booking
            </a>
        </div>

        <p style="margin-top: 20px;">If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Send email
        return sendEmail(
            $booking['guest_email'],
            $booking['guest_name'],
            'Tentative Booking Expired - ' . $booking['booking_reference'],
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Tentative Booking Expired Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send tentative booking converted email (when converted to confirmed)
 */
function sendTentativeBookingConvertedEmail(array $booking)
{
    $emailCtx = rh_email_context(['kind' => 'tentative_converted'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Debug: Log what data we received
        error_log("sendTentativeBookingConvertedEmail called with booking data: " . json_encode($booking));

        // Check if room_id exists
        if (!isset($booking['room_id']) || empty($booking['room_id'])) {
            throw new Exception("Room ID not found in booking data. Available keys: " . implode(', ', array_keys($booking)));
        }

        // Get room details
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            throw new Exception("Room not found with ID: " . $booking['room_id']);
        }

        error_log("Room found: " . json_encode($room));

        $templateVars = buildBookingEmailVariables($booking, $room, [
            'conversion_status' => 'converted',
        ]);
        $renderedTemplate = renderBookingEmailTemplate('tentative_booking_converted', $templateVars);
        if ($renderedTemplate !== null) {
            return sendEmail(
                $booking['guest_email'],
                $booking['guest_name'],
                $renderedTemplate['subject'],
                $renderedTemplate['html_body']
            );
        }

        // Prepare email content specifically for conversion
        $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Booking Confirmed!</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>

        <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #155724; margin-top: 0;;text-align:left;">✅ Great News!</h3>
            <p style="color: #155724; margin: 0;">
                <strong>Your tentative booking has been successfully converted to a confirmed booking!</strong><br>
                Your reservation is now guaranteed and we look forward to welcoming you to ' . htmlspecialchars($email_site_name) . '.
            </p>
        </div>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Nights:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_nights'] . ' night' . ($booking['number_of_nights'] != 1 ? 's' : '') . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Number of Guests:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $booking['number_of_guests'] . ' guest' . ($booking['number_of_guests'] != 1 ? 's' : '') . '</td></tr></table>

            ' . rh_booking_tax_rows_html($booking) . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . getSetting('currency_symbol') . ' ' . number_format(rh_booking_owed($booking)['owed'], 0) . '</td></tr></table>
        </div>

        <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #155724; margin-top: 0;;text-align:left;">✅ Booking Status: Confirmed</h3>
            <p style="color: #155724; margin: 0;">
                <strong>Your booking is now confirmed and guaranteed!</strong><br>
                We look forward to welcoming you to ' . htmlspecialchars($email_site_name) . '.
            </p>
        </div>

        <div style="background: #fff3cd; padding: 15px; border-left: 4px solid #ffc107; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #856404; margin-top: 0;;text-align:left;">Payment Information</h3>
            <p style="color: #856404; margin: 0;">
                ' . (trim((string)getSetting('payment_policy', '')) !== '' ? rh_email_payment_policy_html() : 'Payment will be made at the hotel upon arrival.<br>We accept cash payments only. Please bring the total amount of <strong>' . getSetting('currency_symbol') . ' ' . number_format(rh_booking_owed($booking)['owed'], 0) . '</strong> with you.') . '
            </p>
        </div>

        <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Next Steps</h3>
            <p style="color: #5C4A32; margin: 0;">
                <strong>Please save your booking reference:</strong> ' . htmlspecialchars($booking['booking_reference']) . '<br>
                <strong>Check-in time:</strong> ' . getSetting('check_in_time', '2:00 PM') . '<br>
                <strong>Check-out time:</strong> ' . getSetting('check_out_time', '11:00 AM') . '<br>
                <strong>Contact us:</strong> If you need to make any changes, please contact us at least ' . getSetting('booking_change_policy', '48 hours') . ' before your arrival.
            </p>
        </div>';

        if (!empty($booking['special_requests'])) {
            $htmlBody .= '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Special Requests</h3>
                <p style="color: #5C4A32; margin: 0;">' . htmlspecialchars($booking['special_requests']) . '</p>
            </div>';
        }

        $htmlBody .= (string)($templateVars['booked_rate_block'] ?? ''); // booked rate x nights, rate plan, room references ('' when none)
        $htmlBody .= rh_email_cancel_policy_blocks($templateVars); // cancellation policy ('' without one)

        $htmlBody .= '
        <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

        <p>We look forward to welcoming you to ' . htmlspecialchars($email_site_name) . '!</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Send email with unique subject line for conversion
        return sendEmail(
            $booking['guest_email'],
            $booking['guest_name'],
            'Booking Confirmed (Converted) - ' . rh_email_plain($email_site_name) . ' [' . $booking['booking_reference'] . ']',
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Tentative Booking Converted Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send pending booking expired email (when pending booking expires)
 */
function sendPendingBookingExpiredEmail(array $booking, ?array $room = null)
{
    $emailCtx = rh_email_context(['kind' => 'pending_expired'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Get room details if not provided
        if (!$room) {
            $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
            $stmt->execute([$booking['room_id']]);
            $room = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        // Prepare email content
        $htmlBody = '
        <h1 style="color: #6c757d; text-align: center;">Pending Booking Expired</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>Your pending booking at <strong>' . htmlspecialchars($email_site_name) . '</strong> has expired due to lack of confirmation.</p>

        <div style="background: #e2e3e5; padding: 15px; border-left: 4px solid #6c757d; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #383d41; margin-top: 0;;text-align:left;">What This Means</h3>
            <p style="color: #383d41; margin: 0;">
                Your booking request was not confirmed within the required time period.<br>
                The room has been released and is now available for other guests.<br>
                There is no penalty for an expired pending booking.
            </p>
        </div>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Expired Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #6c757d; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name'] ?? 'N/A') . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . getSetting('currency_symbol') . ' ' . number_format((function_exists('rh_booking_full_total') ? rh_booking_full_total($booking) : (float)($booking['total_amount'] ?? 0)), 0) . '</td></tr></table>
        </div>

        <p>If you are still interested in booking with us, please visit our website to check availability and make a new booking.</p>

        <div style="text-align: center; margin-top: 30px;">
            <a href="' . htmlspecialchars($email_site_url) . '/booking.php"
               style="display: inline-block; background: #8B7355; color: #1A1A1A; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: bold;">
                Make a New Booking
            </a>
        </div>

        <p style="margin-top: 20px;">If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        // Send email
        return sendEmail(
            $booking['guest_email'],
            $booking['guest_name'],
            'Pending Booking Expired - ' . $booking['booking_reference'],
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Pending Booking Expired Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Shared body rows for the confirmed-but-unpaid emails (reference, room, dates, amount due).
 */
function rh_unpaid_confirmed_details_html(array $booking, ?array $room, string $deadlineLabel = '', string $deadline = ''): string
{
    $e = static function ($v): string {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    };
    $row = static function (string $label, string $value, bool $last = false): string {
        return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;' . ($last ? '' : 'border-bottom:1px solid #e8e0d4;') . '">' . $label . ':</td><td style="padding:10px 0 10px 6px;color:#333;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;' . ($last ? '' : 'border-bottom:1px solid #e8e0d4;') . '">' . $value . '</td></tr></table>';
    };
    $owed = rh_booking_owed($booking)['owed'];
    $html = '<div style="background:#FAF6F0;border:2px solid #C8A45A;padding:20px;margin:20px 0;border-radius:10px;">'
        . $row('Booking Reference', '<strong>' . $e($booking['booking_reference'] ?? '') . '</strong>')
        . $row('Room', $e($room['name'] ?? ($booking['room_name'] ?? 'N/A')))
        . $row('Check-in Date', $e(date('F j, Y', strtotime((string)$booking['check_in_date']))))
        . $row('Check-out Date', $e(date('F j, Y', strtotime((string)$booking['check_out_date']))))
        . $row('Amount Due', '<strong>' . $e(getSetting('currency_symbol')) . ' ' . number_format($owed, 0) . '</strong>', $deadlineLabel === '');
    if ($deadlineLabel !== '') {
        $html .= $row($e($deadlineLabel), '<strong>' . $e($deadline) . '</strong>', true);
    }
    return $html . '</div>';
}

/**
 * Reminder: a confirmed booking has no payment yet and the room will be released at the deadline.
 * Fragment body; sendEmail() wraps it in the branded shell.
 */
function sendUnpaidConfirmedReminderEmail(array $booking, string $deadline)
{
    $emailCtx = rh_email_context(['kind' => 'unpaid_reminder'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_email, $email_site_name;

    try {
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $htmlBody = '
        <h1 style="color: #dc3545; text-align: center;">Payment Needed to Keep Your Room</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>Your booking at <strong>' . htmlspecialchars($email_site_name) . '</strong> is confirmed, but we have not yet received payment.
        To keep your room, please pay by <strong>' . htmlspecialchars($deadline) . '</strong>. After that the room is released to other guests.</p>'
        . rh_unpaid_confirmed_details_html($booking, $room, 'Pay by', $deadline)
        . (function_exists('rh_auto_pay_instructions') ? rh_auto_pay_instructions((string)$booking['booking_reference'], 'room') : '')
        . '<p style="margin-top: 20px;">Already paid? Please reply with your proof of payment, or contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">Warm regards &mdash; we look forward to hosting you.</p>';

        return sendEmail($booking['guest_email'], $booking['guest_name'], 'Payment reminder - keep your room - ' . $booking['booking_reference'], $htmlBody);
    } catch (Exception $e) {
        error_log("Send Unpaid Confirmed Reminder Email Error: " . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * The payment reminder before arrival (owner 2026-11-25), ready to send: the saved template (Email Templates page),
 * the built-in default when none is saved. null = the template is switched off in the editor (the job then sends
 * nothing). $info: days_until (int), arrival (Y-m-d, optional: the date shown, else the row's check-in), total, paid,
 * balance (floats, hotel currency). $booking is the booking row the
 * email is about (a group's primary room with the group's money in $info).
 *
 * @return array{subject:string,html_body:string,text_body:string}|null
 */
function rh_prearrival_payment_email_build(array $booking, array $info): ?array
{
    global $pdo;
    $key = 'prearrival_payment_reminder';
    $row = getBookingEmailTemplateConfig($key, []);
    if ((int)($row['is_active'] ?? 1) !== 1) {
        return null;
    }
    if (empty($row['subject']) || empty($row['html_body'])) {
        $def = hotel_booking_template_defaults_map()[$key] ?? null;
        if (!is_array($def)) {
            return null;
        }
        $row = ['subject' => $def['subject'], 'html_body' => $def['html'], 'text_body' => ''];
    }
    $room = null;
    if (!empty($booking['room_id']) && isset($pdo) && $pdo instanceof PDO) {
        $st = $pdo->prepare('SELECT * FROM rooms WHERE id = ?');
        $st->execute([(int)$booking['room_id']]);
        $room = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $cur = (string)getSetting('currency_symbol', 'MWK');
    $money = static function ($v) use ($cur): string {
        return $cur . ' ' . number_format((float)$v, 2);
    };
    $days = max(0, (int)($info['days_until'] ?? 0));
    $ref = (string)($booking['booking_reference'] ?? '');
    // A group's arrival = the earliest confirmed room ($info['arrival']), the date the days are counted to; the lead
    // row may arrive later, so its own date would disagree with "in N days".
    $arrivalTs = !empty($info['arrival']) ? strtotime((string)$info['arrival']) : false;
    $arrivalVars = $arrivalTs !== false ? ['check_in_date_formatted' => date('F j, Y', $arrivalTs)] : [];
    $vars = buildBookingEmailVariables($booking, $room, $arrivalVars + [
        'days_until_arrival' => $days === 1 ? '1 day' : $days . ' days',
        'total_amount'       => $money($info['total'] ?? 0),
        'amount_paid'        => $money($info['paid'] ?? 0),
        'balance_due'        => $money($info['balance'] ?? 0),
        'amount_due'         => number_format((float)($info['balance'] ?? 0), 2),
        'pay_instructions'   => function_exists('rh_auto_pay_instructions') ? rh_auto_pay_instructions($ref, 'room') : '',
    ]);
    if (!array_key_exists('payment_policy', $vars)) {
        $vars['payment_policy'] = rh_email_payment_policy_html();
    }
    // No payment policy set: the default's "as set out in our payment policy below" would point at nothing.
    if (trim(strip_tags((string)$vars['payment_policy'])) === '') {
        $row['html_body'] = str_replace(', as set out in our payment policy below', '', (string)$row['html_body']);
    }
    return rh_render_booking_email_template_row($key, $row, $vars);
}

/**
 * Send the payment reminder before arrival to $to. $tpl from rh_prearrival_payment_email_build(); null = build it here.
 * Plain text is made from the HTML by sendEmail() when the template has none.
 */
function sendPrearrivalPaymentReminderEmail(array $booking, array $info, string $to, string $toName, ?array $tpl = null)
{
    $emailCtx = rh_email_context(['kind' => 'prearrival_payment_reminder'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    try {
        if ($tpl === null) {
            $tpl = rh_prearrival_payment_email_build($booking, $info);
        }
        if ($tpl === null) {
            return ['success' => false, 'message' => 'Template switched off'];
        }
        return sendEmail($to, $toName, (string)$tpl['subject'], (string)$tpl['html_body'], (string)($tpl['text_body'] ?? ''));
    } catch (Exception $e) {
        error_log('Send Pre-arrival Payment Reminder Email Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Notice: a confirmed booking was released because no payment arrived by the deadline.
 */
function sendUnpaidConfirmedReleasedEmail(array $booking)
{
    $emailCtx = rh_email_context(['kind' => 'unpaid_released'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_email, $email_site_name, $email_site_url;

    try {
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $htmlBody = '
        <h1 style="color: #6c757d; text-align: center;">Booking Released</h1>
        <p>Dear ' . htmlspecialchars($booking['guest_name']) . ',</p>
        <p>We did not receive payment for your booking at <strong>' . htmlspecialchars($email_site_name) . '</strong> by the pay-by deadline, so the room has been released and the booking cancelled. Nothing has been charged to you.</p>'
        . rh_unpaid_confirmed_details_html($booking, $room)
        . '<p>If you still wish to stay with us, please make a new booking and we will be glad to host you. If you believe this is a mistake or you have already paid, contact us straight away.</p>
        <div style="text-align: center; margin-top: 30px;">
            <a href="' . htmlspecialchars($email_site_url) . '/booking.php" style="display: inline-block; background: #8B7355; color: #1A1A1A; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: bold;">Make a New Booking</a>
        </div>
        <p style="margin-top: 20px;">Contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>' . rh_email_or_call() . '.</p>';

        return sendEmail($booking['guest_email'], $booking['guest_name'], 'Booking released - payment not received - ' . $booking['booking_reference'], $htmlBody);
    } catch (Exception $e) {
        error_log("Send Unpaid Confirmed Released Email Error: " . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send admin notification for expired booking
 */
function sendAdminBookingExpiredNotification(array $booking, string $booking_type = 'tentative')
{
    $emailCtx = rh_email_context(['kind' => 'staff_booking_expired_alert'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        // Get room details
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);

        // Get admin notification email with fallback
        $admin_notification_email = getSetting('admin_notification_email');
        if (empty($admin_notification_email) || !filter_var($admin_notification_email, FILTER_VALIDATE_EMAIL)) {
            $admin_notification_email = $email_admin_email;
        }

        // Determine reason based on booking type
        if ($booking_type === 'tentative') {
            $reason = 'Tentative booking expired (not confirmed within time limit)';
            $type_label = 'Tentative';
        } elseif ($booking_type === 'unpaid_confirmed') {
            $reason = 'Confirmed booking released: no payment received by the pay-by deadline (' . rh_hours_label(max(1, rh_expiry_hours_value(getSetting('unpaid_confirmed_release_hours', null), 0, 0, 2160))) . ' after booking)';
            $type_label = 'Confirmed (unpaid)';
        } else {
            $reason = 'Pending booking expired (no payment or confirmation within ' . rh_hours_label(max(1, rh_expiry_hours_value(getSetting('pending_expiry_hours', null), 48, 0, 720))) . ')';
            $type_label = 'Pending';
        }

        // Prepare email content
        $htmlBody = '
        <h1 style="color: #dc3545; text-align: center;">🔔 Booking Auto-Expired</h1>
        <p>A ' . strtolower($type_label) . ' booking has been automatically expired by the system.</p>

        <div style="background: #f8d7da; padding: 15px; border-left: 4px solid #dc3545; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #721c24; margin-top: 0;;text-align:left;">Expiration Details</h3>
            <p style="color: #721c24; margin: 0;">
                <strong>Booking Type:</strong> ' . htmlspecialchars($type_label) . '<br>
                <strong>Reason:</strong> ' . htmlspecialchars($reason) . '<br>
                <strong>Expired At:</strong> ' . date('F j, Y g:i A') . '
            </p>
        </div>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color: #dc3545; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Guest Name:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['guest_name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Guest Email:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['guest_email']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Guest Phone:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['guest_phone']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name'] ?? 'N/A') . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Total Amount:</td><td style="padding:10px 0 10px 6px;color: #8B7355; font-weight: bold; font-size: 18px;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . getSetting('currency_symbol') . ' ' . number_format((function_exists('rh_booking_full_total') ? rh_booking_full_total($booking) : (float)($booking['total_amount'] ?? 0)), 0) . '</td></tr></table>
        </div>

        <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Actions Taken</h3>
            <p style="color: #5C4A32; margin: 0;">
                <strong>✓</strong> Booking status changed to "' . ($booking_type === 'unpaid_confirmed' ? 'cancelled' : 'expired') . '"<br>
                <strong>✓</strong> Room availability restored<br>
                <strong>✓</strong> ' . ($booking_type === 'unpaid_confirmed' ? 'Release' : 'Expiration') . ' email sent to guest<br>
                <strong>✓</strong> ' . ($booking_type === 'tentative' ? 'Logged to tentative_booking_log' : 'Recorded in the booking timeline') . '
            </p>
        </div>

        <div style="text-align: center; margin-top: 30px;">
            <a href="' . htmlspecialchars($email_site_url) . '/admin/tentative-bookings.php?status=expired"
               style="display: inline-block; background: #8B7355; color: #1A1A1A; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: bold; font-size: 16px;">
                View Expired Bookings
            </a>
        </div>';

        // Send email
        return sendEmail(
            $admin_notification_email,
            'Admin Team',
            'Booking Auto-Expired: ' . $booking['booking_reference'] . ' - ' . $booking['guest_name'],
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Admin Booking Expired Notification Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send gym booking confirmation email to customer
 *
 * @param array $data Booking data with keys: name, email, phone, preferred_date, preferred_time, package_choice, guests, goals
 * @return array Result array with success status and message
 */
function sendGymBookingEmail(array $data)
{
    $emailCtx = rh_email_context(['kind' => 'gym_booking'] + rh_email_ctx_account('gym', $data['id'] ?? null, $data['reference_number'] ?? ($data['booking_reference'] ?? null))); // System Logs > Emails sent: what this email is about
    global $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        $site_name = getSetting('site_name');

        // Try template-first rendering for customization support
        $template_data = [
            'name' => $data['name'] ?? '',
            'email' => $data['email'] ?? '',
            'phone' => $data['phone'] ?? '',
            'preferred_date' => $data['preferred_date'] ?? '',
            'preferred_time' => $data['preferred_time'] ?? '',
            'package_choice' => $data['package_choice'] ?? '',
            'guests' => (int)($data['guests'] ?? 1),
            'goals' => $data['goals'] ?? ''
        ];
        $htmlBody = loadEmailTemplate('gym-booking-customer.html', $template_data);

        // Fallback if template missing
        if (empty($htmlBody)) {
            $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Gym Booking Request Received</h1>
        <p>Dear ' . rh_email_h($data['name']) . ',</p>
        <p>Thank you for your gym booking request with <strong>' . rh_email_h($site_name) . '</strong>. We have received your submission and will confirm your booking shortly.</p>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Name:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Email:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['email']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Phone:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['phone']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Preferred Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['preferred_date']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Preferred Time:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['preferred_time']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Package:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['package_choice']) . '</td></tr></table>

            ';
            $guestCount1 = (!empty($data['guests']) && $data['guests'] > 1) ? (int)$data['guests'] : 1;
            $htmlBody .= '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 8px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;">Number of People:</td><td style="padding:10px 0 10px 8px;color:#333;text-align:left;vertical-align:top;">' . $guestCount1 . '</td></tr></table>';
            $htmlBody .= '
        </div>';

            if (!empty($data['goals'])) {
                $htmlBody .= '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Fitness Goals / Notes</h3>
                <p style="color: #5C4A32; margin: 0;">' . nl2br(rh_email_h($data['goals'])) . '</p>
            </div>';
            }

            $htmlBody .= '
        <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
            <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">What Happens Next?</h3>
            <p style="color: #5C4A32; margin: 0;">
                <strong>Our team will contact you within 24 hours to confirm your booking.</strong><br>
                If you have any questions in the meantime, please contact us.
            </p>
        </div>

        <p>If you have any questions, please contact us at <a href="mailto:' . rh_email_h($email_from_email) . '">' . rh_email_h($email_from_email) . '</a>' . rh_email_or_call() . '.</p>

        <p>Thank you for choosing ' . rh_email_h($site_name) . '!</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>'
        . (function_exists('rh_gym_data_notice') ? rh_gym_data_notice() : '');
        }

        // Send email
        return sendEmail(
            $data['email'],
            rh_email_plain($data['name']), // display name: plain text
            rh_email_plain('Gym Booking Request Received - ' . $site_name), // plain text: no entities
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Gym Booking Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Send gym booking notification email to admin
 *
 * @param array $data Booking data with keys: name, email, phone, preferred_date, preferred_time, package_choice, guests, goals
 * @return array Result array with success status and message
 */
function sendGymAdminNotificationEmail(array $data)
{
    $emailCtx = rh_email_context(['kind' => 'gym_staff_alert'] + rh_email_ctx_account('gym', $data['id'] ?? null, $data['reference_number'] ?? ($data['booking_reference'] ?? null))); // System Logs > Emails sent: what this email is about
    global $email_from_name, $email_from_email, $email_admin_email, $email_site_name, $email_site_url;

    try {
        $site_name = getSetting('site_name');

        // Gym alerts go to -> main contact email -> Staff copy email (shared resolver)
        $gym_email = rh_gym_alert_recipient()['email'];

        // Try template-first rendering for customization support
        $template_data = [
            'name' => $data['name'] ?? '',
            'email' => $data['email'] ?? '',
            'phone' => $data['phone'] ?? '',
            'phone_number' => $data['phone'] ?? '', // the staff template's tag for the phone
            'preferred_date' => $data['preferred_date'] ?? '',
            'preferred_time' => $data['preferred_time'] ?? '',
            'package_choice' => $data['package_choice'] ?? '',
            'guests' => (int)($data['guests'] ?? 1),
            'goals' => $data['goals'] ?? '',
            'submission_date' => date('F j, Y g:i A'),
            // The staff button opens the gym enquiries page (the shared default points at conference management).
            'admin_url' => getSetting('site_url') . '/admin/gym-inquiries.php',
        ];
        $htmlBody = loadEmailTemplate('gym-booking-admin.html', $template_data);

        // Fallback if template missing
        if (empty($htmlBody)) {
            $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">📋 New Gym Booking Request</h1>
        <p>A new gym booking request has been submitted on the website.</p>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;;text-align:left;">Booking Details</h2>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Name:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['name']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Email:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['email']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Phone:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['phone']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Preferred Date:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['preferred_date']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Preferred Time:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['preferred_time']) . '</td></tr></table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Package:</td><td style="padding:10px 0 10px 6px;color: #333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . rh_email_h($data['package_choice']) . '</td></tr></table>

            ';
            $guestCount2 = (!empty($data['guests']) && $data['guests'] > 1) ? (int)$data['guests'] : 1;
            $htmlBody .= '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 8px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;">Number of People:</td><td style="padding:10px 0 10px 8px;color:#333;text-align:left;vertical-align:top;">' . $guestCount2 . '</td></tr></table>';
            $htmlBody .= '
        </div>';

            if (!empty($data['goals'])) {
                $htmlBody .= '
            <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
                <h3 style="color: #5C4A32; margin-top: 0;;text-align:left;">Fitness Goals / Notes</h3>
                <p style="color: #5C4A32; margin: 0;">' . nl2br(rh_email_h($data['goals'])) . '</p>
            </div>';
            }

            $htmlBody .= '
        <div style="text-align: center; margin-top: 30px;">
            <a href="mailto:' . rh_email_h($data['email']) . '"
               style="display: inline-block; background: #8B7355; color: #1A1A1A; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: bold; font-size: 16px;">
                Reply to Customer
            </a>
        </div>';
        }

        // Send email
        return sendEmail(
            $gym_email,
            'Gym Team',
            rh_email_plain('New Gym Booking Request - ' . $data['name']), // plain text: no entities
            $htmlBody
        );
    } catch (Exception $e) {
        error_log("Send Gym Admin Notification Email Error: " . $e->getMessage());
        return [
            'success' => false,
            'message' => $e->getMessage()
        ];
    }
}

/**
 * Get hotel logo URL for emails
 * IMPORTANT: Email clients require absolute URLs for images
 */
function getHotelLogoUrl()
{
    $site_url = trim((string)getSetting('site_url', ''));
    $candidates = [
        (string)getSetting('site_logo', ''),
        (string)getSetting('logo_url', ''),
        (string)getSetting('hotel_logo', ''),
        'images/logo/logo.png',
    ];

    $selected = '';
    foreach ($candidates as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === '') {
            continue;
        }

        if (preg_match('#^https?://#i', $candidate)) {
            return $candidate;
        }

        $relative = ltrim($candidate, '/');
        $localPath = __DIR__ . '/../' . $relative;
        if (is_file($localPath)) {
            $selected = $relative;
            break;
        }

        if ($selected === '') {
            $selected = $relative;
        }
    }

    if ($selected === '') {
        return '';
    }

    $base_url = $site_url !== '' ? $site_url : (defined('BASE_URL') ? (string)BASE_URL : '');
    if ($base_url === '') {
        return $selected;
    }

    return rtrim($base_url, '/') . '/' . ltrim($selected, '/');
}

/**
 * Wrap email content with beautiful hotel branding template
 *
 * @param string $content The email body content
 * @param string $title Optional email title/heading
 * @return string Wrapped HTML email
 */
function wrapEmailTemplate(string $content, string $title = '')
{
    global $email_site_name, $email_site_url, $email_from_email;

    // If content is already a complete HTML document (e.g. from hotel_premium_email_html()),
    // return it as-is — the template already contains its own header and footer.
    $trimmedContent = ltrim($content);
    if (stripos($trimmedContent, '<!DOCTYPE html') === 0 || stripos($trimmedContent, '<html') === 0) {
        return $content;
    }

    $site_name     = $email_site_name ?: getSetting('site_name', 'Hotel');
    $site_url      = $email_site_url  ?: getSetting('site_url', '');
    $contact_email = $email_from_email ?: getSetting('email_main', '');
    $phone         = getSetting('phone_main', '');
    $logo_url      = getHotelLogoUrl();

    $accent = '#8B7355';
    $dark   = '#1A1A1A';

    // Logo block
    $logo_html = '';
    if (!empty($logo_url)) {
        $logo_html = '<img src="' . htmlspecialchars($logo_url) . '" alt="' . htmlspecialchars($site_name) . '"
                          style="max-width:110px;height:auto;display:block;margin:0 auto 12px;">';
    }

    // Contact rows — each item stacks vertically in its own table row so they always centre
    $contact_rows = '';
    if (!empty($phone)) {
        $contact_rows .= '
                                <tr>
                                    <td align="center" style="padding:4px 0;">
                                        <a href="tel:' . htmlspecialchars($phone) . '"
                                           style="color:' . $accent . ';text-decoration:none;font-size:14px;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">'
            . htmlspecialchars($phone) . '</a>
                                    </td>
                                </tr>';
    }
    if (!empty($contact_email)) {
        $contact_rows .= '
                                <tr>
                                    <td align="center" style="padding:4px 0;">
                                        <a href="mailto:' . htmlspecialchars($contact_email) . '"
                                           style="color:' . $accent . ';text-decoration:none;font-size:14px;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">'
            . htmlspecialchars($contact_email) . '</a>
                                    </td>
                                </tr>';
    }
    if (!empty($site_url)) {
        $contact_rows .= '
                                <tr>
                                    <td align="center" style="padding:4px 0;">
                                        <a href="' . htmlspecialchars($site_url) . '"
                                           style="color:' . $accent . ';text-decoration:none;font-size:14px;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">'
            . htmlspecialchars($site_url) . '</a>
                                    </td>
                                </tr>';
    }

    return '<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1.0">
    <title>' . htmlspecialchars($title ?: $site_name) . '</title>
    <style>
        @media only screen and (max-width:640px) {
            .ew-card  { width:100% !important; }
            .ew-body  { padding:28px 20px !important; }
            .ew-foot  { padding:22px 20px !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#EDE8DF;font-family:\'Segoe UI\',Tahoma,Geneva,Verdana,sans-serif;">

    <!-- Outer wrapper -->
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0"
           style="background-color:#EDE8DF;padding:28px 0;">
        <tr>
            <td align="center" valign="top">

                <!-- Email card (paper-white japandi body; header shares the same background) -->
                <table role="presentation" class="ew-card"
                       style="width:100%;max-width:620px;background:#FFFDF9;border-radius:12px;
                              overflow:hidden;border:1px solid #D6CDBF;"
                       cellspacing="0" cellpadding="0">

                    <!-- ─── HEADER ─── -->
                    <tr>
                        <td align="center"
                            style="background-color:#FFFDF9;padding:36px 40px 28px;">
                            ' . $logo_html . '
                            <p style="margin:0;font-family:Georgia,\'Times New Roman\',serif;
                                       color:' . $dark . ';
                                       font-size:' . (empty($logo_html) ? '24px' : '13px') . ';
                                       font-weight:600;letter-spacing:2.5px;text-transform:uppercase;">
                                ' . htmlspecialchars($site_name) . '
                            </p>
                        </td>
                    </tr>

                    <!-- ─── BODY ─── -->
                    <tr>
                        <td class="ew-body" align="left"
                            style="padding:36px 40px;color:#2d2d2d;font-size:15px;line-height:1.65;text-align:left;">
                            ' . $content . '
                        </td>
                    </tr>

                    <!-- ─── FOOTER ─── -->
                    <tr>
                        <td class="ew-foot"
                            style="background:#F5F0EA;padding:26px 40px;border-top:1px solid #D6CDBF;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                                <!-- Hotel name -->
                                <tr>
                                    <td align="center" style="padding-bottom:10px;">
                                        <span style="font-family:Georgia,\'Times New Roman\',serif;
                                                     font-size:16px;font-weight:700;color:' . $dark . ';
                                                     letter-spacing:1px;text-transform:uppercase;">
                                            ' . htmlspecialchars($site_name) . '
                                        </span>
                                    </td>
                                </tr>
                                <!-- Separator -->
                                <tr>
                                    <td align="center" style="padding-bottom:12px;">
                                        <div style="width:40px;height:2px;background:' . $accent . ';margin:0 auto;"></div>
                                    </td>
                                </tr>
                                ' . $contact_rows . '
                            </table>
                        </td>
                    </tr>

                    <!-- ─── COPYRIGHT BAR ─── -->
                    <tr>
                        <td align="center"
                            style="background-color:' . $dark . ';padding:14px 40px;">
                            <p style="margin:0;color:#C8BFB0;font-size:12px;
                                       font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">
                                &copy; ' . date('Y') . ' ' . htmlspecialchars($site_name) . '. All rights reserved.
                            </p>
                        </td>
                    </tr>

                </table><!-- /email card -->

            </td>
        </tr>
    </table><!-- /outer wrapper -->

</body>
</html>';
}

/**
 * PURE. A value for an HTML email body, escaped exactly once. The public forms store sanitizeString() output
 * ("O&apos;Brien"), so the value is decoded first: never double-escaped, never inserted raw.
 */
function rh_email_h($value): string
{
    if (!is_scalar($value)) {
        return '';
    }
    return htmlspecialchars(html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8');
}

/**
 * PURE. A plain-text header value (subject): entities decoded ("O&apos;Brien" -> "O'Brien"), line breaks and other
 * control characters turned into spaces so a typed value can never add a header line.
 */
function rh_email_plain($value): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $t = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $out = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $t);
    if ($out === null) {
        // Invalid UTF-8 (the /u pattern fails and returns null, which would leave an empty subject): make the text
        // valid UTF-8 (bad bytes become "?"), then strip the control characters byte-wise. Bytes 00-1F / 7F never
        // occur inside a UTF-8 multibyte sequence, so the pattern without /u is safe and cannot fail.
        $t = function_exists('mb_scrub') ? mb_scrub($t, 'UTF-8') : mb_convert_encoding($t, 'UTF-8', 'UTF-8');
        $out = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$t);
    }
    return trim((string)$out);
}

/**
 * PURE. Fill an admin-edited subject template ({{tag}} => value) as plain text. The maps the senders share with the
 * HTML body hold HTML-escaped values (and a value read from the DB may already carry entities), so each value goes in
 * as plain text (tags dropped, entities decoded) and the finished subject is made plain once more: "O'Brien & Sons",
 * never "O&#039;Brien &amp; Sons", whatever the template text or the value held.
 */
function rh_email_subject_fill(string $template, array $map): string
{
    $plain = [];
    foreach ($map as $tag => $value) {
        $plain[(string)$tag] = is_scalar($value) ? rh_email_plain(strip_tags((string)$value)) : '';
    }
    return rh_email_plain(strtr($template, $plain));
}

/**
 * Load and populate an email template
 *
 * @param string $template Template filename (without path)
 * @param array $data Data to populate template with
 * @return string Populated HTML content
 */
function loadEmailTemplate(string $template, array $data)
{
    $template_path = __DIR__ . '/../templates/emails/' . $template;

    // Check if template exists
    if (!file_exists($template_path)) {
        error_log("Email template not found: $template_path");
        return '';
    }

    $html = file_get_contents($template_path);

    // Add common data
    $site_name = getSetting('site_name');
    $site_url = getSetting('site_url');
    $contact_email = getSetting('email_main');
    $phone = getSetting('phone_main');
    $currency_symbol = getSetting('currency_symbol');

    $common_data = [
        'site_name' => $site_name,
        'site_url' => $site_url,
        'contact_email' => $contact_email,
        'phone' => $phone,
        'currency_symbol' => $currency_symbol,
        'submission_source' => $_SERVER['HTTP_HOST'] ?? 'localhost',
        'admin_url' => $site_url . '/admin/conference-management.php'
    ];

    // Merge user data with common data
    $data = array_merge($common_data, $data);

    // Handle conditional blocks {{#if key}}...{{/if}} first, on the template's own text, so a typed value holding
    // "{{/if}}" can never open or close a block.
    $html = preg_replace_callback('/\{\{#if\s+(\w+)\}\}(.*?)\{\{\/if\}\}/s', function (array $matches) use ($data) {
        $key = $matches[1];
        $content = $matches[2];
        // Show content if key exists and is not empty
        if (!empty($data[$key])) {
            return $content;
        }
        return '';
    }, $html);

    // Replace simple placeholders {{key}}. Every value is HTML-escaped here (guest-typed company, contact, notes and
    // hotel settings go into staff and guest emails). Values the public forms already ran through sanitizeString()
    // arrive encoded, so they are decoded first: escaped once, never twice ("O&apos;Brien" -> "O&#039;Brien").
    // Only keys holding HTML built by our own code go in as given; each builder escapes its own values.
    $rawHtmlKeys = [
        'packages_html' => true, // rh_conf_email_packages_html(): table of package lines, every value escaped there
        'logo_html'     => true, // the hotel logo <img> tag slot (rh_email_logo_html_tag() escapes its src/alt)
    ];
    $html = preg_replace_callback('/\{\{(\w+)\}\}/', function (array $matches) use ($data, $rawHtmlKeys) {
        $key = $matches[1];
        $value = $data[$key] ?? '';
        if (isset($rawHtmlKeys[$key])) {
            return is_scalar($value) ? (string)$value : '';
        }
        return rh_email_h($value);
    }, $html);

    return $html;
}

/**
 * Send gym inquiry "contacted" email to the guest
 * Called when admin changes inquiry status to 'contacted'
 *
 * @param array $inquiry  Row from gym_inquiries table
 * @return array Result array with success/message keys
 */
function sendGymInquiryContactedEmail(array $inquiry): array
{
    $emailCtx = rh_email_context(['kind' => 'gym_inquiry_contacted'] + rh_email_ctx_account('gym', $inquiry['id'] ?? null, $inquiry['reference_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_from_email, $email_site_name, $email_site_url;

    try {
        $site_name = getSetting('site_name', $email_site_name);
        $name = htmlspecialchars($inquiry['name'] ?? 'Member');
        $ref  = htmlspecialchars($inquiry['reference_number'] ?? '');
        $type = htmlspecialchars($inquiry['membership_type'] ?? 'Membership');
        $date = !empty($inquiry['preferred_date']) ? date('F j, Y', strtotime($inquiry['preferred_date'])) : 'Flexible';
        $time = htmlspecialchars($inquiry['preferred_time'] ?? 'Flexible');
        $contact_email = htmlspecialchars($email_from_email);
        $phone = getSetting('phone_main', '');

        $htmlBody = '
        <h1 style="color:#8B7355; text-align:center;">We\'re In Touch!</h1>
        <p>Dear ' . $name . ',</p>
        <p>Thank you for your interest in our gym facilities at <strong>' . htmlspecialchars($site_name) . '</strong>. Our team has reviewed your inquiry and is reaching out to assist you.</p>

        <div style="background:#FAF6F0; border:2px solid #1A1A1A; padding:20px; margin:20px 0; border-radius:10px;">
            <h2 style="color:#8B7355; margin-top:0;;text-align:left;">Your Inquiry Details</h2>
            ' . (!empty($ref) ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Reference:</td><td style="padding:10px 0 10px 6px;color:#8B7355; font-weight:bold;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $ref . '</td></tr></table>' : '') . '
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Membership Type:</td><td style="padding:10px 0 10px 6px;color:#333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $type . '</td></tr></table>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Preferred Date:</td><td style="padding:10px 0 10px 6px;color:#333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $date . '</td></tr></table>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Preferred Time:</td><td style="padding:10px 0 10px 6px;color:#333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . $time . '</td></tr></table>
        </div>

        <div style="background:#d4edda; padding:15px; border-left:4px solid #28a745; border-radius:5px; margin:20px 0;">
            <h3 style="color:#155724; margin-top:0;;text-align:left;">✅ Status: We\'re Reaching Out</h3>
            <p style="color:#155724; margin:0;">
                A member of our team will contact you shortly to finalise the details of your membership and answer any questions you may have.
            </p>
        </div>

        <p>In the meantime, if you have any questions please contact us directly:</p>
        <ul style="color:#333; line-height:2;">
            <li>Email: <a href="mailto:' . $contact_email . '">' . $contact_email . '</a></li>
            ' . (!empty($phone) ? '<li>Phone: <a href="tel:' . htmlspecialchars($phone) . '">' . htmlspecialchars($phone) . '</a></li>' : '') . '
        </ul>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        return sendEmail(
            $inquiry['email'],
            $inquiry['name'],
            'Your Gym Inquiry — We\'re In Touch | ' . $site_name . ($ref ? ' [' . $inquiry['reference_number'] . ']' : ''),
            $htmlBody
        );
    } catch (Exception $e) {
        error_log('sendGymInquiryContactedEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send a no-show notification email to the guest.
 * Called immediately after a booking is marked as no-show.
 *
 * @param array  $booking       Full booking row (guest_email, amount_paid, etc.)
 * @param float  $refund_amount Amount queued for refund (0 = no refund)
 * @param string $refund_ref    Refund reference (empty if none)
 */
function sendNoShowEmail(array $booking, float $refund_amount = 0.0, string $refund_ref = ''): array
{
    $emailCtx = rh_email_context(['kind' => 'booking_no_show'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_email, $email_site_name;

    try {
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$room) {
            throw new Exception('Room not found for no-show email');
        }

        $currency  = getSetting('currency_symbol', 'MWK');
        $phone     = getSetting('phone_main', '');
        $guestName = htmlspecialchars($booking['guest_name'] ?? 'Guest');
        $amtPaid   = (float)($booking['amount_paid'] ?? 0);

        // ── Refund / no-refund block ──────────────────────────────────────
        if ($refund_amount > 0 && $refund_ref !== '') {
            $refundBlock = '
            <div style="background:#e7f9f0;border-left:4px solid #28a745;padding:16px 20px;border-radius:6px;margin:20px 0;">
                <h3 style="color:#155724;margin:0 0 8px;text-align:left;">Refund Pending</h3>
                <p style="color:#155724;margin:0 0 6px;">A refund of <strong>' . $currency . ' ' . number_format($refund_amount, 0) . '</strong> has been queued for processing.</p>
                <p style="color:#6c7a7d;font-size:12px;margin:4px 0 0;">Refund reference: <strong>' . htmlspecialchars($refund_ref) . '</strong><br>
                Our team will process this within 3–5 business days. You will be notified once completed.</p>
            </div>';
        } else {
            $refundBlock = '
            <div style="background:#fff3cd;border-left:4px solid #ffc107;padding:16px 20px;border-radius:6px;margin:20px 0;">
                <h3 style="color:#856404;margin:0 0 8px;text-align:left;">No Refund Applicable</h3>
                <p style="color:#856404;margin:0;">As per our no-show policy, no refund will be processed for this booking.
                If you believe this is an error or you need to reschedule, please contact us immediately.</p>
            </div>';
        }

        $htmlBody = '
        <h1 style="color:#8B7355;text-align:center;">We Missed You</h1>
        <p>Dear ' . $guestName . ',</p>
        <p>We noticed that you did not check in for your reservation at <strong>' . htmlspecialchars($email_site_name) . '</strong>.
        Your booking has been marked as a <strong>no-show</strong>.</p>

        <div style="background:#FAF6F0;border:2px solid #e0d5c5;padding:20px;margin:20px 0;border-radius:10px;">
            <h2 style="color:#8B7355;margin-top:0;text-align:left;">Booking Details</h2>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;">
                <tr>
                    <td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td>
                    <td style="padding:10px 0 10px 6px;color:#8B7355;font-weight:bold;font-size:18px;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td>
                </tr>
                <tr>
                    <td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td>
                    <td style="padding:10px 0 10px 6px;color:#333;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td>
                </tr>
                <tr>
                    <td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td>
                    <td style="padding:10px 0 10px 6px;color:#333;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td>
                </tr>
                <tr>
                    <td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-out Date:</td>
                    <td style="padding:10px 0 10px 6px;color:#333;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td>
                </tr>
                <tr>
                    <td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Nights:</td>
                    <td style="padding:10px 0 10px 6px;color:#333;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . (int)($booking['number_of_nights'] ?? 1) . '</td>
                </tr>
                <tr>
                    <td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Amount Paid:</td>
                    <td style="padding:10px 0 10px 6px;color:#8B7355;font-weight:bold;font-size:18px;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . $currency . ' ' . number_format($amtPaid, 0) . '</td>
                </tr>
            </table>
        </div>

        ' . rh_email_group_rooms_html($booking, true) . $refundBlock . '

        <div style="background:#f1f3f5;padding:15px 20px;border-radius:6px;margin:20px 0;">
            <p style="margin:0;font-size:14px;color:#555;">Need to reschedule or have questions? Contact us:<br>
            &#x1F4DE; ' . htmlspecialchars($phone) . '<br>
            &#x2709;&#xFE0F; <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>
            </p>
        </div>

        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            We hope to welcome you soon &mdash; ' . htmlspecialchars($email_site_name) . '
        </p>';

        $ccEmails    = getCCEmails();
        $emailResult = sendEmailWithCC(
            $booking['guest_email'],
            $booking['guest_name'],
            'No-Show Notification — ' . rh_email_plain($email_site_name) . ' [' . $booking['booking_reference'] . ']',
            $htmlBody,
            '',
            $ccEmails
        );

        return [
            'success' => $emailResult['success'],
            'message' => $emailResult['message'],
        ];
    } catch (Exception $e) {
        error_log('sendNoShowEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send a stay-dates-adjusted email to the guest.
 * Used when an admin extends or shortens a confirmed booking.
 *
 * @param array $booking       Full updated booking row (guest_email, check_in_date, check_out_date, etc.)
 * @param float $amount_delta  Positive = extra charge, negative = credit/refund, 0 = same total
 * @param string $old_checkout Previous checkout date (YYYY-MM-DD)
 */
function sendExtendStayEmail(array $booking, float $amount_delta = 0.0, string $old_checkout = ''): array
{
    $emailCtx = rh_email_context(['kind' => 'booking_extend_stay'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_email, $email_site_name;

    // On a company account (migration 084): the guest is told the new dates only, never an amount to pay (nor the
    // group rooms' rates).
    $grlMoney = true;
    if (!empty($booking['id'])) {
        if (!function_exists('rh_booking_billing') && is_file(__DIR__ . '/../includes/billing-accounts.php')) {
            require_once __DIR__ . '/../includes/billing-accounts.php';
        }
        if (function_exists('rh_billing_ready') && rh_billing_ready($pdo) && !empty(rh_booking_billing($pdo, $booking)['on_account'])) {
            $amount_delta = 0.0;
            $grlMoney = false;
        }
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
        $stmt->execute([$booking['room_id']]);
        $room = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$room) {
            throw new Exception('Room not found for extend-stay email');
        }

        $currency  = getSetting('currency_symbol', 'MWK');
        $phone     = getSetting('phone_main', '');
        $guestName = htmlspecialchars($booking['guest_name'] ?? 'Guest');

        // ── Delta block ───────────────────────────────────────────────────
        if ($amount_delta > 0.01) {
            $deltaBlock = '
            <div style="background:#fff3cd;border-left:4px solid #ffc107;padding:16px 20px;border-radius:6px;margin:20px 0;">
                <h3 style="color:#856404;margin:0 0 8px;text-align:left;">Additional Amount Due</h3>
                <p style="color:#856404;margin:0;">The date change results in an additional charge of
                <strong>' . $currency . ' ' . number_format($amount_delta, 0) . '</strong>.
                Our team will contact you to arrange payment, or you may settle on arrival.</p>
            </div>';
        } elseif ($amount_delta < -0.01) {
            $deltaBlock = '
            <div style="background:#e7f9f0;border-left:4px solid #28a745;padding:16px 20px;border-radius:6px;margin:20px 0;">
                <h3 style="color:#155724;margin:0 0 8px;text-align:left;">Credit / Refund</h3>
                <p style="color:#155724;margin:0;">The date change results in a credit of
                <strong>' . $currency . ' ' . number_format(abs($amount_delta), 0) . '</strong>.
                This will be applied to your account or refunded — our team will be in touch.</p>
            </div>';
        } else {
            $deltaBlock = '';
        }

        $oldCheckoutLine = $old_checkout
            ? '<tr>
                    <td style="padding:8px 10px 8px 0;font-weight:bold;color:#1A1A1A;width:44%;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Previous Check-out:</td>
                    <td style="padding:8px 0 8px 6px;color:#a0522d;text-decoration:line-through;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($old_checkout)) . '</td>
               </tr>'
            : '';

        $htmlBody = '
        <h1 style="color:#8B7355;text-align:center;">Your Stay Has Been Updated</h1>
        <p>Dear ' . $guestName . ',</p>
        <p>We have updated the dates for your reservation at <strong>' . htmlspecialchars($email_site_name) . '</strong>.
        Please review the new details below.</p>

        <div style="background:#FAF6F0;border:2px solid #e0d5c5;padding:20px;margin:20px 0;border-radius:10px;">
            <h2 style="color:#8B7355;margin-top:0;text-align:left;">Updated Booking Details</h2>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;">
                <tr>
                    <td style="padding:8px 10px 8px 0;font-weight:bold;color:#1A1A1A;width:44%;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Booking Reference:</td>
                    <td style="padding:8px 0 8px 6px;color:#8B7355;font-weight:bold;font-size:18px;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($booking['booking_reference']) . '</td>
                </tr>
                <tr>
                    <td style="padding:8px 10px 8px 0;font-weight:bold;color:#1A1A1A;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Room:</td>
                    <td style="padding:8px 0 8px 6px;color:#333;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($room['name']) . '</td>
                </tr>
                <tr>
                    <td style="padding:8px 10px 8px 0;font-weight:bold;color:#1A1A1A;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Check-in Date:</td>
                    <td style="padding:8px 0 8px 6px;color:#333;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_in_date'])) . '</td>
                </tr>
                ' . $oldCheckoutLine . '
                <tr>
                    <td style="padding:8px 10px 8px 0;font-weight:bold;color:#1A1A1A;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">New Check-out Date:</td>
                    <td style="padding:8px 0 8px 6px;color:#28a745;font-weight:bold;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . date('F j, Y', strtotime($booking['check_out_date'])) . '</td>
                </tr>
                <tr>
                    <td style="padding:8px 10px 8px 0;font-weight:bold;color:#1A1A1A;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Nights:</td>
                    <td style="padding:8px 0 8px 6px;color:#333;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . (int)($booking['number_of_nights'] ?? 1) . '</td>
                </tr>
            </table>
        </div>

        ' . rh_email_group_rooms_html($booking, $grlMoney) . $deltaBlock . '

        <div style="background:#f1f3f5;padding:15px 20px;border-radius:6px;margin:20px 0;">
            <p style="margin:0;font-size:14px;color:#555;">Any questions? Contact us:<br>
            &#x1F4DE; ' . htmlspecialchars($phone) . '<br>
            &#x2709;&#xFE0F; <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>
            </p>
        </div>

        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            We look forward to welcoming you &mdash; ' . htmlspecialchars($email_site_name) . '
        </p>';

        $ccEmails    = getCCEmails();
        $emailResult = sendEmailWithCC(
            $booking['guest_email'],
            $booking['guest_name'],
            'Updated Stay Dates — ' . rh_email_plain($email_site_name) . ' [' . $booking['booking_reference'] . ']',
            $htmlBody,
            '',
            $ccEmails
        );

        return [
            'success' => $emailResult['success'],
            'message' => $emailResult['message'],
        ];
    } catch (Exception $e) {
        error_log('sendExtendStayEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send gym inquiry "converted / welcome" email to the new member
 * Called when admin changes inquiry status to 'converted'
 *
 * @param array $inquiry  Row from gym_inquiries table
 * @return array Result array with success/message keys
 */
function sendGymInquiryConvertedEmail(array $inquiry): array
{
    $emailCtx = rh_email_context(['kind' => 'gym_inquiry_converted'] + rh_email_ctx_account('gym', $inquiry['id'] ?? null, $inquiry['reference_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_from_email, $email_site_name, $email_site_url;

    try {
        $site_name = getSetting('site_name', $email_site_name);
        $name = htmlspecialchars($inquiry['name'] ?? 'Member');
        $ref  = htmlspecialchars($inquiry['reference_number'] ?? '');
        $type = htmlspecialchars($inquiry['membership_type'] ?? 'Membership');
        $contact_email = htmlspecialchars($email_from_email);
        $phone = getSetting('phone_main', '');

        $htmlBody = '
        <h1 style="color:#8B7355; text-align:center;">Welcome to the Gym!</h1>
        <p>Dear ' . $name . ',</p>
        <p>Congratulations and welcome to the <strong>' . htmlspecialchars($site_name) . '</strong> gym family! Your membership enquiry has been successfully processed.</p>

        <div style="background:#FAF6F0; border:2px solid #8B7355; padding:20px; margin:20px 0; border-radius:10px;">
            <h2 style="color:#8B7355; margin-top:0;;text-align:left;">Membership Summary</h2>
            ' . (!empty($ref) ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Reference:</td><td style="padding:10px 0 10px 6px;color:#8B7355; font-weight:bold;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $ref . '</td></tr></table>' : '') . '
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Membership Type:</td><td style="padding:10px 0 10px 6px;color:#333;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . $type . '</td></tr></table>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Status:</td><td style="padding:10px 0 10px 6px;color:#28a745; font-weight:bold;;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Active Member</td></tr></table>
        </div>

        <div style="background:#d4edda; padding:15px; border-left:4px solid #28a745; border-radius:5px; margin:20px 0;">
            <h3 style="color:#155724; margin-top:0;;text-align:left;">🎉 Membership Activated</h3>
            <p style="color:#155724; margin:0;">
                Your membership is now active! Our team will share your full membership details, access schedule, and any onboarding information you need.
            </p>
        </div>

        <div style="background:#FDF6EC; padding:15px; border-left:4px solid #8B7355; border-radius:5px; margin:20px 0;">
            <h3 style="color:#5C4A32; margin-top:0;;text-align:left;">Getting Started</h3>
            <ul style="color:#5C4A32; margin:0; padding-left:20px; line-height:1.9;">
                <li>Present this confirmation at the gym reception on your first visit</li>
                <li>Our trainers will walk you through facilities and equipment</li>
                <li>Your fitness journey starts here — let\'s go!</li>
            </ul>
        </div>

        <p>Questions? We are happy to help:</p>
        <ul style="color:#333; line-height:2;">
            <li>Email: <a href="mailto:' . $contact_email . '">' . $contact_email . '</a></li>
            ' . (!empty($phone) ? '<li>Phone: <a href="tel:' . htmlspecialchars($phone) . '">' . htmlspecialchars($phone) . '</a></li>' : '') . '
        </ul>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; see you soon.
        </p>';

        return sendEmail(
            $inquiry['email'],
            $inquiry['name'],
            'Welcome to ' . $site_name . ' Gym — Membership Confirmed!' . ($ref ? ' [' . $inquiry['reference_number'] . ']' : ''),
            $htmlBody
        );
    } catch (Exception $e) {
        error_log('sendGymInquiryConvertedEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send admin notification when a new gym inquiry is submitted from the public site
 *
 * @param array $inquiry  Row from gym_inquiries table
 * @return array Result array with success/message keys
 */
function sendNewGymInquiryAdminEmail(array $inquiry): array
{
    $emailCtx = rh_email_context(['kind' => 'gym_staff_alert'] + rh_email_ctx_account('gym', $inquiry['id'] ?? null, $inquiry['reference_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_admin_email, $email_site_name, $email_site_url;

    try {
        $site_name = getSetting('site_name', $email_site_name);
        $admin_email = trim((string)$email_admin_email);
        if (empty($admin_email) || !filter_var($admin_email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'No admin email configured'];
        }

        $name  = htmlspecialchars($inquiry['name'] ?? '');
        $email = htmlspecialchars($inquiry['email'] ?? '');
        $phone = htmlspecialchars($inquiry['phone'] ?? '');
        $type  = htmlspecialchars($inquiry['membership_type'] ?? '');
        $ref   = htmlspecialchars($inquiry['reference_number'] ?? '');
        $date  = !empty($inquiry['preferred_date']) ? date('F j, Y', strtotime($inquiry['preferred_date'])) : 'Flexible';
        $time  = htmlspecialchars($inquiry['preferred_time'] ?? '');

        $htmlBody = '
        <h1 style="color:#8B7355; text-align:center;">📋 New Gym Inquiry Received</h1>
        <p>A new gym membership inquiry has been submitted on the website.</p>

        <div style="background:#FAF6F0; border:2px solid #1A1A1A; padding:20px; margin:20px 0; border-radius:10px;">
            <h2 style="color:#8B7355; margin-top:0;;text-align:left;">Inquiry Details</h2>
            ' . (!empty($ref) ? '<div style="display:flex; justify-content:space-between; padding:10px 0; border-bottom:1px solid #ddd;"><span style="font-weight:bold;">Reference:</span><span style="color:#8B7355; font-weight:bold;">' . $ref . '</span></div>' : '') . '
            <div style="display:flex; justify-content:space-between; padding:10px 0; border-bottom:1px solid #ddd;"><span style="font-weight:bold;">Name:</span><span>' . $name . '</span></div>
            <div style="display:flex; justify-content:space-between; padding:10px 0; border-bottom:1px solid #ddd;"><span style="font-weight:bold;">Email:</span><span><a href="mailto:' . $email . '">' . $email . '</a></span></div>
            <div style="display:flex; justify-content:space-between; padding:10px 0; border-bottom:1px solid #ddd;"><span style="font-weight:bold;">Phone:</span><span>' . $phone . '</span></div>
            <div style="display:flex; justify-content:space-between; padding:10px 0; border-bottom:1px solid #ddd;"><span style="font-weight:bold;">Membership Type:</span><span>' . $type . '</span></div>
            <div style="display:flex; justify-content:space-between; padding:10px 0; border-bottom:1px solid #ddd;"><span style="font-weight:bold;">Preferred Date:</span><span>' . $date . '</span></div>
            <div style="display:flex; justify-content:space-between; padding:10px 0;"><span style="font-weight:bold;">Preferred Time:</span><span>' . $time . '</span></div>
        </div>

        <div style="text-align:center; margin:20px 0;">
            <a href="' . htmlspecialchars($email_site_url) . '/admin/gym-inquiries.php"
               style="display:inline-block; background:#8B7355; color:#fff; padding:12px 28px; text-decoration:none; border-radius:6px; font-weight:bold;">
                View in Admin Panel
            </a>
        </div>';

        return sendEmail($admin_email, 'Admin', 'New Gym Inquiry — ' . ($name ?: 'Unknown') . ' | ' . $site_name, $htmlBody);
    } catch (Exception $e) {
        error_log('sendNewGymInquiryAdminEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send a direct reply to a public contact inquiry from the hotel email configured in the database.
 */
function sendContactInquiryReplyEmail(array $inquiry, string $replySubject, string $replyMessage, array $adminUser = []): array
{
    $emailCtx = rh_email_context(['kind' => 'contact_reply'] + rh_email_ctx_account('contact', $inquiry['id'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_from_name, $email_from_email, $email_admin_email, $email_site_name;
    global $smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_secure, $smtp_timeout, $smtp_debug;
    global $email_bcc_admin, $development_mode, $email_log_enabled, $email_preview_enabled;

    // The hotel's contact address (Reply-To and the signature line). The email itself is always
    // sent from the SMTP mailbox (the only address the mail server lets us send as).
    $hotelFromEmail = rh_guest_contact_email();

    $recipientEmail = trim((string)($inquiry['email'] ?? ''));
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'message' => 'Inquiry recipient email is invalid.'];
    }

    $escape = static function (mixed $value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };

    $reference = trim((string)($inquiry['reference_number'] ?? ''));
    $guestName = trim((string)($inquiry['name'] ?? 'Guest'));
    $siteName = trim((string)($email_site_name ?: getSetting('site_name', 'Hotel')));
    $fromName = trim((string)($email_from_name ?: $siteName));
    $phone = trim((string)getSetting('phone_main', ''));
    $adminName = trim((string)($adminUser['full_name'] ?? $adminUser['username'] ?? 'Reservations Team'));
    $emailSubject = rh_email_plain($replySubject); // typed in admin: plain text, no entities, no header break

    if ($reference !== '' && stripos($emailSubject, $reference) === false) {
        $emailSubject .= ' [' . $reference . ']';
    }

    $htmlBody = '
        <h1 style="color:#8B7355;text-align:center;">Reply from ' . $escape($siteName) . '</h1>
        <p>Dear ' . $escape($guestName) . ',</p>
        <div style="background:#FAF6F0;border:1px solid #e0d5c5;padding:20px;border-radius:10px;margin:20px 0;line-height:1.7;color:#333;">
            ' . nl2br($escape($replyMessage)) . '
        </div>
        <div style="background:#f7f3ee;padding:16px 20px;border-radius:8px;margin:20px 0;">
            <p style="margin:0;color:#5E554D;font-size:14px;"><strong>Original inquiry reference:</strong> ' . $escape($reference ?: 'N/A') . '</p>
            <p style="margin:8px 0 0;color:#5E554D;font-size:14px;"><strong>Original subject:</strong> ' . $escape($inquiry['subject'] ?? '') . '</p>
        </div>
        <p style="margin:24px 0 0;color:#555;">Kind regards,<br><strong>' . $escape($adminName) . '</strong><br>' . $escape($siteName) . '</p>
        <p style="margin-top:18px;color:#777;font-size:13px;">
            ' . ($hotelFromEmail !== '' ? 'Email: <a href="mailto:' . $escape($hotelFromEmail) . '">' . $escape($hotelFromEmail) . '</a>' : '') .
        ($phone !== '' ? ($hotelFromEmail !== '' ? '<br>' : '') . 'Phone: ' . $escape($phone) : '') . '
        </p>';

    $textBody = $replyMessage . "\n\n---\nOriginal inquiry reference: " . ($reference ?: 'N/A') . "\nOriginal subject: " . (string)($inquiry['subject'] ?? '') . "\n\n" . $siteName . ($hotelFromEmail !== '' ? "\n" . $hotelFromEmail : '');

    if ($development_mode && (empty($smtp_password) || $email_preview_enabled)) {
        return createEmailPreview($recipientEmail, $guestName, $emailSubject, $htmlBody, $textBody);
    }

    try {
        $mail = new PHPMailer(true);
        $smtpSecureNormalized = strtolower(trim((string)$smtp_secure));
        if ($smtpSecureNormalized === '' && (int)$smtp_port === 587) {
            $smtpSecureNormalized = 'tls';
        } elseif ($smtpSecureNormalized === '' && (int)$smtp_port === 465) {
            $smtpSecureNormalized = 'ssl';
        }

        $mail->isSMTP();
        $mail->Host = $smtp_host;
        $mail->SMTPAuth = true;
        $mail->Username = $smtp_username;
        $mail->Password = $smtp_password;
        if ($smtpSecureNormalized !== '') {
            $mail->SMTPSecure = $smtpSecureNormalized;
        }
        $mail->Port = $smtp_port;
        $mail->Timeout = $smtp_timeout;

        if ($smtp_debug > 0) {
            $mail->SMTPDebug = $smtp_debug;
        }

        rh_mail_apply_identity($mail, (string)$smtp_username, (string)$fromName);
        $mail->addAddress($recipientEmail, $guestName);
        rh_mail_add_staff_bcc($mail, $recipientEmail, (bool)$email_bcc_admin);

        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_BASE64;
        $mail->isHTML(true);
        $mail->Subject = $emailSubject;
        $mail->Body = hotel_embed_logo_cid($mail, wrapEmailTemplate($htmlBody, $emailSubject));
        $mail->AltBody = $textBody;

        rh_test_platform_mail_apply($mail); // test platform: only the test recipient
        $mail->send();

        if ($email_log_enabled) {
            logEmail($recipientEmail, $guestName, $emailSubject, 'sent');
        }
        rh_email_send_log_mail('sent', $mail, (string)$emailSubject, '', (string)$recipientEmail, (string)$guestName);

        return ['success' => true, 'message' => 'Reply email sent successfully.'];
    } catch (Exception $e) {
        error_log('sendContactInquiryReplyEmail Error: ' . $e->getMessage());
        if ($email_log_enabled) {
            logEmail($recipientEmail, $guestName, $emailSubject, 'failed', $e->getMessage());
        }
        rh_email_send_log_mail('failed', $mail ?? null, (string)($emailSubject ?? ''), $e->getMessage(), (string)($recipientEmail ?? ''), (string)($guestName ?? ''));
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send a formal quotation email for a tentative booking.
 *
 * @param array $booking   Full row from the bookings table.
 * @param array $options {
 *   valid_days       int     Days until quotation expires (default 7).
 *   quotation_notes  string  Admin note to include in the email.
 * }
 */
function sendTentativeQuotationEmail(array $booking, array $options = []): array
{
    $emailCtx = rh_email_context(['kind' => 'tentative_quotation'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_from_name, $email_from_email, $email_site_name, $email_log_enabled;
    global $smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_secure, $smtp_timeout, $smtp_debug;
    global $email_admin_email, $email_bcc_admin, $development_mode, $email_preview_enabled;

    try {
        $site_name      = $email_site_name ?: getSetting('site_name', 'Hotel');
        $currency       = getSetting('currency_symbol', 'MWK');
        $valid_days     = max(1, (int)($options['valid_days'] ?? 7));
        $notes          = trim((string)($options['quotation_notes'] ?? ''));
        $attach_pdf     = (bool)($options['attach_pdf'] ?? true);
        $send_whatsapp  = (bool)($options['send_whatsapp'] ?? true);
        $valid_until    = (new DateTime())->modify("+{$valid_days} days");
        $quote_ref      = 'QT-' . strtoupper((string)$booking['booking_reference']);
        $vat_enabled    = in_array(getSetting('vat_enabled'), ['1', 1, true, 'true', 'on'], true);
        $check_in_time  = getSetting('check_in_time', '2:00 PM');
        $check_out_time = getSetting('check_out_time', '11:00 AM');
        $contact_phone  = getSetting('phone_main', '');

        // Room details
        $roomStmt = $pdo->prepare("SELECT name, price_per_night, short_description, bed_type, size_sqm, max_guests FROM rooms WHERE id = ?");
        $roomStmt->execute([$booking['room_id']]);
        $room = $roomStmt->fetch(PDO::FETCH_ASSOC);
        if (!$room) {
            throw new Exception('Room not found for booking ' . $booking['booking_reference']);
        }

        $nights      = (int)$booking['number_of_nights'];
        $adults      = (int)($booking['adult_guests'] ?? $booking['number_of_guests'] ?? 1);
        $children    = (int)($booking['child_guests'] ?? 0);
        if (!function_exists('rh_doc_stay_lines')) {
            require_once __DIR__ . '/../includes/pricing.php';
        }
        // Money comes from the stored gross basis (total_with_vat, else total_amount + vat_amount), never the net
        // total_amount: inclusive mode shows the VAT-inclusive total the guest pays; exclusive shows net lines
        // plus a VAT line that add up to the same total.
        $docLines    = rh_doc_stay_lines($booking, (float)($booking['package_total'] ?? 0));
        $total       = $docLines['total'];
        $vat_amount  = $docLines['vat'];
        $levy_amount = $docLines['levy'];
        $pkg_amount  = $docLines['pkg'];
        $vat_rate    = (float)($booking['vat_rate'] ?? 0);
        // The rate as the attached quotation PDF prints it (rh_pdf_vat_rows: the booking's rate, else Hotel Settings): 17.5, never "18".
        $vat_rate_label = rh_rate_label($vat_rate > 0 ? $vat_rate : (float)getSetting('vat_rate', 0));
        $child_supp  = $docLines['child'];
        $deposit_req = !empty($booking['deposit_required']);
        $deposit_amt = (float)($booking['deposit_amount'] ?? 0);

        $room_subtotal  = $docLines['room'];
        $rate_per_night = $nights > 0 ? $room_subtotal / $nights : (float)$room['price_per_night'];

        // A GROUP (Bundle B, owner 2026-11-19): every live room is quoted at its own stored price and the totals are the
        // group's (rh_grl_quote: the same figures as the attached quotation PDF and the quotations register). null = a
        // single booking: this email is exactly as before.
        $grp = (function_exists('rh_grl_quote') && $pdo instanceof PDO) ? rh_grl_quote($pdo, (int)($booking['id'] ?? 0)) : null;
        if ($grp !== null) {
            $total         = $grp['total'];
            $vat_amount    = $grp['vat'];
            $levy_amount   = $grp['levy'];
            $pkg_amount    = $grp['pkg'];
            $child_supp    = $grp['child'];
            $room_subtotal = $grp['room'];
            $deposit_amt   = $grp['deposit'];
            $deposit_req   = $deposit_amt > BALANCE_TOLERANCE;
            $adults        = $grp['adults'];
            $children      = $grp['children'];
        }

        $fmt = static function (float $v) use ($currency): string {
            return htmlspecialchars($currency, ENT_QUOTES, 'UTF-8') . number_format($v, 0);
        };
        $trow = static function (string $label, string $value, bool $accent = false): string {
            $col = $accent ? '#8B7355' : '#1A1A1A';
            $fw  = $accent ? 'font-weight:600;' : '';
            return '<tr>'
                . '<td style="padding:9px 12px 9px 0;color:#555;font-size:14px;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #EDE8E0;width:55%;">' . $label . '</td>'
                . '<td style="padding:9px 0 9px 6px;color:' . $col . ';font-size:14px;' . $fw . 'font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #EDE8E0;">' . $value . '</td>'
                . '</tr>';
        };

        $guest_label = $adults . ' adult' . ($adults !== 1 ? 's' : '');
        if ($children > 0) {
            $guest_label .= ', ' . $children . ' child' . ($children !== 1 ? 'ren' : '');
        }

        $htmlBody  = '
        <h1 style="color:#8B7355;text-align:center;font-family:Georgia,serif;font-weight:400;letter-spacing:1px;">Hotel Quotation</h1>
        <p style="font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:15px;color:#333;">
            Dear ' . htmlspecialchars($booking['guest_name']) . ',
        </p>
        <p style="font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:15px;color:#333;">
            Thank you for your enquiry. Please find below our formal quotation for your upcoming stay at
            <strong>' . htmlspecialchars($site_name) . '</strong>.
        </p>';

        // Quote reference banner
        $htmlBody .= '
        <div style="background:#FAF6F0;border:2px solid #C8A45A;border-radius:8px;padding:18px 22px;margin:20px 0;">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>
                <td style="font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">
                    <div style="font-size:11px;text-transform:uppercase;letter-spacing:1px;color:#999;margin-bottom:3px;">Quotation Reference</div>
                    <div style="font-size:20px;font-weight:600;color:#8B7355;">' . htmlspecialchars($quote_ref) . '</div>
                </td>
                <td align="right" style="font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">
                    <div style="font-size:11px;text-transform:uppercase;letter-spacing:1px;color:#999;margin-bottom:3px;">Valid Until</div>
                    <div style="font-size:16px;font-weight:600;color:#C0392B;">' . $valid_until->format('F j, Y') . '</div>
                </td>
            </tr></table>
        </div>';

        // Room card
        $htmlBody .= '
        <div style="background:#FFF;border:1px solid #DDD;border-radius:8px;padding:18px 22px;margin:20px 0;">
            <h2 style="color:#8B7355;font-family:Georgia,serif;font-weight:400;margin-top:0;font-size:18px;">'
            . htmlspecialchars((string)$room['name']) . '</h2>';
        if (!empty($room['short_description'])) {
            $htmlBody .= '<p style="font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:14px;color:#666;margin-top:0;">'
                . htmlspecialchars((string)$room['short_description']) . '</p>';
        }
        $meta = [];
        if (!empty($room['bed_type'])) {
            $meta[] = htmlspecialchars((string)$room['bed_type']);
        }
        if (!empty($room['size_sqm'])) {
            $meta[] = htmlspecialchars((string)$room['size_sqm']) . ' m&sup2;';
        }
        if (!empty($room['max_guests'])) {
            $meta[] = 'Max ' . (int)$room['max_guests'] . ' guests';
        }
        if (!empty($meta)) {
            $htmlBody .= '<p style="font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:13px;color:#888;margin:0 0 6px;">'
                . implode(' &nbsp;&middot;&nbsp; ', $meta) . '</p>';
        }
        $htmlBody .= '</div>';

        // Stay details
        $htmlBody .= '
        <div style="background:#FAF6F0;border-radius:8px;padding:18px 22px;margin:20px 0;">
            <h2 style="color:#8B7355;font-family:Georgia,serif;font-weight:400;margin-top:0;font-size:18px;">Stay Details</h2>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0">'
            . $trow('Check-in', date('l, F j, Y', strtotime($grp !== null && $grp['ci'] !== '' ? $grp['ci'] : $booking['check_in_date'])) . ' &mdash; from ' . htmlspecialchars($check_in_time))
            . $trow('Check-out', date('l, F j, Y', strtotime($grp !== null && $grp['co'] !== '' ? $grp['co'] : $booking['check_out_date'])) . ' &mdash; by ' . htmlspecialchars($check_out_time))
            . ($grp !== null
                ? $trow('Rooms', (int)$grp['count'] . ' rooms &mdash; each with its own dates below')
                : $trow('Duration', $nights . ' night' . ($nights !== 1 ? 's' : '')))
            . $trow('Guests', $guest_label);
        if (!empty($booking['special_requests'])) {
            $htmlBody .= $trow('Special Requests', htmlspecialchars((string)$booking['special_requests']));
        }
        $htmlBody .= '</table></div>';

        // Pricing breakdown
        $room_line  = htmlspecialchars((string)$room['name']) . ' &times; ' . $nights . ' night' . ($nights !== 1 ? 's' : '') . ' @ ' . $fmt($rate_per_night) . '/night';
        $htmlBody .= '
        <div style="background:#FFF;border:1px solid #DDD;border-radius:8px;padding:18px 22px;margin:20px 0;">
            <h2 style="color:#8B7355;font-family:Georgia,serif;font-weight:400;margin-top:0;font-size:18px;">Pricing Breakdown</h2>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0">';
        if ($grp !== null) {
            // One row per live room: room (+ guest when entered), reference, dates, nights x its booked nightly rate.
            foreach ($grp['rooms'] as $gr) {
                $htmlBody .= $trow(htmlspecialchars($gr['label'] !== '' ? $gr['label'] : 'Room', ENT_QUOTES, 'UTF-8')
                    . '<br><span style="font-size:12px;color:#888;">' . htmlspecialchars(trim($gr['ref'] . ' - ' . $gr['dates'], ' -'), ENT_QUOTES, 'UTF-8')
                    . ' &middot; ' . (int)$gr['nights'] . ' night' . ((int)$gr['nights'] !== 1 ? 's' : '') . ' @ ' . $fmt($gr['rate']) . '/night</span>', $fmt($gr['room']));
            }
        } else {
            $htmlBody .= $trow($room_line, $fmt($room_subtotal));
        }
        $childLabel = $children > 0 && $grp === null ? rh_child_charge_label($booking, (string)$currency, $children, max(1, (int)($booking['rooms_in_group'] ?? 1))) : '';
        if ($child_supp > 0 || ($childLabel !== '' && stripos($childLabel, 'free') !== false)) {
            $htmlBody .= $trow('Child supplement' . ($childLabel !== '' ? ' (' . htmlspecialchars($childLabel) . ')' : ($children > 0 ? ' (' . $children . ' child' . ($children !== 1 ? 'ren' : '') . ')' : '')), $fmt($child_supp));
        }
        if ($pkg_amount > 0) {
            $htmlBody .= $trow('Package add-ons', $fmt($pkg_amount));
        }
        if ($levy_amount > 0) {
            $htmlBody .= $trow('Tourism levy', $fmt($levy_amount));
        }
        if ($vat_enabled && $vat_amount > 0) {
            $htmlBody .= $trow('VAT (' . $vat_rate_label . '%)', vat_document_value($fmt($vat_amount)));
        }
        $htmlBody .= $trow('Total Amount', $fmt($total), true)
            . '</table></div>';

        // Deposit / payment terms
        if ($deposit_req && $deposit_amt > 0) {
            $balance = $total - $deposit_amt;
            $htmlBody .= '
        <div style="background:#FFF8DC;border-left:4px solid #F0A500;border-radius:4px;padding:15px 18px;margin:20px 0;">
            <h3 style="color:#856404;margin-top:0;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:15px;">Deposit Required to Confirm</h3>
            <p style="color:#856404;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:14px;margin:0;">
                A deposit of <strong>' . $fmt($deposit_amt) . '</strong> is required to secure this booking.
                The remaining balance of <strong>' . $fmt($balance) . '</strong> is due on arrival.
            </p>
        </div>';
        } else {
            $policy = (string)(getSetting('payment_policy') ?: 'Full payment is due on arrival. We accept cash and mobile money.');
            $htmlBody .= '
        <div style="background:#FFF8DC;border-left:4px solid #F0A500;border-radius:4px;padding:15px 18px;margin:20px 0;">
            <h3 style="color:#856404;margin-top:0;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:15px;">Payment Terms</h3>
            <p style="color:#856404;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:14px;margin:0;">' . nl2br(htmlspecialchars($policy, ENT_QUOTES, 'UTF-8')) . '</p>
        </div>';
        }

        // Admin note
        if ($notes !== '') {
            $htmlBody .= '
        <div style="background:#F0F7FF;border-left:4px solid #4A90D9;border-radius:4px;padding:15px 18px;margin:20px 0;">
            <h3 style="color:#1A4A8A;margin-top:0;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:15px;">Note from our team</h3>
            <p style="color:#1A4A8A;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:14px;margin:0;">'
                . nl2br(htmlspecialchars($notes)) . '</p>
        </div>';
        }

        // CTA
        $confirm_email  = $email_from_email ?: getSetting('email_main', '');
        $mailto_subject = rawurlencode('Confirm Booking ' . $booking['booking_reference']);
        $htmlBody .= '
        <div style="text-align:center;margin:30px 0 20px;">
            <p style="font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:14px;color:#555;margin-bottom:16px;">
                To confirm this reservation, simply reply to this email or use the button below.
            </p>
            <a href="mailto:' . htmlspecialchars($confirm_email) . '?subject=' . $mailto_subject . '"
               style="display:inline-block;background:#8B7355;color:#FFF;padding:13px 30px;text-decoration:none;border-radius:4px;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:15px;font-weight:600;letter-spacing:0.5px;">
                Confirm My Booking
            </a>';
        if (!empty($contact_phone)) {
            $htmlBody .= '<p style="font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:13px;color:#888;margin-top:14px;">Or call us: <a href="tel:' . htmlspecialchars($contact_phone) . '" style="color:#8B7355;">' . htmlspecialchars($contact_phone) . '</a></p>';
        }
        $htmlBody .= '
        </div>
        <p style="font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;font-size:13px;color:#999;text-align:center;">
            This quotation is valid until <strong>' . $valid_until->format('F j, Y') . '</strong>.
            Rates and availability are subject to change after this date.
        </p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; we look forward to welcoming you.
        </p>';

        // ── Build subject & body (DB template takes priority) ─────────────────
        $subject = 'Quotation for Your Stay — ' . $site_name . ' [' . $quote_ref . ']';
        $textBody = '';

        if (function_exists('buildBookingEmailVariables') && function_exists('renderBookingEmailTemplate')) {
            $templateVars = buildBookingEmailVariables($booking, $room, [
                'quotation_reference' => $quote_ref,
                'quote_reference' => $quote_ref,
                'check_in_date' => date('l, F j, Y', strtotime((string)$booking['check_in_date'])),
                'check_out_date' => date('l, F j, Y', strtotime((string)$booking['check_out_date'])),
                'check_in_date_formatted' => date('F j, Y', strtotime((string)$booking['check_in_date'])),
                'check_out_date_formatted' => date('F j, Y', strtotime((string)$booking['check_out_date'])),
                'nights' => (string)$nights,
                'number_of_nights' => (string)$nights,
                'adult_guests' => (string)$adults,
                'child_guests' => (string)$children,
                'number_of_guests' => (string)($adults + $children),
                'guests' => $guest_label,
                'total_amount' => $fmt($total),
                'total_amount_formatted' => $fmt($total),
                'rate_per_night' => $fmt($rate_per_night),
                'room_subtotal' => $fmt($room_subtotal),
                'vat_amount' => vat_document_value($fmt($vat_amount)),
                'vat_rate' => $vat_rate_label,
                'child_supplement' => $fmt($child_supp),
                'deposit_amount' => $fmt($deposit_amt),
                'balance_due' => $deposit_amt > 0 ? $fmt($total - $deposit_amt) : $fmt($total),
                'payment_policy' => rh_email_payment_policy_html('Full payment is due on arrival.'),
                'valid_until' => $valid_until->format('F j, Y'),
                'quotation_notes' => nl2br(htmlspecialchars($notes, ENT_QUOTES, 'UTF-8')),
            ]);
            $renderedTemplate = renderBookingEmailTemplate('tentative_quotation', $templateVars);
            if ($renderedTemplate) {
                $subject = (string)$renderedTemplate['subject'];
                $htmlBody = (string)$renderedTemplate['html_body'];
                $textBody = (string)($renderedTemplate['text_body'] ?? '');
            }
        }

        // ── PDF attachment ────────────────────────────────────────────────────
        $pdfContent = null;
        if ($attach_pdf) {
            if (!function_exists('generateQuotationPDF')) {
                require_once __DIR__ . '/../includes/quotation-pdf.php';
            }
            $pdfContent = generateQuotationPDF($booking, $room, [
                'valid_days'      => $valid_days,
                'quotation_notes' => $notes,
            ]);
        }

        // ── Send ──────────────────────────────────────────────────────────────
        $subject = rh_email_plain($subject); // plain text for both paths below (the PDF path builds its own mailer)
        if ($pdfContent === null) {
            // No attachment — use the standard sendEmail helper
            $result = sendEmail($booking['guest_email'], $booking['guest_name'], $subject, $htmlBody, $textBody);
        } else {
            // Has attachment — must use PHPMailer directly
            if ($development_mode && (empty($smtp_password) || $email_preview_enabled)) {
                return createEmailPreview($booking['guest_email'], $booking['guest_name'], $subject, $htmlBody, $textBody);
            }
            $mail = new PHPMailer(true);
            $smtpSec = strtolower(trim((string)$smtp_secure));
            if ($smtpSec === '' && (int)$smtp_port === 587) {
                $smtpSec = 'tls';
            } elseif ($smtpSec === '' && (int)$smtp_port === 465) {
                $smtpSec = 'ssl';
            }
            $mail->isSMTP();
            $mail->Host       = $smtp_host;
            $mail->SMTPAuth   = true;
            $mail->Username   = $smtp_username;
            $mail->Password   = $smtp_password;
            if ($smtpSec !== '') {
                $mail->SMTPSecure = $smtpSec;
            }
            $mail->Port       = $smtp_port;
            $mail->Timeout    = $smtp_timeout;
            if ($smtp_debug > 0) {
                $mail->SMTPDebug = $smtp_debug;
            }
            rh_mail_apply_identity($mail, (string)$smtp_username, (string)($email_from_name ?: $site_name));
            $mail->addAddress($booking['guest_email'], $booking['guest_name']);
            rh_mail_add_staff_bcc($mail, (string)$booking['guest_email'], (bool)$email_bcc_admin);
            $mail->CharSet  = PHPMailer::CHARSET_UTF8;
            $mail->Encoding = PHPMailer::ENCODING_BASE64;
            $mail->isHTML(true);
            $mail->Subject  = $subject;
            $mail->Body     = hotel_embed_logo_cid($mail, wrapEmailTemplate($htmlBody, $subject));
            $mail->AltBody  = $textBody !== '' ? $textBody : rh_email_html_to_text($htmlBody);
            $mail->addStringAttachment($pdfContent, 'Quotation-' . $quote_ref . '.pdf', 'base64', 'application/pdf');
            rh_test_platform_mail_apply($mail); // test platform: only the test recipient
            $mail->send();
            rh_email_send_log_mail('sent', $mail, $subject, '', (string)$booking['guest_email'], (string)$booking['guest_name']);
            $result = ['success' => true, 'message' => 'Quotation email sent.'];
        }

        if (!empty($result['success']) && $email_log_enabled) {
            logEmail($booking['guest_email'], $booking['guest_name'], $subject, 'sent');
        }

        if (!empty($result['success']) && $send_whatsapp && empty($result['preview_url']) && function_exists('sendRoomQuotationWhatsApp')) {
            $waResult = sendRoomQuotationWhatsApp($booking, $room, [
                'valid_days' => $valid_days,
                'quote_reference' => $quote_ref,
                'quotation_notes' => $notes,
            ]);
            $result['whatsapp'] = $waResult;

            if (!empty($waResult['success'])) {
                $result['message'] .= ' WhatsApp quotation sent.';
            } elseif (!in_array($waResult['message'] ?? '', ['No guest phone', 'WhatsApp disabled'], true)) {
                $result['message'] .= ' WhatsApp not sent: ' . ($waResult['message'] ?? 'Unknown error');
            }
        }

        return $result;
    } catch (Exception $e) {
        error_log('sendTentativeQuotationEmail Error: ' . $e->getMessage());
        if (isset($mail)) {
            rh_email_send_log_mail('failed', $mail, (string)($subject ?? ''), $e->getMessage(), (string)($booking['guest_email'] ?? ''), (string)($booking['guest_name'] ?? ''));
        }
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send an HTML email with a binary attachment (typically PDF).
 * Named distinctly to avoid conflict with invoice.php's file-path sendEmailWithAttachment.
 */
function sendEmailWithBinaryAttachment(
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    string $attachmentContent,
    string $attachmentName,
    string $attachmentMime = 'application/pdf',
    string $altBody = ''
): array {
    global $email_from_name, $email_from_email, $email_site_name, $email_admin_email, $email_bcc_admin;
    global $smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_secure, $smtp_timeout, $smtp_debug;
    global $development_mode, $email_preview_enabled;

    $subject = rh_email_plain($subject); // a subject is plain text: no entities from an edited template, no header break

    try {
        if ($development_mode && (empty($smtp_password) || $email_preview_enabled)) {
            return createEmailPreview($toEmail, $toName, $subject, $htmlBody, $altBody);
        }

        $mail = new PHPMailer(true);
        $smtpSec = strtolower(trim((string)$smtp_secure));
        if ($smtpSec === '' && (int)$smtp_port === 587) {
            $smtpSec = 'tls';
        } elseif ($smtpSec === '' && (int)$smtp_port === 465) {
            $smtpSec = 'ssl';
        }

        $mail->isSMTP();
        $mail->Host = $smtp_host;
        $mail->SMTPAuth = true;
        $mail->Username = $smtp_username;
        $mail->Password = $smtp_password;
        if ($smtpSec !== '') {
            $mail->SMTPSecure = $smtpSec;
        }
        $mail->Port = $smtp_port;
        $mail->Timeout = $smtp_timeout;
        if ($smtp_debug > 0) {
            $mail->SMTPDebug = $smtp_debug;
        }

        $fromName = $email_from_name ?: ($email_site_name ?: getSetting('site_name', 'Hotel'));
        rh_mail_apply_identity($mail, (string)$smtp_username, (string)$fromName);
        $mail->addAddress($toEmail, $toName);
        rh_mail_add_staff_bcc($mail, (string)$toEmail, (bool)$email_bcc_admin);

        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_BASE64;
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = hotel_embed_logo_cid($mail, wrapEmailTemplate($htmlBody, $subject));
        $mail->AltBody = $altBody !== '' ? $altBody : (rh_email_html_to_text($htmlBody) ?: 'Please view this message in an HTML-compatible email client.');
        $mail->addStringAttachment($attachmentContent, $attachmentName, 'base64', $attachmentMime);
        rh_test_platform_mail_apply($mail); // test platform: only the test recipient
        $mail->send();
        rh_email_send_log_mail('sent', $mail, $subject, '', $toEmail, $toName);

        return ['success' => true, 'message' => 'Email sent successfully.'];
    } catch (Exception $e) {
        error_log('sendEmailWithBinaryAttachment Error: ' . $e->getMessage());
        rh_email_send_log_mail('failed', $mail ?? null, $subject, $e->getMessage(), $toEmail, $toName);
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/** Logo <img> for email template tags ('' when no logo is configured). */
function rh_email_logo_html_tag(string $siteName): string
{
    $src = function_exists('hotel_email_logo_url') ? hotel_email_logo_url() : '';
    return $src !== ''
        ? '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . '" style="max-width:110px;height:auto;display:block;margin:0 auto;">'
        : '';
}

/**
 * Delete saved quotation PDFs, only paths that resolve inside the quotations/ folder. Call after the
 * register rows are gone. Never throws.
 *
 * @param string[] $relPaths pdf_path values (e.g. quotations/CQ-X-20261022.pdf)
 */
function rh_unlink_quotation_pdfs(array $relPaths): int
{
    $root = realpath(dirname(__DIR__) . '/quotations');
    if ($root === false) {
        return 0;
    }
    $n = 0;
    foreach ($relPaths as $rel) {
        $rel = trim((string)$rel);
        if ($rel === '') {
            continue;
        }
        $abs = realpath(dirname(__DIR__) . '/' . ltrim($rel, '/\\'));
        if ($abs !== false && strpos($abs, $root . DIRECTORY_SEPARATOR) === 0 && is_file($abs) && @unlink($abs)) {
            $n++;
        }
    }
    return $n;
}

/**
 * Write a sent conference / event quotation to the quotations register and keep its PDF
 * (same table and quotations/ folder the room quotations use), so it shows on the Quotations page,
 * counts in the KPIs and is picked up by the expiry-reminder job. Never throws: the email is already sent.
 *
 * @param string      $type        'conference' or 'event'
 * @param int         $sourceId    conference_inquiries.id / events.id / event_inquiries.id
 * @param string|null $pdfBinary   The PDF that was emailed (null when sent without an attachment)
 */
function rh_register_sent_quotation(string $type, int $sourceId, string $quoteRef, string $sourceRef, string $guestName, string $guestEmail, string $itemName, float $total, int $validDays, string $notes, ?string $pdfBinary): bool
{
    global $pdo;
    try {
        if (!in_array($type, ['conference', 'event'], true) || $sourceId <= 0 || !($pdo instanceof PDO)) {
            return false;
        }
        $pdfRel = null;
        if ($pdfBinary !== null && $pdfBinary !== '') {
            $dir = dirname(__DIR__) . '/quotations';
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $safeRef = preg_replace('/[^A-Za-z0-9_-]/', '', $quoteRef);
            $fname = $safeRef . '-' . date('Ymd') . '.pdf';
            if (@file_put_contents($dir . '/' . $fname, $pdfBinary) !== false) {
                $pdfRel = 'quotations/' . $fname;
            }
        }
        $sentBy = (int)($_SESSION['admin_user_id'] ?? 0);
        $sourceRef = mb_substr($sourceRef, 0, 100);
        $itemName = mb_substr($itemName, 0, 200);
        $guestName = mb_substr($guestName, 0, 200);
        $guestEmail = mb_substr($guestEmail, 0, 200);

        // A resend refreshes the one open row for this quotation (no second row: the pipeline value and the
        // expiry reminder must count it once).
        $find = $pdo->prepare("SELECT id, pdf_path FROM quotations WHERE booking_type = ? AND booking_id = ? AND quote_reference = ? AND status = 'sent' ORDER BY id DESC LIMIT 1");
        $find->execute([$type, $sourceId, $quoteRef]);
        $existing = $find->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $upd = $pdo->prepare("UPDATE quotations SET booking_reference = ?, guest_name = ?, guest_email = ?, room_name = ?, total_amount = ?, valid_days = ?,
                    valid_until = DATE_ADD(CURDATE(), INTERVAL ? DAY), quotation_notes = ?, pdf_path = ?, sent_at = NOW(), sent_by = ? WHERE id = ?");
            $upd->execute([
                $sourceRef, $guestName, $guestEmail, $itemName, round($total, 2), $validDays, $validDays,
                $notes !== '' ? $notes : null, $pdfRel ?? ($existing['pdf_path'] ?: null), $sentBy > 0 ? $sentBy : null, (int)$existing['id'],
            ]);
            if ($pdfRel !== null && !empty($existing['pdf_path']) && $existing['pdf_path'] !== $pdfRel) {
                rh_unlink_quotation_pdfs([(string)$existing['pdf_path']]);
            }
            return true;
        }
        $ins = $pdo->prepare("
            INSERT INTO quotations
                (booking_id, booking_type, quote_reference, booking_reference, guest_name,
                 guest_email, room_name, total_amount, valid_days, valid_until,
                 quotation_notes, pdf_path, status, sent_at, sent_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(CURDATE(), INTERVAL ? DAY), ?, ?, 'sent', NOW(), ?)
        ");
        $ins->execute([
            $sourceId, $type, $quoteRef, $sourceRef, $guestName, $guestEmail, $itemName,
            round($total, 2), $validDays, $validDays,
            $notes !== '' ? $notes : null, $pdfRel, $sentBy > 0 ? $sentBy : null,
        ]);
        return true;
    } catch (\Throwable $e) {
        error_log('rh_register_sent_quotation: ' . $e->getMessage());
        return false;
    }
}

/**
 * Send conference quotation email with optional PDF and WhatsApp message.
 */
function sendConferenceQuotationEmail(array $enquiry, array $options = []): array
{
    $emailCtx = rh_email_context(['kind' => 'conference_quotation'] + rh_email_ctx_account('conference', $enquiry['id'] ?? null, $enquiry['inquiry_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_log_enabled, $email_from_email, $email_site_name;

    try {
        $recipientEmail = trim((string)($enquiry['email'] ?? ''));
        if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Conference enquiry does not have a valid email address.');
        }

        $room = ['name' => (string)($enquiry['room_name'] ?? 'Conference Room')];
        $roomId = (int)($enquiry['conference_room_id'] ?? $enquiry['room_id'] ?? 0);
        if ($roomId > 0) {
            $roomStmt = $pdo->prepare('SELECT * FROM conference_rooms WHERE id = ? LIMIT 1');
            $roomStmt->execute([$roomId]);
            $roomRow = $roomStmt->fetch(PDO::FETCH_ASSOC);
            if ($roomRow) {
                $room = $roomRow;
            }
        }

        $siteName = $email_site_name ?: getSetting('site_name', 'Hotel');
        $currency = (string)getSetting('currency_symbol', 'MWK');
        $validDays = max(1, (int)($options['valid_days'] ?? 7));
        $notes = trim((string)($options['quotation_notes'] ?? ''));
        $attachPdf = (bool)($options['attach_pdf'] ?? true);
        $sendWhatsapp = (bool)($options['send_whatsapp'] ?? true);
        $validUntil = (new DateTime())->modify('+' . $validDays . ' days');

        $quoteRef = trim((string)($options['quote_reference'] ?? ''));
        if ($quoteRef === '') {
            $quoteRef = 'CQ-' . strtoupper((string)($enquiry['inquiry_reference'] ?? ('CONF-' . (int)($enquiry['id'] ?? 0))));
        }

        // The attached quotation PDF's total, worked out the same way (generateConferenceQuotationPDF): the locked
        // total_with_vat, else total_amount plus VAT (derived when only the rate is stored); shown, like the PDF, to 0 dp.
        $baseAmount = (float)($enquiry['total_amount'] ?? 0);
        $vatAmount = (float)($enquiry['vat_amount'] ?? 0);
        if ($vatAmount <= 0 && (float)($enquiry['vat_rate'] ?? 0) > 0) {
            $vatAmount = vat_components($baseAmount)['vat'];
        }
        $totalAmount = (float)($enquiry['total_with_vat'] ?? 0);
        if ($totalAmount <= 0) {
            // Inclusive mode: the priced amount already contains VAT.
            $totalAmount = vat_mode() === 'inclusive' ? $baseAmount : $baseAmount + $vatAmount;
        }

        $eventDate = !empty($enquiry['event_date']) ? rh_conf_format_range((string)$enquiry['event_date'], $enquiry['end_date'] ?? null, 'l, F j, Y') : 'To be confirmed';
        $startTime = !empty($enquiry['start_time']) ? date('H:i', strtotime((string)$enquiry['start_time'])) : '';
        $endTime = !empty($enquiry['end_time']) ? date('H:i', strtotime((string)$enquiry['end_time'])) : '';
        $eventTime = trim($startTime . ($endTime !== '' ? ' - ' . $endTime : ''));
        if ($eventTime === '') {
            $eventTime = 'To be confirmed';
        }

        $subject = 'Conference Quotation - ' . $siteName . ' [' . $quoteRef . ']';
        $htmlBody = '<h1 style="color:#8B7355;text-align:center;">Conference Quotation</h1>'
            . '<p>Dear ' . htmlspecialchars((string)($enquiry['contact_person'] ?? 'Guest'), ENT_QUOTES, 'UTF-8') . ',</p>'
            . '<p>Thank you for your conference enquiry. Please find your quotation details below.</p>'
            . '<p><strong>Inquiry Ref:</strong> ' . htmlspecialchars((string)($enquiry['inquiry_reference'] ?? ''), ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Quotation Ref:</strong> ' . htmlspecialchars($quoteRef, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Company:</strong> ' . htmlspecialchars((string)($enquiry['company_name'] ?? ''), ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Room:</strong> ' . htmlspecialchars((string)($room['name'] ?? 'Conference Room'), ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Date:</strong> ' . htmlspecialchars($eventDate, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Time:</strong> ' . htmlspecialchars($eventTime, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Attendees:</strong> ' . (int)($enquiry['number_of_attendees'] ?? 1) . '<br>'
            . '<strong>Total:</strong> ' . htmlspecialchars($currency, ENT_QUOTES, 'UTF-8') . number_format($totalAmount, 0) . '<br>'
            . '<strong>Valid Until:</strong> ' . $validUntil->format('F j, Y') . '</p>';
        $pkgHtml = rh_conf_email_packages_html($enquiry);
        if ($pkgHtml !== '') {
            $htmlBody .= '<div style="margin:16px 0;">' . $pkgHtml . '</div>';
        }

        if ($notes !== '') {
            $htmlBody .= '<p><strong>Notes:</strong><br>' . nl2br(htmlspecialchars($notes, ENT_QUOTES, 'UTF-8')) . '</p>';
        }

        $htmlBody .= '<p>To confirm this quotation, reply to this email'
            . str_replace(' or call ', ' or contact us at ', rh_email_or_call()) . '.</p>';

        if (function_exists('getBookingEmailTemplateConfig')) {
            $tplConfig = getBookingEmailTemplateConfig('conference_quotation', []);
            if (!empty($tplConfig['subject']) && !empty($tplConfig['html_body'])) {
                $tagMap = [
                    '{{site_name}}' => htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'),
                    '{{guest_name}}' => htmlspecialchars((string)($enquiry['contact_person'] ?? 'Guest'), ENT_QUOTES, 'UTF-8'),
                    '{{contact_person}}' => htmlspecialchars((string)($enquiry['contact_person'] ?? 'Guest'), ENT_QUOTES, 'UTF-8'),
                    '{{company_name}}' => htmlspecialchars((string)($enquiry['company_name'] ?? ''), ENT_QUOTES, 'UTF-8'),
                    '{{inquiry_reference}}' => htmlspecialchars((string)($enquiry['inquiry_reference'] ?? ''), ENT_QUOTES, 'UTF-8'),
                    '{{quotation_reference}}' => htmlspecialchars($quoteRef, ENT_QUOTES, 'UTF-8'),
                    '{{quote_reference}}' => htmlspecialchars($quoteRef, ENT_QUOTES, 'UTF-8'),
                    '{{conference_room}}' => htmlspecialchars((string)($room['name'] ?? 'Conference Room'), ENT_QUOTES, 'UTF-8'),
                    '{{package_lines}}' => $pkgHtml, // escaped by the helper, '' without packages
                    '{{event_type}}' => htmlspecialchars((string)($enquiry['event_type'] ?? 'Conference Event'), ENT_QUOTES, 'UTF-8'),
                    '{{event_date}}' => htmlspecialchars($eventDate, ENT_QUOTES, 'UTF-8'),
                    '{{event_time}}' => htmlspecialchars($eventTime, ENT_QUOTES, 'UTF-8'),
                    '{{attendees}}' => (string)max(1, (int)($enquiry['number_of_attendees'] ?? 1)),
                    '{{total_amount}}' => htmlspecialchars($currency, ENT_QUOTES, 'UTF-8') . number_format($totalAmount, 0),
                    '{{total_amount_formatted}}' => htmlspecialchars($currency, ENT_QUOTES, 'UTF-8') . number_format($totalAmount, 0),
                    '{{currency_symbol}}' => htmlspecialchars($currency, ENT_QUOTES, 'UTF-8'),
                    '{{valid_until}}' => $validUntil->format('F j, Y'),
                    '{{quotation_notes}}' => nl2br(htmlspecialchars($notes, ENT_QUOTES, 'UTF-8')),
                    '{{contact_phone}}' => htmlspecialchars((string)getSetting('phone_main', ''), ENT_QUOTES, 'UTF-8'),
                    '{{contact_email}}' => htmlspecialchars((string)($email_from_email ?: getSetting('email_main', '')), ENT_QUOTES, 'UTF-8'),
                    '{{logo_html}}' => rh_email_logo_html_tag($siteName),
                    '{{address}}' => htmlspecialchars((string)getSetting('hotel_address', getSetting('address', '')), ENT_QUOTES, 'UTF-8'),
                    '{{guest_email}}' => htmlspecialchars($recipientEmail, ENT_QUOTES, 'UTF-8'),
                    '{{payment_policy}}' => rh_email_payment_policy_html(),
                ];
                $subject = rh_email_subject_fill((string)$tplConfig['subject'], $tagMap); // plain text: no entities
                $htmlBody = strtr(rh_email_drop_empty_phone((string)$tplConfig['html_body'], (string)$tagMap['{{contact_phone}}']), $tagMap);
            }
        }

        $result = ['success' => false, 'message' => 'Unable to send quotation email.'];
        $pdfContent = null;
        if ($attachPdf) {
            if (!function_exists('generateConferenceQuotationPDF')) {
                require_once __DIR__ . '/../includes/quotation-pdf.php';
            }
            $pdfContent = generateConferenceQuotationPDF($enquiry, $room, [
                'valid_days' => $validDays,
                'quotation_notes' => $notes,
                'quote_reference' => $quoteRef,
            ]);
            $result = sendEmailWithBinaryAttachment(
                $recipientEmail,
                (string)($enquiry['contact_person'] ?? 'Guest'),
                $subject,
                $htmlBody,
                $pdfContent,
                'Conference-Quotation-' . $quoteRef . '.pdf',
                'application/pdf',
                '' // text part made from the HTML (rh_email_html_to_text)
            );
        } else {
            $result = sendEmail($recipientEmail, (string)($enquiry['contact_person'] ?? 'Guest'), $subject, $htmlBody);
        }

        if (!empty($result['success']) && $email_log_enabled) {
            logEmail($recipientEmail, (string)($enquiry['contact_person'] ?? ''), $subject, 'sent');
        }

        if (!empty($result['success'])) {
            rh_register_sent_quotation('conference', (int)($enquiry['id'] ?? 0), $quoteRef, (string)($enquiry['inquiry_reference'] ?? ''), (string)($enquiry['contact_person'] ?? ''), $recipientEmail, (string)($room['name'] ?? 'Conference Room'), $totalAmount, $validDays, $notes, $pdfContent);
        }

        if (!empty($result['success']) && $sendWhatsapp && empty($result['preview_url']) && function_exists('sendConferenceQuotationWhatsApp')) {
            $waResult = sendConferenceQuotationWhatsApp($enquiry, $room, [
                'valid_days' => $validDays,
                'quote_reference' => $quoteRef,
                'quotation_notes' => $notes,
            ]);
            $result['whatsapp'] = $waResult;
            if (!empty($waResult['success'])) {
                $result['message'] .= ' WhatsApp quotation sent.';
            } elseif (!in_array($waResult['message'] ?? '', ['No contact phone', 'WhatsApp disabled'], true)) {
                $result['message'] .= ' WhatsApp not sent: ' . ($waResult['message'] ?? 'Unknown error');
            }
        }

        return $result;
    } catch (Exception $e) {
        error_log('sendConferenceQuotationEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send event quotation email with optional PDF and WhatsApp message.
 */
function sendEventQuotationEmail(array $event, array $options = []): array
{
    $emailCtx = rh_email_context(['kind' => 'event_quotation'] + rh_email_ctx_account('event', $event['id'] ?? null, $event['reference_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_log_enabled, $email_from_email, $email_site_name;

    try {
        $recipientName = trim((string)($options['recipient_name'] ?? 'Guest'));
        $recipientEmail = trim((string)($options['recipient_email'] ?? ''));
        $recipientPhone = trim((string)($options['recipient_phone'] ?? ''));
        if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('A valid recipient email is required for event quotations.');
        }

        $siteName = $email_site_name ?: getSetting('site_name', 'Hotel');
        $currency = (string)getSetting('currency_symbol', 'MWK');
        $attendeeCount = max(1, (int)($options['attendee_count'] ?? 1));
        $validDays = max(1, (int)($options['valid_days'] ?? 7));
        $notes = trim((string)($options['quotation_notes'] ?? ''));
        $attachPdf = (bool)($options['attach_pdf'] ?? true);
        $sendWhatsapp = (bool)($options['send_whatsapp'] ?? true);
        $validUntil = (new DateTime())->modify('+' . $validDays . ' days');

        $quoteRef = trim((string)($options['quote_reference'] ?? ''));
        if ($quoteRef === '') {
            $eventId = (int)($event['id'] ?? 0);
            $quoteRef = 'EQ-' . strtoupper((string)$eventId) . '-' . strtoupper(substr(hash('crc32b', $recipientEmail), 0, 6));
        }

        $eventTitle = (string)($event['title'] ?? 'Event');
        $eventDate = !empty($event['event_date']) ? date('l, F j, Y', strtotime((string)$event['event_date'])) : 'To be confirmed';
        $startTime = !empty($event['start_time']) ? date('H:i', strtotime((string)$event['start_time'])) : '';
        $endTime = !empty($event['end_time']) ? date('H:i', strtotime((string)$event['end_time'])) : '';
        $eventTime = trim($startTime . ($endTime !== '' ? ' - ' . $endTime : ''));
        if ($eventTime === '') {
            $eventTime = 'To be confirmed';
        }
        $eventLocation = (string)($event['location'] ?? 'To be confirmed');
        if ($eventLocation === '') {
            $eventLocation = 'To be confirmed';
        }

        $unitPrice = (float)($event['ticket_price'] ?? 0);
        $totalAmount = $unitPrice * $attendeeCount;

        $subject = 'Event Quotation - ' . $siteName . ' [' . $quoteRef . ']';
        $htmlBody = '<h1 style="color:#8B7355;text-align:center;">Event Quotation</h1>'
            . '<p>Dear ' . htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8') . ',</p>'
            . '<p>Please find your event quotation details below.</p>'
            . '<p><strong>Quotation Ref:</strong> ' . htmlspecialchars($quoteRef, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Event:</strong> ' . htmlspecialchars($eventTitle, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Date:</strong> ' . htmlspecialchars($eventDate, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Time:</strong> ' . htmlspecialchars($eventTime, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Location:</strong> ' . htmlspecialchars($eventLocation, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<strong>Attendees:</strong> ' . $attendeeCount . '<br>'
            . '<strong>Total:</strong> ' . htmlspecialchars($currency, ENT_QUOTES, 'UTF-8') . number_format($totalAmount, 0) . '<br>'
            . '<strong>Valid Until:</strong> ' . $validUntil->format('F j, Y') . '</p>';

        if ($notes !== '') {
            $htmlBody .= '<p><strong>Notes:</strong><br>' . nl2br(htmlspecialchars($notes, ENT_QUOTES, 'UTF-8')) . '</p>';
        }

        $htmlBody .= '<p>To confirm this quotation, reply to this email'
            . str_replace(' or call ', ' or contact us at ', rh_email_or_call()) . '.</p>';

        if (function_exists('getBookingEmailTemplateConfig')) {
            $tplConfig = getBookingEmailTemplateConfig('event_quotation', []);
            if (!empty($tplConfig['subject']) && !empty($tplConfig['html_body'])) {
                $tagMap = [
                    '{{site_name}}' => htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'),
                    '{{recipient_name}}' => htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8'),
                    '{{quotation_reference}}' => htmlspecialchars($quoteRef, ENT_QUOTES, 'UTF-8'),
                    '{{quote_reference}}' => htmlspecialchars($quoteRef, ENT_QUOTES, 'UTF-8'),
                    '{{event_title}}' => htmlspecialchars($eventTitle, ENT_QUOTES, 'UTF-8'),
                    '{{event_date}}' => htmlspecialchars($eventDate, ENT_QUOTES, 'UTF-8'),
                    '{{event_time}}' => htmlspecialchars($eventTime, ENT_QUOTES, 'UTF-8'),
                    '{{event_location}}' => htmlspecialchars($eventLocation, ENT_QUOTES, 'UTF-8'),
                    '{{attendee_count}}' => (string)$attendeeCount,
                    '{{total_amount}}' => htmlspecialchars($currency, ENT_QUOTES, 'UTF-8') . number_format($totalAmount, 0),
                    '{{total_amount_formatted}}' => htmlspecialchars($currency, ENT_QUOTES, 'UTF-8') . number_format($totalAmount, 0),
                    '{{currency_symbol}}' => htmlspecialchars($currency, ENT_QUOTES, 'UTF-8'),
                    '{{valid_until}}' => $validUntil->format('F j, Y'),
                    '{{quotation_notes}}' => nl2br(htmlspecialchars($notes, ENT_QUOTES, 'UTF-8')),
                    '{{contact_phone}}' => htmlspecialchars((string)getSetting('phone_main', ''), ENT_QUOTES, 'UTF-8'),
                    '{{contact_email}}' => htmlspecialchars((string)($email_from_email ?: getSetting('email_main', '')), ENT_QUOTES, 'UTF-8'),
                    '{{logo_html}}' => rh_email_logo_html_tag($siteName),
                    '{{address}}' => htmlspecialchars((string)getSetting('hotel_address', getSetting('address', '')), ENT_QUOTES, 'UTF-8'),
                    '{{guest_email}}' => htmlspecialchars($recipientEmail, ENT_QUOTES, 'UTF-8'),
                    '{{payment_policy}}' => rh_email_payment_policy_html(),
                ];
                $subject = rh_email_subject_fill((string)$tplConfig['subject'], $tagMap); // plain text: no entities
                $htmlBody = strtr(rh_email_drop_empty_phone((string)$tplConfig['html_body'], (string)$tagMap['{{contact_phone}}']), $tagMap);
            }
        }

        $result = ['success' => false, 'message' => 'Unable to send quotation email.'];
        $pdfContent = null;
        if ($attachPdf) {
            if (!function_exists('generateEventQuotationPDF')) {
                require_once __DIR__ . '/../includes/quotation-pdf.php';
            }
            $pdfContent = generateEventQuotationPDF($event, [
                'name' => $recipientName,
                'email' => $recipientEmail,
                'phone' => $recipientPhone,
            ], [
                'attendee_count' => $attendeeCount,
                'valid_days' => $validDays,
                'quotation_notes' => $notes,
                'quote_reference' => $quoteRef,
            ]);
            $result = sendEmailWithBinaryAttachment(
                $recipientEmail,
                $recipientName,
                $subject,
                $htmlBody,
                $pdfContent,
                'Event-Quotation-' . $quoteRef . '.pdf',
                'application/pdf',
                '' // text part made from the HTML (rh_email_html_to_text)
            );
        } else {
            $result = sendEmail($recipientEmail, $recipientName, $subject, $htmlBody);
        }

        if (!empty($result['success']) && $email_log_enabled) {
            logEmail($recipientEmail, $recipientName, $subject, 'sent');
        }

        if (!empty($result['success'])) {
            rh_register_sent_quotation('event', (int)($event['id'] ?? 0), $quoteRef, (string)($event['title'] ?? ''), $recipientName, $recipientEmail, $eventTitle, $totalAmount, $validDays, $notes, $pdfContent);
        }

        if (!empty($result['success']) && $sendWhatsapp && empty($result['preview_url']) && function_exists('sendEventQuotationWhatsApp')) {
            $waResult = sendEventQuotationWhatsApp($event, [
                'name' => $recipientName,
                'phone' => $recipientPhone,
            ], [
                'attendee_count' => $attendeeCount,
                'valid_days' => $validDays,
                'quote_reference' => $quoteRef,
                'quotation_notes' => $notes,
            ]);
            $result['whatsapp'] = $waResult;
            if (!empty($waResult['success'])) {
                $result['message'] .= ' WhatsApp quotation sent.';
            } elseif (!in_array($waResult['message'] ?? '', ['No recipient phone', 'WhatsApp disabled'], true)) {
                $result['message'] .= ' WhatsApp not sent: ' . ($waResult['message'] ?? 'Unknown error');
            }
        }

        return $result;
    } catch (Exception $e) {
        error_log('sendEventQuotationEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send refund notification email to guest.
 *
 * @param array  $payment    Row from payments table (the refund row or original payment row).
 * @param string $refundRef  The refund payment_reference (e.g. REF-2026-000123).
 * @param float  $refundAmount The refund amount (total including VAT).
 * @param string $refundReason Human-readable refund reason.
 * @return array ['success' => bool, 'message' => string]
 */
function sendRefundNotificationEmail(array $payment, string $refundRef, float $refundAmount, string $refundReason = ''): array
{
    $emailCtx = rh_email_context(['kind' => 'refund'] + rh_email_ctx_account((string)($payment['booking_type'] ?? ''), $payment['booking_id'] ?? null, $payment['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_from_email, $email_site_name, $pdo;

    try {
        $currencySymbol = getSetting('currency_symbol', 'MWK');
        $bookingType    = (string)($payment['booking_type'] ?? '');

        // Resolve guest name and email depending on booking type
        $guestName  = '';
        $guestEmail = '';

        if ($bookingType === 'room') {
            $bStmt = $pdo->prepare("SELECT guest_name, guest_email FROM bookings WHERE id = ? LIMIT 1");
            $bStmt->execute([$payment['booking_id']]);
            $bRow = $bStmt->fetch(PDO::FETCH_ASSOC);
            $guestName  = $bRow['guest_name']  ?? '';
            $guestEmail = $bRow['guest_email'] ?? '';
            // Company pays later (fix 2026-11-13): a refund of COMPANY money is the company's news, never the guest's.
            // It goes to the company billing email; none = not sent, logged, and the caller tells staff.
            if (!function_exists('rh_billing_refund_recipient') && is_file(__DIR__ . '/../includes/billing-accounts.php')) {
                require_once __DIR__ . '/../includes/billing-accounts.php';
            }
            $rfCompany = function_exists('rh_billing_refund_recipient') ? rh_billing_refund_recipient($pdo, $payment) : null;
            if ($rfCompany !== null) {
                if ($rfCompany['to'] === '') {
                    if (!function_exists('rh_email_send_log_not_sent')) {
                        require_once __DIR__ . '/../includes/email-send-log.php';
                    }
                    rh_email_send_log_not_sent('refund', '', $rfCompany['name'], rh_email_ctx_account('room', $payment['booking_id'] ?? null, $payment['booking_reference'] ?? null),
                        'Refund of a company payment: ' . $rfCompany['note']);
                    if (function_exists('rh_log_event')) {
                        rh_log_event('payments', 'warning', 'Company refund notice not sent', ['booking_id' => $payment['booking_id'] ?? null, 'refund' => $refundRef,
                            'company' => $rfCompany['name'], 'reason' => $rfCompany['note']]);
                    }
                    return ['success' => false, 'message' => 'Refund notice not sent (the money went back to ' . $rfCompany['name'] . ', not the guest): '
                        . $rfCompany['note'] . '. Tell the company yourself, or add a billing email on Company accounts.'];
                }
                $guestName = $rfCompany['name'];
                $guestEmail = $rfCompany['to'];
            }
        } elseif ($bookingType === 'conference') {
            // Use the customer_name / customer_email if already joined, else re-query
            $guestName  = $payment['customer_name']  ?? '';
            $guestEmail = $payment['customer_email'] ?? '';
            if (empty($guestEmail)) {
                $cfCompanyField = 'company_name';
                $cfEmailField   = 'email';
                if (function_exists('finance_conference_fields')) {
                    $cfFields       = finance_conference_fields($pdo);
                    $cfCompanyField = $cfFields['company'] ?? $cfCompanyField;
                    $cfEmailField   = $cfFields['email']   ?? $cfEmailField;
                }
                $cfStmt = $pdo->prepare("SELECT {$cfCompanyField} AS cname, {$cfEmailField} AS cemail FROM conference_inquiries WHERE id = ? LIMIT 1");
                $cfStmt->execute([$payment['booking_id']]);
                $cfRow = $cfStmt->fetch(PDO::FETCH_ASSOC);
                $guestName  = $cfRow['cname']  ?? '';
                $guestEmail = $cfRow['cemail'] ?? '';
            }
        } elseif ($bookingType === 'restaurant') {
            $guestName  = $payment['customer_name']  ?? '';
            $guestEmail = $payment['customer_email'] ?? '';
            if (empty($guestEmail)) {
                try {
                    $soStmt = $pdo->prepare("SELECT customer_name, customer_email FROM stock_orders WHERE id = ? LIMIT 1");
                    $soStmt->execute([$payment['booking_id']]);
                    $soRow = $soStmt->fetch(PDO::FETCH_ASSOC);
                    $guestName  = $soRow['customer_name']  ?? '';
                    $guestEmail = $soRow['customer_email'] ?? '';
                } catch (\Throwable $soEx) {
                    error_log('sendRefundNotificationEmail restaurant lookup: ' . $soEx->getMessage());
                }
            }
        } elseif ($bookingType === 'gym' || $bookingType === 'event') {
            // Same lookup the receipt path uses for these account types.
            $guestName  = $payment['customer_name']  ?? '';
            $guestEmail = $payment['customer_email'] ?? '';
            if (empty($guestEmail) && !empty($payment['booking_id'])) {
                try {
                    $acctTbl = $bookingType === 'gym' ? 'gym_inquiries' : 'event_inquiries';
                    $acStmt = $pdo->prepare("SELECT name, email, reference_number FROM {$acctTbl} WHERE id = ? LIMIT 1");
                    $acStmt->execute([(int)$payment['booking_id']]);
                    $acRow = $acStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    $guestName  = $acRow['name']  ?? $guestName;
                    $guestEmail = $acRow['email'] ?? '';
                    if (empty($payment['booking_reference']) && !empty($acRow['reference_number'])) {
                        $payment['booking_reference'] = $acRow['reference_number'];
                    }
                } catch (\Throwable $acEx) {
                    error_log('sendRefundNotificationEmail ' . $bookingType . ' lookup: ' . $acEx->getMessage());
                }
            }
        }

        if (empty($guestEmail) || !filter_var($guestEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'No valid guest email found for refund notification'];
        }

        $reasonLabels = [
            'early_checkout'        => 'Early Check-Out',
            'late_checkout_charge'  => 'Late Check-Out Charge Reversal',
            'cancellation'          => 'Booking Cancellation',
            'service_issue'         => 'Service Issue',
            'overpayment'           => 'Overpayment',
            'other'                 => 'Other',
        ];
        $reasonDisplay = $reasonLabels[$refundReason] ?? ucwords(str_replace('_', ' ', $refundReason));
        $bookingRef    = (string)($payment['booking_reference'] ?? '');

        // Build the standard premium-shell variables (logo, site name, address,
        // contact details, currency) plus the refund-specific placeholders so the
        // editable DB template renders with the same UI/UX as every other email.
        $shellBooking = [
            'guest_name'        => $guestName,
            'guest_email'       => $guestEmail,
            'booking_reference' => $bookingRef,
        ];
        $vars = buildBookingEmailVariables($shellBooking, null, [
            'refund_reference'        => $refundRef,
            'refund_amount_formatted' => number_format($refundAmount, 2),
            'refund_reason_display'   => $reasonDisplay,
            'refund_date_formatted'   => date('F j, Y'),
            'booking_reference'       => $bookingRef !== '' ? $bookingRef : '—',
            'booking_type_label'      => ucfirst($bookingType),
        ]);

        // Preferred path: render the admin-editable template from the DB.
        $dbTemplate = renderBookingEmailTemplate('refund_notification', $vars);
        if ($dbTemplate) {
            return sendEmail(
                $guestEmail,
                $guestName,
                $dbTemplate['subject'],
                $dbTemplate['html_body'],
                $dbTemplate['text_body'] ?? ''
            );
        }

        // Fallback: premium-wrapped HTML built in code (same shell as the template)
        // used only when the DB template is missing or deactivated.
        $siteName = htmlspecialchars($email_site_name);
        $summaryRows = [
            ['Refund Reference',  htmlspecialchars($refundRef)],
            ['Booking Reference', $bookingRef !== '' ? htmlspecialchars($bookingRef) : '—'],
            ['Reason',            htmlspecialchars($reasonDisplay)],
            ['Date Issued',       date('F j, Y')],
            ['Refund Amount',     htmlspecialchars($currencySymbol) . ' ' . number_format($refundAmount, 2), true],
        ];
        $innerHtml = hotel_premium_email_body(
            htmlspecialchars($guestName),
            '<p style="margin:0 0 16px;">We are writing to confirm that a refund has been issued on your account with <strong>' . $siteName . '</strong>.</p>'
                . '<p style="margin:0 0 16px;">The refund will be processed through your original payment method. Please allow 3&ndash;5 business days for the funds to appear in your account.</p>'
                . '<p style="margin:0;">If you have any questions about this refund, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '" style="color:#524b3f;">' . htmlspecialchars($email_from_email) . '</a>.</p>'
        )
            . hotel_premium_email_summary_rows('Refund Details', $summaryRows);
        $shellHtml = hotel_premium_email_html(
            'A refund of ' . htmlspecialchars($currencySymbol) . ' ' . number_format($refundAmount, 2) . ' has been issued — ' . htmlspecialchars($refundRef),
            $innerHtml,
            '{{guest_email}}'
        );
        // Resolve the {{...}} placeholders left in the shell (logo, site name, address, etc.)
        $replace = [];
        foreach ($vars as $k => $v) {
            $replace['{{' . $k . '}}'] = (string)$v;
        }
        $shellHtml = strtr($shellHtml, $replace);

        return sendEmail(
            $guestEmail,
            $guestName,
            'Refund Issued — ' . $email_site_name . ($bookingRef !== '' ? ' [' . $bookingRef . ']' : ''),
            $shellHtml
        );
    } catch (Exception $e) {
        error_log('sendRefundNotificationEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Send review acknowledgement email to the reviewer.
 *
 * @param string $guestName  Reviewer's name.
 * @param string $guestEmail Reviewer's email.
 * @param string $reviewTitle The title of the review submitted.
 * @param int    $rating     Overall star rating (1–5).
 * @return array ['success' => bool, 'message' => string]
 */
function sendAdminWelcomeEmail(string $fullName, string $email, string $username, string $tempPassword, string $role): array
{
    $emailCtx = rh_email_context(['kind' => 'staff_welcome']); // System Logs > Emails sent: what this email is about
    global $email_site_name, $email_site_url;

    try {
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'No valid staff email provided'];
        }

        $siteName  = htmlspecialchars($email_site_name);
        $adminUrl  = rtrim((string)$email_site_url, '/') . '/admin/';
        $name      = htmlspecialchars($fullName);
        $uname     = htmlspecialchars($username);
        $roleLabel = htmlspecialchars(ucfirst($role));
        $pass      = htmlspecialchars($tempPassword);

        $htmlBody = '
        <h1 style="color:#8B7355;text-align:center;">Welcome to ' . $siteName . '</h1>
        <p>Dear ' . $name . ',</p>
        <p>Your staff account has been created. You can log in to the admin panel using the credentials below.</p>

        <div style="background:#FAF6F0;border:2px solid #C8A45A;padding:20px;margin:20px 0;border-radius:10px;">
            <h2 style="color:#8B7355;margin-top:0;text-align:left;">Your Login Details</h2>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;">
                <tr>
                    <td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:40%;vertical-align:top;border-bottom:1px solid #e8e0d4;">Username:</td>
                    <td style="padding:10px 0 10px 6px;color:#333;border-bottom:1px solid #e8e0d4;">' . $uname . '</td>
                </tr>
                <tr>
                    <td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:40%;vertical-align:top;border-bottom:1px solid #e8e0d4;">Password:</td>
                    <td style="padding:10px 0 10px 6px;color:#333;border-bottom:1px solid #e8e0d4;font-family:monospace;">' . $pass . '</td>
                </tr>
                <tr>
                    <td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:40%;vertical-align:top;">Role:</td>
                    <td style="padding:10px 0 10px 6px;color:#333;">' . $roleLabel . '</td>
                </tr>
            </table>
        </div>

        <div style="background:#FDF6EC;padding:15px;border-left:4px solid #C8A45A;border-radius:5px;margin:20px 0;">
            <p style="color:#5C4A32;margin:0;font-size:13px;">
                <strong>Security reminder:</strong> Please change your password after your first login.
            </p>
        </div>

        <p style="text-align:center;margin:28px 0;">
            <a href="' . htmlspecialchars($adminUrl) . '" style="display:inline-block;background:#8B7355;color:#fff;padding:14px 32px;text-decoration:none;border-radius:4px;font-size:15px;letter-spacing:0.04em;">
                Go to Admin Panel &rarr;
            </a>
        </p>

        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; ' . $siteName . '
        </p>';

        return sendEmail($email, $fullName, 'Welcome to ' . $email_site_name . ' — Your Account is Ready', $htmlBody);
    } catch (Exception $e) {
        error_log('sendAdminWelcomeEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

function sendReviewAcknowledgementEmail(string $guestName, string $guestEmail, string $reviewTitle, int $rating = 0): array
{
    $emailCtx = rh_email_context(['kind' => 'review_ack']); // System Logs > Emails sent: what this email is about
    global $email_from_email, $email_site_name;

    try {
        if (empty($guestEmail) || !filter_var($guestEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'No valid reviewer email provided'];
        }

        $siteName = htmlspecialchars($email_site_name);
        $stars    = $rating > 0 ? str_repeat('&#9733;', min(5, $rating)) . str_repeat('&#9734;', max(0, 5 - $rating)) : '';

        $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Thank You for Your Review!</h1>
        <p>Dear ' . htmlspecialchars($guestName) . ',</p>
        <p>Thank you for taking the time to share your experience at <strong>' . $siteName . '</strong>. Your feedback is greatly appreciated and helps us continue to improve our services.</p>

        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0; text-align:left;">Review Received</h2>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;">
                <tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">Review Title:</td>
                    <td style="padding:10px 0 10px 6px;color:#333;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($reviewTitle) . '</td></tr>
            </table>
            ' . ($stars !== '' ? '
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;">
                <tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">Your Rating:</td>
                    <td style="padding:10px 0 10px 6px;color:#C8A45A;font-size:20px;text-align:left;vertical-align:top;font-family:\'Segoe UI\',Tahoma,Verdana,sans-serif;">' . $stars . '</td></tr>
            </table>' : '') . '
        </div>

        <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
            <p style="color: #5C4A32; margin: 0;">
                Your review is currently being reviewed by our team and will be published on our website shortly. We value honest guest feedback as it helps us deliver the best possible experience.
            </p>
        </div>

        <p>We hope to welcome you back to ' . $siteName . ' again soon!</p>
        <p>If you have any questions, please contact us at <a href="mailto:' . htmlspecialchars($email_from_email) . '">' . htmlspecialchars($email_from_email) . '</a>.</p>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; ' . $siteName . '
        </p>';

        return sendEmail(
            $guestEmail,
            $guestName,
            'Thank You for Your Review - ' . $siteName,
            $htmlBody
        );
    } catch (Exception $e) {
        error_log('sendReviewAcknowledgementEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Email a reviewer the hotel's reply to their review.
 *
 * Body is a fragment like every other template here — sendEmail() wraps it in the
 * branded layout. (The old inline version in admin/api/review-responses.php built a
 * whole <html> document, which ended up nested inside the wrapper.)
 */
function sendReviewResponseEmail(string $guestName, string $guestEmail, string $reviewTitle, string $reviewComment, string $responseText): array
{
    $emailCtx = rh_email_context(['kind' => 'review_reply']); // System Logs > Emails sent: what this email is about
    global $email_site_name, $email_site_url;

    try {
        if (empty($guestEmail) || !filter_var($guestEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'No valid reviewer email provided'];
        }

        $siteName = htmlspecialchars((string)$email_site_name);
        $siteUrl  = (string)($email_site_url ?? '');
        $excerpt  = mb_strimwidth(trim($reviewComment), 0, 240, '…', 'UTF-8');

        $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">We Replied to Your Review</h1>
        <p>Dear ' . htmlspecialchars($guestName) . ',</p>
        <p>Thank you for taking the time to share your experience at <strong>' . $siteName . '</strong>. Our team has read your feedback and replied below.</p>

        <div style="background: #FAF6F0; border-left: 4px solid #C8A45A; padding: 16px 20px; margin: 20px 0; border-radius: 6px;">
            <p style="margin:0 0 6px;font-weight:bold;color:#1A1A1A;">Your review: ' . htmlspecialchars($reviewTitle) . '</p>
            <p style="margin:0;color:#555;font-style:italic;">' . nl2br(htmlspecialchars($excerpt)) . '</p>
        </div>

        <div style="background: #FDF6EC; border-left: 4px solid #8B7355; padding: 16px 20px; margin: 20px 0; border-radius: 6px;">
            <p style="margin:0 0 6px;font-weight:bold;color:#5C4A32;">Our reply</p>
            <p style="margin:0;color:#333;">' . nl2br(htmlspecialchars($responseText)) . '</p>
        </div>

        <p>We hope to welcome you to ' . $siteName . ' again soon.</p>' .
        ($siteUrl !== '' ? '
        <p style="text-align:center;margin:26px 0;">
            <a href="' . htmlspecialchars($siteUrl) . '" style="background: #8B7355; color: #ffffff; padding: 12px 28px; border-radius: 6px; text-decoration: none; font-weight: bold; display: inline-block;">Visit Our Website</a>
        </p>' : '') . '
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">
            Warm regards &mdash; ' . $siteName . '
        </p>';

        $textBody = 'Dear ' . $guestName . ",\n\n"
            . 'Thank you for your review "' . $reviewTitle . '" at ' . $email_site_name . ".\n\n"
            . "Our reply:\n" . $responseText . "\n\n"
            . ($siteUrl !== '' ? 'Visit us: ' . $siteUrl . "\n" : '');

        return sendEmail(
            $guestEmail,
            $guestName,
            'We replied to your review - ' . $email_site_name,
            $htmlBody,
            $textBody
        );
    } catch (Exception $e) {
        error_log('sendReviewResponseEmail Error: ' . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Email a gym member their digital membership card: a CODE 128 barcode of
 * their member number (the payload the Gym Check-In scanner reads), shown
 * inline (CID) and attached as a PNG for saving to a phone.
 *
 * Non-blocking by design — callers treat a failure as "member saved, email
 * failed" and never roll back the enrolment.
 */

/**
 * Fine-print data-collection & privacy notice appended to gym member emails.
 * We log check-in/check-out times, so members are told plainly that this
 * usage data is collected to improve their gym experience.
 */
if (!function_exists('rh_gym_data_notice')) {
    function rh_gym_data_notice(): string
    {
        $siteName = function_exists('getSetting') ? (string)getSetting('site_name', 'Hotel') : 'the gym';
        return '<p style="margin:22px 0 0;padding-top:14px;border-top:1px solid #eee;font-size:11px;line-height:1.6;color:#999;text-align:center;">'
            . 'Privacy note: when you check in and out we record your visit times and attendance. '
            . htmlspecialchars($siteName) . ' uses this data only to improve your gym experience &mdash; understanding peak hours, '
            . 'tailoring facilities and services, and keeping your membership up to date. We do not sell your personal data. '
            . 'Contact us any time to ask about the information we hold.'
            . '</p>';
    }
}

function sendGymMemberCardEmail(array $member): array
{
    $emailCtx = rh_email_context(['kind' => 'gym_member_card'] + rh_email_ctx_account('gym_member', $member['id'] ?? null, $member['member_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_from_name, $email_from_email, $email_site_name, $email_admin_email, $email_bcc_admin;
    global $smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_secure, $smtp_timeout, $smtp_debug;
    global $development_mode, $email_preview_enabled;

    try {
        $toEmail = trim((string)($member['email'] ?? ''));
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Member has no valid email address.'];
        }
        $memberNumber = trim((string)($member['member_number'] ?? ''));
        if ($memberNumber === '') {
            return ['success' => false, 'message' => 'Member number missing.'];
        }
        $name     = (string)($member['full_name'] ?? 'Member');
        $siteName = $email_site_name ?: getSetting('site_name', 'Hotel');

        // Barcode: CODE 128 symbology — same the check-in scanner reads.
        // PNG (GD/Imagick) is the primary format: a CID-embedded <img> is the
        // only barcode rendering that displays in ALL email clients, and the
        // same bytes are attached so members can save the card to their phone.
        // Gmail/Outlook/Yahoo strip inline <svg>, so SVG is never inlined —
        // when no image library exists we render the bars as an HTML table
        // (client-safe) and attach the SVG file as the saveable copy.
        $barcodePng  = '';
        $barcodeSvg  = '';
        $barcodeBars = [];
        try {
            if (!class_exists('TCPDFBarcode')) {
                foreach ([
                    __DIR__ . '/../vendor/tecnickcom/tcpdf/tcpdf_barcodes_1d.php',
                    __DIR__ . '/../TCPDF/tcpdf_barcodes_1d.php',
                ] as $bcPath) {
                    if (is_file($bcPath)) {
                        require_once $bcPath;
                        break;
                    }
                }
            }
            if (class_exists('TCPDFBarcode')) {
                $bc = new TCPDFBarcode($memberNumber, 'C128');

                // PNG — needs GD or Imagick; returns false (not an exception) without them
                $pngData = $bc->getBarcodePngData(3, 80, [0, 0, 0]);
                if (is_object($pngData) && method_exists($pngData, 'getImageBlob')) {
                    $pngData = $pngData->getImageBlob(); // Imagick branch returns an object
                }
                if (is_string($pngData) && $pngData !== '') {
                    $barcodePng = $pngData;
                } else {
                    // No image library: SVG attachment + HTML-bars inline fallback
                    $barcodeSvg = trim((string)$bc->getBarcodeSVGcode(3, 80, 'black'));
                    if (stripos($barcodeSvg, '<svg') === false) {
                        $barcodeSvg = ''; // defensive: treat garbage as empty
                    }
                    $bcArr = $bc->getBarcodeArray();
                    if (!empty($bcArr['bcode'])) {
                        $barcodeBars = $bcArr['bcode'];
                    }
                    error_log('sendGymMemberCardEmail: no GD/Imagick — using HTML bars + SVG attachment for ' . $memberNumber);
                }
            } else {
                error_log('sendGymMemberCardEmail: TCPDFBarcode not found — upload vendor/ (composer install) or a TCPDF/ folder with tcpdf_barcodes_1d.php');
            }
        } catch (Throwable $bcEx) {
            error_log('sendGymMemberCardEmail barcode generation failed: ' . $bcEx->getMessage());
        }

        $expiryLine = !empty($member['expiry_date'])
            ? date('F j, Y', strtotime((string)$member['expiry_date']))
            : 'No expiry set';

        // Inline barcode block — PNG CID first (renders in every client),
        // HTML-bars table when no image library, then text-only member number.
        if ($barcodePng !== '') {
            $barcodeBlock = '<div style="background:#ffffff;border:2px dashed #C8A45A;border-radius:10px;padding:22px;text-align:center;margin:20px 0;">'
                . '<img src="cid:gymmembercard" alt="Member barcode ' . htmlspecialchars($memberNumber) . '" style="max-width:100%;height:auto;">'
                . '<div style="font-size:20px;font-weight:bold;letter-spacing:3px;color:#1A1A1A;margin-top:10px;">' . htmlspecialchars($memberNumber) . '</div>'
                . '</div>';
        } elseif (!empty($barcodeBars)) {
            // One table cell per CODE 128 bar/space — survives Gmail/Outlook,
            // which strip <svg>, and scans from the screen.
            $barsHtml = '';
            foreach ($barcodeBars as $bar) {
                $bw  = max(1, (int)round((float)($bar['w'] ?? 1) * 2));
                $col = !empty($bar['t']) ? '#000000' : '#ffffff';
                $barsHtml .= '<td width="' . $bw . '" style="padding:0;width:' . $bw . 'px;height:80px;background-color:' . $col . ';line-height:0;font-size:0;">&nbsp;</td>';
            }
            $barcodeBlock = '<div style="background:#ffffff;border:2px dashed #C8A45A;border-radius:10px;padding:22px;text-align:center;margin:20px 0;">'
                . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="border-collapse:collapse;margin:0 auto;background:#ffffff;"><tr>' . $barsHtml . '</tr></table>'
                . '<div style="font-size:20px;font-weight:bold;letter-spacing:3px;color:#1A1A1A;margin-top:10px;">' . htmlspecialchars($memberNumber) . '</div>'
                . '</div>';
        } else {
            $barcodeBlock = '<div style="background:#ffffff;border:2px dashed #C8A45A;border-radius:10px;padding:22px;text-align:center;margin:20px 0;">'
                . '<div style="font-size:26px;font-weight:bold;letter-spacing:4px;color:#1A1A1A;">' . htmlspecialchars($memberNumber) . '</div>'
                . '</div>';
        }

        $htmlBody = '
            <h1 style="color: #8B7355; text-align: center;">Your Membership Card</h1>
            <p>Dear ' . htmlspecialchars($name) . ',</p>
            <p>Welcome to <strong>' . htmlspecialchars($siteName) . '</strong>! Your membership is set up &mdash; this email is your digital membership card.</p>
            ' . $barcodeBlock . '
            <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
                <h2 style="color: #8B7355; margin-top: 0;text-align:left;">Membership Details</h2>
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;border-bottom:1px solid #e8e0d4;">Member Number:</td><td style="padding:10px 0 10px 6px;color:#8B7355;font-weight:bold;font-size:18px;text-align:left;vertical-align:top;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($memberNumber) . '</td></tr></table>
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;border-bottom:1px solid #e8e0d4;">Package:</td><td style="padding:10px 0 10px 6px;color:#333;text-align:left;vertical-align:top;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars((string)($member['membership_type'] ?? '') !== '' ? (string)$member['membership_type'] : 'N/A') . '</td></tr></table>
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;">Valid Until:</td><td style="padding:10px 0 10px 6px;color:#333;text-align:left;vertical-align:top;">' . htmlspecialchars($expiryLine) . '</td></tr></table>
            </div>
            <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
                <p style="color: #155724; margin: 0;">
                    <strong>How to use it:</strong> present this barcode (on your phone or printed) at reception when you arrive &mdash; we scan it to check you in, and again on your way out. The attached image can be saved to your phone for quick access.
                </p>
            </div>
            <p>If you have any questions, contact us at <a href="mailto:' . htmlspecialchars((string)$email_from_email) . '">' . htmlspecialchars((string)$email_from_email) . '</a>' . (getSetting('phone_main') ? ' or call ' . htmlspecialchars((string)getSetting('phone_main')) : '') . '.</p>
            <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">See you at the gym!</p>'
            . rh_gym_data_notice();

        $subject = 'Your Membership Card - ' . $siteName . ' [' . $memberNumber . ']';
        $altBody = 'Your ' . $siteName . ' member number is ' . $memberNumber . '. Present it at reception to check in. Valid until: ' . $expiryLine . '.';

        if ($development_mode && (empty($smtp_password) || $email_preview_enabled)) {
            return createEmailPreview($toEmail, $name, $subject, $htmlBody, $altBody);
        }

        $mail = new PHPMailer(true);
        $smtpSec = strtolower(trim((string)$smtp_secure));
        if ($smtpSec === '' && (int)$smtp_port === 587) {
            $smtpSec = 'tls';
        } elseif ($smtpSec === '' && (int)$smtp_port === 465) {
            $smtpSec = 'ssl';
        }

        $mail->isSMTP();
        $mail->Host = $smtp_host;
        $mail->SMTPAuth = true;
        $mail->Username = $smtp_username;
        $mail->Password = $smtp_password;
        if ($smtpSec !== '') {
            $mail->SMTPSecure = $smtpSec;
        }
        $mail->Port = $smtp_port;
        $mail->Timeout = $smtp_timeout;
        if ($smtp_debug > 0) {
            $mail->SMTPDebug = $smtp_debug;
        }

        $fromName = $email_from_name ?: $siteName;
        rh_mail_apply_identity($mail, (string)$smtp_username, (string)$fromName);
        $mail->addAddress($toEmail, $name);
        rh_mail_add_staff_bcc($mail, (string)$toEmail, (bool)$email_bcc_admin);

        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_BASE64;
        $mail->isHTML(true);
        $mail->Subject = $subject;
        if ($barcodePng !== '') {
            $mail->addStringEmbeddedImage($barcodePng, 'gymmembercard', 'member-card-' . $memberNumber . '.png', 'base64', 'image/png');
            $mail->addStringAttachment($barcodePng, 'member-card-' . $memberNumber . '.png', 'base64', 'image/png');
        } elseif ($barcodeSvg !== '') {
            // No PNG possible on this host — attach the SVG so the card is still saveable
            $mail->addStringAttachment($barcodeSvg, 'member-card-' . $memberNumber . '.svg', 'base64', 'image/svg+xml');
        }
        $mail->Body = hotel_embed_logo_cid($mail, wrapEmailTemplate($htmlBody, $subject));
        $mail->AltBody = $altBody;
        rh_test_platform_mail_apply($mail); // test platform: only the test recipient
        $mail->send();
        rh_email_send_log_mail('sent', $mail, $subject, '', (string)$toEmail, (string)$name);

        return ['success' => true, 'message' => 'Membership card emailed to ' . $toEmail . '.'];
    } catch (Exception $e) {
        error_log('sendGymMemberCardEmail Error: ' . $e->getMessage());
        rh_email_send_log_mail('failed', $mail ?? null, (string)($subject ?? ''), $e->getMessage(), (string)($toEmail ?? ''), (string)($name ?? ''));
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Upcoming-class reminder for an enrolled gym member.
 *
 * Sent from the Gym Classes page ("Send reminder") to everyone enrolled in a
 * class. Warm, non-transactional: the class name, when it runs, the level, and
 * a short description, plus the member's number so they can check in on arrival.
 *
 * @param array $member  member_number, full_name, email
 * @param array $class   title, day_label, time_label, level_label, description
 */
function sendGymClassReminderEmail(array $member, array $class): array
{
    $emailCtx = rh_email_context(['kind' => 'gym_class_reminder'] + rh_email_ctx_account('gym_member', $member['id'] ?? null, $member['member_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_site_name, $email_from_email;

    $toEmail = trim((string)($member['email'] ?? ''));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'message' => 'Member has no valid email address.'];
    }
    $name     = (string)($member['full_name'] ?? 'Member');
    $siteName = $email_site_name ?: getSetting('site_name', 'Hotel');

    $title   = (string)($class['title'] ?? 'your class');
    $day     = trim((string)($class['day_label'] ?? ''));
    $time    = trim((string)($class['time_label'] ?? ''));
    $level   = trim((string)($class['level_label'] ?? ''));
    $desc    = trim((string)($class['description'] ?? ''));
    $memberNo = trim((string)($member['member_number'] ?? ''));

    $when = trim($day . ($day && $time ? ' · ' : '') . $time);

    $detailRow = static function (string $label, string $value): string {
        if ($value === '') { return ''; }
        return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr>'
            . '<td style="padding:9px 10px 9px 0;font-weight:bold;color:#1A1A1A;width:40%;vertical-align:top;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($label) . '</td>'
            . '<td style="padding:9px 0 9px 6px;color:#333;text-align:left;vertical-align:top;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($value) . '</td>'
            . '</tr></table>';
    };

    $htmlBody = '
        <h1 style="color:#8B7355;text-align:center;">Class Reminder</h1>
        <p>Dear ' . htmlspecialchars($name) . ',</p>
        <p>This is a friendly reminder that you are enrolled in <strong>' . htmlspecialchars($title) . '</strong> at <strong>' . htmlspecialchars($siteName) . '</strong>.'
        . ($desc !== '' ? ' ' . htmlspecialchars($desc) : '') . '</p>
        <div style="background:#FAF6F0;border:2px solid #C8A45A;padding:20px;margin:20px 0;border-radius:10px;">
            <h2 style="color:#8B7355;margin-top:0;text-align:left;">' . htmlspecialchars($title) . '</h2>'
            . $detailRow('When:', $when)
            . $detailRow('Level:', $level)
            . ($memberNo !== '' ? $detailRow('Your Member #:', $memberNo) : '')
            . '</div>
        <div style="background:#d4edda;padding:15px;border-left:4px solid #28a745;border-radius:5px;margin:20px 0;">
            <p style="color:#155724;margin:0;">Please arrive a few minutes early and bring your membership barcode so we can check you in. See you there!</p>
        </div>
        <p>Questions? Contact us at <a href="mailto:' . htmlspecialchars((string)$email_from_email) . '">' . htmlspecialchars((string)$email_from_email) . '</a>'
        . (getSetting('phone_main') ? ' or call ' . htmlspecialchars((string)getSetting('phone_main')) : '') . '.</p>'
        . rh_gym_data_notice();

    $subject = 'Reminder: ' . $title . ($when !== '' ? ' — ' . $when : '') . ' · ' . $siteName;
    $altBody = 'Reminder: you are enrolled in ' . $title . ($when !== '' ? ' (' . $when . ')' : '') . ' at ' . $siteName . '.'
        . ($memberNo !== '' ? ' Your member number is ' . $memberNo . '.' : '');

    return sendEmail($toEmail, $name, $subject, wrapEmailTemplate($htmlBody, $subject), $altBody);
}

/**
 * OTP email for the self-service password change (admin/change-password.php).
 * Plain sendEmail() — the OTP is short-lived (10 min) and session-bound.
 */
function sendPasswordChangeOtpEmail(string $toEmail, string $name, string $otp): array
{
    $emailCtx = rh_email_context(['kind' => 'password_code']); // System Logs > Emails sent: what this email is about
    global $email_site_name;
    $siteName = $email_site_name ?: getSetting('site_name', 'Hotel');

    $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Password Change Verification</h1>
        <p>Dear ' . htmlspecialchars($name) . ',</p>
        <p>You requested a password change on your <strong>' . htmlspecialchars($siteName) . '</strong> staff account. Enter this code to confirm it:</p>
        <div style="background:#FAF6F0;border:2px solid #C8A45A;border-radius:10px;padding:24px;text-align:center;margin:22px 0;">
            <div style="font-size:34px;font-weight:bold;letter-spacing:10px;color:#1A1A1A;">' . htmlspecialchars($otp) . '</div>
            <div style="font-size:12px;color:#8a7f73;margin-top:8px;">Valid for 10 minutes</div>
        </div>
        <div style="background:#fff3cd;padding:14px;border-left:4px solid #ffc107;border-radius:5px;margin:20px 0;">
            <p style="color:#856404;margin:0;font-size:14px;"><strong>Didn\'t request this?</strong> Ignore this email — your password stays unchanged — and tell your administrator.</p>
        </div>';

    return sendEmail($toEmail, $name, 'Your verification code: ' . $otp . ' — ' . $siteName, wrapEmailTemplate($htmlBody, 'Password Change Verification'), 'Your ' . $siteName . ' password change verification code is ' . $otp . ' (valid 10 minutes).');
}

/**
 * Membership renewal reminder — warm nudge sent N days before expiry by the
 * gym reminder engine (admin/includes/gym-reminders-lib.php). Deliberately
 * NOT invoice-like: it's a "we'd love to keep seeing you" note with the
 * renewal details and a contact CTA.
 */
function sendGymRenewalReminderEmail(array $member, int $daysLeft): array
{
    $emailCtx = rh_email_context(['kind' => 'gym_renewal_reminder'] + rh_email_ctx_account('gym_member', $member['id'] ?? null, $member['member_number'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_site_name, $email_from_email;

    $toEmail = trim((string)($member['email'] ?? ''));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'message' => 'Member has no valid email address.'];
    }
    $name       = (string)($member['full_name'] ?? 'Member');
    $siteName   = $email_site_name ?: getSetting('site_name', 'Hotel');
    $package    = trim((string)($member['membership_type'] ?? ''));
    $expiryDate = !empty($member['expiry_date']) ? date('l, F j, Y', strtotime((string)$member['expiry_date'])) : '';
    $fee        = isset($member['monthly_fee']) && $member['monthly_fee'] !== null && (float)$member['monthly_fee'] > 0
        ? trim((string)getSetting('currency_symbol', 'MWK')) . ' ' . number_format((float)$member['monthly_fee'], 2)
        : '';
    $phone      = (string)getSetting('phone_main', '');

    $daysWord = $daysLeft === 0 ? 'today' : ($daysLeft === 1 ? 'tomorrow' : 'in ' . $daysLeft . ' days');

    $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Your Membership Renews Soon</h1>
        <p>Hi ' . htmlspecialchars($name) . ',</p>
        <p>Just a friendly heads-up — your <strong>' . htmlspecialchars($siteName) . '</strong> membership expires <strong>' . htmlspecialchars($daysWord) . '</strong>. We\'d love to keep seeing you, so renew any time before then and your training won\'t miss a beat.</p>
        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;text-align:left;">Renewal Details</h2>'
            . ($package !== '' ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;border-bottom:1px solid #e8e0d4;">Package:</td><td style="padding:10px 0 10px 6px;color:#333;text-align:left;vertical-align:top;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($package) . '</td></tr></table>' : '')
            . ($expiryDate !== '' ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;border-bottom:1px solid #e8e0d4;">Expires:</td><td style="padding:10px 0 10px 6px;color:#8B7355;font-weight:bold;text-align:left;vertical-align:top;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($expiryDate) . '</td></tr></table>' : '')
            . ($fee !== '' ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;">Monthly fee:</td><td style="padding:10px 0 10px 6px;color:#333;text-align:left;vertical-align:top;">' . htmlspecialchars($fee) . '</td></tr></table>' : '') . '
        </div>
        <div style="background: #d4edda; padding: 15px; border-left: 4px solid #28a745; border-radius: 5px; margin: 20px 0;">
            <p style="color: #155724; margin: 0;">
                <strong>Renewing is easy:</strong> speak to us at reception on your next visit'
                . ($phone !== '' ? ', call ' . htmlspecialchars($phone) : '')
                . (!empty($email_from_email) ? ', or reply to this email' : '') . ' and we\'ll sort it in a minute.
            </p>
        </div>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">Keep the momentum going — see you at the gym!</p>'
        . rh_gym_data_notice();

    $subject = 'Your membership expires ' . $daysWord . ' — ' . $siteName;
    $altBody = 'Hi ' . $name . ', your ' . $siteName . ' membership'
        . ($package !== '' ? ' (' . $package . ')' : '')
        . ' expires ' . $daysWord
        . ($expiryDate !== '' ? ' on ' . $expiryDate : '')
        . '. Renew at reception' . ($phone !== '' ? ' or call ' . $phone : '') . '.';

    return sendEmail($toEmail, $name, $subject, wrapEmailTemplate($htmlBody, 'Membership Renewal Reminder'), $altBody);
}

/**
 * Pre-arrival reminder — warm nudge sent N days before check-in by the guest
 * lifecycle engine (admin/includes/guest-lifecycle-lib.php).
 *
 * @param array $booking Row from the bookings table (id, booking_reference,
 *                        room_id, guest_name, guest_email, check_in_date,
 *                        check_out_date, status).
 */
function sendPreArrivalReminderEmail(array $booking): array
{
    $emailCtx = rh_email_context(['kind' => 'pre_arrival'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $pdo, $email_site_name;

    $toEmail = trim((string)($booking['guest_email'] ?? ''));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'message' => 'Booking has no valid guest email address.'];
    }

    $name = (string)($booking['guest_name'] ?? 'Guest');
    $siteName = $email_site_name ?: getSetting('site_name', 'Hotel');
    $reference = (string)($booking['booking_reference'] ?? '');

    $roomName = '';
    if (!empty($booking['room_id'])) {
        try {
            $stmt = $pdo->prepare("SELECT name FROM rooms WHERE id = ?");
            $stmt->execute([$booking['room_id']]);
            $room = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($room) {
                $roomName = (string)$room['name'];
            }
        } catch (Throwable $e) {
            error_log('sendPreArrivalReminderEmail room lookup: ' . $e->getMessage());
        }
    }

    $checkInDate = !empty($booking['check_in_date']) ? date('l, F j, Y', strtotime((string)$booking['check_in_date'])) : '';
    $checkInTime = trim((string)getSetting('check_in_time', '2:00 PM'));

    $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">Your Stay Is Coming Up</h1>
        <p>Dear ' . htmlspecialchars($name) . ',</p>
        <p>We look forward to welcoming you to <strong>' . htmlspecialchars($siteName) . '</strong> soon! Here is a quick reminder of your upcoming stay.</p>
        <div style="background: #FAF6F0; border: 2px solid #C8A45A; padding: 20px; margin: 20px 0; border-radius: 10px;">
            <h2 style="color: #8B7355; margin-top: 0;text-align:left;">Booking Details</h2>'
            . ($reference !== '' ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;border-bottom:1px solid #e8e0d4;">Booking Reference:</td><td style="padding:10px 0 10px 6px;color:#8B7355;font-weight:bold;font-size:18px;text-align:left;vertical-align:top;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($reference) . '</td></tr></table>' : '')
            . ($roomName !== '' ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;border-bottom:1px solid #e8e0d4;">Room:</td><td style="padding:10px 0 10px 6px;color:#333;text-align:left;vertical-align:top;border-bottom:1px solid #e8e0d4;">' . htmlspecialchars($roomName) . '</td></tr></table>' : '')
            . ($checkInDate !== '' ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0;"><tr><td style="padding:10px 10px 10px 0;font-weight:bold;color:#1A1A1A;width:44%;vertical-align:top;">Check-in Date:</td><td style="padding:10px 0 10px 6px;color:#333;text-align:left;vertical-align:top;">' . htmlspecialchars($checkInDate) . '</td></tr></table>' : '') . '
        </div>
        ' . rh_email_group_rooms_html($booking, false) . '
        <div style="background: #FDF6EC; padding: 15px; border-left: 4px solid #8B7355; border-radius: 5px; margin: 20px 0;">
            <p style="color: #5C4A32; margin: 0;">
                Check-in is available from' . ($checkInTime !== '' ? ' <strong>' . htmlspecialchars($checkInTime) . '</strong>' : ' the afternoon') . '. If your plans have changed or you have any special requests, just reply to this email and we will be happy to help.
            </p>
        </div>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">We look forward to welcoming you!</p>';

    $subject = 'We look forward to welcoming you — ' . $siteName;
    $altBody = 'Dear ' . $name . ', this is a reminder that your stay at ' . $siteName
        . ($reference !== '' ? ' (booking ' . $reference . ')' : '')
        . ($checkInDate !== '' ? ' begins ' . $checkInDate : ' begins soon')
        . '. We look forward to welcoming you.';
    $grlText = (!empty($booking['id']) && $pdo instanceof PDO) ? rh_grl_block($pdo, (int)$booking['id'])['text'] : '';
    if ($grlText !== '') {
        $altBody .= "\n\n" . $grlText; // a group: every room with its own dates
    }

    return sendEmail($toEmail, $name, $subject, wrapEmailTemplate($htmlBody, 'Your Stay Is Coming Up'), $altBody);
}

/**
 * Post-stay review request — thank-you note sent N days after check-out by
 * the guest lifecycle engine (admin/includes/guest-lifecycle-lib.php), with
 * a link to submit-review.php (optionally pre-selecting the room they stayed in).
 *
 * @param array $booking Row from the bookings table (id, booking_reference,
 *                        room_id, guest_name, guest_email, check_in_date,
 *                        check_out_date, status).
 */
function sendPostStayReviewRequestEmail(array $booking): array
{
    $emailCtx = rh_email_context(['kind' => 'post_stay_review'] + rh_email_ctx_account('room', $booking['id'] ?? null, $booking['booking_reference'] ?? null)); // System Logs > Emails sent: what this email is about
    global $email_site_name, $email_site_url;

    $toEmail = trim((string)($booking['guest_email'] ?? ''));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'message' => 'Booking has no valid guest email address.'];
    }

    $name = (string)($booking['guest_name'] ?? 'Guest');
    $siteName = $email_site_name ?: getSetting('site_name', 'Hotel');

    $base = $email_site_url !== '' ? $email_site_url : (defined('BASE_URL') ? (string)BASE_URL : '');
    $reviewLink = rtrim($base, '/') . '/submit-review.php';
    if (!empty($booking['room_id'])) {
        $reviewLink .= '?room_id=' . (int)$booking['room_id'];
    }

    $htmlBody = '
        <h1 style="color: #8B7355; text-align: center;">How Was Your Stay?</h1>
        <p>Dear ' . htmlspecialchars($name) . ',</p>
        <p>Thank you for staying with <strong>' . htmlspecialchars($siteName) . '</strong>! We hope you had a wonderful experience.</p>
        <p>Your feedback means a great deal to us and helps other guests plan their stay. Would you take a moment to share a review?</p>
        <div style="text-align: center; margin: 30px 0;">
            <a href="' . htmlspecialchars($reviewLink) . '" style="background: #8B7355; color: #ffffff; padding: 14px 32px; border-radius: 6px; text-decoration: none; font-weight: bold; display: inline-block;">Leave a Review</a>
        </div>
        <p style="margin:28px 0 0;font-size:14px;color:#777;text-align:center;font-style:italic;">Thank you for choosing ' . htmlspecialchars($siteName) . ' — we hope to welcome you back soon.</p>';

    $subject = 'How was your stay? — ' . $siteName;
    $altBody = 'Dear ' . $name . ', thank you for staying with ' . $siteName . '. We would love to hear about your experience — leave a review here: ' . $reviewLink;

    return sendEmail($toEmail, $name, $subject, wrapEmailTemplate($htmlBody, 'How Was Your Stay?'), $altBody);
}
