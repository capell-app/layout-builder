<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Admin\Support\SiteScope;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Gate;

/**
 * Who may change the content record behind a widget's item. The same record can be shown by many rows, so access
 * to the page or widget that shows it is not enough.
 */
final class WidgetItemAccess
{
    /** @param  bool  $byContentRight  whether the right to edit the content of the page that shows it was asked instead */
    public static function assertCanChange(Authenticatable $actor, Model $item, bool $byContentRight = false): void
    {
        if ($byContentRight && $item instanceof Section) {
            throw_unless(WidgetContentAccess::allowsSection($actor, $item), AuthorizationException::class);
        } elseif (Gate::getPolicyFor($item) !== null) {
            Gate::forUser($actor)->authorize('update', $item);
        }

        throw_if(
            self::changeNeedsReview($actor, $item),
            AuthorizationException::class,
            __('capell-layout-builder::message.item_needs_review'),
        );

        throw_if(self::belongsToAnotherSitesPage($actor, $item), AuthorizationException::class);
    }

    /** Whether this person may change the stored record a row of this type and id points at. */
    public static function canChange(Authenticatable $actor, string $type, int|string $id, bool $byContentRight = false): bool
    {
        $class = self::modelClass($type);
        $item = $class === null ? null : self::stored(new $class)->whereKey($id)->first();

        if (! $item instanceof Model) {
            return false;
        }

        try {
            self::assertCanChange($actor, $item, $byContentRight);
        } catch (AuthorizationException) {
            return false;
        }

        return true;
    }

    /**
     * Whether visitors see the item and this person may not publish it. A section follows the pages that show it, and a
     * draft of one leaves them alone, so {@see LayoutReviewGuard::itemRequiresReview()} is asked where it is stored.
     */
    public static function changeNeedsReview(?Authenticatable $actor, Model $item): bool
    {
        return ! $item instanceof Section && PageReviewGuard::requiresReview($actor, $item);
    }

    /** The stored record a row points at, whether or not the current workspace shows it. */
    public static function itemOf(WidgetAsset $row): ?Model
    {
        $class = self::modelClass($row->asset_type);

        return $class === null ? null : self::stored(new $class)->whereKey($row->asset_id)->first();
    }

    /** Whether a page other than this one shows the item, through a row of its own or a widget its layout shares. */
    public static function showsOnOtherPages(WidgetAsset $row, ?Model $page): bool
    {
        $item = $row->asset;

        if (! $item instanceof Model) {
            return false;
        }

        $rows = WidgetAsset::query()
            ->whereIn('asset_type', self::typeNames($item))
            ->where('asset_id', $row->asset_id);

        $onAnotherPage = (clone $rows)
            ->whereNotNull(['pageable_type', 'pageable_id'])
            ->when($page instanceof Model, static fn (Builder $query): Builder => $query->whereNot(
                static fn (Builder $own): Builder => $own
                    ->where('pageable_type', $page?->getMorphClass())
                    ->whereIn('pageable_id', self::copiesOf($page)),
            ))
            ->exists();

        if ($onAnotherPage) {
            return true;
        }

        $widgetIds = (clone $rows)->whereNull(['pageable_type', 'pageable_id'])->distinct()->pluck('widget_id')->all();

        if ($widgetIds === []) {
            return false;
        }

        $otherPages = static fn (Builder $pages): Builder => $pages->when(
            $page instanceof Page,
            static fn (Builder $query): Builder => $query->whereKeyNot($page?->getKey()),
        );

        return Widget::query()
            ->whereKey($widgetIds)
            ->withLayoutsCount(Layout::query()->whereHas('pages', $otherPages, $page instanceof Page ? '>=' : '>', 1))
            ->get()
            ->where('layouts_count', '>', 0)
            ->isNotEmpty();
    }

    /**
     * Rows name an item's type by its short name or by its class.
     *
     * @return list<string>
     */
    public static function typeNames(Model $item): array
    {
        return array_values(array_unique([$item->getMorphClass(), $item::class]));
    }

    /**
     * An item with a site is that site's own, which its policy has checked. One without a site belongs to every
     * site whose pages show it.
     */
    public static function belongsToAnotherSitesPage(Authenticatable $actor, Model $item): bool
    {
        if (filled($item->getAttributes()['site_id'] ?? null) || SiteScope::isGlobalActor($actor)) {
            return false;
        }

        $pageIds = WidgetAsset::query()
            ->whereIn('asset_type', self::typeNames($item))
            ->where('asset_id', $item->getKey())
            ->whereNotNull(['pageable_type', 'pageable_id'])
            ->distinct()
            ->get(['pageable_type', 'pageable_id'])
            ->groupBy('pageable_type')
            ->map(static fn ($rows): array => $rows->pluck('pageable_id')->all());

        foreach ($pageIds as $type => $ids) {
            $class = self::modelClass($type);

            if ($class === null) {
                continue;
            }

            foreach (self::stored(new $class)->whereKey($ids)->distinct()->pluck('site_id') as $siteId) {
                $site = is_numeric($siteId) ? Site::query()->withoutGlobalScopes()->find((int) $siteId) : null;

                if (! $site instanceof Site || ! SiteScope::actorCanUseSite($actor, $site)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The page and its copies in workspaces, which hold rows of their own.
     *
     * @return list<mixed>
     */
    private static function copiesOf(?Model $page): array
    {
        $uuid = $page?->getAttributes()['uuid'] ?? null;

        return $page instanceof Model && filled($uuid)
            ? array_values($page::query()->withoutGlobalScopes()->where('uuid', $uuid)->pluck($page->getKeyName())->all())
            : [$page?->getKey()];
    }

    /** @return class-string<Model>|null */
    private static function modelClass(mixed $type): ?string
    {
        $class = is_string($type) ? (Relation::getMorphedModel($type) ?? $type) : null;

        return $class !== null && is_a($class, Model::class, true) ? $class : null;
    }

    /** @return Builder<Model> */
    private static function stored(Model $model): Builder
    {
        return $model::query()
            ->withoutGlobalScopes()
            ->when(
                in_array(SoftDeletes::class, class_uses_recursive($model), true),
                static fn (Builder $query): Builder => $query->whereNull('deleted_at'),
            );
    }
}
