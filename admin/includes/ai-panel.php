<?php
/**
 * The Assistant panel (.claude/AI_ASSISTANT_PLAN.md Phases 2-4b: chat, the daily briefing, the status line, action cards,
 * Helpful / Not right with corrections). Required once from admin-header.php, right after the help button and OUTSIDE
 * #rh-admin-page, so the chat survives in-app navigation.
 *
 * Three parts, each wrapped so nothing here can break or slow an admin page:
 *  1. Notices for the people who manage Assistant Settings (it paused itself, a lookup was switched off, a model changed):
 *     a small plain card, shown even while the Assistant is off or paused. Costs one settings read for everyone.
 *  2. The daily checks (no cron needed): on the first admin page load of the day by ANY signed-in account, when the
 *     Assistant is on, they are scheduled to run after the page has been sent (includes/ai/ai-selfheal.php).
 *  3. The panel itself: prints nothing unless the Assistant is switched on (fail-closed kill switch, migrations 070 + 071
 *     run) and this person holds ai_assistant_use. Plain "Assistant" button with fa-comments; every part has a plain
 *     helper line; existing admin design tokens only (admin/css/ai-panel.css).
 */
if (defined('RH_AI_PANEL_RENDERED')) {
    return;
}
define('RH_AI_PANEL_RENDERED', true);

