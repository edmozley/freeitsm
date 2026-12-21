/**
 * The ⓘ explanations (GH #569) - markup from includes/info_tip.php. Click, tap or
 * keyboard focus opens one; Esc, a second click or a click elsewhere closes it. One open
 * at a time. Delegated, so tips drawn later (in a dialog, after a load) work too.
 */
(function () {
    'use strict';
    let open = null;
    let refocusing = false;   // Esc hands focus back to the button - that must not reopen it
    // TRAP: a mouse press focuses the button (focusin opens the tip) BEFORE its click
    // arrives; without this the click would toggle it straight shut again.
    let focusOpenedAt = 0;

    function close() {
        if (!open) return;
        open.btn.setAttribute('aria-expanded', 'false');
        open.pop.hidden = true;
        open = null;
    }
    function show(btn) {
        const pop = document.getElementById(btn.dataset.tip);
        if (!pop) return;
        if (open && open.btn === btn) return;
        close();
        // TRAP: forms clip with overflow:hidden (contracts' .form-card), which hid an open
        // tip completely. The tip moves to <body> and is placed beside its button, fixed.
        if (pop.parentNode !== document.body) document.body.appendChild(pop);
        pop.hidden = false;
        btn.setAttribute('aria-expanded', 'true');
        open = { btn, pop };
        place();
    }
    function place() {
        if (!open) return;
        const r = open.btn.getBoundingClientRect(), p = open.pop, gap = 6;
        let left = Math.min(r.left, window.innerWidth - p.offsetWidth - 8);
        let top = r.bottom + gap;
        if (top + p.offsetHeight > window.innerHeight - 8 && r.top - p.offsetHeight - gap > 8) top = r.top - p.offsetHeight - gap;
        p.style.left = Math.max(8, left) + 'px';
        p.style.top = top + 'px';
    }
    // Any scroller moving (the page, a dialog body) carries the tip with its button.
    document.addEventListener('scroll', place, true);
    window.addEventListener('resize', place);

    document.addEventListener('click', e => {
        const btn = e.target.closest('.info-tip');
        if (btn) {
            e.preventDefault();
            e.stopPropagation();   // a tip inside a <label> must not toggle its control
            if (open && open.btn === btn) { if (Date.now() - focusOpenedAt > 400) close(); }
            else show(btn);
            return;
        }
        if (open && !open.pop.contains(e.target)) close();
    }, true);
    document.addEventListener('focusin', e => {
        const btn = e.target.closest && e.target.closest('.info-tip');
        if (refocusing) return;
        if (btn) { const was = open && open.btn === btn; show(btn); if (!was) focusOpenedAt = Date.now(); }
        else if (open && !open.pop.contains(e.target)) close();
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && open) { const b = open.btn; close(); refocusing = true; b.focus(); refocusing = false; }
    });
})();
