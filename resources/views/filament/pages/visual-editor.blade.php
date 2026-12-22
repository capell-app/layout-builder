@php
    $layout = $this->layout();
    $publicPageUrl = $this->publicPageUrl();
@endphp

<div
    class="layout-builder-fullscreen"
    data-layout-builder-surface="fullscreen-editor"
>
    <header class="layout-builder-fullscreen-bar">
        <a
            href="{{ $this->backUrl() }}"
            class="layout-builder-fullscreen-back"
            data-layout-builder-action="back-to-page"
        >
            @svg('heroicon-o-arrow-left', 'h-4 w-4', ['aria-hidden' => 'true'])
            <span>{{ __('capell-layout-builder::button.back_to_page') }}</span>
        </a>

        <div class="layout-builder-fullscreen-heading">
            <h1 class="layout-builder-fullscreen-title">
                {{ $this->pageLabel() }}
            </h1>

            @if ($layout)
                <p
                    class="layout-builder-fullscreen-meta"
                    data-layout-builder-surface="fullscreen-layout-summary"
                >
                    {{-- The builder's own note says when the layout is shared, so the bar names the layout only. --}}
                    {{ trans_choice('capell-layout-builder::message.page_layout_summary', 0, ['layout' => $layout->name, 'count' => 0]) }}
                </p>
            @endif
        </div>

        @if ($publicPageUrl !== null)
            <x-filament::link
                :href="$publicPageUrl"
                target="_blank"
                rel="noopener noreferrer"
                size="sm"
                icon="heroicon-m-arrow-top-right-on-square"
                class="layout-builder-fullscreen-view-page"
                data-layout-builder-action="view-page"
            >
                {{ __('capell-admin::button.view_page') }}
            </x-filament::link>
        @endif

        @if ($layout)
            <div
                class="layout-builder-fullscreen-publish"
                data-layout-builder-surface="fullscreen-publish"
            >
                @if ($this->sendsChangesForReview())
                    <x-filament::button
                        tag="a"
                        size="sm"
                        :href="$this->backUrl()"
                    >
                        {{ __('capell-admin::button.send_for_review') }}
                    </x-filament::button>
                @else
                    @if ($this->publishPageAction->isVisible())
                        {{ $this->publishPageAction }}
                    @endif

                    <x-filament-actions::group
                        :actions="[$this->schedulePageAction, $this->unpublishPageAction]"
                        icon="heroicon-m-chevron-down"
                        color="gray"
                        size="sm"
                        :label="__('capell-layout-builder::button.schedule_or_unpublish')"
                        dropdown-placement="bottom-end"
                    />
                @endif
            </div>
        @endif
    </header>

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
                    {{ __('capell-layout-builder::button.back_to_page') }}
                </x-filament::button>
            </div>
        @endif
    </main>

    <x-filament-actions::modals />
</div>