(static function (): void {
    $db = $GLOBALS['pdo'] ?? null;
    $uid = (int)($_SESSION['admin_user_id'] ?? 0);
    if (!$db instanceof PDO || $uid <= 0) {
        return;
    }
    require_once __DIR__ . '/../../includes/ai/ai-core.php';
    $cssV = @filemtime(__DIR__ . '/../css/ai-panel.css');
    $cssPrinted = false;

    // 1. Notices for the people who manage Assistant Settings (never shown to anyone else)
    try {
        $raw = rh_ai_settings($db)['ai_notices_json'] ?? '';
        if ($raw !== '' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'ai-settings.php') {
            if (!function_exists('hasPermission')) {
                require_once __DIR__ . '/permissions.php';
            }
            if (hasPermission($uid, 'ai_settings')) {
                require_once __DIR__ . '/../../includes/ai/ai-memory.php';
                $unseen = rh_ai_notices_unseen($db, $uid);
                if ($unseen) {
                    $n = $unseen[0];
                    $cssPrinted = true;
                    ?>
<link rel="stylesheet" href="css/ai-panel.css?v=<?php echo (int)$cssV; ?>">
<div class="rh-ai-notice-card" id="rhAiNotice" role="status" data-notice="<?php echo (int)$n['id']; ?>" hidden>
    <p class="rh-ai-notice-card__title"><i class="fas fa-circle-info" aria-hidden="true"></i> Assistant</p>
    <p class="rh-ai-notice-card__text"><?php echo htmlspecialchars((string)$n['text']); ?></p>
    <p class="rh-ai-notice-card__help"><?php echo htmlspecialchars((string)$n['at']); ?><?php echo count($unseen) > 1 ? ' · ' . (count($unseen) - 1) . ' more' : ''; ?> · only people who manage Assistant Settings see this.</p>
    <div class="rh-ai-notice-card__btns">
        <a class="btn btn-primary btn-sm" href="ai-settings.php">Open Assistant Settings</a>
        <button type="button" class="btn btn-secondary btn-sm" data-ai-notice-hide>Hide</button>
    </div>
</div>
<button type="button" class="rh-ai-notice-pill" id="rhAiNoticePill" aria-controls="rhAiNotice" aria-expanded="false" aria-label="<?php echo count($unseen) === 1 ? '1 notice' : (int)count($unseen) . ' notices'; ?>" hidden><i class="fas fa-circle-info" aria-hidden="true"></i><span>Notices</span><span class="rh-ai-notice-pill__count" aria-hidden="true"><?php echo (int)count($unseen); ?></span></button>
<script>
/* Owner fault 2026-11-17: the card covered page buttons (Preview on Fix crate prices). It now shows for a few seconds and then
   folds into a small pill beside the Assistant button; the pill opens it again. Hovering or focusing the card keeps it open. */
(function () {
    var c = document.getElementById('rhAiNotice');
    var pill = document.getElementById('rhAiNoticePill');
    if (!c) { return; }
    var k = 'rh_ai_notice_hidden';
    var hidden = null;
    var timer = null;
    try { hidden = sessionStorage.getItem(k); } catch (e) { hidden = null; }
    function place() {
        if (!pill || pill.hidden) { return; }
        var l = document.querySelector('.rh-ai-launch');
        if (l && l.getClientRects().length) { // a fixed element has no offsetParent: ask for its boxes instead
            // The pill sits in the button's own coordinates: its CSS right/bottom (an inline lift included) plus its width.
            // That is already in page px, so Display size (page zoom) and the page scrollbar cannot shift it.
            var cs = window.getComputedStyle(l);
            var right = parseFloat(cs.right), bottom = parseFloat(cs.bottom);
            if (isNaN(right) || isNaN(bottom)) { // fallback from the box: screen px divided by the page zoom (ai-panel.js pageZoom)
                var r = l.getBoundingClientRect();
                var z = parseFloat(window.getComputedStyle(document.documentElement).zoom) || 1;
                right = (document.documentElement.clientWidth - r.right) / z;
                bottom = (document.documentElement.clientHeight - r.bottom) / z;
            }
            pill.style.right = Math.max(8, Math.round(right + l.offsetWidth + 8)) + 'px';
            pill.style.bottom = Math.max(8, Math.round(bottom)) + 'px';
        } else {
            pill.style.right = '';
            pill.style.bottom = '';
        }
    }
    function fold() {
        timer = null;
        if (c.hidden || c.contains(document.activeElement) || c.matches(':hover')) { return; }
        c.hidden = true;
        if (pill) { pill.hidden = false; place(); pill.setAttribute('aria-expanded', 'false'); }
    }
    function later(ms) {
        if (timer) { clearTimeout(timer); }
        timer = setTimeout(fold, ms);
    }
    function open() {
        c.hidden = false;
        if (pill) { pill.hidden = true; pill.setAttribute('aria-expanded', 'true'); }
        later(6000);
    }
    if (hidden !== c.getAttribute('data-notice')) { open(); }
    c.addEventListener('mouseenter', function () { if (timer) { clearTimeout(timer); timer = null; } });
    c.addEventListener('mouseleave', function () { later(3000); });
    c.addEventListener('focusin', function () { if (timer) { clearTimeout(timer); timer = null; } });
    c.addEventListener('focusout', function () { later(3000); });
    if (pill) {
        pill.addEventListener('click', function () {
            open();
            var b = c.querySelector('a, button');
            if (b) { b.focus(); }
        });
        window.addEventListener('resize', function () { if (!pill.hidden) { place(); } });
        // A page side panel opened or closed and moved the Assistant button (room-timeline.js syncDock).
        window.addEventListener('rh-dock-change', function () { if (!pill.hidden) { place(); } });
        // The Assistant button moves later (lifted above the install bar / bulk bar / help button) or changes width (alert count):
        // follow it so the pill always sits level with it, just to its left.
        // The button is printed after this script, so it is looked up once the page is parsed.
        var watchLauncher = function () {
            var launcher = document.querySelector('.rh-ai-launch');
            if (!launcher) { return; }
            if (window.MutationObserver) {
                try { new MutationObserver(function () { place(); }).observe(launcher, { attributes: true, attributeFilter: ['style', 'class', 'hidden'] }); } catch (e) { /* old browser: resize/dock events still apply */ }
            }
            if (window.ResizeObserver) {
                try { new ResizeObserver(function () { place(); }).observe(launcher); } catch (e) { /* old browser */ }
            }
        };
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', watchLauncher); } else { watchLauncher(); }
    }
    // Escape folds the open card into the pill; Escape on the pill puts the pill away for this page
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') { return; }
        if (!c.hidden) {
            if (timer) { clearTimeout(timer); timer = null; }
            c.hidden = true;
            if (pill) { pill.hidden = false; place(); pill.setAttribute('aria-expanded', 'false'); pill.focus(); }
        } else if (pill && !pill.hidden && document.activeElement === pill) {
            pill.hidden = true;
        }
    });
    c.querySelector('[data-ai-notice-hide]').addEventListener('click', function () {
        if (timer) { clearTimeout(timer); timer = null; }
        c.hidden = true;
        if (pill) { pill.hidden = true; }
        try { sessionStorage.setItem(k, c.getAttribute('data-notice')); } catch (e) { /* private mode */ }
    });
})();
</script>
                    <?php
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Assistant notice card skipped: ' . $e->getMessage());
    }

    if (!rh_ai_enabled($db) || !rh_ai_chat_ready($db)) {
        return;
    }

    // 2. The daily checks (first admin page load of the day, any account): scheduled only, run after the page is sent
    try {
        if (rh_ai_setting('ai_daily_ran_on', '') !== date('Y-m-d')) { // the heavy library is loaded only when today's checks are due
            if (!function_exists('hasPermission')) {
                require_once __DIR__ . '/permissions.php';
            }
            require_once __DIR__ . '/../../includes/ai/ai-selfheal.php';
            rh_ai_daily_maybe($db);
        }
    } catch (Throwable $e) {
        error_log('Assistant daily checks not scheduled: ' . $e->getMessage());
    }

    // 3. The panel
    if (!function_exists('hasPermission')) {
        require_once __DIR__ . '/permissions.php';
    }
    if (!hasPermission($uid, 'ai_assistant_use')) {
        return;
    }
    $csrf = function_exists('generateCsrfToken') ? generateCsrfToken() : (string)($_SESSION['csrf_token'] ?? '');
    $jsV = @filemtime(__DIR__ . '/../js/ai-panel.js');
    require_once __DIR__ . '/../../includes/ai/ai-memory.php';
    $feedback = rh_ai_memory_ready($db); // Helpful / Not right buttons only once migration 072 has run
    require_once __DIR__ . '/../../includes/ai/ai-extras.php';
    $locked = rh_ai_idle_locked(true); // Phase 4c: a page load counts as use; a quiet spell locks the panel
    $alertsOn = rh_ai_extras_ready($db);
    $digestOk = rh_ai_extras_ready($db) && hasPermission($uid, 'ai_settings'); // digest goes to Assistant Settings holders only
    $tolerance = defined('BALANCE_TOLERANCE') ? (float)BALANCE_TOLERANCE : 0.01;
    require_once __DIR__ . '/../../includes/ai/ai-context.php';
    $words = rh_ai_panel_text(); // worded for the business type (a hotel keeps its wording; a gym or shop never hears about rooms)
    ?>
<?php if (!$cssPrinted): ?><link rel="stylesheet" href="css/ai-panel.css?v=<?php echo (int)$cssV; ?>"><?php endif; ?>
<button type="button" class="rh-ai-launch" id="rhAiLaunch" aria-controls="rhAiPanel" aria-expanded="false" data-help="Assistant|<?php echo htmlspecialchars($words['help']); ?>">
    <i class="fas fa-comments" aria-hidden="true"></i><span>Assistant</span><span class="rh-ai-launch__count" id="rhAiLaunchCount" hidden></span>
</button>
<aside class="rh-ai-panel" id="rhAiPanel" role="dialog" aria-modal="false" aria-labelledby="rhAiTitle" hidden
       data-endpoint="api/ai-chat.php" data-action-endpoint="api/ai-action.php" data-csrf="<?php echo htmlspecialchars($csrf); ?>"
       data-feedback="<?php echo $feedback ? '1' : '0'; ?>" data-tolerance="<?php echo htmlspecialchars((string)$tolerance); ?>"
       data-locked="<?php echo $locked ? '1' : '0'; ?>" data-alerts="<?php echo $alertsOn ? '1' : '0'; ?>"
       data-greeting="<?php echo htmlspecialchars($words['greeting']); ?>">
    <header class="rh-ai-head">
        <div class="rh-ai-head__text">
            <h2 id="rhAiTitle">Assistant</h2>
            <p class="rh-ai-help"><?php echo htmlspecialchars($words['help']); ?></p>
        </div>
        <div class="rh-ai-head__btns">
            <?php if ($alertsOn): ?><button type="button" class="rh-ai-icon rh-ai-icon--alerts" data-ai="alerts" aria-label="Alerts" title="Alerts"><i class="fas fa-bell" aria-hidden="true"></i><span class="rh-ai-icon__count" id="rhAiAlertCount" hidden></span></button><?php endif; ?>
            <button type="button" class="rh-ai-icon" data-ai="new" aria-label="New chat" title="New chat"><i class="fas fa-plus" aria-hidden="true"></i></button>
            <?php /* Secondary actions sit in one "More" menu (owner 2026-10-30: minimalist on any screen); nothing removed. */ ?>
            <div class="rh-ai-more">
                <button type="button" class="rh-ai-icon" data-ai="more" id="rhAiMoreBtn" aria-label="More: your chats, clear chats, reply settings" title="More" aria-haspopup="true" aria-expanded="false" aria-controls="rhAiMoreMenu"><i class="fas fa-ellipsis-vertical" aria-hidden="true"></i></button>
                <div class="rh-ai-more__menu" id="rhAiMoreMenu" hidden>
                    <button type="button" class="rh-ai-more__item" data-ai="chats"><i class="fas fa-list" aria-hidden="true"></i><span>Your chats</span></button>
                    <button type="button" class="rh-ai-more__item" data-ai="clear"><i class="fas fa-eraser" aria-hidden="true"></i><span>Clear chats</span></button>
                    <button type="button" class="rh-ai-more__item" data-ai="prefs"><i class="fas fa-sliders" aria-hidden="true"></i><span>Reply settings</span></button>
                </div>
            </div>
            <button type="button" class="rh-ai-icon" data-ai="close" aria-label="Close the Assistant" title="Close"><i class="fas fa-xmark" aria-hidden="true"></i></button>
        </div>
    </header>

    <section class="rh-ai-view" data-view="lock" hidden aria-label="Locked">
        <p class="rh-ai-lock__title"><i class="fas fa-lock" aria-hidden="true"></i> Locked</p>
        <p class="rh-ai-help">The Assistant locked after a quiet spell, so nobody else can read your chat on this screen. Type your own account password to carry on.</p>
        <form class="rh-ai-lock" id="rhAiUnlock">
            <input type="text" name="username" value="<?= htmlspecialchars((string)($_SESSION['admin_username'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="username" readonly hidden tabindex="-1" aria-hidden="true">
            <label for="rhAiUnlockPw">Your password</label>
            <input type="password" id="rhAiUnlockPw" class="rh-ai-card__input" autocomplete="current-password" required>
            <button type="submit" class="btn btn-primary">Unlock</button>
            <p class="rh-ai-card__warn" id="rhAiUnlockMsg" role="alert" hidden></p>
        </form>
    </section>

    <?php if ($alertsOn): ?>
    <section class="rh-ai-view" data-view="alerts" hidden aria-label="Alerts">
        <p class="rh-ai-help">What needs you now, worked out from what your account can see. Each alert clears itself once it is dealt with; Dismiss hides it for today.</p>
        <ul class="rh-ai-alerts" id="rhAiAlertList"></ul>
        <button type="button" class="btn btn-secondary rh-ai-back" data-ai="back"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to the chat</button>
    </section>
    <?php endif; ?>

    <section class="rh-ai-view" data-view="chats" hidden aria-label="Your chats">
        <p class="rh-ai-help">Your recent chats. Only you can see them. Tap one to carry on.</p>
        <ul class="rh-ai-chatlist" id="rhAiChatList"></ul>
        <button type="button" class="btn btn-secondary rh-ai-back" data-ai="back"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to the chat</button>
    </section>

    <section class="rh-ai-view" data-view="clear" hidden aria-label="Clear chats">
        <p class="rh-ai-clear__title"><i class="fas fa-eraser" aria-hidden="true"></i> Clear chats</p>
        <p class="rh-ai-help">Clearing takes chats off your list and starts a fresh one. Nothing is deleted: cards you confirmed stay on record and the message limits still count them.</p>
        <div class="rh-ai-clear__btns">
            <button type="button" class="btn btn-primary" data-ai="clear-this">Clear this chat</button>
            <button type="button" class="btn btn-secondary" data-ai="clear-all">Clear all my chats</button>
            <button type="button" class="btn btn-secondary" data-ai="back">Cancel</button>
        </div>
        <p class="rh-ai-help">This chat: only the one open now. All my chats: every chat in your list.</p>
        <p class="rh-ai-card__warn" id="rhAiClearMsg" role="alert" hidden></p>
    </section>

    <section class="rh-ai-view" data-view="prefs" hidden aria-label="Reply settings">
        <p class="rh-ai-help">How the Assistant answers you. Only affects your own replies.</p>
        <form class="rh-ai-prefs" id="rhAiPrefs">
            <label for="rhAiPrefLength">Reply length</label>
            <select id="rhAiPrefLength" name="length">
                <option value="short">Short</option>
                <option value="normal">Normal</option>
                <option value="detailed">Detailed</option>
            </select>
            <p class="rh-ai-help">Short gives the answer in a line or two.</p>
            <label for="rhAiPrefTone">Tone</label>
            <select id="rhAiPrefTone" name="tone">
                <option value="plain">Plain</option>
                <option value="friendly">Friendly</option>
            </select>
            <label for="rhAiPrefLang">Language</label>
            <input type="text" id="rhAiPrefLang" name="language" maxlength="30" placeholder="English">
            <p class="rh-ai-help">Replies come back in this language.</p>
            <label for="rhAiPrefBrief">Daily briefing</label>
            <select id="rhAiPrefBrief" name="briefing">
                <option value="on">On - show it the first time I open the Assistant each day</option>
                <option value="off">Off - only when I ask</option>
            </select>
            <p class="rh-ai-help">A short list of what needs you today, worked out from what your account can see. Ask "give me the tea" any time.</p>
            <?php if ($digestOk): ?>
            <label for="rhAiPrefDigest">Weekly digest email</label>
            <select id="rhAiPrefDigest" name="digest">
                <option value="on">On - a short email once a week</option>
                <option value="off">Off - no digest email</option>
            </select>
            <p class="rh-ai-help">What needs attention and last week's room figures, sent to your account email.</p>
            <?php endif; ?>
            <div class="rh-ai-prefs__btns">
                <button type="submit" class="btn btn-primary">Save</button>
                <button type="button" class="btn btn-secondary" data-ai="back">Cancel</button>
            </div>
            <div class="rh-ai-prefs__reset">
                <button type="button" class="rh-ai-card__btn" data-ai="prefs-reset"><i class="fas fa-rotate-left" aria-hidden="true"></i> Reset my reply settings</button>
                <p class="rh-ai-help">Puts length, tone and language back to normal and forgets the reply style it learned from your corrections.</p>
            </div>
        </form>
    </section>

    <section class="rh-ai-view" data-view="chat" aria-label="Chat">
        <div class="rh-ai-stream" id="rhAiStream" aria-live="polite"></div>
        <div class="rh-ai-chips" id="rhAiChips" aria-label="Suggested questions" aria-live="off"></div>
        <form class="rh-ai-compose" id="rhAiForm">
            <label class="rh-ai-sr" for="rhAiInput">Your question</label>
            <textarea id="rhAiInput" rows="1" maxlength="2000" placeholder="Ask a question" autocomplete="off"></textarea>
            <button type="submit" class="btn btn-primary rh-ai-send" aria-label="Send"><i class="fas fa-paper-plane" aria-hidden="true"></i><span>Send</span></button>
            <button type="button" class="btn btn-secondary rh-ai-stop" data-ai="stop" hidden aria-label="Stop"><i class="fas fa-stop" aria-hidden="true"></i><span>Stop</span></button>
        </form>
        <p class="rh-ai-foot"><?php echo htmlspecialchars($words['privacy']); ?></p>
    </section>
</aside>
<script src="js/ai-panel.js?v=<?php echo (int)$jsV; ?>" defer></script>
    <?php
})();
