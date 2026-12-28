<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Exceptions\PageItemsNotSavedException;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use PDOException;
use stdClass;

/**
 * One rule for everything that writes the items on a page: first lock the row of the page, then check that it is still the
 * copy visitors see, or the draft that was open. Publishing and rolling back put another copy in its place and lock the same
 * row first. So a save either comes before them and goes along, or waits, finds its page replaced and is refused. Without
 * this it would be stored on a copy nobody sees.
 *
 * Whoever saves a layout locks the layout before any page, see {@see self::lockPagesOf()}.
 */
final class PageItemsLock
{
    /** @var array<string, true> pages that the write going on has locked and checked */
    private static array $held = [];

    /**
     * Runs a write to one item. The page it is on is locked, the one it came from, and what it shows when that is new: a
     * link made while that is being published would point at the copy that was replaced.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @param  bool  $isRemoved  it is being removed, which it can be from a page that is gone
     * @return TResult
     */
    public static function forItem(WidgetAsset $item, Closure $write, bool $isRemoved = false): mixed
    {
        $pages = self::records([
            [$item->getAttributes()['pageable_type'] ?? null, $item->getAttributes()['pageable_id'] ?? null],
            [$item->getRawOriginal('pageable_type'), $item->getRawOriginal('pageable_id')],
        ]);
        $shown = ! $item->exists || $item->isDirty(['asset_type', 'asset_id'])
            ? self::records([[$item->getAttributes()['asset_type'] ?? null, $item->getAttributes()['asset_id'] ?? null]])
            : [];

        return self::hold($pages, $shown, $write, mustExist: $isRemoved ? null : [$item->getAttributes()['pageable_type'] ?? null, $item->getAttributes()['pageable_id'] ?? null]);
    }

    /**
     * @template TResult
     *
     * @param  int|null  $openedInWorkspaceId  the workspace the page was in when it was opened, 0 for the live page. A draft that went live
     *                                         since is not saved to: visitors would see what nobody approved.
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    public static function forPage(Model $page, ?int $openedInWorkspaceId, Closure $write): mixed
    {
        return self::hold(self::records([[$page->getMorphClass(), $page->getKey()]]), [], $write, $openedInWorkspaceId);
    }

    /**
     * Locks every page on a layout, for a save that moves the items of all of them. Call it inside the transaction that has the
     * layout itself locked or written.
     */
    public static function lockPagesOf(Layout $layout): void
    {
        foreach (array_unique(CapellCore::getPageVariationModels()) as $model) {
            if (is_a($model, Model::class, true)) {
                $page = new $model;
                DB::table($page->getTable())->where('layout_id', $layout->getKey())->orderBy($page->getKeyName())->lockForUpdate()->get([$page->getKeyName()]);
            }
        }
    }

    /**
     * Runs a transaction. When it cannot get a lock in time, that is said in plain words.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $transaction
     * @return TResult
     */
    public static function unlessBusy(Closure $transaction): mixed
    {
        try {
            return $transaction();
        } catch (PDOException $pdoException) {
            throw_unless(PageItemsNotSavedException::isAboutLocks($pdoException), $pdoException);

            throw PageItemsNotSavedException::busy($pdoException);
        }
    }

    /**
     * @template TResult
     *
     * @param  array<string, array{Model, int|string}>  $pages
     * @param  array<string, array{Model, int|string}>  $shown
     * @param  Closure(): TResult  $write
     * @param  array{mixed, mixed}|null  $mustExist  the page an item is saved on: rolling back one page removes the copy it replaces for good
     * @return TResult
     */
    private static function hold(array $pages, array $shown, Closure $write, ?int $openedInWorkspaceId = null, ?array $mustExist = null): mixed
    {
        $needed = $mustExist === null ? [] : self::records([$mustExist]);
        $pages = array_diff_key($pages, self::$held);
        $shown = array_diff_key($shown, self::$held, $pages);

        if ($pages === [] && $shown === []) {
            return $write();
        }

        return self::unlessBusy(static fn (): mixed => DB::transaction(static function () use ($pages, $shown, $write, $openedInWorkspaceId, $needed): mixed {
            foreach ($pages as $key => [$model, $id]) {
                $row = DB::table($model->getTable())->where($model->getKeyName(), $id)->lockForUpdate()->first();
                throw_if($row === null && isset($needed[$key]), PageItemsNotSavedException::changedElsewhere());
                self::check($model, $row, $openedInWorkspaceId);
            }

            foreach ($shown as [$model, $id]) {
                self::check($model, DB::table($model->getTable())->where($model->getKeyName(), $id)->sharedLock()->first());
            }

            $heldBefore = self::$held;
            self::$held += array_fill_keys(array_keys($pages), true);

            try {
                return $write();
            } finally {
                self::$held = $heldBefore;
            }
        }));
    }

    private static function check(Model $model, ?stdClass $row, ?int $openedInWorkspaceId = null): void
    {
        $workspaceId = $row->workspace_id ?? 0;
        $wentLive = $openedInWorkspaceId !== null && (! $row instanceof stdClass || (int) $workspaceId !== $openedInWorkspaceId);

        // Deleted while another copy of it is live: a release put that one in its place.
        $wasReplaced = isset($row->uuid, $row->deleted_at) && (int) $workspaceId === 0
            && DB::table($model->getTable())->where('uuid', $row->uuid)->whereNull('deleted_at')
                ->when(property_exists($row, 'workspace_id'), static fn ($query) => $query->where('workspace_id', 0))
                ->sharedLock()->exists();

        throw_if($wentLive || $wasReplaced, PageItemsNotSavedException::changedElsewhere());
    }

    /**
     * @param  list<array{mixed, mixed}>  $references  a type and an id each
     * @return array<string, array{Model, int|string}> in the order everybody locks them
     */
    private static function records(array $references): array
    {
        $records = [];

        foreach ($references as [$type, $id]) {
            $class = is_string($type) ? Relation::getMorphedModel($type) ?? $type : '';

            if (is_a($class, Model::class, true) && (is_int($id) || is_string($id)) && $id !== '') {
                $records[$class . ':' . $id] = [new $class, $id];
            }
        }

        ksort($records, SORT_NATURAL);

        return $records;
    }
}
