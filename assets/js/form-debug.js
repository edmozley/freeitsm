/**
 * Forms debug mode recorder (GH #673).
 *
 * Loaded ONLY when debug mode is on for the person looking at the page
 * (includes/form_debug.php prints the tag; nobody else ever downloads this file).
 * A page that draws a form calls FormDebug.attach() once the form is on screen;
 * a Record toggle appears, and while it is on every answer, every question shown
 * or hidden (with the rule that did it), every request the page makes and every
 * script error is logged. Stop downloads ONE file: the form in the export format
 * (#672) followed by the log, so the form can be imported elsewhere and the steps
 * replayed against it.
 *
 * 🔴 NOTHING IS MASKED. A condition can depend on what was typed, so typed text is
 * recorded word for word. The banner says so while recording and the file says so
 * at the top. Nothing is sent anywhere but this install: the file is made here.
 *
 * 🔑 THE SERVER IS ASKED TOO. After each change the answers go to
 * api/forms/debug.php (action 'check'), which runs the server's own copy of the
 * rules (includes/form_logic.php) exactly as submit does. The browser's copy
 * (assets/js/form-logic.js) and the server's disagreeing is the fault most worth
 * catching, and a log that only held the browser's opinion could never show it.
 *
 * @wiki Form-Debug-Mode-Developer-Guide
 */
