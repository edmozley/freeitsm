<?php
/**
 * Talk - ask FreeITSM anything, by voice or by typing (voice assistant stage 2, Ed's idea;
 * wiki Voice-Assistant-Design). The page is the conversation; api/talk/ask.php answers with the
 * shared tools (includes/talk.php). Nothing said is kept by FreeITSM: the conversation lives
 * here, in the page, and is sent back with each question.
 *
 * Speech: the browser's own speech recognition (when System -> Talk allows it) and its own
 * voices to read answers aloud. Hands-free listens again after each answer - for the car.
 */
session_start();
require_once '../config.php';
require_once '../includes/functions.php';
require_once '../includes/i18n.php';
require_once '../includes/timezone.php';
require_once '../includes/theme.php';
require_once '../includes/talk_live.php';
I18n::initFromSession();
Tz::init();

if (!isset($_SESSION['analyst_id'])) {
    header('Location: ../auth/login.php');
    exit;
}
$path_prefix = '../';
$translationNamespaces = ['common', 'talk'];
$conn = connectToDatabase();
$analystId = (int)$_SESSION['analyst_id'];
$allowed = talkAllowed($conn, $analystId);
// Stage 2b: OpenAI live voice replaces the browser's speech when System -> Talk chooses it.
$live = $allowed && talkMode($conn) === 'live';
$speech = $allowed && !$live && talkSpeechInput($conn);
$first = trim(explode(' ', (string)($_SESSION['analyst_name'] ?? ''))[0] ?? '');
$h = fn(string $k, array $p = []) => htmlspecialchars(t('talk.' . $k, $p));
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(t('talk.title')); ?> - FreeITSM</title>
    <link rel="stylesheet" href="../assets/css/theme.css?v=31">
    <link rel="stylesheet" href="../assets/css/inbox.css?v=98">
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <script src="../assets/js/i18n.js?v=4"></script>
    <style>
        body { --accent: var(--talk-accent, #4338ca); --on-accent: var(--talk-on-accent, #fff); }
        .tk-page { height: calc(100vh - 64px); display: flex; flex-direction: column; max-width: 820px; margin: 0 auto; padding: var(--space-4, 16px) var(--space-5, 20px) var(--space-3, 12px); box-sizing: border-box; }
        .tk-intro { font-size: var(--font-size-md, 13px); color: var(--text-muted); line-height: 1.5; margin: 0 0 var(--space-1, 4px); }
        .tk-ro { font-size: var(--font-size-sm, 12px); color: var(--text-muted); margin: 0 0 var(--space-3, 12px); }
        .tk-log { flex: 1; min-height: 0; overflow-y: auto; padding: var(--space-1, 4px) 2px var(--space-3, 12px); }
        .tk-msg { max-width: 85%; margin: var(--space-2, 8px) 0; padding: 10px 14px; border-radius: 14px; font-size: var(--font-size-lg, 14px); line-height: 1.55; white-space: pre-wrap; word-wrap: break-word; }
        .tk-me { margin-left: auto; background: var(--accent); color: var(--on-accent); border-bottom-right-radius: var(--radius-sm, 4px); }
        .tk-ai { background: var(--surface); border: 1px solid var(--border); color: var(--text); border-bottom-left-radius: var(--radius-sm, 4px); }
        .tk-ai a { color: var(--accent); font-weight: 600; }
        .tk-meta { font-size: var(--font-size-xs, 11px); color: var(--text-muted); margin-top: 6px; white-space: normal; }
        .tk-err { background: var(--danger-bg); border-color: var(--danger-border); color: var(--danger-text); }
        .tk-wait { color: var(--text-muted); font-style: italic; }
        .tk-examples { display: flex; flex-wrap: wrap; gap: var(--space-2, 8px); margin: 10px 0; }
        .tk-chip { padding: 7px var(--space-3, 12px); border-radius: var(--radius-pill, 999px); border: 1px solid var(--border); background: var(--surface); color: var(--text); cursor: pointer; font-size: var(--font-size-md, 13px); }
        .tk-chip:hover { border-color: var(--accent); }
        .tk-compose { display: flex; gap: 10px; align-items: center; padding-top: 10px; border-top: 1px solid var(--border); }
        .tk-mic { flex: none; width: 64px; height: 64px; border-radius: 50%; border: none; cursor: pointer; background: var(--accent); color: var(--on-accent);
                  display: flex; align-items: center; justify-content: center; box-shadow: 0 2px 8px rgba(0,0,0,.18); }
        .tk-mic.tk-on { background: var(--danger-text); animation: tk-pulse 1.2s ease-in-out infinite; }
        .tk-mic.tk-call-on { background: var(--danger-text); }
        .tk-status { font-size: var(--font-size-md, 13px); color: var(--text-muted); margin: 6px 0 0; min-height: 1.2em; }
        @keyframes tk-pulse { 50% { transform: scale(1.06); } }
        @media (prefers-reduced-motion: reduce) { .tk-mic.tk-on { animation: none; } }
        .tk-input { flex: 1; min-width: 0; padding: var(--space-3, 12px) 14px; border: 1px solid var(--border); border-radius: var(--radius-xl, 10px); background: var(--surface); color: var(--text); font-size: var(--font-size-lg, 14px); }
        .tk-send { padding: 11px 18px; border-radius: var(--radius-xl, 10px); border: none; background: var(--accent); color: var(--on-accent); font-weight: 600; cursor: pointer; font-size: var(--font-size-md, 13px); }
        .tk-send:disabled { opacity: .5; cursor: progress; }
        .tk-opts { display: flex; flex-wrap: wrap; gap: 6px 18px; align-items: center; margin-top: var(--space-2, 8px); font-size: var(--font-size-sm, 12px); color: var(--text-muted); }
        .tk-opts label { display: inline-flex; gap: 6px; align-items: center; cursor: pointer; }
        .tk-opts button { margin-left: auto; background: none; border: none; color: var(--text-muted); cursor: pointer; text-decoration: underline; font-size: var(--font-size-sm, 12px); }
        .tk-note { font-size: var(--font-size-xs, 11px); color: var(--text-muted); margin-top: 6px; }
        .tk-off { margin: 40px auto; max-width: 520px; text-align: center; color: var(--text-muted); font-size: var(--font-size-lg, 14px); }
        @media (max-width: 600px) { .tk-page { padding: 10px 10px var(--space-2, 8px); } .tk-msg { max-width: 92%; } .tk-mic { width: 56px; height: 56px; } }
    </style>
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>
<main class="tk-page">
<?php if (!$allowed): ?>
    <p class="tk-off"><?php echo $h('not_on'); ?></p>
<?php else: ?>
    <p class="tk-intro"><?php echo $h('intro'); ?></p>
    <p class="tk-ro"><?php echo $h('readonly'); ?></p>
    <div class="tk-log" id="tkLog" aria-live="polite">
        <div class="tk-msg tk-ai"><?php echo $h('greeting', ['name' => $first !== '' ? $first : t('talk.title')]); ?></div>
        <div class="tk-examples" id="tkExamples">
            <?php for ($i = 1; $i <= 4; $i++): ?><button type="button" class="tk-chip" data-ask="<?php echo $h('example' . $i); ?>"><?php echo $h('example' . $i); ?></button><?php endfor; ?>
        </div>
    </div>
    <div class="tk-compose">
        <?php if ($speech): ?>
        <button type="button" class="tk-mic" id="tkMic" title="<?php echo $h('speak'); ?>" aria-label="<?php echo $h('speak'); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"></path><path d="M19 10v2a7 7 0 0 1-14 0v-2"></path><line x1="12" y1="19" x2="12" y2="23"></line><line x1="8" y1="23" x2="16" y2="23"></line></svg>
        </button>
        <?php endif; ?>
        <?php if ($live): ?>
        <button type="button" class="tk-mic" id="tkCall" title="<?php echo $h('call'); ?>" aria-label="<?php echo $h('call'); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z"></path></svg>
        </button>
        <?php endif; ?>
        <input type="text" class="tk-input" id="tkInput" placeholder="<?php echo $h('placeholder'); ?>" aria-label="<?php echo $h('placeholder'); ?>" maxlength="2000" autocomplete="off">
        <button type="button" class="tk-send" id="tkSend"><?php echo $h('send'); ?></button>
    </div>
    <div class="tk-opts">
        <label><input type="checkbox" id="tkAloud"> <?php echo $h('read_aloud'); ?></label>
        <?php if ($speech): ?><label><input type="checkbox" id="tkHands"> <?php echo $h('hands_free'); ?></label><?php endif; ?>
        <button type="button" id="tkClear"><?php echo $h('clear'); ?></button>
    </div>
    <?php if ($speech): ?><p class="tk-note" id="tkSpeechNote"><?php echo $h('speech_note'); ?></p><?php endif; ?>
    <?php if ($live): ?><p class="tk-status" id="tkCallStatus"><?php echo $h('call_hint'); ?></p><p class="tk-note"><?php echo $h('live_note'); ?></p><?php endif; ?>
<?php endif; ?>
</main>
<?php if ($allowed): ?>
<script>
(function () {
    const API = '<?php echo BASE_URL; ?>api/talk/ask.php';
    const TICKET_URL = '<?php echo BASE_URL; ?>tickets/?ticket_id=';
    const ARTICLE_URL = '<?php echo BASE_URL; ?>knowledge/?article=';
    const tk = (k, p) => t('talk.' + k, p);
    const log = document.getElementById('tkLog'), input = document.getElementById('tkInput'), send = document.getElementById('tkSend');
    const aloud = document.getElementById('tkAloud'), hands = document.getElementById('tkHands'), mic = document.getElementById('tkMic');
    let history = [];      // the conversation - in this page only; FreeITSM keeps no transcript
    let busy = false;

    // Personal choices, remembered in this browser only.
    aloud.checked = localStorage.getItem('talk.aloud') === '1';
    aloud.addEventListener('change', () => { localStorage.setItem('talk.aloud', aloud.checked ? '1' : '0'); if (!aloud.checked) speechSynthesis.cancel(); });
    if (hands) {
        hands.checked = localStorage.getItem('talk.hands') === '1';
        hands.addEventListener('change', () => { localStorage.setItem('talk.hands', hands.checked ? '1' : '0'); if (hands.checked) { aloud.checked = true; localStorage.setItem('talk.aloud', '1'); } });
    }

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    function add(cls, html) {
        const d = document.createElement('div');
        d.className = 'tk-msg ' + cls;
        d.innerHTML = html;
        log.appendChild(d);
        log.scrollTop = log.scrollHeight;
        return d;
    }
    // The answer as text, with the tickets it names (ones this person may open) as links by id.
    function answerHtml(text, tickets, articles) {
        let html = esc(text);
        // "article 15" - linked when the server says this person may read it.
        const ok = new Set((articles || []).map(a => String(a.id)));
        html = html.replace(/\b(article\s+#?)(\d+)\b/gi, (m, pre, id) => ok.has(id) ? '<a href="' + ARTICLE_URL + id + '" target="_blank" rel="noopener">' + pre + id + '</a>' : m);
        (tickets || []).forEach(tc => {
            const n = esc(tc.number).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            html = html.replace(new RegExp('\\b' + n + '\\b', 'g'), '<a href="' + TICKET_URL + encodeURIComponent(tc.id) + '" target="_blank" rel="noopener">' + esc(tc.number) + '</a>');
        });
        return html;
    }

    window.tkTranscript = { add, esc };   // the live-voice script below writes into the same transcript

    async function ask(q) {
        q = (q || '').trim();
        if (!q || busy) return;
        busy = true; send.disabled = true;
        const ex = document.getElementById('tkExamples'); if (ex) ex.remove();
        add('tk-me', esc(q));
        const wait = add('tk-ai tk-wait', esc(tk('thinking')));
        input.value = '';
        try {
            const r = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ question: q, history }) });
            const d = await r.json();
            wait.remove();
            if (!d.success) { add('tk-ai tk-err', esc(d.error || tk('error'))); speak(d.error || tk('error')); return; }
            const names = (d.tools || []).map(n => { const k = 'talk.tool.' + n, v = t(k); return v === k ? n : v; });
            add('tk-ai', answerHtml(d.answer, d.tickets, d.articles) + (names.length ? '<div class="tk-meta">' + esc(tk('checked', { tools: names.join(', ') })) + '</div>' : ''));
            history.push({ role: 'user', content: q }, { role: 'assistant', content: d.answer });
            history = history.slice(-20);
            speak(d.answer);
        } catch (e) {
            wait.remove();
            add('tk-ai tk-err', esc(tk('error')));
        } finally {
            busy = false; send.disabled = false;
            if (!mic) input.focus();
        }
    }

    /* Reading aloud: the browser's own voices, nothing sent anywhere. Hands-free listens
       again when it has finished speaking. */
    function speak(text) {
        if (!aloud.checked || !('speechSynthesis' in window)) { if (hands && hands.checked) listen(); return; }
        speechSynthesis.cancel();
        const u = new SpeechSynthesisUtterance(text);
        u.lang = document.documentElement.lang || 'en';
        u.onend = () => { if (hands && hands.checked) listen(); };
        speechSynthesis.speak(u);
    }

    /* Listening: the browser's speech recognition (System -> Talk can switch the button off). */
    const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    let rec = null, listening = false;
    function listen() {
        if (!mic || listening || busy) return;
        if (!SR) { add('tk-ai tk-err', esc(tk('no_speech'))); return; }
        speechSynthesis.cancel();
        rec = new SR();
        rec.lang = navigator.language && navigator.language.toLowerCase().startsWith((document.documentElement.lang || 'en').toLowerCase()) ? navigator.language : (document.documentElement.lang || 'en');
        rec.interimResults = true;
        rec.continuous = false;
        let final = '';
        rec.onstart = () => { listening = true; mic.classList.add('tk-on'); mic.title = tk('stop'); input.placeholder = tk('listening'); };
        rec.onresult = e => {
            let interim = '';
            for (let i = e.resultIndex; i < e.results.length; i++) {
                if (e.results[i].isFinal) final += e.results[i][0].transcript; else interim += e.results[i][0].transcript;
            }
            input.value = (final + interim).trim();
        };
        rec.onerror = e => {
            if (e.error === 'not-allowed' || e.error === 'service-not-allowed') { if (hands) hands.checked = false; add('tk-ai tk-err', esc(tk('mic_blocked'))); }
        };
        rec.onend = () => {
            listening = false; mic.classList.remove('tk-on'); mic.title = tk('speak'); input.placeholder = tk('placeholder');
            if (final.trim()) ask(final);
        };
        rec.start();
    }
    if (mic) {
        if (!SR) { mic.disabled = true; mic.title = tk('no_speech'); }
        mic.addEventListener('click', () => { if (listening && rec) rec.stop(); else listen(); });
    }

    send.addEventListener('click', () => ask(input.value));
    input.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); ask(input.value); } });
    log.addEventListener('click', e => { const c = e.target.closest('[data-ask]'); if (c) ask(c.dataset.ask); });
    document.getElementById('tkClear').addEventListener('click', () => {
        history = []; speechSynthesis.cancel();
        [...log.querySelectorAll('.tk-msg')].slice(1).forEach(m => m.remove());
    });
})();
</script>
<?php endif; ?>
<?php if ($live): ?>
<script>
/* Stage 2b - OpenAI live voice over WebRTC (includes/talk_live.php). The browser sends its offer
   to OUR server, which calls OpenAI with the key and the session and returns the answer; the
   sound flows straight between the browser and OpenAI. Tool calls arrive on the data channel
   and are run on our server, as this person (api/talk/live.php action=tool). */
