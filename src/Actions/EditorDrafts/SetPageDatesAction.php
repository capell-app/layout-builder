<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\EditorDrafts;

use Capell\Admin\Actions\Pages\SchedulePageAction;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\PageTree\PageTreeLock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Gives a page its dates from the visual editor: what is not saved yet is stored with them, or nothing is. Admin sets the
 * dates, as for the page form. A page that nobody sees yet gets its draft first, so that it is complete at that time.
 *
 * @method static void run(Page $page, User $actor, string|null $openedRevision, CarbonImmutable|null $goesLive, CarbonImmutable|null $comesDown, Closure(): (string|null) $saveFirst)
 */
final class SetPageDatesAction
{
    use AsFake;
    use AsObject;

    private const int ATTEMPTS = 3;

    /**
     * @param  string|null  $openedRevision  the draft this person saw, or null when the page had none
     * @param  Closure(): (string|null)  $saveFirst  stores what is not saved yet and returns the revision of the draft
     */
    public function handle(Page $page, User $actor, ?string $openedRevision, ?CarbonImmutable $goesLive, ?CarbonImmutable $comesDown, Closure $saveFirst): void
    {
        if ($goesLive instanceof CarbonImmutable && $page->refresh()->publishVisibilityState() !== PublishVisibilityStateEnum::published) {
            // The draft is in the page then, and gone.
            PublishEditorDraftAction::run($page, $actor, $openedRevision, makesVisible: false, saveFirst: $saveFirst, afterwards: fn () => SchedulePageAction::run($page->refresh(), $actor, $goesLive, $comesDown, null));

            return;
        }

        DB::transaction(function () use ($page, $actor, $goesLive, $comesDown, $saveFirst): void {
            PageTreeLock::run(DB::connection(), static fn (): bool => true);

            $revision = $saveFirst();
            throw_if($goesLive instanceof CarbonImmutable && $revision === null && ! PageDraft::of($page) instanceof PageDraft, PageDraftNotPublishedException::class, (string) __('capell-layout-builder::message.nothing_to_schedule'));

            SchedulePageAction::run($page, $actor, $goesLive, $comesDown, $revision);
        }, self::ATTEMPTS);
    }
}
