<?php

declare(strict_types=1);

namespace Capell\ContentSections\Data;

/**
 * Public-safe description of one section media item: a plain URL and optional alt text.
 */
final readonly class SectionMediaData
{
    public function __construct(
        public string $url,
        public ?string $alt = null,
        public ?int $width = null,
        public ?int $height = null,
        public ?string $srcset = null,
    ) {}

    /**
     * @return array{url: string, alt: string|null, width?: int, height?: int, srcset?: string}
     */
    public function toArray(): array
    {
        return ['url' => $this->url, 'alt' => $this->alt, ...array_filter(
            ['width' => $this->width, 'height' => $this->height, 'srcset' => $this->srcset],
            static fn (int|string|null $value): bool => $value !== null,
        )];
    }
}
