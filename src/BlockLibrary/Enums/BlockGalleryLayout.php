<?php

declare(strict_types=1);

namespace Capell\BlockLibrary\Enums;

use Filament\Support\Contracts\HasLabel;

enum BlockGalleryLayout: string implements HasLabel
{
    case Grid = 'grid';
    case Masonry = 'masonry';

    public function getLabel(): string
    {
        return __('capell-layout-builder::blocks.fields.gallery_layout_' . $this->value);
    }
}
