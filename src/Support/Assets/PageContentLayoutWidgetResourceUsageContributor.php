<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Assets;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\Frontend\Contracts\FrontendWidgetResourceUsageContributor;
use Capell\Frontend\Data\Assets\FrontendWidgetResourceUsageData;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\LayoutBuilder\Actions\LayoutWidgets\BuildLayoutWidgetResourceUsagesAction;
use Capell\LayoutBuilder\Enums\LayoutWidgetTarget;
use Capell\LayoutBuilder\Support\ContentBlocks\StoredContentBlocks;
use Override;

class PageContentLayoutWidgetResourceUsageContributor implements FrontendWidgetResourceUsageContributor
{
    /**
     * @return list<FrontendWidgetResourceUsageData>
     */
    #[Override]
    public function usages(FrontendRenderContextData $context): array
    {
        $page = $context->page;

        if (! $page instanceof Pageable || ! $page instanceof Page) {
            return [];
        }

        // What is stored is what visitors see, also after "Edit with blocks" or "Edit as HTML" and before the next save.
        $content = StoredContentBlocks::in($page->relationLoaded('translation') ? $page->translation?->content : null);

        if ($content === null) {
            return [];
        }

        return BuildLayoutWidgetResourceUsagesAction::run($content, LayoutWidgetTarget::FrontendBlade);
    }
}
