@php
    use Capell\LayoutBuilder\Actions\ResolveWidgetPickerPreviewAction;
    use Capell\LayoutBuilder\Models\Widget;

    $record = $getRecord();
@endphp

@once
    <style>
        .capell-layout-builder-widget-selection-card-record {
            padding: 0;
            position: relative;
        }

        .capell-layout-builder-widget-selection-card-record.fi-ta-record-with-content-prefix {
            grid-template-columns: minmax(0, 1fr);
        }

        .capell-layout-builder-widget-selection-card-record > .fi-ta-record-content-ctn {
            min-width: 0;
            padding: 0;
        }

        .fi-ta-content-ctn .fi-ta-content .capell-layout-builder-widget-selection-card-record > .fi-ta-record-content-ctn .fi-ta-record-content {
            padding: 0;
        }
    </style>
@endonce

@if ($record instanceof Widget)
    @php
        $preview = ResolveWidgetPickerPreviewAction::run($record);
    @endphp

    <article
        @class([
            'h-full overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10',
            'opacity-70' => $preview->disabled,
        ])
        aria-disabled="{{ $preview->disabled ? 'true' : 'false' }}"
    >
        @if ($preview->imageUrl !== null)
            <div
                class="relative aspect-[16/10] w-full overflow-hidden bg-gray-100 dark:bg-gray-950"
            >
                <img
                    src="{{ $preview->imageUrl }}"
                    alt="{{ __('capell-layout-builder::table.widget_preview_alt', ['widget' => $preview->name]) }}"
                    class="h-full w-full object-cover"
                    loading="lazy"
                />
            </div>
        @else
            <div
                role="img"
                aria-label="{{ __('capell-layout-builder::table.widget_icon_alt', ['widget' => $preview->name]) }}"
                class="flex items-center px-4 pt-4"
            >
                <x-filament::icon
                    :icon="$preview->icon"
                    class="h-8 w-8 text-gray-400 dark:text-gray-500"
                    aria-hidden="true"
                />
            </div>
        @endif

        <div class="space-y-1 p-4 text-start">
            <div class="min-w-0">
                <h3
                    class="text-base font-semibold break-words text-gray-950 dark:text-white"
                >
                    {{ $preview->name }}
                </h3>

                <p class="mt-1 line-clamp-2 text-sm text-gray-500 dark:text-gray-400">
                    {{ $preview->description !== '' ? $preview->description : __('capell-layout-builder::table.widget_description_fallback', ['widget' => $preview->name]) }}
                </p>

                @if ($preview->source !== null)
                    <span
                        class="layout-builder-widget-source mt-2"
                        >{{ $preview->source->label() }}</span
                    >
                @endif

                @if ($preview->disabled)
                    <x-filament::badge
                        color="danger"
                        size="sm"
                        class="mt-1 w-fit"
                    >
                        {{ __('capell-admin::generic.disabled') }}
                    </x-filament::badge>
                @endif
            </div>
        </div>
    </article>
@endif
