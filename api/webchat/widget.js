/*
 * FreeITSM web chat widget loader.
 *
 * Dropped onto any website via the embed snippet:
 *   <script src=".../api/webchat/widget.js" data-freeitsm-widget="wc_..."></script>
 *
 * It reads its own key + API base from the script tag, pulls the widget's look-and-feel
 * from config.php, and renders a floating launcher + chat panel inside a Shadow DOM (so
 * the host site's CSS can't touch it and vice-versa). Messages go to send.php; analyst
 * replies arrive by polling poll.php. The per-conversation token lives in sessionStorage,
 * so a page navigation within the visit keeps the same chat.
 *
 * Vanilla JS, no dependencies, no cookies.
 */
(function () {
    'use strict';

    var self = document.currentScript || document.querySelector('script[data-freeitsm-widget]');
    if (!self || self.__freeitsmInit) { return; }
    self.__freeitsmInit = true;

    var KEY = self.getAttribute('data-freeitsm-widget');
    if (!KEY) { return; }

    // .../api/webchat/widget.js  ->  .../api/webchat/
    var BASE = self.src.replace(/widget\.js(\?.*)?$/, '');
    var STORE_KEY = 'freeitsm_wc_' + KEY;

    var cfg = null;
    var token = null;
    try { token = sessionStorage.getItem(STORE_KEY); } catch (e) { token = null; }
    var lastId = 0;
    var pollTimer = null;
    var pollInFlight = false;
    var sendInFlight = false;
    var typingTimer = null;
    var opened = false;
    var started = false;      // conversation created (have a token) and chat view shown
    var closed = false;
    // GH #580: true once a person has been asked for or has joined (poll.php's handed_off).
    // From then on the AI says nothing, so the visitor must not see its typing dots.
    var handedOff = false;
    // GH #605: the AI's offer to end the chat is shown once, as a button under its answer.
    var endOfferShown = false;

    /** The full address of one of the web chat endpoints, next to this script. */
    function api(path) { return BASE + path; }

    /** Escapes text for safe use inside HTML. */
    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    // ---- formatting (GH #605) ---------------------------------------------
    // TRAP: everything is ESCAPED FIRST (esc), and only the tags below are added back -
    // never the visitor's or the AI's own markup. Links are http/https only (no
    // javascript:, data:, relative paths) and open in a new tab, so the chat stays open.
    // This widget runs on other people's websites and anyone can type into it.

    /** A safe link to an http(s) address, opening in a new tab. Both arguments are already escaped. */
    function linkHtml(href, text) {
        return '<a href="' + href + '" target="_blank" rel="noopener noreferrer nofollow">' + text + '</a>';
    }

    /**
     * Inline formatting on ESCAPED text: `code`, [text](https://...), bare https:// links,
     * **bold** / __bold__ and *italic* / _italic_. Code and links are set aside first so
     * nothing inside them is formatted again.
     */
    function inlineMd(s, withEmphasis) {
        var keep = [];
        function hold(html) { keep.push(html); return '\u0000' + (keep.length - 1) + '\u0000'; }
        if (withEmphasis) {
            // GH #605: ![description](picture:REF) - a Knowledge picture the server chose for this
            // answer: REF is N (a stored picture) or eA-HASH (one embedded in article A, which
            // is every picture added in the editor). Drawn as a slot; loadPictures() fetches it
            // through image.php with the token.
            s = s.replace(/!\[([^\]\n]*)\]\(picture:(\d{1,10}|e\d{1,10}-[0-9a-f]{40})\)/g, function (m, alt, id) {
                return hold('<span class="pic" data-pic="' + id + '" data-alt="' + alt + '"><span class="pic-alt">' + (alt || 'Picture') + '</span></span>');
            });
        }
        s = s.replace(/`([^`\n]+)`/g, function (m, c) { return hold('<code>' + c + '</code>'); });
        s = s.replace(/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)/g, function (m, t, u) { return hold(linkHtml(u, t)); });
        s = s.replace(/(^|[\s(])(https?:\/\/[^\s<]+)/g, function (m, pre, u) {
            var tail = '';
            // A full stop or bracket after an address belongs to the sentence, not the address.
            while (/[.,;:!?)]$/.test(u)) { tail = u.slice(-1) + tail; u = u.slice(0, -1); }
            return pre + hold(linkHtml(u, u)) + tail;
        });
        if (withEmphasis) {
            s = s.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>').replace(/__([^_\n]+)__/g, '<strong>$1</strong>');
            s = s.replace(/(^|[\s(])\*(?!\s)([^*\n]+?)\*(?=[\s).,;:!?]|$)/g, '$1<em>$2</em>');
            s = s.replace(/(^|[\s(])_(?!\s)([^_\n]+?)_(?=[\s).,;:!?]|$)/g, '$1<em>$2</em>');
        }
        return s.replace(/\u0000(\d+)\u0000/g, function (m, i) { return keep[+i]; });
    }

    /** A person's reply: as typed (line breaks kept by the bubble's CSS), with web addresses made clickable. */
    function plainWithLinks(text) {
        return inlineMd(esc(text), false);
    }

    /**
     * An AI answer written in Markdown, as safe HTML: headings, paragraphs, bold, italic,
     * code, links, and bulleted (-, *, +) or numbered lists - nested by indentation.
     */
    function markdownHtml(text) {
        var lines = esc(String(text == null ? '' : text).replace(/\r\n?/g, '\n').replace(/\t/g, '    ')).split('\n');
        var out = '';
        var para = [];
        var stack = [];   // open lists: {indent, tag}
        function flushPara() {
            if (para.length) { out += '<p>' + para.join('<br>') + '</p>'; para = []; }
        }
        function closeTo(indent) {
            while (stack.length && stack[stack.length - 1].indent > indent) { out += '</li></' + stack.pop().tag + '>'; }
        }
        function closeAll() { closeTo(-1); }
        for (var i = 0; i < lines.length; i++) {
            var line = lines[i];
            var item = line.match(/^(\s*)([-*+]|\d{1,3}[.)])\s+(.*)$/);
            var head = line.match(/^\s*(#{1,6})\s+(.*)$/);
            if (item) {
                flushPara();
                var indent = item[1].length;
                var tag = /\d/.test(item[2]) ? 'ol' : 'ul';
                closeTo(indent);
                var top = stack[stack.length - 1];
                if (!top || indent > top.indent) {
                    stack.push({ indent: indent, tag: tag });
                    out += '<' + tag + '><li>';
                } else if (top.tag !== tag) {
                    out += '</li></' + stack.pop().tag + '>';
                    stack.push({ indent: indent, tag: tag });
                    out += '<' + tag + '><li>';
                } else {
                    out += '</li><li>';
                }
                out += inlineMd(item[3], true);
            } else if (head) {
                flushPara(); closeAll();
                out += '<p class="mh">' + inlineMd(head[2], true) + '</p>';
            } else if (/^\s*$/.test(line)) {
                flushPara();
                // A blank line between list items keeps the list open; anything else closes it.
                var next = i + 1 < lines.length ? lines[i + 1] : '';
                if (!/^(\s*)([-*+]|\d{1,3}[.)])\s+/.test(next)) { closeAll(); }
            } else if (stack.length && /^\s+\S/.test(line)) {
                // An indented line under a list item continues that item.
                out += '<br>' + inlineMd(line.replace(/^\s+/, ''), true);
            } else {
                closeAll();
                para.push(inlineMd(line, true));
            }
        }
        flushPara(); closeAll();
        return out;
    }

    // ---- shadow-DOM shell + styles ---------------------------------------
    var host = document.createElement('div');
    host.setAttribute('data-freeitsm-webchat', KEY);
    var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
    document.body.appendChild(host);

    var accent = '#2563eb';

    /** The widget's CSS, injected into its Shadow DOM so the host page's styles cannot reach it. */
    function styles() {
        return '' +
        ':host, * { box-sizing: border-box; }' +
        '.launcher { position: fixed; right: 20px; bottom: 20px; z-index: 2147483000;' +
        '  display: inline-flex; align-items: center; gap: 8px; border: 0; cursor: pointer;' +
        '  padding: 12px 18px; border-radius: 999px; color: #fff; background: ' + accent + ';' +
        '  font: 600 15px/1.2 -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif;' +
        '  box-shadow: 0 6px 24px rgba(0,0,0,.22); transition: transform .12s ease; }' +
        '.launcher:hover { transform: translateY(-2px); }' +
        '.launcher svg { width: 20px; height: 20px; }' +
        '.panel { position: fixed; right: 20px; bottom: 20px; z-index: 2147483000;' +
        '  width: 370px; max-width: calc(100vw - 32px); height: 560px; max-height: calc(100vh - 40px);' +
        '  display: none; flex-direction: column; overflow: hidden; border-radius: 16px; background: #fff;' +
        '  box-shadow: 0 12px 48px rgba(0,0,0,.28);' +
        '  font: 14px/1.45 -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif; color: #1a1a1a; }' +
        '.panel.open { display: flex; }' +
        '.head { background: ' + accent + '; color: #fff; padding: 14px 16px; display: flex; align-items: center; justify-content: space-between; }' +
        '.head .title { font-weight: 700; font-size: 15px; }' +
        '.head button { background: transparent; border: 0; color: #fff; cursor: pointer; font-size: 22px; line-height: 1; padding: 0 4px; opacity: .9; }' +
        '.head button:hover { opacity: 1; }' +
        // .scroll fills the space between header and the pinned composer, and is itself a
        // flex column so .body can scroll while .foot stays put. min-height:0 is required
        // for a flex child to actually scroll rather than grow past its parent.
        '.scroll { flex: 1; display: flex; flex-direction: column; min-height: 0; }' +
        '.body { flex: 1; min-height: 0; overflow-y: auto; padding: 14px; background: #f6f7f9; }' +
        '.msg { display: flex; margin-bottom: 10px; }' +
        '.msg .bubble { max-width: 78%; padding: 9px 12px; border-radius: 14px; white-space: pre-wrap; word-wrap: break-word; }' +
        '.msg.visitor { justify-content: flex-end; }' +
        '.msg.visitor .bubble { background: ' + accent + '; color: #fff; border-bottom-right-radius: 4px; }' +
        '.msg.agent .bubble { background: #fff; color: #1a1a1a; border: 1px solid #e3e6ea; border-bottom-left-radius: 4px; }' +
        '.msg .who { display: block; font-size: 11px; opacity: .6; margin: 0 0 2px 2px; }' +
        // Roadmap item 5 stage 2: the "AI" tag on an AI answer (cfg.ai_label). It sits BESIDE the
        // name, not inside it - the name is faded (opacity) and a child cannot be less faded.
        '.who-row { display: flex; align-items: center; gap: 6px; margin: 0 0 2px 2px; } .who-row .who { margin: 0; }' +
        '.ai-tag { display: inline-block; padding: 0 5px; border-radius: 4px; font-size: 10px; font-weight: 700;' +
        '  letter-spacing: .04em; line-height: 15px; vertical-align: 1px; background: #eef2ff; color: #3730a3; border: 1px solid #c7d2fe; }' +
        // GH #605: formatted AI answers and clickable links.
        '.msg .bubble.rich { white-space: normal; max-width: 88%; }' +
        '.md p { margin: 0 0 6px; } .md p:last-child { margin-bottom: 0; }' +
        '.md .mh { font-weight: 700; }' +
        '.md ul, .md ol { margin: 2px 0 6px; padding-left: 20px; } .md li { margin: 2px 0; }' +
        '.md li > ul, .md li > ol { margin: 2px 0; }' +
        '.md code { font: 12px/1.4 Consolas, Menlo, monospace; background: #f1f3f5; border-radius: 4px; padding: 1px 4px; }' +
        '.bubble a { color: inherit; text-decoration: underline; overflow-wrap: anywhere; }' +
        // GH #605: pictures in answers, and the enlarged view.
        '.md .pic { display: block; margin: 6px 0; }' +
        '.md .pic img { display: block; max-width: 100%; max-height: 220px; border-radius: 8px; border: 1px solid #e3e6ea; cursor: zoom-in; }' +
        '.md .pic .pic-alt { display: inline-block; font-size: 12px; color: #6b7280; font-style: italic; }' +
        '.lb { position: fixed; inset: 0; z-index: 2147483001; display: none; background: rgba(15,23,42,.86); }' +
        '.lb.open { display: block; }' +
        '.lb-stage { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; overflow: auto; padding: 48px 24px 24px; }' +
        '.lb-stage img { max-width: 100%; max-height: 100%; object-fit: contain; border-radius: 6px; background: #fff; cursor: zoom-in; }' +
        '.lb.zoomed .lb-stage { align-items: flex-start; justify-content: flex-start; }' +
        '.lb.zoomed .lb-stage img { max-width: none; max-height: none; cursor: zoom-out; }' +
        '.lb-close { position: absolute; top: 10px; right: 14px; z-index: 1; border: 0; background: transparent; color: #fff; font-size: 30px; line-height: 1; cursor: pointer; }' +
        '.msg.agent .bubble a { color: ' + accent + '; }' +
        '.foot { border-top: 1px solid #e8eaed; padding: 10px; background: #fff; }' +
        '.foot form { display: flex; gap: 8px; align-items: flex-end; }' +
        '.foot textarea { flex: 1; resize: none; border: 1px solid #d3d7dd; border-radius: 10px; padding: 9px 11px;' +
        '  font: inherit; max-height: 96px; }' +
        '.foot textarea:focus { outline: none; border-color: ' + accent + '; }' +
        '.foot .send { border: 0; background: ' + accent + '; color: #fff; border-radius: 10px; padding: 9px 14px; cursor: pointer; font: 600 14px inherit; }' +
        '.foot .send:disabled { opacity: .5; cursor: default; }' +
        // Escalation bar (AI widgets) — sits just above the composer.
        '.esc { display: flex; gap: 8px; padding: 8px 10px; border-top: 1px solid #eef0f3; background: #fff; }' +
        '.esc button { flex: 1; border: 1px solid ' + accent + '; background: #fff; color: ' + accent + ';' +
        '  border-radius: 10px; padding: 8px 10px; cursor: pointer; font: 600 13px inherit; }' +
        '.esc button:hover { background: #f2f6ff; }' +
        '.esc button:disabled { opacity: .5; cursor: default; }' +
        // GH #605: the AI's End chat offer under its answer, and Start a new chat.
        '.end-offer { display: flex; justify-content: flex-start; margin: -4px 0 10px; }' +
        '.end-offer button, .foot .new-chat { border: 1px solid ' + accent + '; background: #fff; color: ' + accent + ';' +
        '  border-radius: 10px; padding: 7px 12px; cursor: pointer; font: 600 13px inherit; }' +
        '.end-offer button:hover, .foot .new-chat:hover { background: #f2f6ff; }' +
        '.end-offer button:disabled { opacity: .5; cursor: default; }' +
        '.foot .new-chat { width: 100%; padding: 10px; }' +
        '.intro { padding: 16px; }' +
        '.intro p { margin: 0 0 12px; color: #444; }' +
        '.intro label { display: block; font-size: 12px; font-weight: 600; color: #333; margin: 10px 0 4px; }' +
        '.intro input { width: 100%; border: 1px solid #d3d7dd; border-radius: 10px; padding: 10px 11px; font: inherit; }' +
        '.intro input:focus { outline: none; border-color: ' + accent + '; }' +
        '.intro .start { margin-top: 16px; width: 100%; border: 0; background: ' + accent + '; color: #fff; border-radius: 10px; padding: 11px; cursor: pointer; font: 600 15px inherit; }' +
        '.err { color: #c0392b; font-size: 12px; margin-top: 8px; min-height: 14px; }' +
        '.notice { text-align: center; color: #666; font-size: 12px; padding: 8px; }' +
        // "Agent is typing" bubble — three blinking dots on the agent side.
        '.typing .bubble { display: inline-flex; align-items: center; gap: 4px; }' +
        '.typing .dot { width: 7px; height: 7px; border-radius: 50%; background: #b0b6be;' +
        '  animation: wc-blink 1.4s infinite both; }' +
        '.typing .dot:nth-child(2) { animation-delay: .2s; }' +
        '.typing .dot:nth-child(3) { animation-delay: .4s; }' +
        '@keyframes wc-blink { 0%, 80%, 100% { opacity: .3; } 40% { opacity: 1; } }';
    }

    /** Adds the styles, the launcher button and the (closed) chat panel to the Shadow DOM. */
    function build() {
        var wrap = document.createElement('div');
        wrap.innerHTML =
            '<style>' + styles() + '</style>' +
            '<button class="launcher" part="launcher">' +
            '  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>' +
            '  <span class="launcher-text"></span>' +
            '</button>' +
            '<div class="panel">' +
            '  <div class="head"><span class="title"></span><button class="close" aria-label="Close">&times;</button></div>' +
            '  <div class="scroll"></div>' +
            '</div>';
        root.appendChild(wrap);
    }

    /** Finds the first element inside the widget's Shadow DOM that matches a selector. */
    function el(sel) { return root.querySelector(sel); }

    /** Scrolls the message list to the newest message. */
    function scrollDown() {
        var b = el('.body');
        if (b) { b.scrollTop = b.scrollHeight; }
    }

    /**
     * Shows the three-dot typing indicator while a reply is expected, removing it by
     * itself after 30 seconds if none arrives.
     */
    function showTyping() {
        var body = el('.body');
        if (!body || el('.typing')) { return; }
        var row = document.createElement('div');
        row.className = 'msg agent typing';
        row.innerHTML = '<div class="bubble"><span class="dot"></span><span class="dot"></span><span class="dot"></span></div>';
        body.appendChild(row);
        scrollDown();
        // Safety net: never leave the dots spinning if a reply never comes.
        clearTimeout(typingTimer);
        typingTimer = setTimeout(hideTyping, 30000);
    }

    /** Removes the typing indicator. */
    function hideTyping() {
        clearTimeout(typingTimer);
        var t = el('.typing');
        if (t && t.parentNode) { t.parentNode.removeChild(t); }
    }

    /**
     * The "Talk to a person" / "Email me back" buttons, when the AI assistant is on and
     * the widget offers them - empty otherwise.
     */
    function escBarHtml() {
        if (!cfg) { return ''; }
        var ai = cfg.ai_enabled && !handedOff;
        var b = '';
        if (ai && cfg.ai_offer_agent) { b += '<button class="esc-agent">Talk to a person</button>'; }
        if (ai && cfg.ai_offer_email) { b += '<button class="esc-email">Email me back</button>'; }
        // GH #605: End chat, when the widget lets the visitor end it - with or without AI.
        if (cfg.allow_end_chat) { b += '<button class="esc-end">End chat</button>'; }
        return b ? '<div class="esc">' + b + '</div>' : '';
    }

    /**
     * Draws the chat view - message list, escalation buttons and the message box (Enter
     * sends, Shift+Enter is a new line) - then shows the greeting and, out of hours, the
     * offline message.
     */
    function renderChatShell() {
        el('.scroll').innerHTML =
            '<div class="body"></div>' +
            escBarHtml() +
            '<div class="foot"><form>' +
            '  <textarea rows="1" placeholder="Type a message\u2026" maxlength="5000"></textarea>' +
            '  <button type="submit" class="send">Send</button>' +
            '</form></div>';
        var form = el('.foot form');
        form.addEventListener('submit', onSend);
        var ta = el('.foot textarea');
        ta.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); onSend(e); }
        });
        var ea = el('.esc-agent'); if (ea) { ea.addEventListener('click', function () { onEscalate('agent'); }); }
        var ee = el('.esc-email'); if (ee) { ee.addEventListener('click', function () { onEscalate('email'); }); }
        var en = el('.esc-end'); if (en) { en.addEventListener('click', onEndChat); }
        ta.focus();
        if (cfg && cfg.greeting) {
            addMessage({ from: 'agent', name: cfg.name, body: cfg.greeting }, false);
        }
        // Out of hours — let the visitor know before they type.
        if (cfg && cfg.is_open === false && cfg.offline_message) {
            addMessage({ kind: 'system', body: cfg.offline_message }, false);
        }
        // Roadmap item 5 stage 2: before the first question, say who answers. Only while the
        // AI answers at all - a closed widget takes the message as a ticket and the AI is silent.
        if (cfg && cfg.ai_label && cfg.is_open !== false) {
            addMessage({ kind: 'system', body: cfg.ai_offer_agent
                ? 'Answers here come from an AI assistant. You can ask for a person at any time.'
                : 'Answers here come from an AI assistant.' }, false);
        }
    }

    /**
     * Removes the Talk to a person / Email me back offer once the visitor has chosen one or a
     * person has been asked for - End chat stays (GH #605); the bar goes when it is empty.
     */
    function hideEscBar() {
        ['.esc-agent', '.esc-email'].forEach(function (sel) {
            var b = el(sel);
            if (b && b.parentNode) { b.parentNode.removeChild(b); }
        });
        var bar = el('.esc');
        if (bar && !bar.children.length && bar.parentNode) { bar.parentNode.removeChild(bar); }
    }

    /** Takes the whole button bar away - the chat has ended or been closed. */
    function removeEscBar() {
        var bar = el('.esc');
        if (bar && bar.parentNode) { bar.parentNode.removeChild(bar); }
    }

    /**
     * GH #605: the AI offered to end the chat - an End chat button under its answer, once.
     */
    function showEndOffer() {
        if (endOfferShown || closed || !cfg || !cfg.allow_end_chat) { return; }
        var body = el('.body');
        if (!body) { return; }
        endOfferShown = true;
        var row = document.createElement('div');
        row.className = 'end-offer';
        row.innerHTML = '<button class="end-offer-btn">End chat</button>';
        body.appendChild(row);
        row.querySelector('button').addEventListener('click', onEndChat);
        scrollDown();
    }

    /**
     * GH #605: the visitor ends the chat through end.php. The conversation then takes no
     * more messages, and Start a new chat begins a new one (a new ticket).
     */
    function onEndChat() {
        if (!token || closed) { return; }
        if (!window.confirm('End this chat?')) { return; }
        var buttons = root.querySelectorAll('.esc-end, .end-offer-btn');
        for (var i = 0; i < buttons.length; i++) { buttons[i].disabled = true; }
        fetch(api('end.php'), {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key: KEY, token: token })
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (!d.success) {
                for (var j = 0; j < buttons.length; j++) { buttons[j].disabled = false; }
                addMessage({ kind: 'system', body: d.error || 'Could not end the chat just now.' });
                return;
            }
            poll();   // brings the "You ended the chat." note and the ended state
        }).catch(function () {
            for (var k = 0; k < buttons.length; k++) { buttons[k].disabled = false; }
            addMessage({ kind: 'system', body: 'Network error \u2014 please try again.' });
        });
    }

    /**
     * The chat is over - ended by the visitor, or closed by the service desk: the message box
     * becomes Start a new chat, and this browser forgets the old conversation.
     */
    function showEndedState(note) {
        closed = true;
        stopPolling();
        hideTyping();
        removeEscBar();
        var offers = root.querySelectorAll('.end-offer');
        for (var i = 0; i < offers.length; i++) { offers[i].parentNode.removeChild(offers[i]); }
        if (note) { addMessage({ kind: 'system', body: note }); }
        try { sessionStorage.removeItem(STORE_KEY); } catch (e) {}
        var foot = el('.foot');
        if (foot) {
            foot.innerHTML = '<button class="new-chat">Start a new chat</button>';
            foot.querySelector('.new-chat').addEventListener('click', startNewChat);
        }
    }

    /** GH #605: a fresh conversation - and so a new ticket - after the last one ended. */
    function startNewChat() {
        token = null; lastId = 0; closed = false; handedOff = false; endOfferShown = false; started = false;
        pollInFlight = false; sendInFlight = false;
        if (cfg && cfg.require_email) { renderIntro(); } else { onStart(); }
    }

    /** Draws the start form that asks for the visitor's name and email before the chat begins. */
    function renderIntro() {
        el('.scroll').innerHTML =
            '<div class="intro">' +
            '  <p>' + esc((cfg && cfg.greeting) || 'Hi! Tell us who you are and we\'ll get chatting.') + '</p>' +
            '  <label>Your name</label><input class="in-name" type="text" autocomplete="name">' +
            '  <label>Email</label><input class="in-email" type="email" autocomplete="email">' +
            '  <div class="err"></div>' +
            '  <button class="start">Start chat</button>' +
            '</div>';
        el('.start').addEventListener('click', onStart);
    }

    // ---- pictures from the articles (GH #605) ------------------------------
    // TRAP: fetched with the chat token in the request BODY and shown from a blob - never an
    // address with the token in it (it would land in logs and history). image.php serves a
    // picture only to the conversation it was chosen for.
    var picCache = {};

    /** Fetches one picture (once per chat) as a blob address; resolves null when it is not available. */
    function fetchPicture(id) {
        if (picCache[id]) { return picCache[id]; }
        picCache[id] = fetch(api('image.php'), {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key: KEY, token: token, id: String(id) })
        }).then(function (r) {
            if (!r.ok) { return null; }
            return r.blob().then(function (b) { return /^image\//.test(b.type) ? URL.createObjectURL(b) : null; });
        }).catch(function () { return null; });
        return picCache[id];
    }

    /** Replaces each picture slot in a message with its picture; a picture that cannot be had keeps its description. */
    function loadPictures(row) {
        var slots = row.querySelectorAll('.pic[data-pic]');
        for (var i = 0; i < slots.length; i++) {
            (function (slot) {
                fetchPicture(slot.getAttribute('data-pic')).then(function (url) {
                    if (!url) { slot.className = 'pic pic-missing'; return; }
                    var img = document.createElement('img');
                    img.src = url;
                    img.alt = slot.getAttribute('data-alt') || '';
                    img.title = 'Click to enlarge';
                    img.addEventListener('load', scrollDown);
                    img.addEventListener('click', function () { openLightbox(url, img.alt); });
                    slot.innerHTML = '';
                    slot.appendChild(img);
                });
            })(slots[i]);
        }
    }

    /** The enlarged picture: fits the screen; a click zooms to full size (scroll to move around); Esc, x or the backdrop closes it. */
    function openLightbox(url, alt) {
        var lb = el('.lb');
        if (!lb) {
            lb = document.createElement('div');
            lb.className = 'lb';
            lb.innerHTML = '<button class="lb-close" aria-label="Close">&times;</button><div class="lb-stage"><img alt=""></div>';
            root.appendChild(lb);
            lb.addEventListener('click', function (e) {
                if (e.target === lb || e.target.classList.contains('lb-stage') || e.target.classList.contains('lb-close')) { closeLightbox(); }
            });
            lb.querySelector('img').addEventListener('click', function (e) {
                e.stopPropagation();
                lb.classList.toggle('zoomed');
            });
            document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeLightbox(); } });
        }
        var img = lb.querySelector('img');
        img.src = url; img.alt = alt || '';
        lb.classList.remove('zoomed');
        lb.classList.add('open');
    }

    /** Closes the enlarged picture. */
    function closeLightbox() {
        var lb = el('.lb');
        if (lb) { lb.classList.remove('open', 'zoomed'); }
    }

    /**
     * Adds one message to the list - a centred system notice, or a bubble from the agent
     * (with their name) or the visitor - and scrolls down unless scroll is false.
     */
    function addMessage(m, scroll) {
        var body = el('.body');
        if (!body) { return; }
        if (m.kind === 'system') {
            var n = document.createElement('div');
            n.className = 'notice';
            n.textContent = m.body;
            body.appendChild(n);
            if (scroll !== false) { scrollDown(); }
            return;
        }
        var row = document.createElement('div');
        row.className = 'msg ' + (m.from === 'agent' ? 'agent' : 'visitor');
        var who = (m.from === 'agent' && m.name) ? '<span class="who">' + esc(m.name) + '</span>' : '';
        // GH #605: the AI writes Markdown - show it formatted. A person's words (the visitor's,
        // an analyst's) are shown as typed, with web addresses made clickable.
        if (m.kind === 'ai') {
            // Roadmap item 5 stage 2: say the answer came from AI (on unless the widget turns it off).
            // TRAP: the tag goes on kind 'ai' only - never on an analyst's reply, which is a person.
            if (cfg && cfg.ai_label) {
                var tag = '<span class="ai-tag" title="This answer was written by an AI assistant">AI</span>';
                who = '<span class="who-row">' + (m.name ? '<span class="who">' + esc(m.name) + '</span>' : '') + tag + '</span>';
            }
            row.innerHTML = '<div class="bubble rich">' + who + '<div class="md">' + markdownHtml(m.body) + '</div></div>';
            loadPictures(row);   // GH #605
        } else {
            row.innerHTML = '<div class="bubble">' + who + plainWithLinks(m.body) + '</div>';
        }
        body.appendChild(row);
        if (scroll !== false) { scrollDown(); }
    }

    /**
     * Asks for a person ('agent') or an email reply ('email') through escalate.php, then
     * removes the buttons and polls for the confirmation note.
     */
    function onEscalate(mode) {
        if (!token) { return; }
        var ea = el('.esc-agent'); var ee = el('.esc-email');
        if (ea) { ea.disabled = true; } if (ee) { ee.disabled = true; }
        fetch(api('escalate.php'), {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key: KEY, token: token, mode: mode })
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (!d.success) {
                if (ea) { ea.disabled = false; } if (ee) { ee.disabled = false; }
                addMessage({ kind: 'system', body: d.error || 'Could not do that just now.' });
                return;
            }
            hideEscBar();     // the choice has been made — clear the offer
            poll();           // pulls the server's confirmation note from the transcript
        }).catch(function () {
            if (ea) { ea.disabled = false; } if (ee) { ee.disabled = false; }
            addMessage({ kind: 'system', body: 'Network error \u2014 please try again.' });
        });
    }

    // ---- networking ------------------------------------------------------
    /** Fetches the widget's settings (name, colour, greeting, hours, AI options) from config.php. */
    function loadConfig() {
        return fetch(api('config.php?key=' + encodeURIComponent(KEY)))
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.success) { throw new Error(d.error || 'config'); }
                cfg = d.config;
                accent = cfg.accent || accent;
                return cfg;
            });
    }

    /**
     * Starts a conversation through start.php with the name and email given, keeps its
     * token in sessionStorage so the chat survives page navigation, then shows the chat
     * and starts polling.
     */
    function onStart(e) {
        if (e) { e.preventDefault(); }
        var name = el('.in-name') ? el('.in-name').value.trim() : '';
        var email = el('.in-email') ? el('.in-email').value.trim() : '';
        var errEl = el('.err');
        var btn = el('.start');
        if (btn) { btn.disabled = true; }
        fetch(api('start.php'), {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key: KEY, name: name, email: email })
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (!d.success) {
                if (errEl) { errEl.textContent = d.error || 'Could not start the chat.'; }
                if (btn) { btn.disabled = false; }
                return;
            }
            token = d.token;
            try { sessionStorage.setItem(STORE_KEY, token); } catch (e2) {}
            started = true;
            renderChatShell();
            startPolling();
        }).catch(function () {
            if (errEl) { errEl.textContent = 'Network error \u2014 please try again.'; }
            if (btn) { btn.disabled = false; }
        });
    }

    /**
     * Sends the visitor's message through send.php, showing it at once and a typing
     * indicator while an AI reply is expected.
     *
     * Polling is held off until the message's id comes back, so the follow-up poll
     * fetches only the reply rather than a duplicate of what was just typed.
     */
    function onSend(e) {
        if (e) { e.preventDefault(); }
        var ta = el('.foot textarea');
        if (!ta) { return; }
        var text = ta.value.trim();
        if (!text || !token) { return; }
        ta.value = '';
        // Suppress polling until we know this message's id (see the poll() guard).
        sendInFlight = true;
        // Echo the visitor's message immediately — the send round trip waits for the AI
        // answer, and that shouldn't hold up showing what they just typed.
        addMessage({ from: 'visitor', body: text });
        // Show "typing…" while a reply is genuinely expected (AI on and within hours).
        // TRAP: not after a hand-off (GH #580) - the AI is silent then, and the dots would
        // sit there until the analyst's next message, looking like the AI was about to answer.
        if (cfg && cfg.ai_enabled && cfg.is_open !== false && !handedOff) { showTyping(); }
        var btn = el('.foot .send');
        if (btn) { btn.disabled = true; }
        fetch(api('send.php'), {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ key: KEY, token: token, message: text })
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (btn) { btn.disabled = false; }
            if (!d.success) {
                sendInFlight = false;
                hideTyping();
                addMessage({ from: 'agent', name: '', body: d.error || 'Message could not be sent.' });
                return;
            }
            // Advance the poll cursor past our own just-echoed message BEFORE re-enabling
            // polling, so no poll re-fetches it — the follow-up poll brings back only the reply.
            if (typeof d.msg_id === 'number' && d.msg_id > lastId) { lastId = d.msg_id; }
            sendInFlight = false;
            if (d.notice) { hideTyping(); addMessage({ kind: 'system', body: d.notice }); }
            // send.php waits for the AI, so ai === false means no AI answer is coming.
            if (d.ai === false) { hideTyping(); }
            if (d.handed_off) { handedOff = true; }
            poll(); // pull the reply straight back so it shows immediately
            // GH #605: the AI's End chat offer shows after its answer (the poll adds the answer).
        }).catch(function () {
            if (btn) { btn.disabled = false; }
            sendInFlight = false;
            hideTyping();
            addMessage({ from: 'agent', name: '', body: 'Network error \u2014 message not sent.' });
        });
    }

    /**
     * Fetches any messages newer than the last one seen from poll.php and adds them;
     * when the conversation has been closed it says so, disables the message box and
     * stops polling.
     *
     * Skipped while a poll or a send is already in flight, which would otherwise show
     * messages twice.
     */
    function poll() {
        // Guard against overlapping polls: the immediate poll() fired after a send or an
        // escalation can otherwise race the 3s interval poll, and both append the same new
        // messages (they share one `after` cursor) — which showed as duplicate bubbles.
        // `sendInFlight` additionally suppresses polling for the window between echoing the
        // visitor's own message and learning its id — otherwise a poll mid-send re-fetches
        // that message (already stored server-side) and duplicates the optimistic echo.
        if (!token || pollInFlight || sendInFlight) { return; }
        pollInFlight = true;
        fetch(api('poll.php?key=' + encodeURIComponent(KEY) + '&token=' + encodeURIComponent(token) + '&after=' + lastId))
            .then(function (r) { return r.json(); })
            .then(function (d) {
                pollInFlight = false;
                if (!d.success) { return; }
                if ((d.messages || []).length) { hideTyping(); }
                (d.messages || []).forEach(function (m) { addMessage(m); });
                // GH #525: once a person has been asked for (or has joined), the offer goes.
                if (d.handed_off) { handedOff = true; hideEscBar(); }
                if (typeof d.last_id === 'number') { lastId = d.last_id; }
                if (d.end_offered && !d.closed) { showEndOffer(); }   // GH #605
                if (d.closed && !closed) {
                    // GH #605: "You ended the chat." is already in the transcript when the
                    // visitor ended it; a chat closed by the service desk says so here.
                    // A widget without AI reads the ticket's messages, not the transcript, so it says it here.
                    showEndedState(d.ended ? (cfg && cfg.ai_enabled ? '' : 'You ended the chat.') : 'This conversation has been closed.');
                }
            }).catch(function () { pollInFlight = false; /* transient */ });
    }

    /** Polls once straight away, then every 3 seconds. */
    function startPolling() {
        poll();
        stopPolling();
        pollTimer = setInterval(poll, 3000);
    }
    /** Stops the 3-second poll. */
    function stopPolling() { if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } }

    // ---- open / close ----------------------------------------------------
    /**
     * Opens the chat panel - straight back into the conversation when there is a token,
     * to the start form when an email is required, otherwise starting a conversation at
     * once.
     */
    function openPanel() {
        opened = true;
        el('.launcher').style.display = 'none';
        el('.panel').classList.add('open');
        el('.title').textContent = (cfg && cfg.name) || 'Chat';
        if (token) {
            started = true;
            renderChatShell();
            startPolling();
        } else if (cfg && cfg.require_email) {
            renderIntro();
        } else {
            // No identity needed — open a conversation straight away.
            onStart();
        }
    }

    /** Closes the chat panel, shows the launcher again and stops polling. */
    function closePanel() {
        opened = false;
        el('.panel').classList.remove('open');
        el('.launcher').style.display = '';
        stopPolling();
    }

    // ---- boot ------------------------------------------------------------
    loadConfig().then(function () {
        build();
        el('.launcher-text').textContent = (cfg && cfg.launcher_text) ? cfg.launcher_text : 'Chat';
        el('.launcher').addEventListener('click', openPanel);
        el('.close').addEventListener('click', closePanel);
    }).catch(function () {
        // Config failed (bad key / disallowed origin) — render nothing at all.
    });
})();
