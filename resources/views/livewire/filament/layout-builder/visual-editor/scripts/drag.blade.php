{{-- format-ignore-start --}}
{{-- Canvas: drag sections and widgets to reorder them, or move them one place with the keyboard. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            previewDrag: null,
            // Livewire rebuilds this component when a move changes it, so what the keyboard was doing is kept on the root
            // element, which stays: the control to focus once the canvas is redrawn, whether a move is under way, and
            // whether the canvas is worked with the keyboard (a browser forgets :focus-visible when the frame reloads).
            canvasKeyboard() {
                return (this.editorRoot.capellCanvasKeyboard ??= { focus: null, moving: false, active: false });
            },
            previewDragSource(node) {
                const handle = node.dataset.clbPreviewNode;

                if (node.dataset.clbPreviewNodeType === 'container') {
                    const action = this.previewContainerActions[handle];

                    if (!action?.canEditLayout || action.isLinkedToPreset) return null;

                    return { type: 'container', containerKey: action.containerKey };
                }

                const action = this.previewWidgetActions[handle];

                if (!action?.canEditLayout || action.isMissing) return null;
                if (this.previewContainerActionForKey(action.containerKey)?.isLinkedToPreset) return null;

                return { type: 'widget', containerKey: action.containerKey, widgetIndex: action.widgetIndex };
            },
            previewContainerActionForKey(containerKey) {
                return Object.values(this.previewContainerActions).find((action) => action.containerKey === containerKey) || null;
            },
            previewReorderIsLocked() {
                // The page can be locked or released while the canvas stays on screen, so read the latest state.
                this.syncPreviewPayload();

                return Object.values(this.previewContainerActions).some((action) => action.isReorderLocked);
            },
            previewDropTarget(source, node, point) {
                const handle = node.dataset.clbPreviewNode;
                const rect = node.getBoundingClientRect();
                const below = point.clientY > rect.top + rect.height / 2;

                if (source.type === 'container') {
                    const target = this.previewContainerActions[handle];
                    const current = this.previewContainerActionForKey(source.containerKey);

                    if (!target || !current) return null;
                    if (target.containerKey === source.containerKey || target.area !== current.area) return null;

                    // Sections that share a row are ordered left to right; full-width ones top to bottom.
                    const sharesRow = target.colspan < 12 && this.activeBreakpoint === 'desktop';
                    const after = sharesRow ? point.clientX > rect.left + rect.width / 2 : below;
                    let position = target.position + (after ? 1 : 0);

                    if (current.position < position) position -= 1;
                    if (position === current.position) return null;

                    return {
                        indicator: sharesRow ? (after ? 'right' : 'left') : (after ? 'bottom' : 'top'),
                        method: 'reorderContainers',
                        args: [source.containerKey, position],
                    };
                }

                const isWidget = node.dataset.clbPreviewNodeType === 'widget';
                const target = isWidget ? this.previewWidgetActions[handle] : this.previewContainerActions[handle];

                if (!target?.canEditLayout) return null;
                if (this.previewContainerActionForKey(target.containerKey)?.isLinkedToPreset) return null;

                let index;

                if (isWidget) {
                    index = target.widgetIndex + (below ? 1 : 0);

                    if (target.containerKey === source.containerKey) {
                        if (source.widgetIndex < index) index -= 1;
                        if (index === source.widgetIndex) return null;
                    }
                } else {
                    // Dropping on a section outside its widgets adds the widget to the end of that section.
                    if (target.containerKey === source.containerKey) return null;

                    index = target.widgetCount;
                }

                return {
                    indicator: isWidget ? (below ? 'bottom' : 'top') : 'inside',
                    method: 'reorderWidgets',
                    args: [target.containerKey, `${source.containerKey}.${source.widgetIndex}`, index],
                };
            },
            clearPreviewDropIndicator() {
                this.previewRoots().forEach((root) => root
                    .querySelectorAll('[data-clb-drop]')
                    .forEach((node) => node.removeAttribute('data-clb-drop')));
            },
            startPreviewDrag(event, node) {
                event.stopPropagation();

                const source = this.actionLoading || this.previewReorderIsLocked() ? null : this.previewDragSource(node);

                if (!source) {
                    event.preventDefault();

                    return;
                }

                this.closePreviewMenus();
                this.previewDrag = source;
                event.dataTransfer.effectAllowed = 'move';
                // Firefox does not start a drag without data.
                event.dataTransfer.setData('text/plain', '');
                node.classList.add('is-dragging');
            },
            endPreviewDrag(node) {
                this.previewDrag = null;
                node.classList.remove('is-dragging');
                this.clearPreviewDropIndicator();
            },
            preparePreviewDrag(root) {
                this.previewDrag = null;

                root.querySelectorAll('[data-clb-preview-node]').forEach((node) => {
                    if (this.previewDragSource(node)) node.draggable = true;

                    node.addEventListener('dragstart', (event) => this.startPreviewDrag(event, node));
                    node.addEventListener('dragend', () => this.endPreviewDrag(node));
                    node.addEventListener('dragover', (event) => {
                        if (!this.previewDrag) return;

                        const drop = this.previewDropTarget(this.previewDrag, node, event);

                        // A widget with nowhere to go here lets the drag bubble to its section.
                        if (!drop) return;

                        event.preventDefault();
                        event.stopPropagation();
                        this.clearPreviewDropIndicator();
                        node.dataset.clbDrop = drop.indicator;
                    });
                    node.addEventListener('drop', (event) => {
                        if (!this.previewDrag) return;

                        const drop = this.previewDropTarget(this.previewDrag, node, event);

                        if (!drop) return;

                        event.preventDefault();
                        event.stopPropagation();
                        this.previewDrag = null;
                        this.clearPreviewDropIndicator();
                        this.movePreviewNode(drop);
                    });
                });
            },
            // The move one place up or down, or null when there is nowhere to go.
            previewMoveBy(handle, direction) {
                const container = this.previewContainerActions[handle];
                const widget = this.previewWidgetActions[handle];
                const source = this.previewDragSource({
                    dataset: { clbPreviewNode: handle, clbPreviewNodeType: container ? 'container' : 'widget' },
                });

                if (!source) return null;

                if (widget) {
                    const index = widget.widgetIndex + direction;
                    const target = Object.entries(this.previewWidgetActions).find(
                        ([, action]) => action.containerKey === widget.containerKey && action.widgetIndex === index,
                    );

                    if (!target) return null;

                    return {
                        handle: target[0],
                        label: widget.label,
                        position: index + 1,
                        total: this.previewContainerActionForKey(widget.containerKey).widgetCount,
                        method: direction < 0 ? 'moveWidgetUp' : 'moveWidgetDown',
                        args: [widget.containerKey, widget.widgetIndex],
                    };
                }

                const siblings = Object.values(this.previewContainerActions)
                    .filter((action) => action.area === container.area)
                    .sort((first, second) => first.position - second.position);
                const index = siblings.indexOf(container) + direction;
                const target = siblings[index];

                if (!target) return null;

                // Sections of another area can sit in between, and swapping with one of those would look like nothing moved.
                const isNext = target.position === container.position + direction;

                return {
                    handle,
                    label: container.label,
                    position: index + 1,
                    total: siblings.length,
                    method: isNext ? (direction < 0 ? 'moveContainerUp' : 'moveContainerDown') : 'reorderContainers',
                    args: isNext ? [container.containerKey] : [container.containerKey, target.position],
                };
            },
            movePreviewNodeBy(handle, direction, control) {
                const keyboard = this.canvasKeyboard();

                if (this.actionLoading || keyboard.moving || keyboard.focus) return null;

                if (this.previewReorderIsLocked()) {
                    this.announcePreviewMove(this.actionLabels.moveRefused);

                    return null;
                }

                const move = this.previewMoveBy(handle, direction);
                const label = (this.previewContainerActions[handle] || this.previewWidgetActions[handle])?.label;

                if (!move) {
                    this.announcePreviewMove(this.actionLabels.moveEdge, { item: label });

                    return null;
                }

                const frame = this.hasCanvasFrame && this.canvasView === 'preview' ? this.$refs.canvasFrame : null;
                const url = frame?.dataset.url;
                const restore = (target) => {
                    keyboard.moving = false;

                    // A frame that is loading the new order takes the focus back itself, once it has loaded.
                    if (frame && frame.dataset.url !== url) return;

                    keyboard.focus = { handle: target, control };
                    this.restorePreviewMoveFocus();
                };

                keyboard.moving = true;
                keyboard.focus = { handle: move.handle, control };

                return this.movePreviewNode(move).then(
                    () => {
                        // The server moves nothing when someone took the page in the meantime.
                        const refused = this.previewReorderIsLocked();

                        restore(refused ? handle : move.handle);
                        this.announcePreviewMove(
                            refused ? this.actionLabels.moveRefused : this.actionLabels.moved,
                            { item: move.label, position: move.position, total: move.total },
                        );
                    },
                    (error) => {
                        restore(handle);

                        throw error;
                    },
                );
            },
            restorePreviewMoveFocus() {
                const { focus } = this.canvasKeyboard();

                this.canvasKeyboard().focus = null;

                if (!focus) return;

                const inFrame = this.hasCanvasFrame && this.canvasView === 'preview';

                if (inFrame) {
                    this.canvasFrameHovered = focus.handle;
                    this.drawCanvasFrameOverlay();
                }

                const root = inFrame ? this.canvasFrameDocument() : this.$refs.previewHost?.shadowRoot;

                if (root) this.focusPreviewControl(root, focus.handle, focus.control);
            },
            // Focuses a control of a section or widget, or the nearest thing to it that can take the focus.
            focusPreviewControl(root, handle, control) {
                // A widget can hold buttons of its own, so only the editor's count.
                const owned = Array.from(root.querySelectorAll('[data-clb-preview-action], .clb-canvas-handle')).filter(
                    (button) =>
                        button.closest('[data-clb-preview-node]')?.dataset.clbPreviewNode === handle &&
                        !button.disabled &&
                        !button.closest('[hidden]'),
                );
                const target = [control, 'move', 'move-up', 'move-down', 'menu']
                    .map((name) => owned.find((button) => (button.dataset.clbPreviewAction || 'move') === name))
                    .find(Boolean);

                (
                    target ||
                    Array.from(root.querySelectorAll('[data-clb-preview-node]:not(.clb-canvas-bar)')).find(
                        (node) => node.dataset.clbPreviewNode === handle,
                    )
                )?.focus();
            },
            announcePreviewMove(message, values = {}) {
                const region = this.$refs.moveAnnouncer;

                if (!region) return;

                const text = Object.entries(values).reduce(
                    (result, [name, value]) => result.replace(`:${name}`, () => String(value)),
                    message || '',
                );

                // Screen readers only speak a change, so the same message twice in a row needs an empty step between.
                region.textContent = '';
                window.setTimeout(() => {
                    region.textContent = text;
                }, 50);
            },
            // The panel stays with the widget it shows, and so does what was typed there: nothing has to be asked.
            movePreviewNode(drop) {
                const root = this.editorRoot;
                const wire = this.editorWire();
                const chosen = this.selectedNode;

                this.actionLoading = true;
                // Until the canvas knows the new places, the chosen place names another widget.
                root.clbWidgetsMoving = true;

                // The server says where the chosen widget went, so it has to know which one that is.
                if (chosen) wire.$call('selectPreviewNode', chosen);

                return Promise.resolve(wire.$call(drop.method, ...drop.args))
                    .then(() => wire.$call('refreshVisualPreview'))
                    .then(() => {
                        this.selectedNode = chosen ? (wire.selectedPreviewNodeHandle ?? null) : null;

                        return this.afterLivewirePreviewMutation();
                    })
                    .finally(() => {
                        root.clbWidgetsMoving = false;
                        this.actionLoading = false;
                    });
            },
{{-- format-ignore-end --}}
