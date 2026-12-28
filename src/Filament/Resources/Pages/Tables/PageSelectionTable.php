<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\Pages\Tables;

use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\Page\PageNameColumn;
use Capell\Admin\Filament\Components\Tables\Columns\SiteColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\LayoutBuilder\Support\Assets\PlaceableAssetScope;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User;
use Override;

class PageSelectionTable implements TableConfigurator
{
    #[Override]
    public static function configure(Table $table): Table
    {
        /* @var class-string<\Capell\Core\Models\Page> $model */
        $model = Page::class;

        return $table
            ->query(fn (): Builder => $model::query()->with([
                'ancestors.type',
                'site',
                'translation',
                'translations.language',
                'type',
            ]))
            ->defaultSort('updated_at', 'desc')
            ->emptyStateHeading(__('capell-layout-builder::table.page_selection_empty_heading'))
            ->emptyStateDescription(__('capell-layout-builder::table.page_selection_empty_description'))
            ->columns([
                IdentifierColumn::make('id'),
                PageNameColumn::make('name'),
                SiteColumn::make('site.name'),
            ])
            ->filters([
                SelectFilter::make('site_id')
                    ->label(__('capell-admin::form.site'))
                    ->relationship(
                        name: 'site',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->ordered(),
                    ),
            ])
            ->modifyQueryUsing(function (Builder $query, HasTable $livewire): Builder {
                $arguments = method_exists($livewire, 'getTableArguments') ? $livewire->getTableArguments() : [];
                $excludeIds = $arguments['excludeIds'] ?? [];
                $pageId = $arguments['pageId'] ?? null;
                $siteId = $arguments['siteId'] ?? null;
                $user = auth()->user();
                $access = SiteAccess::current();

                if (! $user instanceof User || ! $user->can('viewAny', Page::class)) {
                    return $query->whereRaw('1 = 0');
                }

                return PlaceableAssetScope::apply($access->scope($query), $siteId, $arguments['workspaceId'] ?? null)
                    // A page type can be limited to some roles; the page policy lets only a super admin past that.
                    ->unless($access->isGlobal(), fn (Builder $query): Builder => $query->whereIn(
                        $query->getModel()->getQualifiedKeyName(),
                        Page::query()->accessibleByUser($user)->select((new Page)->getQualifiedKeyName()),
                    ))
                    ->when($excludeIds !== [], fn (Builder $query) => $query->whereNotIn('id', $excludeIds))
                    ->when($pageId, fn (Builder $query) => $query->whereKeyNot($pageId));
            });
    }
}
