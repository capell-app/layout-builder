@php
    use Illuminate\Support\Js;

    $examples = [
        __('capell-layout-builder::assistant.example_unclear'),
        __('capell-layout-builder::assistant.example_headline'),
        __('capell-layout-builder::assistant.example_missing'),
    ];
@endphp

{{--
    The assistant, in the place of the panel for a widget. Livewire leaves it alone: the conversation lives in the browser
    and ends when the editor closes. It stays usable while somebody else holds the page, and then only answers.
--}}
<aside
    wire:ignore
    wire:key="layout-builder-assistant"
    x-data="window.capellEditorAssistant({{ Js::from([
        'slow' => __('capell-layout-builder::assistant.slow'),
        'reading' => __('capell-layout-builder::assistant.reading'),
        'writing' => __('capell-layout-builder::assistant.writing'),
        'stopped' => __('capell-layout-builder::assistant.stopped'),
        'noAnswer' => __('capell-layout-builder::assistant.problem_no_answer'),
        'notChanged' => __('capell-layout-builder::assistant.words_not_changed'),
        'leftOut' => __('capell-layout-builder::assistant.left_out'),
    ]) }})"
    x-show="open"
    x-cloak
    x-bind:data-open="open ? 'true' : 'false'"
    x-on:capell-assistant-toggle.window="open ? close() : show()"
    x-on:capell-assistant-hide.window="open && hide()"
    x-on:keydown.escape.stop.prevent="close()"
    tabindex="-1"
    class="layout-builder-assistant"
    data-layout-builder-surface="assistant"
    data-capell-content-lock-exempt
    id="layout-builder-assistant"
    aria-labelledby="layout-builder-assistant-title"
