<div
    x-show="compactPanels && selectedPreviewAction()"
    x-cloak
    class="layout-builder-drawer-backdrop"
    data-layout-builder-surface="inspector-backdrop"
    x-on:click="clearSelectedPreviewNode()"
></div>

<aside
    x-ref="inspectorPanel"
    x-show="selectedPreviewAction()"
    x-cloak
    x-transition
    tabindex="-1"
    class="layout-builder-inspector-panel"
    data-layout-builder-surface="inspector"
    aria-live="polite"
    x-bind:role="compactPanels ? 'dialog' : null"
    x-bind:aria-modal="compactPanels ? 'true' : null"
    x-bind:aria-labelledby="compactPanels ? 'layout-builder-inspector-title' : null"
    x-trap.noscroll="compactPanels && Boolean(selectedPreviewAction())"
>
    {{-- Outside the templates below: Livewire owns the widget form and cannot update markup inside x-if. --}}
    <div
        class="layout-builder-inspector-stack"
        x-show="selectedPreviewAction()"
    >
        <div class="layout-builder-inspector-header">
            <div>
                <h3
                    id="layout-builder-inspector-title"
                    x-text="selectedPreviewLabel()"
                ></h3>
            </div>

            <div class="layout-builder-inspector-header-actions">
                <span x-text="selectedPreviewKind()"></span>
                <button
                    type="button"
                    class="layout-builder-inspector-close"
                    x-on:click="clearSelectedPreviewNode()"
                    title="{{ __('capell-layout-builder::button.close') }}"
                    aria-label="{{ __('capell-layout-builder::button.close') }}"
                >
                    @svg('heroicon-o-x-mark', 'h-4 w-4')
                </button>
            </div>
        </div>

        @if ($this->showsInspectorFields())
            <div
                x-effect="syncInspectorFields()"
                x-show="inspectorFieldsShown()"
            >
                @include('capell-layout-builder::livewire.filament.layout-builder.inspector-widget-fields')
            </div>
        @endif
    </div>

    <template x-if="selectedPreviewAction()">
        <div class="layout-builder-inspector-stack">
            <dl class="layout-builder-inspector-card">
                <template
                    x-for="row in selectedPreviewMetaRows()"
                    :key="row.label"
                >
                    <div class="layout-builder-inspector-field">
                        <dt x-text="row.label"></dt>
                        <dd x-text="row.value"></dd>
                    </div>
                </template>
            </dl>

            <div class="layout-builder-inspector-card">
                <div class="layout-builder-inspector-actions-grid">
                    <x-filament::button
                        size="sm"
                        color="primary"
                        icon="heroicon-o-pencil-square"
                        class="layout-builder-inspector-action"
                        x-show="! selectedPreviewAction()?.isMissing && ! inspectorFieldsShown()"
                        x-bind:data-layout-builder-action="
                                    selectedPreviewAction()?.type === 'container' ? 'edit-container' : 'edit-widget'
                                "
                        x-on:click="
                                    selectedPreviewAction()?.type === 'container'
                                        ? openContainerEditor(selectedNode)
                                        : openWidgetEditor(selectedNode)
                                "
                    >
                        <span>
                            {{ __('capell-layout-builder::button.edit') }}
                        </span>
                    </x-filament::button>

                    <x-filament::button
                        size="sm"
                        color="gray"
                        class="layout-builder-inspector-action layout-builder-inspector-action-secondary"
                        x-show="selectedPreviewAction()?.type === 'widget' && ! selectedPreviewAction()?.isMissing"
                        x-bind:disabled="! selectedPreviewAction()?.canEditLayout"
                        x-on:click="runSelectedPreviewAction('makeIndependentWidgetCopy', $event.currentTarget)"
                    >
                        {{ __('capell-layout-builder::button.make_independent_widget_copy') }}
                    </x-filament::button>

                    <x-filament::button
                        size="sm"
                        color="gray"
                        icon="heroicon-o-arrow-path"
                        class="layout-builder-inspector-action layout-builder-inspector-action-secondary"
                        x-show="selectedPreviewAction()?.isMissing"
                        x-bind:disabled="! selectedPreviewAction()?.canEditLayout"
                        x-on:click="
                                    runPreviewAction(
                                        'addWidget',
                                        {
                                            containerKey: selectedPreviewAction()?.containerKey,
                                            position: selectedPreviewAction()?.widgetIndex,
                                            replaceIndex: selectedPreviewAction()?.widgetIndex,
                                        },
                                        {},
                                        $event.currentTarget,
                                    )
                                "
                    >
                        <span>
                            {{ __('capell-layout-builder::button.replace_widget') }}
                        </span>
                    </x-filament::button>

                    <x-filament::button
                        size="sm"
                        color="gray"
                        icon="heroicon-o-square-2-stack"
                        class="layout-builder-inspector-action layout-builder-inspector-action-secondary"
                        x-show="! selectedPreviewAction()?.isMissing"
                        x-bind:disabled="! selectedPreviewAction()?.canEditLayout"
                        x-on:click="
                                    runSelectedPreviewAction(
                                        selectedPreviewAction()?.type === 'container'
                                            ? 'duplicateContainer'
                                            : 'duplicateWidget',
                                        $event.currentTarget,
                                    )
                                "
                    >
                        <span
                            x-text="
                                        selectedPreviewAction()?.type === 'container'
                                            ? actionLabels.duplicateContainer
                                            : actionLabels.duplicate
                                    "
                        ></span>
                    </x-filament::button>

                    <x-filament::button
                        size="sm"
                        color="gray"
                        icon="heroicon-o-eye-slash"
                        class="layout-builder-inspector-action layout-builder-inspector-action-secondary"
                        data-layout-builder-action="toggle-container-hidden"
                        x-show="selectedPreviewAction()?.type === 'container'"
                        x-bind:disabled="! selectedPreviewAction()?.canToggleHidden"
                        x-bind:aria-describedby="
                                        selectedPreviewAction()?.isLinkedToPreset ? 'layout-builder-hide-container-linked' : null
                                    "
                        x-on:click="runSelectedPreviewAction('toggleContainerHidden', $event.currentTarget)"
                    >
                        <span
                            x-text="
                                        selectedPreviewAction()?.isHidden
                                            ? actionLabels.showContainer
                                            : actionLabels.hideContainer
                                    "
                        ></span>
                    </x-filament::button>

                    <x-filament::button
                        size="sm"
                        color="danger"
                        outlined
                        icon="heroicon-o-trash"
                        class="layout-builder-inspector-action layout-builder-inspector-action-danger"
                        x-bind:disabled="! selectedPreviewAction()?.canEditLayout"
                        x-on:click="
                                    runSelectedPreviewAction(
                                        selectedPreviewAction()?.type === 'container'
                                            ? 'removeContainer'
                                            : 'removeWidget',
                                        $event.currentTarget,
                                    )
                                "
                    >
                        <span>
                            {{ __('capell-layout-builder::button.remove') }}
                        </span>
                    </x-filament::button>
                </div>

                <p
                    id="layout-builder-hide-container-linked"
                    class="layout-builder-inspector-note"
                    x-show="selectedPreviewAction()?.type === 'container' && selectedPreviewAction()?.isLinkedToPreset"
                    x-cloak
                >
                    {{ __('capell-layout-builder::message.hide_container_linked') }}
                </p>
            </div>

            <div
                class="layout-builder-inspector-card layout-builder-inspector-widget-controls"
                x-show="selectedPreviewHasWidgetControls()"
                x-cloak
            >
                <h4>{{ __('capell-layout-builder::button.controls') }}</h4>

                <div class="layout-builder-inspector-stack-buttons">
                    <x-filament::button
                        size="sm"
                        color="gray"
                        icon="heroicon-o-cog-6-tooth"
                        class="layout-builder-inspector-row-button"
                        data-layout-builder-action="edit-layout-widget"
                        x-show="selectedPreviewAction()?.hasLayoutSettings"
                        x-on:click="runSelectedPreviewAction('editLayoutWidget', $event.currentTarget)"
                    >
                        <span>
                            {{ __('capell-layout-builder::button.edit_layout_widget') }}
                        </span>
                    </x-filament::button>

                    <x-filament::button
                        size="sm"
                        color="gray"
                        icon="heroicon-o-arrows-right-left"
                        class="layout-builder-inspector-row-button"
                        x-show="selectedPreviewAction()?.canTogglePageAssets"
                        x-on:click="runSelectedPreviewAction('togglePageAssets', $event.currentTarget)"
                    >
                        <span
                            x-text="selectedPreviewAction()?.toggleAssetsLabel"
                        ></span>
                    </x-filament::button>

                    <template
                        x-for="assetType in selectedPreviewAssetTypeDescriptors()"
                        :key="assetType.type"
                    >
                        <div class="layout-builder-inspector-asset-row">
                            <p
                                class="layout-builder-inspector-asset-row-label"
                                x-show="selectedPreviewAssetTypeDescriptors().length > 1"
                                x-text="assetType.label"
                            ></p>

                            <div
                                class="layout-builder-inspector-asset-row-actions"
                            >
                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    icon="heroicon-o-magnifying-glass"
                                    class="layout-builder-inspector-row-button"
                                    x-on:click="
                                                runSelectedPreviewAction(
                                                    'selectAsset',
                                                    $event.currentTarget,
                                                    assetType.type,
                                                )
                                            "
                                >
                                    <span x-text="assetType.selectLabel"></span>
                                </x-filament::button>

                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    outlined
                                    icon="heroicon-o-plus-circle"
                                    class="layout-builder-inspector-row-button layout-builder-inspector-row-button-secondary"
                                    x-on:click="
                                                runSelectedPreviewAction(
                                                    'addAsset',
                                                    $event.currentTarget,
                                                    assetType.type,
                                                )
                                            "
                                >
                                    <span x-text="assetType.createLabel"></span>
                                </x-filament::button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </template>
</aside>
