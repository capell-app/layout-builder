{{--
    AI Orchestrator's assistant in the place of the panel for a widget. Here it also knows the open page. It stays usable
    while somebody else holds the page, and then only answers.
--}}
@include('capell-ai-orchestrator::assistant.panel', [
    'place' => 'editor',
    'session' => $this->assistantConversation(),
    'apart' => $this->assistantSiteApart(),
    'signOutUrl' => $this->assistantSignOutUrl(),
    'note' => $this->assistantChangesWords() ? __('capell-layout-builder::assistant.note_changes') : __('capell-layout-builder::assistant.note'),
    'ask' => __('capell-layout-builder::assistant.ask'),
    'reading' => __('capell-layout-builder::assistant.reading'),
    'sent' => $this->whatTheAssistantSends(),
    'examples' => [
        __('capell-layout-builder::assistant.example_unclear'),
        __('capell-layout-builder::assistant.example_headline'),
        __('capell-layout-builder::assistant.example_missing'),
    ],
])
