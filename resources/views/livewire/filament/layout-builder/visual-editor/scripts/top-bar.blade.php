{{-- format-ignore-start --}}
{{-- Top bar: canvas view, device width and preview refresh. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            // Labels give way one step at a time, and only when the toolbar's own width has no room for them: a wording or
            // a badge of any length is measured, where a fixed width would have to guess. The styles are under [data-compact].
            mountToolbar(toolbar) {
                const watcher = new MutationObserver(() => fit());
                const fit = () => {
                    this.fitToolbar(toolbar);
                    watcher.takeRecords();
                };

                // Livewire redraws the toolbar, and takes the step off it.
                watcher.observe(toolbar, { attributeFilter: ['data-compact'], characterData: true, childList: true, subtree: true });
                new ResizeObserver(() => window.requestAnimationFrame(fit)).observe(toolbar);
                document.fonts?.ready.then(fit);
                fit();
            },
            fitToolbar(toolbar) {
                if (!toolbar.clientWidth) return;

                // 0: all labels. 1: device icons. 2: icons for all but Save. 3: those icons on two rows.
                for (const step of ['0', '1', '2', '3']) {
                    toolbar.dataset.compact = step;

                    if (toolbar.scrollWidth <= toolbar.clientWidth) return;
                }
            },
            // The theme or the assistant stays open when the editor starts again.
            leaveRoomForOtherPanels() {
                if (this.$wire.themeRailOpen || document.querySelector?.('[data-capell-assistant="editor"]')?.dataset.open === 'true') this.selectedNode = null;
            },
            // One panel at a time on the right: the assistant takes the place of the panel of the chosen widget.
            toggleAssistant() {
                if (this.selectedNode) {
                    if (!this.mayLeaveInspectorText()) return;

                    this.selectedNode = null;
                    this.markSelectedPreviewNode();
                    this.markSelectedTreeNode();
                }

                window.dispatchEvent(new CustomEvent('capell-ai-assistant-toggle', { detail: { place: 'editor' } }));
            },
            // Full screen, Structure and Theme stand in the bar's closed menu, so the focus goes to the arrow instead.
            toolbarButton(button = null) {
                return button?.offsetParent
                    ? button
                    : (document.querySelector('.layout-builder-fullscreen-bar [data-publish-menu]') ?? button);
            },
            // The bar stands outside the part that Admin's page lock makes read-only, so what changes something follows it here.
            followPageLock(part) {
                const scope = this.editorRoot.closest('[data-layout-builder-lock-scope]');

                if (!scope) return;

                const follow = () => part.toggleAttribute('inert', scope.hasAttribute('data-capell-content-lock-read-only'));
                const watcher = new MutationObserver(follow);

                watcher.observe(scope, { attributeFilter: ['data-capell-content-lock-read-only'] });
                // Livewire takes off what its own HTML does not have.
                watcher.observe(part, { attributeFilter: ['inert'] });
                follow();
            },
            // What is known about a save under way stands on the root element, as a request that draws the editor again starts
            // this component again.
            savePress() {
                this.editorRoot.clbSave ??= { again: null };

                return this.editorRoot.clbSave;
            },
            // A press answers at once, also while an earlier request is still under way. One more press during a save, after
            // typing on, is kept and done once the save is there: without that, the words after the first press are not saved.
            showSavePress(event) {
                const button = event.target.closest('button');

                if (!button || button.dataset.layoutBuilderAction) return;

                if (event.currentTarget.dataset.pressed) {
                    event.preventDefault();
                    event.stopPropagation();
                    this.savePress().again = button.textContent.trim();

                    return;
                }

                event.currentTarget.dataset.pressed = 'true';
                // The menu closes on a press, so the main button shows it.
                event.currentTarget.querySelector('.fi-btn').setAttribute('aria-busy', 'true');
            },
            // The same as a press of the button. The server knows which, and what is typed goes along with the request.
            saveFromKeyboard() {
                const buttons = document.querySelector('[data-layout-builder-surface="fullscreen-publish"]');

                if (!buttons || this.uploadsInInspector() || document.querySelector('.fi-modal-open')) return;

                if (buttons.dataset.pressed) {
                    this.savePress().again = 'keyboard';

                    return;
                }

                buttons.dataset.pressed = 'true';
                buttons.querySelector('.fi-btn')?.setAttribute('aria-busy', 'true');
                this.editorWire().savePageByShortcut();
            },
            // The answer to a press is there. It can be a question, and then the kept press waits for nothing any more.
            followSavePresses() {
                if (!window.Livewire?.hook) return;

                const id = this.editorWire().$id;

                this.removeSavePressHook = window.Livewire.hook('commit', ({ component, commit, succeed }) => {
                    const calls = (commit?.calls ?? []).map((call) => call.method);

                    if (component.id !== id || !calls.some((method) => ['mountAction', 'savePageByShortcut'].includes(method))) return;

                    succeed(() => window.setTimeout(() => this.endSavePress(true), 50));
                });
            },
            endSavePress(isAnswered = false) {
                const buttons = document.querySelector('[data-layout-builder-surface="fullscreen-publish"]');
                const press = this.savePress();
                const again = press.again;

                press.again = null;
                delete buttons?.dataset.pressed;
                buttons?.querySelector('[aria-busy]')?.removeAttribute('aria-busy');

                if (!buttons || !again || !isAnswered || document.querySelector('.fi-modal-open')) return;

                if (again === 'keyboard') {
                    this.saveFromKeyboard();
                } else {
                    [...buttons.querySelectorAll('button')].find((button) => button.textContent.trim() === again)?.click();
                }
            },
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
            // A phone shows the page as a phone does: a computer's page would be too small there to read or to tap. The size
            // somebody chose stands on the root element, because a request can start this component again.
            readBreakpoint() {
                return this.editorRoot?.clbBreakpoint ?? (this.isPhoneScreen() ? 'mobile' : this.activeBreakpoint);
            },
            isPhoneScreen() {
                return Boolean(window.matchMedia?.('(max-width: 767.98px)').matches);
            },
            setActiveBreakpointPreview(breakpoint) {
                this.activeBreakpoint = breakpoint || 'desktop';
                if (this.editorRoot) this.editorRoot.clbBreakpoint = this.activeBreakpoint;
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
