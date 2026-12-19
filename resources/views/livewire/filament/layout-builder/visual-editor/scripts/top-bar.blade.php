{{-- format-ignore-start --}}
{{-- Top bar: canvas view, device width and preview refresh. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            readCanvasView() {
                try {
                    const stored = window.localStorage?.getItem(this.canvasViewStorageKey);

                    if (stored === 'preview' || stored === 'rows') return stored;
                } catch (error) {
                    // Storage can be unavailable; fall through to the default.
                }

                return this.hasCanvasFrame ? 'preview' : 'rows';
            },
            setCanvasView(view) {
                this.canvasView = view === 'preview' ? 'preview' : 'rows';

                try {
                    window.localStorage?.setItem(this.canvasViewStorageKey, this.canvasView);
                } catch (error) {
                    // Storage can be unavailable in private windows; the choice then lasts for this visit only.
                }

                if (this.$refs.previewHost) {
                    this.$refs.previewHost.dataset.canvasView = this.canvasView;
                }
            },
            toggleCanvasView() {
                this.setCanvasView(this.canvasView === 'preview' ? 'rows' : 'preview');
            },
            setActiveBreakpointPreview(breakpoint) {
                this.activeBreakpoint = breakpoint || 'desktop';
                this.applyPreviewBreakpoint();
                this.fitCanvasFrame();
            },
            applyPreviewBreakpoint() {
                const maxWidth = this.activeBreakpointMaxCanvasWidth();
                const minWidth = this.activeBreakpointMinCanvasWidth();
                const canvas = this.$refs.previewCanvas;
                const host = this.$refs.previewHost;

                canvas?.style.setProperty('--layout-builder-preview-max-width', maxWidth);
                canvas?.style.setProperty('--layout-builder-preview-min-width', minWidth);

                if (!host) return;

                host.dataset.activeBreakpoint = this.activeBreakpoint;
                host.style.maxWidth = maxWidth;
                host.style.minWidth = minWidth;
            },
            activeBreakpointMaxCanvasWidth() {
                return this.breakpointWidths[this.activeBreakpoint] || '100%';
            },
            activeBreakpointMinCanvasWidth() {
                return '0';
            },
            shouldStackContainersForActiveBreakpoint() {
                return this.activeBreakpoint !== 'desktop';
            },
            refreshPreview(trigger = null) {
                this.previewStatus = 'refreshing';
                this.markPreviewActionLoading(trigger, true);

                return Promise.resolve(this.$wire.$call('refreshVisualPreview'))
                    .then(() => this.afterLivewirePreviewMutation())
                    .then(() => {
                        this.previewStatus = this.$wire.visualPreviewStatus || 'current';
                    })
                    .catch((error) => {
                        this.previewStatus = 'error';
                        throw error;
                    })
                    .finally(() => this.markPreviewActionLoading(trigger, false));
            },
{{-- format-ignore-end --}}
