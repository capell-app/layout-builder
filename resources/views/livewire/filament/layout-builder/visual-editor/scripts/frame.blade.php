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
            // The page in the frame is there to be looked at and picked from, never used.
            // Blocking the click alone is not enough: wire:navigate leaves on mouse down and up, and on Enter. So the page's
            // own scripts hear nothing at all. Every event stops at the window, before any of them, and the editor's
            // handlers are called from here. Returns the function that registers one.
            guardCanvasFrame(doc) {
                const win = doc.defaultView;
                const frame = this.$refs.canvasFrame;
                const handlers = {};
                const isEditorControl = (target) => Boolean(target?.closest?.('#clb-canvas-overlay'));
                const isEditorFocus = (target) => isEditorControl(target) || Boolean(target?.dataset?.clbPreviewNode);
                // The browser's own answer to these is what must not happen. The rest keep it, so the page still scrolls and drags.
                const refused = ['click', 'auxclick', 'dblclick', 'submit', 'beforeinput'];

                [
                    ...refused,
                    'mousedown', 'mouseup', 'mouseover', 'mouseenter', 'pointerdown', 'pointerup', 'pointerover', 'pointerenter',
                    'touchstart', 'touchend', 'keydown', 'keyup', 'keypress', 'focusin', 'focus', 'input', 'change',
                ].forEach((type) => win.addEventListener(type, (event) => {
                    const own = isEditorControl(event.target);

                    if (refused.includes(type)) event.preventDefault();
                    // The Move handle listens for its own arrow keys.
                    if (!own || type === 'click') event.stopImmediatePropagation();
                    if (type === 'focusin' && !isEditorFocus(event.target)) event.target.blur?.();

                    handlers[type]?.(event);
                }, { capture: true, passive: type.startsWith('touch') }));

                // Text and pictures outside the widgets are not dragged out of the page. In a widget, a drag moves the widget.
                win.addEventListener('dragstart', (event) => {
                    const from = event.target.closest ? event.target : event.target.parentElement;

                    if (!from?.closest('[data-clb-preview-node]') && !isEditorControl(from)) event.preventDefault();
                }, true);

                // A script can still send the frame away by itself. Only the editor's own address may load here.
                win.navigation?.addEventListener('navigate', (event) => {
                    const own = new URL(frame.dataset.url, doc.baseURI).href;

                    if (event.cancelable && event.destination.url !== own) event.preventDefault();
                });

                this.quietCanvasFrame(doc.body);

                // Livewire and lazy content draw more of the page later, or give a control its tab stop back.
                new win.MutationObserver(() => this.quietCanvasFrame(doc.body)).observe(doc.body, {
                    attributeFilter: ['contenteditable', 'inert', 'tabindex'],
                    childList: true,
                    subtree: true,
                });

                return (type, handler) => {
                    handlers[type] = handler;
                };
            },
            // An inert control takes no click, focus or hover: the pointer reaches the widget it stands in.
            quietCanvasFrame(body) {
                const controls = 'a, area, audio, button, embed, iframe, input, label, object, select, summary, textarea, video, '
                    + '[contenteditable]:not([contenteditable="false"]), [role="button"], [role="link"], [role="menuitem"], [role="tab"]';
                const inFrame = (selector) => Array.from(body.querySelectorAll(selector))
                    .filter((element) => !element.dataset?.clbPreviewNode && !element.closest('#clb-canvas-overlay'));

                inFrame(controls).forEach((element) => {
                    // Never round a widget, or the widget could not be picked.
                    if (!element.inert && !element.querySelector('[data-clb-preview-node]')) element.inert = true;
                });
                inFrame('[tabindex]').forEach((element) => {
                    if (element.tabIndex >= 0) element.tabIndex = -1;
                });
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
                // The page's own links would work until the guard is on it.
                frame.inert = true;
                this.showCanvasIsLoading(true);
                frame.dataset.url = url;
                this.watchCanvasFrame(frame);
                frame.src = url;
            },
            // The frame's load event waits for every picture, font and script, and one that never answers would keep the
            // person out of the page. So the page is looked at until its HTML and styles are there.
            watchCanvasFrame(frame) {
                const before = frame.contentDocument;
                const look = () => {
                    if (!frame.inert || frame.isConnected === false) return;

                    const doc = frame.contentDocument;

                    if (doc && doc !== before && this.canvasFrameIsDrawn(doc)) {
                        // A request may have started this component again since.
                        (window.Alpine?.$data?.(this.editorRoot) ?? this).canvasFrameArrived();

                        return;
                    }

                    frame.clbWatch = window.setTimeout(look, 50);
                };

                window.clearTimeout(frame.clbWatch);
                frame.clbPageBefore = before;
                frame.clbWatch = window.setTimeout(look, 50);
            },
            canvasFrameIsDrawn(doc) {
                if (doc.readyState === 'loading' || !doc.body || doc.URL === 'about:blank') return false;

                const win = doc.defaultView;

                // A style that failed has no sheet, but the browser has noted its answer. One for another screen holds nothing up.
                return Array.from(doc.querySelectorAll('link[rel~="stylesheet"]:not([rel~="alternate"])')).every((link) => link.sheet
                    || link.disabled
                    || (link.media && !win.matchMedia(link.media).matches)
                    || win.performance.getEntriesByName(link.href).length > 0);
            },
            // Called once the page can be used, and again when the last picture and script are in.
            canvasFrameArrived() {
                if (this.prepareCanvasFrame()) this.followCanvasLoad();
            },
            // Until the page is there again it takes no click, so it has to look that way.
            showCanvasIsLoading(isLoading) {
                const viewport = this.$refs?.canvasFrameViewport;

                viewport?.toggleAttribute('data-canvas-loading', isLoading);
                viewport?.setAttribute('aria-busy', isLoading ? 'true' : 'false');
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
                const frame = this.$refs.canvasFrame;

                if (!doc?.body || !frame.dataset.url) return false;
                // The last page can still finish loading while the next one is on its way.
                if (frame.inert && doc === frame.clbPageBefore) return false;

                if (doc.getElementById('clb-canvas-overlay')) {
                    this.settleCanvasFrame(doc);

                    return false;
                }

                this.syncPreviewPayload();
                this.canvasFrameHovered = null;

                const style = doc.createElement('style');
                style.textContent = this.canvasFrameStyles();
                doc.head.appendChild(style);
                this.applyThemePreview();

                this.tagCanvasFrame(doc);

                const overlay = doc.createElement('div');
                overlay.id = 'clb-canvas-overlay';
                doc.body.appendChild(overlay);

                this.preparePreviewDrag(doc);

                const on = this.guardCanvasFrame(doc);

                frame.inert = false;
                frame.clbPageBefore = null;
                this.showCanvasIsLoading(false);

                const nodeFor = (target) => {
                    const hit = target?.closest?.('[data-clb-preview-node], [data-clb-preview-part]') || null;

                    return hit?.dataset.clbPreviewNode ? hit : this.canvasFrameNode(hit?.dataset.clbPreviewPart);
                };

                on('click', (event) => {
                    const control = event.target.closest?.('[data-clb-preview-action]');

                    if (control) {
                        if (!this.actionLoading) this.handlePreviewControl(control);

                        return;
                    }

                    const node = nodeFor(event.target);

                    window.capellClickedWords = node ? this.clickedCanvasWords(event) : null;
                    if (!node && this.clickedCanvasWords(event)) this.sayWhatIsNoWidget();

                    if (node) {
                        if (this.selectPreviewNode(node.dataset.clbPreviewNode, node)) {
                            // The hint of an empty widget leads to the place in the panel where it is filled in.
                            const hint = event.target.closest?.('.capell-empty-widget-hint');

                            if (hint) {
                                this.wantInspectorField(`*fill ${hint.dataset.capellFill}`);
                            } else {
                                this.wantInspectorField(this.clickedCanvasWords(event) ?? this.clickedCanvasPicture(event));
                                this.openClickedWidget();
                            }
                        }
                    } else if (this.selectedNode && this.mayLeaveInspectorText()) {
                        this.selectedNode = null;
                        this.markSelectedPreviewNode();
                        this.markSelectedTreeNode();
                    }

                    this.drawCanvasFrameOverlay();
                });
                // A bar stands outside what it acts on, so the way to it leads over a neighbour. As long as the pointer comes
                // nearer to the bar, the bar stays; the neighbour takes over once the pointer rests or turns away.
                let pointer = null;
                let settling = null;
                const toBar = ({ clientX, clientY }) => Math.min(...Array.from(overlay.children, (bar) => {
                    const box = bar.getBoundingClientRect();

                    return Math.hypot(Math.max(box.left - clientX, 0, clientX - box.right), Math.max(box.top - clientY, 0, clientY - box.bottom));
                }));
                const hover = (node) => {
                    const handle = node?.dataset.clbPreviewNode || null;

                    if (handle === this.canvasFrameHovered) return;

                    this.canvasFrameHovered = handle;
                    this.drawCanvasFrameOverlay();
                };
                const settle = (node, distance) => {
                    settling = window.setTimeout(() => {
                        const now = toBar(pointer);

                        if (now < distance) settle(node, now);
                        else hover(node);
                    }, 200);
                };

                doc.addEventListener('mousemove', (event) => {
                    pointer = event;
                }, { capture: true, passive: true });
                on('mouseover', (event) => {
                    window.clearTimeout(settling);

                    if (event.target.closest?.('#clb-canvas-overlay')) return;

                    const distance = toBar(event);

                    if (pointer && distance < toBar(pointer)) settle(nodeFor(event.target), distance);
                    else hover(nodeFor(event.target));
                });
                on('pointerdown', () => {
                    this.canvasKeyboard().active = false;
                });
                // Tabbing to a section or widget shows its bars, as pointing at it does.
                on('focusin', (event) => {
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
                on('keydown', (event) => {
                    const bar = event.target.closest?.('.clb-canvas-bar');
                    const byKeyboard = this.canvasKeyboard().active;

                    this.canvasKeyboard().active = true;

                    // The bars come last in the tab order, so Enter goes from a section or widget to its bar, and Escape back.
                    if (event.key === 'Enter' && !bar && event.target.dataset?.clbPreviewNode) {
                        event.preventDefault();
                        this.canvasFrameHovered = event.target.dataset.clbPreviewNode;

                        const widgetAction = this.previewWidgetActions[this.canvasFrameHovered];

                        // Without the right to arrange the page a widget has no bar, so Enter opens its words, as a click does.
                        if (widgetAction && !widgetAction.canEditLayout) {
                            if (this.selectPreviewNode(this.canvasFrameHovered, event.target)) this.wantInspectorField('*');
                            this.drawCanvasFrameOverlay();

                            return;
                        }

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
                frame.clbScroll = { wanted: this.canvasFrameScroll, reached: doc.defaultView.scrollY };
                this.fitCanvasFrame();
                this.drawCanvasFrameOverlay();
                this.restorePreviewMoveFocus();

                return true;
            },
            // Pictures and scripts that came in later may have made the page longer or drawn a section again.
            settleCanvasFrame(doc) {
                const win = doc.defaultView;
                const { wanted = 0, reached = 0 } = this.$refs.canvasFrame.clbScroll ?? {};

                this.tagCanvasFrame(doc);

                // Only where the person has not scrolled since.
                if (wanted > reached && win.scrollY === reached) win.scrollTo(0, wanted);

                this.drawCanvasFrameOverlay();
            },
            tagCanvasFrame(doc) {
                const tag = (actions, type) => {
                    Object.entries(actions).forEach(([handle, action]) => {
                        const element = action.domId ? doc.getElementById(action.domId) : null;

                        if (!element) return;

                        element.dataset.clbPreviewNode = handle;
                        element.dataset.clbPreviewNodeType = type;
                        element.toggleAttribute('data-clb-hidden', Boolean(action.isHidden));
                        element.toggleAttribute('data-clb-empty', type === 'container' && action.widgetCount === 0 && !action.isDrawnByTheme);
                        element.tabIndex = 0;
                        // A widget can draw several blocks side by side, and its id stands on one of them.
                        doc.querySelectorAll('[data-layout-widget-part]').forEach((part) => {
                            if (part.dataset.layoutWidgetPart === action.domId) part.dataset.clbPreviewPart = handle;
                        });
                        // Its links and buttons are out of reach, so the widget says what it is.
                        if (action.label && !element.hasAttribute('role')) element.setAttribute('role', 'group');
                        if (action.label && !element.hasAttribute('aria-label')) element.setAttribute('aria-label', action.label);
                    });
                };

                tag(this.previewContainerActions, 'container');
                tag(this.previewWidgetActions, 'widget');
            },
            // The header, the footer and what the theme draws have no widget. A click that did nothing would say nothing.
            sayWhatIsNoWidget() {
                const words = this.canvasFrameLabels().notAWidget;

                if (words && window.FilamentNotification) new window.FilamentNotification('not-a-widget').title(words).info().send();
            },
            // Only an element that holds words of its own; a click on the space around them asks for no field.
            // A link is out of reach, so a click on one reports the element around it. Its place tells which words were meant.
            clickedCanvasWords({ target, clientX, clientY }) {
                if (target.closest('#clb-canvas-overlay')) return null;

                const holdsWords = (element) => Array.from(element.childNodes).some((child) => child.nodeType === 3 && child.textContent.trim() !== '');
                const isUnderPointer = (element) => Array.from(element.getClientRects())
                    .some((box) => clientX >= box.left && clientX <= box.right && clientY >= box.top && clientY <= box.bottom);
                const element = holdsWords(target)
                    ? target
                    : Array.from(target.querySelectorAll('[inert], [inert] *')).filter((inner) => holdsWords(inner) && isUnderPointer(inner)).pop();
                const words = element?.textContent.trim() ?? '';

                return words.length > 1 ? words.slice(0, 200) : null;
            },
            clickedCanvasPicture({ target }) {
                const picture = target.closest('#clb-canvas-overlay') ? null : target.closest('picture, figure')?.querySelector('img') ?? (target.tagName === 'IMG' ? target : null);

                return picture ? `*picture ${picture.src}` : null;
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

                this.drawHiddenWidgetLines(doc, overlay);

                const giveFocusBack = () => {
                    if (focusedNode && Array.from(overlay.children).some((group) => group.dataset.clbPreviewNode === focusedNode)) {
                        this.focusPreviewControl(doc, focusedNode, focused.dataset.clbPreviewAction || 'move');
                    }
                };
                const active = this.canvasFrameNode(this.canvasKeyboard().active ? focusedNode : null) || this.canvasFrameNode(this.canvasFrameHovered) || this.canvasFrameNode(this.selectedNode);

                // A phone has no room for buttons over the page: there the panel's menu has them.
                if (!active || this.isPhoneScreen?.()) return giveFocusBack();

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
                        button.title = labels.tips?.[action] || label;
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

                };
                const labels = this.canvasFrameLabels();
                // A bar sits above what it acts on. The first item of the page has the site's header there, or no room at
                // all, so its bar drops to the foot of the item, never over a logo or a heading.
                const highest = Math.min(...Array.from(doc.querySelectorAll('[data-clb-preview-node]:not(.clb-canvas-bar)'), (node) => node.getBoundingClientRect())
                    .filter((rect) => rect.height > 0).map((rect) => rect.top));
                const clearOfContent = (rect, group) => rect.top > highest + 1 && rect.top + scrollY >= group.offsetHeight + 4
                    ? rect.top - group.offsetHeight - 4
                    : Math.min(rect.bottom, doc.defaultView.innerHeight) - group.offsetHeight - 8;
                const canMove = (element) => this.previewDragSource(element) !== null && !this.previewReorderIsLocked();
                const isWidget = active.dataset.clbPreviewNodeType === 'widget';
                const section = isWidget ? active.closest('[data-clb-preview-node-type="container"]') : active;
                const sectionAction = section ? this.previewContainerActions[section.dataset.clbPreviewNode] : null;

                // Only what was picked shows its controls: the section's strip is left out while one of its widgets
                // is active, apart from the button that adds a section below.
                if (section && sectionAction?.canEditLayout) {
                    const controls = [['add-widget', labels.addWidget], ['more', labels.more]];

                    if (!sectionAction.isLinkedToPreset) {
                        // At the very top of the page a floating button would cover the site header, so it joins the bar.
                        if (!isWidget) {
                            if (section.getBoundingClientRect().top + scrollY > 24) {
                                bar(section, 'clb-canvas-insert', [['insert-container', labels.addSection, sectionAction.position]], (rect, group) => [rect.left + (rect.width - group.offsetWidth) / 2, rect.top - group.offsetHeight / 2]);
                            } else {
                                controls.unshift(['insert-container', labels.addSection, sectionAction.position]);
                            }
                        }
                        bar(section, 'clb-canvas-insert', [['insert-container', labels.addSection, sectionAction.position + 1]], (rect, group) => [rect.left + (rect.width - group.offsetWidth) / 2, rect.bottom - group.offsetHeight / 2]);
                    }

                    if (!isWidget) bar(section, 'clb-canvas-section', controls, (rect, group) => [rect.right - group.offsetWidth - 8, clearOfContent(rect, group)], canMove(section));
                }

                if (isWidget) {
                    const widgetAction = this.previewWidgetActions[active.dataset.clbPreviewNode];
                    const controls = [];

                    if (widgetAction?.canEditLayout && !widgetAction.isMissing) controls.push(['add-below', labels.addBelow]);
                    // Everything in that menu arranges the page. Whoever may only change words has the panel itself.
                    if (widgetAction?.canEditLayout) controls.push(['more', labels.more]);

                    if (controls.length) {
                        bar(active, 'clb-canvas-widget', controls, (rect, group) => [rect.left + 8, clearOfContent(rect, group)], canMove(active));
                    }
                }

                giveFocusBack();
            },
            // A hidden widget keeps its place as one thin line. The line stands in the overlay, where its button can be used.
            drawHiddenWidgetLines(doc, overlay) {
                const labels = this.canvasFrameLabels();

                doc.querySelectorAll('[data-clb-preview-node-type="widget"][data-clb-hidden]').forEach((element) => {
                    const action = this.previewWidgetActions[element.dataset.clbPreviewNode];
                    const rect = element.getBoundingClientRect();
                    const line = doc.createElement('div');
                    const words = doc.createElement('span');

                    line.className = 'clb-canvas-bar clb-canvas-hidden-line';
                    line.dataset.clbPreviewNode = element.dataset.clbPreviewNode;
                    line.setAttribute('role', 'group');
                    line.setAttribute('aria-label', action?.label || '');
                    words.textContent = (labels.hiddenWidget || '').replace(':widget', action?.label || '');
                    words.title = words.textContent;
                    line.appendChild(words);

                    if (action?.canToggleHidden) {
                        const button = doc.createElement('button');

                        button.type = 'button';
                        button.dataset.clbPreviewAction = 'toggle-hidden';
                        button.textContent = labels.showAgain;
                        button.title = labels.tips?.['toggle-hidden'] || labels.showAgain;
                        line.appendChild(button);
                    }

                    line.style.left = `${rect.left + doc.defaultView.scrollX}px`;
                    line.style.top = `${rect.top + doc.defaultView.scrollY}px`;
                    line.style.width = `${rect.width}px`;
                    line.style.height = `${rect.height}px`;
                    overlay.appendChild(line);
                });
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

                group.prepend(handle);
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
                doc.querySelectorAll('[data-clb-preview-part]').forEach((part) => {
                    part.classList.toggle('clb-selected', part.dataset.clbPreviewPart === this.selectedNode);
                });
            },
            canvasFrameStyles() {
                return `
                    html { scroll-behavior: auto !important; }
                    [data-clb-preview-node] { outline: 2px solid transparent; outline-offset: -2px; transition: outline-color .12s ease; }
                    [data-clb-preview-part] { cursor: pointer; outline: 2px solid transparent; outline-offset: -2px; transition: outline-color .12s ease; }
                    [data-clb-preview-node-type="widget"]:hover, [data-clb-preview-part]:hover { outline-color: rgb(37 99 235 / .55); }
                    [data-clb-preview-node-type="container"]:hover { outline-color: rgb(37 99 235 / .25); }
                    [data-clb-preview-node].clb-selected, [data-clb-preview-part].clb-selected, [data-clb-preview-node]:focus-visible { outline-color: rgb(37 99 235); }
                    [data-clb-preview-node].is-dragging { opacity: .5; }
                    [data-clb-preview-node-type="container"][data-clb-hidden] { opacity: .4; }
                    [data-clb-preview-node-type="widget"][data-clb-hidden] { display: block !important; height: 44px !important; min-height: 0 !important; margin-block: 4px !important; padding: 0 !important; overflow: hidden !important; font-size: 0 !important; background: repeating-linear-gradient(-45deg, #f8fafc 0 8px, #e2e8f0 8px 16px) !important; outline: 1px dashed #64748b; }
                    [data-clb-preview-node-type="widget"][data-clb-hidden] > * { display: none !important; }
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
                    #clb-canvas-overlay .clb-canvas-hidden-line { box-sizing: border-box; flex-wrap: nowrap; align-items: center; justify-content: space-between; gap: 12px; padding: 0 12px; border-radius: 0; background: none; box-shadow: none; color: #334155; font: 500 14px/1.2 ui-sans-serif, system-ui, sans-serif; }
                    #clb-canvas-overlay .clb-canvas-hidden-line span { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; background: #f8fafc; padding: 2px 6px; border-radius: 4px; }
                    #clb-canvas-overlay .clb-canvas-hidden-line button { flex: none; background: #f8fafc; color: #1d4ed8; font-size: 14px; text-decoration: underline; text-underline-offset: 2px; }
                    #clb-canvas-overlay .clb-canvas-hidden-line button:hover, #clb-canvas-overlay.clb-keyboard .clb-canvas-hidden-line button:focus { background: #dbeafe; outline-color: #1d4ed8; }
                `;
            },
{{-- format-ignore-end --}}
