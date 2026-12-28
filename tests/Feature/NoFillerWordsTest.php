<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Filament\Resources\Widgets\RelationManagers\WidgetAssetsRelationManager;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('says what the list of a widget\'s assets holds, in each language', function (string $locale, string $words): void {
    // Bug caught: the list was explained with "Widget Page Assets Description".
    test()->actingAsAdmin();
    app()->setLocale($locale);

    Livewire::test(WidgetAssetsRelationManager::class, [
        'ownerRecord' => WidgetAsset::factory()->create()->widget,
        'pageClass' => EditWidget::class,
    ])->assertSuccessful()->assertSee($words);
})->with([
    'English' => ['en', 'What this widget shows, and on which page.'],
    'German' => ['de', 'Was dieses Widget zeigt und auf welcher Seite.'],
]);
