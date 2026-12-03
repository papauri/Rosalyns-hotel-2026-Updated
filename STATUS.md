# STATUS: Rosalyn's Beach Hotel 2026 (hotel PMS / HMS)

**Read this first.** Any agent (Claude, Cline, another provider) should be able to continue from this file alone. Keep it
current during work. Last updated: **2026-12-03**.

This is the original platform; `../Liwonde_Sun_Hotel_2026` is its fork. Most fixes go into both repos with the same
commit message.

Deeper trackers:
- `.claude/TASKS.md`: the live task tracker. Read it when a session resumes.
- `CLAUDE.md`
- `.claude/CLINE_HANDOFF.md`
- `.claude/BUILD_PLAN.md`

## Token cost controls (owner 2026-11-17)
Measured 10-17 Nov: about 55 model calls per commit, 97% on Opus, department-lead runs averaging 60-105 steps with
250-470k context, main sessions up to 600k. Now enforced by config, not just rules:
- Agent frontmatter: `autoCompactWindow: 200000`; medium effort for ui-lead, ui-designer, artifacts-lead.
  NO turn caps: `maxTurns` removed from every agent 2026-11-18 (owner: caps left work half-done and cost more
  in the next session). Do not add them back (DEPARTMENTS.md cost rule 11).
- New `qa-quick` agent (Sonnet) for CSS/markup/docs-only diffs; it escalates anything with logic to `qa-auditor` (Opus).
- `.claude/settings.json`: `autoCompactWindow: 250000` for main sessions.
- `scripts/claude-hooks/read-guard.php`: blocks whole reads of files over 400 lines / 40 KB (use offset/limit).
- `scripts/port-commit.php` (in Rosalyn's): ports work already committed at Rosalyn's to Liwonde without an agent.
  Tested on 4 past agent-made ports (incl. drifted `config/database.php`): identical results.
- artifacts-lead (showcase) works the SYNC QUEUE once a week, not after each ship.
- Weekly usage report (owner 2026-11-18): `Rosalyns-hotel-2026/.claude/scripts/usage-report.js --save`
  (one copy; plain node, no AI calls) reads Claude Code's own session logs for ALL projects and writes
  `MSP/usage-reports/<date>.md` + a row in `MSP/usage-reports/HISTORY.md`. COST_LOG.md is retired.
  Baseline 10-16 Nov: 22,793 calls, 50 per hotel commit, 95% Opus, 53 agent runs past today's caps.

## Shipped 2026-12-04: panel "Sign out now" / "Delete (keep history)" for staff + check-in user (owner FEATURE; port of Liwonde 477efd9) - fed77cf
Owner tested on Liwonde 2026-12-04 ("Liwonde works"). Same 9 files as Liwonde 477efd9 (identical except Rosalyn's own
login hero image). From the panel's HMS staff page: Sign out now (ends their sessions; they can sign straight back in)
and Delete (only once deactivated; hidden from Users and the panel list, never signs in again, username/email stay
reserved, history keeps the name). Never a super admin or the last active admin. No DDL: two site_settings rows. The
check-in sends the signed-in staff member (panel "User" column). Tests cannot run here (LIVE DB guard); proof is
Liwonde's identical copies (licence_staff 114/0, licence_extras 145/0) + reviewer-critical PASS with security sign-off.
LATER: see Liwonde STATUS.md (make-super-admin.php can reactivate a removed person; a broken removed row reads as empty).

## Shipped 2026-12-03 (2): barcode scanning gaps + Selling by barcode guides (owner; port of Liwonde e572a7c)
- admin/pos.php camera/search-box scan fixes and docs/guides 01-pos-till #barcode + faq. Tests and details in Liwonde
  STATUS.md (tests run at Liwonde only).

## Shipped 2026-12-03: till barcode scanning quick and exact (owner PATCH; port of Liwonde 9c368d5)
- admin/pos.php browser JS only: no double adds from the handheld scanner or camera, camera reads the next item in 0.5 s,
  scan cards warn on refused/unknown scans. Test + LATER lines in Liwonde STATUS.md (test runs at Liwonde only).

## Docs catch-up 2026-12-03 (owner; port of Liwonde docs catch-up) - commit "Docs catch-up 2026-12-03"
- Added the missing lines below; staff guides 01-pos-till, 08-stock-orders, faq updated (card fields optional, tile
  "No stock: ask manager"); .claude/agents/manager-guides-lead.md describes the picture-step pages. Details in Liwonde STATUS.md.

## Shipped 2026-12-02 (ports, lines added 2026-12-03)
- c87cf2c: Sheet view small fixes, 23 LATER items (port of Liwonde 20dbb76).
- 856d191: Order Lifecycle page items, 24-hour hourly chart, in-place navigation sweep (port of Liwonde 1e15ea5).
- ca96a02: Orders & Tabs Items popup works after in-place navigation; hourly chart hour labels (port of Liwonde 22b0174).
- 9d38dca: Products screen keeps the stock link on rename / category move (port of Liwonde e9cdd39).
- 9935130 + 92516e3: POS card last 4 + auth code optional, tile "No stock: ask manager" (port of Liwonde f73ec6c + dbdebae).
- de3b624: trusts the panel's new signing key (ClaudeWorkOne; Liwonde 8a69acc). OWNER TO DO: Update from Remote, then Check now.
## Shipped 2026-12-02: sync-log LATER fixes (owner; port of Liwonde 8ef76a1) - 7f53d8e
- Review test made date-independent, guide text shown once in the Assistant and FAQ list, who/why guide search ranking.
  Tests ran at Liwonde only (this folder is live). GUIDES_AI_SYNC.md Pending is now empty.

## Shipped 2026-12-02: every open sync-log item cleared (owner; port of Liwonde 666c0e8) - 34f5232
- Quick Modify stale-save check (new includes/booking-stale-edit.php), Assistant fixes (incl. rh_dec_base leaving out
  credit-note payments), guide search no longer cuts long sections, guides 07/18/23/faq. Tests ran at Liwonde only
  (this folder is live). Details: Liwonde STATUS.md, same date.

## Shipped 2026-12-01: Guides + Assistant sync (owner prompted; port of Liwonde daab98f) - f3d37ac
- Staff guides 01, 06, 07, 08, 09, 10, 13, 14, 17, 21, 22, 99, faq and the Assistant (includes/ai) for the 2026-11-26..30
  ships; .claude/GUIDES_AI_SYNC.md identical to Liwonde. Guide 99's hero-badge icon line is Liwonde-only (left out).
  Tests ran at Liwonde only (this folder is live). Details: Liwonde STATUS.md, same date.

## Shipped 2026-11-26: room + conference packages, deposit lines, email escaping (owner, profile Claude session 94b37144)
- Room packages follow stay changes (PATCH): Liwonde d9a3bb8 / Rosalyn's 5559e09. Plan: Liwonde `.claude/ROOM_PACKAGES_FIX_PLAN.md`.
- Conference packages (FEATURE): Liwonde 823e9bd / Rosalyn's c5753bf. Plan: Liwonde `.claude/CONF_PACKAGES_PLAN.md`.
  Migration 092 APPLIED to Rosalyn's live DB 2026-11-26 (owner asked; backup first: Rosalyn's
  backups/2026/11/db-20261126-030806.sql.gz). Code is guarded by `rh_conf_has_packages()`.
