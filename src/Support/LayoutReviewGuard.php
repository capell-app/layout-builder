<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Support\SiteScope;
use Capell\ContentSections\Models\Section;
use Capell\Core\Contracts\Media\ShownThroughRecords;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Publishing\MediaReviewGuard;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Exceptions\LayoutNeedsPublishRightException;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\LayoutPresetUsage;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Permission\PermissionRegistrar;

/**
 * Whether a change to a layout, or to a widget on it, must be made by somebody who can publish the pages that use it.
 *
 * A layout, its widgets and the items they share are stored once and drawn on every page that uses them, and no review
 * holds a change to them back. So the page somebody has open does not decide: a change made from their own draft shows at
 * once on every published page with the same layout. A layout only drafts use is not held back.
 *
 * Which pages count follows {@see PageReviewGuard}: those visitors see or will see.
 *
 * What the full-screen editor changes goes in the page's draft and reaches nobody, so there nothing is held back. All of it
 * is asked of whoever publishes the draft. A preset is stored for the whole site at once, and is asked about everywhere.
 */
final class LayoutReviewGuard
{
    public static function requiresReview(?Authenticatable $actor, Layout $layout): bool
    {
        return ! self::goesInDraft() && $layout->exists && self::layoutsNeedingReview($actor)?->whereKey($layout->getKey())->exists() === true;
    }

    /** Whether changes to the open page itself wait for a review. A draft that everybody shares holds them back already. */
    public static function pageRequiresReview(?Authenticatable $actor, Model $page): bool
    {
        return ! self::goesInDraft() && PageReviewGuard::requiresReview($actor, $page, includingStagedCopies: true);
    }

    /** Whether a layout that needs review for this person shows the widget. */
    public static function widgetRequiresReview(?Authenticatable $actor, Widget $widget): bool
    {
        $layouts = $widget->exists && ! self::goesInDraft() ? self::layoutsNeedingReview($actor) : null;

        if (! $layouts instanceof Builder) {
            return false;
        }

        $usage = Widget::query()->withoutGlobalScopes()->whereKey($widget->getKey())->withLayoutsCount($layouts)->first()?->getAttribute('layouts_count');

        return is_numeric($usage) && (int) $usage > 0;
    }

    /** Whether a layout that needs review for this person already names this key, so that a widget made with it shows at once. */
    public static function widgetKeyRequiresReview(?Authenticatable $actor, string $key): bool
    {
        $layouts = self::goesInDraft() ? null : self::layoutsNeedingReview($actor)?->toBase();

        if ($layouts === null) {
            return false;
        }

        CapellDatabase::for(new Layout)->queryDialect()->jsonExactSearch(
            SqlFragment::raw($layouts->getGrammar()->wrap((new Layout)->qualifyColumn('containers'))),
            SqlFragment::value($key),
            '$.*.widgets[*].widget_key',
        )->applyWhere($layouts);

        return $layouts->exists();
    }

    /**
     * Whether visitors see an item where a change to its content needs review for this person. An item that is a draft
     * itself, taken off the site or staged for review shows nobody anything, wherever it is placed.
     */
    public static function itemRequiresReview(?Authenticatable $actor, Model $item): bool
    {
        return self::isShown($item) && self::placementRequiresReview($actor, $item);
    }

    /**
     * Whether an item is placed where a change to its content needs review for this person, whatever its own dates say:
     * placed on such a page itself, shared by a widget on such a layout, or attached to a record that is. A page, or a
     * record like it, has a publish rule of its own and is not asked here.
     *
     * @param  list<string>  $seen
     */
    public static function placementRequiresReview(?Authenticatable $actor, Model $item, array $seen = []): bool
    {
        if ($item instanceof Pageable || self::goesInDraft() || self::publishesEverywhere($actor)) {
            return false;
        }

        return self::isPlacedWhereReviewIsNeeded($actor, $item)
            || self::isAttachedWhereReviewIsNeeded($actor, $item, $seen)
            || self::isListedWhereReviewIsNeeded($actor, $item, $seen);
    }

    /**
     * The layouts this person may not change, or null when there are none.
     *
     * @return Builder<Layout>|null
     */
    public static function layoutsNeedingReview(?Authenticatable $actor): ?Builder
    {
        if (self::publishesEverywhere($actor)) {
            return null;
        }

        $uses = array_filter(array_map(
            static fn (string $model): ?Builder => self::pagesNeedingReview($actor, $model),
            array_values(array_unique(CapellCore::getPageVariationModels())),
        ));

        if ($uses === []) {
            return null;
        }

        return Layout::query()->withoutGlobalScopes()->where(static function (Builder $query) use ($uses): void {
            foreach ($uses as $pages) {
                $query->orWhereIn($query->qualifyColumn('id'), $pages->select('layout_id'));
            }
        });
    }

