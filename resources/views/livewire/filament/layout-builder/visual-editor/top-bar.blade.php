@php
    use Capell\LayoutBuilder\Enums\LayoutBreakpoint;
@endphp

<div
    class="layout-builder-visual-toolbar"
    data-layout-builder-surface="toolbar"
>
    <div
        class="layout-builder-breakpoint-controls layout-builder-command-group"
        role="group"
        aria-label="{{ __('capell-layout-builder::button.preview_device') }}"
        data-layout-builder-surface="breakpoint-controls"
    >
        <div class="layout-builder-breakpoint-segment">
            @foreach (LayoutBreakpoint::cases() as $shortcutIndex => $breakpoint)
                @php
                            $breakpointLabel = __('capell-layout-builder::button.' . $breakpoint->value);
                            $shortcutKey = (string) ($shortcutIndex + 1);
                        @endphp

                <button
                    type="button"
                    class="layout-builder-breakpoint-button"
                    data-layout-builder-action="preview-{{ $breakpoint->value }}"
                    x-on:click="setActiveBreakpointPreview(@js($breakpoint->value))"
                    x-bind:aria-pressed="activeBreakpoint === @js($breakpoint->value)"
                    title="{{ $breakpointLabel }} - {{ $shortcutKey }}"
                >
                    @svg(match ($breakpoint) {
                                LayoutBreakpoint::Desktop => 'heroicon-o-computer-desktop',
                                LayoutBreakpoint::Tablet => 'heroicon-o-device-tablet',
                                LayoutBreakpoint::Mobile => 'heroicon-o-device-phone-mobile',
                            }, 'h-4 w-4')
                    <span class="layout-builder-breakpoint-label">
                        {{ $breakpointLabel }}
                    </span>
                </button>
            @endforeach
        </div>
    </div>

    <div class="layout-builder-visual-actions">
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

        <button
            type="button"
            class="layout-builder-toolbar-button"
            data-layout-builder-action="toggle-canvas-preview"
            title="{{ __('capell-layout-builder::button.canvas_preview_tooltip') }}"
            x-on:click="toggleCanvasView()"
            x-bind:aria-pressed="canvasView === 'preview' ? 'true' : 'false'"
        >
            @svg('heroicon-o-eye', 'h-4 w-4')
            <span>{{ __('capell-layout-builder::button.preview') }}</span>
        </button>

        <div
            class="layout-builder-history-actions"
            role="group"
            aria-label="{{ __('capell-layout-builder::button.layout_history') }}"
            data-layout-builder-surface="history-actions"
        >
            {{ $this->undoLayoutMutationAction }} {{ $this->redoLayoutMutationAction }}
        </div>

        <button
            type="button"
            class="layout-builder-panel-toggle layout-builder-toolbar-button"
            title="{{ __('capell-layout-builder::heading.layout_structure') }}"
            data-layout-builder-action="toggle-structure"
            x-ref="treeToggle"
            x-on:click="compactPanels ? openTree($event.currentTarget) : toggleTreeCollapsed()"
            x-bind:aria-pressed="compactPanels ? (treeOpen ? 'true' : 'false') : (treeCollapsed ? 'false' : 'true')"
        >
            @svg('heroicon-o-bars-3-bottom-left', 'h-4 w-4')
            <span>{{ __('capell-layout-builder::button.structure') }}</span>
        </button>

        @if ($this->layoutModified)
            <span
                class="layout-builder-editor-status layout-builder-editor-status-unsaved"
                title="{{ __('capell-layout-builder::message.layout_unsaved') }}"
            >
                {{ __('capell-layout-builder::message.layout_unsaved_badge') }}
            </span>
        @endif

        @if ($this->switchPageAction->isVisible())
            {{-- Leaving for another page changes nothing, so it stays usable while Admin's page lock makes the rest read-only. --}}
            <span
                data-capell-content-lock-exempt
                >{{ $this->switchPageAction }}</span
            >
        @endif

        @if ($this->themeSettingsAction->isVisible())
            {{ $this->themeSettingsAction }}
        @endif

        <div class="layout-builder-command-save">
            @if ($this->saveLayoutAction->isVisible())
                {{ $this->saveLayoutAction }}
            @endif
        </div>
    </div>
</div>
