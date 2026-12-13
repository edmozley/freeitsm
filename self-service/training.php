<?php
// FIRST: this page loads an includes/ file before config.php, so the version guard
// must run before that file is read - see includes/php_version_guard.php.
require_once __DIR__ . '/../includes/php_version_guard.php';
/**
 * Self-Service Portal — My training.
 *
 * The portal end of the LMS: the courses somebody has been given, and where
 * they got to. The data comes from api/lms/my_courses.php, the SAME endpoint the
 * analyst My Courses page uses — the two views are the same question asked by
 * two different kinds of person, and lmsMyCourses() answers it once so they
 * cannot drift apart.
 *
 * ⚠️ NOTHING HERE DECIDES WHAT SOMEBODY MAY SEE. The endpoint returns only what
 * is assigned to the caller, and course.php re-checks on the way in, so a
 * hand-typed course id gets nowhere. This page draws what it is given.
 */
$pageTitleKey = 'self-service.training.title';
$activeNav    = 'training';
$translationNamespaces = ['common', 'self-service'];

$pageStyles = <<<'CSS'
/* Full width, matching the rest of the portal. This was capped at 1100px, which
   is a sensible measure for PROSE but wrong for a card grid: on a wide screen it
   left two cards per row with a band of empty page either side while the grid
   was perfectly willing to fit four. */
