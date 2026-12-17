<?php
// FIRST: this page loads an includes/ file before config.php, so the version guard
// must run before that file is read - see includes/php_version_guard.php.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * Self-Service Portal — New ticket.
 *
 * Chrome (head, theme, header, nav, footer) comes from includes/header.php and
 * includes/footer.php; shared styling from assets/css/self-service.css.
 */
$pageTitleKey = 'self-service.new_ticket.title';   // a KEY: i18n starts in header.php
$activeNav    = '';   // reached from the dashboard button, not the nav
// App-shell: the compose screen fills the viewport and the EDITOR takes up the
// slack, rather than the page scrolling with a fixed-height box in it.
$bodyClass    = 'portal-app';

// GH #218 part C: where the questions are asked. 'main' puts the request type and
// the questions in the main column, between the subject and the description, and
// the PAGE scrolls instead of the editor filling the height - several questions
// and their error messages need room the app shell cannot give them. Read here,
// before header.php, because it decides the body class. Same order the header
// uses: session first, then config. A failure keeps today's side panel.
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/ticket_fields.php';
try { $ssAskMain = TicketFieldsService::portalAskPlace(connectToDatabase()) === 'main'; }
catch (Throwable $e) { $ssAskMain = false; }
if ($ssAskMain) $bodyClass .= ' ss-ask-main';
// GH #228: "Raise with" - the requester's own company, then each company that
// supports it from the portal. Empty (no picker) for everyone else.
$ssRaiseWith = [];
try {
    if (!empty($_SESSION['ss_user_id'])) {
        require_once __DIR__ . '/../includes/tenant_support.php';
        $ssRwConn = connectToDatabase();
        $ssRwStmt = $ssRwConn->prepare('SELECT tenant_id FROM users WHERE id = ?');
        $ssRwStmt->execute([(int)$_SESSION['ss_user_id']]);
        $ssRwOwn = $ssRwStmt->fetchColumn();
        if ($ssRwOwn !== false && $ssRwOwn !== null) $ssRaiseWith = selfServiceRaiseWithCompanies($ssRwConn, (int)$ssRwOwn, (int)$_SESSION['ss_user_id']);
    }
} catch (Throwable $e) { $ssRaiseWith = []; }
// Loads assets/js/screen-recorder.js — shared with the reply composer on
// tickets.php. Pairs with includes/record-modal.php in the markup below.
$needsRecorder = true;

// The rich-text editor, loaded only here — no other portal page needs 500KB of
// editor. Bundled locally, so no third-party CDN is involved.
$pageHead = '<script src="../assets/js/tinymce/tinymce.min.js?v=8.10.2"></script>'
          . '<link rel="stylesheet" href="../assets/css/ticket-fields.css?v=2">'
          . '<script src="../assets/js/ticket-fields.js?v=2"></script>'
          . '<script src="../assets/js/category-cascade.js?v=1"></script>';   // GH #549

