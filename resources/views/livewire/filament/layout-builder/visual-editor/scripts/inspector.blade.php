{{-- format-ignore-start --}}
{{-- Inspector: what the selected node shows and which actions it runs. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            inspectorFieldsKey: null,
            syncInspectorFields() {
                const action = this.selectedPreviewAction();
                const editable = action?.type === 'widget' && action.canEditLayout && !action.isMissing;
                const key = editable ? [this.selectedNode, action.label].join('|') : null;

                if (key === this.inspectorFieldsKey) return;

                this.inspectorFieldsKey = key;

                if (editable) {
                    this.$wire.openInspectorWidget(action.containerKey, action.widgetIndex);
                } else {
                    this.$wire.closeInspectorWidget();
                }
            },
            inspectorFieldsShown() {
                return this.selectedPreviewAction()?.type === 'widget' && this.$wire.inspectorWidgetId !== null;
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
            selectedPreviewKind() {
                return this.actionLabels[this.selectedPreviewAction()?.type] || this.actionLabels.layout;
            },
            selectedPreviewMetaRows() {
                const action = this.selectedPreviewAction();

                if (!action) return [];

                if (action.type === 'container') {
                    return [
                        {
                            label: this.actionLabels.area,
                            value: action.areaLabel || this.actionLabels.layout,
                        },
                        {
                            label: this.actionLabels.widgets,
                            value: action.widgetCountLabel || '',
                        },
                        {
                            label: this.actionLabels.width,
                            value: action.colspanLabel || '',
                        },
                        {
                            label: this.actionLabels.visibility,
                            value: action.visibilityLabel || '',
                        },
                    ].filter((row) => row.value);
                }

                return [
                    {
                        label: this.actionLabels.type,
                        value: action.typeLabel || this.actionLabels.widget,
                    },
                    {
                        label: this.actionLabels.placement,
                        value: [action.areaLabel, action.containerLabel].filter(Boolean).join(' / '),
                    },
                    {
                        label: this.actionLabels.assets,
                        value: action.assetCountLabel || '',
                    },
                ].filter((row) => row.value);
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
            selectedPreviewHasWidgetControls() {
                const action = this.selectedPreviewAction();

                if (!action || action.type !== 'widget') return false;

                return Boolean(
                    action.hasLayoutSettings ||
                    action.canTogglePageAssets ||
                    this.selectedPreviewAssetTypeDescriptors().length > 0,
                );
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
