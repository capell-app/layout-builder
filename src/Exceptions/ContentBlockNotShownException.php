<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Exceptions;

use RuntimeException;
use Throwable;

/** A visitor got the page without one of its blocks. Names the page and the block, never what somebody typed in it. */
final class ContentBlockNotShownException extends RuntimeException
{
    public function __construct(
        private readonly string $blockType,
        private readonly ?string $pageType,
        private readonly int|string|null $pageId,
        Throwable $previous,
    ) {
        parent::__construct(sprintf(
            'The block [%s] is left out of the page [%s %s] because it cannot be shown. The rest of the page is shown.',
            $blockType === '' ? 'unknown' : $blockType,
            $pageType ?? 'unknown',
            $pageId ?? '-',
        ), previous: $previous);
    }

    /** @return array{page_type: ?string, page_id: int|string|null, block_type: string} */
    public function context(): array
    {
        return ['page_type' => $this->pageType, 'page_id' => $this->pageId, 'block_type' => $this->blockType];
    }
}
