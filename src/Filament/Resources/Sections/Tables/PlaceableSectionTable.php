<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\Sections\Tables;

use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\ContentSections\Filament\Resources\Sections\Tables\SectionSelectionTable;
use Capell\ContentSections\Models\Section;
use Capell\LayoutBuilder\Support\Assets\PlaceableAssetScope;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Override;

/** The sections one page may show, for the person choosing. */
class PlaceableSectionTable implements TableConfigurator
{
    #[Override]
    public static function configure(Table $table): Table
    {
        return SectionSelectionTable::configure($table)
            ->modifyQueryUsing(function (Builder $query, HasTable $livewire): Builder {
                if (! Gate::allows('viewAny', Section::class)) {
                    return $query->whereRaw('1 = 0');
                }

                $arguments = method_exists($livewire, 'getTableArguments') ? $livewire->getTableArguments() : [];

                return PlaceableAssetScope::apply($query, $arguments['siteId'] ?? null, $arguments['workspaceId'] ?? null);
            });
    }
}
