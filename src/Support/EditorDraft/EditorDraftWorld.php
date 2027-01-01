<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\EditorDraft;

use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Lets the visual editor work on a page as its draft has it. A transaction puts the draft in the tables, the request reads
 * and saves as it always does, and then all of it is undone: what the request changed goes in the draft and the live page
 * was never touched. Nobody else sees what an open transaction holds, and what waits for its commit never happens.
 *
 * What has to last whatever becomes of the draft, such as who holds the page, goes through {@see self::lasting()}. What
 * changes the site itself, such as its theme, goes through {@see self::outside()}.
 *
 * @phpstan-import-type Rows from EditorDraftRows
 * @phpstan-import-type Changes from EditorDraftRows
 * @phpstan-import-type Words from EditorDraftHeadline
 * @phpstan-import-type HeadlineChanges from EditorDraftHeadline
 *
 * @phpstan-type EditorPart array{layout: int, rows: array<string, array<int, array{was: array<string, bool|float|int|string|null>|null, now: array<string, bool|float|int|string|null>|null}>>, headline: HeadlineChanges}
 */
final class EditorDraftWorld
{
    private ?Page $page = null;

    private int $layoutId = 0;

    private int $level = 0;

    /** @var Rows */
    private array $live = [];

    /** @var Words */
    private array $liveHeadline = [];

    /** @var Changes */
    private array $rows = [];

    /** @var HeadlineChanges */
    private array $headline = [];

    private mixed $cacheSetting = null;

    private bool $isChanged = false;

    /** @var list<Closure(): mixed> */
    private array $lasting = [];

    public function __construct(private readonly SavedBesideTheDraft $beside) {}

