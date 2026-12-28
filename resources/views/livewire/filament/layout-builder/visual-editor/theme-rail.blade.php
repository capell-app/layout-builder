{{-- The theme's colours and defaults, beside the canvas on a wide screen and below it on a narrow one. --}}
<div
    hidden
    x-ref="themePreviewPayload"
    data-theme-preview-css="{{ $this->themePreviewCss }}"
    data-theme-own-preview-css="{{ $this->themeOwnPreviewCss }}"
    data-theme-modified="{{ $this->themeModified ? 'true' : 'false' }}"
    wire:key="layout-builder-theme-preview-{{ hash('xxh128', $this->themePreviewCss . $this->themeOwnPreviewCss) }}"
    x-init="$nextTick(() => applyThemePreview())"
></div>

@if ($this->themeRailOpen)
    <aside
        wire:key="layout-builder-theme-rail"
        x-ref="themeRail"
        x-init="$nextTick(() => showThemeRail())"
        tabindex="-1"
        class="layout-builder-theme-rail"
        data-layout-builder-surface="theme-rail"
        aria-labelledby="layout-builder-theme-rail-title"
    >
        <div class="layout-builder-inspector-header">
            <h3 id="layout-builder-theme-rail-title">
                {{ __('capell-layout-builder::button.theme') }}
            </h3>

            <button
                type="button"
                class="layout-builder-inspector-close"
                x-on:click="closeThemeRail()"
                title="{{ __('capell-layout-builder::button.close') }}"
                aria-label="{{ __('capell-layout-builder::button.close') }}"
            >
                @svg('heroicon-o-x-mark', 'h-4 w-4')
            </button>
        </div>

        <p class="layout-builder-theme-rail-note">
            {{ __('capell-layout-builder::message.theme_applies_to_every_page') }}
        </p>

        @if ($this->changeSiteThemeAction->isVisible())
            <p class="layout-builder-theme-rail-note">
                {{ __('capell-layout-builder::message.theme_in_use', ['theme' => $this->nameOfTheSitesTheme()]) }} {{ $this->changeSiteThemeAction }}
            </p>
        @endif

        @if ($this->canvasFrameUrl() === null)
            @include('capell-layout-builder::livewire.filament.layout-builder.theme-preview', ['profile' => $this->themeData ?? []])
        @endif

        <form
            class="layout-builder-theme-rail-form"
            wire:submit="saveTheme"
            novalidate
        >
            {{ $this->themeForm }}

            <div class="layout-builder-theme-rail-save">
                <x-filament::button
                    type="submit"
                    size="sm"
                    wire:loading.attr="disabled"
                    wire:target="saveTheme"
                >
                    {{ __('capell-layout-builder::button.save_theme') }}
                </x-filament::button>
            </div>
        </form>
    </aside>
@endif
