<?php if (!defined('NM_EDITOR_SHELL')) { http_response_code(404); exit; } /* The Network Mapper editor's styles, shared by the editor and the portal map (discussion #503) - see network-mapper/diagram.php */ ?>
    <style>
        /* Pin --accent to the module cyan so shared components (focus rings,
           inbox.css modal primitives) read on-brand. The diagram canvas + nodes
           deliberately stay a light worksheet — only the editor CHROME themes. */
        body { --accent: var(--nm-accent, #06b6d4); background: var(--app-bg, #f5f5f5); height: 100vh; overflow: hidden; }

        .nm-editor {
            height: calc(100vh - 60px);
            display: flex;
            flex-direction: column;
            background: var(--app-bg, #f5f5f5);
        }

        /* ---- Top bar ---- */
        .nm-editor-bar {
            padding: var(--space-3, 12px) var(--space-5, 20px);
            background: var(--surface, #fff);
            border-bottom: 1px solid var(--border, #e5e7eb);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-shrink: 0;
            gap: var(--space-4, 16px);
        }
        .nm-editor-title-area {
            display: flex;
            align-items: center;
            gap: var(--space-3, 12px);
            min-width: 0;
            /* GH #433: only the Back link lives here now (the title moved to the row below), so it must
               not shrink - with flex: 1 + min-width: 0 it collapsed under the Autosave switch. */
            flex: 0 0 auto;
        }
        .nm-back-btn {
            background: transparent;
            border: 1px solid var(--border, #e5e7eb);
            color: var(--text-dim, #6b7280);
            padding: 6px 10px;
            border-radius: var(--radius-sm, 4px);
            cursor: pointer;
            font-size: var(--font-size-sm, 12px);
            flex-shrink: 0;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
        }
        .nm-back-btn:hover { background: var(--surface-hover, #f9fafb); color: var(--text, #111827); }
        .nm-editor-title {
            font-size: var(--font-size-xl, 16px);
            font-weight: 600;
            color: var(--text, #111827);
            margin: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .nm-version-pill {
            display: inline-block;
            background: var(--nm-accent-soft, #ecfeff);
            color: #0e7490;
            border: 1px solid #a5f3fc;
            padding: 2px var(--space-2, 8px);
            border-radius: var(--radius-pill, 999px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            white-space: nowrap;
        }
        .nm-version-pill.readonly { background: #fff7ed; color: #c2410c; border-color: #fed7aa; }

        .nm-editor-actions {
            display: flex;
            gap: 10px;
            align-items: center;
            /* GH #433: on a laptop narrower than ~1300px the buttons ran off the right edge and Save
               was lost. They wrap onto a second line instead, still right-aligned. */
            flex: 1 1 auto;
            min-width: 0;
            flex-wrap: wrap;
            justify-content: flex-end;
        }

        /* ---- Autosave toggle ---- */
        .nm-autosave-wrap {
            display: flex;
            align-items: center;
            gap: var(--space-2, 8px);
            padding: 0 var(--space-2, 8px);
            border-right: 1px solid var(--border, #e5e7eb);
            border-left: 1px solid var(--border, #e5e7eb);
            height: 32px;
        }
        .nm-autosave-toggle {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            font-size: var(--font-size-sm, 12px);
            color: var(--text-muted, #4b5563);
            user-select: none;
        }
        .nm-autosave-toggle input { display: none; }
        .nm-autosave-switch {
            position: relative;
            display: inline-block;
            width: 26px;
            height: 14px;
            background: var(--border, #d1d5db);
            border-radius: var(--radius-pill, 999px);
            transition: background 0.15s;
        }
        .nm-autosave-switch::after {
            content: '';
            position: absolute;
            top: 1px;
            left: 1px;
            width: 12px;
            height: 12px;
            background: #fff;   /* knob stays white in both modes */
            border-radius: 50%;
            transition: left 0.15s;
        }
        .nm-autosave-toggle input:checked + .nm-autosave-switch { background: var(--nm-accent, #06b6d4); }
        .nm-autosave-toggle input:checked + .nm-autosave-switch::after { left: 13px; }

        /* ---- Status indicator ---- */
        .nm-status {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #6b7280);
            min-width: 120px;
            text-align: right;
            display: inline-flex;
            align-items: center;
            justify-content: flex-end;
            gap: 6px;
        }
        .nm-status-unsaved { color: #b45309; }
        .nm-status-saving  { color: #0e7490; }
        .nm-status-saved   { color: #166534; }
        .nm-status-failed  { color: #b91c1c; }
        .nm-status-off     { color: var(--text-faint, #9ca3af); font-style: italic; }
        .nm-status-tick    { color: #16a34a; font-weight: 600; }
        .nm-status-warn    { color: #dc2626; font-weight: 600; }
        .nm-status-failed a { color: #b91c1c; text-decoration: underline; cursor: pointer; }
        .nm-status-spinner {
            width: 10px;
            height: 10px;
            border: 2px solid #a5f3fc;
            border-top-color: var(--nm-accent, #06b6d4);
            border-radius: 50%;
            display: inline-block;
            animation: nm-spin 0.7s linear infinite;
        }
        @keyframes nm-spin { to { transform: rotate(360deg); } }

        /* ---- Buttons ---- */
        .nm-btn {
            padding: 7px 14px;
            background: var(--nm-accent, #06b6d4);
            color: white;
            border: none;
            border-radius: var(--radius-sm, 4px);
            cursor: pointer;
            font-weight: 500;
            font-size: var(--font-size-md, 13px);
        }
        .nm-btn:hover { background: var(--nm-accent-hover, #0891b2); }
        .nm-btn.secondary { background: var(--surface, #fff); color: var(--text-muted, #374151); border: 1px solid var(--border, #d1d5db); }
        .nm-btn.secondary:hover { background: var(--surface-hover, #f9fafb); }
        .nm-btn:disabled { opacity: 0.5; cursor: not-allowed; }

        /* ---- Zoom controls: 4 narrow buttons grouped as a single segmented unit ---- */
        .nm-zoom-group {
            display: inline-flex;
            align-items: stretch;
            gap: 0;
            border-radius: var(--radius-sm, 4px);
            overflow: hidden;
        }
        .nm-zoom-group .nm-btn {
            border-radius: 0;
            border-right-width: 0;
            padding: 7px 10px;
            font-size: var(--font-size-md, 13px);
        }
        .nm-zoom-group .nm-btn:first-child { border-radius: var(--radius-sm, 4px) 0 0 var(--radius-sm, 4px); }
        .nm-zoom-group .nm-btn:last-child  { border-radius: 0 var(--radius-sm, 4px) var(--radius-sm, 4px) 0; border-right-width: 1px; }
        .nm-zoom-btn  { min-width: 30px; font-weight: 600; }
        .nm-zoom-label {
            min-width: 56px;
            font-variant-numeric: tabular-nums;
            color: var(--text-muted, #374151);
            font-weight: 500;
        }
        .nm-zoom-fit { font-size: var(--font-size-sm, 12px); }

        /* Export buttons — same segmented look as zoom, two buttons (PNG/PDF) */
        .nm-export-group {
            display: inline-flex;
            align-items: stretch;
            gap: 0;
            border-radius: var(--radius-sm, 4px);
            overflow: hidden;
        }
        .nm-export-group .nm-btn {
            border-radius: 0;
            border-right-width: 0;
            padding: 7px 10px;
            font-size: var(--font-size-sm, 12px);
        }
        .nm-export-group .nm-btn:first-child { border-radius: var(--radius-sm, 4px) 0 0 var(--radius-sm, 4px); }
        .nm-export-group .nm-btn:last-child  { border-radius: 0 var(--radius-sm, 4px) var(--radius-sm, 4px) 0; border-right-width: 1px; }
        .nm-export-btn { min-width: 40px; font-weight: 600; }

        /* ---- Meta row ---- */
        .nm-meta-row {
            font-size: var(--font-size-sm, 12px);
            color: var(--text-dim, #6b7280);
            padding: var(--space-2, 8px) var(--space-5, 20px);
            background: var(--surface-2, #fafbfc);
            border-bottom: 1px solid var(--border, #e5e7eb);
            display: flex;
            align-items: center;
            gap: var(--space-3, 12px);
        }
        .nm-meta-row .nm-editor-title { min-width: 0; flex: 0 1 auto; }
        /* GH #433: change the title and description of the current version */
        .nm-title-edit {
            background: transparent;
            border: 1px solid var(--border, #e5e7eb);
            color: var(--text-dim, #6b7280);
            padding: 2px 10px;
            border-radius: var(--radius-sm, 4px);
            cursor: pointer;
            font-size: var(--font-size-sm, 12px);
            flex-shrink: 0;
        }
        .nm-title-edit:hover { background: var(--surface-hover, #f9fafb); color: var(--text, #111827); }
        .nm-meta-details {
            display: flex;
            gap: 18px;
            margin-left: auto;
            flex-shrink: 0;
        }
        .nm-meta-row strong { color: var(--text-muted, #374151); font-weight: 500; }
        /* Versions / Save as new version / Save live on the meta row, right of Updated */
        .nm-meta-actions { display: flex; align-items: center; gap: var(--space-2, 8px); flex-shrink: 0; margin-left: 6px; }
        .nm-meta-actions .nm-btn { padding: 5px var(--space-3, 12px); }

        /* ---- Read-only banner ---- */
        .nm-readonly-banner {
            padding: 10px var(--space-5, 20px);
            background: #fff7ed;
            border-bottom: 1px solid #fed7aa;
            color: #9a3412;
            font-size: var(--font-size-md, 13px);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: var(--space-3, 12px);
        }
        .nm-readonly-banner strong { color: #7c2d12; }
        .nm-readonly-banner a { color: #c2410c; text-decoration: underline; }

        /* ---- Main canvas area ---- */
        .nm-canvas-wrap {
            flex: 1;
            display: flex;
            overflow: hidden;
        }

        /* ---- Palette ---- */
        .nm-palette {
            width: 240px;
            background: var(--surface, #fff);
            border-right: 1px solid var(--border, #e5e7eb);
            display: flex;
            flex-direction: column;
            flex-shrink: 0;
        }
        .nm-palette-header {
            padding: 11px 14px;
            border-bottom: 1px solid var(--border, #e5e7eb);
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--text-muted, #374151);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .nm-palette-hint {
            font-size: var(--font-size-xs, 11px);
            color: var(--text-faint, #9ca3af);
            font-weight: 400;
        }
        .nm-palette-body {
            flex: 1;
            overflow-y: auto;
            padding: 10px;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: var(--space-2, 8px);
            align-content: start;
        }
        .nm-palette-empty {
            grid-column: 1 / -1;
            color: var(--text-faint, #9ca3af);
            font-size: var(--font-size-md, 13px);
            line-height: 1.5;
            padding: 14px var(--space-2, 8px);
        }
        .nm-palette-empty a { color: var(--nm-accent, #06b6d4); }
        .nm-palette-tile {
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-md, 6px);
            padding: 10px 6px var(--space-2, 8px) 6px;
            cursor: grab;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: var(--space-1, 4px);
            transition: border-color 0.12s, box-shadow 0.12s, background 0.12s;
            user-select: none;
            background: var(--surface, #fff);
        }
        .nm-palette-tile:hover {
            border-color: var(--nm-accent, #06b6d4);
            background: var(--nm-accent-soft, #ecfeff);
            box-shadow: 0 2px 6px rgba(6,182,212,0.10);
        }
        .nm-palette-tile:active { cursor: grabbing; }
        .nm-palette-tile-icon {
            color: #0e7490;
            display: flex;
            align-items: center;
            justify-content: center;
            height: 32px;
        }
        .nm-palette-tile-name {
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            color: var(--text, #111827);
            text-align: center;
            line-height: 1.2;
            word-break: break-word;
        }
        .nm-palette-tile-count {
            font-size: var(--font-size-xs, 11px);
            color: var(--text-faint, #9ca3af);
        }

        /* ---- Canvas ---- */
        .nm-canvas {
            flex: 1;
            position: relative;
            background:
                radial-gradient(circle, #d1d5db 1px, transparent 1px) 0 0 / 20px 20px,
                #fafbfc;
            overflow: auto;
        }
        /* Holds all the zoomable content. Transform applied here (not on
           .nm-canvas) so the dot-grid background stays at 1× and scrolling
           still works against .nm-canvas's overflow:auto. transform-origin
           top-left so node coordinates (which are always stored in 1×
           pixels) map cleanly into the scaled visual at the same x/y. */
        .nm-canvas-inner {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            transform-origin: 0 0;
            transform: scale(1);
        }
        /* Hidden footprint that grows with zoom — see comment on the spacer
           element. width/height managed by JS in applyZoom(). */
        .nm-canvas-spacer {
            position: absolute;
            top: 0;
            left: 0;
            width: 3000px;
            height: 3000px;
            pointer-events: none;
        }
        .nm-canvas-empty {
            position: absolute;
            top: 50%; left: 50%;
            transform: translate(-50%, -50%);
            text-align: center;
            color: #9ca3af;
            font-size: var(--font-size-lg, 14px);
            max-width: 380px;
            line-height: 1.5;
        }
        .nm-canvas-empty h3 { color: #6b7280; font-weight: 600; margin: 0 0 6px 0; }

        /* ---- Placed nodes ---- */
        .nm-node {
            position: absolute;
            display: flex;
            flex-direction: column;
            align-items: center;
            cursor: grab;
            user-select: none;
            padding: 6px;
            border-radius: var(--radius-lg, 8px);
            border: 1.5px solid transparent;
            background: rgba(255, 255, 255, 0.85);
            transition: border-color 0.12s, box-shadow 0.12s, background 0.12s;
            z-index: 2;
        }
        .nm-node:hover {
            background: white;
            border-color: #a5f3fc;
        }
        .nm-node:active { cursor: grabbing; }
        .nm-node.selected {
            border-color: #06b6d4;
            background: white;
            box-shadow: 0 0 0 3px rgba(6,182,212,0.18), 0 4px 12px rgba(6,182,212,0.18);
            z-index: 3;
        }
        .nm-node-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            color: #0e7490;
        }
        .nm-node-label {
            margin-top: var(--space-1, 4px);
            font-size: var(--font-size-sm, 12px);
            font-weight: 500;
            color: #1f2937;
            text-align: center;
            line-height: 1.2;
            /* Wider than the icon so multi-word names like "Production Database"
               sit on one line. overflow-wrap (not word-break: break-word) means
               whole words stay intact — "FREEITSM" stays whole rather than
               splitting mid-character to "FREEIT / SM". Single tokens that
               genuinely don't fit fall back to breaking; the 2-line clamp +
               ellipsis catches anything still too long. Hover tooltip shows
               the full name regardless. */
            max-width: 140px;
            overflow: hidden;
            text-overflow: ellipsis;
            display: -webkit-box;
            line-clamp: 2;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow-wrap: break-word;
            hyphens: auto;
        }
        /* Planned-node styling — dashed border + amber tint, matching the CMDB browse/detail treatment */
        .nm-node.is-planned {
            background: #fffbeb;
            border-style: dashed;
            border-color: #fcd34d;
        }
        .nm-node.is-planned .nm-node-icon { color: #92400e; }
        .nm-node.is-planned .nm-node-label { font-style: italic; color: #78350f; }
        .nm-node.is-planned.selected {
            border-style: solid;
            border-color: #06b6d4;
        }
        .nm-node-planned-pill {
            display: inline-block;
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
            padding: 1px 6px;
            border-radius: var(--radius-pill, 999px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 700;
            letter-spacing: 0.5px;
            margin-top: 2px;
        }

        /* ---- Connector layer ---- */
        .nm-svg-layer {
            position: absolute;
            top: 0; left: 0;
            pointer-events: none;       /* paths re-enable on themselves */
            z-index: 1;                 /* under nodes (z:2) and selected nodes (z:3) */
            overflow: visible;
        }
        .nm-connector-line {
            fill: none;
            stroke: #64748b;
            stroke-width: 2;
            pointer-events: none;       /* the .nm-connector-hit underneath catches clicks */
        }
        .nm-connector-line.selected {
            stroke: #06b6d4;
            stroke-width: 2.5;
        }
        /* GH #433: a node's own colour (border, icon, soft tint) and box size */
        .nm-node.has-colour { border-color: var(--nmc); background: var(--nmc-bg); }
        .nm-node.has-colour:hover { border-color: var(--nmc); }
        .nm-node.has-colour .nm-node-icon { color: var(--nmc); }
        .nm-node.has-colour.selected { border-color: #06b6d4; }
        .nm-node.has-size { justify-content: center; }   /* icon + name centred as one group in a taller box */
        .nm-node.has-size .nm-node-label {
            max-width: 100%;
            display: block;
            -webkit-line-clamp: unset;
            line-clamp: unset;
            overflow: visible;
        }
        .nm-resize-handle {
            position: absolute;
            right: -6px;
            bottom: -6px;
            width: 11px;
            height: 11px;
            background: var(--surface, #fff);
            border: 1.5px solid #06b6d4;
            border-radius: 2px;
            cursor: nwse-resize;
            display: none;
            z-index: 4;
        }
        .nm-node.selected .nm-resize-handle { display: block; }
        .nm-editor.is-presenting .nm-resize-handle,
        .nm-canvas-inner.is-exporting .nm-resize-handle { display: none !important; }
        .nm-swatches { display: flex; flex-wrap: wrap; gap: 5px; align-items: center; justify-content: flex-end; }
        .nm-swatch {
            width: 18px;
            height: 18px;
            padding: 0;
            border-radius: 50%;
            border: 2px solid transparent;
            box-shadow: inset 0 0 0 1px rgba(0,0,0,0.15);
            cursor: pointer;
        }
        .nm-swatch.active { border-color: var(--text, #111827); }
        .nm-swatch:disabled { cursor: default; opacity: 0.6; }
        .nm-swatch-custom {
            display: inline-flex;
            border-radius: var(--radius-sm, 4px);
            border: 2px solid transparent;
            cursor: pointer;
        }
        .nm-swatch-custom.active { border-color: var(--text, #111827); }
        .nm-swatch-custom input { width: 24px; height: 20px; padding: 0; border: none; background: none; cursor: pointer; }
        .nm-seg { display: inline-flex; border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-sm, 4px); overflow: hidden; }
        .nm-seg button {
            background: var(--surface, #fff);
            border: none;
            padding: 3px 9px;
            font-size: var(--font-size-xs, 11px);
            font-family: inherit;
            color: var(--text-dim, #6b7280);
            cursor: pointer;
        }
        .nm-seg button + button { border-left: 1px solid var(--border, #e5e7eb); }
        .nm-seg button.active { color: #0e7490; font-weight: 600; background: var(--nm-accent-soft, #ecfeff); }
        .nm-seg button:disabled { cursor: default; }
        .nm-detail-hint { font-size: var(--font-size-xs, 11px); color: var(--text-dim, #6b7280); padding: 2px 0 6px; }

        /* ---- GH #433: pages (tab bar under the canvas) and layers ---- */
        .nm-canvas-col { flex: 1; min-width: 0; min-height: 0; display: flex; flex-direction: column; }
        .nm-page-tabs {
            display: flex; align-items: stretch; gap: 2px; flex-shrink: 0; overflow-x: auto;
            padding: 0 var(--space-2, 8px); background: var(--surface-2, #fafbfc); border-top: 1px solid var(--border, #e5e7eb);
            scrollbar-width: thin;
        }
        .nm-page-tab, .nm-page-add {
            background: transparent; border: none; border-top: 2px solid transparent;
            padding: 6px 14px; font: inherit; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #6b7280);
            cursor: pointer; white-space: nowrap; max-width: 220px; overflow: hidden; text-overflow: ellipsis;
        }
        .nm-page-tab:hover, .nm-page-add:hover { color: var(--text, #111827); background: var(--surface-hover, #f3f4f6); }
        .nm-page-tab.active { color: var(--text, #111827); font-weight: 600; background: var(--surface, #fff); border-top-color: var(--nm-accent, #06b6d4); }
        .nm-page-add { font-size: var(--font-size-lg, 15px); padding: var(--space-1, 4px) var(--space-3, 12px); }
        .nm-page-rename, .nm-layer-rename {
            font: inherit; font-size: var(--font-size-sm, 12px); padding: 3px 6px; margin: 3px 0;
            border: 1px solid var(--nm-accent, #06b6d4); border-radius: 3px; background: var(--surface, #fff); color: var(--text, #111827); width: 150px;
        }
        .nm-page-menu {
            position: fixed; z-index: 1100; display: flex; flex-direction: column; min-width: 150px;
            background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-md, 6px);
            box-shadow: 0 8px 24px rgba(0,0,0,0.15); padding: var(--space-1, 4px) 0;
        }
        .nm-page-menu button {
            background: none; border: none; text-align: left; padding: 7px 14px; font: inherit;
            font-size: var(--font-size-sm, 12px); color: var(--text, #111827); cursor: pointer;
        }
        .nm-page-menu button:hover:not(:disabled) { background: var(--surface-hover, #f3f4f6); }
        .nm-page-menu button:disabled { color: var(--text-faint, #9ca3af); cursor: default; }
        .nm-editor.is-presenting .nm-page-tabs { display: none; }

        .nm-layers-dropdown { width: 320px; padding: 6px 0; right: 0; left: auto; }
        .nm-layers-head {
            font-size: var(--font-size-xs, 11px); font-weight: 600; text-transform: uppercase; letter-spacing: 0.4px;
            color: var(--text-dim, #6b7280); padding: 6px var(--space-3, 12px) var(--space-2, 8px);
        }
        .nm-layer-row { display: flex; align-items: center; gap: var(--space-1, 4px); padding: var(--space-1, 4px) var(--space-2, 8px) var(--space-1, 4px) 6px; cursor: pointer; border-left: 3px solid transparent; }
        .nm-layer-row:hover { background: var(--surface-hover, #f9fafb); }
        .nm-layer-row.active { background: var(--nm-accent-soft, #ecfeff); border-left-color: var(--nm-accent, #06b6d4); }
        .nm-layer-row.is-hidden .nm-layer-name { color: var(--text-faint, #9ca3af); text-decoration: line-through; }
        .nm-layer-ico {
            background: none; border: none; padding: 3px; border-radius: 3px; cursor: pointer; line-height: 1;
            color: var(--text-dim, #6b7280); display: inline-flex; align-items: center; font-size: var(--font-size-xs, 11px);
        }
        .nm-layer-ico:hover:not(:disabled) { background: var(--border, #e5e7eb); color: var(--text, #111827); }
        .nm-layer-ico:disabled { opacity: 0.35; cursor: default; }
        .nm-layer-ico.on { color: #b45309; }
        .nm-layer-del { font-size: var(--font-size-lg, 14px); }
        .nm-layer-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: var(--font-size-md, 13px); color: var(--text, #111827); }
        .nm-layer-count { font-size: var(--font-size-xs, 11px); color: var(--text-dim, #6b7280); min-width: 18px; text-align: right; }
        .nm-layers-add {
            display: block; width: calc(100% - 16px); margin: 6px var(--space-2, 8px) 2px; padding: 6px; text-align: left;
            background: none; border: 1px dashed var(--border, #e5e7eb); border-radius: var(--radius-sm, 4px); cursor: pointer;
            font: inherit; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #6b7280);
        }
        .nm-layers-add:hover { color: var(--text, #111827); border-color: var(--nm-accent, #06b6d4); }
        /* Discussion #434: the background - its section in Layers, the dialog, the Adjust bar */
        .nm-layer-row.is-bg .nm-layer-name::after { content: attr(data-tag); margin-left: 6px; font-size: var(--font-size-xs, 11px); color: var(--text-dim, #6b7280); }
        .nm-bg-section { border-top: 1px solid var(--border, #e5e7eb); margin-top: 6px; padding: 6px var(--space-3, 12px) 2px; }
        .nm-bg-section-title { font-size: var(--font-size-xs, 11px); font-weight: 600; color: var(--text-dim, #6b7280); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: var(--space-1, 4px); }
        .nm-bg-section-btns { display: flex; gap: 6px; flex-wrap: wrap; }
        .nm-bg-intro { margin: 0 0 var(--space-3, 12px); color: var(--text-dim, #6b7280); font-size: var(--font-size-sm, 12px); line-height: 1.5; }
        .nm-bg-block { margin-bottom: 14px; }
        .nm-bg-label { display: block; font-weight: 600; margin-bottom: var(--space-1, 4px); font-size: var(--font-size-sm, 12px); }
        .nm-bg-hint { color: var(--text-dim, #6b7280); font-size: var(--font-size-xs, 11px); margin-top: var(--space-1, 4px); }
        .nm-bg-pdf { display: none; align-items: center; gap: var(--space-2, 8px); margin-top: var(--space-2, 8px); font-size: var(--font-size-sm, 12px); }
        .nm-bg-pdf.open { display: flex; }
        .nm-bg-pdf input { width: 70px; }
        .nm-bg-status { min-height: 18px; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #6b7280); }
        .nm-bg-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(96px, 1fr)); gap: 6px; max-height: 260px; overflow-y: auto;
            border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-sm, 4px); background: var(--surface-2, #fafbfc); padding: 6px; }
        .nm-bg-thumb { display: flex; flex-direction: column; align-items: center; gap: 3px; padding: var(--space-1, 4px); border: 1px solid transparent; border-radius: var(--radius-sm, 4px);
            background: var(--surface, #fff); cursor: pointer; font: inherit; font-size: var(--font-size-xs, 11px); color: var(--text, #111827); }
        .nm-bg-thumb:hover { border-color: var(--nm-accent, #06b6d4); }
        .nm-bg-thumb img { width: 100%; height: 64px; object-fit: contain; }
        .nm-bg-thumb span { max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .nm-bg-bar { position: absolute; top: 10px; left: 50%; transform: translateX(-50%); z-index: 50; display: flex; align-items: center; gap: var(--space-2, 8px); flex-wrap: wrap;
            max-width: calc(100% - 20px); padding: 6px 10px; background: var(--surface, #fff); border: 1px solid var(--nm-accent, #06b6d4); border-radius: var(--radius-lg, 8px);
            box-shadow: 0 6px 18px rgba(0,0,0,0.15); font-size: var(--font-size-sm, 12px); }
        .nm-bg-bar strong { color: var(--text, #111827); }
        .nm-bg-bar .nm-bg-bar-hint { color: var(--text-dim, #6b7280); font-size: var(--font-size-xs, 11px); }
        .nm-bg-bar label { display: inline-flex; align-items: center; gap: var(--space-1, 4px); }
        .nm-editor.is-presenting .nm-bg-bar { display: none; }
        .nm-layers-hint { font-size: var(--font-size-xs, 11px); color: var(--text-dim, #6b7280); padding: 6px var(--space-3, 12px) var(--space-1, 4px); line-height: 1.4; }
        .nm-layers-count { display: inline-block; min-width: 16px; margin-left: 5px; padding: 0 5px; border-radius: var(--radius-pill, 999px); background: var(--border, #e5e7eb); font-size: var(--font-size-xs, 11px); }
        /* GH #433: right-click menus */
        .nm-ctx-menu {
            position: fixed; z-index: 1200; min-width: 210px; padding: var(--space-1, 4px) 0;
            background: var(--surface, #fff); border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-md, 6px);
            box-shadow: 0 10px 28px rgba(0,0,0,0.18);
        }
        .nm-ctx-item {
            display: flex; align-items: center; gap: var(--space-3, 12px); width: 100%; background: none; border: none; text-align: left;
            padding: 6px var(--space-3, 12px); font: inherit; font-size: var(--font-size-sm, 12px); color: var(--text, #111827); cursor: pointer;
        }
        .nm-ctx-item > span:first-child { flex: 1; }
        .nm-ctx-item:hover:not(:disabled), .nm-ctx-item.open { background: var(--nm-accent-soft, #ecfeff); }
        .nm-ctx-item:disabled { color: var(--text-faint, #9ca3af); cursor: default; }
        .nm-ctx-hint { color: var(--text-faint, #9ca3af); font-size: var(--font-size-xs, 11px); }
        .nm-ctx-arrow { color: var(--text-dim, #6b7280); }
        .nm-ctx-sep { height: 1px; margin: var(--space-1, 4px) 0; background: var(--border-soft, #f3f4f6); }
        /* GH #433: connection dots on shapes - just outside each edge, clear of the resize squares */
        .nm-shape-port {
            position: absolute; width: 10px; height: 10px; border-radius: 50%;
            background: var(--nm-accent, #06b6d4); border: 2px solid #fff; box-shadow: 0 0 0 1px rgba(6,182,212,0.4);
            transform: translate(-50%, -50%); opacity: 0; transition: opacity 0.12s; z-index: 3; cursor: crosshair;
        }
        .nm-shape-port[data-side="top"]    { left: 50%;  top: -14px; }
        .nm-shape-port[data-side="right"]  { left: calc(100% + 14px); top: 50%; }
        .nm-shape-port[data-side="bottom"] { left: 50%;  top: calc(100% + 14px); }
        .nm-shape-port[data-side="left"]   { left: -14px; top: 50%; }
        .nm-shape:hover .nm-shape-port, .nm-shape.selected .nm-shape-port { opacity: 1; }
        .nm-editor.is-presenting .nm-shape-port, .nm-canvas-inner.is-exporting .nm-shape-port { display: none !important; }
        .nm-conn-label { width: 160px; }
        /* GH #433: multi-selection, group outline, rubber band */
        .nm-node.in-multi, .nm-shape.in-multi { outline: 2px solid #06b6d4; outline-offset: 3px; }
        .nm-group-outline { position: absolute; border: 1.5px dashed #0891b2; border-radius: var(--radius-md, 6px); pointer-events: none; z-index: 7; }
        .nm-band { position: absolute; border: 1px dashed #0891b2; background: rgba(6,182,212,0.08); pointer-events: none; z-index: 20; }
        .nm-canvas-inner.is-exporting .nm-group-outline,
        .nm-editor.is-presenting .nm-group-outline { display: none; }
        .nm-canvas-inner.is-exporting .in-multi,
        .nm-editor.is-presenting .in-multi { outline: none; }
        /* A locked layer's items can be seen, not picked up (including moved node names). */
        .nm-node.is-locked, .nm-shape.is-locked, .nm-node-tag.is-locked { pointer-events: none; }

        /* ---- GH #433: icons from imported libraries, and the library browser ---- */
        .nm-shape-img { position: absolute; left: 0; top: 0; width: 100%; height: 100%; object-fit: contain; pointer-events: none; }
        .nm-shape.is-missing { outline: 1px dashed #94a3b8; }
        .nm-icon-tile img { max-width: 34px; max-height: 34px; pointer-events: none; }
        .nm-iconlib-head { display: flex; justify-content: space-between; align-items: center; margin-top: var(--space-4, 16px); }
        .nm-iconlib-head .nm-detail-icon-btn { text-transform: none; letter-spacing: 0; }
        .nm-iconlib-btns { display: inline-flex; gap: var(--space-1, 4px); }
        .nm-icon-tile { position: relative; }
        .nm-icon-del {
            position: absolute; top: 1px; right: 1px; width: 16px; height: 16px; padding: 0; border: none; border-radius: 50%;
            background: var(--surface, #fff); color: #b91c1c; font-size: var(--font-size-sm, 12px); line-height: 1; cursor: pointer;
            box-shadow: 0 0 0 1px var(--border, #e5e7eb); display: none;
        }
        .nm-icon-tile:hover .nm-icon-del { display: block; }
        /* GH #433: Knowledge articles */
        .nm-kb-mark {
            position: absolute; top: -9px; right: -9px; z-index: 3; width: 20px; height: 20px; padding: 0;
            display: flex; align-items: center; justify-content: center; border-radius: 50%; cursor: pointer;
            border: 1px solid var(--nm-accent, #06b6d4); background: var(--surface, #fff); color: var(--nm-accent, #06b6d4);
            box-shadow: 0 1px 3px rgba(0, 0, 0, .15);
        }
        .nm-kb-mark:hover { background: var(--nm-accent, #06b6d4); color: #fff; }
        .nm-kb-mark.is-hidden-article { border-color: var(--border, #e5e7eb); color: var(--text-faint, #9ca3af); }
        .nm-canvas-inner.is-exporting .nm-kb-mark { display: none; }
        .nm-editor.is-presenting .has-article { cursor: pointer; }
        .nm-kb-field { display: inline-flex; flex-wrap: wrap; align-items: center; gap: var(--space-1, 4px); min-width: 0; }
        .nm-kb-name { max-width: 180px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .is-hidden-article { font-style: italic; color: var(--text-faint, #9ca3af); }
        .nm-kb-none { color: var(--text-faint, #9ca3af); }
        .nm-kb-row { display: flex; align-items: center; gap: 6px; padding: 5px var(--space-3, 12px); font-size: var(--font-size-md, 13px); }
        .nm-kb-row > a, .nm-kb-row > span { flex: 1; min-width: 0; display: flex; align-items: center; gap: 6px; color: var(--text, #1f2937); text-decoration: none; }
        .nm-kb-row > a:hover { color: var(--nm-accent, #06b6d4); }
        .nm-kb-row > a > span, .nm-kb-row > span > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .nm-kb-empty { padding: 6px var(--space-3, 12px); color: var(--text-faint, #9ca3af); font-size: var(--font-size-md, 13px); }
        .nm-picker-name svg { flex-shrink: 0; color: var(--nm-accent, #06b6d4); }
        /* GH #433: "Draft" beside an unpublished article in the picker */
        .nm-kb-state {
            margin-left: 6px; padding: 0 6px; border-radius: var(--radius-lg, 8px);
            font-size: var(--font-size-xs, 11px); color: var(--text-muted, #6b7280);
            border: 1px solid var(--border, #e5e7eb); flex-shrink: 0;
        }
        .nm-iconlib-empty { font-size: var(--font-size-sm, 12px); color: var(--text-dim, #6b7280); padding: var(--space-1, 4px) 0 var(--space-2, 8px); }
        .nm-iconlib-error { color: #b91c1c; }
        .nm-iconlib-group { margin-bottom: var(--space-1, 4px); }
        .nm-iconlib-toggle {
            display: flex; align-items: center; gap: 6px; width: 100%;
            background: none; border: none; padding: 6px 2px; cursor: pointer;
            font: inherit; font-size: var(--font-size-sm, 12px); font-weight: 600; color: var(--text, #111827); text-align: left;
        }
        .nm-iconlib-toggle:hover { color: #0e7490; }
        .nm-iconlib-caret { width: 10px; color: var(--text-dim, #6b7280); }
        .nm-iconlib-count { margin-left: auto; font-weight: 400; color: var(--text-dim, #6b7280); }

        .nm-modal.nm-lib-modal { width: min(1180px, 95vw); height: 86vh; max-width: none; max-height: none; }
        .nm-lib-modal .nm-modal-header { display: flex; align-items: center; gap: 10px; }
        .nm-lib-sub { font-weight: 400; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #6b7280); }
        .nm-lib-close { margin-left: auto; background: none; border: none; font-size: var(--font-size-4xl, 24px); line-height: 1; color: var(--text-dim, #6b7280); cursor: pointer; }
        .nm-lib-body { flex: 1; min-height: 0; display: flex; }
        .nm-lib-side { width: 300px; flex-shrink: 0; border-right: 1px solid var(--border, #e5e7eb); display: flex; flex-direction: column; min-height: 0; }
        .nm-lib-side .nm-shape-search { margin: var(--space-3, 12px) var(--space-3, 12px) var(--space-2, 8px); }
        .nm-lib-side .nm-seg { margin: 0 var(--space-3, 12px) var(--space-2, 8px); align-self: flex-start; }
        .nm-lib-list { flex: 1; overflow-y: auto; padding: 0 6px 10px; }
        .nm-lib-group {
            font-size: var(--font-size-xs, 11px); font-weight: 600; text-transform: uppercase; letter-spacing: 0.4px;
            color: var(--text-dim, #6b7280); padding: 10px var(--space-2, 8px) var(--space-1, 4px);
        }
        .nm-lib-item {
            display: flex; align-items: center; gap: 6px; width: 100%; text-align: left;
            background: none; border: none; border-radius: var(--radius-sm, 4px); padding: 6px var(--space-2, 8px); cursor: pointer;
            font: inherit; font-size: var(--font-size-sm, 12px); color: var(--text, #111827);
        }
        .nm-lib-item:hover { background: var(--surface-hover, #f9fafb); }
        .nm-lib-item.active { background: var(--nm-accent-soft, #ecfeff); color: #0e7490; font-weight: 600; }
        .nm-lib-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .nm-lib-badge { color: #16a34a; font-weight: 700; }
        .nm-lib-n { color: var(--text-dim, #6b7280); font-variant-numeric: tabular-nums; }
        .nm-lib-main { flex: 1; min-width: 0; display: flex; flex-direction: column; min-height: 0; padding: var(--space-4, 16px) var(--space-5, 20px) 0; }
        .nm-lib-placeholder { margin: auto; color: var(--text-dim, #6b7280); font-size: var(--font-size-md, 13px); text-align: center; max-width: 360px; line-height: 1.5; }
        .nm-lib-head { display: flex; gap: var(--space-4, 16px); align-items: flex-start; justify-content: space-between; }
        .nm-lib-titles h3 { margin: 0 0 6px; font-size: var(--font-size-xl, 16px); color: var(--text, #111827); }
        .nm-lib-meta { display: flex; flex-wrap: wrap; gap: var(--space-1, 4px) var(--space-4, 16px); font-size: var(--font-size-sm, 12px); color: var(--text-dim, #6b7280); }
        .nm-lib-meta strong { color: var(--text-muted, #374151); font-weight: 600; }
        .nm-lib-meta a { color: #0e7490; }
        .nm-lib-actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: var(--space-2, 8px); flex-shrink: 0; max-width: 300px; }
        .nm-lib-done { color: #16a34a; font-weight: 600; font-size: var(--font-size-md, 13px); }
        .nm-lib-used { width: 100%; text-align: right; font-size: var(--font-size-xs, 11px); color: var(--text-dim, #6b7280); }
        .nm-lib-progress { width: 260px; }
        .nm-lib-bar { height: 8px; border-radius: var(--radius-pill, 999px); background: var(--border, #e5e7eb); overflow: hidden; }
        .nm-lib-bar span { display: block; height: 100%; background: var(--nm-accent, #06b6d4); transition: width 0.25s ease; }
        .nm-lib-progress-text { font-size: var(--font-size-xs, 11px); color: var(--text-dim, #6b7280); margin-top: var(--space-1, 4px); text-align: right; }
        .nm-lib-icon-search { margin: 14px 0 10px; }
        .nm-lib-grid {
            flex: 1; overflow-y: auto; display: grid; grid-template-columns: repeat(auto-fill, minmax(92px, 1fr));
            gap: 6px; align-content: start; padding-bottom: var(--space-3, 12px);
        }
        .nm-lib-icon {
            display: flex; flex-direction: column; align-items: center; gap: var(--space-1, 4px); padding: var(--space-2, 8px) var(--space-1, 4px);
            border: 1px solid var(--border-soft, #f3f4f6); border-radius: var(--radius-md, 6px); background: var(--surface, #fff);
        }
        .nm-lib-icon img { width: 44px; height: 44px; object-fit: contain; }
        .nm-lib-icon span {
            font-size: var(--font-size-xs, 11px); color: var(--text-dim, #6b7280); max-width: 100%;
            overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        }
        .nm-lib-more { padding: 6px 0 14px; text-align: center; }
        .nm-lib-foot { padding: 10px var(--space-5, 20px); border-top: 1px solid var(--border, #e5e7eb); font-size: var(--font-size-xs, 11px); color: var(--text-dim, #6b7280); line-height: 1.5; }

        /* ---- GH #433: palette tabs, the shape library, shapes on the canvas, the Format panel ---- */
        .nm-palette-tabs { padding: 0; gap: 0; }
        .nm-palette-tab {
            flex: 1;
            background: none;
            border: none;
            border-bottom: 2px solid transparent;
            padding: 11px var(--space-2, 8px) 9px;
            font: inherit;
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--text-dim, #6b7280);
            cursor: pointer;
        }
        .nm-palette-tab:hover { color: var(--text, #111827); }
        .nm-palette-tab.active { color: var(--text, #111827); border-bottom-color: var(--nm-accent, #06b6d4); }
        /* GH #641: the node panel's Diagram / CMDB tabs - the palette's tabs, under the panel's header. */
        .nm-detail-tabs { display: flex; flex-shrink: 0; border-bottom: 1px solid var(--border); }
        .nm-shape-palette { flex: 1; min-height: 0; display: flex; flex-direction: column; }
        .nm-shape-search {
            margin: 10px 10px 2px;
            padding: 6px var(--space-2, 8px);
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-sm, 4px);
            font: inherit;
            font-size: var(--font-size-sm, 12px);
            background: var(--surface, #fff);
            color: var(--text, #111827);
        }
        .nm-shape-palette-body { flex: 1; overflow-y: auto; padding: 0 10px 10px; }
        .nm-shape-cat {
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: var(--text-dim, #6b7280);
            margin: var(--space-3, 12px) 0 6px;
        }
        .nm-shape-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: var(--space-1, 4px); }
        .nm-shape-tile {
            height: 46px;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 1px solid transparent;
            border-radius: 5px;
            cursor: grab;
        }
        .nm-shape-tile:hover { border-color: var(--border, #e5e7eb); background: var(--surface-hover, #f9fafb); }
        .nm-shape-tile svg { overflow: visible; }

        .nm-shape { position: absolute; z-index: 0; cursor: move; transform-origin: 50% 50%; user-select: none; }
        .nm-shape.is-front { z-index: 6; }
        .nm-shape > .nm-shape-svg { position: absolute; left: 0; top: 0; overflow: visible; pointer-events: none; }
        .nm-shape-tile .nm-shape-svg { display: block; pointer-events: none; }
        .nm-shape.selected { outline: 1.5px dashed #06b6d4; outline-offset: 4px; }
        .nm-shape-text { position: absolute; display: flex; flex-direction: column; overflow: hidden; pointer-events: none; }
        .nm-shape-text-inner { width: 100%; white-space: pre-wrap; overflow-wrap: anywhere; line-height: 1.25; outline: none; }
        .nm-shape-text-inner[contenteditable="true"] { pointer-events: auto; cursor: text; min-height: 1.25em; background: rgba(255,255,255,0.55); }
        .nm-shape-handle {
            position: absolute;
            width: 9px;
            height: 9px;
            background: #fff;
            border: 1.5px solid #06b6d4;
            border-radius: 2px;
            transform: translate(-50%, -50%);
            z-index: 2;
        }
        .nm-shape-handle[data-dir="nw"] { left: 0;    top: 0;    cursor: nwse-resize; }
        .nm-shape-handle[data-dir="n"]  { left: 50%;  top: 0;    cursor: ns-resize; }
        .nm-shape-handle[data-dir="ne"] { left: 100%; top: 0;    cursor: nesw-resize; }
        .nm-shape-handle[data-dir="e"]  { left: 100%; top: 50%;  cursor: ew-resize; }
        .nm-shape-handle[data-dir="se"] { left: 100%; top: 100%; cursor: nwse-resize; }
        .nm-shape-handle[data-dir="s"]  { left: 50%;  top: 100%; cursor: ns-resize; }
        .nm-shape-handle[data-dir="sw"] { left: 0;    top: 100%; cursor: nesw-resize; }
        .nm-shape-handle[data-dir="w"]  { left: 0;    top: 50%;  cursor: ew-resize; }
        .nm-editor.is-presenting .nm-shape-handle,
        .nm-canvas-inner.is-exporting .nm-shape-handle { display: none !important; }
        .nm-editor.is-presenting .nm-shape.selected,
        .nm-canvas-inner.is-exporting .nm-shape.selected { outline: none; }

        /* A CMDB node with its own style: border and shadow through custom properties so the
           selected ring below still wins; fill, corners and opacity are inline. */
        .nm-node.has-style {
            border-width: var(--nms-bw, 1.5px);
            border-style: var(--nms-bs, solid);
            border-color: var(--nms-bc, var(--nmc, transparent));
            box-shadow: var(--nms-shadow, none);
        }
        .nm-node.is-planned.has-style { border-style: var(--nms-bs, dashed); border-color: var(--nms-bc, #fcd34d); }
        .nm-node.has-style.selected {
            border-color: #06b6d4;
            box-shadow: 0 0 0 3px rgba(6,182,212,0.18), 0 4px 12px rgba(6,182,212,0.18);
        }

        /* Discussion #503: Marker - a coloured dot in place of the icon, small enough for one room of a
           floor plan, with no white box over the plan behind it. Its colour is the node colour. */
        /* TRAP: also beat .nm-node.has-colour, which tints the box and its border in the node colour -
           on a marker that drew a pale pill round every coloured dot (found making the #503 guide). */
        .nm-node.is-marker, .nm-node.is-marker:hover, .nm-node.is-marker.selected,
        .nm-node.is-marker.has-colour, .nm-node.is-marker.has-colour:hover { background: transparent; border-color: transparent; box-shadow: none; }
        .nm-node.is-marker.selected, .nm-node.is-marker.has-colour.selected { border-color: var(--nm-accent, #06b6d4); }
        .nm-node-dot { display: block; width: 16px; height: 16px; border-radius: 50%; box-sizing: border-box;
            background: var(--nmc, var(--nm-accent, #0e7490)); border: 2px solid var(--surface, #fff); box-shadow: 0 0 0 1px var(--text-dim, #64748b); }
        /* A name moved away from its node (labelDx / labelDy), joined to it by .nm-leader. */
        .nm-node-tag { position: absolute; z-index: 2; white-space: nowrap; cursor: grab; user-select: none;
            font-size: var(--font-size-xs, 11px); font-weight: 600; color: var(--text, #1f2937); line-height: 1.3;
            background: var(--surface, #fff); border: 1px solid transparent; border-radius: var(--radius-sm, 4px); padding: 0 var(--space-1, 4px); }
        .nm-node-tag:hover { border-color: var(--nm-accent, #06b6d4); }
        .nm-node-tag.selected { border-color: var(--nm-accent, #06b6d4); outline: 2px solid var(--nm-accent-soft, #cffafe); }
        .nm-editor.is-presenting .nm-node-tag.selected { border-color: transparent; outline: none; }
        .nm-leader { stroke-width: 1.25; pointer-events: none; }
        #ndLabelHint { display: block; }
        /* Details on hover while presenting (showHoverCard). */
        .nm-hover-card { position: fixed; z-index: 2003; pointer-events: none; min-width: 200px; max-width: 320px;
            background: var(--surface, #fff); color: var(--text, #0f172a); border: 1px solid var(--border, #e2e8f0);
            border-radius: var(--radius-md, 8px); box-shadow: var(--shadow, 0 10px 30px rgba(15, 23, 42, 0.2)); padding: var(--space-2, 8px) var(--space-3, 12px); }
        .nm-hover-card[hidden] { display: none; }
        .nm-hover-name { font-weight: 700; font-size: var(--font-size-sm, 13px); }
        .nm-hover-class { color: var(--text-dim, #64748b); font-size: var(--font-size-xs, 12px); margin-bottom: var(--space-1, 4px); }
        .nm-hover-note { color: var(--text-dim, #64748b); font-size: var(--font-size-xs, 12px); margin-top: var(--space-1, 4px); }

        .nm-fmt-section { border-top: 1px solid var(--border-soft, #f3f4f6); padding: 10px 0 6px; }
        .nm-fmt-section:first-child { border-top: 0; padding-top: 0; }
        .nm-fmt-title {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: var(--text-dim, #6b7280);
            margin-bottom: var(--space-2, 8px);
        }
        .nm-fmt-row { display: flex; justify-content: space-between; align-items: center; gap: var(--space-2, 8px); padding: var(--space-1, 4px) 0; font-size: var(--font-size-md, 13px); }
        .nm-fmt-row > span:first-child { color: var(--text-dim, #6b7280); }
        .nm-fmt-sub { padding-left: 10px; }
        .nm-fmt-inline { display: inline-flex; align-items: center; gap: 6px; }
        .nm-fmt-colour { width: 30px; height: 24px; padding: 0; border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-sm, 4px); background: none; cursor: pointer; }
        .nm-fmt-select, .nm-fmt-n, .nm-fmt-num input {
            font: inherit;
            font-size: var(--font-size-sm, 12px);
            padding: 3px 5px;
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-sm, 4px);
            background: var(--surface, #fff);
            color: var(--text, #111827);
            box-sizing: border-box;
        }
        .nm-fmt-select { max-width: 150px; }
        .nm-fmt-n { width: 58px; }
        .nm-fmt-range { width: 110px; }
        .nm-fmt-val { font-size: var(--font-size-xs, 11px); color: var(--text-dim, #6b7280); min-width: 34px; text-align: right; }
        .nm-fmt-nums { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; margin-bottom: 6px; }
        .nm-fmt-num { display: flex; flex-direction: column; gap: 2px; font-size: var(--font-size-xs, 11px); color: var(--text-dim, #6b7280); }
        .nm-fmt-num input { width: 100%; }
        .nm-fmt-num-inline { flex-direction: row; align-items: center; gap: var(--space-1, 4px); }
        .nm-fmt-num-inline input { width: 58px; }
        .nm-fmt-btns { display: flex; flex-wrap: wrap; gap: 6px; margin: var(--space-2, 8px) 0 var(--space-1, 4px); }
        .nm-fmt-danger { color: #b91c1c; border-color: #fecaca; }
        .nm-fmt-presets { display: grid; grid-template-columns: repeat(5, 1fr); gap: 5px; margin-bottom: var(--space-2, 8px); }
        .nm-fmt-preset { height: 26px; border: 1.5px solid; border-radius: var(--radius-sm, 4px); font-weight: 600; font-size: var(--font-size-xs, 11px); cursor: pointer; padding: 0; }
        .nm-fmt-toggles button { min-width: 28px; }
        .nm-fmt-bold { font-weight: 700; }
        .nm-fmt-italic { font-style: italic; }
        .nm-fmt-underline { text-decoration: underline; }

        .nm-connector-line.dashed {
            stroke-dasharray: 6 4;
        }
        /* GH #433: Solid / Dashed under the selected connector */
        .nm-conn-style {
            position: absolute;
            z-index: 10;
            display: flex;
            background: var(--surface, #fff);
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-sm, 4px);
            box-shadow: 0 2px 8px rgba(0,0,0,0.12);
            overflow: hidden;
            transform: translateX(-50%);
        }
        .nm-conn-style button {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: transparent;
            border: none;
            padding: var(--space-1, 4px) 10px;
            font-size: var(--font-size-sm, 12px);
            font-family: inherit;
            color: var(--text-dim, #6b7280);
            cursor: pointer;
        }
        .nm-conn-style button + button { border-left: 1px solid var(--border, #e5e7eb); }
        .nm-conn-style button:hover { background: var(--surface-hover, #f9fafb); color: var(--text, #111827); }
        .nm-conn-style button.active { color: #0e7490; font-weight: 600; }
        .nm-conn-style svg { display: block; }
        .nm-editor.is-presenting .nm-conn-style { display: none !important; }
        .nm-connector-hit {
            fill: none;
            stroke: transparent;
            stroke-width: 14;
            pointer-events: stroke;
            cursor: pointer;
        }
        .nm-temp-connector {
            fill: none;
            stroke: #06b6d4;
            stroke-width: 2;
            stroke-dasharray: 6 4;
            pointer-events: none;
            opacity: 0.8;
        }
        /* Page-size guide (anchored at canvas origin, scaled to paper size) */
        .nm-page-outline-fill {
            fill: white;
            opacity: 0.55;          /* lets the dot-grid bleed through, distinguishes page from off-page */
            pointer-events: none;
        }
        .nm-page-outline-border {
            fill: none;
            stroke: #06b6d4;
            stroke-width: 1.5;
            stroke-dasharray: 8 5;
            opacity: 0.75;
            pointer-events: none;
        }
        .nm-page-outline-label {
            fill: #0e7490;
            font-size: var(--font-size-xs, 11px);
            font-family: inherit;
            font-weight: 600;
            text-transform: capitalize;
            opacity: 0.85;
            pointer-events: none;
            user-select: none;
        }
        /* Header/footer branding overlay — absolute-positioned inside .nm-canvas
           so it aligns with the page outline at SVG coords 0..dims.w. HTML
           (not SVG) so the {{logo}} token can render as an <img>. */
        .nm-brand-header, .nm-brand-footer {
            position: absolute;
            left: 0;
            height: 32px;
            display: flex;
            align-items: center;
            padding: 0 var(--space-3, 12px);
            pointer-events: none;
            z-index: 1;
            color: #334155;
            font-size: var(--font-size-sm, 12px);
            box-sizing: border-box;
            gap: var(--space-3, 12px);
        }
        .nm-brand-slot {
            flex: 1;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            min-width: 0;
        }
        .nm-brand-slot.left   { text-align: left; }
        .nm-brand-slot.center { text-align: center; }
        .nm-brand-slot.right  { text-align: right; }
        .nm-brand-logo {
            max-height: 28px;
            max-width: 140px;
            vertical-align: middle;
        }
        /* Branding settings modal — 6 slot inputs in a 3-column header/footer grid */
        .nm-brand-grid {
            display: grid;
            grid-template-columns: 70px 1fr 1fr 1fr;
            gap: var(--space-2, 8px) 10px;
            align-items: center;
            margin-top: var(--space-2, 8px);
        }
        .nm-brand-grid .row-label {
            font-size: var(--font-size-sm, 12px);
            font-weight: 600;
            color: var(--text-muted, #475569);
            text-align: right;
            padding-right: var(--space-1, 4px);
        }
        .nm-brand-grid .col-head {
            font-size: var(--font-size-xs, 11px);
            font-weight: 700;
            color: var(--text-faint, #94a3b8);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            text-align: center;
        }
        .nm-brand-grid input {
            width: 100%;
            padding: 6px var(--space-2, 8px);
            border: 1px solid var(--border, #d1d5db);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-sm, 12px);
            font-family: inherit;
            box-sizing: border-box;
        }
        .nm-brand-grid input:focus {
            outline: none;
            border-color: var(--nm-accent, #06b6d4);
            box-shadow: 0 0 0 3px rgba(6,182,212,0.12);
        }
        .nm-brand-tokens {
            background: #f0f9ff;
            border: 1px solid #bae6fd;
            border-radius: var(--radius-md, 6px);
            padding: 10px var(--space-3, 12px);
            margin-top: 14px;
            font-size: var(--font-size-xs, 11px);
            color: #075985;
            line-height: 1.7;
        }
        .nm-brand-tokens code {
            background: #ffffff;
            border: 1px solid #bae6fd;
            border-radius: 3px;
            padding: 1px 5px;
            font-size: var(--font-size-xs, 11px);
            color: var(--nm-accent-hover, #0891b2);
            font-family: 'Consolas', 'Monaco', monospace;
        }
        .nm-connector-label-bg {
            fill: white;
            stroke: #e5e7eb;
            stroke-width: 1;
            cursor: pointer;
        }
        .nm-connector-label {
            fill: #1f2937;
            font-size: var(--font-size-xs, 11px);
            font-family: inherit;
            text-anchor: middle;
            user-select: none;
            cursor: pointer;
        }
        .nm-connector-label-input {
            position: absolute;
            z-index: 10;
            width: 160px;
            height: 28px;
            padding: var(--space-1, 4px) var(--space-2, 8px);
            font-size: var(--font-size-sm, 12px);
            font-family: inherit;
            color: #1f2937;
            background: white;
            border: 1.5px solid #06b6d4;
            border-radius: var(--radius-sm, 4px);
            box-shadow: 0 2px 8px rgba(6,182,212,0.25);
            outline: none;
            box-sizing: border-box;
        }
        .nm-connector-label-input::placeholder { color: #9ca3af; font-style: italic; font-size: var(--font-size-xs, 11px); }

        /* ---- Edge handles (start a connector drag) ---- */
        .nm-edge-handle {
            position: absolute;
            width: 10px;
            height: 10px;
            background: #06b6d4;
            border: 2px solid white;
            border-radius: 50%;
            box-shadow: 0 1px 3px rgba(0,0,0,0.2);
            cursor: crosshair;
            opacity: 0;
            transform: translate(-50%, -50%);
            transition: opacity 0.12s, transform 0.12s;
            z-index: 5;
            pointer-events: auto;
        }
        .nm-node:hover .nm-edge-handle,
        .nm-node.selected .nm-edge-handle { opacity: 1; }
        .nm-edge-handle:hover { transform: translate(-50%, -50%) scale(1.3); background: var(--nm-accent-hover, #0891b2); }

        /* ---- Versions dropdown (anchored to the Versions button in the toolbar) ---- */
        .nm-versions-wrap { position: relative; }
        .nm-versions-dropdown {
            position: absolute;
            top: calc(100% + 6px);
            right: 0;
            min-width: 320px;
            max-width: 400px;
            max-height: 380px;
            overflow-y: auto;
            background: var(--surface, #fff);
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-md, 6px);
            box-shadow: 0 8px 24px rgba(0,0,0,0.12);
            z-index: 100;
        }
        .nm-vd-loading,
        .nm-vd-empty {
            padding: var(--space-5, 20px) var(--space-4, 16px);
            text-align: center;
            color: var(--text-faint, #9ca3af);
            font-size: var(--font-size-md, 13px);
        }
        .nm-vd-row {
            display: flex;
            flex-direction: column;
            gap: 2px;
            padding: 10px 14px;
            border-bottom: 1px solid var(--border-soft, #f3f4f6);
            cursor: pointer;
            text-decoration: none;
            color: inherit;
            transition: background 0.12s;
        }
        .nm-vd-row:last-child { border-bottom: 0; }
        .nm-vd-row:hover { background: var(--nm-accent-soft, #ecfeff); }
        .nm-vd-row.active { background: var(--nm-accent-soft, #ecfeff); }
        .nm-vd-row-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: var(--space-2, 8px);
        }
        .nm-vd-label {
            font-size: var(--font-size-md, 13px);
            font-weight: 600;
            color: var(--text, #111827);
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            flex: 1;
            min-width: 0;
        }
        .nm-vd-row-meta {
            font-size: var(--font-size-xs, 11px);
            color: var(--text-dim, #6b7280);
        }
        .nm-vd-pill {
            display: inline-block;
            padding: 1px 7px;
            border-radius: var(--radius-pill, 999px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 700;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            flex-shrink: 0;
        }
        .nm-vd-pill.current  { background: var(--nm-accent-soft, #ecfeff); color: #0e7490; border: 1px solid #a5f3fc; }
        .nm-vd-pill.readonly { background: #fff7ed; color: #c2410c; border: 1px solid #fed7aa; }
        .nm-vd-pill.viewing  { background: var(--nm-accent, #06b6d4); color: white; }

        /* ---- Node detail panel (slides in beside canvas when a node is selected) ---- */
        .nm-detail-panel {
            width: 0;
            background: var(--surface, #fff);
            border-left: 1px solid var(--border, #e5e7eb);
            display: flex;
            flex-direction: column;
            flex-shrink: 0;
            overflow: hidden;
            transition: width 0.18s ease;
        }
        .nm-detail-panel.open { width: 320px; }
        .nm-detail-header {
            padding: 14px var(--space-4, 16px);
            border-bottom: 1px solid var(--border, #e5e7eb);
            background: var(--surface-2, #fafbfc);
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 10px;
            flex-shrink: 0;
        }
        .nm-detail-title-area {
            display: flex;
            gap: 10px;
            min-width: 0;
            flex: 1;
            align-items: center;
        }
        .nm-detail-icon {
            color: #0e7490;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .nm-detail-title-text { min-width: 0; }
        .nm-detail-title-text h3 {
            margin: 0;
            font-size: var(--font-size-lg, 14px);
            font-weight: 600;
            color: var(--text, #111827);
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .nm-detail-subtitle {
            font-size: var(--font-size-xs, 11px);
            color: var(--text-dim, #6b7280);
            margin-top: 2px;
        }
        .nm-detail-close {
            background: transparent;
            border: 0;
            color: var(--text-faint, #9ca3af);
            font-size: var(--font-size-4xl, 24px);
            line-height: 1;
            cursor: pointer;
            padding: 0 var(--space-1, 4px);
        }
        .nm-detail-close:hover { color: var(--text, #111827); }
        .nm-detail-body {
            flex: 1;
            overflow-y: auto;
            padding: 14px var(--space-4, 16px);
        }
        .nm-detail-section { margin-bottom: 14px; }
        .nm-detail-field {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            padding: 6px 0;
            border-bottom: 1px solid var(--border-soft, #f3f4f6);
            font-size: var(--font-size-md, 13px);
        }
        .nm-detail-field:last-child { border-bottom: 0; }
        .nm-detail-label { color: var(--text-dim, #6b7280); flex-shrink: 0; }
        .nm-detail-value { color: var(--text, #111827); text-align: right; word-break: break-word; }
        .nm-detail-value a { color: #0e7490; text-decoration: none; }
        .nm-detail-value a:hover { text-decoration: underline; }
        .nm-detail-planned-pill {
            display: inline-block;
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
            padding: 1px 6px;
            border-radius: var(--radius-pill, 999px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 700;
            letter-spacing: 0.5px;
            margin-right: var(--space-1, 4px);
            vertical-align: middle;
        }
        .nm-detail-footer {
            padding: var(--space-3, 12px) var(--space-4, 16px);
            border-top: 1px solid var(--border, #e5e7eb);
            background: var(--surface-2, #fafbfc);
            flex-shrink: 0;
        }
        .nm-detail-footer .nm-btn { width: 100%; padding: 9px 14px; }

        /* ---- Properties sub-section (CMDB property values for the bound object) ---- */
        .nm-detail-section-header {
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            color: var(--text-dim, #6b7280);
            text-transform: uppercase;
            letter-spacing: 0.6px;
            padding: 0 0 var(--space-2, 8px) 0;
            border-bottom: 1px solid var(--border-soft, #f3f4f6);
            margin-bottom: var(--space-2, 8px);
            display: flex;
            justify-content: space-between;
            align-items: baseline;
        }
        .nm-detail-section-sub {
            font-size: var(--font-size-xs, 11px);
            color: var(--text-faint, #9ca3af);
            font-weight: 500;
            text-transform: none;
            letter-spacing: 0;
        }
        .nm-prop-loading,
        .nm-prop-empty {
            padding: var(--space-2, 8px) 0;
            color: var(--text-faint, #9ca3af);
            font-size: var(--font-size-sm, 12px);
            font-style: italic;
        }
        .nm-prop-row {
            padding: 7px 0;
            border-bottom: 1px solid var(--border-soft, #f3f4f6);
        }
        .nm-prop-row:last-child { border-bottom: 0; }
        .nm-prop-label {
            display: block;
            font-size: var(--font-size-xs, 11px);
            color: var(--text-dim, #6b7280);
            margin-bottom: 3px;
        }
        .nm-prop-value {
            display: block;
            font-size: var(--font-size-md, 13px);
            color: var(--text, #111827);
            line-height: 1.45;
            word-break: break-word;
        }
        .nm-prop-value.bool-yes { color: #166534; font-weight: 500; }
        .nm-prop-value.bool-no  { color: var(--text-dim, #6b7280); }
        .nm-prop-pill {
            display: inline-block;
            padding: 2px var(--space-2, 8px);
            border-radius: var(--radius-pill, 999px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 500;
            background: #f3f4f6;
            color: var(--text-muted, #374151);
            border: 1px solid var(--border, #e5e7eb);
            max-width: 100%;
            word-break: break-word;
        }
        .nm-prop-ref {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 3px 9px;
            border-radius: var(--radius-pill, 999px);
            font-size: var(--font-size-sm, 12px);
            font-weight: 500;
            background: #fce7f3;
            color: #9d174d;
            border: 1px solid #fbcfe8;
            text-decoration: none;
            max-width: 100%;
        }
        .nm-prop-ref:hover { background: #fbcfe8; }
        .nm-prop-ref-class {
            font-size: var(--font-size-xs, 11px);
            color: #be185d;
            opacity: 0.8;
        }

        /* ---- Detail panel: icon row + icon picker triggers ---- */
        .nm-detail-icon-row {
            display: flex;
            align-items: center;
            gap: var(--space-2, 8px);
        }
        .nm-detail-icon-preview {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 28px; height: 28px;
            color: #0e7490;
            background: var(--nm-accent-soft, #ecfeff);
            border-radius: var(--radius-md, 6px);
            border: 1px solid #a5f3fc;
            flex-shrink: 0;
        }
        .nm-detail-icon-btn {
            padding: var(--space-1, 4px) 10px;
            font-size: var(--font-size-xs, 11px);
            font-weight: 500;
            color: #0e7490;
            background: var(--surface, #fff);
            border: 1px solid #a5f3fc;
            border-radius: var(--radius-sm, 4px);
            cursor: pointer;
            transition: background 0.12s;
        }
        .nm-detail-icon-btn:hover { background: var(--nm-accent-soft, #ecfeff); }
        .nm-detail-icon-reset {
            color: var(--text-dim, #6b7280);
            border-color: #e5e7eb;
        }
        .nm-detail-icon-reset:hover { background: var(--surface-hover, #f9fafb); color: var(--text, #111827); }

        /* ---- Icon picker modal ---- */
        .nm-ip-search-wrap { margin-bottom: var(--space-3, 12px); }
        .nm-ip-search {
            width: 100%;
            padding: 9px var(--space-3, 12px);
            border: 1px solid var(--border, #d1d5db);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
            box-sizing: border-box;
        }
        .nm-ip-search:focus {
            outline: none;
            border-color: var(--nm-accent, #06b6d4);
            box-shadow: 0 0 0 3px rgba(6,182,212,0.12);
        }
        .nm-ip-grid {
            max-height: 440px;
            overflow-y: auto;
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-sm, 4px);
            background: var(--surface-2, #fafbfc);
            padding: var(--space-1, 4px);
        }
        .nm-ip-category {
            padding: var(--space-2, 8px) var(--space-2, 8px) var(--space-1, 4px) var(--space-2, 8px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            color: var(--text-dim, #6b7280);
            text-transform: uppercase;
            letter-spacing: 0.6px;
        }
        .nm-ip-category-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(78px, 1fr));
            gap: 6px;
            padding: 0 var(--space-1, 4px) var(--space-3, 12px) var(--space-1, 4px);
        }
        .nm-ip-tile {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: var(--space-1, 4px);
            padding: var(--space-2, 8px) var(--space-1, 4px) 6px var(--space-1, 4px);
            background: var(--surface, #fff);
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-md, 6px);
            cursor: pointer;
            transition: border-color 0.12s, background 0.12s, box-shadow 0.12s;
        }
        .nm-ip-tile:hover {
            border-color: var(--nm-accent, #06b6d4);
            background: var(--nm-accent-soft, #ecfeff);
            box-shadow: 0 2px 6px rgba(6,182,212,0.12);
        }
        .nm-ip-tile.selected {
            border-color: var(--nm-accent, #06b6d4);
            background: var(--nm-accent-soft, #ecfeff);
            box-shadow: 0 0 0 2px rgba(6,182,212,0.25);
        }
        .nm-ip-tile-icon {
            color: #0e7490;
            display: flex;
            align-items: center;
            justify-content: center;
            height: 28px;
        }
        .nm-ip-tile-name {
            font-size: var(--font-size-xs, 11px);
            font-weight: 500;
            color: var(--text, #1f2937);
            text-align: center;
            line-height: 1.2;
            word-break: break-word;
        }
        .nm-ip-empty {
            padding: 28px var(--space-4, 16px);
            text-align: center;
            color: var(--text-faint, #9ca3af);
            font-size: var(--font-size-md, 13px);
        }

        /* ---- Related-objects modal ---- */
        .nm-modal.nm-modal-wide { width: 560px; }
        .nm-rm-intro {
            font-size: var(--font-size-md, 13px);
            color: var(--text-dim, #6b7280);
            margin: 0 0 14px 0;
            line-height: 1.5;
        }
        .nm-rm-results {
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-sm, 4px);
            background: var(--surface-2, #fafbfc);
            max-height: 420px;
            overflow-y: auto;
        }
        .nm-rm-loading,
        .nm-rm-empty {
            padding: 28px var(--space-4, 16px);
            text-align: center;
            color: var(--text-faint, #9ca3af);
            font-size: var(--font-size-md, 13px);
        }
        .nm-rm-group {
            background: var(--surface, #fff);
        }
        .nm-rm-group + .nm-rm-group { border-top: 1px solid var(--border, #e5e7eb); }
        .nm-rm-group-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: var(--space-2, 8px) 14px;
            background: var(--surface-hover, #f9fafb);
            font-size: var(--font-size-xs, 11px);
            font-weight: 600;
            color: var(--text-dim, #6b7280);
            text-transform: uppercase;
            letter-spacing: 0.6px;
            border-bottom: 1px solid var(--border-soft, #f3f4f6);
        }
        .nm-rm-group-count { color: var(--text-faint, #9ca3af); font-weight: 500; }
        .nm-rm-row {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 9px 14px;
            border-bottom: 1px solid var(--border-soft, #f3f4f6);
            font-size: var(--font-size-md, 13px);
            cursor: pointer;
        }
        .nm-rm-row:last-child { border-bottom: 0; }
        .nm-rm-row:hover { background: var(--nm-accent-soft, #ecfeff); }
        .nm-rm-row.disabled { opacity: 0.55; cursor: not-allowed; background: var(--surface-2, #fafbfc); }
        .nm-rm-row.disabled:hover { background: var(--surface-2, #fafbfc); }
        .nm-rm-checkbox {
            margin: 0;
            width: 16px;
            height: 16px;
            accent-color: var(--nm-accent, #06b6d4);
            cursor: pointer;
            flex-shrink: 0;
        }
        .nm-rm-icon {
            color: #0e7490;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            width: 22px;
        }
        .nm-rm-main {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 1px;
        }
        .nm-rm-name {
            font-weight: 500;
            color: var(--text, #1f2937);
            display: flex;
            align-items: center;
            gap: 6px;
            min-width: 0;
        }
        .nm-rm-name-text {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .nm-rm-class {
            font-size: var(--font-size-xs, 11px);
            color: var(--text-dim, #6b7280);
        }
        .nm-rm-link-text {
            font-size: var(--font-size-xs, 11px);
            color: #0e7490;
            font-style: italic;
        }
        .nm-rm-onboard {
            font-size: var(--font-size-xs, 11px);
            color: var(--text-dim, #6b7280);
            background: #e5e7eb;
            padding: 1px 6px;
            border-radius: var(--radius-pill, 999px);
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .nm-rm-planned-pill {
            display: inline-block;
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
            padding: 1px 6px;
            border-radius: var(--radius-pill, 999px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 700;
            letter-spacing: 0.5px;
        }

        /* ---- Object picker modal ---- */
        .nm-picker-search-wrap { margin-bottom: var(--space-3, 12px); }
        .nm-picker-search {
            width: 100%;
            padding: 9px var(--space-3, 12px);
            border: 1px solid var(--border, #d1d5db);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
            box-sizing: border-box;
        }
        .nm-picker-search:focus {
            outline: none;
            border-color: var(--nm-accent, #06b6d4);
            box-shadow: 0 0 0 3px rgba(6,182,212,0.12);
        }
        .nm-picker-results {
            max-height: 320px;
            overflow-y: auto;
            border: 1px solid var(--border, #e5e7eb);
            border-radius: var(--radius-sm, 4px);
            background: var(--surface-2, #fafbfc);
        }
        .nm-picker-row {
            padding: 9px var(--space-3, 12px);
            border-bottom: 1px solid var(--border-soft, #f3f4f6);
            cursor: pointer;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: var(--space-3, 12px);
            font-size: var(--font-size-md, 13px);
            color: var(--text, #1f2937);
            background: var(--surface, #fff);
        }
        .nm-picker-row:last-child { border-bottom: 0; }
        .nm-picker-row:hover,
        .nm-picker-row.highlighted {
            background: var(--nm-accent-soft, #ecfeff);
            color: #0e7490;
        }
        .nm-picker-name {
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: var(--space-2, 8px);
        }
        .nm-picker-parent {
            font-size: var(--font-size-xs, 11px);
            color: var(--text-faint, #9ca3af);
        }
        .nm-picker-planned {
            display: inline-block;
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
            padding: 1px 6px;
            border-radius: var(--radius-pill, 999px);
            font-size: var(--font-size-xs, 11px);
            font-weight: 700;
            letter-spacing: 0.5px;
        }
        .nm-picker-empty {
            padding: 28px var(--space-4, 16px);
            text-align: center;
            color: var(--text-faint, #9ca3af);
            font-size: var(--font-size-md, 13px);
            background: var(--surface, #fff);
        }
        .nm-picker-empty a { color: var(--nm-accent, #06b6d4); }

        /* ---- Modal (Save as new version) ---- */
        .nm-modal-overlay {
            position: fixed; inset: 0;
            background: rgba(0,0,0,0.4);
            z-index: 1000;
            display: none;
            align-items: center;
            justify-content: center;
        }
        .nm-modal-overlay.active { display: flex; }
        /* Discussion #503: the Portal views dialog */
        .nm-pv-modal { width: 640px; }
        .nm-pv-intro { font-size: var(--font-size-md, 13px); color: var(--text-muted, #6b7280); margin: 0 0 var(--space-3, 12px); line-height: 1.5; }
        .nm-pv-note { font-size: var(--font-size-md, 13px); background: var(--warning-bg, #fffbeb); color: var(--warning-text, #92400e); border: 1px solid var(--warning-border, #fde68a);
                      border-radius: var(--radius-md, 6px); padding: var(--space-2, 8px) var(--space-3, 12px); margin-bottom: var(--space-3, 12px); line-height: 1.5; }
        .nm-pv-empty { font-size: var(--font-size-md, 13px); color: var(--text-faint, #9ca3af); padding: var(--space-3, 12px) 0; }
        .nm-pv-row { display: flex; align-items: center; gap: var(--space-2, 8px); padding: var(--space-2, 8px) 0; border-bottom: 1px solid var(--border, #e5e7eb); }
        .nm-pv-row-main { flex: 1; min-width: 0; }
        .nm-pv-row-name { font-weight: 600; font-size: var(--font-size-lg, 14px); color: var(--text, #111827); }
        .nm-pv-row-meta { font-size: var(--font-size-sm, 12px); color: var(--text-muted, #6b7280); }
        .nm-pv-field { margin-bottom: var(--space-4, 16px); }
        .nm-pv-label { display: block; font-weight: 600; font-size: var(--font-size-md, 13px); color: var(--text, #111827); margin-bottom: var(--space-1, 4px); }
        .nm-pv-field input[type=text] { width: 100%; box-sizing: border-box; padding: var(--space-2, 8px); border: 1px solid var(--border, #d1d5db);
                                        border-radius: var(--radius-md, 6px); font-size: var(--font-size-lg, 14px); background: var(--surface, #fff); color: var(--text, #111827); }
        .nm-pv-sub { font-weight: 600; font-size: var(--font-size-sm, 12px); color: var(--text-muted, #6b7280); margin: var(--space-2, 8px) 0 var(--space-1, 4px); }
        .nm-pv-hint { font-size: var(--font-size-sm, 12px); color: var(--text-faint, #9ca3af); font-weight: normal; }
        .nm-pv-list { display: flex; flex-wrap: wrap; gap: var(--space-1, 4px) var(--space-4, 16px); }
        .nm-pv-radios { display: flex; gap: var(--space-4, 16px); }
        .nm-pv-check { display: inline-flex; align-items: center; gap: var(--space-1, 4px); font-size: var(--font-size-md, 13px); color: var(--text, #111827); cursor: pointer; }
        .nm-pv-chosen { margin-top: var(--space-2, 8px); padding-left: var(--space-4, 16px); }
        .nm-pv-class { padding: var(--space-2, 8px) 0; border-bottom: 1px solid var(--border, #e5e7eb); }
        body.module-read-only #portalBtn { display: none; }
        /* Discussion #503: linked items in the hover card (portal views) */
        .nm-hover-linked { margin-top: var(--space-2, 8px); border-top: 1px solid var(--border, #e5e7eb); padding-top: var(--space-1, 4px); }
        .nm-hover-linked-item { padding: var(--space-1, 4px) 0; }
        .nm-hover-linked-name { font-weight: 600; font-size: var(--font-size-md, 13px); }
        .nm-hover-linked-name .nm-hover-class { display: inline; font-weight: normal; }
        body.nm-portal .nm-hover-card { max-height: calc(100vh - 16px); overflow-y: auto; }
        .nm-modal {
            background: var(--surface, #fff);
            border-radius: var(--radius-lg, 8px);
            width: 480px;
            max-width: 95vw;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
        }
        .nm-modal-header {
            padding: var(--space-4, 16px) 22px;
            border-bottom: 1px solid var(--border, #e5e7eb);
            font-weight: 600;
            font-size: var(--font-size-xl, 16px);
            color: var(--text, #111827);
        }
        .nm-modal-body { padding: 22px; flex: 1; overflow-y: auto; }
        .nm-modal-actions {
            padding: 14px 22px;
            border-top: 1px solid var(--border, #e5e7eb);
            display: flex;
            gap: 10px;
            justify-content: flex-end;
        }
        .nm-form-group { margin-bottom: 14px; }
        .nm-form-group label {
            display: block;
            font-size: var(--font-size-md, 13px);
            font-weight: 500;
            color: var(--text-muted, #374151);
            margin-bottom: 5px;
        }
        .nm-form-group input, .nm-form-group textarea {
            width: 100%;
            padding: 9px var(--space-3, 12px);
            border: 1px solid var(--border, #d1d5db);
            border-radius: var(--radius-sm, 4px);
            font-size: var(--font-size-lg, 14px);
            font-family: inherit;
            box-sizing: border-box;
        }
        .nm-form-group textarea { resize: vertical; min-height: 70px; }
        .nm-form-group input:focus, .nm-form-group textarea:focus {
            outline: none;
            border-color: var(--nm-accent, #06b6d4);
            box-shadow: 0 0 0 3px rgba(6,182,212,0.12);
        }
        .nm-form-group small { color: #6b7280; font-size: var(--font-size-sm, 12px); display: block; margin-top: var(--space-1, 4px); }

        /* ---- Present mode: hide all chrome and show only the diagram.
           Toggled by adding .is-presenting to .nm-editor. The canvas itself
           stays visible and takes the full editor area. F11 is left to the
           browser/user for a true fullscreen escalation. ---- */
        .nm-present-exit {
            position: fixed;
            top: 14px;
            right: 14px;
            z-index: 2000;
            display: none;             /* shown only in present mode */
            padding: var(--space-2, 8px) 14px;
            background: rgba(15, 23, 42, 0.85);
            color: white;
            border: none;
            border-radius: var(--radius-pill, 999px);
            cursor: pointer;
            font-size: var(--font-size-sm, 12px);
            font-weight: 600;
            letter-spacing: 0.3px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.25);
        }
        .nm-present-exit:hover { background: rgba(15, 23, 42, 1); }
        .nm-editor.is-presenting .nm-editor-bar,
        .nm-editor.is-presenting .nm-meta-row,
        .nm-editor.is-presenting .nm-readonly-banner,
        .nm-editor.is-presenting .nm-palette,
        .nm-editor.is-presenting .nm-detail-panel { display: none !important; }
        /* Discussion #503: Read only places nothing, so no palette of things to place. */
        body.module-read-only .nm-palette { display: none !important; }
        .nm-editor.is-presenting .nm-present-exit { display: block; }
        /* Discussion #503: zoom while presenting - bottom right, out of the diagram's way. */
        .nm-present-zoom { position: fixed; bottom: 14px; right: 14px; z-index: 2000; display: none; gap: var(--space-1, 4px);
                           padding: var(--space-1, 4px); background: rgba(15, 23, 42, 0.85); border-radius: var(--radius-pill, 999px); box-shadow: 0 4px 12px rgba(0,0,0,0.25); }
        .nm-present-zoom button { background: transparent; color: white; border: none; border-radius: var(--radius-pill, 999px); cursor: pointer;
                                  min-width: 32px; height: 28px; padding: 0 10px; font-size: var(--font-size-sm, 12px); font-weight: 600; }
        .nm-present-zoom button:hover, .nm-present-zoom button:focus-visible { background: rgba(255, 255, 255, 0.18); outline: none; }
        .nm-editor.is-presenting .nm-present-zoom { display: flex; }
        /* Discussion #503: the Layers list while presenting, above the zoom pill. */
        .nm-present-zoom .nm-present-layers-btn { padding-left: var(--space-3, 12px); padding-right: var(--space-3, 12px); }
        .nm-present-layers { position: fixed; bottom: 62px; right: 14px; z-index: 2001; min-width: 220px; max-width: 320px; max-height: 60vh; overflow: auto;
            background: var(--surface, #fff); color: var(--text, #0f172a); border: 1px solid var(--border, #e2e8f0);
            border-radius: var(--radius-lg, 10px); box-shadow: var(--shadow, 0 10px 30px rgba(15, 23, 42, 0.2)); padding: var(--space-2, 8px); }
        .nm-present-layers[hidden] { display: none; }
        .nm-editor:not(.is-presenting) .nm-present-layers { display: none; }
        .nm-present-layers-head { font-weight: 600; font-size: var(--font-size-sm, 13px); padding: var(--space-1, 4px) var(--space-2, 8px); }
        .nm-present-layers label { display: flex; align-items: center; gap: var(--space-2, 8px); padding: var(--space-1, 4px) var(--space-2, 8px);
            border-radius: var(--radius-sm, 6px); cursor: pointer; font-size: var(--font-size-sm, 13px); }
        .nm-present-layers label:hover { background: var(--surface-hover, #f1f5f9); }
        .nm-present-layers .nm-pl-count { margin-left: auto; color: var(--text-dim, #64748b); font-size: var(--font-size-xs, 12px); }
        .nm-present-layers-hint { color: var(--text-dim, #64748b); font-size: var(--font-size-xs, 12px); padding: var(--space-1, 4px) var(--space-2, 8px) 0; }
        /* Zoomed in while presenting: the diagram is bigger than the screen, so it scrolls. */
        .nm-editor.is-presenting.is-present-zoomed .nm-canvas { overflow: auto !important; }
        /* Discussion #503: zoomed in, drag anywhere to move around (onPresentMouseDown). */
        .nm-editor.is-presenting.is-present-zoomed .nm-canvas,
        .nm-editor.is-presenting.is-present-zoomed .nm-canvas * { cursor: grab; }
        .nm-editor.is-presenting.is-present-zoomed .nm-canvas .has-article,
        .nm-editor.is-presenting .nm-canvas .has-map-link { cursor: pointer; }
        /* Discussion #503: back to the map a link came from - the Exit pill's look, top left. */
        .nm-present-exit.nm-present-back { right: auto; left: 14px; }
        .nm-editor.is-presenting .nm-present-back:not(.is-shown) { display: none; }
        .nm-editor.is-present-panning .nm-canvas,
        .nm-editor.is-present-panning .nm-canvas * { cursor: grabbing !important; }
        /* Canvas-wrap fills the editor; the dot-grid background that normally
           sits behind the diagram is replaced with plain white so the
           presented view looks like a finished document, not a workspace. */
        .nm-editor.is-presenting .nm-canvas-wrap { padding: 0; }
        .nm-editor.is-presenting .nm-canvas {
            background: white !important;
            /* Present mode tight-fits the diagram to the viewport so the
               canvas-spacer's scrollable footprint is no longer useful —
               hiding overflow drops the scrollbars cleanly. */
            overflow: hidden !important;
        }
        /* .nm-editor's normal height = 100vh - 60px to leave room for the
           module nav bar. With the bar hidden in Present mode we reclaim
           that 60px so there's no empty strip at the bottom. */
        body.nm-presenting .nm-editor { height: 100vh !important; }
        /* Module nav bar lives outside .nm-editor so we target it via the
           body class toggled in enterPresent()/exitPresent(). */
        body.nm-presenting .header { display: none !important; }

        /* ---- Export capture mode: applied to .nm-canvas-inner during a
           PNG/PDF snapshot so the rasterised image doesn't pick up
           edit-time chrome (selection rings, edge handles, the empty-state
           placeholder). ---- */
        .nm-canvas-inner.is-exporting .nm-node-edge-handle,
        .nm-canvas-inner.is-exporting .nm-canvas-empty { display: none !important; }
        .nm-canvas-inner.is-exporting .nm-node.selected {
            border-color: transparent !important;
            box-shadow: none !important;
        }
        .nm-canvas-inner.is-exporting .nm-connector-line.selected {
            stroke: #64748b !important;
            stroke-width: 2 !important;
        }
        /* TRAP: no marker-end rule here. captureCanvas() clears the selection and redraws the
           connectors before capturing, so each line already carries its own arrowheads; a CSS
           marker-end beat them and drew a default arrow on every line in PNG / PDF (GH #433). */

        /* ---- Dark-mode overrides for chrome amber/sky tints ----
           The read-only amber banners/pills and the sky-blue "tokens" info box
           in the branding modal keep their light values above (so light mode is
           unchanged) and flip to dark tints here so they don't glow. The diagram
           canvas, nodes and connectors are intentionally NOT overridden — they
           stay a light worksheet in both modes (and in PNG/PDF exports). */
        [data-theme-mode="dark"] .nm-version-pill.readonly,
        [data-theme-mode="dark"] .nm-vd-pill.readonly { background: #3a2e12; color: #fcd34d; border-color: #5a4a1e; }
        [data-theme-mode="dark"] .nm-readonly-banner { background: #3a2e12; border-bottom-color: #5a4a1e; color: #fcd34d; }
        [data-theme-mode="dark"] .nm-readonly-banner strong { color: #fde68a; }
        [data-theme-mode="dark"] .nm-readonly-banner a { color: #fdba74; }
        [data-theme-mode="dark"] .nm-brand-tokens { background: #12263a; border-color: #1e3a52; color: #7dd3fc; }
        [data-theme-mode="dark"] .nm-brand-tokens code { background: #0b1220; border-color: #1e3a52; }
    </style>
