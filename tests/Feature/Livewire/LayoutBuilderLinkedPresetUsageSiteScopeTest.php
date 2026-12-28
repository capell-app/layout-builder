<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\LayoutPresetUsage;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

afterEach(function (): void {
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId(null);
    $registrar->teams = false;
    $registrar->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

it("counts only the admin's own sites when confirming a linked container update", function (): void {
    [$ownSite, $layout] = linkedUsageScenario();

    linkedUsageActAsSiteEditor($ownSite);

    $builder = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'site' => $ownSite]);

    expect(linkedUsageConfirmation($builder))->toBe('Update this linked container everywhere? 1 other linked container will change.')
        ->and(linkedUsageCountCall($builder))->toBe(1);
});

it("does not reveal how another site's preset is used when the container is pointed at it", function (): void {
    [$ownSite, $layout, $otherPreset] = linkedUsageScenario();
    $otherLink = data_get(linkedUsageLayoutOf($otherPreset)->containers, 'main.meta.preset');

    $containers = (array) $layout->containers;
    data_set($containers, 'main.meta.preset', $otherLink);
    $layout->update(['containers' => $containers]);

    linkedUsageActAsSiteEditor($ownSite);

    $builder = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'site' => $ownSite]);

    expect(linkedUsageConfirmation($builder))->toBe('Update this linked container everywhere? No other linked containers will change.')
        ->and(linkedUsageCountCall($builder))->toBe(0);
});

it("does not hand another site's preset to the browser when the container is pointed at it", function (): void {
    [$ownSite, $layout, $otherPreset] = linkedUsageScenario();
    $otherLink = data_get(linkedUsageLayoutOf($otherPreset)->containers, 'main.meta.preset');

    $containers = (array) $layout->containers;
    data_set($containers, 'main.meta.preset', $otherLink);
    $layout->update(['containers' => $containers]);

    linkedUsageActAsSiteEditor($ownSite);

    $builder = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'site' => $ownSite]);

    expect(fn (): Testable => $builder->call('linkedPresetForContainer', 'main'))
        ->toThrow(MethodNotFoundException::class);
});

it('still counts every site for a global admin', function (): void {
    [$ownSite, $layout] = linkedUsageScenario();

    test()->actingAsAdmin();

    $builder = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'site' => $ownSite]);

    expect(linkedUsageConfirmation($builder))->toBe('Update this linked container everywhere? 3 other linked containers will change.')
        ->and(linkedUsageCountCall($builder))->toBe(3);
});

/**
 * Builds a linked preset on the admin's own site, used by one more layout there and two on another site, and a second
 * linked preset on the other site, used by two layouts there.
 *
 * @return array{Site, Layout, LayoutPreset}
 */
function linkedUsageScenario(): array
{
    test()->actingAsAdmin();

    $ownSite = Site::factory()->create();
    $otherSite = Site::factory()->create();

    [$layout, $ownPreset] = linkedUsageCreateLinkedPreset($ownSite, 'Own shared hero');
    linkedUsageAddUsage($ownPreset, $ownSite);
    linkedUsageAddUsage($ownPreset, $otherSite);
    linkedUsageAddUsage($ownPreset, $otherSite);

    [, $otherPreset] = linkedUsageCreateLinkedPreset($otherSite, 'Other shared hero');
    linkedUsageAddUsage($otherPreset, $otherSite);
    linkedUsageAddUsage($otherPreset, $otherSite);

    return [$ownSite, $layout, $otherPreset];
}

/** @return array{Layout, LayoutPreset} */
function linkedUsageCreateLinkedPreset(Site $site, string $name): array
{
    $layout = Layout::factory()->site($site)->create([
        'containers' => ['main' => ['meta' => ['area' => 'main'], 'widgets' => []]],
    ]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'site' => $site])
        ->call('saveLinkedLayoutPreset', ['main'], $name)
        ->call('saveLayout');

    return [$layout->refresh(), LayoutPreset::query()->where('name', $name)->firstOrFail()];
}

function linkedUsageAddUsage(LayoutPreset $preset, Site $site): void
{
    $presetItemId = data_get($preset->snapshot, 'items.0.id');

    if (! is_string($presetItemId)) {
        throw new RuntimeException('Expected the linked preset to have an item.');
    }

    LayoutPresetUsage::query()->create([
        'preset_id' => $preset->getKey(),
        'preset_item_id' => $presetItemId,
        'layout_id' => Layout::factory()->site($site)->create()->getKey(),
        'container_key' => 'main',
    ]);
}

function linkedUsageLayoutOf(LayoutPreset $preset): Layout
{
    $usage = LayoutPresetUsage::query()->where('preset_id', $preset->getKey())->orderBy('id')->firstOrFail();

    return Layout::query()->findOrFail($usage->layout_id);
}

/** The confirmation the editor reads before updating a linked container everywhere. */
function linkedUsageConfirmation(Testable $builder): string
{
    $builder->mountAction('editLinkedContainer', ['containerKey' => 'main'])
        ->assertActionMounted('editLinkedContainer');

    $editor = capell_test_instance($builder->instance(), LayoutBuilder::class);

    $description = $editor->getMountedAction()?->getModalDescription();

    if (! is_string($description)) {
        throw new RuntimeException('Expected the mounted action to describe the change.');
    }

    return $description;
}

/** The count a browser gets back by calling the component's public method directly. */
function linkedUsageCountCall(Testable $builder): mixed
{
    $builder->call('linkedPresetUsageCount', 'main');

    return $builder->effects['returns'][0] ?? null;
}

function linkedUsageActAsSiteEditor(Site $site): void
{
    config(['permission.teams' => true]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;
    $registrar->setPermissionsTeamId($site);

    $role = Role::findOrCreate('linked-usage-site-editor', 'web');
    foreach (['View:Layout', 'Update:Layout'] as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $editor = User::factory()->create();
    $editor->assignRoleForSite($site, $role->name);

    $registrar->forgetCachedPermissions();

    expect($editor->isGlobalAdmin())->toBeFalse()
        ->and($editor->getAssignedSiteIds()->all())->toBe([$site->getKey()]);

    test()->actingAs($editor);
}
