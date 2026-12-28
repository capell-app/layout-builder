{{--
    The full-screen editor's one bar. What a person needs all the time stands in it, and at the right one button: the rest is
    in the menu behind its arrow (ArrangesTheBar). At most four controls, which editor-top-bar.test.mjs holds it to. The
    builder fills the places marked wire:ignore: bar/full-screen.blade.php and bar/saving-slots.blade.php.
--}}

<header
    class="layout-builder-fullscreen-bar"
    data-layout-builder-surface="bar"
>
    <a
        href="{{ $this->backUrl() }}"
        class="layout-builder-fullscreen-back"
        title="{{ __('capell-layout-builder::button.page_details') }}"
        data-layout-builder-action="back-to-page"
    >
        @svg('heroicon-o-arrow-left', 'h-4 w-4', ['aria-hidden' => 'true'])
        <span>{{ __('capell-layout-builder::button.page_details') }}</span>
    </a>

    <div class="layout-builder-fullscreen-heading">
        <h1
            class="layout-builder-fullscreen-title"
            title="{{ $this->pageLabel() }}"
        >
            {{ $this->pageLabel() }}
        </h1>

        {{-- What is true right now and has to be known, and only while it is. --}}
        <div
            wire:ignore
            data-layout-builder-surface="bar-now"
        ></div>
    </div>

    <div
        wire:ignore
        class="layout-builder-bar-tools"
        data-layout-builder-surface="bar-tools"
    ></div>

    {{-- The button belongs to the builder, which holds what is typed. --}}
    <div
        wire:ignore
        data-layout-builder-surface="bar-save"
    ></div>
</header>