- Deposit lines on gym/event/conference invoices + email template escaping (security PATCH): Liwonde 0ff45bf /
  Rosalyn's 085706d. Tests: `scripts/tests/deposit_line_test.php`, `email_template_escape_test.php` (Liwonde only).
- Follow-up faults (owner "go" 2026-11-26): Liwonde 26822e7 / Rosalyn's 35a6679: emails match the PDF
  (rh_flat_invoice_figures), 20 email subjects plain text (rh_email_plain), conference confirm locks enquiry then
  room, delegate cap max(500, current) only when changed, OWNER DECISION: a move to a conference room with no
  rate is refused, package picker restyled. station_reports_job test fixed (Liwonde 166a5f9 / Rosalyn's e0d34c7).
- LATER (not built):
  - the Assistant's package_ack for room-type changes (owner: not now);
  - Template subjects + gym/event email total line DONE: Liwonde b44368f / Rosalyn's f93acb6.
  - Manual venue price + conference email total = PDF + subject never blank DONE: Liwonde e4bf933 / Rosalyn's 60d5cc7.
  - email_send_log_test brought up to date (test only): Liwonde 88a0728 / Rosalyn's 49d22ae.
  - Icon preview (Conference Packages, Gym, Page Management) + booked rates on any room move + gym/event quotation email total = PDF DONE: Liwonde 4aa3d3b / Rosalyn's ffc4f2c.
  - Gym/event quotation email + WhatsApp total = PDF (rh_pdf_money; WhatsApp uses rh_quote_email_total) + Conference
    Packages loads admin-components.js once DONE 2026-11-27: Liwonde 1404789 / Rosalyn's (this port). Files identical.
  - LATER: in the two WhatsApp quotation functions $currency/$baseAmount/$vatAmount now only feed the fallback (tidy-up).

## Shipped 2026-11-25: Guides + Assistant sync (owner prompted; port of Liwonde e48fc69)
- Staff guides (Rosalyn's branding kept), Assistant answers (why cancelled, unapproved counts, arrivals to chase) and the
  owner decisions (cancel reason internal; SMTP + copy lists unlocked) as in Liwonde e48fc69. Code only, no DB change.
  GUIDES_AI_SYNC.md identical to Liwonde's again. Manager Guides rebuilt the same day (outside the repos).

## Live data change 2026-11-25: front office daily "arrivals with a balance to chase" email (owner pre-authorised)
- Port of Liwonde b32252c shipped as 009ff7b (dashboard item, bookings.php?chase=arrivals, daily job arrivals_chase).
- Settings written: automated_job_arrivals_chase = 1, automated_job_arrivals_chase_cc = Gerald Msukwa + P.Msukwa; To left empty = email_main (the hotel's main email). Before: neither existed. Backup `backups/arrivals-chase-before-20261125-005513.json`.
- Same NOTE as below: gated by automated_email_master (0 here) and needs the owner's deploy of 009ff7b.
- Follow-ups (code only, no DB change): Recent activity filters 8926fd4 (Liwonde d9475a0); small fixes e92a3f4 (Liwonde 7ee6eeb): chase list shows the group balance, same lead for list + reminders, email date = earliest arrival, every due group reached, overpaid room offsets the group. Deploy needed.

## Live data change 2026-11-25: payment reminders before arrival (owner authorised the DB update, pre-authorised Rosalyn's changes)
- Port of Liwonde 4db16f3 shipped as 9f58022 (job prearrival_payment_reminders, template prearrival_payment_reminder, CC on guest reminders).
- Settings written: automated_email_job_prearrival_payment = 1, prearrival_payment_reminder_days = 30,15,4, automated_email_reminder_cc = Gerald Msukwa + P.Msukwa (same addresses as eod_report_cc_emails). Before: none of the three existed. Backup `backups/prearrival-reminders-before-20261125-001843.json`.
- NOTE: automated_email_master = 0 here since 2026-10-05, so NO guest email job sends (this one included) until the owner ticks the master switch; that would also start overdue, quotation expiry, tentative hold, expired notices and unpaid-confirmed reminders (their switches default on). Owner decision, not changed. Nothing sends before the owner deploys 9f58022 either.

## Live data change 2026-11-25: payment + cancellation terms (owner approved the DB write; "wording only")
- Port of Liwonde f845c7e shipped as 3df06db (email templates: no fixed quote note, automatic plain text, tag glossary, Payment policy box in Booking Settings > Cancellation card).
- Setting `payment_policy` now: full payment to secure the booking, 4-day window for payment, cash/cards/bank transfer, then cancellation terms 30+ days 30%, 15-29 days 50%, 1-14 days 50%, arrival day or later 100%. Was "Full payment is required upon check-in. We accept cash, credit cards, and bank transfers."
- `tentative_quotation` email template: new "Payment & Cancellation Terms" block with {{payment_policy}} above the footer.
- Old values backed up in `backups/payment-policy-before-20261124-211658.json` (gitignored). The system's cancellation fee tiers were NOT changed (cancellation policy is not set up here); the terms are wording only.
- The policy also shows in booking received / confirmed / converted / reminder emails and the quotation PDFs (they already used {{payment_policy}}). Line breaks show once the owner deploys 3df06db; until then the terms read as one paragraph.

## Shipped 2026-11-24: Guides + Assistant sync (owner prompted; port of Liwonde 0d6f590)
- Staff guides 01, 05, 06, 07, 08, 13, 22, 23, 99, faq updated for everything shipped 2026-11-20 to 2026-11-24;
  the Assistant gives stock quantities also in "bottles + shots" words. No DB change, no migration.
- `.claude/GUIDES_AI_SYNC.md` is identical in both repos again; Pending is empty. Tests ran at Liwonde only.

## Clean-up 2026-11-21 (owner-approved, `cleanup` skill)
- Nothing sensitive exposed in git. Secret-looking values in `scripts/tests` are made-up test data (kept).
- Removed from git: `images/gym/personal-training.jpg` (8.1 MB, unused: no gym here) `81cf73c`.
- To the Recycle Bin (local, not in git): 645 old `scripts/tests/sessions` files, 5 logs older than 30 days, the June
  dump in `Database/`, 8 backups older than 30 days.
- Kept: `includes/test-platform-mail.php` (real feature), all tests (they can no longer run in this folder: guard,
  `.claude/LIVE_REPO`), invoices, cache, vendor, the import spreadsheets.

## Hard rules
- **ROSALYN'S IS LIVE**, with real guests and money.
  - The local `.env` points at the live database.
  - Run only pure (no database) tests and `php -l`.
  - Never run `scripts/tests/licence_client.php`: it rewrites the `licence_*` rows in `site_settings`.
  - Never edit `.env`.
  - The schema is locked: any DDL is the owner's decision.
- `.claude/TASKS.md` has uncommitted edits from another session. Do not stage them with unrelated work.

## Shipped 2026-11-21: Assistant Settings "Fit limits to the cap" + layout fixes (owner FEATURE)
- Liwonde 57e21db, Rosalyn's port 1b96445. Owner: "for Budgets and limits be able to auto set to the best capacity to fit
  budget and fix the UI in assistant settings".
- Budgets and limits: Monthly cap first; "Fit limits to the cap" fills Daily limit per person + Most tokens for one question
  (rh_ai_fit_limits): people with access + nightly checks, 31 days, one question past the daily limit, Primary price,
  10% kept back. Shows what the current limits could cost (Liwonde now: 2,000,000/day = up to ~US$106/month vs US$5 cap).
  Nothing saved until Save limits. The cap itself still never stops chat (owner decision).
- UI: pickers no longer cut off, sub-headings in the panel font, Models table readable and fits, prices $0.30,
  "Nightly checks" in Usage, dashboard link as a button.
- LATER: the 1,000-token floor can put a tiny cap over (shown as "over"); page is long (8 panels) - a jump bar if asked.

## Shipped 2026-11-22: Put stock items on the drinks menu (owner FEATURE)
- Liwonde 49ddf7d, Rosalyn's port (this commit). New page admin/stock-to-menu.php; Stock Items "Put N on the menu";
  Menu Management "Add from stock". Details and LATERs in Liwonde STATUS.md. Minor fixes: Liwonde 17d28dc, port fb2cf48.

## Shipped 2026-11-21: Stock quantities shown as "bottles + shots" (owner FEATURE, display only)
- Liwonde dced1a0, Rosalyn's port (this commit; config/database.php got only this change's hunk via git apply, its RBH
  lines kept). Stored figures, inputs, exports and logs unchanged. Details in Liwonde STATUS.md.

## Shipped 2026-11-21: Import page UI - step plan, foldable sections, pinned footer (owner FEATURE, UI only)
- Liwonde 79d0a4a, Rosalyn's port d14bca5. No request or flow change. Details in Liwonde STATUS.md.

## Shipped 2026-11-21: Import step 3 sizes - tidy table, mass set, per-row "Sold as" (owner FEATURE)
- Liwonde 68e62fe, Rosalyn's port 6fb1abe. Sold as changes the menu side only (opening count, count measure and Drink
  measures list untouched). Details and LATERs in Liwonde STATUS.md.

## Shipped 2026-11-21: Import step 4 Tick all / Untick all + step 3 Shot size (ml) (owner FEATURE)
- Liwonde e4bbc37 + 9b776c5, Rosalyn's port 3c3b30e (owner OK to port). Details, LATERs and the ASSUMPTION (typed shot
  size is per import, never the hotel's Drink measures list) in Liwonde STATUS.md and `.claude/IMPORT_PLAN.md`.
- Import aliases seed v9 (shot_words) tops up on first use via INSERT IGNORE, same as v7/v8; no DDL.

## Shipped 2026-11-21: Assistant Settings model prices automatic, "Monthly cap" (owner FEATURE)
- Liwonde 0637b87, Rosalyn's port 74871bb. Owner: "Check AI selector in AI settings and no need for us to set AI prices,
  you do it automatically, we just set max cap"; owner chose the cap stays information only (never stops chat).
- Models table: no price boxes; prices read automatically (Google page; public LiteLLM price list for Anthropic, OpenAI,
  xAI, DeepSeek and Google models the page lacks) on the daily refresh, Check for newer models and Test connection.
  A model with no price yet cannot be ticked. A known price replaces any old typed one. "Monthly aim" -> "Monthly cap".
- Selector check: tick/untick/role logic works. Liwonde's two Anthropic rows (Opus 5.5, Haiku 5.5) have no price because no
  Anthropic key is saved there (never synced); they get prices once a key passes Test connection.
- LATER: cache the 5 MB price list once per daily run (now read once per provider); Test connection waits up to 20 s more.

## Shipped 2026-11-10: "View only" permission and view-only free trials
Another session also works in this folder: always stage files by name. Files:
- `includes/view-only.php` (new)
- `scripts/tests/view_only.php` (new, 32 pure tests)
- `includes/licence-guard.php`: `rh_view_only_guard()` runs after the staff-session guard; `rh_licence_write_allowed()`
  takes an optional allowlist.
- `admin/includes/admin-header.php`: banner and greying.
- `admin/includes/permissions.php`: the new permission `view_only`, listed last, in no role's defaults.

**What it does:**
- A view-only person can open and read everything, but every change is refused by the server. Change buttons are greyed
  out by a small script.
- Everyone is view only while the licence panel has set the business's free trial to view only (`trial_view_only` in the
  signed answer). Otherwise only people with the `view_only` permission explicitly ticked are view only.
