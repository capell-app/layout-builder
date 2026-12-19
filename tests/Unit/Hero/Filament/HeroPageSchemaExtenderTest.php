<?php

declare(strict_types=1);

use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Hero\Filament\Components\Forms\Page\HeroEditor;
use Capell\Hero\Filament\Extenders\HeroPageSchemaExtender;
use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Schema;

it('adds no tab, puts the hero line and text after each translated title and keeps the page hero fields in the form', function (): void {
    $extender = new HeroPageSchemaExtender;

    expect($extender->extendTabs(Schema::make(), []))->toBe([])
        ->and($extender->extendTranslationComponentsForHook(Schema::make(), PageTranslationSchemaHookEnum::AfterTitle))
        ->sequence(
            fn ($component) => $component->toBeInstanceOf(Actions::class),
            fn ($component) => $component->toBeInstanceOf(HeroEditor::class),
        )
        ->and($extender->extendTranslationComponentsForHook(Schema::make(), PageTranslationSchemaHookEnum::AfterContentEditor))
        ->toBe([])
        ->and(array_map(
            static fn (mixed $component): ?string => $component instanceof Hidden ? $component->getName() : null,
            $extender->extendSidebarComponents(Schema::make()),
        ))->toBe(['meta.show_hero', 'meta.hero_style', 'meta.hero_asset_source', 'meta.hero_height', 'meta.header_over_hero']);
});
