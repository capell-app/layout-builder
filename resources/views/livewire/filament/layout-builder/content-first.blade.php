@php
    use Illuminate\Support\Js;
    use Illuminate\Support\Str;

    $inventory = $this->contentInventory;
@endphp

{{-- format-ignore-start --}}
@script
    <script data-navigate-once>
        window.layoutBuilderContentInventory = () => ({
        search: '',
        init() {
            this.$nextTick(() => {
                const target = window.location.hash.substring(1);

                if (!target) {
                    return;
                }

                document.getElementById(target)?.focus();
            });
        },
        normalize(value) {
            return (value || '')
                .toString()
                .toLowerCase()
                .normalize('NFD')
                .replace(/[\u0300-\u036f]/g, '');
        },
        escapeHtml(value) {
            return (value || '')
                .toString()
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        },
        highlight(value) {
            const escaped = this.escapeHtml(value);
            const term = this.search.trim();

            if (!term) {
                return escaped;
            }

            const escapedTerm = term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

            return escaped.replace(
                new RegExp(`(${escapedTerm})`, 'gi'),
                '<mark class="rounded bg-warning-100 px-0.5 text-warning-900 dark:bg-warning-500/20 dark:text-warning-200">$1</mark>',
            );
        },
        hasActiveSearch() {
            return this.search.trim() !== '';
        },
        itemMatches(widget) {
            return (
                !this.hasActiveSearch() ||
                this.normalize(widget.dataset.layoutContentSearch).includes(this.normalize(this.search))
            );
        },
        groupMatches(widget) {
            return (
                !this.hasActiveSearch() ||
                Array.from(widget.querySelectorAll('[data-layout-content-item-key]')).some((item) =>
                    this.itemMatches(item),
                )
            );
        },
        visibleItems() {
            return Array.from(
                this.$refs.contentItems?.querySelectorAll('[data-layout-content-item-key]') || [],
            ).filter((item) => this.itemMatches(item)).length;
        },
        });
    </script>
@endscript
{{-- format-ignore-end --}}

<section
    x-data="window.layoutBuilderContentInventory()"
    class="rounded-lg bg-gray-50 p-4 dark:bg-gray-950"
    aria-labelledby="layout-content-editor-heading"
    data-layout-builder-surface="content-editor"
