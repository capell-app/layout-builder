<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Admin\Actions\Pages\ResolvePublishPanelViewAction;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Core\Actions\PublicRead\PageUrlIsPubliclyReadableAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The page's public address, only while visitors can see it. A page with addresses in several languages gives the one in
 * the site's own language, which is what the canvas shows.
 *
 * @method static string|null run(Page $page)
 */
class ResolvePublicPageUrlAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $page): ?string
    {
        $state = ResolvePublishPanelViewAction::run($page);

        if ($page->trashed() || ! $state->isLive() || $state->enabled === false) {
            return null;
        }

        $siteLanguageId = $page->site?->language_id;

        $pageUrl = $page->pageUrls()
            ->where('site_id', $page->getAttribute('site_id'))
            ->whereNull('type')
            ->enabled()
            ->whereHas('siteDomain', static fn (Builder $domain): Builder => $domain->where('status', true))
            ->with('siteDomain')
            ->orderBy('id')
            ->get()
            ->whereInstanceOf(PageUrl::class)
            ->sortBy(static fn (PageUrl $url): int => $url->language_id === $siteLanguageId ? 0 : 1)
            ->first(static fn (PageUrl $url): bool => PageUrlIsPubliclyReadableAction::run($url));

        return PageUrlPresenter::fullUrl($pageUrl);
    }
}
