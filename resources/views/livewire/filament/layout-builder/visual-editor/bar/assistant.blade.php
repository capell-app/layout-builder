{{-- A dot says that an answer came while the panel was closed. --}}
<button
    type="button"
    class="layout-builder-toolbar-button layout-builder-assistant-toggle"
    data-layout-builder-action="assistant"
    title="{{ __('capell-layout-builder::assistant.open') }}"
    aria-label="{{ __('capell-layout-builder::assistant.open') }}"
    aria-controls="layout-builder-assistant"
    aria-expanded="false"
    x-data="{ assistantOpen: false, assistantUnread: false }"
    x-on:capell-assistant-state.window="
        assistantOpen = $event.detail.open
        assistantUnread = $event.detail.unread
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
            >{{ __('capell-layout-builder::assistant.unread') }}</span
        >
    </span>
</button>
