{{-- A dot says that an answer came while the panel was closed. --}}
<button
    type="button"
    class="layout-builder-toolbar-button layout-builder-assistant-toggle"
    data-layout-builder-action="assistant"
    title="{{ __('capell-ai-orchestrator::assistant.open') }}"
    aria-label="{{ __('capell-ai-orchestrator::assistant.open') }}"
    aria-controls="capell-assistant-editor"
    data-capell-assistant-button="editor"
    aria-expanded="false"
    x-data="{ assistantOpen: false, assistantUnread: false }"
    x-on:capell-ai-assistant-state.window="
        if ($event.detail.place === 'editor') {
            assistantOpen = $event.detail.open
            assistantUnread = $event.detail.unread
        }
    "
    x-on:click="toggleAssistant()"
    x-bind:aria-expanded="assistantOpen ? 'true' : 'false'"
>
    @svg('heroicon-o-sparkles', 'h-4 w-4')
    <span
        class="layout-builder-assistant-dot"
        role="status"
        x-show="assistantUnread"
        x-cloak
    >
        <span
            class="sr-only"
            >{{ __('capell-ai-orchestrator::assistant.unread') }}</span
        >
    </span>
</button>
