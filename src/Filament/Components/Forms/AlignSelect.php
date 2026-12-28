<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms;

use Capell\LayoutBuilder\Enums\TextAlignment;
use Filament\Forms\Components\Select;
use Override;

class AlignSelect extends Select
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-layout-builder::form.align'))
            ->placeholder(__('capell-layout-builder::form.theme_default'))
            ->options(TextAlignment::class);
    }
}
