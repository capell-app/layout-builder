<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Support;

use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Illuminate\Database\Eloquent\Model;

/** Closes one page to strangers, as an access package does. */
final readonly class ClosedPageRule implements PublicPageReadEligibility
{
    private function __construct(private mixed $pageId) {}

    public static function close(Model $page): void
    {
        resolve(PublicPageReadEligibilityRegistry::class)->register(new self($page->getKey()));
    }

    public function key(): string
    {
        return 'closed-page-test';
    }

    public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
    {
        return $candidate->pageableId !== $this->pageId;
    }

    public function arePubliclyReadable(array $candidates): array
    {
        return array_map($this->isPubliclyReadable(...), $candidates);
    }
}
