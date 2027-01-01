<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentRights;

use Capell\Admin\Support\SiteScope;
use Capell\ContentSections\Models\Section;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * A widget, and a section without a site, are there for every site to use. A change to one shows on each page that has it,
 * so it takes the right to make that change on each of their sites. Somebody with all sites is never held back, nor is
 * anybody on an install with one site.
 */
final class OtherSites
{
    /** The rows of a list, so that its policy asks once for all of them. */
    public static function rows(mixed $records): void
    {
        RowsReadTogether::remember(is_iterable($records) ? $records : [], static fn (Model $record): ?int => $record instanceof Section
            ? self::storedId($record)
            : self::widgetId($record));
    }

    /** Whether another site shows a widget, or an item that the widget shows on every page that has it. */
    public static function showWidget(Authenticatable $actor, Widget|WidgetAsset $record, string $permission): bool
    {
        return self::show($actor, $record, self::widgetId($record), $permission, 'elsewhere', WidgetContentAccess::shownElsewhere(...));
    }

    /** Whether another site shows a section that belongs to no site. A draft is asked about as its live section. */
    public static function showSection(Authenticatable $actor, Section $section, string $permission): bool
    {
        return self::show($actor, $section, self::sectionId($section), $permission, 'elsewhere', SectionsOnOtherSites::among(...));
    }

    /** Whether a section beneath this one belongs to another site or is shown there. They are deleted and restored together. */
    public static function haveSectionBeneath(Authenticatable $actor, Section $section, string $permission): bool
    {
        return self::show($actor, $section, self::storedId($section), $permission, 'beneath', SectionsOnOtherSites::aboveThoseOfOthers(...));
    }

    public static function refusal(): Response
    {
        return Response::deny((string) __('capell-layout-builder::message.used_by_other_sites'));
    }

    /** @param  callable(list<int>, list<int>): list<int>  $shownElsewhere  which of these another site than these shows */
    private static function show(Authenticatable $actor, Model $record, ?int $id, string $permission, string $question, callable $shownElsewhere): bool
    {
        if ($id === null) {
            return false;
        }

        $actorId = $actor->getAuthIdentifier();
        $who = implode('|', [$actor::class, is_scalar($actorId) ? $actorId : '', PermissionTeamContext::activeTeamId(), $permission]);

        $ownSiteIds = RowsReadTogether::answer($record, $id, 'own sites|' . $who, static fn (): ?array => SiteScope::isGlobalActor($actor) || self::isOneSiteInstall()
            ? null
            : self::siteIdsWith($actor, $permission));

        return $ownSiteIds !== null
            && in_array($id, RowsReadTogether::answer($record, $id, $question . '|' . implode(',', $ownSiteIds), static fn (array $ids): array => $shownElsewhere($ids, $ownSiteIds)), true);
    }

    /** An item on a page is that page's own. One without a page shows wherever its widget does. */
    private static function widgetId(Model $record): ?int
    {
        $id = match (true) {
            $record instanceof WidgetAsset => $record->pageable_id === null ? $record->widget_id : null,
            $record instanceof Widget => $record->exists ? $record->getKey() : null,
            default => null,
        };

        return is_numeric($id) ? (int) $id : null;
    }

    /** The stored site counts, and not one that a form is about to give it. For a draft, that is the site of its live section. */
    private static function sectionId(Section $section): ?int
    {
        return blank($section->getOriginal('site_id')) || $section->getOriginal('workspace_id') > 0 ? self::storedId($section) : null;
    }

    private static function storedId(Section $section): ?int
    {
        $id = $section->exists ? $section->getKey() : null;

        return is_numeric($id) ? (int) $id : null;
    }

    private static function isOneSiteInstall(): bool
    {
        return Site::query()->withoutGlobalScopes()->offset(1)->limit(1)->doesntExist();
    }

    /**
     * The open site, and every other site this person is assigned to and holds the permission on. A deleted site shows
     * nothing and nobody can be given a role on it, so it holds nobody back.
     *
     * @return list<int>
     */
    private static function siteIdsWith(Authenticatable $actor, string $permission): array
    {
        $access = resolve(UserAccess::class);
        $open = $access->assignedSiteIds($actor);
        $elsewhere = $access->assignedSiteIds($actor, acrossAllSites: true)->diff($open)->filter(
            static fn (int $siteId): bool => PermissionTeamContext::run(
                $siteId,
                static fn (): bool => $access->hasPermission($actor, $permission),
                $actor instanceof Model ? $actor : null,
            ),
        );

        $deleted = Site::query()->withoutGlobalScopes()->whereNotNull('deleted_at')->pluck('id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0);

        return array_values($open->merge($elsewhere)->merge($deleted)->unique()->sort()->all());
    }
}
