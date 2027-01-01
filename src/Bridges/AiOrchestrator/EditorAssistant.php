<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Bridges\AiOrchestrator;

use Capell\AIOrchestrator\Actions\PageQuestions\AskAboutPageAction;
use Capell\AIOrchestrator\Actions\PageQuestions\ReadPageAnswerAction;
use Capell\AIOrchestrator\Actions\PageQuestions\StopPageQuestionAction;
use Capell\AIOrchestrator\Data\PageQuestions\PageAnswerData;
use Capell\AIOrchestrator\Data\PageQuestions\PageQuestionData;
use Capell\AIOrchestrator\Enums\PageQuestionProblem;
use Capell\AIOrchestrator\Exceptions\PageQuestionRefusedException;
use Capell\AIOrchestrator\Support\Ai\AiConnection;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Support\Assistant\AssistantConversation;
use Capell\AIOrchestrator\Support\Assistant\AssistantWords;
use Capell\Core\Facades\CapellCore;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * The visual editor's assistant: it answers questions about the open page through AI Orchestrator, and can suggest new
 * words for it. It stores nothing. The editor checks what the person may do before it calls any of this.
 */
final class EditorAssistant
{
    /** Installed in Capell and switched on. Composer alone brings its views, which end in an error without the script it registers only then. */
    public static function installed(): bool
    {
        return CapellCore::isPackageAvailable('capell-app/ai-orchestrator') && CapellCore::isPackageInstalled('capell-app/ai-orchestrator');
    }

    /** Without the package, without a key, or while a paid service has no monthly limit, the editor shows no sign of an assistant. */
    public static function available(): bool
    {
        return CapellCore::isPackageAvailable('capell-app/ai-orchestrator') && self::installed() && AiConnection::answersPageQuestions();
    }

    /** What the person is told before they send anything. */
    public static function whatIsSent(?int $siteId): string
    {
        if (! CapellCore::isPackageAvailable('capell-app/ai-orchestrator')) {
            return '';
        }

        $provider = app()->make(PrismProvider::class);
        $service = ['service' => $provider->serviceName()];

        return $provider->hidesContactDetails($siteId)
            ? (string) __('capell-layout-builder::assistant.sent_masked', $service)
            : (string) __('capell-layout-builder::assistant.sent_unmasked', $service);
    }

    /** The site, when its contact details are sent unhidden. Otherwise nothing. */
    public static function siteApart(?int $siteId): string
    {
        if (! CapellCore::isPackageAvailable('capell-app/ai-orchestrator')) {
            return '';
        }

        return app()->make(PrismProvider::class)->hidesContactDetails($siteId) ? '' : (string) $siteId;
    }

    public static function conversation(): string
    {
        return CapellCore::isPackageAvailable('capell-app/ai-orchestrator') ? AssistantConversation::mark() : '';
    }

    /**
     * @param  list<array{question: string, answer: string}>  $earlier
     * @return array{id?: int, problem?: string}
     */
    public static function ask(LayoutBuilder $editor, Authenticatable&Model $person, string $question, array $earlier, ?int $siteId): array
    {
        if (! CapellCore::isPackageAvailable('capell-app/ai-orchestrator')) {
            return ['problem' => self::gone()];
        }

        $words = new PageWordsForAssistant($editor);

        $data = new PageQuestionData(
            question: $question,
            page: $words->text(),
            earlier: $earlier,
            siteId: $siteId,
            words: array_map(static fn (MarkedWords $words): string => $words->text, $words->marked()),
        );

        try {
            return ['id' => self::besideTheDraft(static fn (): int => AskAboutPageAction::run($person, $data))];
        } catch (PageQuestionRefusedException $pageQuestionRefusedException) {
            return ['problem' => AssistantWords::problem($pageQuestionRefusedException->problem, $pageQuestionRefusedException->explanation)];
        }
    }

    /** @return array{waiting?: true, problem?: string, answer?: string, suggestions?: list<array{label: string, text: string}>, changes?: list<array{mark: string, label: string, old: string, text: string}>, leftOut?: bool} */
    public static function read(LayoutBuilder $editor, Authenticatable $person, int $questionId): array
    {
        if (! CapellCore::isPackageAvailable('capell-app/ai-orchestrator')) {
            return ['problem' => self::gone()];
        }

        $answer = self::besideTheDraft(static fn (): PageAnswerData => ReadPageAnswerAction::run($person, $questionId));

        return match (true) {
            $answer->waiting => ['waiting' => true],
            $answer->problem instanceof PageQuestionProblem => ['problem' => AssistantWords::problem($answer->problem, $answer->explanation)],
            default => ['answer' => $answer->answer, 'suggestions' => $answer->suggestions, ...self::changes($editor, $answer)],
        };
    }

    public static function stop(Authenticatable $person, int $questionId): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/ai-orchestrator')) {
            return;
        }

        self::besideTheDraft(static fn () => StopPageQuestionAction::run($person, $questionId));
    }

    /** The package, the key or the monthly limit went away while the editor was open. */
    public static function gone(): string
    {
        return CapellCore::isPackageAvailable('capell-app/ai-orchestrator') && self::installed()
            ? AssistantWords::gone()
            : (string) __('capell-layout-builder::assistant.gone');
    }

    /**
     * A question is no part of the page's draft. What a request writes while it shows one is taken back at its end, and
     * the worker that answers would not find the question.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $run
     * @return TResult
     */
    private static function besideTheDraft(Closure $run): mixed
    {
        return resolve(EditorDraftWorld::class)->outside($run);
    }

    /**
     * The changes that can still be made: the words are on the page as they were when the question was asked.
     *
     * @return array{changes: list<array{mark: string, label: string, old: string, text: string}>, leftOut: bool}
     */
    private static function changes(LayoutBuilder $editor, PageAnswerData $answer): array
    {
        $marked = $answer->changes === [] ? [] : new PageWordsForAssistant($editor)->marked();
        $changes = [];

        foreach ($answer->changes as $change) {
            $words = $marked[$change['mark']] ?? null;

            if ($words instanceof MarkedWords && $words->text === $change['old'] && $words->fits($change['text'])) {
                $changes[] = [...$change, 'label' => $words->label()];
            }
        }

        return ['changes' => $changes, 'leftOut' => $answer->leftOut > 0 || count($changes) < count($answer->changes)];
    }
}
