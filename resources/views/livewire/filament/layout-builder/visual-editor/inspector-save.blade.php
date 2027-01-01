{{-- What a save does, and in the page form the panel's one button. It names a form, so it can sit outside the area that scrolls. --}}
@php
    $hasWords = $this->inspectorAssetIndex !== null;
    $wordsNote = $hasWords ? $this->inspectorWordsNote() : null;
    $toDraft = $hasWords && ! $this->savesInPageDraft && $this->inspectorWordsGoToDraft();
    // With words on show, what is said about the widget's settings matters only once one was changed.
    $whenSettingsChanged = $hasWords ? "hasUnsavedInspectorText(['Widget'])" : null;
@endphp

<div
    class="layout-builder-inspector-save"
    data-layout-builder-surface="inspector-save"
>
    @if ($wordsNote !== null)
        <p
            class="layout-builder-inspector-note"
            data-layout-builder-surface="inspector-words-note"
        >
            {{ $wordsNote }}
        </p>
    @endif

    @if ($this->inspectorWidgetData !== null && $this->inspectorWidgetShowsElsewhere())
        <p
            class="layout-builder-inspector-note"
            data-layout-builder-surface="inspector-fields-note"
            @if ($whenSettingsChanged !== null) x-show="{{ $whenSettingsChanged }}" x-cloak @endif
        >
            {{ $hasWords ? __('capell-layout-builder::message.inspector_settings_used_elsewhere') : __('capell-layout-builder::message.' . ($this->canEditLayout() ? 'inspector_used_elsewhere' : 'inspector_used_elsewhere_ask')) }}
        </p>
    @endif

    @if ($toDraft && blank($this->getCurrentWorkspaceId()))
        <p
            class="layout-builder-inspector-note"
            data-layout-builder-surface="inspector-draft-note"
            x-show="{{ $whenSettingsChanged }}"
            x-cloak
        >
            {{ __('capell-layout-builder::message.inspector_settings_not_in_draft') }}
        </p>
    @endif

    <p
        class="layout-builder-inspector-note layout-builder-inspector-upload-failed"
        data-layout-builder-surface="inspector-upload-failed"
        role="alert"
        x-show="inspectorUploadFailed"
        x-cloak
    >
        {{ __('capell-layout-builder::message.inspector_upload_failed') }}
    </p>

    {{-- The full-screen editor has one Save, in its bar. The panel says there what the bar waits for. --}}
    @if ($this->fullScreen)
        <p
            class="layout-builder-inspector-note"
            role="status"
            x-show="inspectorUploading"
            x-cloak
        >
            {{ __('capell-layout-builder::button.uploading') }}
        </p>
    @else
        <x-filament::button
            type="submit"
            :form-id="'layout-builder-inspector-' . ($hasWords ? 'words' : 'fields')"
            class="layout-builder-inspector-save-button"
            wire:loading.attr="disabled"
            wire:target="saveInspector"
            x-bind:disabled="inspectorUploading"
        >
            <span
                x-show="inspectorUploading"
                x-cloak
                role="status"
            >
                {{ __('capell-layout-builder::button.uploading') }}
            </span>
            <span x-show="! inspectorUploading">
                @if ($toDraft)
                    <span x-show="! {{ $whenSettingsChanged }}">
                        {{ __('capell-layout-builder::button.save_asset_draft') }}
                    </span>
                    <span
                        x-show="{{ $whenSettingsChanged }}"
                        x-cloak
                    >
                        {{ __('capell-layout-builder::button.save_changes') }}
                    </span>
                @else
                    {{ __('capell-layout-builder::button.save_changes') }}
                @endif
            </span>
        </x-filament::button>
    @endif
</div>
