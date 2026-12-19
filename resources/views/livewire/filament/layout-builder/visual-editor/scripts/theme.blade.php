{{-- format-ignore-start --}}
{{-- Theme rail: the rail's unsaved colours shown on the canvas frame. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            applyThemePreview() {
                const doc = this.canvasFrameDocument();

                if (!doc?.head) return;

                const css = this.previewPayloadElement('themePreviewPayload')?.dataset?.themePreviewCss || '';
                let style = doc.getElementById('clb-theme-preview');

                if (!css) {
                    style?.remove();

                    return;
                }

                if (!style) {
                    const pageTokens = doc.querySelector('[data-capell-theme-tokens]');

                    style = doc.createElement('style');
                    style.id = 'clb-theme-preview';

                    // Next to the page's own tokens, so whatever the theme sets after them still wins.
                    if (pageTokens) {
                        pageTokens.after(style);
                    } else {
                        doc.head.appendChild(style);
                    }
                }

                style.textContent = css;
            },
            hasUnsavedThemeChanges() {
                return this.previewPayloadElement('themePreviewPayload')?.dataset?.themeModified === 'true';
            },
            showThemeRail() {
                // Colours only show on the themed page, so the rail opens it without changing the remembered view.
                if (this.hasCanvasFrame) this.canvasView = 'preview';
                this.$refs.themeRail?.focus({ preventScroll: true });
            },
            closeThemeRail() {
                if (this.hasUnsavedThemeChanges() && !window.confirm(this.actionLabels.unsavedThemeWarning)) return;

                return Promise.resolve(this.$wire.$call('closeThemeRail'))
                    .then(() => this.editorRoot?.querySelector('[data-layout-builder-action="theme"]')?.focus());
            },
{{-- format-ignore-end --}}
