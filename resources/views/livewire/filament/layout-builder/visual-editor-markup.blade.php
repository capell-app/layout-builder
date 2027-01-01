@php
    use Filament\Facades\Filament;
    use Illuminate\Support\Js;
@endphp

<div
    x-data="window.capellLayoutBuilderVisualEditor({
                selectedNode: {{ Js::from($this->selectedPreviewNodeHandle) }},
                activeBreakpoint: {{ Js::from($activePreviewBreakpoint->value) }},
                breakpointWidths: {{ Js::from($breakpointWidths) }},
                previewWidgetActions: {{ Js::from($previewWidgetActions) }},
                previewContainerActions: {{ Js::from($previewContainerActions) }},
                previewStatus: {{ Js::from($this->visualPreviewStatus) }},
                hasCanvasFrame: {{ Js::from($this->canvasFrameUrl() !== null) }},
                actionLabels:
                    {{
                        Js::from([
                            'appearance' => __('capell-layout-builder::generic.appearance'),
                            'canvas' => __('capell-layout-builder::generic.canvas'),
                            'container' => __('capell-layout-builder::button.container'),
                            'content' => __('capell-layout-builder::generic.content'),
                            'widgetSettings' => __('capell-layout-builder::button.edit_layout_widget'),
                            'edit' => __('capell-layout-builder::button.edit_widget'),
                            'editContainer' => __('capell-layout-builder::button.edit_container'),
                            'hideContainer' => __('capell-layout-builder::button.hide_container'),
                            'hideWidget' => __('capell-layout-builder::button.hide_widget'),
                            'layout' => __('capell-layout-builder::generic.layout'),
                            'layoutMode' => __('capell-layout-builder::button.advanced_layout'),
                            'moved' => __('capell-layout-builder::message.canvas_moved'),
                            'moveEdge' => __('capell-layout-builder::message.canvas_move_edge'),
                            'moveRefused' => __('capell-layout-builder::message.canvas_move_refused'),
                            'page' => __('capell-layout-builder::generic.page'),
                            'properties' => __('capell-layout-builder::generic.properties'),
                            'removeContainer' => __('capell-layout-builder::button.remove_container'),
                            'remove' => __('capell-layout-builder::button.remove_widget'),
                            'requestFailures' => [
                                'sessionExpired' => [
                                    'title' => __('capell-layout-builder::message.request_failed_session_expired_title'),
                                    'body' => __('capell-layout-builder::message.request_failed_session_expired_body'),
                                    'action' => __('capell-layout-builder::message.request_failed_session_expired_action'),
                                ],
                                'serverError' => [
                                    'title' => __('capell-layout-builder::message.request_failed_server_error_title'),
                                    'body' => __('capell-layout-builder::message.request_failed_server_error_body'),
                                ],
                                'unreachable' => [
                                    'title' => __('capell-layout-builder::message.request_failed_unreachable_title'),
                                    'body' => __('capell-layout-builder::message.request_failed_unreachable_body'),
                                ],
                                'forbidden' => [
                                    'title' => __('capell-layout-builder::message.request_failed_forbidden_title'),
                                    'body' => __('capell-layout-builder::message.request_failed_forbidden_body'),
                                ],
                                'rejected' => [
                                    'title' => __('capell-layout-builder::message.request_failed_rejected_title'),
                                    'body' => __('capell-layout-builder::message.request_failed_rejected_body'),
                                ],
                            ],
                            'showContainer' => __('capell-layout-builder::button.show_container'),
                            'showWidget' => __('capell-layout-builder::button.show_widget'),
                            'treeSearchResult' => __('capell-layout-builder::message.layout_tree_search_result'),
                            'treeSearchResults' => __('capell-layout-builder::message.layout_tree_search_results'),
                            'unsavedInspectorWarning' => __('capell-layout-builder::message.inspector_text_unsaved'),
                            'unsavedThemeWarning' => __('capell-layout-builder::message.theme_unsaved_close'),
                            'unsavedNavigationWarning' => __('capell-layout-builder::message.layout_unsaved_navigation_warning'),
                            'widget' => __('capell-layout-builder::button.widget'),
                        ])
                    }},
                previewSignature: {{ Js::from($this->visualPreviewSignature) }},
                canvasViewStorageKey: {{ Js::from('capell-layout-builder:canvas-view:' . (Filament::auth()->id() ?? 'guest')) }},
                structureStorageKey: {{ Js::from('capell-layout-builder:structure:' . (Filament::auth()->id() ?? 'guest')) }},
            })"
>
    <section
        x-on:keydown.escape.window.prevent="handleEscape()"
        x-on:capell-widget-picked.window="confirmLosingInspectorText() || $event.preventDefault()"
        x-on:keydown.window="handleGlobalShortcut($event)"
        @if ($this->inPageForm)
            data-in-page-form="true"
            x-effect="showPanelOverForm(); selectedPreviewAction() && $dispatch('capell-ai-assistant-hide', { place: 'editor' })"
            x-bind:data-page-hidden="isPhone && ! pageShown && ! fullWindow ? 'true' : 'false'"
        @else
            x-effect="selectedPreviewAction() && $dispatch('capell-ai-assistant-hide', { place: 'editor' })"
        @endif
        x-bind:data-tree-collapsed="treeCollapsed ? 'true' : 'false'"
        x-bind:data-inspector-open="selectedPreviewAction() ? 'true' : 'false'"
        data-theme-open="{{ $this->themeRailOpen ? 'true' : 'false' }}"
        data-layout-builder-surface="visual-editor"
        @class([
        'layout-builder-visual-editor',
        'layout-builder-visual-editor-empty' => $tree->widgetCount === 0,
    ])
    >
        <p
            class="sr-only"
            role="status"
            aria-live="polite"
            x-ref="moveAnnouncer"
            wire:ignore
        ></p>

        @if ($this->inPageForm)
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.page-rows')
        @endif

        @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.top-bar')

        <div
            @class([
        'layout-builder-visual-grid',
        'layout-builder-visual-grid-empty' => $tree->widgetCount === 0,
    ])
        >
            <aside
                x-ref="treePanel"
                class="layout-builder-visual-panel layout-builder-visual-panel-tree"
            >
                @include('capell-layout-builder::livewire.filament.layout-builder.visual-tree', ['tree' => $tree, 'canBrowseStarterLayouts' => $canBrowseStarterLayouts ?? false])
            </aside>

            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.theme-rail')

            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.canvas')

            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.inspector')

            @if ($this->showsAssistant())
                @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.assistant')
            @endif
        </div>

        <div
            x-show="treeOpen"
            x-cloak
            class="layout-builder-drawer-backdrop"
            x-on:click="closeTree()"
        ></div>

        <aside
            x-ref="treeDrawer"
            x-show="treeOpen"
            x-cloak
            x-transition
            tabindex="-1"
            class="layout-builder-responsive-drawer layout-builder-responsive-drawer-left"
            data-layout-builder-surface="structure-drawer"
            x-bind:role="compactPanels ? 'dialog' : null"
            x-bind:aria-modal="compactPanels ? 'true' : null"
            x-bind:aria-label="compactPanels ? @js(__('capell-layout-builder::heading.layout_structure')) : null"
            x-trap.noscroll.noreturn="compactPanels && treeOpen"
        >
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-tree', ['tree' => $tree, 'canBrowseStarterLayouts' => $canBrowseStarterLayouts ?? false])
        </aside>
    </section>
</div>
