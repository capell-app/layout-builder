<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Enums\LayoutPresetMode;
use Capell\LayoutBuilder\Filament\Resources\LayoutPresets\LayoutPresetResource;
use Capell\LayoutBuilder\Filament\Resources\LayoutPresets\Pages\ListLayoutPresets;
use Capell\LayoutBuilder\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('offers Layout Presets as a tab on the Layouts list and not as its own menu entry', function (): void {
    Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->assertSee(__('capell-layout-builder::navigation.layout_presets'))
        ->assertSeeHtml(LayoutPresetResource::getUrl('index'));

    expect(LayoutPresetResource::shouldRegisterNavigation())->toBeFalse();
});

it('shows the same two tabs on the presets list, with a way back to Layouts', function (): void {
    Livewire::test(ListLayoutPresets::class)
        ->assertSuccessful()
        ->assertSeeHtml(ListLayouts::getResource()::getUrl('index'))
        ->assertSee(__('capell-layout-builder::navigation.layouts'));
});

it('hides Revision and Usage Count by default while keeping them in the column toggle', function (): void {
    LayoutPreset::factory()->create(['site_id' => Site::factory()->create()->getKey()]);

    $page = Livewire::test(ListLayoutPresets::class)->instance();

    throw_unless($page instanceof ListLayoutPresets, RuntimeException::class, 'Expected the presets list page.');

    $table = $page->getTable();

    expect($table->getColumn('revision')?->isToggleable())->toBeTrue()
        ->and($table->getColumn('revision')?->isToggledHiddenByDefault())->toBeTrue()
        ->and($table->getColumn('usages_count')?->isToggledHiddenByDefault())->toBeTrue()
        ->and($table->getColumn('name')?->isToggledHiddenByDefault())->toBeFalse();
});

it('shows the one-sentence empty state on the presets list', function (): void {
    Livewire::test(ListLayoutPresets::class)
        ->assertSee(__('capell-layout-builder::generic.no_layout_presets'));
});

it('shows a preset type in words rather than its stored value', function (): void {
    $preset = LayoutPreset::factory()->create([
        'site_id' => Site::factory()->create()->getKey(),
        'mode' => LayoutPresetMode::Linked,
    ]);

    Livewire::test(ListLayoutPresets::class)
        ->assertTableColumnFormattedStateSet('mode', 'Synced', record: $preset);
});