- **Inert until switched on:** no role has it, and Rosalyn's is not on a trial, so the panel switch does nothing here.
- Still to do: the Assistant-lead check, and a staff-guide page in `docs/guides/` (no guide yet).

## Shipped 2026-11-10: view-only trial fix, after the owner's report
This is the same change as in Liwonde (see Liwonde's `STATUS.md`). The owner found that Export and New booking could
still be clicked on Liwonde's view-only trial. Files: `includes/view-only.php` and `scripts/tests/view_only.php`
(80 pure tests).
- During a view-only trial, exports and downloads are now refused by the server.
- The greying now reaches page headers, every link, and icon-only buttons.
- POS and KDS still have no banner or greying, but the server refuses every change there.
- It changes nothing at Rosalyn's until a view-only trial is switched on. Pushed with the owner's OK.

## Shipped: the Assistant set up from the licence panel (owner 2026-11-11)
The owner sells the Assistant as a package with the HMS. The licence panel now holds each hotel's AI provider key and
models, tests them there, and sends a tested set-up (panel `public/ai.php`, see `../msp-control-panel/STATUS.md`).
The same change is in both hotels (identical files):
- `includes/licence-ai.php` (new): runs a staff command of kind `ai_setup` from the signed licence answer. The AI key in
  the answer is encrypted for this site only (key derived from its licence key). The hotel tests the key and every chosen
  model ITSELF first and changes nothing if that fails; then saves the key the Assistant's usual way (`rh_ai_store_key`,
  needs `APP_ENCRYPTION_SALT`), refreshes the model list, gives the chosen models their roles (`rh_ai_save_selection`),
  sets the monthly aim and, if asked, switches the Assistant on. Activity log: "by the system provider (licence panel)".
