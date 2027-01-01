{{-- The selected widget's words and settings, for the visual editor's right-hand inspector. --}}
@if ($this->inspectorWidgetId !== null)
    @if ($this->inspectorAssetIndex !== null)
        @if ($this->inspectorAssetLabels !== [])
            <div
                class="layout-builder-inspector-items"
                role="group"
                aria-label="{{ __('capell-layout-builder::generic.inspector_items') }}"
            >
                @foreach ($this->inspectorAssetLabels as $assetIndex => $assetLabel)
                    <button
                        type="button"
                        class="layout-builder-inspector-item"
                        wire:key="layout-builder-inspector-item-{{ $assetIndex }}"
                        x-on:click="showInspectorItem({{ $assetIndex }})"
                        aria-pressed="{{ $assetIndex === $this->inspectorAssetIndex ? 'true' : 'false' }}"
                        title="{{ __('capell-layout-builder::button.tip_inspector_item', ['item' => $assetLabel]) }}"
                    >
                        {{ $assetLabel }}
                    </button>
                @endforeach
            </div>
        @endif

        <form
            id="layout-builder-inspector-words"
            class="layout-builder-inspector-fields"
            wire:key="layout-builder-inspector-words-{{ $this->inspectorWidgetId }}-{{ $this->inspectorAssetKey }}"
            x-on:submit.prevent="$wire.fullScreen || saveInspectorPanel()"
            novalidate
            data-layout-builder-surface="inspector-words"
        >
            {{ $this->inspectorWordsForm }}
        </form>
    @endif

    @if ($this->inspectorWidgetData !== null)
        <form
            id="layout-builder-inspector-fields"
            class="layout-builder-inspector-fields"
            wire:key="layout-builder-inspector-fields-{{ $this->inspectorWidgetId }}"
            x-on:submit.prevent="$wire.fullScreen || saveInspectorPanel()"
            novalidate
            data-layout-builder-surface="inspector-fields"
        >
            {{ $this->inspectorWidgetForm }}
        </form>

        @if (($settingsElsewhere = $this->inspectorSettingsElsewhere()) !== [])
            <button
                type="button"
                class="layout-builder-inspector-elsewhere"
                data-layout-builder-action="see-changed-settings"
                x-on:click="editFullScreen()"
            >
                <span
                    >{{ trans_choice('capell-layout-builder::message.inspector_settings_elsewhere', count($settingsElsewhere), ['count' => count($settingsElsewhere)]) }}</span
                >
                <small
                    >{{ implode(' · ', array_slice($settingsElsewhere, 0, 3)) }}</small
                >
            </button>
        @endif
    @endif

    @if ($this->inspectorKindIsGone())
        <div
            class="layout-builder-inspector-note"
            role="status"
        >
            <p>
                {{ __('capell-layout-builder::message.inspector_kind_is_gone') }}
            </p>

            <x-filament::button
                size="sm"
                color="danger"
                icon="heroicon-m-trash"
                data-layout-builder-action="remove-widget-of-removed-package"
                x-show="selectedPreviewAction()?.canEditLayout"
                x-on:click="runSelectedPreviewAction('removeWidget', $event.currentTarget)"
            >
                {{ __('capell-layout-builder::button.remove') }}
            </x-filament::button>
        </div>
    @endif

    @if ($this->inspectorSettingsAreOutOfReach())
        <p
            class="layout-builder-inspector-note"
            data-layout-builder-surface="inspector-settings-out-of-reach"
        >
            {{ $this->inspectorSettingsOutOfReachReason() }}
        </p>
    @endif
@endif
