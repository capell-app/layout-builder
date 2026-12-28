<?php

declare(strict_types=1);

namespace Capell\ContentSections\Data;

use Capell\ContentSections\Enums\PublicSectionFragmentOutcome;
use InvalidArgumentException;

final readonly class PublicSectionFragmentResultData
{
    /** @param  bool  $forThisVisitorOnly  the page is closed to strangers, so no cache may keep this copy */
    public function __construct(
        public PublicSectionFragmentOutcome $outcome,
        public ?string $html = null,
        public bool $forThisVisitorOnly = false,
    ) {
        if (($outcome === PublicSectionFragmentOutcome::Rendered && (! is_string($html) || trim($html) === ''))
            || ($outcome !== PublicSectionFragmentOutcome::Rendered && $html !== null)) {
            throw new InvalidArgumentException('Fragment outcome and HTML must agree.');
        }
    }
}