.tr-wrap { width: 100%; box-sizing: border-box; margin: 0; padding: var(--space-6, 24px) 28px 48px; }
.tr-wrap h1 { font-size: var(--font-size-4xl, 24px); font-weight: 600; margin: 0 0 var(--space-1, 4px); color: var(--text, #333); }
.tr-sub { color: var(--text-muted, #666); font-size: var(--font-size-lg, 14px); margin: 0 0 22px; }

.tr-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
    gap: var(--space-4, 16px);
}

.tr-card {
    background: var(--surface, #fff);
    border: 1px solid var(--border, #e5e7eb);
    border-radius: var(--radius-lg, 8px);
    padding: 18px;
    /* A column, so the status row and the button can be pinned to the foot with
       margin-top:auto. Descriptions are real sentences of different lengths, and
       left to follow the text every button sat at a different height. The same
       fix the analyst My Courses cards needed. */
    display: flex;
    flex-direction: column;
}

.tr-card h2 { font-size: var(--font-size-xl, 16px); font-weight: 600; margin: 0 0 6px; color: var(--text, #333); }
.tr-desc { font-size: var(--font-size-md, 13px); color: var(--text-muted, #666); margin: 0 0 14px; line-height: 1.5; }

.tr-foot { margin-top: auto; }

.tr-meta { display: flex; align-items: center; gap: var(--space-2, 8px); flex-wrap: wrap; margin-bottom: 10px; }

.tr-badge {
    display: inline-block;
    padding: 3px 9px;
    border-radius: var(--radius-pill, 999px);
    font-size: var(--font-size-sm, 12px);
    font-weight: 600;
    border: 1px solid transparent;
}
.tr-badge.ok      { background: var(--success-bg, #e8f5e9); color: var(--success-text, #1b5e20); border-color: var(--success-border, #c8e6c9); }
.tr-badge.warn    { background: var(--warning-bg, #fff8e1); color: var(--warning-text, #8d6e00); border-color: var(--warning-border, #ffe082); }
.tr-badge.bad     { background: var(--danger-bg, #fdecea); color: var(--danger-text, #b3261e); border-color: var(--danger-border, #f5c6c2); }
.tr-badge.neutral { background: var(--surface-3, #f5f6f8); color: var(--text-muted, #666); border-color: var(--border, #e5e7eb); }

.tr-due { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); }
.tr-due.over { color: var(--danger-text, #b3261e); font-weight: 600; }

/* The bar always carries words beside it. Nothing stores a percentage — the
   position in the lesson list is the honest reading, so it is the one shown. */
.tr-bar { height: 6px; border-radius: 3px; background: var(--surface-3, #eef0f3); overflow: hidden; margin-bottom: 6px; }
.tr-bar-fill { height: 100%; background: var(--ss-accent, var(--accent, #0078d4)); }
.tr-step { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #666); margin-bottom: var(--space-3, 12px); display: block; }

.tr-btn {
    display: inline-block;
    width: 100%;
    box-sizing: border-box;
    text-align: center;
    padding: 9px 14px;
    border-radius: var(--radius-md, 6px);
    font-size: var(--font-size-lg, 14px);
    font-weight: 600;
    text-decoration: none;
    background: var(--ss-accent, var(--accent, #0078d4));
    color: var(--ss-on-accent, var(--on-accent, #fff));
}
.tr-btn:hover { background: var(--ss-accent-hover, var(--accent-hover, #106ebe)); }

.tr-empty {
    background: var(--surface, #fff);
    border: 1px solid var(--border, #e5e7eb);
    border-radius: var(--radius-lg, 8px);
    padding: 40px var(--space-5, 20px);
    text-align: center;
    color: var(--text-muted, #666);
}

@media (max-width: 640px) {
    .tr-wrap { padding: var(--space-4, 16px) 14px var(--space-8, 32px); }
    .tr-grid { grid-template-columns: 1fr; }
}
CSS;

require_once __DIR__ . '/includes/header.php';
?>
    <div class="tr-wrap">
        <h1><?php echo htmlspecialchars(t('self-service.training.heading')); ?></h1>
        <p class="tr-sub"><?php echo htmlspecialchars(t('self-service.training.subtitle')); ?></p>
        <?php /* ⚠️ DELIBERATELY EMPTY. This held a "Loading your courses…" box,
                 which on any normal connection is on screen for a couple of
                 hundred milliseconds — long enough to see as a flicker, not long
                 enough to read. A box that appears and vanishes reads as a fault.
                 Nothing is drawn until there is something to say, and "you have
                 no training" is only said once it is actually known to be true.
                 Spotted by Ed on a hard refresh. */ ?>
        <div id="trBody"></div>
    </div>
<?php
$pageScripts = <<<'JS'
// The LMS endpoints live under their own module, not the portal's, because the
// question ("what am I assigned?") and the answer are identical for an analyst
// and a portal user. API_BASE from footer.php points at the portal's own API, so
// this page names its own.
const LMS_API = '../api/lms/';

/* 🔴 EVERY LMS CALL FROM THE PORTAL SAYS SO. The analyst app and the portal are
   the same host and share one PHP session, so an administrator signed into both
   has two identities available and the server cannot tell from the session which
   one is acting. Without this, THIS PAGE showed the administrator's own ten
   courses under the heading "Courses you have been asked to complete" — measured,
   and reported by Ed with two tabs open. It can only ever select between
   identities this session has already proven; it cannot name somebody else. */
const LMS_AS = '?as=portal';

const trEsc = (s) => { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };

function trBadge(row) {
    if (row.is_overdue) return ['bad', window.t('self-service.training.status.overdue')];
    switch (row.status) {
        case 'passed':    return ['ok',      window.t('self-service.training.status.passed')];
        case 'completed': return ['ok',      window.t('self-service.training.status.completed')];
        case 'failed':    return ['bad',     window.t('self-service.training.status.failed')];
        case 'incomplete':return ['warn',    window.t('self-service.training.status.in_progress')];
        default:          return ['neutral', window.t('self-service.training.status.not_started')];
    }
}

async function trLoad() {
    const body = document.getElementById('trBody');
    let rows = [];
    try {
        const r = await fetch(LMS_API + 'my_courses.php' + LMS_AS);
        const d = await r.json();
        if (!d.success) throw new Error(d.error || 'failed');
        rows = d.data || [];
    } catch (e) {
        body.innerHTML = `<div class="tr-empty">${trEsc(window.t('self-service.training.failed'))}</div>`;
        return;
    }

    if (!rows.length) {
        body.innerHTML = `<div class="tr-empty">${trEsc(window.t('self-service.training.none'))}</div>`;
        return;
    }

    body.innerHTML = '<div class="tr-grid">' + rows.map(row => {
        const [cls, label] = trBadge(row);

        // A SCORM package gets no bar: it has no lessons to count, and its
        // bookmark is arbitrary text from inside the package rather than a
        // position we can honestly turn into a fraction.
        // ⚠️ ...and only once they have actually opened it. A bar at 0% beside
        // the words "Lesson 0 of 3" is a progress indicator for an absence of
        // progress; the badge already says Not started.
        let bar = '';
        if (row.lesson_count > 0 && row.lesson_position > 0) {
            const pct = Math.round((row.lesson_position / row.lesson_count) * 100);
            bar = `<div class="tr-bar"><div class="tr-bar-fill" style="width:${pct}%"></div></div>
                   <span class="tr-step">${trEsc(window.t('self-service.training.step', {
                       current: row.lesson_position, total: row.lesson_count }))}</span>`;
        }

        // fmtNaiveDate: the deadline is a picked calendar day stored at midnight,
        // not an instant, so it must not be converted between timezones on the
        // way to the screen. The analyst screens use the same function, so an
        // analyst and a portal user are told the same due date.
        const due = row.deadline
            ? `<span class="tr-due${row.is_overdue ? ' over' : ''}">${trEsc(window.t('self-service.training.due', {
                   date: fmtNaiveDate(row.deadline) }))}</span>`
            : '';

        // Three states, not two. "Continue" on a course somebody has already
        // passed reads as though there is more to do — the honest word for
        // opening a finished course is Review.
        const done    = ['passed', 'completed'].indexOf(row.status) > -1;

        // 🔑 "Completed" alone answers the wrong question. Somebody looking at
        // their own training record is nearly always being asked WHEN they did
        // it - by a manager, an auditor, or a renewal date - and the date was
        // already in the payload, so the badge said less than it knew.
        //
        // Only on a finished course, and only when a date was actually
        // recorded: progress written by an older SCORM package can be complete
        // with no timestamp, and "Completed on" followed by nothing is worse
        // than "Completed".
        //
        // 🔴 fmtDate, NOT fmtNaiveDate — a different KIND of date from the
        // deadline above. A deadline is a calendar day somebody picked and must
        // not shift between timezones. A completion is an INSTANT, written by
        // api/lms/scorm_data.php and native_progress.php as UTC_TIMESTAMP(), so
        // it has to be read back through the viewer's own zone or it is wrong
        // for everybody outside UTC and a day out either side of midnight.
        const doneOn = (done && row.completion_datetime)
            ? ' · ' + trEsc(fmtDate(row.completion_datetime))
            : '';
        const started = row.status && row.status !== 'not_started';
        const action  = done    ? window.t('self-service.training.review')
                      : started ? window.t('self-service.training.resume')
                                : window.t('self-service.training.start');

        return `<article class="tr-card">
            <h2>${trEsc(row.title)}</h2>
            ${row.description ? `<p class="tr-desc">${trEsc(row.description)}</p>` : ''}
            <div class="tr-foot">
                <div class="tr-meta">
                    <span class="tr-badge ${cls}">${trEsc(label)}${doneOn}</span>
                    ${due}
                </div>
                ${bar}
                <a class="tr-btn" href="course.php?id=${encodeURIComponent(row.id)}">${trEsc(action)}</a>
            </div>
        </article>`;
    }).join('') + '</div>';
}

trLoad();
JS;

require_once __DIR__ . '/includes/footer.php';
