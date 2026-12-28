@props([
    'tree',
    'title' => __('capell-layout-builder::heading.layout_structure'),
    'canBrowseStarterLayouts' => false,
])

<div
    class="layout-builder-tree"
    data-layout-builder-surface="tree"
    role="tree"
    aria-label="{{ $title }}"
>
    <div class="layout-builder-tree-header">
        <div>
            <h2>{{ $title }}</h2>
            <p class="layout-builder-tree-counts">
                {{ trans_choice('capell-layout-builder::message.layout_tree_container_count', $tree->containerCount, ['count' => $tree->containerCount]) }}, {{ trans_choice('capell-layout-builder::message.layout_tree_widget_count', $tree->widgetCount, ['count' => $tree->widgetCount]) }}
            </p>
            @if ($tree->layoutPageCount !== null && $tree->layoutPageCount > 1)
                <p class="layout-builder-tree-counts" data-layout-builder-tree-page-count>
                    {{ trans_choice('capell-layout-builder::message.layout_tree_shared_by_pages', $tree->layoutPageCount, ['count' => $tree->layoutPageCount]) }}
                </p>
            @endif
        </div>

        <div
            class="layout-builder-tree-header-actions"
            x-on:click.capture="askBeforeNewSection($event)"
        >
            @if ($this->canEditLayout())
                @php
                    $addActionLabel = $this->selectedContainerKey
                        ? __('capell-layout-builder::button.add_widget_here')
                        : __('capell-layout-builder::button.add_container');
                @endphp

                {{-- The panel stands at the edge of the screen and cuts off what goes beyond it, so the menu keeps inside. --}}
                <x-filament::dropdown
                    class="layout-builder-layout-actions-dropdown"
                    placement="bottom-start"
                    :flip="false"
                    :shift="true"
                    width="xs"
                >
                    <x-slot name="trigger">
                        <x-filament::icon-button
                            color="gray"
                            icon="heroicon-o-plus"
                            size="sm"
                            :label="$addActionLabel"
                            :tooltip="$addActionLabel"
                        />
                    </x-slot>

                    <x-filament::dropdown.list>
                        @if ($this->selectedContainerKey)
                            {{ $this->addWidgetAction }}
                            {{ $this->addContainerAction }}
                        @else
                            {{ $this->addContainerAction }}
                            {{ $this->addWidgetAction }}
                        @endif

                        @if ($canBrowseStarterLayouts)
                            <x-filament::dropdown.list.item
                                icon="heroicon-o-sparkles"
                                x-on:click="
                                    $dispatch('open-modal', {
                                        id: 'capell-layout-builder-starter-layouts',
                                    })
                                "
                            >
                                {{ __('capell-layout-builder::button.browse_starter_layouts') }}
                            </x-filament::dropdown.list.item>
                        @endif
                    </x-filament::dropdown.list>
                </x-filament::dropdown>
            @endif

            <button
                type="button"
                class="layout-builder-tree-collapse-button"
                x-on:click="compactPanels ? closeTree() : toggleTreeCollapsed()"
                title="{{ __('capell-layout-builder::button.structure') }}"
            >
                @svg('heroicon-o-x-mark', 'h-4 w-4')
                <span class="sr-only">
                    {{ __('capell-layout-builder::button.structure') }}
                </span>
            </button>
        </div>
    </div>

    <label class="layout-builder-tree-search">
        <span class="sr-only">
            {{ __('capell-layout-builder::form.search_layout_tree') }}
        </span>
        @svg('heroicon-o-magnifying-glass', 'h-4 w-4')
        <input
            x-ref="treeSearchInput"
            type="search"
            x-model.debounce.150ms="search"
            placeholder="{{ __('capell-layout-builder::form.search_layout_tree') }}"
        />
        <kbd
            class="layout-builder-tree-search-shortcut"
            x-show="! treeSearchActive()"
            aria-hidden="true"
        >
            /
        </kbd>
        <button
            type="button"
            class="layout-builder-tree-search-clear"
            x-show="treeSearchActive()"
            x-on:click="clearTreeSearch()"
            aria-label="{{ __('capell-layout-builder::button.clear_layout_tree_search') }}"
        >
            @svg('heroicon-o-x-mark', 'h-4 w-4')
        </button>
    </label>

    <div
        class="layout-builder-tree-search-meta"
        x-show="treeSearchActive()"
    >
        <span x-text="treeSearchResultLabel()"></span>
    </div>

    <div class="layout-builder-tree-list">
        @foreach ($tree->containers as $container)
            @php
                $containerSearchText = collect([
                    $container->label,
                    $container->key,
                    $container->areaLabel,
                    $container->isHidden ? __('capell-layout-builder::generic.hidden') : null,
                    trans_choice('capell-layout-builder::message.layout_tree_widget_count', $container->widgetCount, ['count' => $container->widgetCount]),
                ])->filter()->implode(' ');
            @endphp

            <section
                x-data="{ open: true }"
                x-show="containerMatches($el)"
                x-bind:hidden="! containerMatches($el)"
                data-layout-builder-tree-container
                data-layout-builder-tree-item="{{ $container->key }}"
                data-layout-builder-tree-search="{{ $containerSearchText }}"
                data-layout-builder-tree-node="{{ $container->nodeId }}"
                x-bind:data-layout-builder-selected="
                    $el.dataset.layoutBuilderTreeNode === selectedNode ? 'true' : 'false'
                "
                class="layout-builder-tree-container"
                role="treeitem"
                aria-level="1"
                tabindex="0"
                aria-expanded="true"
                x-bind:aria-selected="$el.dataset.layoutBuilderTreeNode === selectedNode ? 'true' : 'false'"
                x-bind:aria-expanded="treeContainerOpen(open, $el) ? 'true' : 'false'"
                x-on:keydown="handleTreeKeydown($event, $el)"
            >
                <button
                    type="button"
                    @class([
                        'layout-builder-tree-row layout-builder-tree-row-container',
                        'layout-builder-tree-row-selected' => $container->isSelected,
                        'layout-builder-tree-row-hidden' => $container->isHidden,
                    ])
                    tabindex="-1"
                    x-on:click="selectFromTree(@js($container->nodeId), () => $wire.selectContainer(@js($container->key)))"
                >
                    <span class="layout-builder-tree-row-icon">
                        @svg('heroicon-o-rectangle-group', 'h-4 w-4')
                    </span>
                    <span class="layout-builder-tree-row-main">
                        <span
                            title="{{ $container->label }}"
                            >{{ $container->label }}</span
                        >
                    </span>
                    @if ($container->isHidden)
                        <span
                            class="layout-builder-tree-badge layout-builder-tree-badge-hidden"
                            data-layout-builder-hidden-marker
                            title="{{ __('capell-layout-builder::message.container_hidden_from_visitors') }}"
                        >
                            {{ __('capell-layout-builder::generic.hidden') }}
                        </span>
                    @endif
                    @if ($container->widgetCount > 0)
                        <span
                            class="layout-builder-tree-badge"
                            title="{{ trans_choice('capell-layout-builder::message.layout_tree_widget_count', $container->widgetCount, ['count' => $container->widgetCount]) }}"
                        >
                            {{ $container->widgetCount }}
                        </span>
                    @endif

                    <span
                        class="layout-builder-tree-chevron"
                        x-on:click.stop="open = ! open"
                        x-bind:class="{
                            'rotate-90': treeContainerOpen(open, $el.closest('[data-layout-builder-tree-container]')),
                        }"
                    >
                        @svg('heroicon-o-chevron-right', 'h-4 w-4')
                    </span>
                </button>

                @if ($container->isShownOnEveryPage)
                    {{-- Laid over the row, not put in it: a button cannot hold another. The tooltip opens on hover, focus or a tap. --}}
                    <button
                        type="button"
                        class="layout-builder-tree-every-page"
                        data-layout-builder-every-page-marker
                        aria-label="{{ __('capell-layout-builder::message.container_shown_on_every_page') }}"
                        x-tooltip="{
                            content: @js(__('capell-layout-builder::message.container_shown_on_every_page')),
                            theme: $store.theme,
                        }"
                        x-on:keydown.enter.stop
                        x-on:keydown.space.stop
                    >
                        @svg('heroicon-o-globe-alt', 'h-4 w-4', ['aria-hidden' => 'true'])
                    </button>
                @endif

                <div
                    x-show="treeContainerOpen(open, $el.closest('[data-layout-builder-tree-container]'))"
                    x-collapse
                    class="layout-builder-tree-widgets"
                    role="group"
                >
                    @forelse ($container->widgets as $widget)
                        @php
                            $widgetSearchText = collect([
                                $widget->label,
                                $widget->typeLabel,
                                $widget->widgetKey,
                                trans_choice('capell-layout-builder::message.layout_tree_asset_count', $widget->assetCount, ['count' => $widget->assetCount]),
                                $widget->usesPageContent ? __('capell-layout-builder::generic.page_content_widget') : null,
                                $widget->isHidden ? __('capell-layout-builder::generic.hidden') : null,
                            ])->filter()->implode(' ');
                        @endphp

                        <button
                            type="button"
                            @class([
                                'layout-builder-tree-row layout-builder-tree-row-widget',
                                'layout-builder-tree-row-selected' => $widget->isSelected,
                                'layout-builder-tree-row-hidden' => $widget->isHidden,
                            ])
                            role="treeitem"
                            aria-level="2"
                            tabindex="0"
                            x-on:keydown="handleTreeKeydown($event, $el)"
                            x-bind:aria-selected="$el.dataset.layoutBuilderTreeNode === selectedNode ? 'true' : 'false'"
                            x-show="widgetMatches($el)"
                            data-layout-builder-tree-widget
                            data-layout-builder-tree-item="{{ $widget->nodeId }}"
                            data-layout-builder-tree-search="{{ $widgetSearchText }}"
                            data-layout-builder-tree-node="{{ $widget->nodeId }}"
                            x-bind:data-layout-builder-selected="
                                $el.dataset.layoutBuilderTreeNode === selectedNode ? 'true' : 'false'
                            "
                            x-on:click="selectFromTree(@js($widget->nodeId), () => $wire.selectWidget(@js($widget->containerKey), @js($widget->widgetIndex)))"
                        >
                            <span class="layout-builder-tree-row-icon">
                                @svg($widget->icon ?: 'heroicon-o-cube', 'h-4 w-4')
                            </span>
                            <span class="layout-builder-tree-row-main">
                                <span
                                    title="{{ $widget->label }}"
                                    >{{ $widget->label }}</span
                                >
                                <small>
                                    {{ collect([$widget->typeLabel, $widget->usesPageContent ? __('capell-layout-builder::generic.page_content_widget') : null])->filter()->implode(', ') }}
                                </small>
                            </span>
                            @if ($widget->isHidden)
                                <span
                                    class="layout-builder-tree-badge layout-builder-tree-badge-hidden"
                                    data-layout-builder-hidden-marker
                                    title="{{ __('capell-layout-builder::message.widget_hidden_from_visitors') }}"
                                >
                                    {{ __('capell-layout-builder::generic.hidden') }}
                                </span>
                            @endif
                            @if ($widget->assetCount > 0)
                                <span class="layout-builder-tree-badge">
                                    {{ $widget->assetCount }}
                                </span>
                            @endif
                        </button>
                    @empty
                        <div class="layout-builder-tree-empty">
                            {{ __('capell-layout-builder::message.container_no_widgets_heading') }}
                        </div>
                    @endforelse

                    @if ($this->canEditLayout() && ! $this->containerIsLinkedToPreset($container->key))
                        <button
                            type="button"
                            class="layout-builder-tree-add-widget"
                            data-layout-builder-action="tree-add-widget"
                            data-layout-builder-container="{{ $container->key }}"
                            x-show="! treeSearchActive()"
                            {{-- Enter and Space press this button; the tree's own keys would select the container instead. --}}
                            x-on:keydown.enter.stop
                            x-on:keydown.space.stop
                            aria-label="{{ __('capell-layout-builder::button.add_widget_to_container', ['container' => $container->label]) }}"
                            wire:click="mountAction('addWidget', @js(['containerKey' => $container->key]))"
                            wire:loading.attr="disabled"
                            wire:target="mountAction"
                        >
                            @svg('heroicon-o-plus', 'h-4 w-4', ['aria-hidden' => 'true'])
                            <span>
                                {{ __('capell-layout-builder::button.add_widget_inline') }}
                            </span>
                        </button>
                    @endif
                </div>
            </section>
        @endforeach

        <div
            class="layout-builder-tree-search-empty"
            x-show="treeSearchActive() && ! hasTreeSearchResults()"
        >
            @svg('heroicon-o-magnifying-glass', 'h-4 w-4')
            <span>
                {{ __('capell-layout-builder::message.layout_tree_search_empty') }}
            </span>
        </div>
    </div>
</div>
