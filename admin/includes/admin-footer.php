</div>
<?php /* Start of the shared footer: scripts from here to #rh-page-scripts-start belong to the
   layout (same on every page); admin-spa.js does not re-run them on in-place navigation. */ ?>
<template id="rh-shared-footer-start"></template>

<?php $_rh_embed = !empty($rh_admin_embed); /* embedded page (admin-header.php): no footer bar, install prompt, offline banner or order-log overlay */ ?>
<?php if (!$_rh_embed): ?>
<!-- Simple Admin Footer -->
<footer id="rhAdminFooter" style="background: var(--deep-navy); color: white; padding: 15px 20px; text-align: center; border-top: 3px solid var(--gold);">
    <div class="container">
        <p style="margin: 0; opacity: 0.9; font-size: 14px;">
            &copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars(getSetting('site_name')); ?>
        </p>
        <?php require_once __DIR__ . '/../../includes/system-info.php'; /* supplier + version (owner 2026-12-03): from the MSP control panel's licence answer, else includes/system-info.php; not editable from Settings */ $_rh_sys = rh_system_info(); ?>
        <p class="rh-admin-footer__system" style="margin: 4px 0 0; opacity: 0.75; font-size: 12px;">
            System by <a href="<?php echo htmlspecialchars($_rh_sys['website'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener" style="color: inherit; text-decoration: underline;"><?php echo htmlspecialchars($_rh_sys['name']); ?></a>
            &middot; Version <?php echo htmlspecialchars($_rh_sys['version']); ?>
            <?php if (function_exists('rh_lx_can_report') && rh_lx_can_report((string)($_SESSION['admin_role'] ?? ''))): /* owner 2026-12-03: includes/licence-extras.php */ ?>
                &middot; <a href="report-problem.php" style="color: inherit; text-decoration: underline;">Report a problem</a>
            <?php endif; ?>
        </p>
    </div>
</footer>
<?php endif; ?>

<!-- Admin Components (Modal, Alert/Toast, AdminConfirm, ButtonLoader) — guard prevents double-init -->
<script src="js/admin-components.js?v=<?php echo filemtime(__DIR__ . '/../js/admin-components.js'); ?>"></script>
<!-- Right-click menu (RhContextMenu; guarded against double load by pages that also include it) + the shared row menu
     for every admin list (admin-row-context.js, GRID_UNIFY_PLAN Phase 1b) -->
<script src="js/admin-context-menu.js?v=<?php echo filemtime(__DIR__ . '/../js/admin-context-menu.js'); ?>"></script>
<script src="js/admin-row-context.js?v=<?php echo filemtime(__DIR__ . '/../js/admin-row-context.js'); ?>"></script>
<!-- Admin Core JS (burger menu, nav, modals) -->
<script src="js/admin-main.js?v=<?php echo filemtime(__DIR__ . '/../js/admin-main.js'); ?>"></script>
<!-- Shared bulk-selection helper (select-all + bulk bar), delegated so it survives SPA navigation -->
<script src="js/admin-bulk.js?v=<?php echo filemtime(__DIR__ . '/../js/admin-bulk.js'); ?>"></script>
<!-- Global table-section pagination (10 rows max + inline loader) -->
<script src="js/admin-section-pagination.js?v=<?php echo filemtime(__DIR__ . '/../js/admin-section-pagination.js'); ?>"></script>
<!-- "i" popup that shows how a booking total is worked out (delegated, survives SPA navigation) -->
<script src="js/rh-total-info.js?v=<?php echo filemtime(__DIR__ . '/../js/rh-total-info.js'); ?>"></script>
<!-- Admin Mobile Enhancements -->
<script src="js/admin-mobile.js?v=<?php echo filemtime(__DIR__ . '/../js/admin-mobile.js'); ?>"></script>
<!-- Deep-linking: scroll to + flash the targeted row/card/section from ?focus= or #hash -->
<script src="js/admin-deeplink.js?v=<?php echo filemtime(__DIR__ . '/../js/admin-deeplink.js'); ?>"></script>
<!-- Results anchoring: filter cards, tabs and chips land on the filtered list below the sticky header -->
<script src="js/admin-anchor.js?v=<?php echo filemtime(__DIR__ . '/../js/admin-anchor.js'); ?>"></script>
<!-- PWA install prompt — shows "Install App" banner on Chrome/Edge desktop + Android -->
<?php if (!$_rh_embed): ?><script src="js/pwa-install.js" defer></script><?php endif; ?>
<!-- Universal offline queue + connectivity banner. Only intercepts forms with
     data-offline-queue="1" attribute; only displays the banner when offline
     or when there are pending sync items. Safe to include on every admin page. -->
<?php if (!$_rh_embed) { require __DIR__ . '/offline-banner.php'; } ?>
<!-- Shared session flash toasts — renders any unconsumed success/error session messages -->
<?php require __DIR__ . '/admin-flash.php'; ?>
<!-- Shared order-log overlay. Included here rather than on each page so every
     admin surface that links to order-lifecycle.php opens it in place instead of
     a new tab; it renders a hidden div and is inert until rhOpenLifecycle() is
     called, and self-guards against being included twice. -->
<?php if (!$_rh_embed) { require __DIR__ . '/lifecycle-modal.php'; } ?>
<?php /* Everything after this marker is page-specific: the scripts each page prints after
   including this footer. admin-spa.js runs them after an in-place navigation, because they sit
   outside #rh-admin-page and would otherwise be dropped. */ ?>
<template id="rh-page-scripts-start"></template>

</body>

</html>

