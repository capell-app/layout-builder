<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Canvas;

use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Enums\FrontendRenderAudience;

/** Whether the page under way is drawn for somebody who edits it, and so may carry hints. */
final class PageBeingEdited
{
    public static function isDrawn(): bool
    {
        if (resolve(LayoutCanvasRenderScope::class)->isActive()) {
            return true;
        }

        // Named audiences only: a request that says nothing about who is looking is a visitor's.
        return app()->bound(FrontendContextReader::class)
            && in_array(
                resolve(FrontendContextReader::class)->renderPayload()->renderAudience,
                [FrontendRenderAudience::Preview, FrontendRenderAudience::Admin],
                true,
            );
    }
}
