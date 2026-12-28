<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Rollback;

use Capell\Admin\Contracts\Activity\NamesChangedFields;
use Capell\Core\Models\Page;
use Override;

/** The big heading of a Hero is one of the page's own words. History calls it what the panel of the Hero calls it. */
final class PageHeadlineName implements NamesChangedFields
{
    #[Override]
    public function changedFieldNames(string $modelClass): array
    {
        return $modelClass === Page::class ? ['translations.meta.hero_title' => (string) __('capell-layout-builder::form.page_headline')] : [];
    }
}
