{{-- The editor in the page form: its unsaved work goes in the page's draft before the form saves, and it can fill the window. --}}
{{-- format-ignore-start --}}
            fullWindow: false,
            isPhone: false,
            pageShown: false,
            // The form's column keeps a panel under the column beside it, unless it is told.
            showPanelOverForm() {
                document.documentElement.classList.toggle('layout-builder-panel-over-form', Boolean(this.selectedPreviewAction()));
            },
            choosePageRow(node, containerKey, widgetIndex, isPageText, trigger) {
                if (isPageText) return this.showPageTextFields();

                this.selectNode(node, () => this.$wire.selectWidget(containerKey, widgetIndex));
                this.inspectorReturnFocus = trigger;
            },
            // These go to the server at once, so what is typed in the panel is asked about first, as everywhere else.
            changePageRow(change) {
                if (this.mayLeaveInspectorText()) return change();
            },
            joinPageForm() {
                if (!this.$wire.inPageForm) return;
                if (this.editorRoot.clbFullWindow) this.toggleFullWindow(true);

                this.pageFormListeners = new AbortController();
                const listen = (target, event, handler) => target.addEventListener(event, handler, { capture: true, signal: this.pageFormListeners.signal });

                listen(window, 'click', (event) => {
                    const button = event.target.closest?.('button, [role=menuitem]');

                    // Everything in the page's header that saves, publishes or dates it. The arrow of the menu only opens it.
                    if (!button || !this.isPageFormSave(button)) return;
                    this.keepThen(event, () => button.click());
                });
                listen(window, 'keydown', (event) => {
                    if (!(event.metaKey || event.ctrlKey) || event.key?.toLowerCase() !== 's') return;
                    this.keepThen(event, () => event.target.dispatchEvent(new KeyboardEvent('keydown', { key: event.key, code: event.code, keyCode: 83, metaKey: event.metaKey, ctrlKey: event.ctrlKey, bubbles: true, cancelable: true })));
                });
                listen(window, 'submit', (event) => {
                    if (!event.target.contains?.(this.editorRoot) || event.target.closest('.fi-modal')) return;
                    this.keepThen(event, () => event.target.requestSubmit());
                });
            },
            isPageFormSave(button) {
                if (this.editorRoot.contains(button) || button.closest('.fi-modal')) return false;

                // The date in the line above the form.
                if (button.closest('[data-page-saving-line]')) return (button.getAttribute('wire:click') ?? '').includes('schedulePage');

                return Boolean(button.closest('.fi-header-actions-ctn, [data-publish-menu]')) && !button.matches('[aria-haspopup]') && Boolean(button.getAttribute('wire:click') || button.getAttribute('x-on:click'));
            },
            async keepThen(event, goOn) {
                if (this.isKeptForForm || !this.hasUnsavedLayoutChanges()) return;

                event.preventDefault();
                event.stopImmediatePropagation();

                if (this.uploadsInInspector() || this.isKeeping) return;

                this.isKeeping = true;

                try {
                    if (!(await this.$wire.keepForPageForm())) return;
                } finally {
                    this.isKeeping = false;
                }

                // The form has to hear of the draft first: its own answer to that comes before the save.
                await new Promise((done) => window.setTimeout(done, 50));
                this.isKeptForForm = true;

                try {
                    goOn();
                } finally {
                    this.isKeptForForm = false;
                }
            },
            toggleFullWindow(open = !this.fullWindow) {
                const root = this.editorRoot;

                // The component starts again after some answers of the server; the root element stays and remembers.
                if (open && !root.clbFullWindow) root.clbFullWindow = { top: window.scrollY };

                const top = root.clbFullWindow?.top ?? 0;

                if (!open) delete root.clbFullWindow;

                this.fullWindow = open;
                // On the page itself: a class on the editor would go with the next answer of the server.
                document.documentElement.classList.toggle('layout-builder-full-window-open', open);
                // The page form stands where it stood, with the button in view.
                if (!open) this.$nextTick(() => window.scrollTo({ top, behavior: 'instant' }));
                if (!open) this.$nextTick(() => this.$root.querySelector('[data-layout-builder-action="full-screen"]')?.focus());
            },
            openInNewTab(event) {
                const action = this.selectedPreviewAction();
                const url = new URL(event.currentTarget.href);

                if (action?.containerKey) url.searchParams.set('container', action.containerKey);
                if (Number.isInteger(action?.widgetIndex)) url.searchParams.set('widget', action.widgetIndex);
                event.currentTarget.href = url.toString();
            },
            // The page's own text has its fields in this very form.
            showPageTextFields(clicked = '') {
                const form = this.$root.closest('form') ?? document;
                const plain = (value) => (value ?? '').replace(/\s+/g, ' ').trim();
                const words = plain(clicked).slice(0, 60);
                const fields = [...form.querySelectorAll('.fi-fo-field :is(input[type=text], textarea, [contenteditable=true])')]
                    .filter((field) => !this.$root.contains(field) && (field.id || field.closest('[wire\\:key]')?.getAttribute('wire:key') || '').includes('translations'));
                const field = (words && fields.find((item) => plain(item.value ?? item.textContent).includes(words))) || fields[0];

                if (!field) return;
                if (this.fullWindow) this.toggleFullWindow(false);

                for (let panel = field.closest('[role=tabpanel]'); panel; panel = panel.parentElement?.closest('[role=tabpanel]')) {
                    document.querySelector(`[role=tab][aria-controls="${CSS.escape(panel.id)}"]`)?.click();
                }

                window.setTimeout(() => { field.scrollIntoView({ block: 'center' }); field.focus({ preventScroll: true }); }, 200);
            },
{{-- format-ignore-end --}}
