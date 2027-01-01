<div
    class="layout-builder-visual-canvas layout-builder-canvas-scroll"
    x-ref="previewCanvas"
    data-layout-builder-surface="preview-canvas"
    data-match-frontend-container-layout="{{ config('capell-layout-builder.preview.match_frontend_container_layout', true) ? 'true' : 'false' }}"
    data-layout-empty="{{ $tree->containerCount === 0 ? 'true' : 'false' }}"
    x-bind:data-active-breakpoint="activeBreakpoint"
    x-bind:data-layout-builder-breakpoint="activeBreakpoint"
    x-bind:data-stack-containers="shouldStackContainersForActiveBreakpoint() ? 'true' : 'false'"
    x-bind:style="{
                '--layout-builder-preview-max-width': activeBreakpointMaxCanvasWidth(),
                '--layout-builder-preview-min-width': activeBreakpointMinCanvasWidth(),
            }"
>
    <div
        class="layout-builder-preview-status-overlay"
        x-show="previewStatus !== 'current'"
        x-cloak
        x-bind:data-preview-status="previewStatus"
    >
        <span>
            @svg('heroicon-o-exclamation-triangle', 'h-4 w-4')
            <span
                x-text="
                            previewStatus === 'error'
                                ? @js(__('capell-layout-builder::message.preview_status_error'))
                                : previewStatus === 'refreshing'
                                    ? @js(__('capell-layout-builder::message.preview_status_refreshing'))
                                    : @js(__('capell-layout-builder::message.preview_status_stale'))
                        "
            ></span>
        </span>
        <button
            type="button"
            x-show="previewStatus !== 'refreshing'"
            x-on:click="refreshPreview($event.currentTarget)"
        >
            @svg('heroicon-o-arrow-path', 'h-4 w-4')
            {{ __('capell-layout-builder::button.refresh_preview') }}
        </button>
    </div>

    @if ($tree->containerCount === 0 && $this->canEditLayout())
        <div class="layout-builder-canvas-empty-state">
            <span
                class="layout-builder-canvas-empty-icon"
                aria-hidden="true"
            >
                @svg('heroicon-o-rectangle-stack', 'h-7 w-7')
            </span>
            <h3 class="layout-builder-canvas-empty-heading">
                {{ __('capell-layout-builder::message.layout_canvas_empty_heading') }}
            </h3>
            <p class="layout-builder-canvas-empty-description">
                {{ __('capell-layout-builder::message.layout_canvas_empty_description') }}
            </p>
            <div class="layout-builder-canvas-empty-actions">
                @if ($canBrowseStarterLayouts ?? false)
                    <x-filament::button
                        color="primary"
                        icon="heroicon-o-sparkles"
                        size="sm"
                        x-on:click="
                                    $dispatch('open-modal', {
                                        id: 'capell-layout-builder-starter-layouts',
                                    })
                                "
                    >
                        {{ __('capell-layout-builder::button.browse_starter_layouts') }}
                    </x-filament::button>
                @endif

                {{ $this->addContainerAction }}
            </div>
        </div>
    @endif

    @php
        $canvasFrameUrl = $tree->containerCount > 0 ? $this->canvasFrameUrl() : null;
    @endphp

    @if ($canvasFrameUrl !== null)
        <div
            hidden
            x-ref="canvasFramePayload"
            data-url="{{ $canvasFrameUrl }}"
            data-labels="{{ json_encode([
                'addBelow' => __('capell-layout-builder::button.canvas_add_below'),
                'addSection' => '+ ' . __('capell-layout-builder::button.canvas_add_section'),
                'addWidget' => __('capell-layout-builder::button.canvas_add_widget'),
                'notAWidget' => __('capell-layout-builder::message.not_a_widget'),
                'hiddenWidget' => __('capell-layout-builder::message.widget_hidden_line'),
                'more' => __('capell-layout-builder::button.inspector_more'),
                'move' => __('capell-layout-builder::button.canvas_move'),
                'moveHint' => __('capell-layout-builder::button.canvas_move_hint'),
                'moveSection' => __('capell-layout-builder::button.canvas_move_section'),
                'moveWidget' => __('capell-layout-builder::button.canvas_move_widget'),
                'showAgain' => __('capell-layout-builder::button.show_widget'),
                'tips' => [
                    'add-below' => __('capell-layout-builder::button.tip_add_widget_below'),
                    'add-widget' => __('capell-layout-builder::button.tip_add_widget'),
                    'insert-container' => __('capell-layout-builder::button.tip_add_section'),
                    'more' => __('capell-layout-builder::button.tip_inspector_more'),
                    'toggle-hidden' => __('capell-layout-builder::button.tip_show_widget'),
                ],
            ]) }}"
            wire:key="layout-builder-canvas-frame-payload-{{ hash('xxh128', $canvasFrameUrl) }}"
            x-init="$nextTick(() => syncCanvasFrame())"
        ></div>

        <div
            class="layout-builder-canvas-frame"
            x-ref="canvasFrameViewport"
            x-show="canvasView === 'preview'"
            x-init="mountCanvasFrame($el)"
            style="position: relative; width: 100%; min-width: min(390px, 100%); align-self: stretch; height: max(30rem, calc(100dvh - 11rem)); overflow: hidden"
            wire:ignore
        >
            <iframe
                x-ref="canvasFrame"
                x-on:load="canvasFrameArrived()"
                {{-- No new tabs, forms or leaving through the frame, whatever the page's own scripts try. --}}
                sandbox="allow-same-origin allow-scripts"
                title="{{ __('capell-layout-builder::generic.canvas') }}"
                style="position: absolute; top: 0; left: 0; border: 0; background: #fff; transform-origin: top left"
            ></iframe>
            <span
                class="layout-builder-canvas-loading"
                role="status"
            >
                {{ __('capell-layout-builder::message.canvas_loading') }}
            </span>
        </div>
    @elseif ($tree->containerCount > 0 && $this->siteHasNoAddress())
        @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.no-site-address')
    @endif

    <script
        type="application/json"
        x-ref="previewWidgetActionsPayload"
    >
                {!! json_encode($previewWidgetActions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!}
            </script>

    <script
        type="application/json"
        x-ref="previewContainerActionsPayload"
    >
                {!! json_encode($previewContainerActions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!}
            </script>

    <div
        hidden
        aria-hidden="true"
        x-ref="previewTemplate"
        wire:key="layout-builder-preview-template-{{ $this->visualPreviewSignature }}"
    >
        {!! $this->visualPreviewHtml() !!}
    </div>

    <div
        wire:key="layout-builder-shadow-preview-{{ $this->visualPreviewSignature }}"
        x-ref="previewHost"
        x-init="$nextTick(() => renderPreview())"
        @if ($canvasFrameUrl !== null) x-show="canvasView !== 'preview'" @endif
        @class([
                    'layout-builder-shadow-preview',
                    'layout-builder-shadow-preview-empty' => $tree->widgetCount === 0,
                ])
    ></div>
</div>
