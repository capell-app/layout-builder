@if ($this->fullScreen && ! $this->inPageForm)
    @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.bar.full-screen')
@else
    <div
        class="layout-builder-visual-toolbar"
        data-layout-builder-surface="toolbar"
        x-init="mountToolbar($el)"
    >
        @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.bar.sizes')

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

            @unless ($this->inPageForm)
                @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.bar.rows')
            @endunless

            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.bar.history')

            <button
                type="button"
                class="layout-builder-panel-toggle layout-builder-toolbar-button"
                title="{{ __('capell-layout-builder::heading.layout_structure') }}"
                data-layout-builder-action="toggle-structure"
                x-ref="treeToggle"
                @if ($this->inPageForm) x-show="fullWindow" @endif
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

            @if ($this->themeSettingsAction->isVisible())
                <span
                    x-on:click.capture="askBeforeThemeRail($event)"
                    >{{ $this->themeSettingsAction }}</span
                >
            @endif

            @if ($this->inPageForm)
                @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.bar.more-room')
            @endif

            <div class="layout-builder-command-save">
                @if (! $this->inPageForm && $this->saveLayoutAction->isVisible())
                    {{ $this->saveLayoutAction }}
                @endif
            </div>
        </div>
    </div>
@endif
