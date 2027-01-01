<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Enums;

use Filament\Support\Contracts\HasLabel;

enum LayoutBulkChangeRunStatus: string implements HasLabel
{
    case Previewed = 'previewed';
    case Blocked = 'blocked';
    case Queued = 'queued';
    case Applying = 'applying';
    case Applied = 'applied';
    case PartiallyApplied = 'partially_applied';
    case Reverted = 'reverted';
    case PartiallyReverted = 'partially_reverted';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return __('capell-layout-builder::generic.bulk_change_states.' . $this->value);
    }
}
