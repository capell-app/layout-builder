<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Enums\LayoutTypeEnum;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\ListWidgets;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('widget');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Blueprint::factory()->type(LayoutTypeEnum::Widget)->default()->create();
});

it('saves a new widget from the widgets list with a key made from its name', function (string $name, string $key): void {
    Livewire::test(ListWidgets::class)
        ->mountAction('create')
        ->fillForm(['name' => $name])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(Widget::query()->where('name', $name)->sole()->key)->toBe($key);
})->with([
    'words' => ['Opening hours', 'opening-hours'],
    'a name with no Latin letters or numbers' => ['🎉', 'widget'],
]);

it('gives two widgets of one name a key each', function (): void {
    Widget::factory()->create(['name' => 'Opening hours', 'key' => 'opening-hours']);

    Livewire::test(ListWidgets::class)
        ->mountAction('create')
        ->fillForm(['name' => 'Opening hours'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(Widget::query()->where('name', 'Opening hours')->orderBy('id')->pluck('key')->all())->toBe(['opening-hours', 'opening-hours-2']);
});
