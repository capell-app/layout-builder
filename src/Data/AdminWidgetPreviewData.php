<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Data;

use Capell\Core\Contracts\Media\MediaContract;
use Spatie\LaravelData\Data;

final class AdminWidgetPreviewData extends Data
{
    public function __construct(
        public string $view,
        public string $label,
        public ?string $title,
        public ?string $excerpt,
        public ?MediaContract $image,
        public ?string $typeLabel,
        public ?string $icon,
        public int $assetCount,
        public bool $hasPageAssets,
        public bool $usesPageContent,
    ) {}
}
