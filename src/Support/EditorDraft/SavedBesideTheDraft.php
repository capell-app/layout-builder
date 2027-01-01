<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\EditorDraft;

use Capell\ContentSections\Models\Section;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Actions\PageTree\RepairPageTreeAction;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\LayoutPresetSyncResult;
use Capell\LayoutBuilder\Models\LayoutPresetSyncRun;
use Capell\LayoutBuilder\Models\LayoutPresetUsage;
use Capell\LayoutBuilder\Models\PublicWidgetSnapshot;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;

/**
 * What a request saved that nothing on the page shows yet, so that it is not lost when the draft is taken out of the tables.
 *
 * A section or a widget that was made and not placed yet belongs in the draft. A page made from the editor, a type or a
 * preset is there for the whole site: it is saved at once, as it is everywhere else. What is made from the draft, such as a
 * version or a line of a search index, is left out.
 *
 * @phpstan-import-type Row from EditorDraftRows
 * @phpstan-import-type Rows from EditorDraftRows
 */
final class SavedBesideTheDraft
{
    /** Made from the others when the draft is published, or kept in another way. */
    private const array FOLLOWS = [
        Activity::class, ContentLock::class, EloquentStoredEvent::class, LayoutPresetSyncResult::class, LayoutPresetSyncRun::class,
        LayoutPresetUsage::class, PageDraft::class, PageRevision::class, PublicWidgetSnapshot::class,
    ];

    /** @var array<class-string<Model>, array<int|string, Model>> */
    private array $seen = [];

    /** @var array<class-string<Model>, int> the newest row of each table before the draft was put in */
    private array $newest = [];

    /**
     * @param  list<array{model: Model, row: Row|null}>  $saved
     * @param  Rows  $draft
     */
    public static function write(array $saved, array $draft): void
    {
        $pages = [];

        foreach ($saved as ['model' => $model, 'row' => $row]) {
            $stored = DB::table($model->getTable())->where($model->getKeyName(), $model->getKey());
            $live = $stored->clone()->first();

            // A preset that was there already and is used on this page changes with it, when the draft is published.
            if ($model instanceof LayoutPreset && $live !== null && isset($draft[LayoutPreset::class][$model->id])) {
                continue;
            }

            match (true) {
                $row === null => $stored->delete(),
                $live === null => DB::table($model->getTable())->insert($row),
                default => $stored->update(array_diff_assoc($row, (array) $live)),
            };

            if ($model instanceof Page && $row !== null) {
                $pages[] = $model->getKey();
            }
        }

        if ($pages !== []) {
            // Its place was numbered among pages as they were in the draft, and others may have been added since.
            RepairPageTreeAction::run(DB::connection());
        }

        foreach (Page::query()->withoutGlobalScopes()->whereKey($pages)->get() as $page) {
            PageSavedAction::run($page);
        }
    }

    /** @param  list<class-string<Model>>  $items  what else can be placed in a widget here */
    public function start(array $items): void
    {
        foreach ([Section::class, Widget::class, Translation::class, Media::class, AssetAttachment::class, ...$items] as $class) {
            $newest = DB::table((new $class)->getTable())->max('id');
            $this->newest[$class] = is_numeric($newest) ? (int) $newest : 0;
        }
    }

    /** A form saves new items without telling anybody, so new rows are looked up as well. */
    public function look(): void
    {
        foreach ($this->newest as $class => $newest) {
            foreach (DB::table((new $class)->getTable())->where('id', '>', $newest)->get() as $row) {
                $this->saw((new $class)->newFromBuilder((array) $row));
            }
        }
    }

    public function saw(Model $model): void
    {
        $key = $model->getKey();
        $isOnSiteDatabase = $model->getConnection()->getName() === DB::connection()->getName();

        if ($isOnSiteDatabase && (is_int($key) || is_string($key)) && ! array_any(self::FOLLOWS, static fn (string $class): bool => $model instanceof $class)) {
            $this->seen[$model::class][$key] = $model;
        }
    }

    public function forget(): void
    {
        $this->seen = [];
        $this->newest = [];
    }

    /**
     * A picture that is new in a block of the page's own text belongs to the page, and waits in the draft with that text.
     *
     * @param  list<class-string<Model>>  $items  what else can be placed in a widget here
     * @return array<class-string<Model>, array<int, array{}>>
     */
    public function inDraft(Page $page, array $items): array
    {
        $ids = [];

        foreach ($this->seen as $class => $models) {
            foreach ($models as $id => $model) {
                $owner = $this->ownerOf($model);
                $isNewOnPage = $model instanceof Media && $id > ($this->newest[Media::class] ?? 0) && $owner === [$page::class, $page->id];

                if (is_int($id) && $class !== LayoutPreset::class && ($isNewOnPage || $this->isOfDraft($owner, $items))) {
                    $ids[$class][$id] = [];
                }
            }
        }

        return $ids;
    }

    /**
     * What is saved at once, as it is now. Asked before the draft is taken out of the tables.
     *
     * @param  list<class-string<Model>>  $items
     * @return list<array{model: Model, row: Row|null}>
     */
    public function forEverybody(Page $page, array $items): array
    {
        $found = [];

        foreach ($this->seen as $models) {
            foreach ($models as $model) {
                [$owner, $ownerId] = $this->ownerOf($model);
                $isThisPage = $owner === $page::class && $ownerId === $page->id;

                if (! $isThisPage && ! $this->isOfDraft([$owner, $ownerId], $items) && $this->isMadeByPeople($owner)) {
                    $row = DB::table($model->getTable())->where($model->getKeyName(), $model->getKey())->first();
                    $found[] = ['model' => $model, 'row' => $row === null ? null : (array) $row];
                }
            }
        }

        return $found;
    }

    /**
     * Whether people keep such records, on a screen of their own. Anything else a package saves along with a section or a
     * widget, such as a line of a search index, is made from the draft, and visitors must not find that.
     *
     * @param  class-string<Model>|null  $class
     */
    private function isMadeByPeople(?string $class): bool
    {
        return $class !== null && (is_a($class, LayoutPreset::class, true) || Filament::getModelResource($class) !== null);
    }

    /**
     * @param  array{0: class-string<Model>|null, 1: int|string|null}  $owner
     * @param  list<class-string<Model>>  $items
     */
    private function isOfDraft(array $owner, array $items): bool
    {
        return in_array($owner[0], [Layout::class, Widget::class, WidgetAsset::class, Section::class, ...$items], true);
    }

    /**
     * Words, a picture or an attachment go where the record goes that has them.
     *
     * @return array{0: class-string<Model>|null, 1: int|string|null}
     */
    private function ownerOf(Model $model): array
    {
        $columns = match (true) {
            $model instanceof Translation => 'translatable',
            $model instanceof Media => 'model',
            $model instanceof AssetAttachment => 'related',
            default => null,
        };

        if ($columns === null) {
            $key = $model->getKey();

            return [$model::class, is_int($key) || is_string($key) ? $key : null];
        }

        $type = $model->getAttribute($columns . '_type');
        $id = $model->getAttribute($columns . '_id');
        $class = is_string($type) ? Relation::getMorphedModel($type) ?? $type : null;

        // A picture can belong to words, which belong to a section in their turn.
        if ($class === Translation::class && is_numeric($id)) {
            $words = $this->seen[Translation::class][(int) $id] ?? Translation::query()->withoutGlobalScopes()->find($id);

            return $words instanceof Translation ? $this->ownerOf($words) : [null, null];
        }

        return [$class !== null && is_a($class, Model::class, true) ? $class : null, is_numeric($id) ? (int) $id : null];
    }
}
