{{-- format-ignore-start --}}
{{-- Styles for the canvas shadow root. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            shadowStyles() {
                return `
                    :host { all: initial; --clb-preview-surface: #fff; --clb-preview-area: #fff; color: #030712; font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; font-size: 14px; line-height: 1.43; }
                    *, *::before, *::after { box-sizing: border-box; }
                    a, button, input, select, textarea, form { pointer-events: none !important; }
                    .clb-preview-page { min-height: 100%; container-type: inline-size; border-radius: inherit; background: radial-gradient(circle, rgba(3,7,18,.07) 1px, transparent 1.2px) 0 0 / 18px 18px, var(--gray-50, #f9fafb); color: #030712; }
                    .clb-preview-main { display: grid; gap: 1.125rem; padding: 1.375rem; }
                    .clb-preview-content-layout { display: grid; gap: 1.125rem; align-items: start; }
                    .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr) minmax(13.5rem, 18.75rem); }
                    .clb-preview-region { display: grid; min-width: 0; gap: .625rem; align-self: start; }
                    .clb-preview-region-heading { margin: 0; color: var(--gray-500, #6b7280); font-size: .8125rem; font-weight: 600; line-height: 1.25; }
                    .clb-preview-container-list { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 1.125rem; }
                    .clb-preview-region-sidebar .clb-preview-container-list { grid-template-columns: minmax(0, 1fr); }
                    .clb-preview-container { position: relative; grid-column: span var(--clb-preview-colspan) / span var(--clb-preview-colspan); min-width: 0; overflow: visible; container: clb-area / inline-size; border-radius: 0 0 .75rem .75rem; background: #fff; box-shadow: 0 0 0 1px rgba(3,7,18,.05), 0 1px 2px rgba(0,0,0,.04); transition: box-shadow .15s ease; }
                    .clb-preview-region-sidebar .clb-preview-container { grid-column: 1 / -1; }
                    :host([data-active-breakpoint="tablet"]) .clb-preview-container { grid-column: span var(--clb-preview-tablet-colspan, var(--clb-preview-colspan)) / span var(--clb-preview-tablet-colspan, var(--clb-preview-colspan)); }
                    :host([data-active-breakpoint="tablet"]) .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr); }
                    :host([data-active-breakpoint="mobile"]) .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr); }
                    @container (max-width: 52rem) { .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr); } }
                    :host([data-active-breakpoint="mobile"]) .clb-preview-container { grid-column: 1 / -1; }
                    .clb-preview-container-header { display: flex; min-width: 0; align-items: center; gap: .5rem; border-top: 3px solid var(--primary-500, #f59e0b); border-bottom: 1px solid var(--gray-100, #f3f4f6); background: linear-gradient(var(--gray-50, #f9fafb), #fff); padding: .5625rem .75rem; }
                    .clb-preview-container-grip { width: .625rem; height: 1rem; flex: 0 0 auto; color: var(--gray-300, #d1d5db); cursor: grab; }
                    .clb-preview-container-title { min-width: 0; margin: 0; overflow: hidden; font-size: .8125rem; font-weight: 600; line-height: 1.25; text-overflow: ellipsis; white-space: nowrap; }
                    .clb-preview-container-meta { flex: 0 0 auto; color: var(--gray-400, #9ca3af); font-size: .75rem; }
                    .clb-preview-hidden-badge { flex: 0 0 auto; border: 1px dashed var(--gray-400, #9ca3af); border-radius: .3125rem; padding: .0625rem .375rem; color: var(--gray-600, #4b5563); font-size: .6875rem; font-weight: 700; }
                    .clb-preview-container.is-hidden > .clb-preview-container-header { border-top-style: dashed; }
                    .clb-preview-widget.is-hidden { background-image: repeating-linear-gradient(-45deg, transparent 0 8px, rgb(148 163 184 / .22) 8px 16px); }
                    .clb-preview-widget.is-hidden > .clb-preview-rendered { display: none; }
                    .clb-preview-container.is-hidden > :not(.clb-preview-container-header), .clb-preview-container.is-hidden .clb-preview-container-title { opacity: .55; }
                    .clb-preview-container:is(.is-menu-open, :has(.is-menu-open)) { z-index: 6; }
                    .clb-preview-container-end { position: relative; display: flex; flex: 0 0 auto; align-items: center; gap: .125rem; margin-inline-start: auto; }
                    .clb-preview-container-end > .clb-preview-ghost-button { margin: 0; }
                    .clb-preview-control { pointer-events: auto !important; cursor: pointer; font: inherit; }
                    .clb-preview-control:focus-visible { outline: 2px solid var(--primary-500, #f59e0b); outline-offset: 2px; }
                    .clb-preview-control:disabled { cursor: wait; opacity: .7; }
                    .clb-preview-control-icon { width: 1rem; height: 1rem; flex: 0 0 auto; }
                    .clb-preview-ghost-button { display: inline-flex; margin-left: auto; align-items: center; gap: .3125rem; border: 0; border-radius: .4375rem; background: transparent; padding: .25rem .5rem; color: var(--gray-500, #6b7280); font-size: .75rem; font-weight: 600; white-space: nowrap; }
                    .clb-preview-ghost-button:hover { background: var(--gray-100, #f3f4f6); color: var(--gray-700, #374151); }
                    .clb-preview-widgets { display: grid; gap: .375rem; padding: .5rem; }
                    .clb-preview-widget { position: relative; min-width: 0; border-radius: .5625rem; background: #fff; box-shadow: inset 0 0 0 1px var(--gray-200, #e5e7eb); transition: box-shadow .15s ease; }
                    .clb-preview-widget:hover, .clb-preview-widget:focus-within, .clb-preview-widget.is-menu-open { box-shadow: inset 0 0 0 1px var(--primary-500, #f59e0b), 0 2px 8px rgba(0,0,0,.06); }
                    .clb-preview-row { display: flex; min-width: 0; align-items: center; gap: .625rem; padding: .625rem .75rem; }
                    .clb-preview-row-icon { display: grid; width: 1.875rem; height: 1.875rem; flex: 0 0 auto; place-items: center; border-radius: .5rem; background: var(--gray-100, #f3f4f6); color: var(--gray-500, #6b7280); }
                    .clb-preview-row-icon-svg { width: 1rem; height: 1rem; }
                    .clb-preview-row-text { display: grid; min-width: 0; flex: 1 1 auto; grid-template-columns: minmax(0, 1fr); }
                    .clb-preview-row-name { display: -webkit-box; overflow: hidden; -webkit-box-orient: vertical; -webkit-line-clamp: 2; font-weight: 600; overflow-wrap: normal; text-overflow: ellipsis; word-break: normal; outline: none; }
                    .clb-preview-missing-actions { display: flex; flex-wrap: wrap; gap: .5rem; padding: .5rem .75rem .75rem; }
                    .clb-preview-row-heading { align-self: flex-start; border-radius: .25rem; font-size: .8125rem; overflow-wrap: break-word; outline: none; }
                    .clb-preview-widget.is-selected [data-clb-preview-heading] { border-radius: .25rem; cursor: text; box-shadow: 0 0 0 1px rgba(148, 163, 184, .45); }
                    .clb-preview-widget.is-selected .clb-preview-row-heading { padding: 0 .25rem; }
                    .clb-preview-widget.is-selected [data-clb-preview-heading][contenteditable] { display: block; overflow: visible; overflow-wrap: anywhere; box-shadow: 0 0 0 2px var(--primary-500, #f59e0b); }
                    .clb-preview-widget:has([contenteditable]) > .clb-preview-widget-actions { display: none; }
                    .clb-preview-row-summary { overflow: hidden; color: var(--gray-500, #6b7280); font-size: .75rem; text-overflow: ellipsis; white-space: nowrap; }
                    .clb-preview-rendered { display: none; overflow: hidden; border-radius: .5625rem; }
                    :host([data-canvas-view="preview"]) .clb-preview-row { display: none; }
                    :host([data-canvas-view="preview"]) .clb-preview-rendered { display: block; }
                    .clb-preview-widget-actions { position: absolute; top: .5625rem; inset-inline-end: .5rem; z-index: 3; display: flex; gap: .125rem; border-radius: .4375rem; background: inherit; opacity: 0; transition: opacity .15s ease; }
                    .clb-preview-widget:hover > .clb-preview-widget-actions, .clb-preview-widget:focus-within > .clb-preview-widget-actions, .clb-preview-widget.is-menu-open > .clb-preview-widget-actions { opacity: 1; }
                    :host([data-canvas-view="preview"]) .clb-preview-widget-actions { border-radius: .5rem; background: var(--clb-preview-surface); padding: .125rem; box-shadow: 0 0 0 1px rgba(3,7,18,.06), 0 2px 6px rgba(0,0,0,.08); }
                    .clb-preview-icon-button { display: grid; width: 1.75rem; height: 1.75rem; place-items: center; border: 0; border-radius: .4375rem; background: transparent; padding: 0; color: var(--gray-500, #6b7280); }
                    .clb-preview-icon-button:hover, .clb-preview-icon-button[aria-expanded="true"] { background: var(--gray-100, #f3f4f6); color: var(--gray-700, #374151); }
                    .clb-preview-section-bar { position: absolute; inset-inline-end: 100%; top: 50%; display: flex; align-items: center; gap: .125rem; border-radius: .4375rem; background: var(--clb-preview-area); padding-inline: .25rem; opacity: 0; transform: translateY(-50%); transition: opacity .15s ease; }
                    .clb-preview-section-menu { display: none; border-radius: .4375rem; background: var(--clb-preview-area); }
                    .clb-preview-container:hover .clb-preview-section-bar, .clb-preview-container:focus-within .clb-preview-section-bar, .clb-preview-container.is-selected .clb-preview-section-bar { opacity: 1; }
                    /* Sized by the area, not the window: the actions fold into one menu, then the header keeps only its name and its plus. */
                    @container clb-area (max-width: 28rem) { .clb-preview-section-bar { display: none; } .clb-preview-container-end > .clb-preview-section-menu { position: absolute; inset-inline-end: 100%; display: block; opacity: 0; } .clb-preview-container:is(:hover, :focus-within, .is-menu-open) .clb-preview-container-end > .clb-preview-section-menu { opacity: 1; } }
                    @container clb-area (max-width: 20rem) { .clb-preview-container-end > .clb-preview-ghost-button { padding: .375rem; } .clb-preview-container-end > .clb-preview-ghost-button > span, .clb-preview-widget-actions > [data-clb-preview-action="edit"] { display: none; } }
                    @container clb-area (max-width: 13rem) { .clb-preview-container-header { flex-wrap: wrap; } .clb-preview-container-title { flex: 1 1 3.5rem; } .clb-preview-hidden-badge { order: 1; } .clb-preview-container-meta, .clb-preview-row-icon { display: none; } .clb-preview-row { padding: .5rem .625rem; } }
                    .clb-preview-control:disabled { cursor: default; opacity: .4; }
                    .clb-preview-icon-button-danger:hover { color: var(--danger-600, #dc2626); }
                    .clb-preview-insert { position: absolute; left: 50%; z-index: 5; display: grid; width: 1.5rem; height: 1.5rem; place-items: center; border: 0; border-radius: 999px; background: var(--primary-600, #d97706); padding: 0; color: #fff; box-shadow: 0 1px 3px rgba(0,0,0,.18); opacity: 0; transform: translate(-50%, -50%); transition: opacity .15s ease; }
                    .clb-preview-insert-before { top: -.5625rem; }
                    .clb-preview-insert-after { top: calc(100% + .5625rem); }
                    .clb-preview-container:hover > .clb-preview-insert, .clb-preview-container.is-selected > .clb-preview-insert, .clb-preview-insert:focus-visible { opacity: 1; }
                    /* Without a pointer nothing can wait for a hover: one menu button stays in sight and has a place of its own. */
                    @media (hover: none) { .clb-preview-insert, .clb-preview-widget-actions, .clb-preview-container .clb-preview-container-end > .clb-preview-section-menu { opacity: 1; } .clb-preview-section-bar, .clb-preview-widget-actions > [data-clb-preview-action="edit"] { display: none; } .clb-preview-container-end > .clb-preview-section-menu { position: relative; inset: auto; display: block; } .clb-preview-row { padding-inline-end: 2.25rem; } }
                    @media (hover: none) { @container clb-area (max-width: 13rem) { .clb-preview-container-grip { display: none; } } }
                    .clb-preview-menu { position: relative; }
                    .clb-preview-menu-list { position: absolute; top: calc(100% + .25rem); inset-inline-end: 0; z-index: 10; display: grid; width: 10.5rem; gap: .125rem; border-radius: .625rem; background: var(--clb-preview-surface); padding: .25rem; box-shadow: 0 0 0 1px rgba(3,7,18,.05), 0 10px 24px rgba(0,0,0,.12); }
                    .clb-preview-menu-list[hidden] { display: none; }
                    .clb-preview-menu-item { display: flex; width: 100%; align-items: center; gap: .5rem; border: 0; border-radius: .4375rem; background: transparent; padding: .4375rem .5625rem; color: var(--gray-700, #374151); font-size: .8125rem; text-align: start; }
                    .clb-preview-menu-item:hover, .clb-preview-menu-item:focus-visible { background: var(--gray-50, #f9fafb); }
                    .clb-preview-menu-item-danger { color: var(--danger-600, #dc2626); }
                    .clb-preview-empty-state { display: grid; justify-items: center; padding: 1.625rem 1rem 1.75rem; text-align: center; }
                    .clb-preview-empty-state-icon { display: grid; width: 2.75rem; height: 2.75rem; margin-bottom: .625rem; place-items: center; border-radius: 999px; background: var(--gray-100, #f3f4f6); color: var(--gray-400, #9ca3af); }
                    .clb-preview-empty-state-icon-svg { width: 1.375rem; height: 1.375rem; }
                    .clb-preview-empty-state-heading { margin: 0; font-size: .875rem; font-weight: 600; }
                    .clb-preview-empty-state-description { max-width: 20rem; margin: .25rem 0 .875rem; color: var(--gray-500, #6b7280); font-size: .8125rem; }
                    .clb-preview-primary-button { display: inline-flex; height: 2.125rem; align-items: center; gap: .375rem; border: 0; border-radius: .5rem; background: var(--primary-600, #d97706); padding: 0 .75rem; color: #fff; font-size: .8125rem; font-weight: 600; }
                    .clb-preview-primary-button:hover { background: var(--primary-500, #f59e0b); }
                    .clb-preview-control.is-loading { position: relative; color: transparent; }
                    .clb-preview-control.is-loading::after { position: absolute; inset: calc(50% - .4375rem) auto auto calc(50% - .4375rem); width: .875rem; height: .875rem; border: 2px solid rgba(107,114,128,.25); border-top-color: var(--gray-500, #6b7280); border-radius: 999px; content: ''; animation: clb-preview-spin .65s linear infinite; }
                    @keyframes clb-preview-spin { to { transform: rotate(360deg); } }
                    .clb-preview-widget h2, .layout-builder-widget-preview h2 { margin: 0; font-size: 1rem; line-height: 1.35; font-weight: 700; letter-spacing: 0; }
                    .clb-preview-widget p { margin: .375rem 0 0; color: #475569; font-size: .875rem; line-height: 1.5; }
                    .clb-preview-widget-body { display: flex; gap: .75rem; padding: .875rem; }
                    .clb-preview-widget-icon { display: inline-flex; width: 2rem; height: 2rem; flex: 0 0 auto; align-items: center; justify-content: center; border-radius: 999px; background: var(--gray-100, #f3f4f6); color: var(--gray-500, #6b7280); }
                    .clb-preview-widget-type { margin-bottom: .25rem; color: #64748b; font-size: .75rem; font-weight: 600; }
                    .layout-builder-widget-preview { overflow: hidden; border-radius: .5625rem; background: transparent; box-shadow: none; padding: .75rem; }
                    .layout-widget-preview-actions, .layout-widget-assets-toggle { display: none !important; }
                    .clb-preview-fallback { padding: .75rem; color: var(--gray-500, #6b7280); }
                    .clb-preview-empty { width: 100%; border-radius: .75rem; background: rgba(255,255,255,.7); padding: .75rem; color: #71717a; text-align: center; }
                    .clb-preview-empty-page { grid-column: 1 / -1; }
                    [data-clb-preview-node] { cursor: pointer; pointer-events: auto; }
                    [data-clb-preview-node][draggable="true"] { cursor: grab; }
                    [data-clb-preview-node].is-dragging { opacity: .5; }
                    [data-clb-preview-node][data-clb-drop] { position: relative; }
                    [data-clb-preview-node][data-clb-drop]:not([data-clb-drop="inside"])::after { content: ''; position: absolute; z-index: 5; border-radius: 999px; background: var(--primary-500, #f59e0b); pointer-events: none; }
                    [data-clb-preview-node][data-clb-drop="top"]::after { left: 0; right: 0; top: -.3125rem; height: 3px; }
                    [data-clb-preview-node][data-clb-drop="bottom"]::after { left: 0; right: 0; bottom: -.3125rem; height: 3px; }
                    [data-clb-preview-node][data-clb-drop="left"]::after { top: 0; bottom: 0; left: -.625rem; width: 3px; }
                    [data-clb-preview-node][data-clb-drop="right"]::after { top: 0; bottom: 0; right: -.625rem; width: 3px; }
                    [data-clb-preview-node][data-clb-drop="inside"] { outline: 2px dashed var(--primary-500, #f59e0b); outline-offset: 2px; }
                    [data-clb-preview-node]:focus-visible { outline: 2px solid var(--primary-500, #f59e0b); outline-offset: 2px; }
                    .clb-preview-container.is-selected { box-shadow: 0 0 0 2px var(--primary-500, #f59e0b), 0 8px 18px rgba(15,23,42,.06); }
                    .clb-preview-widget.is-selected { box-shadow: inset 0 0 0 2px var(--primary-500, #f59e0b), 0 2px 8px rgba(0,0,0,.06); }
                    @container(max-width: 58rem) { .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr); } }
                    @media (max-width: 720px) { .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr); } .clb-preview-container { grid-column: 1 / -1; } }
                    :host-context(.dark) { --clb-preview-surface: #1f2937; --clb-preview-area: #111827; color: #e2e8f0; }
                    :host-context(.dark) .clb-preview-page { background: #111827; color: #f8fafc; }
                    :host-context(.dark) .clb-preview-page { background-image: radial-gradient(circle, rgba(255,255,255,.06) 1px, transparent 1.2px); background-size: 18px 18px; }
                    :host-context(.dark) .clb-preview-region-heading { color: #9ca3af; }
                    :host-context(.dark) .clb-preview-container { background: #111827; box-shadow: 0 0 0 1px rgba(255,255,255,.1); }
                    :host-context(.dark) .clb-preview-container-header { border-bottom-color: rgba(255,255,255,.08); background: linear-gradient(rgba(255,255,255,.04), rgba(255,255,255,0)); }
                    :host-context(.dark) .clb-preview-container-grip { color: #4b5563; }
                    :host-context(.dark) .clb-preview-container-meta { color: #6b7280; }
                    :host-context(.dark) .clb-preview-hidden-badge { border-color: #6b7280; color: #d1d5db; }
                    :host-context(.dark) .clb-preview-ghost-button { color: #9ca3af; }
                    :host-context(.dark) .clb-preview-ghost-button:hover, :host-context(.dark) .clb-preview-icon-button:hover, :host-context(.dark) .clb-preview-icon-button[aria-expanded="true"] { background: rgba(255,255,255,.08); color: #f3f4f6; }
                    :host-context(.dark) .clb-preview-widget { background: #1e293b; box-shadow: inset 0 0 0 1px rgba(255,255,255,.1); }
                    :host-context(.dark) .clb-preview-widget:hover, :host-context(.dark) .clb-preview-widget:focus-within, :host-context(.dark) .clb-preview-widget.is-menu-open { box-shadow: inset 0 0 0 1px var(--primary-400, #fbbf24), 0 2px 8px rgba(0,0,0,.28); }
                    :host-context(.dark) .clb-preview-row-icon, :host-context(.dark) .clb-preview-empty-state-icon, :host-context(.dark) .clb-preview-widget-icon { background: rgba(255,255,255,.08); color: #9ca3af; }
                    :host-context(.dark) .clb-preview-row-summary, :host-context(.dark) .clb-preview-empty-state-description, :host-context(.dark) .clb-preview-icon-button { color: #9ca3af; }
                    :host-context(.dark) .clb-preview-menu-list { box-shadow: 0 0 0 1px rgba(255,255,255,.1), 0 10px 24px rgba(0,0,0,.4); }
                    :host-context(.dark) .clb-preview-menu-item { color: #e5e7eb; }
                    :host-context(.dark) .clb-preview-menu-item:hover, :host-context(.dark) .clb-preview-menu-item:focus-visible { background: rgba(255,255,255,.06); }
                    :host-context(.dark) .clb-preview-menu-item-danger { color: #f87171; }
                    :host-context(.dark) .clb-preview-widget-type { color: #94a3b8; }
                    :host-context(.dark) .clb-preview-widget p { color: #cbd5e1; }
                    :host-context(.dark) a { color: #7dd3fc; text-decoration-color: rgba(125,211,252,.56); }
                    :host-context(.dark) a:hover,
                    :host-context(.dark) a:focus-visible { color: #bae6fd; text-decoration-color: #bae6fd; }
                    :host-context(.dark) .clb-preview-empty { background: rgba(255,255,255,.06); color: #cbd5e1; }
                    :host-context(.dark) .clb-preview-container.is-selected { box-shadow: 0 0 0 2px var(--primary-400, #fbbf24), 0 8px 18px rgba(0,0,0,.28); }
                    :host-context(.dark) .clb-preview-widget.is-selected { box-shadow: inset 0 0 0 2px var(--primary-400, #fbbf24), 0 2px 8px rgba(0,0,0,.28); }
                `;
            },
{{-- format-ignore-end --}}
