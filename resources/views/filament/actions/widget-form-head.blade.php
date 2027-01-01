{{-- Under the widget's name in its full-screen form: what it does, where else a change shows, and its own page. --}}
@if ($source !== null)
    <span class="layout-builder-widget-source">{{ $source->label() }}</span>
@endif

@if (filled($summary))
    <span class="layout-builder-widget-form-about"
        >{{ $summary }} {{ $source?->nextStep($mayAddItems ?? true) }}</span
    >
@endif

<span
    >{{ __('capell-layout-builder::message.' . ($mayMakeOwnCopy ? 'edit_widget_linked' : 'edit_widget_linked_ask')) }}</span
>

@if ($url !== null)
    <a
        class="layout-builder-widget-form-link"
        href="{{ $url }}"
        target="_blank"
        rel="noopener"
        data-layout-builder-action="open-widget-in-new-tab"
    >
        {{ __('capell-layout-builder::button.open_widget_in_new_tab') }}
        @svg('heroicon-m-arrow-top-right-on-square')
    </a>
@endif
