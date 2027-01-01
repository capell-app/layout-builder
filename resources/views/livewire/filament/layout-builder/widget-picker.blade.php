@php
    $position = 0;
@endphp

{{-- Nothing in here is drawn again by the server: the browser searches and chooses. --}}
<div
    class="capell-widget-picker"
    data-layout-builder-surface="widget-picker"
    x-data="window.capellWidgetPicker({
                foundOne: @js(trans_choice('capell-layout-builder::table.widget_picker_found', 1, ['count' => ':count'])),
                foundMany: @js(trans_choice('capell-layout-builder::table.widget_picker_found', 2, ['count' => ':count'])),
            })"
    x-on:keydown="onKey($event)"
    wire:ignore
>
    <div class="capell-widget-picker-search">
        <x-filament::icon
            icon="heroicon-o-magnifying-glass"
            aria-hidden="true"
        />
        <input
            type="text"
            role="combobox"
            aria-expanded="true"
            aria-autocomplete="list"
            aria-controls="{{ $this->getId() }}-list"
            aria-label="{{ __('capell-layout-builder::table.widget_picker_search') }}"
            placeholder="{{ __('capell-layout-builder::table.widget_picker_search_hint') }}"
            autocomplete="off"
            autofocus
            x-ref="search"
            x-model="query"
            x-on:input="filter()"
        />
    </div>

    <p class="sr-only" role="status" x-text="announcement"></p>

    <div class="capell-widget-picker-body">
        <div class="capell-widget-picker-scroll">
            <div
                id="{{ $this->getId() }}-list"
                role="listbox"
                aria-label="{{ __('capell-layout-builder::table.widget_picker_list') }}"
                x-ref="list"
                x-show="found > 0"
            >
                @foreach ([...$groups, 'samples' => $samples] as $heading => $cards)
                    @continue($cards === [])
                    @php
                        $isSample = $heading === 'samples';
                        $heading = $isSample ? __('capell-layout-builder::table.widget_picker_samples') : $heading;
                    @endphp
                    <div
                        role="group"
                        aria-label="{{ $heading }}"
                        data-widget-group
                        @if ($isSample) hidden @endif
                    >
                        {{-- Samples are shown only while something is typed, so their heading stays. --}}
                        <p class="capell-widget-picker-heading" aria-hidden="true" @unless ($isSample) x-show="query.trim() === ''" @endunless>
                            {{ $heading }}
                        </p>
                        <div
                            class="capell-widget-picker-grid"
                            role="presentation"
                        >
                            @foreach ($cards as $card)
                                <div
                                    id="{{ $this->getId() }}-{{ $card['id'] }}"
                                    class="capell-widget-picker-option"
                                    role="option"
                                    aria-selected="{{ $position++ === 0 ? 'true' : 'false' }}"
                                    data-widget="{{ $card['id'] }}"
                                    data-search="{{ $card['search'] }}"
                                    @if ($isSample)
                                        data-sample
                                        hidden
                                    @endif
                                    x-on:click="add($el)"
                                >
                                    <span class="capell-widget-picker-icon">
                                        <x-filament::icon
                                            :icon="$card['icon']"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <span class="capell-widget-picker-words">
                                        <b>{{ $card['name'] }}</b>
                                        <span>{{ $card['description'] }}</span>
                                        @if ($card['source'] !== '')
                                            <span
                                                class="layout-builder-widget-source"
                                                data-widget-next="{{ $card['next'] }}"
                                                >{{ $card['source'] }}</span
                                            >
                                        @endif
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>

            <div
                class="capell-widget-picker-none"
                x-show="found === 0"
                x-cloak
            >
                @if ($widgetCount === 0)
                    <b
                        >{{ __('capell-layout-builder::table.widget_selection_empty_heading') }}</b
                    >
                    <p>{{ __('capell-layout-builder::table.widget_selection_empty_description') }}</p>
                    @if ($samples !== [])
                        <p>{{ __('capell-layout-builder::table.widget_picker_samples_hint') }}</p>
                    @endif
                @else
                    <b
                        x-text="@js(__('capell-layout-builder::table.widget_picker_none')).replace(':words', query.trim())"
                    ></b>
                    <p>{{ __('capell-layout-builder::table.widget_picker_none_hint') }}</p>
                    <x-filament::button
                        color="gray"
                        x-on:click="showAll()"
                    >
                        {{ trans_choice('capell-layout-builder::table.widget_picker_browse_all', $widgetCount, ['count' => $widgetCount]) }}
                    </x-filament::button>
                @endif
            </div>
        </div>

        {{-- The list says the same in words. --}}
        <div
            class="capell-widget-picker-preview"
            aria-hidden="true"
        >
            <template x-if="chosen">
                <div>
                    <div class="capell-widget-picker-picture">
                        <img
                            alt=""
                            x-show="picture"
                            x-bind:src="picture"
                        />
                        <span
                            x-show="! picture"
                            x-html="chosen.icon"
                        ></span>
                    </div>
                    <b x-text="chosen.name"></b>
                    <p x-text="chosen.description"></p>
                    <p x-show="chosen.next" x-text="chosen.next"></p>
                </div>
            </template>
        </div>
    </div>

    <p class="capell-widget-picker-keys" aria-hidden="true">
        <kbd>↑</kbd>
        <kbd>↓</kbd>
        <kbd>←</kbd>
        <kbd>→</kbd>
        {{ __('capell-layout-builder::table.widget_picker_keys_choose') }}
        <kbd
            >{{ __('capell-layout-builder::table.widget_picker_key_enter') }}</kbd
        >
        {{ __('capell-layout-builder::table.widget_picker_keys_add') }}
        <kbd>Esc</kbd>
        {{ __('capell-layout-builder::table.widget_picker_keys_close') }}
    </p>
</div>
