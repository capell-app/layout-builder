<div
    class="layout-builder-history-actions"
    role="group"
    aria-label="{{ __('capell-layout-builder::button.layout_history') }}"
    data-layout-builder-surface="history-actions"
    x-on:click.capture="askBeforeHistoryStep($event)"
>
    {{ $this->undoLayoutMutationAction }}
    @if ($hasRedo ?? true)
        {{ $this->redoLayoutMutationAction }}
    @endif
</div>
