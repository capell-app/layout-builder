{{-- In the page form: the same running editor over the whole window, or the full-screen editor in another tab. --}}
<button
    type="button"
    class="layout-builder-toolbar-button layout-builder-says-its-name"
    data-layout-builder-action="full-screen"
    x-on:click="toggleFullWindow()"
    x-bind:aria-pressed="fullWindow ? 'true' : 'false'"
>
    <span
        class="layout-builder-more-room-label"
        x-show="! fullWindow"
    >
        @svg('heroicon-o-arrows-pointing-out', 'h-4 w-4', ['aria-hidden' => 'true'])
        {{ __('capell-layout-builder::button.full_screen') }}</span
    >
    <span
        class="layout-builder-more-room-label"
        x-show="fullWindow"
        x-cloak
    >
        @svg('heroicon-o-arrows-pointing-in', 'h-4 w-4', ['aria-hidden' => 'true'])
        {{ __('capell-layout-builder::button.back_to_page_form') }}</span
    >
</button>

@if (($newTabUrl = $this->newTabUrl()) !== null)
    <a
        class="layout-builder-toolbar-button"
        href="{{ $newTabUrl }}"
        target="_blank"
        rel="noopener"
        title="{{ __('capell-layout-builder::button.open_in_new_tab') }}"
        data-layout-builder-action="open-editor-in-new-tab"
        x-on:click="openInNewTab($event)"
    >
        @svg('heroicon-o-arrow-top-right-on-square', 'h-4 w-4', ['aria-hidden' => 'true'])
        <span>{{ __('capell-layout-builder::button.open_in_new_tab') }}</span>
    </a>
@endif