    /** @throws LayoutNeedsPublishRightException */
    public static function refuseUnreviewedChange(?Authenticatable $actor, Layout $layout): void
    {
        throw_if(self::requiresReview($actor, $layout), LayoutNeedsPublishRightException::forLayout());
    }

    /** @throws LayoutNeedsPublishRightException */
    public static function refuseUnreviewedWidgetChange(?Authenticatable $actor, Widget $widget): void
    {
        throw_if(self::widgetRequiresReview($actor, $widget), LayoutNeedsPublishRightException::forWidget());
    }

    /** @throws LayoutNeedsPublishRightException */
    public static function refuseUnreviewedItemChange(?Authenticatable $actor, Model $item): void
    {
        throw_if(self::itemRequiresReview($actor, $item), $item instanceof Section
            ? LayoutNeedsPublishRightException::forSection()
            : LayoutNeedsPublishRightException::forWidget());
    }

    /**
     * A linked preset is written to every layout that follows it.
     *
     * @throws LayoutNeedsPublishRightException
     */
    public static function refuseUnreviewedPresetChange(?Authenticatable $actor, LayoutPreset $preset): void
    {
        $layouts = self::layoutsNeedingReview($actor);
        $followers = LayoutPresetUsage::query()->where('preset_id', $preset->getKey())->select('layout_id');

        throw_if($layouts instanceof Builder && $layouts->whereIn('id', $followers)->exists(), LayoutNeedsPublishRightException::forLayout());
    }

    private static function goesInDraft(): bool
    {
        return resolve(EditorDraftWorld::class)->isOpen();
    }

    private static function isPlacedWhereReviewIsNeeded(?Authenticatable $actor, Model $item): bool
    {
        // Without the scopes, or a draft somebody has open would hide where the live pages show it. Items staged for review show nobody anything.
        $rows = WidgetAsset::query()->withoutGlobalScopes()->where('workspace_id', 0)->inUse()->whereIn('asset_type', WidgetItemAccess::typeNames($item))->where('asset_id', $item->getKey());

        foreach ((clone $rows)->whereNotNull(['pageable_type', 'pageable_id'])->distinct()->pluck('pageable_type')->filter(static fn (mixed $type): bool => is_string($type)) as $type) {
            $class = Relation::getMorphedModel($type) ?? $type;
            $pages = is_subclass_of($class, Model::class) ? self::pagesNeedingReview($actor, $class) : null;

            if ($pages?->whereKey((clone $rows)->where('pageable_type', $type)->pluck('pageable_id')->all())->exists() === true) {
                return true;
            }
        }

        return Widget::query()
            ->whereKey((clone $rows)->whereNull(['pageable_type', 'pageable_id'])->distinct()->pluck('widget_id')->all())
            ->get()
            ->contains(static fn (Widget $widget): bool => self::widgetRequiresReview($actor, $widget));
    }

