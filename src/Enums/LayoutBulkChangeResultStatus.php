<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Enums;

use Filament\Support\Contracts\HasLabel;

enum LayoutBulkChangeResultStatus: string implements HasLabel
{
    case Changed = 'changed';
    case Unchanged = 'unchanged';
    case Skipped = 'skipped';
    case Blocked = 'blocked';
    case Applied = 'applied';
    case Drifted = 'drifted';
    case Reverted = 'reverted';
    case RevertDrifted = 'revert_drifted';

    public function getLabel(): string
    {
        return __('capell-layout-builder::generic.bulk_change_layout_states.' . $this->value);
    }
}
