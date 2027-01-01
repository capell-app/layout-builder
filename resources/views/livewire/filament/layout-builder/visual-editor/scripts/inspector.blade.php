{{-- format-ignore-start --}}
{{-- Inspector: what the selected node shows and which actions it runs. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            // A request that changes the editor's server state starts this component again, so nothing about the
            // panel is kept here: the widget it shows is read from the server, the rest is kept on the root element.
            // What was typed in the panel since it was filled. The words and the settings are separate forms.
            hasUnsavedInspectorText(forms = ['Words', 'Widget']) {
                const root = this.editorRoot;

                if (!root || (this.editorWire().inspectorWidgetId ?? null) === null) return false;
                if (this.uploadsInInspector(forms)) return true;

                this.rememberInspectorText();

                return forms.some((form) => root.clbInspectorFilled[form].text !== JSON.stringify(this.editorWire()[`inspector${form}Data`] ?? null));
            },
            // The server says when it filled a form; what the form holds then is what is stored.
            rememberInspectorText() {
                const root = this.editorRoot;

                if (!root) return;

                root.clbInspectorFilled ??= {};

                ['Words', 'Widget'].forEach((form) => {
                    const revision = this.editorWire()[`inspector${form}Revision`];

                    if (root.clbInspectorFilled[form]?.revision === revision) return;

                    root.clbInspectorFilled[form] = { revision, text: JSON.stringify(this.editorWire()[`inspector${form}Data`] ?? null) };
                });
            },
            // False when there is typed text and the person chose to keep it. Once they let it go, it is not asked again.
            mayLeaveInspectorText(forms = ['Words', 'Widget']) {
                if (!this.hasUnsavedInspectorText(forms)) return true;
                if (!this.confirmLosingInspectorText(forms)) return false;

                this.forgetInspectorUploads();
                forms.forEach((form) => {
                    this.editorRoot.clbInspectorFilled[form].text = JSON.stringify(this.editorWire()[`inspector${form}Data`] ?? null);
                });

                return true;
            },
            confirmLosingInspectorText(forms = ['Words', 'Widget']) {
                return !this.hasUnsavedInspectorText(forms) || window.confirm(this.actionLabels.unsavedInspectorWarning);
            },
            // Undo and Redo can put another widget where the open one is. Their buttons are Filament's own, so the click is stopped before it arrives.
            askBeforeHistoryStep(event) {
                if (!event.target.closest('button:not(:disabled)') || this.confirmLosingInspectorText()) return;

                event.preventDefault();
                event.stopPropagation();
            },
            // The structure column's button for a new section is Filament's own as well.
            askBeforeNewSection(event) {
                if (!event.target.closest('[data-layout-builder-action="add-container"]') || this.confirmLosingInspectorText()) return;

                event.preventDefault();
                event.stopPropagation();
            },
            // Moving a row draws the list again, so the row's menu button gets the focus back once that is done.
            keepFocusOnRow(row) {
                const root = this.editorRoot;
                const id = this.editorWire().$id;
                const stop = window.Livewire.hook('commit', ({ component, succeed }) => {
                    if (component.id !== id) return;

                    stop();
                    succeed(() => window.setTimeout(() => {
                        const menu = Array.from(root.querySelectorAll('[data-inspector-row-menu]')).find((element) => element.dataset.inspectorRowMenu === row);

                        menu?.querySelector('button')?.focus({ preventScroll: true });
                        menu?.scrollIntoView({ block: 'nearest' });
                    }, 50));
                });

                // A click that asks the server for nothing must not move the focus at some later request.
                window.setTimeout(stop, 1000);
            },
            // Whether an action puts another widget, or other items, where the open one is.
            replacesInspectorWidget(actionName, args) {
                const wire = this.editorWire();

                if ((wire.inspectorWidgetId ?? null) === null) return false;
                // The new section is chosen as soon as it is there, and that closes the open widget.
                if (actionName === 'addContainer') return true;
                if (args.containerKey !== wire.inspectorContainerKey) return false;

                return {
                    makeIndependentWidgetCopy: args.widgetIndex === wire.inspectorWidgetIndex,
                    togglePageAssets: args.widgetIndex === wire.inspectorWidgetIndex,
                    removeWidget: args.widgetIndex === wire.inspectorWidgetIndex,
                    removeContainer: true,
                }[actionName] ?? false;
            },
            // One button for both forms. The browser knows which was typed in; if neither was, what is in front is saved.
            saveInspectorPanel() {
                if (this.uploadsInInspector()) return;

                const settings = this.hasUnsavedInspectorText(['Widget']);
                const hasWords = this.editorWire().inspectorAssetIndex !== null;
                const words = hasWords && (!settings || this.hasUnsavedInspectorText(['Words']));

                this.forgetFailedInspectorUpload();

                return this.editorWire().saveInspector(words, settings || !hasWords);
            },
            showInspectorItem(index) {
                if (index === this.editorWire().inspectorAssetIndex || !this.mayLeaveInspectorText(['Words'])) return;

                return this.editorWire().showInspectorAsset(index);
            },
            async showInspectorWords(words) {
                const askFirst = this.hasUnsavedInspectorText(['Words']);
                const inAnotherItem = await this.editorWire().showInspectorWords(words, askFirst);

                if (askFirst && inAnotherItem && this.mayLeaveInspectorText(['Words'])) await this.editorWire().showInspectorWords(words);
            },
            inspectorEditable() {
                const action = this.selectedPreviewAction();

                return action?.type === 'widget' && !action.isMissing && Boolean(action.canEditLayout || action.canEditContent);
            },
            inspectorFieldsShown() {
                const action = this.selectedPreviewAction();

                return action?.type === 'widget'
                    && this.$wire.inspectorWidgetId !== null
                    && this.$wire.inspectorContainerKey === action.containerKey
                    && this.$wire.inspectorWidgetIndex === action.widgetIndex
                    && this.$wire.inspectorWidgetId === action.widgetId;
            },
            syncInspectorFields() {
                const root = this.$root;

                this.rememberInspectorText();
                this.readInspectorUploads();

                if (root.clbWidgetsMoving) return;

                if (!this.inspectorEditable()) {
                    root.clbInspectorRequested = null;

                    if (this.$wire.inspectorWidgetId !== null) this.$wire.closeInspectorWidget();

                    return;
                }

                const action = this.selectedPreviewAction();
                const key = [this.selectedNode, action.widgetId, action.label].join('|');

                if (this.inspectorFieldsShown()) {
                    root.clbInspectorRequested = key;

                    return;
                }

                if (root.clbInspectorRequested === key) return;

                root.clbInspectorRequested = key;

                const wanted = root.clbInspectorWanted;

                const clicked = root.clbWidgetClicked === this.selectedNode;

                root.clbWidgetClicked = null;
                this.$wire.openInspectorWidget(action.containerKey, action.widgetIndex, this.isInspectorWords(wanted) ? wanted : '', clicked);
            },
            // Some widgets open over the page instead of in the panel. The server says which, once it knows the widget.
            openClickedWidget() {
                const root = this.$root;

                if (this.selectedPreviewAction()?.opensPageText) return this.editPageText();

                if (!this.inspectorFieldsShown()) {
                    root.clbWidgetClicked = this.selectedNode;

                    return;
                }

                if (this.editorWire().inspectorOpensFullScreen) this.editFullScreen();
            },
            // The page's own text belongs to no widget, so it has a window of its own.
            editPageText() {
                if (this.uploadsInInspector() || !this.mayLeaveInspectorText(['Words', 'Widget'])) return;

                if (this.$wire.inPageForm) return this.showPageTextFields(window.capellClickedWords ?? '');

                return this.editorWire().mountAction('editPageText');
            },
            // What is typed for the widget itself goes along. The words of one of its items are saved in the panel.
            editFullScreen() {
                if (this.uploadsInInspector() || !this.mayLeaveInspectorText(['Words'])) return;

                if (this.editorRoot) this.editorRoot.clbInspectorWanted = null;

                return this.editorWire().editInspectorWidgetFullScreen();
            },
            isInspectorWords(wanted) {
                return Boolean(wanted) && !wanted.startsWith('*');
            },
            // A click asks for the words clicked, '*' for the first field, '*picture ' and the address of a picture, or '*fill ' and what an empty widget lacks.
            wantInspectorField(wanted) {
                const root = this.$root;

                root.clbInspectorWanted = wanted;

                if (!wanted) return;

                // The same widget again: the words may be in another of its items.
                if (this.isInspectorWords(wanted) && this.inspectorFieldsShown() && this.$wire.inspectorAssetIndex !== null && !this.inspectorFieldHolding(root, wanted)) {
                    this.showInspectorWords(wanted);
                }

                window.setTimeout(() => this.focusInspectorField(root), 150);
            },
            // Opens the panel's three-dot menu. The request the panel makes draws it again, so the menu waits for it.
            showMoreFor(element) {
                const root = this.$root;

                if (element.dataset.clbPreviewNode !== this.selectedNode && !this.mayLeaveInspectorText()) return;

                root.clbInspectorWanted = null;
                this.selectPreviewNode(element.dataset.clbPreviewNode, element);

                const open = (attempt) => {
                    const more = root.querySelector('[data-layout-builder-surface="inspector-more"]');
                    const settled = more && root.querySelector('[data-layout-builder-surface="inspector"] .layout-builder-inspector-loading')?.offsetParent == null;

                    if (!settled) {
                        if (attempt < 50) window.setTimeout(() => open(attempt + 1), 100);

                        return;
                    }

                    more.open = true;
                    more.querySelector('summary')?.focus({ preventScroll: true });
                };

                window.setTimeout(() => open(0), 150);
            },
            // True when a menu was open. The focus goes back to the button that opened it.
            closeInspectorMenus() {
                const open = Array.from(this.editorRoot?.querySelectorAll?.('.layout-builder-inspector-menu[open]') ?? []);

                open.forEach((menu) => {
                    if (menu.contains(document.activeElement)) menu.querySelector('summary')?.focus({ preventScroll: true });
                    menu.open = false;
                });

                return open.length > 0;
            },
            inspectorMenuShows(type, flag, evenWhenMissing) {
                const action = this.selectedPreviewAction();

                return action?.type === type && (evenWhenMissing || !action.isMissing) && (!flag || Boolean(action[flag]));
            },
            inspectorMenuAllows(run) {
                const action = this.selectedPreviewAction();

                if (!action?.canEditLayout) return false;
                if (['toggleContainerHidden', 'toggleWidgetHidden'].includes(run)) return Boolean(action.canToggleHidden);

                return run === 'duplicateContainer' || !action.isLinkedToPreset;
            },
            selectedHideLabel() {
                const action = this.selectedPreviewAction();
                const kind = action?.type === 'container' ? 'Container' : 'Widget';

                return this.actionLabels[`${action?.isHidden ? 'show' : 'hide'}${kind}`] || '';
            },
            toggleSelectedHidden() {
                this.runSelectedPreviewAction(this.selectedPreviewAction()?.type === 'container' ? 'toggleContainerHidden' : 'toggleWidgetHidden');
            },
            // The section the selected widget stands in, or the selected section itself.
            selectedSectionAction() {
                const action = this.selectedPreviewAction();

                return Object.values(this.previewContainerActions).find(({ containerKey }) => containerKey === action?.containerKey) ?? null;
            },
            mayAddBelowSelected(addition) {
                const section = this.selectedSectionAction();

                return Boolean(section?.canEditLayout) && (addition === 'add-widget-below' || !section.isLinkedToPreset);
            },
            addBelowSelected(addition) {
                const action = this.selectedPreviewAction();
                const section = this.selectedSectionAction();

                if (!section || !this.mayAddBelowSelected(addition)) return null;
                if (addition === 'add-section-below') return this.runPreviewAction('addContainer', { position: section.position + 1 });

                return this.runPreviewAction('addWidget', {
                    containerKey: action.containerKey,
                    ...(action.type === 'widget' ? { position: action.widgetIndex + 1 } : {}),
                });
            },
            inspectorContentChoices() {
                return this.selectedPreviewAssetTypeDescriptors().flatMap((asset) => [
                    { run: 'selectAsset', type: asset.type, label: asset.selectLabel },
                    { run: 'addAsset', type: asset.type, label: asset.createLabel },
                ]);
            },
            inspectorFields(root) {
                return Array.from(
                    root.querySelectorAll(
                        '[data-layout-builder-surface="inspector"] :is([data-layout-builder-surface="inspector-words"], [data-layout-builder-surface="inspector-fields"]) :is(input:is([type="text"], [type="tel"], [type="email"], [type="url"], [type="number"]), textarea, [contenteditable="true"])',
                    ),
                );
            },
            // In sight: not in a closed group, nor in a closed row of a list.
            inspectorFieldsInSight(root) {
                return this.inspectorFields(root).filter((field) => field.offsetParent !== null);
            },
            // A widget that lists things is filled with the add button, any other with its title.
            inspectorPlaceToFill(root, kind) {
                // Until the widget's own panel is there, what stands in it belongs to the widget before.
                const isLoading = root.querySelector('[data-layout-builder-surface="inspector"] .layout-builder-inspector-loading')?.offsetParent;

                if (isLoading || this.$wire?.inspectorWidgetId !== this.selectedPreviewAction()?.widgetId) return null;

                if (kind === 'items') return root.querySelector('[data-layout-builder-surface="inspector-add-content"] summary');

                return this.inspectorFields(root).find((field) => /\.translations\.[^.]+\.title$/.test(field.id)) ?? this.inspectorFieldsInSight(root)[0];
            },
            // Every group and row around a field opens on "expand", as it does for a field with an error.
            openGroupsAround(field) {
                for (let around = field; around; around = around.parentElement) {
                    around.dispatchEvent(new CustomEvent('expand'));
                }
            },
            plainCanvasText(value) {
                return String(value || '').replace(/\s+/g, '').toLowerCase();
            },
            inspectorFieldHolding(root, words) {
                const wanted = this.plainCanvasText(words);
                const fields = this.inspectorFields(root).map((field) => ({
                    field,
                    value: this.plainCanvasText(field.value ?? field.textContent),
                    inSight: field.offsetParent !== null,
                }));
                const holds = ({ value }) => value !== '' && (value.includes(wanted) || (value.length > 3 && wanted.includes(value)));
                const found = fields.filter(holds);

                // The same words can stand in two fields: the exact ones go first, then what is in sight already.
                return (
                    found.find(({ value, inSight }) => value === wanted && inSight) ??
                    found.find(({ value }) => value === wanted) ??
                    found.find(({ inSight }) => inSight) ??
                    found[0]
                )?.field;
            },
            // The Replace button on the picture with this address, or the first picture when none shows it.
            inspectorPicture(root, address) {
                const pictures = Array.from(root.querySelectorAll('[data-layout-builder-surface="inspector-fields"] [data-layout-builder-action="replace-picture"]'));

                return pictures.find((button) => button.previousElementSibling?.src === address) ?? pictures[0];
            },
            // The fields, and the rich editor inside them, arrive a moment after the request that asked for them.
            focusInspectorField(root, attempt = 0) {
                const wanted = root.clbInspectorWanted;

                if (!wanted) return;

                // The form over the page has the focus. The hint of an empty widget stays in the panel.
                if (this.$wire?.inspectorOpensFullScreen && !wanted.startsWith('*fill ')) {
                    root.clbInspectorWanted = null;

                    return;
                }

                const field = this.isInspectorWords(wanted)
                    ? this.inspectorFieldHolding(root, wanted)
                    : wanted === '*'
                      ? this.inspectorFieldsInSight(root)[0]
                      : wanted.startsWith('*fill ')
                        ? this.inspectorPlaceToFill(root, wanted.slice('*fill '.length))
                        : this.inspectorPicture(root, wanted.slice('*picture '.length));

                if (!field) {
                    if (attempt < 50) window.setTimeout(() => this.focusInspectorField(root, attempt + 1), 100);

                    return;
                }

                root.clbInspectorWanted = null;

                const reach = () => {
                    field.focus({ preventScroll: true });
                    field.scrollIntoView({ block: 'nearest' });
                    // The name the widget was installed with gives way to what is typed.
                    if (wanted.startsWith('*fill ')) field.select?.();
                };

                if (field.offsetParent !== null) return reach();

                this.openGroupsAround(field);
                window.requestAnimationFrame(() => window.requestAnimationFrame(reach));
            },
            selectedPreviewAction() {
                return this.previewWidgetActions[this.selectedNode] || this.previewContainerActions[this.selectedNode] || null;
            },
            syncSelectedPreviewNode() {
                if (this.selectedPreviewAction()) return;

                this.selectedNode =
                    Object.keys(this.previewContainerActions)[0] || Object.keys(this.previewWidgetActions)[0] || null;
            },
            selectedPreviewLabel() {
                return this.selectedPreviewAction()?.label || this.actionLabels.layout || '';
            },
            selectedPreviewAssetType() {
                const action = this.selectedPreviewAction();
                const assetTypes = Array.isArray(action?.assetTypes) ? action.assetTypes : [];

                return assetTypes[0]?.type || '';
            },
            selectedPreviewAssetTypes() {
                const action = this.selectedPreviewAction();
                const assetTypes = Array.isArray(action?.assetTypes) ? action.assetTypes : [];

                return assetTypes.map((assetType) => assetType.type);
            },
            selectedPreviewAssetTypeDescriptors() {
                const action = this.selectedPreviewAction();

                return Array.isArray(action?.assetTypes) ? action.assetTypes : [];
            },
            runSelectedPreviewAction(actionName, trigger = null, typeOverride = null) {
                const action = this.selectedPreviewAction();

                if (!action) return;

                this.runPreviewAction(
                    actionName,
                    action,
                    {
                        type: typeOverride || this.selectedPreviewAssetType(),
                        types: this.selectedPreviewAssetTypes(),
                    },
                    trigger,
                );
            },
{{-- format-ignore-end --}}