    /**
     * An item can also be attached to a page, or to another item that visitors see there.
     *
     * @param  list<string>  $seen
     */
    private static function isAttachedWhereReviewIsNeeded(?Authenticatable $actor, Model $item, array $seen): bool
    {
        $key = $item->getKey();
        $seen[] = $item::class . ':' . (is_scalar($key) ? $key : '');

        $attachments = AssetAttachment::query()->withoutGlobalScopes()
            ->whereIn('asset_type', WidgetItemAccess::typeNames($item))
            ->where('asset_id', is_scalar($key) ? (string) $key : '')
            ->get(['related_type', 'related_id']);

        foreach ($attachments->groupBy('related_type') as $type => $rows) {
            $class = Relation::getMorphedModel((string) $type) ?? (string) $type;

            if (! is_subclass_of($class, Model::class)) {
                continue;
            }

            $ids = $rows->pluck('related_id')->unique()->all();

            if (self::pagesNeedingReview($actor, $class)?->whereKey($ids)->exists() === true) {
                return true;
            }

            $holders = is_a($class, ShownThroughRecords::class, true) ? (new $class)->newQueryWithoutScopes()->whereKey($ids)->get() : [];

            foreach ($holders as $holder) {
                $holderKey = $holder->getKey();

                if (! in_array($class . ':' . (is_scalar($holderKey) ? $holderKey : ''), $seen, true) && self::isShown($holder) && self::placementRequiresReview($actor, $holder, $seen)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A section is also drawn inside every section that names it under Related contents, with no row of its own.
     *
     * @param  list<string>  $seen
     */
    private static function isListedWhereReviewIsNeeded(?Authenticatable $actor, Model $item, array $seen): bool
    {
        $key = $item->getKey();

        if (! $item instanceof Section || ! is_numeric($key)) {
            return false;
        }

        $seen[] = $item::class . ':' . $key;

        // The form stores the ids as numbers or as words, so both are looked for.
        $holders = Section::query()->withoutGlobalScopes()
            ->whereNull($item->getQualifiedDeletedAtColumn())
            ->where(static fn (Builder $query): Builder => $query
                ->whereJsonContains('meta->related', (int) $key)
                ->orWhereJsonContains('meta->related', (string) $key))
            ->get();

        foreach ($holders as $holder) {
            $holderKey = $holder->getKey();

            if (! in_array($holder::class . ':' . (is_scalar($holderKey) ? $holderKey : ''), $seen, true) && self::isShown($holder) && self::placementRequiresReview($actor, $holder, $seen)) {
                return true;
            }
        }

        return false;
    }

    private static function isShown(Model $item): bool
    {
        return ! PageReviewGuard::isStagedCopy($item)
            && (! $item instanceof Publishable || in_array($item->publishVisibilityState(), [PublishVisibilityStateEnum::published, PublishVisibilityStateEnum::scheduled], true));
    }

    /**
     * The pages of one kind that visitors see or will see, on the sites where this person may not publish them.
     *
     * @param  class-string<Model>  $model
     * @return Builder<Model>|null null when there are none
     */
    private static function pagesNeedingReview(?Authenticatable $actor, string $model): ?Builder
    {
        $record = new $model;

        if (! $record instanceof Publishable || ! resolve(RuntimeSchemaState::class)->hasColumn($record->getTable(), 'layout_id')) {
            return null;
        }

        $now = now()->toImmutable();
        $pages = $model::query()
            ->withoutGlobalScopes()
            ->whereNotNull('layout_id')
            ->where(static fn (Builder $query): Builder => $query->whereNull('visible_from')->orWhere('visible_from', '<=', PublishSentinel::draftBoundary($now)))
            // The same rule as for the page itself: one taken off the site counts only while its changes can be staged.
            ->unless(PageReviewGuard::canStage($record), static fn (Builder $query): Builder => $query
                ->where(static fn (Builder $query): Builder => $query->whereNull('visible_until')->orWhere('visible_until', '>', $now)))
            ->when(in_array(SoftDeletes::class, class_uses_recursive($model), true), static fn (Builder $query): Builder => $query->whereNull('deleted_at'));

        $closed = (clone $pages)->distinct()->pluck('site_id')->reject(static fn (mixed $siteId): bool => self::mayPublishOn($actor, $model, $siteId));

        if ($closed->isEmpty()) {
            return null;
        }

        return $pages->where(static fn (Builder $query): Builder => $query
            ->whereIn('site_id', $closed->filter(static fn (mixed $siteId): bool => is_numeric($siteId))->values()->all())
            ->when($closed->contains(null), static fn (Builder $query): Builder => $query->orWhereNull('site_id')));
    }

    /**
     * Asked of the site and not of each page, so a page only some editors may open does not close its layout to the others.
     *
     * @param  class-string<Model>  $model
     */
    private static function mayPublishOn(?Authenticatable $actor, string $model, mixed $siteId): bool
    {
        return $actor instanceof Authenticatable && resolve(PublishRightsMemo::class)->remember(
            $actor,
            $model . '|' . (is_scalar($siteId) ? $siteId : ''),
            static fn (): bool => self::askWhetherMayPublishOn($actor, $model, $siteId),
        );
    }

    /** @param  class-string<Model>  $model */
    private static function askWhetherMayPublishOn(Authenticatable $actor, string $model, mixed $siteId): bool
    {
        $onSite = MediaReviewGuard::pageOnItsSite((new Page)->forceFill(['site_id' => $siteId]));

        if ($onSite instanceof Page && PageReviewGuard::mayPublish($actor, $onSite)) {
            return true;
        }

        // A record like a page can have a publish rule of its own, such as an event's.
        return ! is_a($model, Page::class, true) && PageReviewGuard::mayPublish($actor, (new $model)->forceFill(['site_id' => $siteId]));
    }

    /**
     * Somebody who may publish on each site they work on, not only the one they have open, has nobody to review their changes. What they may reach of another
     * site is not a matter of review: {@see SharedWidgetAccess} and the policies decide that.
     */
    private static function publishesEverywhere(?Authenticatable $actor): bool
    {
        return $actor instanceof Authenticatable
            && resolve(PublishRightsMemo::class)->remember($actor, 'everywhere', static fn (): bool => self::askWhetherPublishesEverywhere($actor));
    }

    /** An install without the right to publish leaves that to everybody who may change a page, so nobody there waits for a review. */
    private static function separatesPublishing(): bool
    {
        return InstallMode::isEmbedded()
            || resolve(PermissionRegistrar::class)->getPermissions(['name' => CapellPermission::PublishPage->name()])->isNotEmpty();
    }

    private static function askWhetherPublishesEverywhere(Authenticatable $actor): bool
    {
        if (SiteScope::isGlobalActor($actor) || ! self::separatesPublishing()) {
            return true;
        }

        $siteIds = resolve(UserAccess::class)->assignedSiteIds($actor, acrossAllSites: true);

        return $siteIds->isNotEmpty() && $siteIds->every(static fn (mixed $siteId): bool => self::mayPublishOn($actor, Page::class, $siteId));
    }
}
