{{--
    In the page form: what is on the page, in the order visitors see it, each with its own first words. It is what somebody
    who has never seen Capell reads first, and on a phone it stands in place of the picture of the page.
--}}
@php
    $mayArrange = $this->canEditLayout();
    $isLocked = $this->reorderIsLocked();
    // An empty area, such as a header the theme draws, is no place to start from.
    $filled = array_filter([...$tree->containers], static fn ($container): bool => count($container->widgets) > 0);
    $shown = $filled === [] ? array_slice([...$tree->containers], 0, 1) : $filled;
@endphp

<div
    class="layout-builder-page-rows"
    data-layout-builder-surface="page-rows"
    x-show="! fullWindow"
>
    @if ($shown === [] && $mayArrange)
        <button
            type="button"
            class="layout-builder-see-page"
            data-layout-builder-action="page-rows-start"
            x-on:click="changePageRow(() => $wire.mountAction('addContainer'))"
        >
            @svg('heroicon-m-plus', 'h-5 w-5', ['aria-hidden' => 'true'])
            {{ __('capell-layout-builder::button.add_to_page') }}
        </button>
    @endif

    @foreach ($shown as $container)
        @php
            $isLinked = $this->containerIsLinkedToPreset($container->key);
            $last = count($container->widgets) - 1;
        @endphp

        <ol
            wire:key="page-rows-{{ $container->nodeId }}"
            aria-label="{{ $container->label }}"
        >
            @foreach ($container->widgets as $widget)
                @php
                    $name = $widget->usesPageContent ? (string) __('capell-layout-builder::generic.page_content_widget') : $widget->typeLabel ?? $widget->label;
                    $words = $this->firstWordsOf($widget) ?? $widget->label;
                    $canMove = $mayArrange && ! $isLinked && ! $isLocked;
                @endphp

                <li
                    wire:key="page-row-{{ $widget->nodeId }}"
                    class="layout-builder-page-row"
                    x-bind:data-selected="selectedNode === @js($widget->nodeId) ? 'true' : 'false'"
                >
                    <button
                        type="button"
                        class="layout-builder-page-row-open"
                        data-layout-builder-page-row="{{ $widget->nodeId }}"
                        x-on:click="choosePageRow(@js($widget->nodeId), @js($widget->containerKey), @js($widget->widgetIndex), @js($widget->usesPageContent), $el)"
                    >
                        <span
                            class="layout-builder-page-row-icon"
                            aria-hidden="true"
                        >
                            @svg($widget->icon ?: 'heroicon-o-cube', 'h-5 w-5')
                        </span>
                        <span class="layout-builder-page-row-words">
                            <strong>{{ $name }}</strong>
                            @if ($words !== $name)
                                <span>{{ $words }}</span>
                            @endif

                            @if ($widget->isHidden)
                                <em
                                    >{{ __('capell-layout-builder::message.widget_hidden_from_visitors') }}</em
                                >
                            @endif
                        </span>
                    </button>

                    @if ($mayArrange && ! $widget->isMissing)
                        <x-filament::dropdown
                            placement="bottom-end"
                            teleport
                        >
                            <x-slot name="trigger">
                                <button
                                    type="button"
                                    class="layout-builder-page-row-menu"
                                    aria-label="{{ __('capell-layout-builder::button.more_for', ['name' => $widget->label]) }}"
                                >
                                    @svg('heroicon-m-ellipsis-vertical', 'h-5 w-5', ['aria-hidden' => 'true'])
                                </button>
                            </x-slot>
                            <x-filament::dropdown.list>
                                @if ($canMove && $widget->widgetIndex > 0)
                                    <x-filament::dropdown.list.item
                                        icon="heroicon-m-arrow-up"
                                        x-on:click="close(); changePageRow(() => $wire.moveWidgetUp({{ \Illuminate\Support\Js::from($widget->containerKey) }}, {{ $widget->widgetIndex }}))"
                                    >
                                        {{ __('capell-layout-builder::button.move_up') }}
                                    </x-filament::dropdown.list.item>
                                @endif

                                @if ($canMove && $widget->widgetIndex < $last)
                                    <x-filament::dropdown.list.item
                                        icon="heroicon-m-arrow-down"
                                        x-on:click="close(); changePageRow(() => $wire.moveWidgetDown({{ \Illuminate\Support\Js::from($widget->containerKey) }}, {{ $widget->widgetIndex }}))"
                                    >
                                        {{ __('capell-layout-builder::button.move_down') }}
                                    </x-filament::dropdown.list.item>
                                @endif

                                @unless ($isLinked)
                                    <x-filament::dropdown.list.item
                                        :icon="$widget->isHidden ? 'heroicon-m-eye' : 'heroicon-m-eye-slash'"
                                        x-on:click="close(); changePageRow(() => $wire.toggleWidgetHidden({{ \Illuminate\Support\Js::from($widget->containerKey) }}, {{ $widget->widgetIndex }}))"
                                    >
                                        {{ $widget->isHidden ? __('capell-layout-builder::button.show_widget') : __('capell-layout-builder::button.hide_widget') }}
                                    </x-filament::dropdown.list.item>
                                    <x-filament::dropdown.list.item
                                        icon="heroicon-m-plus"
                                        x-on:click="close(); changePageRow(() => $wire.mountAction('addWidget', {{ \Illuminate\Support\Js::from(['containerKey' => $widget->containerKey, 'position' => $widget->widgetIndex + 1]) }}))"
                                    >
                                        {{ __('capell-layout-builder::button.canvas_add_below') }}
                                    </x-filament::dropdown.list.item>
                                @endunless
                            </x-filament::dropdown.list>
                        </x-filament::dropdown>
                    @endif
                </li>
            @endforeach

            @if ($mayArrange && ! $isLinked)
                <li class="layout-builder-page-row-add">
                    <button
                        type="button"
                        data-layout-builder-action="page-rows-add"
                        x-on:click="changePageRow(() => $wire.mountAction('addWidget', @js(['containerKey' => $container->key])))"
                    >
                        @svg('heroicon-m-plus', 'h-5 w-5', ['aria-hidden' => 'true'])
                        {{ __('capell-layout-builder::button.add_to_page') }}
                    </button>
                </li>
            @endif
        </ol>
    @endforeach

    @if ($this->canvasFrameUrl() !== null)
        <button
            type="button"
            class="layout-builder-see-page"
            data-layout-builder-action="see-the-page"
            x-show="isPhone"
            x-on:click="pageShown = ! pageShown"
            x-bind:aria-expanded="pageShown ? 'true' : 'false'"
        >
            @svg('heroicon-o-eye', 'h-5 w-5', ['aria-hidden' => 'true'])
            <span
                x-text="
                    pageShown
                        ? @js(__('capell-layout-builder::button.hide_the_page'))
                        : @js(__('capell-layout-builder::button.see_the_page'))
                "
            ></span>
        </button>
    @endif
</div>
