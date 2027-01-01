<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Rollback;

use Capell\Admin\Contracts\Activity\NamesChangedFields;
use Capell\Core\Models\Page;
use Capell\Core\Support\Content\PageHeading;
use Override;

/** The big heading of a Hero is one of the page's own words. History calls it what the panel of the Hero calls it. */
final class PageHeadlineName implements NamesChangedFields
{
    #[Override]
    public function changedFieldNames(string $modelClass): array
    {
        return $modelClass === Page::class ? [
            'translations.meta.hero_title' => (string) __('capell-layout-builder::form.page_headline'),
            'translations.meta.' . PageHeading::HERO_TITLE_KEY => (string) __('capell-admin::form.formatted_heading'),
        ] : [];
    }
}
