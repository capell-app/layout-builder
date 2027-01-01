<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\EditorDrafts;

use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftHeadline;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftRows;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Keeps what the visual editor changed in the page's draft. A picture that is new in the draft is a file of the draft
 * until it is published, so throwing the draft away takes it along and no clean-up takes it before.
 *
 * @phpstan-import-type EditorPart from EditorDraftWorld
 *
 * @method static PageDraft|null run(Page $page, Authenticatable $actor, array<array-key, mixed>|null $part, string|null $openedRevision, array<int, array<string, mixed>> $pageText = [])
 */
final class SaveEditorDraftAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  EditorPart|null  $part
     * @param  array<int, array<string, mixed>>  $pageText  the page's text by its translation, when this request saved it: the page form's part gets it too
     *
     * @throws PageDraftSavedMeanwhileException
     */
    public function handle(Page $page, Authenticatable $actor, ?array $part, ?string $openedRevision, array $pageText = []): ?PageDraft
    {
        return DB::transaction(function () use ($page, $actor, $part, $openedRevision, $pageText): ?PageDraft {
            EditorDraftRows::waitToWrite();
            $stored = PageDraft::of($page, lock: true);
            $before = EditorDraftWorld::rowsIn($stored?->part(EditorDraftPart::KEY));
            $form = $pageText === [] ? null : $stored?->part(PageFormDraftPart::KEY);

            if ($part !== null && $form !== null) {
                $part['headline'] = EditorDraftHeadline::markInForm(EditorDraftWorld::headlineIn($part), $form, $pageText);
            }

            $draft = SavePageDraftAction::run($page, $actor, [
                EditorDraftPart::KEY => $part,
                ...($form === null ? [] : [PageFormDraftPart::KEY => EditorDraftHeadline::inForm($form, $pageText)]),
            ], $openedRevision);
            $type = (new Media)->getMorphClass();
            $gone = array_keys(array_diff_key($before[Media::class] ?? [], $part['rows'][$type] ?? []));

            if (! $draft instanceof PageDraft) {
                return null;
            }

            Media::query()->withTrashed()->where('model_type', $draft->getMorphClass())->where('model_id', $draft->id)->whereKey($gone)->get()->each(static fn (Media $picture): ?bool => $picture->forceDelete());

            foreach ($part['rows'][$type] ?? [] as $id => $change) {
                if ($change['was'] === null && $change['now'] !== null) {
                    $owner = ['model_type' => $draft->getMorphClass(), 'model_id' => $draft->getKey()];
                    DB::table((new Media)->getTable())->insert([...$change['now'], ...$owner]);
                    $part['rows'][$type][$id] = ['was' => $owner, 'now' => array_intersect_key($change['now'], $owner)];
                }
            }

            if ($part !== null) {
                $draft->forceFill(['parts' => [...$draft->parts, EditorDraftPart::KEY => $part]])->save();
            }

            return $draft;
        });
    }
}
