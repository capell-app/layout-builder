{{-- On a narrow screen this is a drawer with nothing behind it: the page stays in view, and clicking other words on it
     moves to their field. --}}
@php
    use Illuminate\Support\Js;

    // Everything that can be done to the selected area or widget, apart from its one main button. Each says what it does.
    $moves = [
        ['name' => 'panel-move-up', 'icon' => 'heroicon-m-arrow-up', 'label' => 'move_up', 'by' => -1],
        ['name' => 'panel-move-down', 'icon' => 'heroicon-m-arrow-down', 'label' => 'move_down', 'by' => 1],
    ];
    $menu = [
        ['name' => 'repeat-widget', 'icon' => 'heroicon-m-square-2-stack', 'label' => 'duplicate_widget', 'tip' => 'tip_duplicate_widget', 'run' => 'duplicateWidget', 'for' => 'widget'],
        ['name' => 'separate-copy', 'icon' => 'heroicon-m-document-duplicate', 'label' => 'make_independent_widget_copy', 'tip' => 'tip_make_independent_widget_copy', 'run' => 'makeIndependentWidgetCopy', 'for' => 'widget'],
        ['name' => 'edit-layout-widget', 'icon' => 'heroicon-m-cog-6-tooth', 'label' => 'edit_layout_widget', 'tip' => 'tip_edit_layout_widget', 'run' => 'editLayoutWidget', 'for' => 'widget', 'when' => 'hasLayoutSettings'],
        ['name' => 'own-items', 'icon' => 'heroicon-m-arrows-right-left', 'label' => 'convert_page_assets', 'tip' => 'tip_convert_page_assets', 'run' => 'togglePageAssets', 'for' => 'widget', 'when' => 'canGivePageItsOwnItems'],
        ['name' => 'shared-items', 'icon' => 'heroicon-m-arrows-right-left', 'label' => 'convert_widget_assets', 'tip' => 'tip_convert_widget_assets', 'run' => 'togglePageAssets', 'for' => 'widget', 'when' => 'canUseSharedItems'],
        ['name' => 'duplicate-container', 'icon' => 'heroicon-m-square-2-stack', 'label' => 'duplicate_container', 'tip' => 'tip_duplicate_container', 'run' => 'duplicateContainer', 'for' => 'container'],
        ['name' => 'hide-widget', 'icon' => 'heroicon-m-eye-slash', 'label' => 'hide_widget', 'tip' => 'tip_hide_widget', 'run' => 'toggleWidgetHidden', 'for' => 'widget', 'when' => 'isShown'],
        ['name' => 'show-widget', 'icon' => 'heroicon-m-eye', 'label' => 'show_widget', 'tip' => 'tip_show_widget', 'run' => 'toggleWidgetHidden', 'for' => 'widget', 'when' => 'isHidden'],
        ['name' => 'hide-container', 'icon' => 'heroicon-m-eye-slash', 'label' => 'hide_container', 'tip' => 'tip_hide_container', 'run' => 'toggleContainerHidden', 'for' => 'container', 'when' => 'isShown'],
        ['name' => 'show-container', 'icon' => 'heroicon-m-eye', 'label' => 'show_container', 'tip' => 'tip_show_container', 'run' => 'toggleContainerHidden', 'for' => 'container', 'when' => 'isHidden'],
        ['name' => 'remove-widget', 'icon' => 'heroicon-m-trash', 'label' => 'remove_from_layout', 'tip' => 'tip_remove_widget', 'run' => 'removeWidget', 'for' => 'widget', 'danger' => true],
        ['name' => 'remove-container', 'icon' => 'heroicon-m-trash', 'label' => 'remove_from_layout', 'tip' => 'tip_remove_container', 'run' => 'removeContainer', 'for' => 'container', 'danger' => true],
    ];
@endphp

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
    x-bind:aria-labelledby="compactPanels ? 'layout-builder-inspector-title' : null"