    /**
     * @param  array<array-key, mixed>|null  $part
     * @return Changes
     */
    public static function rowsIn(?array $part): array
    {
        /** @var array<string, array<int, array{was: array<string, bool|float|int|string|null>|null, now: array<string, bool|float|int|string|null>|null}>> $named */
        $named = is_array($part['rows'] ?? null) ? $part['rows'] : [];
        $rows = [];

        foreach ($named as $type => $changes) {
            $class = Relation::getMorphedModel($type) ?? $type;

            // The package these belong to is switched off. Leaving them out would publish half of the draft.
            throw_unless(is_a($class, Model::class, true), PageDraftNotPublishedException::class, (string) __('capell-admin::page_drafts.extension_missing'));

            $rows[$class] = $changes;
        }

        // The database may hand them back in any order. A widget has to be there before its items are.
        uksort($rows, static fn (string $one, string $other): int => EditorDraftRows::order($one) <=> EditorDraftRows::order($other));

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>|null  $part
     * @return HeadlineChanges
     */
    public static function headlineIn(?array $part): array
    {
        /** @var HeadlineChanges $headline */
        $headline = is_array($part['headline'] ?? null) ? $part['headline'] : [];

        return $headline;
    }

    public function isOpen(): bool
    {
        return $this->page instanceof Page;
    }

    /**
     * @param  array<array-key, mixed>|null  $part  the editor's part of the page's draft
     * @param  list<string>  $widgetKeys  widgets placed in the editor and not saved yet
     */
    public function enter(Page $page, int $layoutId, ?array $part, array $widgetKeys = []): void
    {
        throw_if($this->isOpen(), LogicException::class, 'The editor already shows a draft.');

        $rows = self::rowsIn($part);
        $this->page = $page;
        $this->layoutId = $layoutId;
        $this->rows = $rows;
        $this->headline = EditorDraftHeadline::withoutSetBack($page, self::headlineIn($part));
        $this->level = DB::transactionLevel();
        $this->cacheSetting = config('capell.disable_cache');
        $this->withCache(false);
        DB::beginTransaction();
        EditorDraftRows::waitToWrite();

        $this->live = $this->withNamed(EditorDraftRows::of($page, $layoutId, $widgetKeys), $rows);
        $this->liveHeadline = EditorDraftHeadline::of($page);
        EditorDraftRows::apply($rows);
        EditorDraftHeadline::apply($this->headline);
        $this->beside->start($this->itemClasses($this->live));
        DB::connection()->forgetRecordModificationState();
    }

    /**
     * Undoes everything and says what the draft is now.
     *
     * @param  list<string>  $widgetKeys
     * @return array{changed: bool, part: EditorPart|null} the part is null when the draft has nothing of the editor
     */
    public function leave(array $widgetKeys = []): array
    {
        $page = $this->page;
        $lasting = $this->lasting;
        $isChanged = $this->isChanged;
        $opened = $this->part($this->rows, $this->headline);

        if (! $page instanceof Page || (! $isChanged && ! DB::connection()->hasModifiedRecords())) {
            $this->abandon();

            return ['changed' => false, 'part' => $opened];
        }

        $shown = EditorDraftRows::of($page, $this->layoutId, $widgetKeys);
        $items = $this->itemClasses($shown + $this->rows);
        $this->beside->look();
        $saved = $this->beside->inDraft($page, $items);
        // What was made in the draft stays in it when it is taken off the page, so that it can be put back.
        $draft = $this->withNamed($this->withNamed($this->withNamed($shown, $this->live), $this->rows), $saved);
        $forEverybody = $this->beside->forEverybody($page, $items);
        $movesItems = ($draft[Layout::class][$this->layoutId]['containers'] ?? null) !== ($this->live[Layout::class][$this->layoutId]['containers'] ?? null);
        $others = $movesItems ? EditorDraftRows::itemsOfOtherPages($page, $this->layoutId) : [];
        [$live, $before] = [$this->live, $this->rows];
        $headline = EditorDraftHeadline::changes($this->liveHeadline, EditorDraftHeadline::of($page), $this->headline);
        $this->abandon();

        SavedBesideTheDraft::write($forEverybody, $draft);

        // An item that went from another page in the meantime does not come back.
        $positions = EditorDraftRows::named([WidgetAsset::class => $others])[WidgetAsset::class] ?? [];
        $draft[WidgetAsset::class] = ($draft[WidgetAsset::class] ?? []) + array_intersect_key($others, $positions);
        $rows = EditorDraftRows::changes($this->withNamed($this->withNamed($live, $draft), $saved), $draft, $before);
        $this->neverGiveOutAgain($rows);

        foreach ($lasting as $write) {
            $write();
        }

        $part = $this->part($rows, $headline);

        return ['changed' => $isChanged || $this->inOrder($part) !== $this->inOrder($opened), 'part' => $part];
    }

    /**
     * Hands over what the draft is now when something was saved, and goes on with it.
     *
     * @param  Closure(EditorPart|null, bool): mixed  $store  it is told what the draft is now, and whether this request changed it
     * @param  list<string>  $widgetKeys
     * @param  bool  $always  also when nothing was saved, as when the draft that is there is published
     */
    public function keep(Closure $store, array $widgetKeys = [], bool $always = false): void
    {
        $page = $this->page;

        if (! $page instanceof Page || (! $always && ! $this->isChanged && ! DB::connection()->hasModifiedRecords())) {
            return;
        }

        $layoutId = $this->layoutId;
        ['changed' => $changed, 'part' => $part] = $this->leave($widgetKeys);

        try {
            if ($changed || $always) {
                $store($part, $changed);
            }
        } finally {
            // Also when it was refused: the request goes on with the draft as it is stored.
            $this->enter($page, $layoutId, $changed || $always ? PageDraft::of($page)?->part(EditorDraftPart::KEY) : $part, $widgetKeys);
        }
    }

    /**
     * Takes back what this request changed, and goes on with the draft as it was. What has to last does.
     *
     * @param  list<string>  $widgetKeys
     */
    public function takeBack(array $widgetKeys = []): void
    {
        $page = $this->page;

        if (! $page instanceof Page) {
            return;
        }

        [$layoutId, $part, $lasting] = [$this->layoutId, $this->part($this->rows, $this->headline), $this->lasting];
        $this->abandon();

        foreach ($lasting as $write) {
            $write();
        }

        $this->enter($page, $layoutId, $part, $widgetKeys);
    }

    /** Undoes everything, for a request that failed. */
    public function abandon(): void
    {
        if (! $this->isOpen()) {
            return;
        }

        DB::rollBack($this->level);
        $this->withCache(true);
        $this->page = null;
        $this->rows = [];
        $this->headline = [];
        $this->live = [];
        $this->liveHeadline = [];
        $this->lasting = [];
        $this->isChanged = false;
        $this->beside->forget();
    }

    /** A record was saved or deleted. While the draft is in the tables, somebody has to remember what else changed. */
    public function saw(Model $model): void
    {
        if ($this->isOpen()) {
            $this->beside->saw($model);
        }
    }

    /**
     * Writes now, and again once everything is undone.
     *
     * @param  Closure(): mixed  $write
     */
    public function lasting(Closure $write): void
    {
        $write();

        if ($this->isOpen()) {
            $this->lasting[] = $write;
        }
    }

    /**
     * Runs on the site as it is, and goes on with the draft afterwards.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $run
     * @param  (Closure(TResult): int)|null  $newLayoutId  when it gave the page another layout, for the changes to go along
     * @return TResult
     */
    public function outside(Closure $run, ?Closure $newLayoutId = null): mixed
    {
        $page = $this->page;

        if (! $page instanceof Page) {
            return $run();
        }

        $layoutId = $this->layoutId;
        ['changed' => $changed, 'part' => $part] = $this->leave();

        try {
            $result = $run();

            if ($newLayoutId instanceof Closure) {
                $part = $this->onLayout($part, $page, $layoutId, $newLayoutId($result));
                $layoutId = $newLayoutId($result);
                $changed = true;
            }

            return $result;
        } finally {
            $this->enter($page, $layoutId, $part);
            $this->isChanged = $changed;
        }
    }

    /**
     * @param  Rows|Changes  $rows
     * @return list<class-string<Model>>
     */
    private function itemClasses(array $rows): array
    {
        return array_values(array_filter(array_keys($rows), EditorDraftRows::isItem(...)));
    }

    /**
     * The page's own layout starts as a copy, so what the draft changed in the shared one is what it changes in the copy.
     *
     * @param  EditorPart|null  $part
     * @return EditorPart|null
     */
    private function onLayout(?array $part, Page $page, int $from, int $to): ?array
    {
        $rows = self::rowsIn($part);
        $items = EditorDraftRows::named([WidgetAsset::class => $rows[WidgetAsset::class] ?? []])[WidgetAsset::class] ?? [];

        if (isset($rows[Layout::class][$from])) {
            $rows[Layout::class] = [$to => $rows[Layout::class][$from]];
        }

        foreach ($items as $id => $item) {
            $isOthers = $item['pageable_id'] !== null && ($item['pageable_type'] !== $page->getMorphClass() || (int) $item['pageable_id'] !== $page->id);

            if ($isOthers) {
                unset($rows[WidgetAsset::class][$id]);
            }
        }

        $this->layoutId = $to;

        return $this->part(array_filter($rows), self::headlineIn($part));
    }

    /**
     * @param  Changes  $rows
     * @param  HeadlineChanges  $headline
     * @return EditorPart|null
     */
    private function part(array $rows, array $headline): ?array
    {
        $named = [];

        foreach ($rows as $class => $changes) {
            $named[EditorDraftRows::typeOf($class)] = $changes;
        }

        return $named === [] && $headline === [] ? null : ['layout' => $this->layoutId, 'rows' => $named, 'headline' => $headline];
    }

    /**
     * @param  Rows  $rows
     * @param  Rows|Changes  $like
     * @return Rows the rows, and those of the others that are there
     */
    private function withNamed(array $rows, array $like): array
    {
        $missing = [];

        foreach ($like as $class => $named) {
            $missing[$class] = array_diff_key($named, $rows[$class] ?? []);
        }

        foreach (EditorDraftRows::named(array_filter($missing)) as $class => $found) {
            $rows[$class] = ($rows[$class] ?? []) + $found;
        }

        return $rows;
    }

    /**
     * SQLite gives the number of a row that was undone to the next one, which would then stand where the draft's row goes.
     *
     * @param  Changes  $rows
     */
    private function neverGiveOutAgain(array $rows): void
    {
        if (! EditorDraftRows::areInSqlite()) {
            return;
        }

        foreach ($rows as $class => $changes) {
            $made = array_keys(array_filter($changes, static fn (array $change): bool => $change['was'] === null));

            if ($made !== []) {
                $count = ['name' => DB::getTablePrefix() . (new $class)->getTable()];

                // A table that never kept a row has no count yet. SQLite's own table has no prefix.
                if (DB::table(DB::raw('sqlite_sequence'))->where($count)->doesntExist()) {
                    DB::table(DB::raw('sqlite_sequence'))->insert([...$count, 'seq' => 0]);
                }

                DB::table(DB::raw('sqlite_sequence'))->where($count)->where('seq', '<', max($made))->update(['seq' => max($made)]);
            }
        }
    }

    /**
     * The database may hand the names back in another order.
     *
     * @param  array<array-key, mixed>|null  $part
     */
    private function inOrder(?array $part): string
    {
        $sort = static function (array $values) use (&$sort): array {
            ksort($values);

            return array_map(static fn (mixed $value): mixed => is_array($value) ? $sort($value) : $value, $values);
        };

        return json_encode($part === null ? null : $sort($part), JSON_THROW_ON_ERROR);
    }

    /** What the draft shows must not come from a stored copy of the live page, nor become one. */
    private function withCache(bool $isUsed): void
    {
        config(['capell.disable_cache' => $isUsed ? $this->cacheSetting : true]);
        resolve(CapellCacheManager::class)->flushLocalCache();
    }
}