(function (global) {
    'use strict';
    var CFG = global.FORM_DEBUG;
    if (!CFG) return;
    var S = CFG.strings || {};

    var MAX_BODY = 4000;          // characters of a request or response kept per line
    var DEBOUNCE = 300;           // ms after the last keystroke before a step is logged

    var page = null;              // what attach() was given
    var rec = null;               // the recording, or null
    var prevValues = {}, prevVis = {}, prevCalc = {};
    var timer = null, origFetch = null, seq = 0;

    function now() { return new Date().toISOString(); }
    function cut(s) { s = String(s == null ? '' : s); return s.length > MAX_BODY ? s.slice(0, MAX_BODY) + '... (' + s.length + ' characters)' : s; }
    function cfgOf(f) { var c = f.config; if (typeof c === 'string') { try { c = JSON.parse(c); } catch (e) { c = null; } } return c && typeof c === 'object' ? c : {}; }
    function label(id) { var f = byId(id); return f ? f.label : ('#' + id); }
    function byId(id) { var fs = page.fields() || []; for (var i = 0; i < fs.length; i++) if (String(fs[i].id) === String(id)) return fs[i]; return null; }
    function push(ev) { ev.t = now(); ev.n = ++seq; rec.events.push(ev); }

    /**
     * Why a question is shown or hidden: each of its rules, the answer it looked at and
     * the result. A rule on a HIDDEN question reads no answer (#659 - a hidden question
     * counts as unanswered), so it is logged that way, never with the stale answer.
     * If the question sits in a hidden section, that is said too.
     */
    function reasons(f, values, vis) {
        var vif = cfgOf(f).visible_if;
        var out = { match: vif && vif.match === 'any' ? 'any' : 'all', rules: [] };
        if (vif && Array.isArray(vif.rules)) {
            out.rules = vif.rules.map(function (r) {
                var hiddenRef = vis && vis[r.field] === false;
                var one = {}; if (!hiddenRef) one[r.field] = values[r.field];
                var item = { question: label(r.field), op: r.op || 'equals', value: r.value,
                             answer: hiddenRef || values[r.field] === undefined ? null : values[r.field],
                             holds: global.FormLogic.visibility([{ id: 0, field_type: 'text', config: { visible_if: { match: 'all', rules: [r] } } }], one)[0] };
                if (hiddenRef) item.question_hidden = true;
                return item;
            });
        }
        if (!out.rules.length) {
            // No rule of its own: it hid with the section it sits in.
            if (vis && vis[f.id] === false) return { in_hidden_section: true };
            return null;
        }
        return out;
    }

    /** A step: what changed, what that showed or hid and why, then what the server thinks. */
    function step(cause) {
        if (!rec) return;
        var values = page.values() || {};
        var fields = page.fields() || [];
        if (cause === 'recording started') {
            // One snapshot of where the form starts, rather than every question
            // "changing" from nothing to empty.
            var v0 = global.FormLogic.visibility(fields, values);
            push({ type: 'start', answers: fields.filter(function (f) { return f.id in values; }).map(function (f) {
                       return { question: f.label, field_id: Number(f.id), answer: values[f.id] }; }),
                   shown: fields.filter(function (f) { return v0[f.id] !== false; }).map(function (f) { return f.label; }),
                   hidden: fields.filter(function (f) { return v0[f.id] === false; }).map(function (f) { return f.label; }) });
            prevValues = Object.assign({}, values);
            prevVis = {};
            fields.forEach(function (f) { prevVis[f.id] = v0[f.id] !== false; });
            serverCheck(values, v0);
            return;
        }
        Object.keys(Object.assign({}, prevValues, values)).forEach(function (id) {
            if (String(prevValues[id]) !== String(values[id])) {
                push({ type: 'answer', cause: cause, question: label(id), field_id: Number(id),
                       from: prevValues[id] === undefined ? null : prevValues[id], to: values[id] === undefined ? null : values[id] });
            }
        });
        var vis = global.FormLogic.visibility(fields, values);
        var shown = [], hidden = [];
        fields.forEach(function (f) {
            var was = prevVis[f.id], is = vis[f.id] !== false;
            if (was === undefined || was === is) return;
            var item = { question: f.label, field_id: Number(f.id), why: reasons(f, values, vis) };
            (is ? shown : hidden).push(item);
        });
        if (shown.length || hidden.length) push({ type: 'visibility', shown: shown, hidden: hidden });

        // What is actually on screen, against what the rules say should be.
        var wrong = [];
        fields.forEach(function (f) {
            var dom = page.hiddenOnScreen(f.id);
            if (dom === null) return;
            if (dom !== (vis[f.id] === false)) wrong.push({ question: f.label, field_id: Number(f.id), rules_say: vis[f.id] === false ? 'hidden' : 'shown', screen: dom ? 'hidden' : 'shown' });
        });
        if (wrong.length) push({ type: 'screen_disagrees', questions: wrong });

        // Calculated totals the person sees.
        fields.forEach(function (f) {
            if (f.field_type !== 'calculated' || !global.FormLogic.calcTotal) return;
            var v = global.FormLogic.calcTotal(f, fields, values, vis);
            v = v === null || v === undefined ? null : String(v);
            if (prevCalc[f.id] !== v) { push({ type: 'total', question: f.label, field_id: Number(f.id), from: prevCalc[f.id] === undefined ? null : prevCalc[f.id], to: v }); prevCalc[f.id] = v; }
        });

        prevValues = Object.assign({}, values);
        prevVis = {};
        fields.forEach(function (f) { prevVis[f.id] = vis[f.id] !== false; });
        serverCheck(values, vis);
    }

    function serverCheck(values, vis) {
        var n = seq;
        call({ action: 'check', form_id: page.formId(), values: values }).then(function (d) {
            if (!rec) return;
            if (!d.success) { push({ type: 'server_check_failed', after_step: n, error: d.error || '' }); return; }
            var differ = [];
            (page.fields() || []).forEach(function (f) {
                if (!(String(f.id) in d.visible)) return;
                var server = d.visible[f.id] !== false, browser = vis[f.id] !== false;
                if (server !== browser) differ.push({ question: f.label, field_id: Number(f.id), browser: browser ? 'shown' : 'hidden', server: server ? 'shown' : 'hidden' });
            });
            push(differ.length ? { type: 'server_disagrees', after_step: n, questions: differ } : { type: 'server_agrees', after_step: n });
        }).catch(function (e) { if (rec) push({ type: 'server_check_failed', after_step: n, error: String(e) }); });
    }

    /** The debug endpoint, through the page's real fetch (never logged as one of the page's requests). */
    function call(body) {
        return (origFetch || global.fetch).call(global, CFG.api, {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
        }).then(function (r) { return r.json(); });
    }

    /** Every request the page makes while recording - lookups, drafts, the submit - and its answer. */
    function wrapFetch() {
        origFetch = global.fetch;
        global.fetch = function (input, init) {
            var url = typeof input === 'string' ? input : (input && input.url) || '';
            var body = init && typeof init.body === 'string' ? init.body : (init && init.body ? '[' + (init.body.constructor && init.body.constructor.name || 'body') + ']' : null);
            var p = origFetch.apply(this, arguments);
            // Not the recorder's own calls, and not the app's background heartbeat
            // (pulse.php asks every few seconds whether there is anything new).
            if (rec && url.indexOf('debug.php') === -1 && url.indexOf('pulse.php') === -1) {
                var ev = { type: 'request', method: (init && init.method) || 'GET', url: url, body: body === null ? null : cut(body) };
                push(ev);
                p.then(function (res) {
                    res.clone().text().then(function (txt) { if (rec) push({ type: 'response', request: ev.n, status: res.status, body: cut(txt) }); });
                }).catch(function (e) { if (rec) push({ type: 'response', request: ev.n, error: String(e) }); });
            }
            return p;
        };
    }

    function onError(e) { if (rec) push({ type: 'script_error', message: e.message || String(e), source: e.filename || '', line: e.lineno || null }); }
    function onRejection(e) { if (rec) push({ type: 'script_error', message: 'Unhandled: ' + String(e.reason && e.reason.message || e.reason) }); }
    function onChange(e) {
        if (!rec) return;
        clearTimeout(timer);
        var t = e.target, what = (t && (t.name || t.id || t.className)) || e.type;
        timer = setTimeout(function () { step(e.type + ' ' + what); }, DEBOUNCE);
    }

    function start() {
        var fields = page.fields() || [];
        seq = 0;
        rec = {
            started: now(),
            page: CFG.page,
            freeitsm: CFG.version,
            url: location.pathname + location.search,
            browser: navigator.userAgent,
            language: document.documentElement.lang || navigator.language,
            screen: innerWidth + 'x' + innerHeight,
            questions: fields.map(function (f) {
                return { field_id: Number(f.id), type: f.field_type, question: f.label, required: !!Number(f.is_required),
                         options: global.FormLogic.parseOptions ? global.FormLogic.parseOptions(f.options) : f.options,
                         condition: cfgOf(f).visible_if || null };
            }),
            events: []
        };
        prevValues = {}; prevVis = {}; prevCalc = {};
        wrapFetch();
        page.root().addEventListener('input', onChange, true);
        page.root().addEventListener('change', onChange, true);
        global.addEventListener('error', onError);
        global.addEventListener('unhandledrejection', onRejection);
        step('recording started');
        draw();
    }

    function stop() {
        var r = rec;
        clearTimeout(timer);
        step('recording stopped');
        rec = null;
        if (origFetch) { global.fetch = origFetch; origFetch = null; }
        page.root().removeEventListener('input', onChange, true);
        page.root().removeEventListener('change', onChange, true);
        global.removeEventListener('error', onError);
        global.removeEventListener('unhandledrejection', onRejection);
        r.stopped = now();
        draw();
        call({ action: 'export', form_id: page.formId() }).then(function (d) {
            save(r, d.success ? d.form : { error: d.error || 'The form could not be exported.' });
        }).catch(function (e) { save(r, { error: String(e) }); });
    }

    function save(r, form) {
        var file = {
            warning: S.file_warning,
            warning_en: S.file_warning_en,
            kind: 'freeitsm.form-debug',
            form: form,
            log: r
        };
        var blob = new Blob([JSON.stringify(file, null, 2)], { type: 'application/json' });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'form-debug-' + page.formId() + '-' + r.started.replace(/[^0-9]/g, '').slice(0, 14) + '.json';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
    }

    var btn = null, banner = null;
    function draw() {
        if (!btn) {
            btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'form-debug-toggle';
            btn.addEventListener('click', function () { rec ? stop() : start(); });
            document.body.appendChild(btn);
            banner = document.createElement('div');
            banner.className = 'form-debug-banner';
            banner.setAttribute('role', 'status');
            document.body.appendChild(banner);
        }
        btn.textContent = rec ? S.stop : S.record;
        btn.title = rec ? S.stop_title : S.record_title;
        btn.classList.toggle('is-recording', !!rec);
        banner.textContent = S.banner;
        banner.hidden = !rec;
    }

    global.FormDebug = {
        /**
         * Called by a page once its form is drawn. Every function is the page's own,
         * so the recorder reads exactly what the page would submit.
         *   formId()          the form's id
         *   fields()          its questions, in order (id, field_type, label, options, config, is_required)
         *   values()          field id => current answer, hidden questions included
         *   root()            the element the questions are inside
         *   hiddenOnScreen(id) true/false for a question's box, null when it is not on the page
         */
        attach: function (p) {
            if (rec) stop();
            page = p;
            draw();
        }
    };
})(window);
