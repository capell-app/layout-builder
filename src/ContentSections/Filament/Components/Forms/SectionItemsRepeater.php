<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Components\Forms;

use Filament\Forms\Components\Repeater;
use Override;

/**
 * A list in a section's settings. A section whose type was changed can still hold another type's value under the same
 * name, such as a number of `columns`, which is not a list.
 */
final class SectionItemsRepeater extends Repeater
{
    #[Override]
    public function getRawState(): mixed
    {
        $state = parent::getRawState();

        return is_array($state) ? $state : null;
    }
}
