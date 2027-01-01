<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Filament\Resources\Sites\RelationManagers\SiteDomainsRelationManager;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;

/**
 * The editor draws a page as visitors get it, so it needs the address they open. While the site has none, one line says so
 * in the place of the picture, and everything that needs no picture works as before.
 */
trait SaysSiteHasNoAddress
{
    /**
     * Whether the page's site has no domain in its own language, which is the one the canvas shows. A domain that is
     * switched off still gives the page an address to be drawn with, as on a site that is not open yet.
     */
    public function siteHasNoAddress(): bool
    {
        $site = $this->page instanceof Page ? $this->page->site : null;

        return $site instanceof Site && $site->siteDomains->doesntContain(
            static fn (SiteDomain $domain): bool => $domain->language_id === $site->language_id,
        );
    }

    /** Where somebody who may edit the site adds its domain; null for everybody else. */
    public function addSiteAddressUrl(): ?string
    {
        $site = $this->page instanceof Page ? $this->page->site : null;

        if (! $site instanceof Site || ! SiteResource::canEdit($site)) {
            return null;
        }

        $tab = array_search(SiteDomainsRelationManager::class, SiteResource::getRelations(), true);

        return SiteResource::getUrl('edit', ['record' => $site, ...$tab === false ? [] : ['relation' => $tab]]);
    }
}
