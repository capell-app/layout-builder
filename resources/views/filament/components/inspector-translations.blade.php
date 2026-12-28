{{-- A form's languages in the visual editor's panel: one row to choose the language, and its fields under it at the full
     width. A form with one language that cannot take another has no row. --}}
@php
    use Filament\Support\Facades\FilamentAsset;
    use Illuminate\Support\Js;

    $items = $getItems();
    $addAction = $getAction($getAddActionName());
    $addable = $isAddable() && $addAction->isVisible() ? $getCreateItems() : [];
    $isDeletable = $isDeletable() && $items !== [];
    $key = $getKey();
    $livewireKey = $getLivewireKey();
    $activeTab = $getActiveTab();
    $activeTabPath = Js::from($getActiveTabStatePath());
    $languages = array_map($getTabPresentation, array_keys($items));
    $translateAction = count($items) > 1 && ($isAddable() || $isDeletable) ? $getAction('translate') : null;
    $selectId = $getId() . '-language';
@endphp

<x-dynamic-component
    :component="$getFieldWrapperView()"
    :field="$field"
    x-load
    x-load-src="{{ FilamentAsset::getAlpineComponentSrc('capell-repeater-tabs', 'capell-admin') }}"
    x-data="capellRepeaterTabs({ activeTab: $wire.$entangle({{ $activeTabPath }}) })"
    x-on:refresh-tabs.window="$event.detail.statePath === {{ Js::from($getStatePath()) }} ? refresh($event.detail.tabId) : null"
    x-init="{{ $isActiveTabSyncedWithServer() ? '$watch(\'tab\', value => $wire.set(' . $activeTabPath . ', value))' : '' }}"
    x-cloak
    wire:key="{{ $livewireKey }}.nav"
    :attributes="$attributes->merge($getExtraAttributes(), escape: false)->class(['layout-builder-inspector-translations'])"
>
    @if ($items === [] && $addable !== [])
        <div
            x-ref="emptyState"
            class="layout-builder-inspector-add-language"
        >
            @foreach ($addable as $language)
                {{ $addAction(['language_id' => $language['id']])->button()->outlined()->label(__('capell-layout-builder::button.add_language', ['language' => $language['label']])) }}
            @endforeach
        </div>
    @elseif (count($items) > 1 || $addable !== [])
        <div
            class="layout-builder-inspector-language"
            data-layout-builder-surface="inspector-language"
        >
            <label for="{{ $selectId }}">
                {{ __('capell-admin::generic.language') }}
            </label>

            <x-filament::input.wrapper>
                <x-filament::input.select
                    :id="$selectId"
                    x-ref="tablist"
                    x-bind:value="tab"
                    x-on:change="activate(Number($event.target.value))"
                >
                    @foreach ($languages as $language)
                        <option
                            value="{{ $loop->iteration }}"
                            @selected($activeTab === $loop->iteration)
                        >
                            {{ $language['label'] }}{{ filled($language['badge']) ? ' (' . $language['badge'] . ')' : '' }}
                        </option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>

            @if ($addable !== [] || $isDeletable || $translateAction?->isVisible())
                <x-filament::dropdown placement="bottom-end">
                    <x-slot name="trigger">
                        <x-filament::icon-button
                            color="gray"
                            icon="heroicon-m-ellipsis-vertical"
                            :label="__('capell-layout-builder::button.language_menu')"
                        />
                    </x-slot>

                    <x-filament::dropdown.list>
                        @foreach ($addable as $language)
                            {{ $addAction->arguments(['language_id' => $language['id']])->grouped()->label(__('capell-layout-builder::button.add_language', ['language' => $language['label']])) }}
                        @endforeach

                        @foreach ($addable as $language)
                            {{ $getAction('cloneItem')->arguments(['key' => $key, 'language_id' => $language['id']])->icon('heroicon-m-square-2-stack')->label(__('capell-layout-builder::button.copy_to_language', ['language' => $language['label']])) }}
                        @endforeach

                        @if ($translateAction?->isVisible())
                            {{ $translateAction }}
                        @endif

                        @if ($isDeletable)
                            {{ $getAction('deleteItem')->arguments(['key' => $key])->label(__('capell-layout-builder::button.remove_language')) }}
                        @endif
                    </x-filament::dropdown.list>
                </x-filament::dropdown>
            @endif
        </div>

        @foreach ($languages as $language)
            @if (filled($language['badgeTooltip']))
                <div
                    class="layout-builder-inspector-note"
                    x-show="tab === {{ $loop->iteration }}"
                    x-cloak
                >
                    {{ $language['badgeTooltip'] }}
                    @if ($language['missing'] !== [])
                        <ul>
                            @foreach ($language['missing'] as $missingField)
                                <li>{{ $missingField }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
        @endforeach
    @endif

    {{-- Each panel finds its place from the page: Livewire does not touch a shown element, so a number written into the
         markup would be wrong once a language is removed. --}}
    <div>
        @foreach ($items as $itemKey => $item)
            <div
                id="{{ $item->getLivewireKey() }}.panel"
                role="tabpanel"
                aria-label="{{ $languages[$loop->index]['label'] }}"
                wire:key="{{ $item->getLivewireKey() }}.item"
                x-show="isActive($el)"
                x-bind:hidden="! isActive($el)"
                x-on:expand="activate(panelIndex($el))"
                @if ($activeTab !== $loop->iteration) hidden @endif
                @if (filled($direction = $getItemDirection($itemKey))) dir="{{ $direction }}" @endif
            >
                {{ $item }}
            </div>
        @endforeach
    </div>
</x-dynamic-component>
