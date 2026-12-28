@php
    $layout = $this->layout();
@endphp

<div
    class="layout-builder-fullscreen"
    data-layout-builder-surface="fullscreen-editor"
>
    @include('capell-layout-builder::filament.pages.visual-editor-bar', ['layout' => $layout])

    {{-- What waits, when it goes live, and what can be done about it: bar/full-screen.blade.php. Empty, it takes no room. --}}
    <div
        wire:ignore
        class="layout-builder-fullscreen-waiting"
        data-layout-builder-surface="bar-waiting"
    ></div>

    {{-- Publish would put these live too, and nothing on this screen shows them. --}}
    @if ($layout && ($pageFormChanges = $this->pageFormChangesLine()) !== null)
        <p
            class="layout-builder-fullscreen-note"
            data-layout-builder-surface="page-form-changes"
        >
            {{ $pageFormChanges }}
            <a
                href="{{ $this->backUrl() }}"
                >{{ __('capell-layout-builder::button.check_page_details') }}</a
            >
        </p>
    @endif

    <main class="layout-builder-fullscreen-body">
        @if ($layout)
            @livewire($this->layoutBuilderComponent(), $this->layoutBuilderParameters(), key('visual-editor-layout-builder-' . $layout->getKey()))
        @else
            <div
                class="layout-builder-fullscreen-empty"
                data-layout-builder-surface="fullscreen-no-layout"
            >
                <p>
                    {{ __('capell-layout-builder::message.visual_editor_no_layout') }}
                </p>

                <x-filament::button
                    tag="a"
                    :href="$this->backUrl()"
                    icon="heroicon-o-arrow-left"
                >
                    {{ __('capell-layout-builder::button.page_details') }}
                </x-filament::button>
            </div>
        @endif
    </main>

    <x-filament-actions::modals />
</div>