- `includes/licence-staff.php`: accepts `ai_setup` (it has no username); the staff report carries an `ai` block (on/off,
  provider, key's last 4, models, monthly aim, this month's usage). Never the key.
- `scripts/tests/licence_ai.php` (new, 30 pure tests; `licence_staff.php` still 53/53).
- Admins here may still change the Assistant in Assistant Settings; the panel never re-applies anything until the owner
  sends a new set-up. No schema change.
- Pushed with the owner's OK (both hotels first, then the panel). Not yet run against a real provider: the first
  real send from the panel is that test.

## Live now
The site runs `origin/main` at `9998b7c`.

## In progress: licence modules + staff managed from the licence panel (owner 2026-11-10)
This is the same change as in Liwonde (see Liwonde's `STATUS.md` for the full file list). It was shipped on 2026-11-10
after an independent review; its fixes are included.

New files:
- `includes/licence-staff.php`
- `scripts/tests/licence_staff.php`: 50 pure tests pass.

Edits:
- `includes/licence.php`
- `includes/licence-guard.php`
- `config/database.php`
- `admin/admin-init.php`
- `admin/includes/permissions.php`
- `includes/ai/ai-core.php`
- `scripts/licence-check.php`
- `admin/licence.php`
- `admin/includes/staff-invite-lib.php`

**Effect at Rosalyn's once pushed:** its licence lists every module except **Gym**. Gym therefore switches off for all
staff, administrators included. The owner approved this on 2026-11-10. To keep Gym, tick it on the panel's business page
for Rosalyn's (tenant 1) before the push.

## Resolved 2026-11-10: the staff list now reaches the panel
- At first the staff report never reached the panel.
- It arrived (13 staff) at 08:57 DB time, once the follow-up commit that sends only real permission changes was live.
- The cause was very likely the report's size: the Users page stores one row per permission per user.
- If it stops again, the panel's HMS staff page shows the hotel's own `staff_error` in red.