(function () {
    const API = '<?php echo BASE_URL; ?>api/talk/live.php';
    const tk = (k, p) => t('talk.' + k, p);
    const { add, esc } = window.tkTranscript;
    const btn = document.getElementById('tkCall'), status = document.getElementById('tkCallStatus');
    let pc = null, dc = null, stream = null, audio = null, beat = null, lastBeat = 0, family = 'realtime', busyTools = 0;
    let liveUser = null, liveBot = null;   // gpt-live: the bubbles its transcript deltas grow
    const post = (body) => fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(r => r.json());
    const say = (k, p) => { status.textContent = tk(k, p); };
    const send = (ev) => { if (dc && dc.readyState === 'open') dc.send(JSON.stringify(ev)); };

    async function start() {
        btn.disabled = true; say('call_connecting');
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        } catch (e) { btn.disabled = false; say('mic_blocked'); return; }
        pc = new RTCPeerConnection();
        audio = new Audio(); audio.autoplay = true;
        pc.ontrack = e => { audio.srcObject = e.streams[0]; };
        stream.getTracks().forEach(tr => pc.addTrack(tr, stream));
        dc = pc.createDataChannel('oai-events');
        dc.onmessage = e => { try { onEvent(JSON.parse(e.data)); } catch (x) { console.warn('[talk live]', x); } };
        pc.onconnectionstatechange = () => { if (['failed', 'closed', 'disconnected'].includes(pc && pc.connectionState)) stop(tk('call_dropped')); };
        try {
            const offer = await pc.createOffer();
            await pc.setLocalDescription(offer);
            const d = await post({ action: 'connect', sdp: offer.sdp });
            if (!d.success) { stop(d.error || tk('error')); return; }
            family = d.family;
            await pc.setRemoteDescription({ type: 'answer', sdp: d.sdp });
        } catch (e) { stop(tk('error')); return; }
        btn.disabled = false; btn.classList.add('tk-call-on'); btn.title = tk('hang_up'); btn.setAttribute('aria-label', tk('hang_up'));
        say('call_on');
        lastBeat = Date.now();
        beat = setInterval(async () => {
            const secs = Math.round((Date.now() - lastBeat) / 1000); lastBeat = Date.now();
            const r = await post({ action: 'beat', seconds: secs }).catch(() => null);
            if (r && r.success && r.seconds_left <= 0) stop(tk('call_limit'));
        }, 30000);
    }

    function stop(why) {
        if (beat) { clearInterval(beat); beat = null; post({ action: 'beat', seconds: Math.round((Date.now() - lastBeat) / 1000) }).catch(() => {}); }
        try { if (dc) dc.close(); } catch (e) {}
        try { if (pc) pc.close(); } catch (e) {}
        if (stream) stream.getTracks().forEach(tr => tr.stop());
        pc = dc = stream = null; liveUser = liveBot = null;
        btn.disabled = false; btn.classList.remove('tk-call-on'); btn.title = tk('call'); btn.setAttribute('aria-label', tk('call'));
        status.textContent = why || tk('call_hint');
    }

    // Runs a tool the model asked for - on our server, as this person - and returns its text.
    async function runTool(name, args) {
        busyTools++; say('call_checking');
        try {
            const r = await post({ action: 'tool', name, arguments: typeof args === 'string' ? args : JSON.stringify(args || {}) });
            return r.success ? r.output : (r.error || 'That lookup failed.');
        } catch (e) { return 'That lookup failed.'; }
        finally { if (--busyTools === 0 && pc) say('call_on'); }
    }

    async function onEvent(ev) {
        switch (ev.type) {
            /* gpt-realtime: it calls the tools itself. */
            case 'response.done': {
                const calls = ((ev.response && ev.response.output) || []).filter(o => o.type === 'function_call');
                if (!calls.length) break;
                for (const c of calls) {
                    const output = await runTool(c.name, c.arguments);
                    send({ type: 'conversation.item.create', item: { type: 'function_call_output', call_id: c.call_id, output } });
                }
                send({ type: 'response.create' });
                break;
            }
            case 'conversation.item.input_audio_transcription.completed':
                if (ev.transcript) add('tk-me', esc(ev.transcript));
                break;
            case 'response.output_audio_transcript.done':
                if (ev.transcript) add('tk-ai', esc(ev.transcript));
                break;

            /* gpt-live: a voice that talks; its backend model (delegation) calls the tools. */
            case 'session.input_transcript.delta':
                liveBot = null;
                if (!liveUser) liveUser = add('tk-me', '');
                liveUser.textContent += ev.delta || '';
                break;
            case 'session.output_transcript.delta':
                liveUser = null;
                if (!liveBot) liveBot = add('tk-ai', '');
                liveBot.textContent += ev.delta || '';
                break;
            case 'response.event': {
                const inner = ev.event || {};
                if (inner.type === 'response.output_item.done' && inner.item && inner.item.type === 'function_call') {
                    const output = await runTool(inner.item.name, inner.item.arguments);
                    send({ type: 'response.item.create', delegation_id: ev.delegation_id, item: { type: 'function_call_output', call_id: inner.item.call_id, output } });
                    send({ type: 'response.create', delegation_id: ev.delegation_id });
                }
                break;
            }

            case 'error':
                add('tk-ai tk-err', esc((ev.error && ev.error.message) || tk('error')));
                break;
            default:
                // Everything else is the call's own housekeeping - kept in the console for diagnosis.
                if (window.TALK_DEBUG) console.debug('[talk live]', ev.type, ev);
        }
    }

    btn.addEventListener('click', () => { if (pc) stop(); else start(); });
    window.addEventListener('beforeunload', () => { if (pc) stop(); });
    window.TALK_LIVE = { start, stop, onEvent };   // for diagnosis from the console (set window.TALK_DEBUG = true to log every event)
})();
</script>
<?php endif; ?>
</body>
</html>
