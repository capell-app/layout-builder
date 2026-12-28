{{-- format-ignore-start --}}
{{-- The assistant's own component. It is not part of the editor's: that one starts again after a request, and the conversation must not. --}}
        window.capellEditorAssistant = (words = {}) => ({
            open: false,
            unread: false,
            draft: '',
            turns: [],
            // The turn that waits for an answer. Whatever comes back for another one is dropped.
            pending: null,
            // While words go in the draft or come back out of it.
            saving: false,
            nextKey: 1,
            pollAfter: 1500,
            slowAfter: 10000,
            destroy() {
                this.pending = null;
            },
            show() {
                this.open = true;
                this.unread = false;
                this.tell();
                this.$nextTick(() => {
                    this.$refs.question.focus({ preventScroll: true });
                    this.scrollToEnd();
                });
            },
            // Makes room for the panel of a widget. A question goes on, and the button shows a dot when the answer is there.
            hide() {
                this.open = false;
                this.tell();
            },
            close() {
                this.hide();
                document.querySelector('[data-layout-builder-action="assistant"]')?.focus();
            },
            tell() {
                window.dispatchEvent(new CustomEvent('capell-assistant-state', { detail: { open: this.open, unread: this.unread } }));
            },
            sendOnEnter(event) {
                // Shift makes a new line, and Enter also ends a word typed with an input method.
                if (event.shiftKey || event.isComposing) return;

                event.preventDefault();
                this.ask(this.draft);
            },
            async ask(question) {
                question = question.trim();

                if (question === '' || this.pending) return;

                const earlier = this.turns.filter((turn) => turn.answer).map((turn) => ({ question: turn.question, answer: this.said(turn) }));

                this.turns.push({ key: this.nextKey++, id: null, question, status: words.reading, answer: '', suggestions: [], changes: [], changeProblem: '', problem: '', copied: null });
                // Read back, so that a change to it is seen on the screen.
                const turn = this.turns[this.turns.length - 1];

                this.pending = turn.key;
                this.draft = '';
                this.scrollToEnd();

                const slow = window.setTimeout(() => {
                    if (this.pending === turn.key) turn.status = words.slow;
                }, this.slowAfter);

                try {
                    let reply = await this.$wire.$call('askAssistant', question, earlier);

                    turn.id = reply?.id ?? null;

                    // Stopped before the question had a number: now it can be taken back.
                    if (this.pending !== turn.key) {
                        if (turn.id) this.$wire.$call('stopAssistant', turn.id);

                        return;
                    }

                    if (turn.id && turn.status === words.reading) turn.status = words.writing;

                    while (turn.id && (reply.id || reply.waiting)) {
                        await new Promise((resolve) => window.setTimeout(resolve, this.pollAfter));

                        if (this.pending !== turn.key) return;

                        reply = await this.$wire.$call('readAssistantAnswer', turn.id);
                    }

                    if (this.pending !== turn.key) return;

                    this.finish(turn, reply ?? {});
                } catch (error) {
                    // The editor itself says what is wrong with the connection.
                    if (this.pending === turn.key) this.finish(turn, {});
                } finally {
                    window.clearTimeout(slow);
                }
            },
            finish(turn, reply) {
                this.pending = null;
                turn.status = '';
                turn.answer = reply.answer ?? '';
                turn.suggestions = reply.suggestions ?? [];
                turn.changes = (reply.changes ?? []).map((change) => ({ ...change, state: 'open', now: change.old }));
                turn.changeProblem = reply.leftOut ? words.leftOut : '';
                turn.problem = reply.answer ? '' : (reply.problem ?? words.noAnswer);
                this.unread = !this.open;
                this.tell();
                this.scrollToEnd();
            },
            // What the assistant said, with its suggestions, so that "make the second one shorter" can be answered.
            said(turn) {
                return [turn.answer, ...[...turn.suggestions, ...turn.changes].map((suggestion) => `${suggestion.label}: ${suggestion.text}`)].join('\n');
            },
            changesOf(turn, state) {
                return turn.changes.filter((change) => change.state === state);
            },
            keep(turn, changes) {
                return this.putInDraft(turn, changes, 'kept');
            },
            undo(turn, changes) {
                return this.putInDraft(turn, changes, 'open');
            },
            // The server answers with the words as they are now, for each one it changed.
            async putInDraft(turn, changes, state) {
                if (this.saving) return;

                const isKept = state === 'kept';
                const buttons = this.buttonsInFocus();

                this.saving = true;
                turn.changeProblem = '';

                try {
                    const reply = await this.$wire.$call('changeWordsInDraft', changes.map((change) => ({ mark: change.mark, old: change.now, text: isKept ? change.text : change.old })));

                    changes.forEach((change) => {
                        if (reply?.done?.[change.mark] === undefined) return;

                        change.now = reply.done[change.mark];
                        change.state = state;
                    });
                    turn.changeProblem = reply ? (reply.problem ?? '') : words.notChanged;
                } catch (error) {
                    turn.changeProblem = words.notChanged;
                } finally {
                    this.saving = false;
                    this.returnFocusTo(buttons);
                }
            },
            discard(change) {
                const buttons = this.buttonsInFocus();

                change.state = 'discarded';
                this.returnFocusTo(buttons);
            },
            buttonsInFocus() {
                return document.activeElement?.closest('.layout-builder-assistant-decide') ?? null;
            },
            // The button that was pressed goes, and the keyboard would start again at the top of the page.
            returnFocusTo(buttons) {
                if (!buttons) return;

                // What takes its place is shown a moment later.
                this.$nextTick(() => window.setTimeout(() => {
                    const focused = document.activeElement;

                    if (focused && focused !== document.body && !buttons.contains(focused)) return;

                    const next = [...buttons.querySelectorAll('button')].find((button) => button.offsetParent);

                    (next ?? this.$refs.talk).focus({ preventScroll: true });
                }));
            },
            stop() {
                const turn = this.turns.find((candidate) => candidate.key === this.pending);

                this.pending = null;

                if (!turn) return;

                turn.status = '';
                turn.problem = words.stopped;

                if (turn.id) this.$wire.$call('stopAssistant', turn.id);

                this.$refs.question.focus({ preventScroll: true });
            },
            tryAgain(turn) {
                if (this.pending) return;

                // When the connection broke, the server still has the question open and would refuse a second one.
                if (turn.id) this.$wire.$call('stopAssistant', turn.id);

                this.turns = this.turns.filter((candidate) => candidate.key !== turn.key);
                this.ask(turn.question);
            },
            startAgain() {
                this.turns = [];
                this.$refs.question.focus({ preventScroll: true });
            },
            async copy(turn, index) {
                try {
                    await navigator.clipboard.writeText(turn.suggestions[index].text);
                } catch (error) {
                    return;
                }

                turn.copied = index;
                window.setTimeout(() => {
                    if (turn.copied === index) turn.copied = null;
                }, 2000);
            },
            scrollToEnd() {
                this.$nextTick(() => {
                    this.$refs.talk.scrollTop = this.$refs.talk.scrollHeight;
                });
            },
        });
{{-- format-ignore-end --}}
