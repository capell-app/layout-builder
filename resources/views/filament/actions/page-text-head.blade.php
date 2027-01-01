{{-- Under the page's name in the window for its text: what the text is, why it cannot be changed, and the page's own form. --}}
@if ($refusal !== null)
    <span
        class="layout-builder-widget-form-about"
        role="alert"
        >{{ $refusal }}</span
    >
@else
    <span
        class="layout-builder-widget-form-about"
        >{{ __('capell-layout-builder::message.page_text_about') }}</span
    >
@endif

@if ($url !== null)
    <a
        class="layout-builder-widget-form-link"
        href="{{ $url }}"
        target="_blank"
        rel="noopener"
        data-layout-builder-action="open-page-in-new-tab"
    >
        {{ __('capell-layout-builder::button.open_page_details_in_new_tab') }}
        @svg('heroicon-m-arrow-top-right-on-square')
    </a>
@endif
