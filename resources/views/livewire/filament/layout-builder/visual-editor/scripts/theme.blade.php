{{-- format-ignore-start --}}
{{-- Theme rail: the rail's unsaved colours shown on the canvas frame. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            applyThemePreview() {
                const doc = this.canvasFrameDocument();

                if (!doc?.head) return;

                const payload = this.previewPayloadElement('themePreviewPayload')?.dataset;

                // Next to the page's own tokens, so whatever the theme sets after them still wins.
                this.writeThemePreview(doc, 'clb-theme-preview', payload?.themePreviewCss || '', doc.querySelector('[data-capell-theme-tokens]'));
                // What the theme writes itself from the same colours stands after all its own rules.
                this.writeThemePreview(doc, 'clb-theme-own-preview', payload?.themeOwnPreviewCss || '');
            },
            writeThemePreview(doc, id, css, after = null) {
                let style = doc.getElementById(id);

                if (!css) {
                    style?.remove();

                    return;
                }

                if (!style) {
                    style = doc.createElement('style');
                    style.id = id;

                    if (after) {
                        after.after(style);
                    } else {
                        doc.head.appendChild(style);
                    }
                }

                style.textContent = css;
            },
            hasUnsavedThemeChanges() {
                return this.previewPayloadElement('themePreviewPayload')?.dataset?.themeModified === 'true';
            },
            // One panel at a time: opening the theme closes the panel of the chosen widget or area, and choosing one closes the theme.
            askBeforeThemeRail(event) {
                if (!event.target.closest('button:not(:disabled)') || this.mayLeaveInspectorText()) return;

                event.preventDefault();
                event.stopPropagation();
            },
            // False when there are unsaved colours and the person chose to keep them.
            mayLeaveThemeRail() {
                if (!this.editorWire().themeRailOpen || this.themeRailClosing) return true;
                if (this.hasUnsavedThemeChanges() && !window.confirm(this.actionLabels.unsavedThemeWarning)) return false;

                // The answer holds until the server has closed the panel: one click can come here twice.
                this.themeRailClosing = true;
                Promise.resolve(this.editorWire().$call('closeThemeRail')).finally(() => {
                    this.themeRailClosing = false;
                });

                return true;
            },
            showThemeRail() {
                this.selectedNode = null;
                this.markSelectedPreviewNode();
                this.markSelectedTreeNode();
                // Colours only show on the themed page, so the rail opens it without changing the remembered view.
                if (this.hasCanvasFrame) this.canvasView = 'preview';
                this.$refs.themeRail?.focus({ preventScroll: true });
            },
            closeThemeRail() {
                if (this.hasUnsavedThemeChanges() && !window.confirm(this.actionLabels.unsavedThemeWarning)) return;

                return Promise.resolve(this.$wire.$call('closeThemeRail'))
                    .then(() => this.toolbarButton(this.editorRoot?.querySelector('[data-layout-builder-action="theme"]'))?.focus());
            },
{{-- format-ignore-end --}}
