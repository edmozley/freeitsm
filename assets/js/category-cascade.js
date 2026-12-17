/**
 * Category, then subcategory: one dropdown per level instead of one long list (GH #549).
 *
 * Tickets -> Settings -> Categories -> "How the category is chosen" = "A dropdown for each
 * level" marks every category <select> with data-cat-cascade. This file then shows, beside
 * the (hidden) original, a dropdown of the top-level categories, and under the one chosen a
 * dropdown of its subcategories, and so on down the tree (at most 3 levels).
 *
 * The ORIGINAL <select> stays the one source of truth: each choice here sets its value and
 * fires its own "change", so every existing save path (the reading pane's assignCategory(),
 * the portal form's submit) works unchanged. Choosing a top level and leaving the next
 * dropdown on "-" keeps the top level - the same as picking it in the long list.
 *
 * The tree is read from the original's options, which are already in tree order with a
 * data-depth on each: an option's parent is the nearest option above it one level up.
 *
 * TRAP: the pages rebuild a category select's options with innerHTML (a ticket type change
 * refilters them), so this watches the page and rebuilds the dropdowns whenever a marked
 * select's options change - do not attach once and forget, or the dropdowns go stale.
 */
window.CategoryCascade = (function () {
    'use strict';

    /** The tree from a select's options: [{id, label, depth, parent, children}]. */
    function readTree(select) {
        const nodes = [];
        const stack = [];
        Array.from(select.options).forEach(o => {
            if (o.value === '') return;
            const depth = Math.max(1, parseInt(o.dataset.depth || '1', 10) || 1);
            const label = o.textContent.replace(/^[\s ]*(└\s*)?/, '').trim();
            while (stack.length && stack[stack.length - 1].depth >= depth) stack.pop();
            const node = { id: o.value, label, depth, parent: stack.length ? stack[stack.length - 1] : null, children: [] };
            if (node.parent) node.parent.children.push(node); else nodes.push(node);
            stack.push(node);
        });
        return nodes;   // the roots
    }

    function findNode(roots, id) {
        for (const n of roots) {
            if (n.id === id) return n;
            const f = findNode(n.children, id);
            if (f) return f;
        }
        return null;
    }

    function esc(s) {
        return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    /** Builds (or rebuilds) the per-level dropdowns for one marked select. */
    function enhance(select) {
        if (!select || !select.isConnected) return;
        let wrap = select.nextElementSibling;
        if (!wrap || !wrap.classList || !wrap.classList.contains('cat-cascade')) {
            wrap = document.createElement('span');
            wrap.className = 'cat-cascade';
            // Side by side where there is room, wrapping on a narrow pane or a phone.
            wrap.style.display = 'flex';
            wrap.style.flexWrap = 'wrap';
            wrap.style.gap = 'var(--space-2, 8px)';
            select.after(wrap);
        }
        select.style.display = 'none';
        const roots = readTree(select);
        const current = findNode(roots, select.value);
        const path = [];
        for (let n = current; n; n = n.parent) path.unshift(n);
        const blankText = (Array.from(select.options).find(o => o.value === '') || {}).textContent || '';

        let html = '';
        let level = roots;
        for (let i = 0; i < 3 && level.length; i++) {
            const chosen = path[i] ? path[i].id : '';
            const first = i === 0 ? blankText : '-';
            html += '<select class="' + esc(select.className) + '" data-cat-level="' + i + '"'
                  + (select.disabled ? ' disabled' : '') + '>'
                  + '<option value="">' + esc(first) + '</option>'
                  + level.map(n => '<option value="' + esc(n.id) + '"' + (n.id === chosen ? ' selected' : '') + '>' + esc(n.label) + '</option>').join('')
                  + '</select>';
            if (!path[i]) break;
            level = path[i].children;
        }
        wrap.innerHTML = html;
        wrap.querySelectorAll('select').forEach(s => s.addEventListener('change', () => {
            const i = parseInt(s.dataset.catLevel, 10);
            // "-" on a lower level keeps the level above it.
            const value = s.value || (i > 0 ? (path[i - 1] ? path[i - 1].id : '') : '');
            select.value = value;
            select.dispatchEvent(new Event('change', { bubbles: true }));
            enhance(select);
        }));
    }

    function enhanceAll(root) {
        (root || document).querySelectorAll('select[data-cat-cascade]').forEach(enhance);
    }

    // Watch for marked selects appearing, or their options being rebuilt (see the TRAP).
    const observer = new MutationObserver(muts => {
        const seen = new Set();
        muts.forEach(m => {
            const t = m.target;
            if (t && t.matches && t.matches('select[data-cat-cascade]')) seen.add(t);
            m.addedNodes.forEach(n => {
                if (n.nodeType !== 1) return;
                if (n.matches && n.matches('select[data-cat-cascade]')) seen.add(n);
                if (n.querySelectorAll) n.querySelectorAll('select[data-cat-cascade]').forEach(s => seen.add(s));
            });
        });
        seen.forEach(enhance);
    });
    function start() {
        observer.observe(document.body, { childList: true, subtree: true });
        enhanceAll();
    }
    if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);

    return { enhance, enhanceAll };
})();