>
    <div class="layout-builder-assistant-header">
        <div>
            <h3 id="layout-builder-assistant-title">
                {{ __('capell-layout-builder::assistant.title') }}
            </h3>
            <p>
                {{ $this->assistantChangesWords() ? __('capell-layout-builder::assistant.note_changes') : __('capell-layout-builder::assistant.note') }}
            </p>
        </div>

        <button
            type="button"
            class="layout-builder-inspector-close"
            data-layout-builder-action="close-assistant"
            title="{{ __('capell-layout-builder::assistant.close') }}"
            aria-label="{{ __('capell-layout-builder::assistant.close') }}"
            x-on:click="close()"
        >
            @svg('heroicon-o-x-mark', 'h-5 w-5')
        </button>
    </div>

    <div
        class="layout-builder-assistant-talk"
        x-ref="talk"
        role="log"
        aria-live="polite"
        tabindex="0"
        aria-labelledby="layout-builder-assistant-title"
    >
        <div
            class="layout-builder-assistant-examples"
            x-show="turns.length === 0"
        >
            @foreach ($examples as $example)
                <button
                    type="button"
                    data-layout-builder-action="assistant-example"
                    x-on:click="ask({{ Js::from($example) }})"
                >
                    {{ $example }}
                </button>
            @endforeach
        </div>

        <template
            x-for="turn in turns"
            x-bind:key="turn.key"
        >
            <div class="layout-builder-assistant-turn">
                <p class="layout-builder-assistant-question">
                    <span class="sr-only"
                        >{{ __('capell-layout-builder::assistant.you') }}:</span
                    >
                    <span x-text="turn.question"></span>
                </p>

                <p
                    class="layout-builder-assistant-status"
                    x-show="turn.status"
                >
                    @svg('heroicon-o-arrow-path', 'h-4 w-4 animate-spin')
                    <span x-text="turn.status"></span>
                </p>

                <p
                    class="layout-builder-assistant-answer"
                    x-show="turn.answer"
                    x-text="turn.answer"
                ></p>

                <template
                    x-for="(suggestion, index) in turn.suggestions"
                    x-bind:key="index"
                >
                    <div class="layout-builder-assistant-suggestion">
                        <h4 x-text="suggestion.label"></h4>
                        <p x-text="suggestion.text"></p>
                        <button
                            type="button"
                            data-layout-builder-action="assistant-copy"
                            x-on:click="copy(turn, index)"
                        >
                            @svg('heroicon-o-clipboard-document', 'h-4 w-4')
                            <span
                                x-show="turn.copied !== index"
                                >{{ __('capell-layout-builder::assistant.copy') }}</span
                            >
                            <span
                                x-show="turn.copied === index"
                                >{{ __('capell-layout-builder::assistant.copied') }}</span
                            >
                        </button>
                    </div>
                </template>

                <div
                    class="layout-builder-assistant-suggestion layout-builder-assistant-changes"
                    x-show="turn.changes.length > 0 || turn.changeProblem"
                >
                    <h4 x-show="turn.changes.length > 0">
                        {{ __('capell-layout-builder::assistant.changes') }}
                    </h4>

                    <template
                        x-for="change in turn.changes"
                        x-bind:key="change.mark"
                    >
                        <div
                            class="layout-builder-assistant-change"
                            role="group"
                            x-bind:aria-label="change.label"
                            x-bind:data-state="change.state"
                        >
                            <h5 x-text="change.label"></h5>
                            <dl>
                                <dt>
                                    {{ __('capell-layout-builder::assistant.change_from') }}
                                </dt>
                                <dd x-text="change.old"></dd>
                                <dt>
                                    {{ __('capell-layout-builder::assistant.change_to') }}
                                </dt>
                                <dd x-text="change.text"></dd>
                            </dl>
                            <div class="layout-builder-assistant-decide">
                                <button
                                    type="button"
                                    class="layout-builder-assistant-keep"
                                    data-layout-builder-action="assistant-keep"
                                    x-show="change.state === 'open'"
                                    x-bind:disabled="saving"
                                    x-on:click="keep(turn, [change])"
                                >
                                    {{ __('capell-layout-builder::assistant.keep') }}
                                </button>
                                <button
                                    type="button"
                                    data-layout-builder-action="assistant-discard"
                                    x-show="change.state === 'open'"
                                    x-bind:disabled="saving"
                                    x-on:click="discard(change)"
                                >
                                    {{ __('capell-layout-builder::assistant.discard') }}
                                </button>
                                <span x-show="change.state === 'kept'">
                                    {{ __('capell-layout-builder::assistant.kept') }}
                                </span>
                                <button
                                    type="button"
                                    data-layout-builder-action="assistant-undo"
                                    x-show="change.state === 'kept'"
                                    x-bind:disabled="saving"
                                    x-on:click="undo(turn, [change])"
                                >
                                    {{ __('capell-layout-builder::assistant.undo') }}
                                </button>
                                <span x-show="change.state === 'discarded'">
                                    {{ __('capell-layout-builder::assistant.not_used') }}
                                </span>
                            </div>
                        </div>
                    </template>

                    <div
                        class="layout-builder-assistant-decide"
                        x-show="changesOf(turn, 'open').length > 1 || changesOf(turn, 'kept').length > 1"
                    >
                        <button
                            type="button"
                            class="layout-builder-assistant-keep"
                            data-layout-builder-action="assistant-keep-all"
                            x-show="changesOf(turn, 'open').length > 1"
                            x-bind:disabled="saving"
                            x-on:click="keep(turn, changesOf(turn, 'open'))"
                        >
                            {{ __('capell-layout-builder::assistant.keep_all') }}
                        </button>
                        <button
                            type="button"
                            data-layout-builder-action="assistant-undo-all"
                            x-show="changesOf(turn, 'kept').length > 1"
                            x-bind:disabled="saving"
                            x-on:click="undo(turn, changesOf(turn, 'kept'))"
                        >
                            {{ __('capell-layout-builder::assistant.undo_all') }}
                        </button>
                    </div>

                    <p
                        x-show="turn.changeProblem"
                        x-text="turn.changeProblem"
                    ></p>
                </div>

                <div
                    class="layout-builder-assistant-problem"
                    x-show="turn.problem"
                >
                    <p x-text="turn.problem"></p>
                    <button
                        type="button"
                        data-layout-builder-action="assistant-try-again"
                        x-show="! pending"
                        x-on:click="tryAgain(turn)"
                    >
                        {{ __('capell-layout-builder::assistant.try_again') }}
                    </button>
                </div>
            </div>
        </template>
    </div>

    <form
        class="layout-builder-assistant-form"
        x-on:submit.prevent="ask(draft)"
    >
        <div class="layout-builder-assistant-field">
            <textarea
                x-ref="question"
                x-model="draft"
                x-on:keydown.enter="sendOnEnter($event)"
                rows="2"
                maxlength="2000"
                placeholder="{{ __('capell-layout-builder::assistant.ask') }}"
                aria-label="{{ __('capell-layout-builder::assistant.ask') }}"
                aria-describedby="layout-builder-assistant-sent"
            ></textarea>

            <button
                type="submit"
                data-layout-builder-action="assistant-send"
                x-show="! pending"
                x-bind:disabled="draft.trim() === ''"
                title="{{ __('capell-layout-builder::assistant.send') }}"
                aria-label="{{ __('capell-layout-builder::assistant.send') }}"
            >
                @svg('heroicon-o-paper-airplane', 'h-5 w-5')
            </button>

            <button
                type="button"
                data-layout-builder-action="assistant-stop"
                x-show="pending"
                x-on:click="stop()"
                title="{{ __('capell-layout-builder::assistant.stop') }}"
                aria-label="{{ __('capell-layout-builder::assistant.stop') }}"
            >
                @svg('heroicon-o-stop', 'h-5 w-5')
            </button>
        </div>

        <p id="layout-builder-assistant-sent">
            {{ $this->whatTheAssistantSends() }}
        </p>

        <button
            type="button"
            class="layout-builder-assistant-new"
            data-layout-builder-action="assistant-new"
            x-show="turns.length > 0 && ! pending"
            x-on:click="startAgain()"
        >
            {{ __('capell-layout-builder::assistant.start_again') }}
        </button>
    </form>
</aside>
