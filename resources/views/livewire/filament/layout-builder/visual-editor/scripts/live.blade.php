{{-- format-ignore-start --}}
{{-- Live drawing: the page in the canvas follows what is typed in the panel, before it is saved. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            // One request at a time: what is typed while one is under way goes with the next. A request that draws the
            // editor again starts this component again, so what is known about the page is kept on the root element.
            liveDrawing() {
                const root = this.editorRoot;

                root.clbLive ??= { busy: false, again: false, timer: null, since: 0, revision: null, state: null, parts: [], source: null, places: new Map() };

                return root.clbLive;
            },
            // Runs each time a field of the panel changes. A form that was filled, saved or closed counts as nothing typed.
            followInspector() {
                const wire = this.$wire;
                const state = JSON.stringify([wire.inspectorWordsData ?? null, wire.inspectorWidgetData ?? null]);
                const revision = [wire.inspectorWidgetId, wire.inspectorWordsRevision, wire.inspectorWidgetRevision].join('|');
                const live = this.liveDrawing();
                const filled = live.revision !== revision;

                if (!filled && live.state === state) return;

                live.revision = revision;
                live.state = state;

                if (!filled) {
                    this.drawInspectorSoon();
                } else {
                    live.places.clear();
                    // Closed, or let go: the page goes back to what is stored.
                    if (live.parts.length) this.drawInspectorSoon(0);
                }
            },
            // A new page in the frame may be older than what is typed.
            followCanvasLoad() {
                const live = this.liveDrawing();

                live.places.clear();

                if (this.hasUnsavedInspectorText()) this.drawInspectorSoon(0);
                else live.parts = [];
            },
            // A short pause while typing, but somebody who types on sees the page follow, unless each letter is written
            // there already. A choice, a switch or a row is one change, so it does not wait.
            drawInspectorSoon(pause = this.typesInPanel() ? 150 : 20) {
                const live = this.liveDrawing();
                const now = Date.now();
                const root = this.editorRoot;

                live.since ||= now;
                window.clearTimeout(live.timer);

                const wait = pause === 0 ? 0 : (this.typingShowsAtOnce() ? 400 : Math.min(pause, Math.max(0, live.since + 400 - now)));

                live.timer = window.setTimeout(() => (window.Alpine?.$data?.(root) ?? this).drawInspectorNow(), wait);
            },
            async drawInspectorNow() {
                const live = this.liveDrawing();
                const frame = this.$refs?.canvasFrame;

                if (live.busy) {
                    live.again = true;

                    return;
                }

                live.since = 0;

                // Loading: the page asks again once it is there.
                if (!frame?.dataset.url || frame.inert || !this.canvasFrameDocument()?.getElementById('clb-canvas-overlay')) return;

                live.busy = true;
                live.again = false;

                const revision = live.revision;
                const sent = this.panelTextFields().map((field) => ({ field, value: field.value.trim() }));

                try {
                    const words = this.hasUnsavedInspectorText(['Words']);
                    const settings = this.hasUnsavedInspectorText(['Widget']);
                    const isOpen = (this.editorWire().inspectorWidgetId ?? null) !== null;
                    const answer = isOpen ? await this.editorWire().drawInspector(words, settings) : null;

                    if (isOpen && !answer) return;

                    const parts = [...new Set([...live.parts, ...(answer?.widgets ?? [])])];
                    const url = frame.dataset.url;
                    const response = await window.fetch(url, { cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'text/html' } });

                    if (!response.ok) return;

                    const page = new window.DOMParser().parseFromString(await response.text(), 'text/html');

                    // A panel that was closed, saved or changed over since, or a frame that is loading, makes this answer an old one.
                    if (live.revision !== revision || frame.dataset.url !== url || frame.inert) {
                        live.again = live.again || live.revision !== revision;

                        return;
                    }

                    live.parts = words || settings ? parts : [];

                    if (!this.changeCanvasParts(page, parts, sent)) this.reloadCanvasFrame();
                } catch (error) {
                    // The page keeps its last drawing. A failed request has said so by itself.
                    console.warn(error);
                } finally {
                    live.busy = false;
                    if (live.again) this.drawInspectorSoon(0);
                }
            },
            // The page as the server sent it, before its scripts changed it, tells a changed word from a changed script.
            async rememberCanvasSource() {
                const live = this.liveDrawing();
                const url = this.$refs?.canvasFrame?.dataset.url;

                if (!url || live.busy || live.parts.length || live.source?.url === url || live.asked === url) return;

                live.asked = url;

                try {
                    const response = await window.fetch(url, { cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'text/html' } });
                    const html = response.ok ? await response.text() : null;

                    if (html && !live.busy && !live.parts.length && this.$refs.canvasFrame.dataset.url === url) {
                        live.source = { url, page: new window.DOMParser().parseFromString(html, 'text/html') };
                    }
                } catch (error) {
                    // Without it the first drawing replaces the widget as a whole.
                }
            },
            // False when a part cannot be changed by itself: it came or went, or needs a script this page has not loaded.
            changeCanvasParts(page, parts, sent) {
                const doc = this.canvasFrameDocument();
                const live = this.liveDrawing();
                const url = this.$refs.canvasFrame.dataset.url;
                const before = live.source?.url === url ? live.source.page : null;
                const pairs = parts.map((id) => ({ shown: doc.getElementById(id), next: page.getElementById(id), was: before?.getElementById(id) ?? null }))
                    .filter(({ shown, next }) => shown || next);

                if (pairs.some(({ shown, next }) => !shown || !next) || this.needsAnotherCanvasScript(doc, page)) return false;

                // Somebody is typing a heading on the page itself: their letters are not drawn over.
                if (pairs.some(({ shown }) => shown.querySelector('[data-clb-preview-heading][contenteditable]'))) return true;

                // Spacing, colours and motion stand on the wrapper outside the part, where a script has read them.
                const look = (part) => {
                    const wrapper = part.parentElement?.closest('[data-capell-widget-runtime]');

                    return wrapper ? JSON.stringify(['class', 'style', 'data-capell-widget-settings'].map((name) => wrapper.getAttribute(name))) : null;
                };

                if (pairs.some(({ shown, next, was }) => look(was ?? shown) !== look(next))) {
                    live.source = { url, page };

                    return false;
                }

                this.takeTypedLettersBack();
                this.addCanvasStyles(doc, page);

                const win = doc.defaultView;
                const scroll = win.scrollY;
                const written = [];
                const replaced = [];

                pairs.forEach(({ shown, next, was }) => {
                    const changes = was ? this.canvasPartChanges(shown, was, next) : null;

                    if (changes) {
                        changes.forEach((change) => change());
                        written.push(...changes.flatMap((change) => (change.text ? [change.text] : [])));

                        return;
                    }

                    // The part itself stays, with its outline, its focus and its name for a screen reader.
                    shown.replaceChildren(...Array.from(doc.importNode(next, true).childNodes));
                    replaced.push(shown);
                });

                replaced.forEach((part) => this.startCanvasPart(part, page));
                live.source = { url, page };
                this.keepTypingPlaces(sent, written);

                if (win.scrollY !== scroll) win.scrollTo(0, scroll);
                this.drawCanvasFrameOverlay();

                return true;
            },
            // What to do to the shown part so that it says the next thing, or null when it has to be built again: rows came
            // or went, or a script has changed the place since.
            canvasPartChanges(shown, was, next) {
                if (was.isEqualNode(next)) return [];
                if (was.nodeType !== next.nodeType || was.nodeName !== next.nodeName || shown.nodeType !== was.nodeType) return null;

                if (was.nodeType !== 1) {
                    if (shown.data !== was.data) return null;

                    const change = () => { shown.data = next.data; };

                    change.text = was.nodeType === 3 ? { node: shown, from: was.data.trim(), to: next.data.trim() } : null;

                    return [change];
                }

                if (shown.nodeName !== was.nodeName || was.nodeName === 'SCRIPT') return null;
                if (was.childNodes.length !== next.childNodes.length || shown.childNodes.length !== was.childNodes.length) return null;

                const changes = [];
                const names = new Set([...was.getAttributeNames(), ...next.getAttributeNames()]);

                for (const name of names) {
                    const value = next.getAttribute(name);

                    if (was.getAttribute(name) === value) continue;
                    // A script reads these when it starts.
                    if (/^(data-|x-|wire:|@|:|on)/.test(name) || shown.getAttribute(name) !== was.getAttribute(name)) return null;

                    changes.push(() => (value === null ? shown.removeAttribute(name) : shown.setAttribute(name, value)));
                }

                for (let index = 0; index < was.childNodes.length; index += 1) {
                    const inner = this.canvasPartChanges(shown.childNodes[index], was.childNodes[index], next.childNodes[index]);

                    if (!inner) return null;

                    changes.push(...inner);
                }

                return changes;
            },
            // Carousels, counters and the like look for themselves again after a visit; those that run already are left alone.
            startCanvasPart(part, page) {
                const doc = part.ownerDocument;
                const win = doc.defaultView;
                const mark = (from) => Array.from(from.querySelectorAll('script[nonce]')).find((script) => !script.closest('.layout-widget'))?.nonce || '';
                const marked = mark(page);

                part.querySelectorAll('script').forEach((script) => {
                    const again = doc.createElement('script');

                    script.getAttributeNames().forEach((name) => again.setAttribute(name, script.getAttribute(name)));
                    // Only a script the server marked in its answer is given this page's mark, never one that came in with content.
                    again.nonce = marked !== '' && script.nonce === marked ? mark(doc) : '';
                    again.textContent = script.textContent;
                    script.replaceWith(again);
                });
                part.dispatchEvent(new win.CustomEvent('capell:content-ready', { bubbles: true }));
                doc.dispatchEvent(new win.CustomEvent('livewire:navigated'));
            },
            needsAnotherCanvasScript(doc, page) {
                const loaded = new Set(Array.from(doc.querySelectorAll('script[src]')).map((script) => script.getAttribute('src')));

                return Array.from(page.querySelectorAll('script[src]')).some((script) => !loaded.has(script.getAttribute('src')));
            },
            addCanvasStyles(doc, page) {
                const key = (style) => style.getAttribute('href') || style.textContent;
                const shown = new Set(Array.from(doc.querySelectorAll('link[rel="stylesheet"], style')).map(key));
                const wanted = Array.from(page.head.querySelectorAll('link[rel="stylesheet"], style'));

                // The look of a choice that was taken back goes with it.
                doc.head.querySelectorAll('[data-clb-live-style]').forEach((style) => {
                    if (!wanted.some((other) => key(other) === key(style))) style.remove();
                });
                wanted.filter((style) => !shown.has(key(style))).forEach((style) => {
                    doc.head.appendChild(doc.importNode(style, true)).dataset.clbLiveStyle = '';
                });
            },
            reloadCanvasFrame() {
                const frame = this.$refs.canvasFrame;
                const live = this.liveDrawing();

                // Once for each thing typed. A page whose scripts take a part away would load for ever.
                if (live.reloaded === live.state) return;

                live.reloaded = live.state;

                this.canvasFrameScroll = frame.contentWindow?.scrollY || 0;
                frame.inert = true;
                this.watchCanvasFrame(frame);
                frame.contentWindow.location.reload();
            },
            panelTextFields() {
                return Array.from(this.editorRoot?.querySelectorAll?.(
                    '[data-layout-builder-surface="inspector"] form :is(input:not([type]), input[type="text"], textarea)',
                ) ?? []);
            },
            // The server has shown which words on the page came from which field: they said what the field held before,
            // and now say what it held when it was sent. Letters typed there are written at once from then on.
            keepTypingPlaces(sent, written) {
                const { places } = this.liveDrawing();

                sent.forEach(({ field, value }) => {
                    const known = places.get(field);

                    // Refused, or drawn in another way: the place is not certain any more.
                    if (known && known.nodes.some((node) => !node.isConnected || node.data.trim() !== value)) places.delete(field);

                    const nodes = value === '' ? [] : written.filter(({ from, to }) => from !== '' && to === value).map(({ node }) => node);
                    const isTheOnlyOne = sent.filter((other) => other.value === value).length === 1;

                    if (nodes.length && isTheOnlyOne) places.set(field, { nodes, drawn: value });
                    else if (places.has(field)) places.get(field).drawn = value;

                    if (places.has(field) && field.value.trim() !== value) this.writeTypedLetters(field);
                });
            },
            writeTypedLetters(field) {
                const live = this.liveDrawing();
                const place = live.places.get(field);
                const words = field.value?.trim() ?? '';

                if (!place) return;

                if (place.nodes.some((node) => !node.isConnected || node.data.trim() !== (place.shown ?? place.drawn))) {
                    live.places.delete(field);

                    return;
                }

                // An emptied box keeps the last words until the server has said what an empty one looks like.
                if (words === '') return;

                place.nodes.forEach((node) => { node.data = node.data.replace(node.data.trim(), () => words); });
                place.shown = words;
            },
            // The next drawing is compared with the last one, not with letters that ran ahead of it.
            takeTypedLettersBack() {
                this.liveDrawing().places.forEach((place) => {
                    if (place.shown === undefined) return;

                    place.nodes.forEach((node) => {
                        if (node.data.trim() === place.shown) node.data = node.data.replace(place.shown, () => place.drawn);
                    });
                    place.shown = undefined;
                });
            },
            typesInPanel() {
                return Boolean(globalThis.document?.activeElement?.matches?.('textarea, [contenteditable="true"], input:not([type="checkbox"], [type="radio"], [type="file"], [type="button"])'));
            },
            typingShowsAtOnce() {
                const field = globalThis.document?.activeElement;

                return Boolean(field && this.liveDrawing().places.has(field) && field.value.trim() !== '');
            },
{{-- format-ignore-end --}}