>
    <div class="layout-builder-inspector-header">
        <h3
            id="layout-builder-inspector-title"
            x-text="selectedPreviewLabel()"
        ></h3>

        <div class="layout-builder-inspector-header-actions">
            {{-- On a phone hiding is one of the few things done, so it stands beside the name instead of in the menu. --}}
            <button
                type="button"
                class="layout-builder-inspector-close layout-builder-phone-only"
                data-layout-builder-action="phone-hide"
                x-show="! selectedPreviewAction()?.isMissing && selectedPreviewAction()?.canToggleHidden"
                x-on:click="toggleSelectedHidden()"
                x-bind:title="selectedHideLabel()"
                x-bind:aria-label="selectedHideLabel()"
            >
                <span x-show="! selectedPreviewAction()?.isHidden">
                    @svg('heroicon-m-eye-slash', 'h-5 w-5')
                </span>
                <span x-show="selectedPreviewAction()?.isHidden">
                    @svg('heroicon-m-eye', 'h-5 w-5')
                </span>
            </button>

            {{-- Livewire must not close the menu when it draws the panel again. --}}
            <details
                class="layout-builder-inspector-menu"
                data-layout-builder-surface="inspector-more"
                wire:ignore.self
                x-show="selectedPreviewAction()?.canEditLayout"
                x-on:click.outside="$el.open = false"
            >
                <summary
                    class="layout-builder-inspector-close"
                    title="{{ __('capell-layout-builder::button.inspector_menu') }}"
                    aria-label="{{ __('capell-layout-builder::button.inspector_menu') }}"
                >
                    @svg('heroicon-m-ellipsis-vertical', 'h-5 w-5')
                </summary>

                <div class="layout-builder-inspector-menu-list">
                    {{-- The page itself has no buttons over it on a phone, so what they do is here. --}}
                    @foreach (['add-widget-below' => 'add_widget_below', 'add-section-below' => 'add_section_below'] as $addition => $additionLabel)
                        <button
                            type="button"
                            class="layout-builder-inspector-menu-item layout-builder-phone-only"
                            data-layout-builder-action="{{ $addition }}"
                            x-show="! selectedPreviewAction()?.isMissing"
                            x-bind:disabled="! mayAddBelowSelected({{ Js::from($addition) }})"
                            x-on:click="
                                closeInspectorMenus()
                                addBelowSelected({{ Js::from($addition) }})
                            "
                        >
                            @svg('heroicon-m-plus')
                            <span>
                                {{ __('capell-layout-builder::button.' . $additionLabel) }}
                            </span>
                        </button>
                    @endforeach

                    @foreach ($moves as $move)
                        <button
                            type="button"
                            class="layout-builder-inspector-menu-item"
                            data-layout-builder-action="{{ $move['name'] }}"
                            x-show="! selectedPreviewAction()?.isMissing"
                            x-bind:disabled="previewReorderIsLocked() || previewMoveBy(selectedNode, {{ $move['by'] }}) === null"
                            x-on:click="
                                closeInspectorMenus()
                                movePreviewNodeBy(selectedNode, {{ $move['by'] }}, 'move')
                            "
                        >
                            @svg($move['icon'])
                            <span>
                                {{ __('capell-layout-builder::button.' . $move['label']) }}
                            </span>
                        </button>
                    @endforeach

                    @foreach ($menu as $item)
                        <button
                            type="button"
                            @class([
        'layout-builder-inspector-menu-item',
        'layout-builder-inspector-menu-item-danger' => $item['danger'] ?? false,
    ])
                            data-layout-builder-action="{{ $item['name'] }}"
                            x-show="inspectorMenuShows({{ Js::from($item['for']) }}, {{ Js::from($item['when'] ?? null) }}, {{ Js::from($item['danger'] ?? false) }})"
                            x-bind:disabled="! inspectorMenuAllows({{ Js::from($item['run']) }})"
                            x-on:click="
                                closeInspectorMenus()
                                runSelectedPreviewAction({{ Js::from($item['run']) }})
                            "
                        >
                            @svg($item['icon'])
                            <span>
                                {{ __('capell-layout-builder::button.' . $item['label']) }}
                                <small
                                    >{{ __('capell-layout-builder::button.' . $item['tip']) }}</small
                                >
                            </span>
                        </button>
                    @endforeach

                    <p
                        class="layout-builder-inspector-note"
                        x-show="selectedPreviewAction()?.isLinkedToPreset"
                    >
                        {{ __('capell-layout-builder::message.inspector_linked_preset') }}
                    </p>
                </div>
            </details>

            @if (($widgetUrl = $this->inspectorWidgetUrl()) !== null)
                <a
                    class="layout-builder-inspector-close"
                    href="{{ $widgetUrl }}"
                    target="_blank"
                    rel="noopener"
                    data-layout-builder-action="open-widget-in-new-tab"
                    x-show="inspectorFieldsShown()"
                    title="{{ __('capell-layout-builder::button.open_widget_in_new_tab') }}"
                    aria-label="{{ __('capell-layout-builder::button.open_widget_in_new_tab') }}"
                >
                    @svg('heroicon-m-arrow-top-right-on-square', 'h-5 w-5')
                </a>
            @endif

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

    <div class="layout-builder-inspector-scroll">
        <div class="layout-builder-inspector-intro">
            <span
                class="layout-builder-widget-source"
                data-layout-builder-surface="inspector-source"
                x-show="selectedPreviewAction()?.source"
                x-text="selectedPreviewAction()?.source"
            ></span>

            <p
                class="layout-builder-inspector-about"
                data-layout-builder-surface="inspector-summary"
                x-show="selectedPreviewAction()?.summary"
                x-text="[selectedPreviewAction()?.summary, selectedPreviewAction()?.nextStep].filter(Boolean).join(' ')"
            ></p>

            @if ($this->canEditInspectorWidgetFullScreen())
                <x-filament::button
                    size="sm"
                    :color="$this->inspectorOpensFullScreen ? 'primary' : 'gray'"
                    icon="heroicon-m-arrows-pointing-out"
                    class="layout-builder-inspector-action"
                    data-layout-builder-action="edit-widget-full-screen"
                    x-show="inspectorFieldsShown()"
                    x-on:click="editFullScreen()"
                >
                    {{ __('capell-layout-builder::button.edit_widget_full_screen') }}
                </x-filament::button>
            @endif

            <x-filament::button
                size="sm"
                icon="heroicon-m-pencil-square"
                class="layout-builder-inspector-action"
                data-layout-builder-action="edit-page-text"
                x-show="selectedPreviewAction()?.opensPageText"
                x-on:click="editPageText()"
            >
                {{ __('capell-layout-builder::button.edit_page_text') }}
            </x-filament::button>

            {{-- The one main thing to do with what is selected. For most widgets that is changing its fields, below. --}}
            <x-filament::button
                tag="a"
                size="sm"
                icon="heroicon-m-pencil-square"
                class="layout-builder-inspector-action"
                data-layout-builder-action="edit-page-words"
                x-show="selectedPreviewAction()?.wordsUrl"
                x-bind:href="selectedPreviewAction()?.wordsUrl"
            >
                {{ __('capell-layout-builder::button.edit_page_words') }}
            </x-filament::button>

            <x-filament::button
                size="sm"
                icon="heroicon-m-plus"
                class="layout-builder-inspector-action"
                data-layout-builder-action="add-first-widget"
                x-show="selectedPreviewAction()?.type === 'container' && selectedPreviewAction()?.widgetCount === 0 && selectedPreviewAction()?.canEditLayout && ! selectedPreviewAction()?.isLinkedToPreset"
                x-on:click="
                    runPreviewAction(
                        'addWidget',
                        { containerKey: selectedPreviewAction()?.containerKey },
                        {},
                        $event.currentTarget,
                    )
                "
            >
                {{ __('capell-layout-builder::button.add_first_widget') }}
            </x-filament::button>

            <x-filament::button
                size="sm"
                color="gray"
                icon="heroicon-m-adjustments-horizontal"
                class="layout-builder-inspector-action"
                data-layout-builder-action="edit-container"
                x-show="selectedPreviewAction()?.type === 'container' && selectedPreviewAction()?.canEditLayout && ! selectedPreviewAction()?.isLinkedToPreset"
                x-on:click="openContainerEditor(selectedNode)"
            >
                {{ __('capell-layout-builder::button.edit_container') }}
            </x-filament::button>

            <x-filament::button
                size="sm"
                icon="heroicon-m-arrow-path"
                class="layout-builder-inspector-action"
                data-layout-builder-action="replace-widget"
                x-show="selectedPreviewAction()?.isMissing && selectedPreviewAction()?.canEditLayout"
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
                {{ __('capell-layout-builder::button.choose_another_widget') }}
            </x-filament::button>

            <details
                class="layout-builder-inspector-menu layout-builder-inspector-add"
                data-layout-builder-surface="inspector-add-content"
                wire:ignore.self
                x-show="selectedPreviewAction()?.takesContent && selectedPreviewAction()?.canEditLayout"
                x-on:click.outside="$el.open = false"
            >
                <summary>
                    @svg('heroicon-m-plus')
                    {{ __('capell-layout-builder::button.add_content') }}
                </summary>

                <div class="layout-builder-inspector-menu-list">
                    <template
                        x-for="choice in inspectorContentChoices()"
                        :key="choice.run + choice.type"
                    >
                        <button
                            type="button"
                            class="layout-builder-inspector-menu-item"
                            x-bind:data-layout-builder-action="choice.run + '-' + choice.type"
                            x-on:click="
                                closeInspectorMenus()
                                runSelectedPreviewAction(choice.run, null, choice.type)
                            "
                        >
                            <span x-text="choice.label"></span>
                        </button>
                    </template>
                </div>
            </details>

            <p
                class="layout-builder-inspector-note layout-builder-phone-only"
                data-layout-builder-surface="larger-screen-note"
            >
                {{ __('capell-layout-builder::message.larger_screen_is_easier') }}
            </p>
        </div>

        {{-- Outside a template: Livewire owns the widget form and cannot update markup inside x-if. --}}
        @if ($this->showsInspectorFields() || $this->showsInspectorWords())
            <div
                x-effect="syncInspectorFields()"
                x-on:focusin="rememberCanvasSource()"
                x-on:input="writeTypedLetters($event.target)"
            >
                {{-- On its own: a letter typed must not ask again which widget is open. --}}
                <span
                    hidden
                    x-effect="followInspector()"
                ></span>

                <p
                    class="layout-builder-inspector-note layout-builder-inspector-loading"
                    x-show="inspectorEditable() && ! inspectorFieldsShown()"
                    x-cloak
                    role="status"
                >
                    {{ __('capell-layout-builder::message.inspector_loading') }}
                </p>

                <div
                    class="layout-builder-inspector-stack"
                    x-show="inspectorFieldsShown()"
                >
                    @include('capell-layout-builder::livewire.filament.layout-builder.inspector-widget-fields')
                </div>
            </div>
        @endif
    </div>

    @if ($this->inspectorWidgetId !== null && ($this->inspectorAssetIndex !== null || $this->inspectorWidgetData !== null))
        <div
            class="layout-builder-inspector-footer"
            x-show="inspectorFieldsShown()"
            x-cloak
        >
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.inspector-save')
        </div>
    @endif
</aside>