>
    <div>
        <h2
            id="layout-content-editor-heading"
            class="sr-only"
        >
            {{ __('capell-layout-builder::generic.content_first_editor') }}
        </h2>
    </div>

    @if ($this->fullScreen && ! $this->inPageForm)
        <div
            x-data="{ inspectorUploading: false, showSavePress() {}, followPageLock() {} }"
        >
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.bar.saving-slots', ['hasCanvas' => false])
        </div>
    @endif

    @if ($inventory->itemCount === 0 && $this->hasWidgetsThisPersonCannotChange())
        @unless ($this->fullScreen && $this->saysLayoutNeedsPublishRight())
            <p class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('capell-layout-builder::message.widgets_not_yours_to_change') }}
            </p>
        @endunless

        @if ($this->fullScreen && ($pageAsItIsUrl = $this->canvasFrameUrl()) !== null)
            {{-- Only to look at: as tall as the page, so the editor scrolls and nothing in it can be clicked. --}}
            <iframe
                src="{{ $pageAsItIsUrl }}"
                wire:ignore
                wire:key="layout-builder-page-as-it-is"
                x-on:load="
                    $el.style.height =
                        ($el.contentDocument?.documentElement.scrollHeight || 600) + 'px'
                "
                inert
                sandbox="allow-same-origin allow-scripts"
                title="{{ __('capell-layout-builder::generic.canvas') }}"
                class="layout-builder-page-as-it-is"
                data-layout-builder-surface="page-as-it-is"
            ></iframe>
        @elseif ($this->fullScreen && $this->siteHasNoAddress())
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.no-site-address')
        @endif
    @elseif ($inventory->itemCount === 0)
        <div
            class="rounded-lg border border-dashed border-gray-300 bg-white p-8 text-center dark:border-gray-700 dark:bg-gray-900"
        >
            <div
                class="mx-auto mb-3 flex h-10 w-10 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400"
            >
                @svg('heroicon-o-document-text', 'h-5 w-5')
            </div>
            <p class="text-sm font-medium text-gray-950 dark:text-white">
                {{ __('capell-layout-builder::message.content_inventory_empty') }}
            </p>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                {{ $this->emptyLayoutHint() }}
            </p>
        </div>
    @else
        <div class="space-y-4">
            @if ($inventory->itemCount > 3)
                <label class="relative block w-full sm:max-w-xs">
                    <span class="sr-only">
                        {{ __('capell-layout-builder::form.search_content_inventory') }}
                    </span>
                    @svg('heroicon-o-magnifying-glass', 'pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-gray-400 dark:text-gray-500')
                    <input
                        type="search"
                        x-model.debounce.150ms="search"
                        data-layout-content-search-input
                        class="focus:border-primary-500 focus:ring-primary-500 h-9 w-full rounded-md border border-gray-300 bg-white py-1.5 pr-9 pl-9 text-sm text-gray-950 shadow-sm transition outline-none placeholder:text-gray-400 focus:ring-1 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500"
                        placeholder="{{ __('capell-layout-builder::form.search_content_inventory') }}"
                        autocomplete="off"
                    />
                    <button
                        type="button"
                        x-show="hasActiveSearch()"
                        x-cloak
                        x-on:click="search = ''"
                        class="hover:text-primary-600 focus:text-primary-600 dark:hover:text-primary-400 dark:focus:text-primary-400 absolute top-1/2 right-2 flex h-5 w-5 -translate-y-1/2 items-center justify-center rounded text-gray-400 transition dark:text-gray-500"
                        aria-label="{{ __('capell-layout-builder::button.clear_content_inventory_search') }}"
                    >
                        @svg('heroicon-o-x-mark', 'h-4 w-4')
                    </button>
                </label>
            @endif

            <div
                x-ref="contentItems"
                class="space-y-5"
            >
                @foreach ($inventory->groups as $group)
                    @php
                        $groupDomKey = hash('xxh128', $inventory->signature . '|group|' . $group->key);
                    @endphp

                    <section
                        wire:key="layout-content-group-{{ $groupDomKey }}"
                        x-show="groupMatches($el)"
                        x-transition.opacity.duration.150ms
                        class="rounded-lg bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
                        aria-labelledby="layout-content-group-{{ $groupDomKey }}"
                    >
                        <h3
                            id="layout-content-group-{{ $groupDomKey }}"
                            class="px-4 pt-3 pb-1 text-xs font-medium text-gray-500 dark:text-gray-400"
                        >
                            {{ $group->label }}
                        </h3>

                        <div
                            class="divide-y divide-gray-950/5 dark:divide-white/10"
                        >
                            @foreach ($group->items as $item)
                                @php
                                    $itemDomKey = hash('xxh128', $inventory->signature . '|' . $item->key);
                                    $itemSearchText = Str::of(collect([
                                        $item->label,
                                        $item->summary,
                                        $item->typeLabel,
                                        $item->sourceLabel,
                                        $item->sourceDetail,
                                        $item->renderedText,
                                        $item->placementLabel,
                                        $item->containerLabel,
                                        $item->widgetLabel,
                                        $item->assetType,
                                        (string) $item->assetId,
                                        implode(' ', $item->warnings),
                                    ])->filter(fn (?string $value): bool => filled($value))->implode(' '))->squish();
                                    $editWidgetAssetClickHandler = '$wire.mountAction(\'editWidgetAsset\', ' . Js::from($item->editActionArguments) . ')';
                                    $editWidgetClickHandler = '$wire.mountAction(\'editWidget\', ' . Js::from($item->widgetEditActionArguments) . ')';
                                    $itemPreview = collect([$item->renderedText, $item->summary])
                                        ->first(fn (?string $value): bool => filled($value) && Str::squish($value) !== Str::squish($item->label));
                                    $canEditAsset = $this->canEditContent() && $item->canEditAsset;
                                    $canEditWidgetCopy = $this->canEditLayout() && $item->hasWidgetCopySource;
                                @endphp

                                <article
                                    id="layout-content-item-{{ $itemDomKey }}"
                                    wire:key="layout-content-item-{{ $itemDomKey }}"
                                    data-layout-content-item-key="{{ $item->key }}"
                                    data-layout-content-search="{{ $itemSearchText }}"
                                    x-show="itemMatches($el)"
                                    x-transition.opacity.duration.150ms
                                    class="group/content-item flex items-center justify-between gap-3 px-4 py-2.5 transition focus-within:bg-gray-50 hover:bg-gray-50 dark:focus-within:bg-white/5 dark:hover:bg-white/5"
                                    tabindex="-1"
                                >
                                    <div class="min-w-0 flex-1">
                                        <div
                                            class="flex flex-wrap items-center gap-x-2 gap-y-1"
                                        >
                                            <h4
                                                class="truncate text-sm font-medium text-gray-950 dark:text-white"
                                            >
                                                <span
                                                    x-html="highlight({{ Js::from($item->label) }})"
                                                ></span>
                                            </h4>

                                            @if ($item->isReused)
                                                <x-filament::badge
                                                    color="warning"
                                                    size="sm"
                                                >
                                                    {{ __('capell-layout-builder::message.content_item_reused') }}
                                                </x-filament::badge>
                                            @endif

                                            @foreach ($item->warnings as $warning)
                                                <x-filament::badge
                                                    color="warning"
                                                    size="sm"
                                                >
                                                    {{ $warning }}
                                                </x-filament::badge>
                                            @endforeach
                                        </div>

                                        @if ($itemPreview)
                                            <p class="mt-0.5 truncate text-sm text-gray-600 dark:text-gray-300">
                                                <span
                                                    x-html="highlight({{ Js::from($itemPreview) }})"
                                                ></span>
                                            </p>
                                        @endif

                                        <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">
                                            <span
                                                x-html="highlight({{ Js::from(filled($item->containerLabel) ? $item->containerLabel : $item->placementLabel) }})"
                                            ></span>
                                        </p>
                                    </div>

                                    <div
                                        class="flex shrink-0 items-center gap-1"
                                    >
                                        @if ($canEditAsset)
                                            <x-filament::button
                                                color="gray"
                                                icon="heroicon-o-pencil"
                                                size="xs"
                                                type="button"
                                                data-layout-content-action="editWidgetAsset"
                                                x-on:click="{{ $editWidgetAssetClickHandler }}"
                                            >
                                                {{ __('capell-admin::button.edit') }}
                                            </x-filament::button>
                                        @endif

                                        @if ($canEditWidgetCopy)
                                            @if ($canEditAsset)
                                                <x-filament::icon-button
                                                    color="gray"
                                                    icon="heroicon-o-document-text"
                                                    size="sm"
                                                    :label="__('capell-layout-builder::button.edit_widget_copy')"
                                                    data-layout-content-action="editWidget"
                                                    x-on:click="{{ $editWidgetClickHandler }}"
                                                />
                                            @else
                                                <x-filament::button
                                                    color="gray"
                                                    icon="heroicon-o-pencil"
                                                    size="xs"
                                                    type="button"
                                                    data-layout-content-action="editWidget"
                                                    x-on:click="{{ $editWidgetClickHandler }}"
                                                >
                                                    {{ __('capell-admin::button.edit') }}
                                                </x-filament::button>
                                            @endif
                                        @endif

                                        @if ($this->canEditLayout())
                                            <x-filament::icon-button
                                                color="gray"
                                                icon="heroicon-o-adjustments-horizontal"
                                                size="sm"
                                                :label="__('capell-layout-builder::button.advanced_layout')"
                                                wire:click="showAdvancedLayout({{ Js::from($item->key) }})"
                                            />
                                        @endif
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    </section>
                @endforeach
            </div>

            <div
                x-show="hasActiveSearch() && visibleItems() === 0"
                x-cloak
                data-layout-content-search-empty
                class="rounded-lg border border-dashed border-gray-300 bg-white p-8 text-center dark:border-gray-700 dark:bg-gray-900"
            >
                <div
                    class="mx-auto mb-3 flex h-10 w-10 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400"
                >
                    @svg('heroicon-o-magnifying-glass', 'h-5 w-5')
                </div>
                <p class="text-sm font-medium text-gray-950 dark:text-white">
                    {{ __('capell-layout-builder::message.content_inventory_search_empty') }}
                </p>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('capell-layout-builder::message.content_inventory_search_empty_hint') }}
                </p>
            </div>
        </div>
    @endif
</section>
