<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Fixtures;

use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;

/** An action as somebody could write it: it changes the layout and tells nobody. */
final class LayoutBuilderWithForgetfulAction extends LayoutBuilder
{
    public function dropEveryArea(): void
    {
        $this->containers = [];
        $this->layoutModified = true;
    }
}