// Page-specific styling only — shared chrome lives in self-service.css.
$pageStyles = <<<'CSS'
.page-title {
            font-size: var(--font-size-3xl, 20px);
            font-weight: 600;
            color: var(--text, #333);
            margin: 0 0 14px 0;
            flex-shrink: 0;
        }

        .form-card {
            background: var(--surface, #fff);
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-lg, 8px);
            padding: var(--space-5, 20px) 22px;
        }

        /* ── Compose layout ────────────────────────────────────────────────
           Subject across the top, then the editor and the settings panel side
           by side. The editor is the thing people actually spend time in, so it
           gets the height; everything you merely SET lives on the right. */
        .compose-top { margin-bottom: 14px; }
        .compose-top label {
            display: block;
            margin-bottom: 6px;
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--text, #333);
        }
        .compose-top input {
            width: 100%;
            padding: 10px var(--space-3, 12px);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-xl, 16px);
            font-family: inherit;
            background: var(--surface, #fff);
            color: var(--text, #333);
        }
        .compose-top input:focus { outline: none; border-color: var(--ss-accent, #10b981); }

        /* ── Filling the height ────────────────────────────────────────────
           The editor should take whatever space is left, not a guessed number of
           pixels. So the whole column is a flex chain from the viewport down —
           layout → card → body → editor — and each link sets `min-height: 0`,
           without which a flex child refuses to shrink below its content and the
           chain silently breaks. TinyMCE is then told height:100% and fills its
           box. Any magic `calc(100vh - 330px)` would drift the moment the
           subject field, the title or the padding changed. */
        /* Selector matches `body.portal-app .portal-layout` in self-service.css,
           which zeroes the padding for the full-bleed My Tickets panes. Compose
           wants the app-shell height but KEEPS its breathing room, and an equal
           selector is needed to say so — a bare `.portal-layout` loses on
           specificity however late it appears. */
        body.portal-app .portal-layout {
            display: flex;
            flex-direction: column;
            height: calc(100vh - var(--ss-chrome, 48px));   /* the bar, plus the logo band if shown - see self-service.css */
            padding: var(--space-5, 20px) var(--space-6, 24px);
            box-sizing: border-box;
            overflow: hidden;
        }
        .form-card {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }
        .form-card form { flex: 1; display: flex; flex-direction: column; min-height: 0; }

        /* 🔴 THREE CHILDREN IN A TWO-COLUMN GRID (GH #122).
           `.compose-body` holds `.compose-label-row`, `.compose-editor` and
           `.compose-side`, and with only `grid-template-columns` set the
           browser auto-placed them one cell at a time:

               row 1 col 1 (1fr)   .compose-label-row   ← the label, 1476px
               row 1 col 2 (300px) .compose-editor      ← THE EDITOR, 300x62
               row 2 col 1 (1fr)   .compose-side        ← settings, 1476px

           So the box people type their problem into was a 300px stub in the
           top-right corner while the mailbox and priority selects had the
           whole width. Measured at 1888px, which is the width it was reported
           at.

           ⚠️ IT WAS THE MOBILE WORK THAT DID IT. `.compose-label-row` was
           added in #1284 to give the message body a label like every other
           field — correct, and it slotted into the mobile single-column
           layout perfectly, because below 900px `grid-template-columns: 1fr`
           makes auto-placement stack all three in DOM order. The desktop
           two-column grid is the only arrangement where a third child has
           anywhere wrong to go, and nothing in a phone-width test could ever
           have shown it.

           🔑 Adding a child to a grid is a layout change even when it is
           "just a label". Auto-placement does not leave a gap — it fills the
           next cell, whatever was meant to be there.

           Stated placement rather than auto, so a fourth child cannot do this
           again: the label and the editor share the left column, and the panel
           spans both rows on the right. */
        .compose-body {
            flex: 1;
            display: grid;
            /* 340, not 300: the panel also carries 32px of padding (the gap to its
               border, and room for its own scrollbar), and at 300 the selects and
               the Confidential note were cramped. The editor takes what is left. */
            grid-template-columns: 1fr 340px;
            grid-template-rows: auto 1fr;   /* label sized to content; editor takes the rest */
            gap: 18px;
            align-items: stretch;
            min-height: 0;
        }
        .compose-label-row { grid-column: 1; grid-row: 1; }
        .compose-editor    { grid-column: 1; grid-row: 2; }
        .compose-side      { grid-column: 2; grid-row: 1 / -1; }
        /* The message body's own label row. Named like every other field, with
           the full-screen control sitting on the same line rather than floating
           over the editor's toolbar. */
        .compose-label-row {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 6px;
        }
        .compose-label-row label { font-weight: 600; font-size: var(--font-size-md, 13px); color: var(--text, #333); }

        /* Desktop has the room already, so the control is a phone affordance —
           revealed in the @media block below. */
        .compose-fs-btn { display: none; }

        .compose-editor { min-width: 0; display: flex; flex-direction: column; min-height: 0; }
        .compose-editor .tox-tinymce { flex: 1 !important; height: auto !important; }
        /* The panel scrolls on its own when the recording controls open. */
        .compose-side {
            border-left: 1px solid var(--border, #e5e7eb);
            padding-left: 18px;
            /* Room for the panel's own scrollbar, so the selects are not drawn
               hard against it. */
            padding-right: 14px;
            overflow-y: auto;
            min-height: 0;
        }
        .compose-side .form-group { margin-bottom: var(--space-4, 16px); }
        .compose-side .form-actions { margin-top: var(--space-5, 20px); flex-direction: column; align-items: stretch; gap: var(--space-2, 8px); }
        .compose-side .btn-submit,
        .compose-side .btn-cancel { width: 100%; justify-content: center; text-align: center; }

        /* TinyMCE ships its own chrome; soften the seam so it reads as one field. */
        .compose-editor .tox-tinymce {
            border: 1px solid var(--border, #e5e7eb) !important;
            border-radius: var(--radius-md, 6px) !important;
        }

        @media (max-width: 900px) {
            /* ⚠️ The stated placement above has to be UNDONE here, not just
               the column count. A `grid-row: 1 / -1` on the side panel would
               otherwise put it alongside the label in a one-column grid, and
               `grid-template-rows: auto 1fr` would hand the editor's row all
               the leftover height and squash the panel below it.
               `none` plus `auto` restores plain auto-placement, which is what
               this block has always relied on and what makes the three
               children stack in DOM order. Measured identical before and
               after at 360px: label 310x36, editor 310x240, side 310x355. */
            .compose-body { grid-template-columns: 1fr; grid-template-rows: none; }
            .compose-label-row,
            .compose-editor,
            .compose-side { grid-column: auto; grid-row: auto; }

            /* ⚠️ THE INLINE EDITOR NEEDS A SIZE OF ITS OWN, AND THIS RULE WAS
               ONE BREAKPOINT TOO LOW.

               In a single column the flex chain has no leftover height to hand
               out, so `flex: 1` on the editor resolves to almost nothing and
               the message box collapses to a toolbar with a sliver under it.
               That was found and fixed during the phone round — measured at
               266x50 — but the fix was written into the `max-width: 768px`
               block, while the single-column layout starts at **900px**.

               So every width from 769px to 900px — which is where a tablet in
               portrait lands — had the collapse with no minimum to catch it:
               measured 806x49, and it predates the #122 grid fault rather than
               being caused by it. The remedy was right; its media query was
               simply narrower than the layout it was remedying.

               🔑 When a rule fixes a layout, it belongs at the breakpoint that
               INTRODUCES that layout, not at the width you happened to be
               testing. */
            body:not(.ss-compose-full) .compose-editor { min-height: 240px; }
            .compose-side {
                border-left: none;
                border-top: 1px solid var(--border, #e5e7eb);
                padding-left: 0;
                padding-right: 0;   /* stacked below the editor it does not scroll on its own */
                padding-top: var(--space-4, 16px);
                max-height: none;
            }
        }

        @media (max-width: 768px) {
            /* ── Side margins ─────────────────────────────────────────────
               47px of furniture on each side before a field even started:
               24px from the layout, 22px from the card and its 1px border. On
               a 360px screen that is a quarter of the width spent on framing,
               and it left the subject box 266px wide.

               ⚠️ The layout rule needs the SAME two-part selector to win. The
               stylesheet already tries `@media 640 { .portal-layout { padding:
               20px 14px } }`, and it loses — this page's own
               `body.portal-app .portal-layout` is (0,2,0) against its (0,1,0),
               so the 14px never applied here and the 24px stood. A bare
               `.portal-layout` here would lose the same way, however late it
               appears in the file. */
            body.portal-app .portal-layout { padding: 14px var(--space-3, 12px); }
            .form-card { padding: 14px var(--space-3, 12px); }

            /* ── Write it full screen ─────────────────────────────────────
               Same idea as the Change Management and Knowledge editors on a
               phone: the message is the longest thing anybody types here, and
               a box a few lines tall under a toolbar is a poor place to write
               a paragraph. Modelled on those, including the Close bar — this
               TinyMCE has no fullscreen toolbar button, so without our own way
               out somebody could be stranded. */
            .compose-fs-btn {
                display: inline-block;
                border: 1px solid var(--border, #e5e7eb);
                border-radius: var(--radius-md, 6px);
                background: var(--surface, #fff);
                color: var(--ss-accent, #0078d4);
                font-family: inherit;
                font-size: var(--font-size-md, 13px);
                font-weight: 600;
                padding: 6px var(--space-3, 12px);
                min-height: 36px;
                cursor: pointer;
            }

            body.ss-compose-full .compose-editor {
                position: fixed;
                inset: 0;
                z-index: 2000;
                margin: 0;
                background: var(--surface, #fff);
                display: flex;
                flex-direction: column;
                /* Clear of the home indicator on a phone with no bezel. */
                padding-bottom: env(safe-area-inset-bottom);
            }
            /* The label row rides along at the top so the control that got you
               in is the control that gets you out, in the same place. */
            body.ss-compose-full .compose-label-row {
                position: fixed;
                inset: 0 0 auto 0;
                z-index: 2001;
                margin: 0;
                padding: 10px 14px;
                background: var(--surface, #fff);
                border-bottom: 1px solid var(--border, #e5e7eb);
            }
            body.ss-compose-full .compose-editor { padding-top: 57px; }

            /* The editor's minimum height now lives in the 900px block above,
               which is where the single-column layout actually starts — see
               the note there. */
            /* Nothing behind it should scroll while the panel is up. */
            body.ss-compose-full { overflow: hidden; }
        }

        .form-group {
            margin-bottom: var(--space-5, 20px);
        }
        /* Hint under a field — introduced for the equipment picker (#57). */
        /* Discussion #62: the Confidential tick. */
        .confidential-choice { padding: 10px var(--space-3, 12px); border: 1px solid var(--border, #e0e0e0); border-radius: var(--radius-lg, 8px); background: var(--surface-2, #f7f9fa); }
        /* ⚠️ Scoped under .form-group.confidential-choice on purpose: the general
           `.form-group label { display:block }` and `.form-group input { width:100%;
           padding:10px 12px }` further down are at least as specific, and drew the
           box as a full-width block on its own line ABOVE its label. */
        /* The shared toggle switch (inbox.css, #453), but the other way up: its
           standard layout puts the caption ABOVE the switch; here the switch comes
           first and "This is confidential" sits under it. Red when on - it is the
           one setting on this form that changes who can read the ticket. */
        .form-group.confidential-choice .confidential-label {
            display: flex; flex-direction: column; align-items: flex-start; gap: 6px;
            font-weight: 600; margin: 0; cursor: pointer;
            --toggle-accent: var(--danger-accent, #c62828);
        }
        .form-group.confidential-choice .confidential-label .toggle-switch { order: 0; }
        .form-group.confidential-choice .confidential-label .toggle-switch input {
            width: 0; height: 0; padding: 0; margin: 0; border: 0;   /* undo `.form-group input` */
        }
        .field-hint {
            margin-top: 5px;
            font-size: var(--font-size-sm, 12px);
            color: var(--text-faint, #9ca3af);
        }

        .form-group label {
            display: block;
            margin-bottom: 6px;
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--text, #333);
        }
        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 10px var(--space-3, 12px);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
            font-family: inherit;
            transition: border-color 0.2s;
        }
        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: var(--ss-accent, #0078d4);
            box-shadow: 0 0 0 2px rgba(0,120,212,0.1);
        }
        .form-group textarea {
            min-height: 150px;
            resize: vertical;
        }

        .form-actions {
            display: flex;
            gap: 10px;
            justify-content: flex-end;
            margin-top: var(--space-6, 24px);
        }
        .btn-submit {
            padding: 10px var(--space-6, 24px);
            background: var(--ss-accent, #0078d4);
            color: white;
            border: none;
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s;
        }
        .btn-submit:hover { background: var(--ss-accent-hover, #005a9e); }
        .btn-submit:disabled { opacity: 0.7; cursor: not-allowed; }
        .btn-cancel {
            padding: 10px var(--space-6, 24px);
            background: var(--surface-hover, #f3f4f6);
            color: var(--text, #333);
            border: 1px solid var(--border, #ddd);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
            font-weight: 500;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
        }
        .btn-cancel:hover { background: var(--surface-hover, #e5e7eb); }

        .error-message {
            background: var(--danger-bg, #fee);
            color: var(--danger-text, #c33);
            padding: var(--space-3, 12px);
            border-radius: 5px;
            margin-bottom: var(--space-5, 20px);
            font-size: var(--font-size-lg, 14px);
            border-left: 4px solid var(--danger-border, #c33);
            display: none;
        }
        .success-message {
            background: var(--success-bg, #d1fae5);
            color: var(--success-text, #065f46);
            padding: var(--space-4, 16px);
            border-radius: 5px;
            margin-bottom: var(--space-5, 20px);
            font-size: var(--font-size-lg, 14px);
            border-left: 4px solid var(--success-border, #065f46);
            display: none;
        }
        .success-message a {
            color: var(--success-text, #065f46);
            font-weight: 600;
        }

        /* Attachment dropzone */
        .dropzone {
            border: 2px dashed var(--border, #ddd);
            border-radius: var(--radius-md, 6px);
            padding: var(--space-5, 20px);
            text-align: center;
            color: var(--text-faint, #999);
            font-size: var(--font-size-md, 13px);
            cursor: pointer;
            transition: all 0.2s;
        }
        .dropzone:hover { border-color: var(--ss-accent, #0078d4); color: var(--ss-accent, #0078d4); }
        .dropzone.dragover { border-color: var(--ss-accent, #0078d4); background: var(--ss-accent-soft, #f0f7ff); color: var(--ss-accent, #0078d4); }
        .dropzone-icon { font-size: var(--font-size-4xl, 24px); margin-bottom: 6px; }
        .dropzone-browse { color: var(--ss-accent, #0078d4); font-weight: 600; }

        .attachment-list { margin-top: 10px; }
        .attachment-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: var(--space-2, 8px) 10px;
            background: var(--surface-hover, #f9fafb);
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-sm, 4px);
            margin-bottom: 6px;
            font-size: var(--font-size-md, 13px);
        }
        .attachment-item .file-info {
            display: flex;
            align-items: center;
            gap: var(--space-2, 8px);
            min-width: 0;
        }
        .attachment-item .file-name {
            font-weight: 500;
            color: var(--text, #333);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .attachment-item .file-size { color: var(--text-faint, #999); white-space: nowrap; }
        .attachment-item .remove-btn {
            background: none;
            border: none;
            color: var(--text-faint, #999);
            cursor: pointer;
            font-size: var(--font-size-2xl, 18px);
            padding: 0 var(--space-1, 4px);
            line-height: 1;
        }
        .attachment-item .remove-btn:hover { color: var(--danger-text, #c33); }

        /* Screen recording */
        .record-toggle {
            display: inline-flex;
            align-items: center;
            gap: var(--space-2, 8px);
            padding: 10px var(--space-4, 16px);
            background: var(--surface, #fff);
            color: var(--ss-accent, #0078d4);
            border: 1px solid var(--ss-accent, #0078d4);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-md, 13px);
            font-weight: 500;
            cursor: pointer;
            transition: all 0.15s;
            margin-top: var(--space-2, 8px);
        }
        .record-toggle:hover { background: var(--ss-accent-soft, #f0f7ff); }
        .record-toggle:disabled { opacity: 0.5; cursor: not-allowed; }
        .record-toggle .rec-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: #dc2626;
        }
        /* The recording modal's styling is shared with the reply composer and
           lives in assets/css/self-service.css (.rec-modal and friends). */
        .recording-item .file-info::before {
            content: '🎥';
            margin-right: var(--space-1, 4px);
        }

        /* Deflection suggestions under the subject field. Quiet by design: a
           helpful aside, never a barrier to reporting a problem. */
        .deflect {
            margin-top: 10px;
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-lg, 8px);
            background: var(--surface-hover, #fafafa);
            padding: var(--space-3, 12px) 14px;
        }
        .deflect-title {
            font-size: var(--font-size-sm, 12px);
            font-weight: 600;
            color: var(--text-muted, #666);
            margin-bottom: var(--space-2, 8px);
        }
        .deflect-list { display: grid; gap: 6px; }
        .deflect-item {
            display: block;
            padding: var(--space-2, 8px) 10px;
            border-radius: var(--radius-md, 6px);
            background: var(--surface, #fff);
            border: 1px solid var(--border, #e5e7eb);
            text-decoration: none;
        }
        .deflect-item:hover { border-color: var(--ss-accent, #0078d4); }
        .deflect-item-title {
            display: block;
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--ss-accent, #0078d4);
        }
        .deflect-item-preview {
            display: block;
            font-size: var(--font-size-sm, 12px);
            color: var(--text-muted, #666);
            margin-top: 2px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        /* ── "Main form" (GH #218 part C) ─────────────────────────────────
           The questions sit in the left column above the description, so the
           app shell above - fixed height, editor filling the slack - would
           squeeze them. Here the PAGE scrolls and the editor gets a height of
           its own. Without .ss-ask-main on the body none of this applies, and
           the page is exactly as it was.
           TRAP: the layout selector must out-rank `body.portal-app .portal-layout`
           (0,2,0) above, so it carries the extra class - (0,3,0). */
        /* TRAP: release the BODY too. self-service.css locks `body.portal-app` to
           height 100vh with overflow hidden (the app shell other pages scroll a pane
           inside). Freeing only .portal-layout let it grow, and the body clipped it:
           nothing below the fold could be reached (found by Ed - screenshots taken in
           a window tall enough to hold the whole page never showed it). */
        body.portal-app.ss-ask-main { height: auto; overflow: visible; }
        body.portal-app.ss-ask-main .portal-layout { height: auto; overflow: visible; }
        .ss-ask-main .form-card,
        .ss-ask-main .form-card form,
        .compose-ask-main { flex: none; }
        /* TRAP: the last row is 1fr, not auto. The side panel spans every row and is
           usually the taller column; with three auto rows the grid shared that extra
           height between them, opening gaps above and below "Description". */
        .compose-ask-main { grid-template-rows: auto auto 1fr; }
        .compose-ask-main .compose-questions { grid-column: 1; grid-row: 1; min-width: 0; }
        .compose-ask-main .compose-label-row { grid-row: 2; }
        .compose-ask-main .compose-editor    { grid-row: 3; }
        /* At least a comfortable box, like the ticket note box; and when the side panel
           is the taller column, the editor stretches down its 1fr row so its bottom
           lines up with the panel's (Ed). How many questions sit above it does not
           matter: few, and the row takes the panel's spare height; many, and the left
           column is the taller one and the editor stays at its minimum. */
        body:not(.ss-compose-full) .compose-ask-main .compose-editor { min-height: 320px; align-self: stretch; }
        .compose-ask-main .compose-side { overflow: visible; align-self: start; }
        .compose-questions .form-group { margin-bottom: var(--space-4, 16px); }
        .compose-questions:empty { display: none; }
        /* Two to a row: every kind of question is one line (text, number, date,
           yes/no, list, address, email), and a date across the whole column is a
           lot of empty box. `display: contents` lets the type picker and each
           question share the one grid. One to a row on a phone. */
        .compose-questions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: var(--space-4, 16px); align-items: start; }
        .compose-questions #ticketCustomFields { display: contents; }
        @media (max-width: 640px) { .compose-questions { grid-template-columns: minmax(0, 1fr); } }
        @media (max-width: 900px) {
            /* One column: back to DOM order - questions, description, then the panel
               with Submit - the same undoing the block above does for the others. */
            .compose-ask-main .compose-questions,
            .compose-ask-main .compose-label-row,
            .compose-ask-main .compose-editor { grid-column: auto; grid-row: auto; }
        }
CSS;

$pageScripts = <<<'JS'
let attachments = [];
    let recordings = []; // [{recording_id, name, size_bytes, duration_seconds}]

    // Capture state lives inside ScreenRecorder (assets/js/screen-recorder.js),
    // not here — two pages must not disagree about what "currently recording"
    // means.

    document.addEventListener('DOMContentLoaded', function() {
        loadMailboxes();
        loadTicketCategories();
        loadTicketFields();
        loadMyEquipment();
        initDropzone();
        initDeflection();
        initEditor();

        // Hide the record button entirely if the browser can't do screen capture
        // (iOS Safari has no getDisplayMedia at all) — better than letting them
        // press it and meet a confusing failure.
        if (!ScreenRecorder.isSupported()) {
            document.getElementById('recordToggle').style.display = 'none';
        }
    });

    /* ── Write the message full screen (phone) ───────────────────────────
     * The panel is a class on <body>; the CSS does the rest. Modelled on the
     * Change Management and Knowledge editors, including answering the device
     * back button — this TinyMCE is initialised without the fullscreen plugin,
     * so its toolbar has no way out and ours has to be reliable.
     */
    const ssComposePhone = window.matchMedia('(max-width: 768px)');

    function ssSetComposeFull(on) {
        const want = !!on && ssComposePhone.matches;
        document.body.classList.toggle('ss-compose-full', want);
        const btn = document.getElementById('composeFsBtn');
        if (btn) {
            btn.textContent = want ? window.t('self-service.new_ticket.full_screen_done')
                                   : window.t('self-service.new_ticket.full_screen');
        }
        // TinyMCE measures its container once; the container just changed size,
        // so tell it to look again or it keeps the old height inside the panel.
        try {
            if (window.tinymce && tinymce.activeEditor) {
                setTimeout(function () { tinymce.activeEditor.execCommand('mceAutoResize'); }, 60);
            }
        } catch (e) { /* the plain textarea fallback needs nothing */ }
    }

    function ssToggleComposeFull() {
        const goingIn = !document.body.classList.contains('ss-compose-full');
        if (goingIn) {
            // Pushed, so the phone's back gesture closes the panel instead of
            // leaving the page with a half-written ticket in it.
            try { history.pushState({ ssComposeFull: true }, ''); } catch (e) { /* not fatal */ }
            ssSetComposeFull(true);
        } else if (history.state && history.state.ssComposeFull) {
            history.back();          // one action, whichever way you close it
        } else {
            ssSetComposeFull(false);
        }
    }

    window.addEventListener('popstate', function (e) {
        ssSetComposeFull(!!(e.state && e.state.ssComposeFull));
    });

    // Rotating to a wide screen must not strand the panel open.
    (ssComposePhone.addEventListener ? ssComposePhone.addEventListener.bind(ssComposePhone, 'change')
                                     : ssComposePhone.addListener.bind(ssComposePhone))(function () {
        if (!ssComposePhone.matches) document.body.classList.remove('ss-compose-full');
    });

    /*
     * The rich-text editor. Same component and licence key the analyst compose
     * window uses, with a DELIBERATELY SHORTER toolbar: a customer describing a
     * problem needs emphasis, lists and the odd link — not fonts, colours,
     * tables, media embeds or a source-code view. Fewer choices, less to get
     * wrong, and less exotic markup arriving in the analyst's inbox.
     *
     * The height fills the column rather than being a fixed box, which is the
     * point of the compose layout.
     */
    function initEditor() {
        if (typeof tinymce === 'undefined') {
            // Editor unavailable — the plain textarea underneath still works, and
            // the server escapes plain text, so the form degrades rather than breaks.
            console.error('FreeITSM: TinyMCE did not load — using the plain text box.');
            return;
        }
        const isDark = document.documentElement.getAttribute('data-theme-mode') === 'dark';
        tinymce.init({
            // Plugins and skins load without the page's ?v=, so a browser could pair a new
            // editor with old cached plugins after an update. TinyMCE's own version stamps them.
            cache_suffix: '?v=' + tinymce.majorVersion + '.' + tinymce.minorVersion,
            selector: '#description',
            license_key: 'gpl',
            // 100% of the flex box the CSS gives it — see the height notes above.
            height: '100%',
            menubar: false,
            statusbar: false,
            branding: false,
            skin: isDark ? 'oxide-dark' : 'oxide',
            content_css: isDark ? 'dark' : 'default',
            plugins: ['autolink', 'lists', 'link', 'wordcount'],
            toolbar: 'undo redo | bold italic underline | bullist numlist | link | removeformat',
            // TinyMCE ignores the textarea's own placeholder, and an empty
            // full-height editor is an intimidating blank void — tell them what
            // to write, as the old plain box did.
            placeholder: document.getElementById('description').getAttribute('placeholder') || '',
            // 16px on touch so iOS Safari doesn't zoom the page when tapping in.
            content_style: 'body { font-family: Segoe UI, Tahoma, Geneva, Verdana, sans-serif; font-size: 14px; } @media (pointer: coarse) { body { font-size: 16px; } }',
            setup: function (editor) { window.ssEditor = editor; }
        });
    }

    /*
     * Ticket deflection: show Help Centre articles matching the subject as it is
     * typed, so someone can find the answer before raising a ticket at all.
     *
     * Deliberately quiet. It only appears once there is something to show, never
     * interrupts, and never blocks Submit — a suggestion that gets in the way of
     * reporting a problem is worse than no suggestion. Nothing is logged about
     * what was typed.
     *
     * Reuses the Help Centre's endpoint, so the same two scopes apply: articles
     * marked for customers, in this requester's company or shared. It cannot
     * surface anything the Help Centre itself wouldn't show.
     */
    let deflectTimer = null;
    let deflectLastQuery = '';

    function initDeflection() {
        const subject = document.getElementById('subject');
        if (!subject) return;

        subject.addEventListener('input', function () {
            const q = subject.value.trim();
            clearTimeout(deflectTimer);

            // Below three characters the results are noise.
            if (q.length < 3) { hideDeflection(); return; }
            if (q === deflectLastQuery) return;

            deflectTimer = setTimeout(() => runDeflection(q), 400);
        });
    }

    async function runDeflection(query) {
        deflectLastQuery = query;
        try {
            const response = await fetch('../api/self-service/get_knowledge_articles.php?limit=3&q='
                                         + encodeURIComponent(query));
            const data = await response.json();
            if (!data.success || !data.articles || !data.articles.length) { hideDeflection(); return; }
            showDeflection(data.articles);
        } catch (e) {
            hideDeflection();   // never let a suggestion failure disturb the form
        }
    }

    function showDeflection(articles) {
        const box = document.getElementById('deflect');
        const list = document.getElementById('deflectList');
        const title = document.getElementById('deflectTitle');
        if (!box || !list) return;

        title.textContent = window.t('self-service.new_ticket.deflect_title');
        list.innerHTML = articles.map(a =>
            '<a class="deflect-item" href="help-centre.php?id=' + encodeURIComponent(a.id) + '" target="_blank" rel="noopener">'
            + '<span class="deflect-item-title">' + escapeHtmlSs(a.title || '') + '</span>'
            + '<span class="deflect-item-preview">' + escapeHtmlSs((a.preview || '').slice(0, 120)) + '</span>'
            + '</a>'
        ).join('');
        box.style.display = '';
    }

    function hideDeflection() {
        const box = document.getElementById('deflect');
        if (box) box.style.display = 'none';
    }

    function escapeHtmlSs(text) {
        const div = document.createElement('div');
        div.textContent = text == null ? '' : text;
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function initDropzone() {
        const dropzone = document.getElementById('dropzone');
        const fileInput = document.getElementById('fileInput');

        dropzone.addEventListener('click', () => fileInput.click());

        dropzone.addEventListener('dragover', e => {
            e.preventDefault();
            dropzone.classList.add('dragover');
        });
        dropzone.addEventListener('dragleave', () => dropzone.classList.remove('dragover'));
        dropzone.addEventListener('drop', e => {
            e.preventDefault();
            dropzone.classList.remove('dragover');
            addFiles(e.dataTransfer.files);
        });

        fileInput.addEventListener('change', () => {
            addFiles(fileInput.files);
            fileInput.value = '';
        });
    }

    function addFiles(files) {
        for (const file of files) {
            const duplicate = attachments.some(a => a.file.name === file.name && a.file.size === file.size);
            if (!duplicate) {
                attachments.push({ file });
            }
        }
        renderAttachments();
    }

    function removeAttachment(index) {
        attachments.splice(index, 1);
        renderAttachments();
    }

    function renderAttachments() {
        const list = document.getElementById('attachmentList');
        const items = [];

        attachments.forEach((a, i) => {
            items.push(
                '<div class="attachment-item">' +
                    '<div class="file-info">' +
                        '<span class="file-name">' + escapeHtml(a.file.name) + '</span>' +
                        '<span class="file-size">(' + formatFileSize(a.file.size) + ')</span>' +
                    '</div>' +
                    '<button type="button" class="remove-btn" onclick="removeAttachment(' + i + ')">&times;</button>' +
                '</div>'
            );
        });

        recordings.forEach((r, i) => {
            const durLabel = r.duration_seconds ? ' &middot; ' + formatDuration(r.duration_seconds) : '';
            items.push(
                '<div class="attachment-item recording-item">' +
                    '<div class="file-info">' +
                        '<span class="file-name">' + escapeHtml(r.name) + '</span>' +
                        '<span class="file-size">(' + formatFileSize(r.size_bytes) + durLabel + ')</span>' +
                    '</div>' +
                    '<button type="button" class="remove-btn" onclick="removeRecording(' + i + ')">&times;</button>' +
                '</div>'
            );
        });

        list.innerHTML = items.join('');
    }

    function formatDuration(seconds) {
        const m = Math.floor(seconds / 60);
        const s = seconds % 60;
        return m + ':' + (s < 10 ? '0' : '') + s;
    }

    function removeRecording(index) {
        recordings.splice(index, 1);
        renderAttachments();
    }

    function formatFileSize(bytes) {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / 1048576).toFixed(1) + ' MB';
    }

    function fileToBase64(file) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result.split(',')[1]);
            reader.onerror = reject;
            reader.readAsDataURL(file);
        });
    }

    // -------------------- Screen recording --------------------
    //
    // The recorder itself lives in assets/js/screen-recorder.js and is shared
    // with the reply composer on tickets.php — capture, MIME negotiation, the
    // countdown, preview and upload are identical whether you are opening a
    // ticket or answering one. Only what happens to a CLAIMED recording differs,
    // which is this callback.

    ScreenRecorder.init({
        uploadUrl: '../api/self-service/upload_recording.php',
        onClaimed: function (rec) {
            recordings.push(rec);
            renderAttachments();
        }
    });

    // -------------------- Mailbox loading --------------------

    /**
     * The equipment assigned to this user (discussion #57).
     *
     * The whole field stays hidden unless they hold something, so a requester
     * with no assigned kit sees the form exactly as it was before. Failures are
     * silent for the same reason: not being offered the field is a far better
     * outcome than an error message about something they didn't ask for.
     */
    async function loadMyEquipment() {
        const group  = document.getElementById('assetGroup');
        const select = document.getElementById('assetSelect');
        if (!group || !select) return;
        try {
            const resp = await fetch('../api/self-service/get_my_assets.php');
            const data = await resp.json();
            if (!data.success || !data.assets || data.assets.length === 0) return;

            data.assets.forEach(a => {
                const name  = a.hostname || a.asset_tag || a.model || '';
                const extra = [a.type_name, [a.manufacturer, a.model].filter(Boolean).join(' ')]
                                .filter(Boolean).join(' — ');
                const opt = document.createElement('option');
                opt.value = a.asset_id;
                // textContent, never innerHTML: these strings come from an
                // inventory agent, i.e. from the endpoint's own machines.
                opt.textContent = extra ? `${name} (${extra})` : name;
                select.appendChild(opt);
            });
            group.style.display = '';
        } catch (e) { /* silent — the field simply stays hidden */ }
    }

    // GH #228: the "Raise with" company, as a query string for the loaders below
    // ('' when there is no picker). The server re-checks it every time.
    function raiseWithQuery(sep) {
        const rw = document.getElementById('raiseWith');
        return rw && rw.value ? sep + 'tenant_id=' + encodeURIComponent(rw.value) : '';
    }
    // A different company has its own mailboxes, categories, types and questions,
    // so all three are fetched again. The type picker is emptied first: it is
    // otherwise filled only once.
    function onRaiseWithChange() {
        const typeSel = document.getElementById('ticketType');
        if (typeSel) {
            while (typeSel.options.length > 1) typeSel.remove(1);
            typeSel.value = '';
            document.getElementById('ticketTypeGroup').hidden = true;
        }
        loadMailboxes();
        loadTicketCategories();
        loadTicketFields();
    }

    // The chosen company's priorities, keeping the requester's choice when that company has it too.
    function fillPriorities(priorities, defaultId) {
        const sel = document.getElementById('priority');
        if (!sel || !Array.isArray(priorities)) return;
        const kept = sel.value;
        sel.innerHTML = '';
        priorities.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = p.name;
            sel.appendChild(opt);
        });
        sel.value = priorities.some(p => String(p.id) === kept) ? kept : String(defaultId ?? '');
    }

    async function loadMailboxes() {
        const select = document.getElementById('mailbox');
        // Shown again on every load: a company change can bring mailboxes back.
        select.required = true;
        select.closest('.form-group').style.display = '';
        try {
            const resp = await fetch('../api/self-service/get_mailboxes.php' + raiseWithQuery('?'));
            const data = await resp.json();
            if (data.success && data.mailboxes.length > 0) {
                select.innerHTML = data.mailboxes.map(m =>
                    '<option value="' + m.id + '">' + escapeHtml(m.name) + ' (' + escapeHtml(m.target_mailbox) + ')</option>'
                ).join('');
                if (data.mailboxes.length === 1) {
                    select.value = data.mailboxes[0].id;
                }
            } else {
                // Nothing to choose (GH #172: a user with no company sees only
                // shared mailboxes, and there may be none). Hide the field rather
                // than leave a required one that can never be filled - that would
                // stop the person raising a ticket at all.
                select.innerHTML = '<option value=""></option>';
                select.required = false;
                select.closest('.form-group').style.display = 'none';
            }
        } catch (err) {
            select.innerHTML = '<option value="">' + escapeHtml(window.t('self-service.new_ticket.mailbox_failed')) + '</option>';
        }
    }

    // Category (#1540). The group stays hidden unless the field is switched on AND
    // the list is non-empty — an empty picker is worse than none. A failed fetch
    // therefore leaves it hidden, which is the safe direction: the ticket is
    // created uncategorised and an analyst sets it, rather than the requester
    // being shown a control that cannot work.
    async function loadTicketCategories() {
        const group  = document.getElementById('categoryGroup');
        const select = document.getElementById('ticketCategory');
        if (!group || !select) return;
        // Emptied first - a company change brings that company's list (#228).
        group.hidden = true;
        while (select.options.length > 1) select.remove(1);
        try {
            const resp = await fetch('../api/self-service/get_ticket_categories.php' + raiseWithQuery('?'));
            const data = await resp.json();
            if (!data.success || !data.enabled || !data.categories.length) return;
            // GH #549: a dropdown per level when Tickets -> Settings -> Categories says so.
            if (data.picker === 'levels') select.setAttribute('data-cat-cascade', '');
            else select.removeAttribute('data-cat-cascade');
            data.categories.forEach(c => {
                const opt = document.createElement('option');
                opt.value = c.id;
                opt.dataset.depth = c.depth;
                // Indented so a sub-category reads as one, and prefixed so the
                // shape survives a browser that collapses leading whitespace.
                opt.textContent = (c.depth > 1 ? '  '.repeat(c.depth - 1) + '└ ' : '') + c.name;
                select.appendChild(opt);
            });
            group.hidden = false;
            if (window.CategoryCascade && select.hasAttribute('data-cat-cascade')) CategoryCascade.enhance(select);
        } catch (err) {
            /* left hidden on purpose - see above */
        }
    }

    // Ticket type and custom fields (#179). The server decides both: which types
    // are offered (none, and no picker, when the choice would change nothing) and
    // which fields the requester is asked for the chosen type.
    let ticketFieldDefs = [];
    async function loadTicketFields() {
        const typeSel = document.getElementById('ticketType');
        const box = document.getElementById('ticketCustomFields');
        if (!typeSel || !box || !window.TicketFields) return;
        const kept = TicketFields.collect(box);
        try {
            const resp = await fetch('../api/self-service/get_ticket_fields.php?type_id=' + encodeURIComponent(typeSel.value || '') + raiseWithQuery('&'));
            const data = await resp.json();
            if (!data.success) return;
            // The picker is filled once; later calls only redraw the fields.
            if (data.types.length && typeSel.options.length <= 1) {
                data.types.forEach(tp => {
                    const opt = document.createElement('option');
                    opt.value = tp.id;
                    opt.textContent = tp.name;
                    typeSel.appendChild(opt);
                });
                document.getElementById('ticketTypeGroup').hidden = false;
            }
            fillPriorities(data.priorities, data.default_priority_id);
            ticketFieldDefs = data.fields || [];
            box.innerHTML = TicketFields.render(ticketFieldDefs, { variant: 'form', required: true });
            // Answers already given survive a change of type, for the fields it still has.
            box.querySelectorAll('[data-tf-key]').forEach(el => { if (kept[el.dataset.tfKey] !== undefined) el.value = kept[el.dataset.tfKey]; });
        } catch (err) {
            /* the form still works without them; the server checks anything required */
        }
    }

    async function handleSubmit(e) {
        e.preventDefault();

        // Block submit if there's a recorded-but-not-claimed blob sitting in the
        // preview. Easy to miss the "Use this" button otherwise, and the recording
        // would be silently lost when the form posts.
        if (ScreenRecorder.hasUnclaimed()) {
            // Reopen the recording modal so the Use this / Discard choice is
            // in front of them — the whole point of the guard.
            ScreenRecorder.open();
            const status = document.getElementById('recStatus');
            status.style.color = '#dc2626';
            status.style.fontWeight = '600';
            status.innerHTML = window.t('self-service.recorder.claim_prompt', {
                use: '<strong>' + escapeHtml(window.t('self-service.recorder.use')) + '</strong>',
                discard: '<strong>' + escapeHtml(window.t('self-service.recorder.discard')) + '</strong>'
            });
            return;
        }

        const btn = document.getElementById('submitBtn');
        const errEl = document.getElementById('errorMsg');
        const successEl = document.getElementById('successMsg');
        errEl.style.display = 'none';
        successEl.style.display = 'none';
        btn.disabled = true;
        btn.textContent = window.t('self-service.new_ticket.submitting');

        try {
            // Prepare attachments as base64
            const attachmentData = [];
            for (const a of attachments) {
                const content = await fileToBase64(a.file);
                attachmentData.push({ name: a.file.name, type: a.file.type, size: a.file.size, content });
            }

            const resp = await fetch('../api/self-service/create_ticket.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    mailbox_id: document.getElementById('mailbox').value || null,
                    // GH #228: "Raise with". Re-checked server-side.
                    tenant_id: (document.getElementById('raiseWith') || {}).value || null,
                    // Discussion #62 - raise-only, see api/self-service/create_ticket.php.
                    confidential: document.getElementById('confidential').checked ? 1 : 0,
                    subject: document.getElementById('subject').value.trim(),
                    priority_id: document.getElementById('priority').value || null,
                    // Optional. Re-validated server-side against the portal-visible
                    // list - a narrowed dropdown is not a check.
                    category_id: (document.getElementById('ticketCategory') || {}).value || null,
                    // #179. Re-checked server-side: a type this company offers, and
                    // only the fields the requester is asked.
                    ticket_type_id: (document.getElementById('ticketType') || {}).value || null,
                    custom_fields: window.TicketFields ? TicketFields.collect(document.getElementById('ticketCustomFields')) : {},
                    // The editor holds the content, not the textarea it replaced.
                    // Falls back to the textarea if TinyMCE failed to load, so the
                    // form still works rather than silently posting nothing.
                    description: (window.ssEditor ? window.ssEditor.getContent()
                                                  : document.getElementById('description').value).trim(),
                    attachments: attachmentData,
                    recording_ids: recordings.map(r => r.recording_id),
                    // Sent as a list even though the portal offers one choice: the
                    // ticket can hold several, and an analyst may add more later.
                    asset_ids: (function () {
                        const el = document.getElementById('assetSelect');
                        const v = el && el.value ? parseInt(el.value, 10) : 0;
                        return v ? [v] : [];
                    })()
                })
            });
            const data = await resp.json();
            if (data.success) {
                document.getElementById('formCard').style.display = 'none';
                successEl.innerHTML = window.t('self-service.new_ticket.created', {
                    number: '<strong>' + escapeHtml(data.ticket_number) + '</strong>',
                    view: '<a href="tickets.php?id=' + data.ticket_id + '">' + escapeHtml(window.t('self-service.new_ticket.view_ticket')) + '</a>',
                    dashboard: '<a href="index.php">' + escapeHtml(window.t('self-service.new_ticket.return_dashboard')) + '</a>'
                });
                successEl.style.display = 'block';
            } else {
                errEl.textContent = data.error;
                errEl.style.display = 'block';
                errEl.scrollIntoView({ block: 'nearest' });   // the Main form scrolls (GH #218): the error is above Submit
                btn.disabled = false;
                btn.textContent = window.t('self-service.new_ticket.submit');
            }
        } catch (err) {
            errEl.textContent = window.t('self-service.new_ticket.create_failed');
            errEl.style.display = 'block';
            errEl.scrollIntoView({ block: 'nearest' });
            btn.disabled = false;
            btn.textContent = window.t('self-service.new_ticket.submit');
        }
    }

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text || '';
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
JS;

require __DIR__ . '/includes/header.php';

/**
 * Ticket type and custom fields (#179). The type picker is revealed only when
 * choosing one changes what is asked; the fields are drawn by loadTicketFields().
 * Printed in the side panel or the main column ($ssAskMain, GH #218) - the same
 * ids either way, so the script that fills, keeps and sends them is unchanged.
 */
$ssQuestions = function () { ?>
                <div class="form-group" id="ticketTypeGroup" hidden>
                    <label for="ticketType"><?php echo htmlspecialchars(t('self-service.new_ticket.ticket_type')); ?></label>
                    <select id="ticketType" onchange="loadTicketFields()">
                        <option value=""><?php echo htmlspecialchars(t('self-service.new_ticket.ticket_type_none')); ?></option>
                    </select>
                </div>
                <div id="ticketCustomFields"></div>
<?php };
?>
        <h1 class="page-title"><?php echo htmlspecialchars(t('self-service.new_ticket.heading')); ?></h1>

        <div class="error-message" id="errorMsg"></div>
        <div class="success-message" id="successMsg"></div>

        <div class="form-card" id="formCard">
            <form id="ticketForm" onsubmit="return handleSubmit(event)" autocomplete="off">
                <!-- Compose layout: subject across the top, the editor filling the
                     height on the left, and everything you SET (queue, priority,
                     files, recording) gathered in a panel on the right — so the
                     thing you spend the time on gets the space. -->
                <div class="compose-top">
                    <label for="subject"><?php echo htmlspecialchars(t('self-service.new_ticket.subject')); ?></label>
                    <input type="text" id="subject" required placeholder="<?php echo htmlspecialchars(t('self-service.new_ticket.subject_placeholder')); ?>" autocomplete="off">
                    <!-- Deflection: answers matching what they're typing. Hidden
                         until there's something to show, so the form is unchanged
                         for anyone whose question isn't in the knowledge base. -->
                    <div class="deflect" id="deflect" style="display:none;">
                        <div class="deflect-title" id="deflectTitle"></div>
                        <div class="deflect-list" id="deflectList"></div>
                    </div>
                </div>

                <div class="compose-body<?php echo $ssAskMain ? ' compose-ask-main' : ''; ?>">
                    <?php if ($ssAskMain): ?>
                    <!-- GH #218 part C, "Main form": the request type and its questions
                         between the subject and the description - the order a person
                         explains a request in. First in the DOM, so a phone stacks them
                         there too. -->
                    <div class="compose-questions" id="composeQuestions"><?php $ssQuestions(); ?></div>
                    <?php endif; ?>
                    <!-- ⚠️ This field had NO label. Every other field on the form
                         has one, so the message body — the whole point of the
                         page — was the one box with nothing naming it, and the
                         editor's own chrome makes it read as part of the page
                         furniture rather than as something to type in. -->
                    <div class="compose-label-row">
                        <label for="description"><?php echo htmlspecialchars(t('self-service.new_ticket.description')); ?></label>
                        <button type="button" class="compose-fs-btn" id="composeFsBtn" onclick="ssToggleComposeFull()">
                            <?php echo htmlspecialchars(t('self-service.new_ticket.full_screen')); ?>
                        </button>
                    </div>
                    <div class="compose-editor" id="composeEditor">
                        <textarea id="description" placeholder="<?php echo htmlspecialchars(t('self-service.new_ticket.description_placeholder')); ?>"></textarea>
                    </div>

                    <aside class="compose-side">
                <?php if (count($ssRaiseWith) > 1):
                    // GH #398: companies the person raises FOR (their own, those they may also
                    // raise for) read "This request is for"; companies that support theirs (#228)
                    // stay "Raise with" - in their own group when both kinds are offered.
                    $ssRwFor  = array_filter($ssRaiseWith, fn($c) => ($c['kind'] ?? '') !== 'with');
                    $ssRwWith = array_filter($ssRaiseWith, fn($c) => ($c['kind'] ?? '') === 'with');
                    $ssRwHasFor = count($ssRwFor) > 1;
                    $ssRwOpt = fn($rw) => '<option value="' . (int)$rw['id'] . '"' . ($rw['own'] ? ' selected' : '') . '>' . htmlspecialchars($rw['name']) . '</option>';
                ?>
                <div class="form-group" id="raiseWithGroup">
                    <label for="raiseWith"><?php echo htmlspecialchars(t($ssRwHasFor ? 'self-service.new_ticket.request_for' : 'self-service.new_ticket.raise_with')); ?></label>
                    <select id="raiseWith" onchange="onRaiseWithChange()">
                        <?php foreach ($ssRwFor as $rw) echo $ssRwOpt($rw); ?>
                        <?php if ($ssRwWith): ?>
                            <?php if ($ssRwHasFor): ?><optgroup label="<?php echo htmlspecialchars(t('self-service.new_ticket.raise_with')); ?>"><?php endif; ?>
                            <?php foreach ($ssRwWith as $rw) echo $ssRwOpt($rw); ?>
                            <?php if ($ssRwHasFor): ?></optgroup><?php endif; ?>
                        <?php endif; ?>
                    </select>
                    <div class="field-hint"><?php echo htmlspecialchars(t($ssRwHasFor ? 'self-service.new_ticket.request_for_hint' : 'self-service.new_ticket.raise_with_hint')); ?></div>
                </div>
                <?php endif; ?>
                <div class="form-group">
                    <label for="mailbox"><?php echo htmlspecialchars(t('self-service.new_ticket.mailbox')); ?></label>
                    <select id="mailbox" required>
                        <option value=""><?php echo htmlspecialchars(t('self-service.new_ticket.mailbox_loading')); ?></option>
                    </select>
                </div>
                <?php /* Category (#1540). Hidden by default and revealed by JS only
                         when the field is switched on AND there is something to
                         pick — an empty dropdown is worse than no dropdown, and a
                         requester should never be shown a control that cannot be
                         used. Optional: a requester guessing wrongly is exactly
                         what the analyst's "category at close" is there to fix. */ ?>
                <div class="form-group" id="categoryGroup" hidden>
                    <label for="ticketCategory"><?php echo htmlspecialchars(t('self-service.new_ticket.category')); ?></label>
                    <select id="ticketCategory">
                        <option value=""><?php echo htmlspecialchars(t('self-service.new_ticket.category_none')); ?></option>
                    </select>
                </div>
                <?php if (!$ssAskMain) $ssQuestions(); ?>
                <div class="form-group">
                    <label for="priority"><?php echo htmlspecialchars(t('self-service.new_ticket.priority')); ?></label>
                    <select id="priority">
                        <?php
                        // The configured active priorities (#40) of the company this ticket goes to (#320).
                        // Requesters can pick any of them; the analyst re-triages if it's not appropriate.
                        // An empty list leaves the choice to the server, which gives the company's default.
                        try {
                            require_once __DIR__ . '/../includes/self_service_ticket_types.php';
                            require_once __DIR__ . '/../includes/ticket_priorities.php';
                            $ssPrioConn   = connectToDatabase();
                            $ssPrioTenant = selfServiceTicketTenant($ssPrioConn, (int)$_SESSION['ss_user_id']);
                            $ssPrios      = ticketPrioritiesFor($ssPrioConn, $ssPrioTenant);
                            $ssPrioDefault = ticketPriorityDefaultId($ssPrioConn, $ssPrioTenant);
                        } catch (Exception $e) {
                            $ssPrios = [];
                            $ssPrioDefault = null;
                        }
                        foreach ($ssPrios as $p):
                        ?>
                        <option value="<?php echo (int)$p['id']; ?>"<?php echo $p['id'] === $ssPrioDefault ? ' selected' : ''; ?>><?php echo htmlspecialchars($p['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php /* Discussion #62: the requester's own Confidential tick. It can only
                         make a ticket confidential, never the reverse - a department or
                         mailbox set to confidential makes it so whatever is ticked here.
                         ⚠️ Kept HIGH in this panel, above equipment and attachments: the
                         panel scrolls, and at the bottom it sat below the fold, which is
                         the last place for something a person in a difficult situation
                         needs to notice. */ ?>
                <div class="form-group confidential-choice">
                    <label class="toggle-label confidential-label">
                        <span class="toggle-switch"><input type="checkbox" id="confidential"><span class="toggle-slider"></span></span>
                        <span><?php echo htmlspecialchars(t('self-service.new_ticket.confidential')); ?></span>
                    </label>
                    <div class="field-hint"><?php echo htmlspecialchars(t('self-service.new_ticket.confidential_hint')); ?></div>
                </div>
                <?php /* Equipment (discussion #57). Hidden entirely unless the user
                         actually holds something — an empty dropdown is a question the
                         requester can't answer and shouldn't be asked. Populated from
                         get_my_assets.php, which only ever returns their own kit. */ ?>
                <div class="form-group" id="assetGroup" style="display:none;">
                    <label for="assetSelect"><?php echo htmlspecialchars(t('self-service.new_ticket.equipment')); ?></label>
                    <select id="assetSelect">
                        <option value=""><?php echo htmlspecialchars(t('self-service.new_ticket.equipment_none')); ?></option>
                    </select>
                    <div class="field-hint"><?php echo htmlspecialchars(t('self-service.new_ticket.equipment_hint')); ?></div>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('self-service.new_ticket.attachments')); ?></label>
                    <div class="dropzone" id="dropzone">
                        <div class="dropzone-icon">📎</div>
                        <?php echo t('self-service.new_ticket.dropzone', ['browse' => '<span class="dropzone-browse">' . htmlspecialchars(t('self-service.new_ticket.dropzone_browse')) . '</span>']); ?>
                    </div>
                    <input type="file" id="fileInput" multiple style="display:none">
                    <div class="attachment-list" id="attachmentList"></div>

                    <button type="button" class="record-toggle" id="recordToggle" onclick="ScreenRecorder.open()">
                        <span class="rec-dot"></span> <?php echo htmlspecialchars(t('self-service.recorder.button')); ?>
                    </button>
                </div>

                        <div class="form-actions">
                            <button type="submit" class="btn-submit" id="submitBtn"><?php echo htmlspecialchars(t('self-service.new_ticket.submit')); ?></button>
                            <a href="index.php" class="btn-cancel"><?php echo htmlspecialchars(t('self-service.new_ticket.cancel')); ?></a>
                        </div>
                    </aside>
                </div>
            </form>
        </div>

        <?php require __DIR__ . '/includes/record-modal.php'; ?>
<?php require __DIR__ . '/includes/footer.php';
