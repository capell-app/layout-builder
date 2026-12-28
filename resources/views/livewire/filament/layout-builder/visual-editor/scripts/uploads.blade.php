{{-- format-ignore-start --}}
{{-- Files on their way from the panel's forms. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            // A save draws the forms again, and that ends an upload that is still under way. So Save waits for it.
            inspectorUploading: false,
            inspectorUploadFailed: false,
            // The one button stands outside both forms, and Filament tells an upload to its form alone, without bubbling.
            // What is known stays on the root element, as this component starts again with each request.
            followInspectorUploads() {
                const root = this.editorRoot;
                const uploads = (root.clbInspectorUploads ??= { forms: [], followed: new WeakSet(), stored: new WeakMap(), failedFor: null, unanswered: 0 });
                const { signal } = (this.inspectorUploadListeners = new AbortController());
                const chosen = ({ target }) => this.keepStoredFile(target);

                root.addEventListener('form-processing-started', ({ target: form }) => {
                    if (!form.id?.startsWith('layout-builder-inspector-')) return;

                    uploads.forms.push(form);

                    // Asked of the form itself, which may have left the page by the time the upload ends.
                    if (!uploads.followed.has(form)) {
                        uploads.followed.add(form);
                        form.addEventListener('form-processing-finished', () => this.endInspectorUpload(form));
                    }

                    this.tellInspectorUploads();
                }, { capture: true, signal });
                root.addEventListener('change', chosen, { capture: true, signal });
                root.addEventListener('drop', chosen, { capture: true, signal });
                // A pasted file reaches a box without either of those, and the paste may be made anywhere on the page.
                document.addEventListener('paste', (event) => {
                    if (!event.clipboardData?.files?.length) return;

                    root.querySelectorAll('[data-layout-builder-surface="inspector"] .filepond--root').forEach((file) => {
                        // A box that is sending a file has let go of its stored one already.
                        if (!this.isSendingFile(window.Alpine.$data(file))) this.keepStoredFile(file);
                    });
                }, { capture: true, signal });
                // The admin stops an upload that has made no progress for a minute. The line may be dead, and no other sign comes.
                root.addEventListener('capell-upload-given-up', ({ target: form }) => {
                    if (!form.id?.startsWith('layout-builder-inspector-')) return;

                    uploads.failedFor = this.editorWire().inspectorWidgetId;
                    uploads.forms = uploads.forms.filter((other) => other !== form);
                    this.tellInspectorUploads();
                }, { signal });

                // The editor's requests that have no answer yet: one of them may be taking a stored file out of its form.
                const stopCounting = window.Livewire?.hook?.('commit', ({ component, respond, succeed, fail }) => {
                    if (component?.id !== this.editorWire().$id) return;

                    let isAnswered = false;
                    const answered = () => {
                        if (isAnswered) return;

                        isAnswered = true;
                        uploads.unanswered = Math.max(0, uploads.unanswered - 1);
                    };

                    uploads.unanswered += 1;
                    // Whichever comes first: an answer that draws nothing is only told as finished.
                    respond?.(answered);
                    succeed?.(answered);
                    fail?.(answered);
                });

                if (typeof stopCounting === 'function') signal.addEventListener('abort', stopCounting);

                this.readInspectorUploads();
            },
            endInspectorUpload(form) {
                const forms = this.editorRoot.clbInspectorUploads.forms;
                const position = forms.indexOf(form);

                if (position !== -1) forms.splice(position, 1);
                this.tellInspectorUploads();
            },
            // 3 and 9 are FilePond's numbers for a file that is being sent, and for one that waits for its turn.
            isSendingFile(box) {
                return Boolean(box?.pond?.getFiles?.().some(({ status }) => [3, 9].includes(status)));
            },
            // Choosing another file takes the stored one out of the form first. If the new one does not arrive, or is
            // refused for its kind or size, a save would then remove the picture that was there: so it is put back.
            keepStoredFile(target) {
                const file = target.closest?.('[data-layout-builder-surface="inspector"] .filepond--root');
                const box = file ? window.Alpine.$data(file) : null;

                if (!box?.pond) return;

                const uploads = this.editorRoot.clbInspectorUploads;
                const holdsFile = () => Object.keys(box.state ?? {}).length > 0;
                const isFollowed = uploads.stored.has(file);

                // A box that is sending a file has let go of its stored one already. What was remembered when that file
                // was chosen stays, so that it comes back when neither file arrives.
                if (!isFollowed || holdsFile() || !this.isSendingFile(box)) uploads.stored.set(file, holdsFile() ? JSON.parse(JSON.stringify(box.state)) : null);
                uploads.failedFor = null;
                this.tellInspectorUploads();

                if (isFollowed) return;

                let isPutBack = false;

                // "Try again" sends the same file once more, and it takes the place of the one that was put back.
                box.pond.on('processfilestart', () => {
                    if (isPutBack) box.state = {};

                    isPutBack = false;
                    uploads.failedFor = null;
                    this.tellInspectorUploads();
                });
                // A file that does not arrive and an upload that is stopped half-way both leave the form without the stored file.
                const keep = () => {
                    const form = file.closest('form');
                    // A box for several files keeps its stored ones when another is added.
                    const stored = box.pond.allowMultiple ? null : uploads.stored.get(file);
                    // The request that takes the stored file out may still be under way. Save waits for its answer: two
                    // seconds for it to start, then for as long as a request of the editor has none, and half a minute at most.
                    const putBack = (attempt = 0, quiet = 0) => {
                        // Another file was chosen meanwhile, and the stored one has to make room for it.
                        const isReplaced = attempt > 0 && this.isSendingFile(box);

                        if (stored && !isReplaced && holdsFile() && (attempt < 40 || (quiet < 5 && attempt < 600))) {
                            window.setTimeout(() => putBack(attempt + 1, uploads.unanswered > 0 ? 0 : quiet + 1), 50);

                            return;
                        }

                        if (stored && !isReplaced) {
                            // Still no answer, and Save is free again: so that request must not take the file out any
                            // more. The admin's script for uploads knows it, and ends it.
                            if (holdsFile()) document.dispatchEvent(new CustomEvent('capell-keep-stored-files', { detail: { files: stored } }));
                            else box.state = stored;

                            isPutBack = true;
                        }

                        // Half a minute without an answer: the count is taken to be wrong, so the next wait is short again.
                        if (attempt >= 600) uploads.unanswered = 0;

                        this.endInspectorUpload(form);
                    };

                    uploads.forms.push(form);
                    this.tellInspectorUploads();
                    putBack();
                };

                box.pond.on('error', () => {
                    uploads.failedFor = this.editorWire().inspectorWidgetId;
                    keep();
                });
                box.pond.on('processfileabort', keep);
            },
            tellInspectorUploads() {
                (window.Alpine?.$data?.(this.editorRoot) ?? this).readInspectorUploads();
            },
            readInspectorUploads() {
                const uploads = this.editorRoot?.clbInspectorUploads;
                const shown = this.editorWire().inspectorWidgetId ?? null;

                // The notice is about the form in front. Once another widget is shown, that form is gone and so is its file.
                if (uploads && uploads.failedFor !== null && uploads.failedFor !== shown) uploads.failedFor = null;

                this.inspectorUploading = this.uploadsInInspector();
                this.inspectorUploadFailed = (uploads?.failedFor ?? null) !== null;
            },
            uploadsInInspector(forms = ['Words', 'Widget']) {
                const ids = { Words: 'layout-builder-inspector-words', Widget: 'layout-builder-inspector-fields' };

                return (this.editorRoot?.clbInspectorUploads?.forms ?? []).some((form) => forms.some((name) => ids[name] === form.id));
            },
            // A save draws the forms again without the file that failed, so there is nothing left to say about it.
            forgetFailedInspectorUpload() {
                if (this.editorRoot?.clbInspectorUploads) this.editorRoot.clbInspectorUploads.failedFor = null;

                this.readInspectorUploads();
            },
            // The person chose to let them go.
            forgetInspectorUploads() {
                if (this.editorRoot?.clbInspectorUploads) this.editorRoot.clbInspectorUploads.forms = [];

                this.readInspectorUploads();
            },
{{-- format-ignore-end --}}
