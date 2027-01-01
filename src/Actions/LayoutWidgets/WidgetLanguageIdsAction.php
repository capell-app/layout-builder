<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\LayoutWidgets;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The languages a widget can be written in: those of the site being edited, or of every site this person
 * works on where a widget is opened by itself, because it belongs to no site of its own.
 *
 * @method static list<int> run(?Site $site = null)
 */
final class WidgetLanguageIdsAction
{
    use AsFake;
    use AsObject;

    /** @return list<int> */
    public function handle(?Site $site = null): array
    {
        $sites = $site instanceof Site
            ? collect([$site->loadMissing('siteDomains:id,language_id,site_id')])
            : SiteAccess::current()->query(Site::class)->with('siteDomains:id,language_id,site_id')->get(['id', 'language_id']);

        $ids = $sites
            ->flatMap(static fn (Site $site): Collection => $site->siteDomains->pluck('language_id')->push($site->language_id))
            ->filter()
            ->unique();

        return array_values(Language::query()->whereIn('id', $ids)->enabled()->ordered()->pluck('id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all());
    }
}
