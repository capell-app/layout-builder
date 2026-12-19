<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\Layouts\Pages;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\LayoutBuilder\Filament\Resources\LayoutBuilderResource;
use Capell\LayoutBuilder\Filament\Resources\Widgets\WidgetResource;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Filament\Actions\Action;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Override;

class ListLayouts extends \Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts
{
    /** @return class-string<LayoutBuilderResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<LayoutBuilderResource> $resource */
        $resource = AdminSurfaceLookup::resource(
            ResourceEnum::Layout,
            LayoutBuilderAdminRegistrar::LAYOUT_RESOURCE_NAME,
        );

        return $resource;
    }

    /** Layouts and Layout Presets are two tabs of one place. */
    #[Override]
    public function content(Schema $schema): Schema
    {
        $content = parent::content($schema);

        return $content->components([
            View::make('capell-layout-builder::filament.resources.layout-tabs')->viewData(['presetsActive' => false]),
            ...$content->getComponents(withOriginalKeys: true),
        ]);
    }

    /**
     * Widgets have no sidebar item, so the Layouts list links to them. Layout presets are the
     * second tab above the list.
     */
    #[Override]
    protected function getActions(): array
    {
        return [
            ...parent::getActions(),
            Action::make('widgets')
                ->label(WidgetResource::getNavigationLabel())
                ->icon(WidgetResource::getNavigationIcon())
                ->color('gray')
                ->url(WidgetResource::getUrl('index'))
                ->visible(fn (): bool => WidgetResource::canViewAny()),
        ];
    }
}
