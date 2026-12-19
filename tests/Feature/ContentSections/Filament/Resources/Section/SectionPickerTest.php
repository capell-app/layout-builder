<?php

declare(strict_types=1);

use Capell\ContentSections\Livewire\Assets\Table\SectionAssets;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('section');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

// Catches: the picker shows each section by its title but only searches its internal name, so an editor
// who types the title they can read finds nothing (the modal's own query replaced the list's search).
test('finds a section in the picker by the title the editor reads, and still by its name', function (): void {
    $language = Language::factory()->create();
    $titled = Section::factory()->withTranslations($language, ['title' => 'Spring offer banner'])->create(['name' => 'promo-1']);
    $other = Section::factory()->withTranslations($language, ['title' => 'Footer links'])->create(['name' => 'footer-2']);

    livewire(SectionAssets::class, ['widgetIndex' => 0])
        ->searchTable('Spring offer')
        ->assertCanSeeTableRecords([$titled])
        ->assertCanNotSeeTableRecords([$other])
        ->searchTable('footer-2')
        ->assertCanSeeTableRecords([$other])
        ->assertCanNotSeeTableRecords([$titled]);
});

// Catches: the picker's own query not loading the linked page and ancestors the name column reads, which
// costs an extra query per linked section on the page (the PR first claimed no per-row queries).
test('renders the picker with the same number of queries however many linked sections it lists', function (): void {
    $makeLinkedSection = function (): void {
        $page = Page::factory()->withTranslations()->create();
        $parent = Section::factory()->create();
        Section::factory()->parent($parent)->create([
            'meta' => ['linked_pageable_id' => $page->getKey(), 'linked_pageable_type' => $page->getMorphClass()],
        ]);
    };
    $countQueries = function (): int {
        $queries = 0;
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries++;
        });

        livewire(SectionAssets::class, ['widgetIndex' => 0])->assertSuccessful();

        return $queries;
    };

    $makeLinkedSection();
    $makeLinkedSection();
    $few = $countQueries();

    foreach (range(1, 4) as $unused) {
        $makeLinkedSection();
    }
    $many = $countQueries();

    expect($many)->toBe($few);
});

// Catches: the picker listing sections of sites the editor is not assigned to, because its own query replaced the
// site scope the other section pickers apply (SectionSelectionTable), so they could pick another site's section.
test('lists only the sections of the editor\'s own sites and global sections in the picker', function (): void {
    foreach (['ViewAny:Section', 'View:Section'] as $permission) {
        Permission::findOrCreate($permission);
    }

    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $ownSite = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $role = Role::findOrCreate('section-picker-editor', 'web');
    $role->givePermissionTo(['ViewAny:Section', 'View:Section']);
    $editor = User::factory()->create();
    $editor->assignRoleForSite($ownSite, 'section-picker-editor');
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($ownSite);

    $own = Section::factory()->site($ownSite)->create(['name' => 'own-site-section']);
    $global = Section::factory()->create(['name' => 'global-section', 'site_id' => null]);
    $other = Section::factory()->site($otherSite)->create(['name' => 'other-site-section']);

    test()->actingAs($editor);

    expect($editor->isGlobalAdmin())->toBeFalse()
        ->and($editor->getAssignedSiteIds()->all())->toBe([$ownSite->getKey()]);

    livewire(SectionAssets::class, ['widgetIndex' => 0])
        ->assertCanSeeTableRecords([$own, $global])
        ->assertCanNotSeeTableRecords([$other]);
});

test('still lists every site\'s sections in the picker for a global administrator', function (): void {
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();
    $a = Section::factory()->site($siteA)->create();
    $b = Section::factory()->site($siteB)->create();

    livewire(SectionAssets::class, ['widgetIndex' => 0])->assertCanSeeTableRecords([$a, $b]);
});
