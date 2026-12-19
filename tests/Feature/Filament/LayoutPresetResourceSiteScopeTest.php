<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Enums\LayoutPresetMode;
use Capell\LayoutBuilder\Filament\Resources\LayoutPresets\LayoutPresetResource;
use Capell\LayoutBuilder\Filament\Resources\LayoutPresets\Pages\ListLayoutPresets;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\LayoutPresetUsage;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBulkChangeScopedUser;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

afterEach(function (): void {
    LayoutBulkChangeScopedUser::$assignedSiteIdsByUser = [];
});

it("lists only the layout presets on a site-scoped admin's own sites", function (): void {
    $ownSite = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $own = LayoutPreset::factory()->create(['site_id' => $ownSite->getKey()]);
    $other = LayoutPreset::factory()->create(['site_id' => $otherSite->getKey()]);

    config()->set('auth.providers.users.model', LayoutBulkChangeScopedUser::class);
    $actor = LayoutBulkChangeScopedUser::query()->create([
        'name' => 'Site editor',
        'email' => 'preset-site-editor@example.test',
        'password' => 'password',
    ]);
    $actorId = $actor->getKey();
    $ownSiteId = $ownSite->getKey();

    if (! is_int($actorId) || ! is_int($ownSiteId)) {
        throw new RuntimeException('Expected persisted actor and site IDs.');
    }

    LayoutBulkChangeScopedUser::$assignedSiteIdsByUser[$actorId] = [$ownSiteId];
    test()->actingAs($actor);

    expect(LayoutPresetResource::getEloquentQuery()->pluck('id')->all())->toBe([$own->getKey()])
        ->and(LayoutPresetResource::getEloquentQuery()->whereKey($other->getKey())->exists())->toBeFalse();
});

it("still lists every site's layout presets for a global admin", function (): void {
    $presets = collect([Site::factory()->create(), Site::factory()->create()])
        ->map(fn (Site $site): LayoutPreset => LayoutPreset::factory()->create(['site_id' => $site->getKey()]));

    test()->actingAsAdmin();

    expect(LayoutPresetResource::getEloquentQuery()->orderBy('id')->pluck('id')->all())
        ->toBe($presets->map->getKey()->all());
});

it('lists no layout presets when no one is signed in', function (): void {
    LayoutPreset::factory()->create(['site_id' => Site::factory()->create()->getKey()]);

    expect(LayoutPresetResource::getEloquentQuery()->exists())->toBeFalse();
});

it('renames a layout preset from the list', function (): void {
    test()->actingAsAdmin();
    $preset = LayoutPreset::factory()->create(['site_id' => Site::factory()->create()->getKey(), 'name' => 'Old name']);

    Livewire::test(ListLayoutPresets::class)
        ->callAction(TestAction::make('rename')->table($preset), ['name' => 'Spring landing'])
        ->assertHasNoActionErrors();

    expect($preset->refresh()->name)->toBe('Spring landing');
});

it('deletes an unused layout preset and keeps a synced one that is in use', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->create();
    $unused = LayoutPreset::factory()->create(['site_id' => $site->getKey(), 'mode' => LayoutPresetMode::Linked]);
    $used = LayoutPreset::factory()->create(['site_id' => $site->getKey(), 'mode' => LayoutPresetMode::Linked]);
    LayoutPresetUsage::query()->create([
        'preset_id' => $used->getKey(),
        'preset_item_id' => (string) str()->uuid(),
        'layout_id' => Layout::factory()->create(['site_id' => $site->getKey()])->getKey(),
        'container_key' => 'main',
    ]);

    Livewire::test(ListLayoutPresets::class)
        ->callAction(TestAction::make(DeleteAction::class)->table($unused))
        ->callAction(TestAction::make(DeleteAction::class)->table($used))
        ->assertNotified(__('capell-layout-builder::generic.layout_preset_in_use'));

    expect($unused->fresh())->toBeNull()
        ->and($used->fresh())->not->toBeNull();
});
