<button
    type="button"
    class="layout-builder-toolbar-button"
    data-layout-builder-action="show-as-rows"
    title="{{ __('capell-layout-builder::button.show_as_rows_tooltip') }}"
    x-on:click="toggleCanvasView()"
    x-bind:aria-pressed="canvasView === 'rows' ? 'true' : 'false'"
>
    @svg('heroicon-o-bars-4', 'h-4 w-4')
    <span>{{ __('capell-layout-builder::button.show_as_rows') }}</span>
</button>
