<div
    @if ($this->inPageForm)
        {{-- It stands inside the page's own form: what is typed and saved in here is not the page form's business. --}}
        x-on:submit.stop
        x-on:input.stop
        x-on:change.stop
    @endif
>
    @if ($this->pageLockConfiguration !== null)
        @include('capell-admin::components.content-lock-heartbeat', ['config' => $this->pageLockConfiguration])
    @endif

    <div data-layout-builder-lock-scope>
        @php
            $showsContentEditor = $this->editorMode === \Capell\LayoutBuilder\Enums\LayoutBuilderEditorMode::ContentFirst->value && $this->offersContentEditor();
        @endphp

        @include('capell-layout-builder::livewire.filament.layout-builder.unsaved-draft-notice')

        @if (($needsPublishRight = $this->saysLayoutNeedsPublishRight()) || $this->saysOtherSitesUseLayout())
            <aside
                class="layout-builder-impact-note layout-builder-impact-note-warning"
                aria-label="{{ __('capell-layout-builder::heading.layout_usage') }}"
                data-layout-builder-surface="{{ $needsPublishRight ? 'layout-needs-publish-right' : 'layout-used-by-other-sites' }}"
            >
                @svg('heroicon-o-lock-closed', 'layout-builder-impact-note-icon')

                <span class="layout-builder-impact-note-text">
                    {{ $needsPublishRight ? __('capell-layout-builder::message.layout_needs_publish_right') : __('capell-layout-builder::message.used_by_other_sites') }}
                </span>

                @if ($this->useLayoutOnThisPageOnlyAction->isVisible())
                    {{ $this->useLayoutOnThisPageOnlyAction }}
                @elseif (($ownLayoutEditorUrl = $this->ownLayoutEditorUrl()) !== null)
                    <x-filament::link
                        :href="$ownLayoutEditorUrl"
                        size="sm"
                    >
                        {{ __('capell-layout-builder::button.change_in_visual_editor') }}
                    </x-filament::link>
                @endif
            </aside>
            {{-- The full-screen editor says this in its bar. --}}
        @elseif ((! $this->fullScreen || $showsContentEditor) && ($this->layoutIsSharedWithOtherPages || ($this->page === null && $this->layoutIsUsedByPages)))
            <aside
                @class([
                    'layout-builder-impact-note',
                    'layout-builder-impact-note-warning' => $this->layoutIsSharedWithOtherPages,
                ])
                aria-label="{{ __('capell-layout-builder::heading.layout_usage') }}"
                data-layout-builder-surface="layout-usage"
            >
                @svg('heroicon-o-document-duplicate', 'layout-builder-impact-note-icon')

                <span class="layout-builder-impact-note-text">
                    @if ($this->layoutIsSharedWithOtherPages)
                        {{ trans_choice('capell-layout-builder::message.layout_shared_with_pages', $this->otherPagesUsingLayoutCount, ['count' => $this->otherPagesUsingLayoutCount]) }}
                    @else
                        {{ trans_choice('capell-layout-builder::message.layout_used_by_pages', $this->layoutPagesCount, ['count' => $this->layoutPagesCount]) }}
                    @endif
                </span>

                <span
                    class="layout-builder-impact-note-separator"
                    aria-hidden="true"
                >
                    &middot;
                </span>

                <x-filament::link
                    :href="$this->getPagesUsingLayoutUrl()"
                    size="sm"
                    :tooltip="__('capell-layout-builder::button.view_pages_using_layout')"
                >
                    {{ __('capell-layout-builder::button.view_pages') }}
                </x-filament::link>

                @if ($this->useLayoutOnThisPageOnlyAction->isVisible())
                    <span
                        class="layout-builder-impact-note-separator"
                        aria-hidden="true"
                    >
                        &middot;
                    </span>

                    {{ $this->useLayoutOnThisPageOnlyAction }}
                @endif
            </aside>
        @endif

        @php
            $starterLayoutPresets = $this->starterLayoutPresets;
            $canBrowseStarterLayouts = $this->canEditLayout() && $starterLayoutPresets !== [];
        @endphp

        @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor', [
            'canBrowseStarterLayouts' => $canBrowseStarterLayouts,
            'starterLayoutPresets' => $starterLayoutPresets,
            'scriptOnly' => true,
        ])

        @include('capell-layout-builder::livewire.filament.layout-builder.widget-picker-script')

        @if ($showsContentEditor)
            @include('capell-layout-builder::livewire.filament.layout-builder.content-first')
        @else
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor', [
                'canBrowseStarterLayouts' => $canBrowseStarterLayouts,
                'starterLayoutPresets' => $starterLayoutPresets,
                'scriptOnly' => false,
            ])
        @endif

        @if ($canBrowseStarterLayouts)
            <x-filament::modal
                id="capell-layout-builder-starter-layouts"
                :heading="__('capell-layout-builder::heading.starter_layouts')"
                :description="__('capell-layout-builder::message.starter_layouts_description')"
                width="2xl"
                slide-over
            >
                <div
                    x-data="{ starterLayoutsSearch: '' }"
                    class="flex flex-col gap-4"
                >
                    <label class="relative">
                        <span class="sr-only">
                            {{ __('capell-layout-builder::form.search_starter_layouts') }}
                        </span>
                        <span
                            class="pointer-events-none absolute inset-y-0 left-3 inline-flex items-center text-gray-400"
                            aria-hidden="true"
                        >
                            @svg('heroicon-o-magnifying-glass', 'h-4 w-4')
                        </span>
                        <input
                            type="search"
                            x-model.debounce.120ms="starterLayoutsSearch"
                            placeholder="{{ __('capell-layout-builder::form.search_starter_layouts') }}"
                            class="focus:border-primary-500 focus:ring-primary-500 w-full rounded-lg border border-gray-200 bg-white py-2 pr-3 pl-9 text-sm shadow-sm focus:ring-1 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"
                        />
                    </label>

                    <ul
                        role="list"
                        class="divide-y divide-gray-100 dark:divide-gray-800"
                    >
                        @foreach ($starterLayoutPresets as $preset)
                            <li
                                wire:key="starter-layout-preset-{{ $preset->key }}"
                                x-show="
                                    starterLayoutsSearch === '' ||
                                    $el.dataset.starterTerm.toLowerCase().includes(starterLayoutsSearch.toLowerCase())
                                "
                                data-starter-term="{{ $preset->label . ' ' . $preset->description }}"
                                class="flex items-start justify-between gap-4 py-3"
                            >
                                <div class="min-w-0 flex-1">
                                    <h3
                                        class="text-sm font-semibold text-gray-950 dark:text-white"
                                    >
                                        {{ $preset->label }}
                                    </h3>
                                    <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-400">
                                        {{ $preset->description }}
                                    </p>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-500">
                                        {{ trans_choice('capell-layout-builder::message.starter_layout_container_count', count($preset->containers), ['count' => count($preset->containers)]) }}
                                        <span
                                            class="mx-1 opacity-50"
                                            aria-hidden="true"
                                        >
                                            ·
                                        </span>
                                        {{ trans_choice('capell-layout-builder::message.starter_layout_section_count', count($preset->sections), ['count' => count($preset->sections)]) }}
                                    </p>
                                </div>

                                <x-filament::button
                                    icon="heroicon-o-sparkles"
                                    size="sm"
                                    x-on:click="
                                        if (! window.confirm({{ \Illuminate\Support\Js::from(__('capell-layout-builder::message.starter_layout_replace_confirmation')) }})) {
                                            $event.preventDefault()
                                            $event.stopImmediatePropagation()

                                            return
                                        }

                                        $dispatch('close-modal', {
                                            id: 'capell-layout-builder-starter-layouts',
                                        })
                                    "
                                    wire:click="applyStarterLayoutPreset({{ \Illuminate\Support\Js::from($preset->key) }})"
                                    wire:loading.attr="disabled"
                                    wire:target="applyStarterLayoutPreset"
                                >
                                    {{ __('capell-layout-builder::button.apply_starter_layout') }}
                                </x-filament::button>
                            </li>
                        @endforeach
                    </ul>

                    <p
                        x-show="
                            starterLayoutsSearch !== '' &&
                            ! [...$root.querySelectorAll('[data-starter-term]')].some((row) =>
                                row.dataset.starterTerm.toLowerCase().includes(starterLayoutsSearch.toLowerCase()),
                            )
                        "
                        x-cloak
                        class="py-6 text-center text-sm text-gray-500 dark:text-gray-400"
                    >
                        {{ __('capell-layout-builder::message.starter_layouts_search_empty') }}
                    </p>
                </div>
            </x-filament::modal>
        @endif
    </div>

    <x-filament-actions::modals />
</div>
