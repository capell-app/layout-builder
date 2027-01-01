<?php

declare(strict_types=1);

use Capell\ContentSections\Enums\AssetEnum;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Filament\Resources\Sections\RelationManagers\SectionAssetsRelationManager;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\CreateAction;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Columns\TextColumn;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('can list section assets', function (): void {
    $section = Section::factory()
        ->has(AssetAttachment::factory(['related_type' => AssetEnum::Section->value])->count(5), 'assets')
        ->create();

    $resource = $section->assets->first()->load('asset');

    livewire(SectionAssetsRelationManager::class, [
        'ownerRecord' => $section,
        'pageClass' => EditSection::class,
    ])
        ->assertSuccessful()
        ->assertCountTableRecords(5)
        ->assertCanSeeTableRecords($section->assets)
        ->assertTableColumnStateSet('asset.name', state: $resource->asset->name, record: $resource);
});

it('names the number of an asset in the language of the admin', function (): void {
    app()->setLocale('de');

    livewire(SectionAssetsRelationManager::class, ['ownerRecord' => Section::factory()->create(), 'pageClass' => EditSection::class])
        ->assertTableColumnExists('asset_id', fn (TextColumn $column): bool => $column->getLabel() === __('capell-layout-builder::table.id', locale: 'de'));
});

it('can search section assets by name', function (): void {
    $section = Section::factory()
        ->has(
            AssetAttachment::factory(['related_type' => AssetEnum::Section->value])
                ->asset(
                    Capell\Core\Enums\AssetEnum::Page,
                    ['name' => 'First'],
                ),
            'assets',
        )
        ->has(
            AssetAttachment::factory([
                'related_type' => AssetEnum::Section->value,
                'asset_type' => AssetEnum::Section->value,
                'asset_id' => Section::factory(['name' => 'Second']),
            ]),
            'assets',
        )
        ->has(
            AssetAttachment::factory(['related_type' => AssetEnum::Section->value])
                ->asset(
                    Capell\Core\Enums\AssetEnum::Page,
                    ['name' => 'Third'],
                ),
            'assets',
        )
        ->has(
            AssetAttachment::factory([
                'related_type' => AssetEnum::Section->value,
                'asset_type' => AssetEnum::Section->value,
                'asset_id' => Section::factory(['name' => 'Fourth']),
            ]),
            'assets',
        )
        ->create();

    $resource = $section->assets->first()->load('asset');

    livewire(SectionAssetsRelationManager::class, [
        'ownerRecord' => $section,
        'pageClass' => EditSection::class,
    ])
        ->assertSuccessful()
        ->assertCountTableRecords(4)
        ->searchTable($resource->asset->name)
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$resource]);
});

it('returns no results when search matches nothing', function (): void {
    $section = Section::factory()
        ->has(AssetAttachment::factory(['related_type' => AssetEnum::Section->value])->count(3), 'assets')
        ->create();

    livewire(SectionAssetsRelationManager::class, [
        'ownerRecord' => $section,
        'pageClass' => EditSection::class,
    ])
        ->assertSuccessful()
        ->assertCountTableRecords(3)
        ->searchTable('zzz-no-match')
        ->assertCountTableRecords(0);
});

it('can filter section assets by asset type', function (): void {
    $section = Section::factory()
        ->has(
            AssetAttachment::factory(['related_type' => AssetEnum::Section->value])
                ->asset(Capell\Core\Enums\AssetEnum::Page),
            'assets',
        )
        ->has(
            AssetAttachment::factory([
                'related_type' => AssetEnum::Section->value,
                'asset_type' => AssetEnum::Section->value,
                'asset_id' => Section::factory(),
            ]),
            'assets',
        )
        ->create();

    $pageAsset = $section->assets->firstWhere('asset_type', 'page');
    $sectionAsset = $section->assets->firstWhere('asset_type', AssetEnum::Section->value);

    livewire(SectionAssetsRelationManager::class, [
        'ownerRecord' => $section,
        'pageClass' => EditSection::class,
    ])
        ->assertSuccessful()
        ->assertCountTableRecords(2)
        ->filterTable('asset_type', 'page')
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$pageAsset])
        ->assertCanNotSeeTableRecords([$sectionAsset]);
});

it('can bulk delete section assets', function (): void {
    $section = Section::factory()
        ->has(AssetAttachment::factory(['related_type' => AssetEnum::Section->value])->count(3), 'assets')
        ->create();

    $assets = $section->assets;

    livewire(SectionAssetsRelationManager::class, [
        'ownerRecord' => $section,
        'pageClass' => EditSection::class,
    ])
        ->assertSuccessful()
        ->assertCountTableRecords(3)
        ->selectTableRecords($assets->pluck('id')->toArray())
        ->callAction(TestAction::make('delete')->table()->bulk())
        ->assertHasNoFormErrors()
        ->assertCountTableRecords(0);

    foreach ($assets as $asset) {
        assertDatabaseMissing(AssetAttachment::class, ['id' => $asset->id]);
    }
});

test('can create an asset for a section', function (string $assetType): void {
    $section = Section::factory()->create();

    $action = TestAction::make(CreateAction::class)->table();

    $asset = match ($assetType) {
        'section' => Section::factory()->create(),
        'page' => Page::factory()->create(),
        default => throw new InvalidArgumentException('Unsupported asset type.'),
    };

    livewire(SectionAssetsRelationManager::class, [
        'ownerRecord' => $section,
        'pageClass' => EditSection::class,
    ])
        ->assertSuccessful()
        ->assertCountTableRecords(0)
        ->assertActionExists($action)
        ->mountAction($action)
        ->fillForm([
            'asset_type' => $asset->getMorphClass(),
            'asset_id' => [$asset->getKey()],
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertCountTableRecords(1);

    assertDatabaseHas(AssetAttachment::class, [
        'related_type' => $section->getMorphClass(),
        'related_id' => $section->id,
        'asset_type' => $assetType,
    ]);
})
    ->with(['page', 'section']);

it('adds items from the sites of the person to a section', function (): void {
    $site = Site::factory()->create();
    $section = Section::factory()->create(['site_id' => $site->getKey()]);
    $own = Page::factory()->site($site)->create();
    $elsewhere = Page::factory()->create();
    $role = Role::findOrCreate('site-editor');
    $permissions = ['ViewAny:Section', 'View:Section', 'Update:Section', 'ViewAny:Page', 'View:Page'];
    array_walk($permissions, static fn (string $name): Spatie\Permission\Contracts\Permission => Permission::findOrCreate($name));
    $role->givePermissionTo($permissions);
    $person = test()->createUser();
    assert($person instanceof User);
    $person->assignRoleForSite($site, $role->name);
    test()->actingAs($person);
    $add = static fn (Page $page) => livewire(SectionAssetsRelationManager::class, ['ownerRecord' => $section, 'pageClass' => EditSection::class])
        ->mountAction(TestAction::make(CreateAction::class)->table())
        ->fillForm(['asset_type' => $page->getMorphClass(), 'asset_id' => [$page->getKey()]])
        ->callMountedAction();

    $add($elsewhere)->assertHasErrors();
    assertDatabaseMissing(AssetAttachment::class, ['related_id' => $section->getKey(), 'asset_id' => $elsewhere->getKey()]);

    $add($own)->assertHasNoFormErrors();
    assertDatabaseHas(AssetAttachment::class, ['related_id' => $section->getKey(), 'asset_id' => $own->getKey()]);
});
