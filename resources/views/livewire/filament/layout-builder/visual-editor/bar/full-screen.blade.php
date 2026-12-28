{{--
    The full-screen editor has one bar, and it belongs to the page around the builder: visual-editor-bar.blade.php.
    The builder puts its own parts into that bar. They go with it when the person changes to the page's list of words.
--}}
<template x-teleport='[data-layout-builder-surface="bar-now"]'>
    <p class="layout-builder-bar-now-line">
        {{-- First, so that a short bar cuts the words the Save button says anyway and never these. --}}
        @if ($this->layoutIsSharedWithOtherPages && ! $this->saysLayoutNeedsPublishRight())
            <span
                data-layout-builder-surface="layout-usage"
                title="{{ trans_choice('capell-layout-builder::message.layout_changes_other_pages', $this->otherPagesUsingLayoutCount, ['count' => $this->otherPagesUsingLayoutCount]) }}"
                >{{ trans_choice('capell-layout-builder::message.layout_changes_other_pages', $this->otherPagesUsingLayoutCount, ['count' => $this->otherPagesUsingLayoutCount]) }}</span
            >
        @endif
    </p>
</template>

<template x-teleport='[data-layout-builder-surface="bar-tools"]'>
    <div
        class="layout-builder-bar-tools-row"
        data-layout-builder-surface="toolbar"
    >
        {{-- Redo and the sizes are needed now and then, so they stand in the menu behind the arrow (ArrangesTheBar). --}}
        <div x-init="followPageLock($el)">
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.bar.history', ['hasRedo' => false])
        </div>

        @if ($this->showsAssistant())
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.bar.assistant')
        @endif

        <div
            x-show="actionLoading"
            x-cloak
            class="layout-builder-action-inline-loading"
        >
            @svg('heroicon-o-arrow-path', 'h-4 w-4 animate-spin')
            <span>
                {{ __('capell-layout-builder::message.editor_loading') }}
            </span>
        </div>
    </div>
</template>

@include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.bar.saving-slots')
