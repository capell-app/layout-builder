<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/** Signs in somebody who may edit the pages and layouts of this site, and not the site itself. */
function signInPageEditorOf(Site $site): void
{
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $config = Utils::getConfig()->permissions;
    $role = Role::findOrCreate('page-editor-without-site-right');

    foreach (['Page', 'Layout'] as $subject) {
        foreach (['viewAny', 'view', 'update'] as $affix) {
            $permission = FilamentShield::defaultPermissionKeyBuilder(affix: $affix, separator: $config->separator, subject: $subject, case: $config->case);
            $role->givePermissionTo(Permission::findOrCreate($permission));
        }
    }

    $editor = test()->createUser();
    throw_unless($editor instanceof User, RuntimeException::class, 'Expected the fixture user.');
    $editor->assignRoleForSite($site, $role->name);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);

    test()->actingAs($editor);
}

/** The visual editor of this page, as its own screen mounts it. */
function editorOfPage(Page $page): Testable
{
    app()->forgetScopedInstances();

    return livewire(LayoutBuilder::class, ['siteId' => $page->site_id, 'layoutId' => $page->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => true]);
}

it('asks for the page while the domain is switched off, and says that the site has no address once there is no domain', function (bool $mayEditSite): void {
    // Bug caught: the frame asked for a page that cannot be drawn without a domain, and showed a server error.
    $site = Site::factory()->withTranslations()->createOne();
    $layout = Layout::factory()->site($site)->createOne(['containers' => ['main' => ['widgets' => []]]]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations()->createOne();
    $domain = SiteDomain::query()->whereBelongsTo($site)->sole();
    $domain->update(['status' => false]);
    $mayEditSite ? test()->actingAsAdmin() : signInPageEditorOf($site);
    $siteScreen = e(SiteResource::getUrl('edit', ['record' => $site])) . '?relation=';

    // A site that is being prepared keeps the picture of its pages.
    editorOfPage($page)->assertOk()
        ->assertSeeHtml('x-ref="canvasFramePayload"')
        ->assertDontSeeHtml('data-layout-builder-surface="no-site-address"');

    $domain->forceDelete();

    $editor = editorOfPage($page->refresh())->assertOk()
        ->assertSet('canvasDraftToken', '')
        ->assertSeeHtml('data-layout-builder-surface="no-site-address"')
        ->assertSeeText($mayEditSite ? 'This site has no address yet. Add one to see the page here.' : 'This site has no address yet. Ask an administrator to add one.')
        ->assertDontSeeHtml('<iframe')
        ->assertDontSeeHtml('x-ref="canvasFramePayload"');
    $mayEditSite ? $editor->assertSeeHtml($siteScreen) : $editor->assertDontSeeHtml($siteScreen);
})->with(['who may edit the site' => [true], 'who may only edit pages' => [false]]);
