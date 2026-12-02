<?php

/**
 * Admin - Report a problem (owner feature 2026-12-03; contract msp-control-panel/.claude/SPEC_2026-12-03_report-terms-whatsnew.md).
 *
 * Shown only when the licence answer switches it on (report_problem) and the person's role is allowed (all staff, or
 * managers and administrators). The form posts HERE; this server sends the report to the licence panel's api/report.php
 * with the licence key (includes/licence-extras.php). The browser never calls the panel. Attached: the page the person
 * came from, the browser, who they are, the system version and the last 10 script errors of this browser tab.
 * At most 5 reports per person per hour from this site.
 */

require_once 'admin-init.php';

$user = [
    'id'        => (int)($_SESSION['admin_user_id'] ?? 0),
    'username'  => (string)($_SESSION['admin_username'] ?? ''),
    'role'      => (string)($_SESSION['admin_role'] ?? ''),
    'full_name' => (string)($_SESSION['admin_full_name'] ?? ''),
];
$csrf_token = $csrf_token ?? generateCsrfToken();
$current_page = 'report-problem.php';
$h = static function ($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$sys = rh_system_info();
$mailWords = $sys['support_email'] !== '' ? $sys['support_email'] : $sys['name'];

$allowed = rh_lx_can_report($user['role']);
$message = (string)($_SESSION['report_flash_ok'] ?? '');
unset($_SESSION['report_flash_ok']);
$error = '';
$form = ['subject' => '', 'message' => '', 'page' => rh_lx_from_page((string)($_SERVER['HTTP_REFERER'] ?? ''), (string)($_SERVER['HTTP_HOST'] ?? ''))];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form = ['subject' => (string)($_POST['subject'] ?? ''), 'message' => (string)($_POST['message'] ?? ''), 'page' => (string)($_POST['page'] ?? '')];
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid form token. Please refresh the page and try again. Nothing was sent.';
    } elseif (!$allowed) {
        $error = 'Reporting a problem from the system is not available to you. Please email ' . $mailWords . '.';
    } else {
        $errs = [];
        $raw = (string)($_POST['errors_json'] ?? '');
        if ($raw !== '' && strlen($raw) <= 8000) {
            $dec = json_decode($raw, true);
            $errs = is_array($dec) ? array_values(array_filter($dec, 'is_string')) : [];
        }
        $email = '';
        try {
            $st = $pdo->prepare('SELECT email FROM admin_users WHERE id = ?');
            $st->execute([$user['id']]);
            $email = (string)$st->fetchColumn();
        } catch (Throwable $e) { /* sent without it */ }
        $roles = function_exists('getAllRoles') ? getAllRoles() : [];
        $b = rh_lx_report_build([
            'subject' => $form['subject'], 'message' => $form['message'], 'page' => $form['page'],
            'browser' => (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
            'user' => ['name' => $user['full_name'], 'username' => $user['username'],
                'role' => (string)($roles[$user['role']]['label'] ?? $user['role']), 'email' => $email],
            'version' => $sys['version'], 'errors' => $errs,
        ]);
        if (!$b['ok']) {
            $error = $b['error'];
        } else {
            [$ok, $keep] = rh_lx_rate_allow(is_array($_SESSION['rh_report_sent'] ?? null) ? $_SESSION['rh_report_sent'] : [], time());
            $_SESSION['rh_report_sent'] = $keep;
            if (!$ok) {
                $error = 'You have sent ' . RH_LX_REPORT_PER_HOUR . ' reports in the last hour, so this one was not sent. Please email ' . $mailWords . ' instead.';
            } else {
                $r = rh_lx_report_send($b['report']);
                try {
                    if (function_exists('logActivity')) {
                        logActivity($user['id'], 'problem_report', 'Problem report to ' . $sys['name'] . ': ' . ($r['ok'] ? 'sent, reference #' . $r['ref'] : 'not sent'));
                    }
                } catch (Throwable $e) { /* logging never blocks */ }
                if ($r['ok']) {
                    $_SESSION['report_flash_ok'] = $r['message'] . ' ' . $sys['name'] . ' will look into it.';
                    header('Location: report-problem.php', true, 303);
                    exit;
                }
                $error = $r['message'];
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <title>Report a problem - Admin Panel</title>

    <link rel="icon" href="../favicon.ico" sizes="any">
    <link rel="shortcut icon" href="../favicon.ico">
    <link rel="manifest" href="../manifest.php" crossorigin="use-credentials">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,500;0,600;1,300;1,400;1,500&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-styles.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-styles.css'); ?>">
    <link rel="stylesheet" href="css/admin-components.css?v=<?php echo @filemtime(__DIR__ . '/css/admin-components.css'); ?>">
</head>

<body>
    <?php require_once 'includes/admin-header.php'; ?>

    <div class="content report-problem-page">
        <header class="rh-page-head">
            <div class="rh-page-head__main">
                <div class="rh-page-head__title">
                    <h1>Report a problem</h1>
                </div>
                <p class="rh-page-head__meta">Tell <?php echo $h($sys['name']); ?> what went wrong. It goes straight to their support team.</p>
            </div>
        </header>

        <?php if ($message !== ''): ?>
            <div class="alert alert-success" role="status"><span><?php echo $h($message); ?></span></div>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <div class="alert alert-error" role="alert"><span><?php echo $h($error); ?></span></div>
        <?php endif; ?>

        <section class="rh-panel">
            <div class="rh-panel__body">
                <?php if (!$allowed): ?>
                    <p style="margin:0">Reporting a problem from the system is not available to you. Please email <?php echo $sys['support_email'] !== '' ? '<a href="mailto:' . $h($sys['support_email']) . '">' . $h($sys['support_email']) . '</a>' : $h($sys['name']); ?>.</p>
                <?php else: ?>
                    <form method="POST" action="report-problem.php" id="rhReportForm">
                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf_token); ?>">
                        <input type="hidden" name="page" id="rhReportPage" value="<?php echo $h($form['page']); ?>">
                        <input type="hidden" name="errors_json" id="rhReportErrors" value="">
                        <div class="form-group">
                            <label for="rhReportSubject">Subject</label>
                            <input type="text" id="rhReportSubject" name="subject" class="form-control" maxlength="120" required value="<?php echo $h($form['subject']); ?>" placeholder="For example: Receipt does not print">
                        </div>
                        <div class="form-group">
                            <label for="rhReportMessage">What happened?</label>
                            <textarea id="rhReportMessage" name="message" class="form-control" rows="7" maxlength="4000" required placeholder="What you were doing, what you expected and what happened instead."><?php echo $h($form['message']); ?></textarea>
                        </div>
                        <p style="margin:0 0 1rem"><small>Sent with it: the page you came from<?php echo $form['page'] !== '' ? ' (' . $h($form['page']) . ')' : ''; ?>, your browser, your name, username, role and email, the system version (<?php echo $h($sys['version']); ?>) and any recent error messages from this browser tab. No guest or money records are sent.</small></p>
                        <button type="submit" class="btn btn-primary" data-vo-allow>Send report</button>
                    </form>
                    <script>
                        (function () {
                            var f = document.getElementById('rhReportForm');
                            if (!f) return;
                            f.addEventListener('submit', function () {
                                try { document.getElementById('rhReportErrors').value = sessionStorage.getItem('rh_err_buf') || ''; } catch (e) { /* none */ }
                            });
                        })();
                    </script>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <?php require_once 'includes/admin-footer.php'; ?>
</body>

</html>
