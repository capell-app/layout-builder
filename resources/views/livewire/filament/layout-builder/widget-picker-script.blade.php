{{-- format-ignore-start --}}
{{-- The Add widget window in the browser: searching, choosing with the arrow keys, and adding. Used by widget-picker.blade.php. --}}
@script
    <script data-navigate-once>
        window.capellWidgetPicker = (config = {}) => ({
            query: '',
            found: 0,
            chosen: null,
            picture: null,
            pictures: {},
            announcement: '',
            adding: false,
            init() {
                this.found = this.shown().length;
                this.choose(this.shown()[0]);
                this.$nextTick(() => this.$refs.search.focus());
            },
            options() {
                return Array.from(this.$refs.list.querySelectorAll('[role="option"]'));
            },
            shown() {
                return this.options().filter((option) => !option.hidden);
            },
            plain(text) {
                return String(text || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
            },
            words(text) {
                return this.plain(text).split(/[^\p{L}\p{N}\p{M}]+/u).filter(Boolean);
            },
            // Every word typed has to be found, in any order, so "photo sli" and "sli photo" find the same. Letters inside
            // a word count too: German writes "Landkarte" as one word, and some languages put no room between words.
            filter() {
                const typed = this.plain(this.query).trim();
                const words = this.words(typed);
                // Signs alone, such as "&", are looked for as they were typed.
                const wanted = words.length > 0 ? words : [typed];
                const begins = (option) => {
                    const text = this.words(option.dataset.search);

                    return words.length > 0 && words.every((word) => text.some((other) => other.startsWith(word)));
                };

                this.options().forEach((option) => {
                    // Until something is typed, a widget of a sample's page stays out of the list.
                    if (typed === '') {
                        option.hidden = option.dataset.sample !== undefined;

                        return;
                    }

                    const text = this.plain(option.dataset.search);

                    option.hidden = !wanted.every((word) => text.includes(word));
                });
                this.$refs.list.querySelectorAll('[data-widget-group]').forEach((group) => {
                    group.hidden = !group.querySelector('[role="option"]:not([hidden])');
                });

                const shown = this.shown();

                this.found = shown.length;
                this.announcement = typed === '' ? '' : (this.found === 1 ? config.foundOne : config.foundMany).replace(':count', this.found);
                // A widget that is called what was typed comes first, then one in which every typed word begins a word.
                this.choose(shown.find((option) => typed !== '' && this.plain(option.dataset.search).startsWith(typed)) ?? shown.find(begins) ?? shown[0]);
            },
            showAll() {
                this.query = '';
                this.filter();
                this.$refs.search.focus();
            },
            choose(option) {
                this.options().forEach((other) => other.setAttribute('aria-selected', other === option ? 'true' : 'false'));

                if (!option) {
                    this.chosen = null;
                    this.$refs.search.removeAttribute('aria-activedescendant');

                    return;
                }

                this.$refs.search.setAttribute('aria-activedescendant', option.id);
                option.scrollIntoView({ block: 'nearest' });
                this.chosen = {
                    id: Number(option.dataset.widget),
                    name: option.querySelector('b').textContent.trim(),
                    description: option.querySelector('b + span').textContent.trim(),
                    next: option.querySelector('[data-widget-next]')?.dataset.widgetNext ?? '',
                    icon: option.querySelector('.capell-widget-picker-icon').innerHTML,
                };
                this.showPicture(this.chosen.id);
            },
            // Asked for once, a moment after the choice settles, and not on a phone, where there is no room for it.
            showPicture(id) {
                window.clearTimeout(this.pictureTimer);
                this.picture = this.pictures[id] ?? null;

                if (id in this.pictures) return;

                this.pictureTimer = window.setTimeout(async () => {
                    if (this.$root.querySelector('.capell-widget-picker-preview')?.offsetParent == null) return;

                    this.pictures[id] = await this.$wire.picture(id);
                    if (this.chosen?.id === id) this.picture = this.pictures[id];
                }, 120);
            },
            onKey(event) {
                if (event.isComposing || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;

                // While there are words in the search, left and right move the cursor in them.
                if (this.query !== '' && ['ArrowLeft', 'ArrowRight'].includes(event.key)) return;

                const shown = this.shown();
                const current = shown.findIndex((option) => option.getAttribute('aria-selected') === 'true');

                if (event.key === 'Enter' && event.target === this.$refs.search) {
                    event.preventDefault();
                    if (shown[current]) this.add(shown[current]);
                } else if (event.key.startsWith('Arrow') && shown.length > 0) {
                    event.preventDefault();
                    this.choose(this.next(shown, current, event.key) ?? shown[current]);
                }
            },
            next(shown, current, key) {
                const step = key === 'ArrowDown' || key === 'ArrowRight' ? 1 : -1;

                if (key === 'ArrowLeft' || key === 'ArrowRight') return shown[current + step];

                // The nearest one in the row above or below, also across the headings.
                const from = shown[current].getBoundingClientRect();
                const distance = (option) => {
                    const to = option.getBoundingClientRect();
                    const rows = (to.top - from.top) * step;

                    return rows > 5 ? rows * 4 + Math.abs(to.left - from.left) : Infinity;
                };

                return shown.map((option) => [distance(option), option]).filter(([far]) => far < Infinity).sort((a, b) => a[0] - b[0])[0]?.[1];
            },
            async add(option) {
                if (this.adding) return;

                this.choose(option);

                // The editor opens the new widget in its panel, so it may ask first about words typed there.
                if (!window.dispatchEvent(new CustomEvent('capell-widget-picked', { cancelable: true }))) return;

                this.adding = true;

                try {
                    await this.$wire.$parent.callMountedAction({ widget: Number(option.dataset.widget) });
                } finally {
                    this.adding = false;
                }
            },
        });
    </script>
@endscript
{{-- format-ignore-end --}}
