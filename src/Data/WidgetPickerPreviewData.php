<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Data;

use Capell\LayoutBuilder\Enums\WidgetSourceEnum;
use Spatie\LaravelData\Data;

final class WidgetPickerPreviewData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $imageUrl,
        public readonly string $icon,
        public readonly bool $disabled,
        public readonly string $description = '',
        /** What finds the widget in a search, beside its name and description. */
        public readonly string $words = '',
        public readonly ?WidgetSourceEnum $source = null,
    ) {}
}
