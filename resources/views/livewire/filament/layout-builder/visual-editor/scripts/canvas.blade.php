{{-- format-ignore-start --}}
{{-- Canvas: preview rendering, node selection and preview actions. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            // The preview host is replaced whenever the preview changes, and its handlers keep the scope of the
            // element that rendered them, so their own `$wire` stops sending requests. The editor root stays.
            editorWire() {
                return window.Alpine.evaluate(this.editorRoot, '$wire');
            },
            renderPreview() {
                this.syncPreviewPayload();

                this.syncCanvasFrame();

                const host = this.$refs.previewHost;

                if (!host) return;

                const root = host.shadowRoot || host.attachShadow({ mode: 'open' });
                const template = this.previewTemplateElement();
                const html = template ? template.innerHTML : '';

                host.dataset.activeBreakpoint = this.activeBreakpoint;
                host.dataset.canvasView = this.canvasView;
                root.innerHTML = `<style>${this.shadowStyles()}</style>${html}`;
                root.querySelectorAll('[data-clb-preview-node]').forEach((node) => {
                    if (node.dataset.clbPreviewNode === this.selectedNode) {
                        node.classList.add('is-selected');
                    }

                    if (node.dataset.clbPreviewNodeType === 'container') {
                        this.preparePreviewContainerNode(node);
                    }

                    if (node.dataset.clbPreviewNodeType === 'widget') {
                        this.preparePreviewWidgetNode(node);
                    }

                    node.addEventListener('click', (event) => {
                        const selectedTarget = event
                            .composedPath()
                            .find((target) => target instanceof HTMLElement && target.dataset.clbPreviewNode);

                        if (selectedTarget !== node) {
                            return;
                        }

                        const heading = event
                            .composedPath()
                            .find((target) => target instanceof HTMLElement && target.dataset.clbPreviewHeading);

                        if (heading?.isContentEditable) {
                            event.stopPropagation();

                            return;
                        }

                        event.preventDefault();
                        event.stopPropagation();
                        this.closePreviewMenus();

                        // The first click selects the widget; a click on its heading after that starts typing.
                        if (heading && this.selectedNode === node.dataset.clbPreviewNode) {
                            this.typeIntoPreviewHeading(heading, node);

                            return;
                        }

                        this.selectPreviewNode(node.dataset.clbPreviewNode, node);
                    });
                });
                this.preparePreviewDrag(root);
                root.querySelectorAll('[data-clb-preview-action]').forEach((control) => {
                    const direction = { 'move-up': -1, 'move-down': 1 }[control.dataset.clbPreviewAction];

                    if (direction) {
                        const handle = control.closest('[data-clb-preview-node]').dataset.clbPreviewNode;

                        control.disabled = this.previewMoveBy(handle, direction) === null;
                    }

                    control.addEventListener('click', (event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        this.handlePreviewControl(control);
                    });
                });
            },
            typeIntoPreviewHeading(heading, node) {
                const action = this.previewWidgetActions[node.dataset.clbPreviewNode];

                if (!action?.canEditLayout) return;

                const before = heading.textContent;
                const draggable = node.getAttribute('draggable');
                let finished = false;
                const open = () => {
                    finished = false;
                    // A draggable card would turn selecting text in the heading into a drag.
                    node.removeAttribute('draggable');
                    heading.setAttribute('contenteditable', 'plaintext-only');
                    heading.addEventListener('keydown', onKeydown);
                    heading.addEventListener('blur', onBlur);
                };
                const finish = async (keep) => {
                    if (finished) return;

                    finished = true;
                    heading.removeEventListener('keydown', onKeydown);
                    heading.removeEventListener('blur', onBlur);
                    heading.removeAttribute('contenteditable');
                    if (draggable !== null) node.setAttribute('draggable', draggable);

                    const typed = heading.textContent.replace(/\s+/g, ' ').trim();

                    if (!keep || typed === '' || typed === before.trim()) {
                        heading.textContent = before;

                        return;
                    }

                    const wire = this.editorWire();
                    // In the full-screen editor it is typed like any other word, and the Save in the bar stores it.
                    const saved = await wire[wire.savesInPageDraft ? 'typeCanvasWidgetHeading' : 'saveCanvasWidgetHeading'](
                        action.containerKey,
                        Number(action.widgetIndex),
                        Number(heading.dataset.clbPreviewHeading),
                        typed,
                    );

                    // Refused with a message: the words stay, to be copied or tried again. Escape brings the old ones back.
                    if (!saved) open();

                    return Boolean(saved);
                };
                const onBlur = () => finish(true);
                const onKeydown = (event) => {
                    event.stopPropagation();

                    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 's') {
                        event.preventDefault();
                        // Refused, the heading has said why, and nothing is saved without it.
                        finish(true).then((isTaken) => isTaken !== false && this.saveFromKeyboard());

                        return;
                    }

                    if (event.key === 'Enter') {
                        event.preventDefault();
                        finish(true);
                    } else if (event.key === 'Escape') {
                        event.preventDefault();
                        finish(false);
                    }
                };

                open();
                heading.focus();
                window.getSelection()?.selectAllChildren(heading);
            },
            syncPreviewPayload() {
                this.previewWidgetActions = this.parsePreviewPayload(
                    this.previewPayloadElement('previewWidgetActionsPayload'),
                    this.previewWidgetActions,
                );
                this.previewContainerActions = this.parsePreviewPayload(
                    this.previewPayloadElement('previewContainerActionsPayload'),
                    this.previewContainerActions,
                );
            },
            previewTemplateElement() {
                return this.$el.querySelector('[x-ref="previewTemplate"]') || this.$refs.previewTemplate;
            },
            previewPayloadElement(reference) {
                return this.$el.querySelector(`[x-ref="${reference}"]`) || this.$refs[reference];
            },
            parsePreviewPayload(element, fallback) {
                if (!element?.textContent) return fallback;

                try {
                    return JSON.parse(element.textContent);
                } catch (error) {
                    return fallback;
                }
            },
            preparePreviewContainerNode(node) {
                const action = this.previewContainerActions[node.dataset.clbPreviewNode];
                const label = action?.label
                    ? `${this.actionLabels.editContainer}: ${action.label}`
                    : this.actionLabels.editContainer;

                node.tabIndex = 0;
                node.setAttribute('role', 'button');
                node.setAttribute('aria-label', label);
                node.addEventListener('keydown', (event) => {
                    if (!['Enter', ' '].includes(event.key)) return;
                    if (event.target !== node) return;

                    event.preventDefault();
                    event.stopPropagation();
                    this.selectPreviewNode(node.dataset.clbPreviewNode, node);
                });
            },
            preparePreviewWidgetNode(node) {
                const action = this.previewWidgetActions[node.dataset.clbPreviewNode];
                const label = action?.label ? `${this.actionLabels.edit}: ${action.label}` : this.actionLabels.edit;

                node.tabIndex = 0;
                node.setAttribute('role', 'button');
                node.setAttribute('aria-label', label);
                node.addEventListener('keydown', (event) => {
                    if (!['Enter', ' '].includes(event.key)) return;
                    if (event.target !== node) return;

                    event.preventDefault();
                    event.stopPropagation();
                    this.selectPreviewNode(node.dataset.clbPreviewNode, node);
                });
            },
            handlePreviewControl(control) {
                const controlAction = control.dataset.clbPreviewAction;
                const node = control.closest('[data-clb-preview-node]');
                const handle = node?.dataset.clbPreviewNode;

                if (controlAction === 'menu') {
                    this.togglePreviewMenu(control);

                    return null;
                }

                this.closePreviewMenus();

                if (controlAction === 'move-up' || controlAction === 'move-down') {
                    return this.movePreviewNodeBy(handle, controlAction === 'move-up' ? -1 : 1, controlAction);
                }

                if (controlAction === 'add-below') {
                    const widgetAction = this.previewWidgetActions[handle];

                    if (!widgetAction?.canEditLayout) return null;

                    return this.runPreviewAction('addWidget', { containerKey: widgetAction.containerKey, position: widgetAction.widgetIndex + 1 }, {}, control);
                }

                if (controlAction === 'more') {
                    const element = this.canvasFrameNode(handle);

                    return element ? this.showMoreFor(element) : null;
                }

                if (controlAction === 'add-widget') {
                    const containerAction = this.previewContainerActions[handle];

                    if (!containerAction?.canEditLayout) return null;

                    return this.runPreviewAction('addWidget', { containerKey: containerAction.containerKey }, {}, control);
                }

                if (controlAction === 'insert-container') {
                    if (!this.previewContainerActions[handle]?.canEditLayout) return null;

                    return this.runPreviewAction(
                        'addContainer',
                        { position: Number.parseInt(control.dataset.clbPreviewPosition, 10) },
                        {},
                        control,
                    );
                }

                if (controlAction === 'duplicate-container' || controlAction === 'delete-container') {
                    const containerAction = this.previewContainerActions[handle];

                    if (!containerAction?.canEditLayout || containerAction.isLinkedToPreset) return null;

                    const args = { containerKey: containerAction.containerKey };

                    if (controlAction === 'duplicate-container') {
                        return this.runPreviewAction('duplicateContainer', args, {}, control);
                    }

                    return this.runPreviewAction('removeContainer', containerAction, {}, control);
                }

                if (controlAction === 'toggle-hidden') {
                    const containerAction = this.previewContainerActions[handle];
                    const hideable = containerAction ?? this.previewWidgetActions[handle];

                    if (!hideable?.canToggleHidden) return null;

                    // The button goes with the line it stands in. By keyboard the focus then goes to what is shown again.
                    if (this.canvasKeyboard().active) this.canvasKeyboard().focus = { handle, control: 'toggle-hidden' };

                    return this.runPreviewAction(
                        containerAction ? 'toggleContainerHidden' : 'toggleWidgetHidden',
                        { containerKey: hideable.containerKey, widgetIndex: hideable.widgetIndex },
                        {},
                        control,
                    );
                }

                const widgetAction = this.previewWidgetActions[handle];

                if (!widgetAction) return null;

                if (controlAction === 'edit') {
                    if (widgetAction.isMissing) return null;

                    return this.openWidgetEditor(handle);
                }

                if (!widgetAction.canEditLayout) return null;

                if (controlAction === 'clone') {
                    return this.runPreviewAction('duplicateWidget', widgetAction, {}, control);
                }

                if (controlAction === 'replace') {
                    return this.runPreviewAction(
                        'addWidget',
                        {
                            containerKey: widgetAction.containerKey,
                            position: widgetAction.widgetIndex,
                            replaceIndex: widgetAction.widgetIndex,
                        },
                        {},
                        control,
                    );
                }

                if (controlAction === 'delete') {
                    return this.runPreviewAction('removeWidget', widgetAction, {}, control);
                }

                return null;
            },
            togglePreviewMenu(trigger) {
                const menu = trigger.parentElement?.querySelector('[role="menu"]');

                if (!menu) return;

                const opening = menu.hidden;

                this.closePreviewMenus();

                if (!opening) return;

                menu.hidden = false;
                trigger.setAttribute('aria-expanded', 'true');
                trigger.closest('[data-clb-preview-node]')?.classList.add('is-menu-open');
                menu.querySelector('[role="menuitem"]:not(:disabled)')?.focus();
            },
            closePreviewMenus() {
                const root = this.$refs.previewHost?.shadowRoot;

                if (!root) return false;

                let closed = false;

                root.querySelectorAll('.clb-preview-menu-list[role="menu"]').forEach((menu) => {
                    if (!menu.hidden) closed = true;

                    menu.hidden = true;
                });
                root.querySelectorAll('[data-clb-preview-action="menu"]').forEach((trigger) => {
                    trigger.setAttribute('aria-expanded', 'false');
                });
                root.querySelectorAll('.is-menu-open').forEach((node) => node.classList.remove('is-menu-open'));

                return closed;
            },
            markSelectedPreviewNode() {
                this.markSelectedCanvasFrameNode();

                const root = this.$refs.previewHost?.shadowRoot;

                if (!root) return;

                root.querySelectorAll('[data-clb-preview-node]').forEach((node) => {
                    node.classList.toggle('is-selected', node.dataset.clbPreviewNode === this.selectedNode);
                });
            },
            // False when the person kept what they had typed for the widget already selected, or their unsaved colours.
            mayChooseNode(node) {
                return (node === this.selectedNode || this.mayLeaveInspectorText()) && this.mayLeaveThemeRail();
            },
            selectPreviewNode(node, trigger = null) {
                if (!this.mayChooseNode(node)) return false;

                this.closeInspectorMenus();
                this.inspectorReturnFocus = trigger instanceof HTMLElement || trigger?.nodeType === 1 ? trigger : document.activeElement;
                this.selectedNode = node;
                this.markSelectedPreviewNode();
                this.markSelectedTreeNode();
                this.scrollSelectedTreeNodeIntoView();

                if (this.compactPanels) {
                    this.$nextTick(() => this.$refs.inspectorPanel?.focus());
                }

                return true;
            },
            clearSelectedPreviewNode() {
                if (!this.mayLeaveInspectorText()) return;

                this.selectedNode = null;
                this.markSelectedPreviewNode();
                this.markSelectedTreeNode();
                this.$nextTick(() => {
                    const target = this.inspectorReturnFocus?.isConnected
                        ? this.inspectorReturnFocus
                        : this.toolbarButton(this.$refs.treeToggle);
                    target?.focus();
                });
            },
            openWidgetEditor(node) {
                if (!this.mayChooseNode(node)) return;

                const action = this.previewWidgetActions[node];

                if (action?.isMissing) return;

                if (!action) {
                    this.selectNode(node, () => this.editorWire().selectPreviewNode(node));

                    return;
                }

                this.selectedNode = node;
                this.markSelectedPreviewNode();
                this.runPreviewAction('editWidget', action);
            },
            openContainerEditor(node) {
                if (!this.mayChooseNode(node)) return;

                const action = this.previewContainerActions[node];

                if (!action) {
                    this.selectNode(node, () => this.editorWire().selectPreviewNode(node));

                    return;
                }

                this.selectedNode = node;
                this.markSelectedPreviewNode();
                this.runPreviewAction('editContainer', action);
            },
            selectNode(node, callback) {
                if (!this.mayChooseNode(node)) return;

                this.selectedNode = node;
                this.markSelectedPreviewNode();
                this.markSelectedTreeNode();

                let result;

                try {
                    result = callback();
                } catch (error) {
                    throw error;
                }

                Promise.resolve(result).then(() => {
                    this.markSelectedPreviewNode();
                    this.markSelectedTreeNode();
                    this.scrollSelectedTreeNodeIntoView();
                    if (this.compactPanels) {
                        this.$nextTick(() => this.$refs.inspectorPanel?.focus());
                    }
                });
            },
            runPreviewAction(actionName, action, extra = {}, trigger = null) {
                const args = {};

                if (action.containerKey !== undefined) {
                    args.containerKey = action.containerKey;
                }

                if (Number.isInteger(action.widgetIndex)) {
                    args.widgetIndex = action.widgetIndex;
                }

                if (Number.isInteger(action.position)) {
                    args.position = action.position;
                }

                if (Number.isInteger(action.replaceIndex)) {
                    args.replaceIndex = action.replaceIndex;
                }

                if (extra.type) {
                    args.type = extra.type;
                }

                if (extra.types) {
                    args.types = extra.types;
                }

                // The window that opens can still be cancelled, so the text counts as typed until it is gone.
                if (this.replacesInspectorWidget(actionName, args) && !this.confirmLosingInspectorText()) return null;

                // Removing asks first, wherever the control lives (canvas or inspector).
                if (actionName === 'removeWidget' || actionName === 'removeContainer') {
                    return this.editorWire().mountAction(actionName, args);
                }

                return this.dispatchPreviewAction(actionName, args, trigger);
            },
            dispatchPreviewAction(actionName, args, trigger = null) {
                this.actionLoading = true;
                this.markPreviewActionLoading(trigger, true);

                const directActions = {
                    duplicateContainer: async () => {
                        await this.editorWire().$call('duplicateContainer', args.containerKey);
                        await this.editorWire().$call('refreshVisualPreview');
                    },
                    toggleContainerHidden: async () => {
                        await this.editorWire().$call('toggleContainerHidden', args.containerKey);
                        await this.editorWire().$call('refreshVisualPreview');
                    },
                    toggleWidgetHidden: async () => {
                        await this.editorWire().$call('toggleWidgetHidden', args.containerKey, args.widgetIndex);
                        await this.editorWire().$call('refreshVisualPreview');
                    },
                };

                if (directActions[actionName]) {
                    return Promise.resolve(directActions[actionName]())
                        .then(() => this.afterLivewirePreviewMutation())
                        .finally(() => {
                            this.markPreviewActionLoading(trigger, false);
                            this.actionLoading = false;
                        });
                }

                return Promise.resolve(this.editorWire().mountAction(actionName, args)).finally(() => {
                    this.markPreviewActionLoading(trigger, false);
                    this.actionLoading = false;
                });
            },
            afterLivewirePreviewMutation() {
                return new Promise((resolve) => {
                    this.$nextTick(() => {
                        window.requestAnimationFrame(() => {
                            window.setTimeout(() => {
                                this.renderPreview();
                                this.syncSelectedPreviewNode();
                                this.markSelectedPreviewNode();
                                this.markSelectedTreeNode();
                                this.scrollSelectedTreeNodeIntoView();
                                resolve();
                            }, 50);
                        });
                    });
                });
            },
            markPreviewActionLoading(trigger, loading) {
                if (!(trigger instanceof HTMLElement) && trigger?.nodeType !== 1) return;

                trigger.classList.toggle('is-loading', loading);
                trigger.toggleAttribute('disabled', loading);
                trigger.setAttribute('aria-busy', loading ? 'true' : 'false');
            },
{{-- format-ignore-end --}}
