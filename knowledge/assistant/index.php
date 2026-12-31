<?php
/**
 * Knowledge — the assistant.
 *
 * Reads what the service desk has actually been answering and reports, in plain
 * language, what the knowledge base is missing. Not a dashboard of metrics: a
 * short statement ("I read 340 closed tickets. Your knowledge base is missing
 * six things.") followed by the six things, each with the evidence behind it and
 * two decisions — write it, or say it isn't needed.
 *
 * The framing is deliberate. "This ticket could be an article" is unknowable
 * from one ticket, and a button offering it on every ticket produces a knowledge
 * base full of "reset the user's password". "You have answered this fourteen
 * times and have no article" is a fact, and it is the one worth acting on.
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
require_once '../../includes/rbac.php';
I18n::initFromSession();
Tz::init();
requireModuleAccess('knowledge');

$current_page = 'assistant';
$path_prefix  = '../../';
$translationNamespaces = ['common', 'knowledge'];

// Running the analysis spends money on embeddings, so the button is gated on the
// same capability that guards re-embedding articles. Everyone with Knowledge
// access can still READ the findings and act on them.
$canAnalyse = analystHasCapability(connectToDatabase(), (int)$_SESSION['analyst_id'], Cap::KNOWLEDGE_EMBEDDINGS);
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('knowledge', t('knowledge.assistant.browser_title'))); ?></title>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <link rel="stylesheet" href="../../assets/css/knowledge.css?v=43">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <script src="../../assets/js/safe-html.js?v=5"></script>
    <style>
        .ka-page { padding:var(--space-4, 16px) 30px var(--space-6, 24px); height:calc(100vh - 48px); display:flex; flex-direction:column; overflow:hidden; }
        .ka-head { display:flex; justify-content:space-between; align-items:flex-start; gap:var(--space-4, 16px); margin-bottom:14px; flex-shrink:0; }
        .ka-head h1 { font-size:var(--font-size-4xl, 24px); font-weight:600; margin:0 0 var(--space-1, 4px); color:var(--text); }
        .ka-sub { font-size:var(--font-size-md, 13px); color:var(--text-muted); max-width:640px; line-height:1.5; }

        /* The assistant's own voice — one short statement, not a stat tile. */
        .ka-say { background:var(--surface-hover); border:1px solid var(--border); border-radius:var(--radius-xl, 10px);
                  padding:14px var(--space-4, 16px); margin-bottom:14px; flex-shrink:0; }
        .ka-say p { margin:0; font-size:var(--font-size-lg, 14px); line-height:1.55; color:var(--text); }
        .ka-say .ka-meta { margin-top:6px; font-size:var(--font-size-sm, 12px); color:var(--text-muted); }

        .ka-tabs { display:flex; gap:var(--space-1, 4px); margin-bottom:var(--space-3, 12px); flex-shrink:0; }
        .ka-tab { padding:6px var(--space-3, 12px); border-radius:var(--radius-md, 6px); border:1px solid transparent; background:none;
                  cursor:pointer; font-size:var(--font-size-md, 13px); color:var(--text-muted); }
        .ka-tab.active { background:var(--surface); border-color:var(--border); color:var(--text); font-weight:600; }

        .ka-list { flex:1; min-height:0; overflow-y:auto; }
        .ka-card { background:var(--surface); border:1px solid var(--border); border-radius:var(--radius-xl, 10px);
                   padding:14px var(--space-4, 16px); margin-bottom:10px; }
        .ka-card-top { display:flex; justify-content:space-between; align-items:flex-start; gap:14px; }
        .ka-card h3 { margin:0 0 var(--space-1, 4px); font-size:var(--font-size-xl, 16px); font-weight:600; color:var(--text); }
        .ka-count { font-size:var(--font-size-md, 13px); color:var(--text-muted); }
        .ka-count strong { color:var(--text); }
        .ka-actions { display:flex; gap:var(--space-2, 8px); flex-shrink:0; }
        .ka-btn { padding:6px 14px; border-radius:var(--radius-md, 6px); border:1px solid var(--border); background:var(--surface);
                  color:var(--text); cursor:pointer; font-size:var(--font-size-md, 13px); }
        .ka-btn:hover { background:var(--surface-hover); }
        .ka-btn-primary { background:var(--accent); border-color:var(--accent); color:var(--on-accent); }
        .ka-btn-primary:hover { filter:brightness(1.08); }
        .ka-btn:disabled { opacity:.55; cursor:default; }

        .ka-evidence { margin-top:10px; font-size:var(--font-size-sm, 12px); }
        .ka-evidence summary { cursor:pointer; color:var(--text-muted); }
        .ka-evidence ul { margin:var(--space-2, 8px) 0 0; padding-left:18px; }
        .ka-evidence li { margin-bottom:3px; color:var(--text-muted); }
        .ka-evidence a { color:var(--accent); text-decoration:none; }
        .ka-evidence a:hover { text-decoration:underline; }

        .ka-empty { text-align:center; padding:56px var(--space-5, 20px); color:var(--text-muted); font-size:var(--font-size-lg, 14px); }

        .ka-progress { height:6px; background:var(--surface-hover); border-radius:3px; overflow:hidden; margin-top:10px; }
        .ka-progress i { display:block; height:100%; background:var(--accent); width:0; transition:width .25s; }

        /* Draft modal */
        .ka-modal { position:fixed; inset:0; background:rgba(0,0,0,.5); display:none; z-index:1000;
                    align-items:center; justify-content:center; }
        .ka-modal.open { display:flex; }
        .ka-modal-box { background:var(--surface); border-radius:12px; width:min(820px,92vw); max-height:88vh;
                        display:flex; flex-direction:column; overflow:hidden; }
        .ka-modal-head { padding:var(--space-4, 16px) var(--space-5, 20px); border-bottom:1px solid var(--border); display:flex;
                         justify-content:space-between; align-items:center; }
        .ka-modal-head h2 { margin:0; font-size:var(--font-size-xl, 16px); font-weight:600; color:var(--text); }
        .ka-modal-body { padding:18px var(--space-5, 20px); overflow-y:auto; flex:1; min-height:0; }
        .ka-modal-foot { padding:14px var(--space-5, 20px); border-top:1px solid var(--border); display:flex;
                         justify-content:flex-end; gap:var(--space-2, 8px); }
        .ka-status { font-size:var(--font-size-md, 13px); color:var(--text-muted); margin-bottom:var(--space-3, 12px); }

        /* The refusal is a first-class outcome, not an error state. */
        .ka-refusal { border-left:3px solid var(--accent); padding:2px 0 2px 14px; margin-bottom:var(--space-4, 16px); }
        .ka-refusal p { margin:0 0 10px; font-size:var(--font-size-lg, 14px); line-height:1.55; color:var(--text); }
        .ka-q { margin-bottom:14px; }
        .ka-q label { display:block; font-size:var(--font-size-md, 13px); color:var(--text); margin-bottom:5px; line-height:1.45; }
        .ka-q textarea { width:100%; box-sizing:border-box; min-height:58px; padding:var(--space-2, 8px) 10px; font-size:var(--font-size-lg, 14px);
                         font-family:inherit; border:1px solid var(--border); border-radius:var(--radius-md, 6px);
                         background:var(--surface); color:var(--text); resize:vertical; }

        .ka-preview { border:1px solid var(--border); border-radius:var(--radius-lg, 8px); padding:var(--space-4, 16px) 18px; background:var(--surface);
                      font-size:var(--font-size-lg, 14px); line-height:1.6; color:var(--text); }
        .ka-preview h1 { font-size:var(--font-size-3xl, 20px); margin:0 0 var(--space-3, 12px); }
        .ka-preview h2 { font-size:var(--font-size-xl, 16px); margin:18px 0 var(--space-2, 8px); }
        .ka-preview h3 { font-size:var(--font-size-lg, 14px); margin:14px 0 6px; }
        .ka-preview p, .ka-preview li { line-height:1.6; }
        .ka-preview ol, .ka-preview ul { padding-left:var(--space-6, 24px); }
        .ka-preview code { background:var(--surface-hover); padding:1px 5px; border-radius:var(--radius-sm, 4px); font-size:var(--font-size-md, 13px); }
        .ka-preview pre { background:var(--surface-hover); padding:10px var(--space-3, 12px); border-radius:var(--radius-md, 6px); overflow-x:auto; }
        .ka-draft-note { font-size:var(--font-size-sm, 12px); color:var(--text-muted); margin-top:var(--space-3, 12px); }
        /* Improve an article from a web chat: a wider box for the before / after. */
        .ka-modal-box.ka-wide { width:min(1180px,96vw); }
        .ka-pick { display:flex; justify-content:space-between; align-items:center; gap:var(--space-3, 12px); padding:10px var(--space-3, 12px);
                   border:1px solid var(--border); border-radius:var(--radius-lg, 8px); margin-bottom:var(--space-2, 8px); }
        .ka-pick-close { font-size:var(--font-size-sm, 12px); color:var(--text-muted); margin-left:var(--space-2, 8px); }
        .ka-ba { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
        .ka-ba h4 { margin:0 0 6px; font-size:var(--font-size-md, 13px); color:var(--text-muted); font-weight:600; }
        .ka-ba .ka-preview[contenteditable] { outline:none; border-color:var(--accent); min-height:200px; }
        .ka-ba-title { width:100%; padding:7px 10px; border:1px solid var(--border); border-radius:var(--radius-md, 6px); margin-bottom:var(--space-2, 8px);
                       background:var(--surface); color:var(--text); font-size:var(--font-size-lg, 14px); box-sizing:border-box; }
        .ka-warn { border-left:3px solid var(--warning-border); background:var(--warning-bg); color:var(--warning-text); padding:6px 10px 6px var(--space-3, 12px); margin-bottom:var(--space-3, 12px); font-size:var(--font-size-md, 13px); }
        @media (max-width: 760px) { .ka-ba { grid-template-columns:1fr; } }
    </style>
    <!-- Mobile: LAYER 17g. -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body>
<?php require_once '../includes/header.php'; ?>

<div class="ka-page">
    <div class="ka-head">
        <div>
            <h1><?php echo htmlspecialchars(t('knowledge.assistant.heading')); ?></h1>
            <div class="ka-sub">
                <?php echo htmlspecialchars(t('knowledge.assistant.sub')); ?>
            </div>
        </div>
        <?php if ($canAnalyse): ?>
        <button class="ka-btn ka-btn-primary" id="kaRun" onclick="kaRun()"><?php echo htmlspecialchars(t('knowledge.assistant.run')); ?></button>
        <?php endif; ?>
    </div>

    <div class="ka-say" id="kaSay">
        <p id="kaSayText"><?php echo htmlspecialchars(t('knowledge.assistant.checking')); ?></p>
        <div class="ka-meta" id="kaSayMeta"></div>
        <div class="ka-progress" id="kaProgress" style="display:none;"><i id="kaProgressBar"></i></div>
    </div>

    <div class="ka-tabs">
        <button class="ka-tab active" data-status="open"      onclick="kaTab('open', this)"><?php echo htmlspecialchars(t('knowledge.assistant.tab_open')); ?></button>
        <button class="ka-tab"        data-status="written"   onclick="kaTab('written', this)"><?php echo htmlspecialchars(t('knowledge.assistant.tab_written')); ?></button>
        <button class="ka-tab"        data-status="dismissed" onclick="kaTab('dismissed', this)"><?php echo htmlspecialchars(t('knowledge.assistant.tab_dismissed')); ?></button>
        <?php /* Knowledge from web chats a person answered (Ed's idea) - shown once the
                 setting is on (Knowledge -> Settings -> AI -> Assistant). */ ?>
        <button class="ka-tab" data-status="chats" id="kaChatsTab" hidden onclick="kaTab('chats', this)"><?php echo htmlspecialchars(t('knowledge.assistant.tab_chats')); ?></button>
    </div>

    <div class="ka-list" id="kaList"></div>
</div>

<!-- Draft modal -->
<div class="ka-modal" id="kaModal">
    <div class="ka-modal-box">
        <div class="ka-modal-head">
            <h2 id="kaModalTitle"><?php echo htmlspecialchars(t('knowledge.assistant.modal_title')); ?></h2>
            <button class="ka-btn" onclick="kaCloseModal()"><?php echo htmlspecialchars(t('common.close')); ?></button>
        </div>
        <div class="ka-modal-body">
            <div class="ka-status" id="kaModalStatus"><?php echo htmlspecialchars(t('knowledge.assistant.modal_reading')); ?></div>
            <div id="kaModalContent"></div>
        </div>
        <div class="ka-modal-foot" id="kaModalFoot"></div>
    </div>
</div>

<script>
const API = '<?php echo BASE_URL; ?>api/knowledge/';

/* Shorthand for this page's own namespace. window.t() comes from i18n.js,
   which the head already loads with the 'knowledge' namespace exported. */
const ka = (k, p) => t('knowledge.assistant.' + k, p);
const CAN_ANALYSE = <?php echo $canAnalyse ? 'true' : 'false'; ?>;

let kaStatus = 'open';
let kaCtx = null;      // { clusterId, ticketId, label } for the open modal
let kaDraftHtml = '';  // accumulated article HTML from the stream
let kaSaveAnyway = false;   // the analyst confirmed what the privacy check found

function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/* Was a top-level `function fmtDate` that called itself - it shadowed tz.js's
   global (#1195) - until the stack overflowed, and then showed the raw UTC string. */
function kaFmtDate(s) {
    if (!s) return '';
    try { return window.fmtDate(s) || s; }
    catch (e) { return s; }
}

/* ---------------------------------------------------------------- *
 * Loading what the assistant already knows
 * ---------------------------------------------------------------- */
/* Knowledge from web chats a person answered (includes/knowledge/chat_learn.php). */
let kaChatView = 'open';
async function kaChatsInit() {
    try {
        const d = await (await fetch(API + 'chat_learn.php?status=open')).json();
        if (d.success && d.enabled) document.getElementById('kaChatsTab').hidden = false;
    } catch (e) { /* the tab simply stays hidden */ }
}
async function kaLoadChats() {
    const list = document.getElementById('kaList');
    const d = await (await fetch(API + 'chat_learn.php?status=' + encodeURIComponent(kaChatView))).json();
    if (!d.success) { list.innerHTML = '<div class="ka-empty">' + esc(d.error || ka('load_failed')) + '</div>'; return; }
    const views = ['open', 'written', 'dismissed'].map(v => '<button class="ka-btn' + (v === kaChatView ? ' ka-btn-primary' : '') + '" data-chatview="' + v + '">' + esc(ka('chats_' + v)) + '</button>').join(' ');
    // Stage 3: what it has done - chats later answered by an article from here, with no person needed.
    const saved = d.saved_total > 0 ? '<div class="ka-say" style="margin:0 0 var(--space-3, 12px);padding:10px 14px;">' + esc(ka(d.saved_total === 1 ? 'chats_saved_one' : 'chats_saved_many', { n: d.saved_total })) + '</div>' : '';
    const head = '<p class="ka-sub" style="margin:0 0 var(--space-3, 12px);">' + esc(ka('chats_intro')) + '</p>' + saved + '<div style="margin:0 0 var(--space-3, 12px);">' + views + '</div>';
    const rows = d.chats || [];
    list.innerHTML = head + (rows.length ? rows.map(c => {
        let act = '';
        if (c.status === 'open') act = '<button class="ka-btn ka-btn-primary" data-chatdraft="' + c.conversation_id + '" data-ticket="' + c.ticket_id + '" data-label="' + esc(c.subject || c.ticket_ref) + '">' + esc(ka('chats_write')) + '</button>'
            + '<button class="ka-btn" data-chatimprove="' + c.conversation_id + '" data-label="' + esc(c.subject || c.ticket_ref) + '">' + esc(ka('chats_improve')) + '</button>'
            + '<button class="ka-btn" data-chatmark="' + c.conversation_id + '" data-action="dismiss">' + esc(ka('dismiss')) + '</button>';
        else if (c.status === 'dismissed') act = '<button class="ka-btn" data-chatmark="' + c.conversation_id + '" data-action="restore">' + esc(ka('restore')) + '</button>';
        else if (c.article_id) act = '<a class="ka-btn" href="<?php echo BASE_URL; ?>knowledge/?article=' + c.article_id + '">' + esc(ka('open_article')) + '</a>';
        return '<div class="ka-card"><div class="ka-card-top"><div><h3>' + esc(c.subject || c.ticket_ref) + '</h3>'
            + '<div class="ka-meta"><a href="<?php echo BASE_URL; ?>tickets/?ticket_id=' + c.ticket_id + '" target="_blank">' + esc(c.ticket_ref) + '</a>'
            + (c.answered_by ? ' &middot; ' + esc(ka('chats_answered_by', { name: c.answered_by })) : '') + ' &middot; ' + esc(kaFmtDate(c.when))
            + (c.status === 'written' && c.saved > 0 ? ' &middot; <strong>' + esc(ka('chats_row_saved', { n: c.saved })) + '</strong>' : '') + '</div></div>'
            + '<div class="ka-actions">' + act + '</div></div></div>';
    }).join('') : '<div class="ka-empty">' + esc(ka('chats_empty_' + kaChatView)) + '</div>');
}
document.addEventListener('click', async e => {
    const v = e.target.closest('[data-chatview]');
    if (v) { kaChatView = v.dataset.chatview; kaLoadChats(); return; }
    const m = e.target.closest('[data-chatmark]');
    if (m) {
        const r = await (await fetch(API + 'chat_learn.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ conversation_id: Number(m.dataset.chatmark), action: m.dataset.action }) })).json();
        if (!r.success) { alert(r.error || ka('save_failed')); return; }
        kaLoadChats(); return;
    }
    const im = e.target.closest('[data-chatimprove]');
    if (im) { kaImproveOpen(Number(im.dataset.chatimprove), im.dataset.label); return; }
    const pk = e.target.closest('[data-improvearticle]');
    if (pk) { kaImprovePropose(Number(pk.dataset.improvearticle)); return; }
    const w = e.target.closest('[data-chatdraft]');
    if (w) {
        kaCtx = { ticketId: Number(w.dataset.ticket), conversationId: Number(w.dataset.chatdraft), label: w.dataset.label };
        document.getElementById('kaModalTitle').textContent = w.dataset.label;
        document.getElementById('kaModalStatus').textContent = ka('reading_best');
        document.getElementById('kaModalContent').innerHTML = '';
        document.getElementById('kaModalFoot').innerHTML = '';
        document.getElementById('kaModal').classList.add('open');
        kaStream({ ticket_id: kaCtx.ticketId });
    }
});

/* Stage 2: improve the article that was NEARLY about the chat (api/knowledge/chat_improve.php).
   Pick one of the closest articles, the AI proposes a revised version from the person's
   answer, the analyst edits it beside the current text and saves it as a new version. */
let kaImp = null;   // { conversationId, label, articleId, version }
function kaImproveShell(status) {
    document.getElementById('kaModalStatus').textContent = status;
    document.getElementById('kaModalContent').innerHTML = '';
    document.getElementById('kaModalFoot').innerHTML = '';
}
async function kaImproveOpen(conversationId, label) {
    kaImp = { conversationId, label };
    document.getElementById('kaModalTitle').textContent = label;
    document.querySelector('#kaModal .ka-modal-box').classList.remove('ka-wide');
    kaImproveShell(ka('improve_finding'));
    document.getElementById('kaModal').classList.add('open');
    const d = await (await fetch(API + 'chat_improve.php?conversation_id=' + conversationId)).json();
    if (!d.success) { kaImproveShell(d.error || ka('load_failed')); return; }
    const arts = d.articles || [];
    document.getElementById('kaModalStatus').textContent = arts.length ? ka('improve_pick') : ka('improve_none');
    document.getElementById('kaModalContent').innerHTML = arts.map(a => '<div class="ka-pick"><div><strong>' + esc(a.title) + '</strong>'
        + (a.closeness != null ? '<span class="ka-pick-close">' + esc(ka('improve_close', { n: a.closeness })) + '</span>' : '') + '</div>'
        + '<button class="ka-btn ka-btn-primary" data-improvearticle="' + a.id + '">' + esc(ka('chats_improve')) + '</button></div>').join('');
    document.getElementById('kaModalFoot').innerHTML = '<button class="ka-btn" onclick="kaCloseModal()">' + esc(t('common.close')) + '</button>';
}
async function kaImprovePropose(articleId) {
    kaImproveShell(ka('improve_reading'));
    const d = await (await fetch(API + 'chat_improve.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'propose', conversation_id: kaImp.conversationId, article_id: articleId }) })).json();
    const back = '<button class="ka-btn" onclick="kaImproveOpen(' + kaImp.conversationId + ', kaImp.label)">' + esc(t('common.back')) + '</button>';
    if (!d.success) { kaImproveShell(d.error || ka('load_failed')); document.getElementById('kaModalFoot').innerHTML = back; return; }
    kaImp.articleId = articleId; kaImp.version = d.before.version;
    if (d.verdict !== 'improve') {
        kaImproveShell(d.verdict === 'no_change' ? ka('improve_no_change', { reason: d.reason || '' }) : ka('improve_unreadable'));
        document.getElementById('kaModalFoot').innerHTML = back
            + '<button class="ka-btn" data-chatmark="' + kaImp.conversationId + '" data-action="dismiss" onclick="kaCloseModal()">' + esc(ka('dismiss')) + '</button>';
        return;
    }
    document.querySelector('#kaModal .ka-modal-box').classList.add('ka-wide');
    document.getElementById('kaModalStatus').textContent = d.change || '';
    // Both sides were sanitised on the server; safeHtmlFragment() again here, as every
    // AI-written HTML on this page is.
    document.getElementById('kaModalContent').innerHTML =
        ((d.privacy || []).length ? '<div class="ka-warn">' + esc(ka('improve_privacy_seen', { found: d.privacy.join(', ') })) + '</div>' : '')
        + '<div class="ka-ba"><div><h4>' + esc(ka('improve_before', { v: d.before.version })) + '</h4>'
        + '<div class="ka-ba-title" style="border-color:transparent;padding-left:0;">' + esc(d.before.title) + '</div>'
        + '<div class="ka-preview">' + safeHtmlFragment(d.before.body_html) + '</div></div>'
        + '<div><h4>' + esc(ka('improve_after')) + '</h4><input class="ka-ba-title" id="kaImpTitle" maxlength="255">'
        + '<div class="ka-preview" id="kaImpBody" contenteditable="true">' + safeHtmlFragment(d.body_html) + '</div></div></div>'
        + '<p class="ka-draft-note">' + esc(ka('improve_note', { v: d.before.version })) + '</p>';
    document.getElementById('kaImpTitle').value = d.title;
    document.getElementById('kaModalFoot').innerHTML = back + '<button class="ka-btn ka-btn-primary" id="kaImpSave" onclick="kaImproveSave(false)">' + esc(t('common.save')) + '</button>';
}
async function kaImproveSave(anyway) {
    const btn = document.getElementById('kaImpSave');
    btn.disabled = true; btn.textContent = t('common.saving');
    const d = await (await fetch(API + 'chat_improve.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'save', conversation_id: kaImp.conversationId, article_id: kaImp.articleId, version: kaImp.version,
            title: document.getElementById('kaImpTitle').value, body_html: document.getElementById('kaImpBody').innerHTML, save_anyway: anyway ? 1 : 0 }) })).json();
    btn.disabled = false; btn.textContent = t('common.save');
    if (!d.success && d.privacy) {
        if (confirm(ka('chats_privacy', { found: d.privacy.join(', ') }))) kaImproveSave(true);
        return;
    }
    if (!d.success) { alert(d.error || ka('save_failed')); return; }
    kaCloseModal();
    alert(ka('improve_saved', { v: d.version }));
    kaLoadChats();
}

async function kaLoad() {
    if (kaStatus === 'chats') { kaLoadChats(); return; }
    const res = await fetch(API + 'gap_clusters.php?status=' + encodeURIComponent(kaStatus));
    const data = await res.json();
    const list = document.getElementById('kaList');

    if (!data.success) {
        list.innerHTML = '<div class="ka-empty">' + esc(data.error || ka('load_failed')) + '</div>';
        return;
    }
    if (data.needs_db_verify) {
        document.getElementById('kaSayText').textContent = data.summary;
        list.innerHTML = '';
        return;
    }

    renderClusters(data.clusters || []);
    if (data.last_run) {
        document.getElementById('kaSayMeta').textContent = ka('last_looked', { date: kaFmtDate(data.last_run) });
    }
}

function renderClusters(clusters) {
    const list = document.getElementById('kaList');
    if (!clusters.length) {
        list.innerHTML = '<div class="ka-empty">' + (
            kaStatus === 'open'      ? ka('empty_open') :
            kaStatus === 'written'   ? ka('empty_written') :
                                       ka('empty_dismissed')
        ) + '</div>';
        return;
    }

    list.innerHTML = clusters.map(c => {
        const span = (c.first_ticket_datetime && c.last_ticket_datetime)
            ? kaFmtDate(c.first_ticket_datetime) + ' – ' + kaFmtDate(c.last_ticket_datetime) : '';

        const evidence = (c.tickets || []).map(t =>
            '<li><a href="<?php echo BASE_URL; ?>tickets/?ticket_id=' + t.ticket_id + '" target="_blank">' +
            esc(t.ticket_ref) + '</a> — ' + esc(t.subject) + '</li>').join('');

        let actions = '';
        if (c.status === 'open') {
            actions = '<button class="ka-btn ka-btn-primary" onclick="kaDraft(' + c.id + ', ' + JSON.stringify(c.label).replace(/"/g, '&quot;') + ')">' + esc(ka('draft')) + '</button>' +
                      '<button class="ka-btn" onclick="kaDismiss(' + c.id + ', false)">' + esc(ka('dismiss')) + '</button>';
        } else if (c.status === 'dismissed') {
            actions = '<button class="ka-btn" onclick="kaDismiss(' + c.id + ', true)">' + esc(ka('restore')) + '</button>';
        } else if (c.status === 'written' && c.article_id) {
            actions = '<a class="ka-btn" href="<?php echo BASE_URL; ?>knowledge/?article=' + c.article_id + '">' + esc(ka('open_article')) + '</a>';
        }

        // "asked N times" is the headline because it is the only part that is a
        // fact rather than a judgement.
        return '<div class="ka-card">' +
            '<div class="ka-card-top">' +
              '<div>' +
                '<h3>' + esc(c.label) + '</h3>' +
                '<div class="ka-count">' + (Number(c.ticket_count) === 1 ? ka('asked_one') : ka('asked_many', { n: c.ticket_count })) +
                  (span ? ' &middot; ' + esc(span) : '') +
                  (c.status === 'written' && c.article_title
                     ? ' &middot; ' + ka('written_up_as', { title: esc(c.article_title) }) +
                       (Number(c.is_published) === 0 ? ' ' + esc(ka('still_draft')) : '') : '') +
                '</div>' +
              '</div>' +
              '<div class="ka-actions">' + actions + '</div>' +
            '</div>' +
            (evidence ? '<details class="ka-evidence"><summary>' + esc(ka('show_tickets')) + '</summary><ul>' + evidence + '</ul></details>' : '') +
        '</div>';
    }).join('');
}

function kaTab(status, el) {
    kaStatus = status;
    document.querySelectorAll('.ka-tab').forEach(t => t.classList.remove('active'));
    el.classList.add('active');
    kaLoad();
}

/* ---------------------------------------------------------------- *
 * Running the analysis — embed in batches, then cluster
 * ---------------------------------------------------------------- */
async function kaPost(action, extra) {
    const res = await fetch(API + 'analyse_gaps.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(Object.assign({ action }, extra || {}))
    });
    return res.json();
}

async function kaRun() {
    const btn = document.getElementById('kaRun');
    const say = document.getElementById('kaSayText');
    const bar = document.getElementById('kaProgress');
    const fill = document.getElementById('kaProgressBar');
    if (btn) { btn.disabled = true; btn.textContent = ka('reading'); }

    try {
        const st = await kaPost('status');
        if (!st.success) { say.textContent = st.error || ka('start_failed'); return; }

        if (!st.tickets) {
            say.textContent = ka('no_tickets', { days: st.lookback_days });
            return;
        }

        // Embedding is the slow, paid part. Show honest progress rather than a
        // spinner that says nothing about how long this will take.
        if (st.remaining > 0) {
            bar.style.display = 'block';
            const total = st.tickets;
            let remaining = st.remaining;
            while (remaining > 0) {
                say.textContent = ka('reading_n', { done: total - remaining, total: total });
                fill.style.width = Math.round(((total - remaining) / total) * 100) + '%';
                const r = await kaPost('embed', { batch: 20 });
                if (!r.success) { say.textContent = r.error || ka('stopped_early'); break; }
                if (r.stalled) {
                    say.textContent = ka('read_failed_embed');   // GH #449
                    bar.style.display = 'none';
                    return;
                }
                remaining = r.remaining;
            }
            fill.style.width = '100%';
        }

        say.textContent = ka('clustering');
        const c = await kaPost('cluster');
        bar.style.display = 'none';
        if (!c.success) { say.textContent = c.error || ka('finish_failed'); return; }

        say.textContent = c.message;
        document.getElementById('kaSayMeta').textContent =
            c.mode === 'wording'
                ? ka('wording_mode_embed')   // GH #449
                : '';
        kaStatus = 'open';
        document.querySelectorAll('.ka-tab').forEach(t => t.classList.toggle('active', t.dataset.status === 'open'));
        kaLoad();
    } finally {
        if (btn) { btn.disabled = false; btn.textContent = ka('run'); }
    }
}

/* ---------------------------------------------------------------- *
 * Dismissing
 * ---------------------------------------------------------------- */
async function kaDismiss(clusterId, undo) {
    const res = await fetch(API + 'gap_dismiss.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ cluster_id: clusterId, undo: !!undo })
    });
    const data = await res.json();
    if (!data.success) { alert(data.error || ka('update_failed')); return; }
    kaLoad();
}

/* ---------------------------------------------------------------- *
 * Drafting — the streaming write-up
 * ---------------------------------------------------------------- */
function kaCloseModal() {
    document.getElementById('kaModal').classList.remove('open');
    document.querySelector('#kaModal .ka-modal-box').classList.remove('ka-wide');
    kaCtx = null;
}

function kaDraft(clusterId, label) {
    kaCtx = { clusterId, label };
    document.getElementById('kaModalTitle').textContent = label;
    document.getElementById('kaModalStatus').textContent = ka('reading_best');
    document.getElementById('kaModalContent').innerHTML = '';
    document.getElementById('kaModalFoot').innerHTML = '';
    document.getElementById('kaModal').classList.add('open');
    kaStream({ cluster_id: clusterId });
}

function kaRetryWithAnswers() {
    const answers = Array.from(document.querySelectorAll('.ka-q')).map(q => {
        const label = q.querySelector('label').textContent;
        const val = q.querySelector('textarea').value.trim();
        return val ? ('Q: ' + label + '\nA: ' + val) : '';
    }).filter(Boolean).join('\n\n');

    if (!answers) { alert(ka('answer_one')); return; }

    document.getElementById('kaModalStatus').textContent = ka('writing_up');
    document.getElementById('kaModalContent').innerHTML = '';
    document.getElementById('kaModalFoot').innerHTML = '';
    kaStream(kaCtx.clusterId ? { cluster_id: kaCtx.clusterId, answers } : { ticket_id: kaCtx.ticketId, answers });
}

/**
 * Stream the write-up. The first line of the model's response is a verdict, and
 * the server holds it back and sends it as its own event — so nothing is
 * rendered until we know whether we are showing an article or a refusal.
 */
async function kaStream(payload) {
    kaDraftHtml = '';
    const statusEl = document.getElementById('kaModalStatus');
    const contentEl = document.getElementById('kaModalContent');
    const footEl = document.getElementById('kaModalFoot');
    let verdict = null;
    let buffer = '';

    let res;
    try {
        res = await fetch(API + 'writeup_stream.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
    } catch (e) {
        statusEl.textContent = ka('unreachable');
        return;
    }

    const reader = res.body.getReader();
    const decoder = new TextDecoder();
    let sseBuf = '';

    const handle = (event, data) => {
        if (event === 'error') {
            statusEl.textContent = data.message || t('common.error_generic');
            return;
        }
        if (event === 'verdict') {
            verdict = data.verdict;
            statusEl.textContent = verdict === 'article'
                ? ka('writing_up')
                : ka('not_enough_yet');
            contentEl.innerHTML = verdict === 'article'
                ? '<div class="ka-preview" id="kaPreview"></div>'
                : '<div class="ka-refusal" id="kaRefusal"></div>';
            return;
        }
        if (event === 'text') {
            buffer += (data.delta || '');
            if (verdict === 'article') {
                kaDraftHtml = buffer;
                // Model output is not user input, but it is still untrusted text
                // being assigned to innerHTML — it goes through the one shared
                // sanitiser like every other HTML in the product.
                const p = document.getElementById('kaPreview');
                if (p) p.innerHTML = safeHtmlFragment(buffer);
            } else {
                const r = document.getElementById('kaRefusal');
                if (r) r.textContent = buffer;
            }
            return;
        }
        if (event === 'done') {
            kaFinish(data);
        }
    };

    // eslint-disable-next-line no-constant-condition
    while (true) {
        const { done, value } = await reader.read();
        if (done) break;
        sseBuf += decoder.decode(value, { stream: true });
        const chunks = sseBuf.split('\n\n');
        sseBuf = chunks.pop();
        chunks.forEach(chunk => {
            const ev = (chunk.match(/^event: (.+)$/m) || [])[1];
            const dm = (chunk.match(/^data: (.+)$/m) || [])[1];
            if (!ev || !dm) return;
            try { handle(ev, JSON.parse(dm)); } catch (e) { /* partial frame */ }
        });
    }
}

function kaFinish(data) {
    const statusEl = document.getElementById('kaModalStatus');
    const contentEl = document.getElementById('kaModalContent');
    const footEl = document.getElementById('kaModalFoot');

    if (data.verdict === 'article') {
        statusEl.textContent = ka('draft_ready', { ref: data.ticket_ref });
        contentEl.insertAdjacentHTML('beforeend',
            '<div class="ka-draft-note">' + esc(ka('draft_note')) + '</div>');
        footEl.innerHTML =
            '<button class="ka-btn" onclick="kaCloseModal()">' + esc(t('common.cancel')) + '</button>' +
            '<button class="ka-btn ka-btn-primary" id="kaSaveBtn" onclick="kaSaveDraft()">' + esc(ka('save_draft')) + '</button>';
        return;
    }

    // A refusal, with the questions that would turn it into an article.
    statusEl.textContent = ka('refused');
    const refusal = document.getElementById('kaRefusal');
    if (refusal) {
        refusal.innerHTML = '<p>' + esc(data.explanation || ka('refused_why')) + '</p>';
    }
    if ((data.questions || []).length) {
        contentEl.insertAdjacentHTML('beforeend',
            '<p style="font-size:var(--font-size-md, 13px);color:var(--text-muted);margin:0 0 14px;">' +
            esc(ka('refused_ask')) + '</p>' +
            data.questions.map(q =>
                '<div class="ka-q"><label>' + esc(q) + '</label><textarea></textarea></div>').join(''));
        footEl.innerHTML =
            '<button class="ka-btn" onclick="kaCloseModal()">' + esc(t('common.close')) + '</button>' +
            '<button class="ka-btn ka-btn-primary" onclick="kaRetryWithAnswers()">' + esc(ka('try_again')) + '</button>';
    } else {
        footEl.innerHTML = '<button class="ka-btn" onclick="kaCloseModal()">' + esc(t('common.close')) + '</button>';
    }
}

async function kaSaveDraft() {
    const btn = document.getElementById('kaSaveBtn');
    if (btn) { btn.disabled = true; btn.textContent = t('common.saving'); }

    // The <h1> the model opened with is the title; the rest is the body.
    const tmp = document.createElement('div');
    tmp.innerHTML = safeHtmlFragment(kaDraftHtml);
    const h1 = tmp.querySelector('h1');
    const title = h1 ? h1.textContent.trim() : (kaCtx && kaCtx.label) || ka('untitled');
    if (h1) h1.remove();

    const res = await fetch(API + 'writeup_save.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            title,
            body_html: tmp.innerHTML,
            cluster_id: kaCtx ? (kaCtx.clusterId || 0) : 0,
            ticket_id: kaCtx ? (kaCtx.ticketId || 0) : 0,
            conversation_id: kaCtx ? (kaCtx.conversationId || 0) : 0,
            save_anyway: kaSaveAnyway ? 1 : 0
        })
    });
    const data = await res.json();
    kaSaveAnyway = false;
    // A draft from a web chat with what looks like personal details: say what, and save
    // only if the analyst confirms they are fine (a support address, say).
    if (!data.success && data.privacy) {
        if (btn) { btn.disabled = false; btn.textContent = ka('save_draft'); }
        if (confirm(ka('chats_privacy', { found: data.privacy.join(', ') }))) { kaSaveAnyway = true; kaSaveDraft(); }
        return;
    }
    if (!data.success) {
        if (btn) { btn.disabled = false; btn.textContent = ka('save_draft'); }
        alert(data.error || ka('save_failed'));
        return;
    }
    kaCloseModal();
    kaStatus = 'open';
    kaLoad();
    window.open('<?php echo BASE_URL; ?>knowledge/?article=' + data.article_id + '&edit=1', '_blank');
}

/* ---------------------------------------------------------------- *
 * Boot
 * ---------------------------------------------------------------- */
(async function init() {
    kaChatsInit();
    await kaLoad();
    // The status call sits behind the same capability as running the analysis,
    // so don't make it for someone who could only be told "no".
    if (!CAN_ANALYSE) {
        const has = document.getElementById('kaList').querySelector('.ka-card');
        if (!has) {
            document.getElementById('kaSayText').textContent = ka('nothing_yet_readonly');
        }
        return;
    }
    try {
        const st = await kaPost('status');
        if (st.success) {
            const el = document.getElementById('kaSayText');
            const has = document.getElementById('kaList').querySelector('.ka-card');
            if (!has) {
                el.textContent = st.tickets
                    ? ka('unread_tickets', { n: st.tickets, days: st.lookback_days })
                      + (CAN_ANALYSE ? ' ' + ka('press_run') : '')
                    : ka('none_to_read', { days: st.lookback_days });
            }
        }
    } catch (e) { /* the list still works without the status line */ }
})();
</script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
