<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Resources\Sections\Pages;

use Capell\Admin\Filament\Concerns\ApplySearchRelationsTable;
use Capell\Admin\Filament\Concerns\HasSiteTableFilterTabs;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\ContentSections\Enums\ResourceEnum;
use Capell\ContentSections\Filament\Actions\CreateContentAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Override;

class ListSections extends ListRecords
{
    use ApplySearchRelationsTable;
    use HasSiteTableFilterTabs;

    protected string $siteRelation = 'sections';

    #[Override]
    public static function getResource(): string
    {
        return AdminSurfaceLookup::resource(ResourceEnum::Section);
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-layout-builder::sections.generic.sections_info');
    }

    #[Override]
    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    #[Override]
    protected function getActions(): array
    {
        return [
            CreateContentAction::make('create')
                ->redirectAfterCreate(),
        ];
    }

    #[Override]
    protected function getHeaderWidgets(): array
    {
        /** @var class-string<DeclaresListKit&\Filament\Resources\Resource> $resource */
        $resource = static::getResource();

        return ListKit::headerWidgets($resource);
    }

    protected function getSearchRelationColumns(): array
    {
        return [
            'translations' => [
                'content',
                'meta->label',
                'title',
            ],
        ];
    }
}
