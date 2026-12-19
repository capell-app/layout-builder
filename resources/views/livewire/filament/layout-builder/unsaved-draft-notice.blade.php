@if ($this->unsavedLayoutDraftAvailable)
    <aside
        class="layout-builder-impact-note layout-builder-impact-note-warning"
        role="status"
        data-layout-builder-surface="unsaved-draft"
    >
        @svg('heroicon-o-arrow-uturn-left', 'layout-builder-impact-note-icon')

        <span class="layout-builder-impact-note-text">
            {{ __('capell-layout-builder::message.unsaved_layout_draft') }}
        </span>

        <x-filament::link
            tag="button"
            wire:click="restoreUnsavedLayoutDraft"
        >
            {{ __('capell-layout-builder::button.restore_unsaved_changes') }}
        </x-filament::link>

        <x-filament::link
            tag="button"
            color="gray"
            wire:click="discardUnsavedLayoutDraft"
        >
            {{ __('capell-layout-builder::button.discard_unsaved_changes') }}
        </x-filament::link>
    </aside>
@endif
