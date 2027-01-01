<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Filament\Resources\LayoutPresets\Pages\ListLayoutPresets;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Tables\Columns\TextColumn;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('names when a saved layout was changed in the language of the admin', function (): void {
    app()->setLocale('de');
    test()->actingAsAdmin();

    Livewire::test(ListLayoutPresets::class)
        ->assertTableColumnExists('updated_at', fn (TextColumn $column): bool => $column->getLabel() === 'Aktualisiert');
});
