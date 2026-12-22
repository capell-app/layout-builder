{{-- format-ignore-start --}}
{{-- Canvas frame: the page rendered by its own theme in an iframe, with the editor's controls laid over it. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            canvasFrameObserver: null,
            canvasFrameScroll: 0,
            canvasFrameHovered: null,
            canvasFrameDocument() {
                return this.$refs?.canvasFrame?.contentDocument || null;
            },
            previewRoots() {
                return [this.$refs?.previewHost?.shadowRoot, this.canvasFrameDocument()].filter(Boolean);
            },
            syncCanvasFrame() {
                const frame = this.$refs?.canvasFrame;

                if (!frame) return;

                const url = this.previewPayloadElement('canvasFramePayload')?.dataset?.url;

                if (!url || frame.dataset.url === url) return;

                const focused = frame.contentDocument?.activeElement;
                const bar = focused?.closest('.clb-canvas-bar');

                if (bar) {
                    this.canvasKeyboard().focus ??= {
                        handle: bar.dataset.clbPreviewNode,
                        control: focused.dataset.clbPreviewAction || 'move',
                    };
                }

                this.canvasFrameScroll = frame.contentWindow?.scrollY || this.canvasFrameScroll;
                frame.dataset.url = url;
                frame.src = url;
            },
            mountCanvasFrame(viewport) {
                this.canvasFrameObserver?.disconnect();

                if (window.ResizeObserver) {
                    this.canvasFrameObserver = new window.ResizeObserver(() => this.fitCanvasFrame());
                    this.canvasFrameObserver.observe(viewport);
                }

                this.fitCanvasFrame();
            },
            fitCanvasFrame() {
                const frame = this.$refs?.canvasFrame;
                const viewport = this.$refs?.canvasFrameViewport;

                if (!frame || !viewport || !viewport.clientWidth) return;

                // The theme's media queries answer to the frame's width, so a desktop preview renders at a
                // desktop width and is scaled down to the space between the panels.
                const widths = { desktop: Math.max(1280, viewport.clientWidth), tablet: 768, mobile: 390 };
                const width = widths[this.activeBreakpoint] || widths.desktop;
                const scale = Math.min(1, viewport.clientWidth / width);

                frame.style.width = `${width}px`;
                frame.style.height = `${viewport.clientHeight / scale}px`;
                frame.style.transform = `scale(${scale})`;
                frame.style.left = `${Math.max(0, (viewport.clientWidth - width * scale) / 2)}px`;
            },
            prepareCanvasFrame() {
                const doc = this.canvasFrameDocument();

                if (!doc?.body || !this.$refs.canvasFrame.dataset.url) return;

                this.syncPreviewPayload();
                this.canvasFrameHovered = null;

                const style = doc.createElement('style');
                style.textContent = this.canvasFrameStyles();
                doc.head.appendChild(style);
                this.applyThemePreview();

                const tag = (actions, type) => {
                    Object.entries(actions).forEach(([handle, action]) => {
                        const element = action.domId ? doc.getElementById(action.domId) : null;

                        if (!element) return;

                        element.dataset.clbPreviewNode = handle;
                        element.dataset.clbPreviewNodeType = type;
                        element.toggleAttribute('data-clb-hidden', Boolean(action.isHidden));
                        element.toggleAttribute('data-clb-empty', type === 'container' && action.widgetCount === 0);
                        element.tabIndex = 0;
                    });
                };

                tag(this.previewContainerActions, 'container');
                tag(this.previewWidgetActions, 'widget');

                const overlay = doc.createElement('div');
                overlay.id = 'clb-canvas-overlay';
                doc.body.appendChild(overlay);

                this.preparePreviewDrag(doc);

                const nodeFor = (target) => target?.closest?.('[data-clb-preview-node]') || null;

                doc.addEventListener('click', (event) => {
                    const control = event.target.closest?.('[data-clb-preview-action]');

                    // Nothing on the canvas navigates or submits: a click selects what was clicked.
                    event.preventDefault();
                    event.stopPropagation();

                    if (control) {
                        if (!this.actionLoading) this.handlePreviewControl(control);

                        return;
                    }

                    const node = nodeFor(event.target);

                    if (node) {
                        this.selectPreviewNode(node.dataset.clbPreviewNode, node);
                    } else if (this.selectedNode) {
                        this.selectedNode = null;
                        this.markSelectedPreviewNode();
                        this.markSelectedTreeNode();
                    }

                    this.drawCanvasFrameOverlay();
                }, true);
                doc.addEventListener('submit', (event) => event.preventDefault(), true);
                doc.addEventListener('mouseover', (event) => {
                    if (event.target.closest?.('#clb-canvas-overlay')) return;

                    const node = nodeFor(event.target);
                    const handle = node?.dataset.clbPreviewNode || null;

                    if (handle === this.canvasFrameHovered) return;

                    this.canvasFrameHovered = handle;
                    this.drawCanvasFrameOverlay();
                });
                doc.addEventListener('pointerdown', () => {
                    this.canvasKeyboard().active = false;
                }, true);
                // Tabbing to a section or widget shows its bars, as pointing at it does.
                doc.addEventListener('focusin', (event) => {
                    const node = event.target.closest?.('#clb-canvas-overlay') ? null : nodeFor(event.target);

                    if (!node) return;

                    this.canvasFrameHovered = node.dataset.clbPreviewNode;
                    this.drawCanvasFrameOverlay();
                });
                // The bars would cover drop targets. They are hidden, not removed, and only once the drag is under way:
                // taking the dragged handle off the screen any sooner cancels the drag.
                doc.addEventListener('dragstart', () => window.setTimeout(() => {
                    overlay.hidden = this.previewDrag !== null;
                }), true);
                doc.addEventListener('dragend', () => {
                    this.previewDrag = null;
                    overlay.hidden = false;
                    this.drawCanvasFrameOverlay();
                });
                doc.addEventListener('keydown', (event) => {
                    const bar = event.target.closest?.('.clb-canvas-bar');
                    const byKeyboard = this.canvasKeyboard().active;

                    this.canvasKeyboard().active = true;

                    // The bars come last in the tab order, so Enter goes from a section or widget to its bar, and Escape back.
                    if (event.key === 'Enter' && !bar && event.target.dataset?.clbPreviewNode) {
                        event.preventDefault();
                        this.canvasFrameHovered = event.target.dataset.clbPreviewNode;
                        this.drawCanvasFrameOverlay();
                        this.focusPreviewControl(doc, this.canvasFrameHovered, 'move');

                        return;
                    }

                    if (event.key === 'Escape' && bar && byKeyboard) {
                        this.canvasFrameNode(bar.dataset.clbPreviewNode)?.focus();

                        return;
                    }

                    if (event.key === 'Escape') {
                        this.handleEscape();
                        this.drawCanvasFrameOverlay();

                        return;
                    }

                    if (event.metaKey || event.ctrlKey) {
                        document.body.dispatchEvent(new KeyboardEvent('keydown', event));
                    }
                });

                const redraw = () => this.drawCanvasFrameOverlay();
                doc.defaultView.addEventListener('resize', redraw);

                if (doc.defaultView.ResizeObserver) {
                    new doc.defaultView.ResizeObserver(redraw).observe(doc.body);
                }

                doc.defaultView.scrollTo(0, this.canvasFrameScroll);
                this.fitCanvasFrame();
                this.drawCanvasFrameOverlay();
                this.restorePreviewMoveFocus();
            },
            canvasFrameNode(handle) {
                return handle
                    ? Array.from(this.canvasFrameDocument().querySelectorAll('[data-clb-preview-node]:not(.clb-canvas-bar)'))
                        .find((element) => element.dataset.clbPreviewNode === handle) || null
                    : null;
            },
            drawCanvasFrameOverlay() {
                const doc = this.canvasFrameDocument();
                const overlay = doc?.getElementById('clb-canvas-overlay');

                if (!overlay || this.previewDrag) return;

                // Drawing replaces every control, so the focused one gets the focus back. A pointer left lying over another
                // section does not take its bar away while the keyboard is in use.
                const focused = overlay.contains(doc.activeElement) ? doc.activeElement : null;
                const focusedNode = focused?.closest('.clb-canvas-bar')?.dataset.clbPreviewNode;

                overlay.replaceChildren();
                overlay.classList.toggle('clb-keyboard', this.canvasKeyboard().active);

                const active = this.canvasFrameNode(this.canvasKeyboard().active ? focusedNode : null) || this.canvasFrameNode(this.canvasFrameHovered) || this.canvasFrameNode(this.selectedNode);

                if (!active) return;

                const scrollX = doc.defaultView.scrollX;
                const scrollY = doc.defaultView.scrollY;
                const bar = (element, className, controls, place, movable = false) => {
                    const rect = element.getBoundingClientRect();
                    const group = doc.createElement('div');

                    group.className = `clb-canvas-bar ${className}`;
                    group.dataset.clbPreviewNode = element.dataset.clbPreviewNode;
                    group.setAttribute('role', 'group');
                    group.setAttribute('aria-label', (this.previewContainerActions[element.dataset.clbPreviewNode] || this.previewWidgetActions[element.dataset.clbPreviewNode])?.label || '');
                    controls.forEach(([action, label, position]) => {
                        const button = doc.createElement('button');

                        button.type = 'button';
                        button.dataset.clbPreviewAction = action;
                        button.textContent = label;
                        if (position !== undefined) button.dataset.clbPreviewPosition = String(position);
                        group.appendChild(button);
                    });
                    if (movable) this.addCanvasFrameMoveControls(group, element, labels);
                    // A bar wider than the frame (a phone preview) wraps onto a second row instead of running off the edge.
                    group.style.maxWidth = `${Math.max(0, doc.documentElement.clientWidth - 8)}px`;
                    overlay.appendChild(group);

                    const [left, top] = place(rect, group);
                    const maxLeft = doc.documentElement.clientWidth - group.offsetWidth - 4;

                    group.style.left = `${Math.max(4, Math.min(left, maxLeft)) + scrollX}px`;
                    group.style.top = `${Math.max(4 - scrollY, top) + scrollY}px`;

                    return group;
                };
                const labels = this.canvasFrameLabels();
                const canMove = (element) => this.previewDragSource(element) !== null && !this.previewReorderIsLocked();
                let sectionBar = null;
                const isWidget = active.dataset.clbPreviewNodeType === 'widget';
                const section = isWidget ? active.closest('[data-clb-preview-node-type="container"]') : active;
                const sectionAction = section ? this.previewContainerActions[section.dataset.clbPreviewNode] : null;

                if (section && sectionAction?.canEditLayout) {
                    const controls = [['add-widget', labels.addWidget]];

                    if (!sectionAction.isLinkedToPreset) {
                        controls.push(['duplicate-container', labels.duplicate]);
                        if (sectionAction.canToggleHidden) controls.push(['toggle-hidden', sectionAction.isHidden ? labels.show : labels.hide]);
                        controls.push(['delete-container', labels.remove]);
                        // At the very top of the page a floating button would cover the site header, so it joins the bar.
                        if (section.getBoundingClientRect().top + scrollY > 24) {
                            bar(section, 'clb-canvas-insert', [['insert-container', labels.addSection, sectionAction.position]], (rect, group) => [rect.left + (rect.width - group.offsetWidth) / 2, rect.top - group.offsetHeight / 2]);
                        } else {
                            controls.unshift(['insert-container', labels.addSection, sectionAction.position]);
                        }
                        bar(section, 'clb-canvas-insert', [['insert-container', labels.addSection, sectionAction.position + 1]], (rect, group) => [rect.left + (rect.width - group.offsetWidth) / 2, rect.bottom - group.offsetHeight / 2]);
                    }

                    sectionBar = bar(section, 'clb-canvas-section', controls, (rect, group) => [rect.right - group.offsetWidth - 8, rect.top + 8], canMove(section));
                }

                if (isWidget) {
                    const widgetAction = this.previewWidgetActions[active.dataset.clbPreviewNode];
                    const controls = [];

                    if (widgetAction && !widgetAction.isMissing) controls.push(['edit', labels.edit]);
                    if (widgetAction?.canEditLayout) {
                        if (!widgetAction.isMissing) controls.push(['clone', labels.duplicate]);
                        controls.push(['delete', labels.remove]);
                    }

                    if (controls.length) {
                        const widgetBar = bar(active, 'clb-canvas-widget', controls, (rect) => [rect.left + 8, rect.top + 8], canMove(active));

                        // On a narrow canvas the two bars meet, so the widget's drops below the section's.
                        const meets = (a, b) => a.offsetLeft < b.offsetLeft + b.offsetWidth && b.offsetLeft < a.offsetLeft + a.offsetWidth
                            && a.offsetTop < b.offsetTop + b.offsetHeight && b.offsetTop < a.offsetTop + a.offsetHeight;

                        if (sectionBar && meets(widgetBar, sectionBar)) {
                            widgetBar.style.top = `${sectionBar.offsetTop + sectionBar.offsetHeight + 4}px`;
                        }
                    }
                }

                if (focusedNode && Array.from(overlay.children).some((group) => group.dataset.clbPreviewNode === focusedNode)) {
                    this.focusPreviewControl(doc, focusedNode, focused.dataset.clbPreviewAction || 'move');
                }
            },
            // Widgets usually fill their section, which leaves nothing of the section itself to take hold of.
            addCanvasFrameMoveControls(group, node, labels) {
                const doc = group.ownerDocument;
                const handle = doc.createElement('button');
                const isWidget = node.dataset.clbPreviewNodeType === 'widget';
                const glyph = doc.createElement('span');

                glyph.setAttribute('aria-hidden', 'true');
                glyph.textContent = '⠿';
                handle.type = 'button';
                handle.className = 'clb-canvas-handle';
                handle.draggable = true;
                handle.title = labels.moveHint;
                handle.setAttribute('aria-label', isWidget ? labels.moveWidget : labels.moveSection);
                handle.append(glyph, ` ${labels.move}`);
                handle.addEventListener('dragstart', (event) => this.startPreviewDrag(event, node));
                handle.addEventListener('dragend', () => this.endPreviewDrag(node));
                handle.addEventListener('keydown', (event) => {
                    const direction = { ArrowUp: -1, ArrowDown: 1 }[event.key];

                    if (!direction) return;

                    event.preventDefault();
                    this.movePreviewNodeBy(node.dataset.clbPreviewNode, direction, 'move');
                });

                const steps = [['move-up', '↑', labels.moveUp, -1], ['move-down', '↓', labels.moveDown, 1]].map(([action, arrow, label, direction]) => {
                    const button = doc.createElement('button');

                    button.type = 'button';
                    button.dataset.clbPreviewAction = action;
                    button.textContent = arrow;
                    button.title = label;
                    button.setAttribute('aria-label', label);
                    button.disabled = this.previewMoveBy(node.dataset.clbPreviewNode, direction) === null;

                    return button;
                });

                group.prepend(handle, ...steps);
            },
            canvasFrameLabels() {
                return this.previewPayloadElement('canvasFramePayload')?.dataset?.labels
                    ? JSON.parse(this.previewPayloadElement('canvasFramePayload').dataset.labels)
                    : {};
            },
            markSelectedCanvasFrameNode() {
                const doc = this.canvasFrameDocument();

                if (!doc) return;

                doc.querySelectorAll('[data-clb-preview-node]:not(.clb-canvas-bar)').forEach((node) => {
                    node.classList.toggle('clb-selected', node.dataset.clbPreviewNode === this.selectedNode);
                });
            },
            canvasFrameStyles() {
                return `
                    html { scroll-behavior: auto !important; }
                    [data-clb-preview-node] { outline: 2px solid transparent; outline-offset: -2px; transition: outline-color .12s ease; }
                    [data-clb-preview-node-type="widget"]:hover { outline-color: rgb(37 99 235 / .55); }
                    [data-clb-preview-node-type="container"]:hover { outline-color: rgb(37 99 235 / .25); }
                    [data-clb-preview-node].clb-selected, [data-clb-preview-node]:focus-visible { outline-color: rgb(37 99 235); }
                    [data-clb-preview-node].is-dragging { opacity: .5; }
                    [data-clb-hidden] { opacity: .4; }
                    [data-clb-empty] { min-height: 8rem; outline: 2px dashed rgb(148 163 184) !important; }
                    [data-clb-drop] { outline: none !important; }
                    [data-clb-drop="top"] { box-shadow: inset 0 4px 0 rgb(37 99 235) !important; }
                    [data-clb-drop="bottom"] { box-shadow: inset 0 -4px 0 rgb(37 99 235) !important; }
                    [data-clb-drop="left"] { box-shadow: inset 4px 0 0 rgb(37 99 235) !important; }
                    [data-clb-drop="right"] { box-shadow: inset -4px 0 0 rgb(37 99 235) !important; }
                    [data-clb-drop="inside"] { box-shadow: inset 0 0 0 4px rgb(37 99 235) !important; }
                    #clb-canvas-overlay { position: absolute; inset: 0 auto auto 0; width: 0; height: 0; z-index: 2147483000; }
                    #clb-canvas-overlay .clb-canvas-bar { position: absolute; display: flex; flex-wrap: wrap; gap: 2px; width: max-content; padding: 3px; border-radius: 8px; background: #111827; box-shadow: 0 2px 8px rgb(0 0 0 / .25); outline: none; }
                    #clb-canvas-overlay .clb-canvas-insert, #clb-canvas-overlay .clb-canvas-widget { background: #2563eb; }
                    #clb-canvas-overlay .clb-canvas-insert { border-radius: 999px; }
                    #clb-canvas-overlay button { all: unset; box-sizing: border-box; cursor: pointer; padding: 5px 9px; border-radius: 6px; color: #fff; font: 500 12px/1.2 ui-sans-serif, system-ui, sans-serif; }
                    #clb-canvas-overlay .clb-canvas-handle { -webkit-user-drag: element; cursor: grab; user-select: none; white-space: nowrap; }
                    #clb-canvas-overlay button:disabled { cursor: default; opacity: .4; }
                    #clb-canvas-overlay.clb-keyboard button:focus { outline: 2px solid #fff; outline-offset: -2px; }
                    #clb-canvas-overlay button:hover, #clb-canvas-overlay.clb-keyboard button:focus { background: rgb(255 255 255 / .16); }
                    #clb-canvas-overlay .clb-canvas-insert button { border-radius: 999px; }
                    #clb-canvas-overlay button[data-clb-preview-action="toggle-hidden"] { margin-left: 10px; }
                    #clb-canvas-overlay button[data-clb-preview-action="delete-container"] { margin-left: 4px; }
                `;
            },
{{-- format-ignore-end --}}
