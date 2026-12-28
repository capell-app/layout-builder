<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\EditorDrafts;

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\EventSourcing\Support\PageRevisionBatch;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Support\Rollback\EditorChangeNote;
use Closure;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Publishes the page's draft from the visual editor. It is one version of the page in History, which says what changed, and
 * whether the page alone shows it.
 *
 * @method static void run(Page $page, User $actor, string|null $openedRevision, list<string> $accepted = [], bool $makesVisible = true, (Closure(): (string|null))|null $saveFirst = null, (Closure(): mixed)|null $afterwards = null)
 */
final class PublishEditorDraftAction
{
    use AsFake;
    use AsObject;

    private const int ATTEMPTS = 3;

    public function __construct(
        private readonly EventSourcedRegistry $registry,
        private readonly PageRevisionBatch $versions,
        private readonly PageVersionContext $context,
        private readonly EditorChangeNote $note,
    ) {}

    /**
     * @param  list<string>  $accepted  what changed on the live page, and may be replaced
     * @param  (Closure(): (string|null))|null  $saveFirst  puts what is not saved yet in the draft and returns its revision; when publishing is refused, that is undone too
     * @param  (Closure(): mixed)|null  $afterwards  what has to happen with it, or not at all, such as setting the date
     */
    public function handle(Page $page, User $actor, ?string $openedRevision, array $accepted = [], bool $makesVisible = true, ?Closure $saveFirst = null, ?Closure $afterwards = null): void
    {
        DB::transaction(function () use ($page, $actor, $openedRevision, $accepted, $makesVisible, $saveFirst, $afterwards): void {
            // A draft can move pages and sections. Asked for later, the turn could wait for somebody who waits for a row held here.
            PageTreeLock::run(DB::connection(), static fn (): bool => true);

            $revision = $saveFirst instanceof Closure ? $saveFirst() : $openedRevision;
            $this->versions->run(fn () => $this->publish($page, $actor, $revision, $accepted, $makesVisible));

            if ($afterwards instanceof Closure) {
                $afterwards();
            }
        }, self::ATTEMPTS);
    }

    /** @param  list<string>  $accepted */
    private function publish(Page $page, User $actor, ?string $openedRevision, array $accepted, bool $makesVisible): void
    {
        $before = $this->stateOf($page);

        PublishPageDraftAction::run($page, $actor, $openedRevision, $accepted, [], $makesVisible);

        // It takes the place of the version that publishing makes, which does not know what changed.
        $this->versions->defer($page::class . ':' . $page->id, fn () => $this->record($page->fresh() ?? $page, $before));
    }

    /** @param  array<string, mixed>  $before */
    private function record(Page $page, array $before): void
    {
        $after = $this->stateOf($page);
        $source = $page->publishVisibilityState() === PublishVisibilityStateEnum::published ? PageVersionSource::Publish : PageVersionSource::Edit;

        $note = $this->note->for($page, $before, $after);

        $this->context->run($source, $note->label, fn (): mixed => $this->context->recordingFor($page, fn () => $this->registry->aggregateFor($page)::retrieve($page->aggregateUuid())
            ->recordRevision($after)
            ->persist()), $note->isRestorable);
    }

    /** @return array<string, mixed> */
    private function stateOf(Page $page): array
    {
        return PageReviewGuard::runInRecordContext($page, fn (): array => $this->registry->serializerFor($page)->capture($page));
    }
}
