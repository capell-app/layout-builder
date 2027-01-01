<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasDraftStore;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasRenderScope;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\Response;

use function Pest\Laravel\get;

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

/** @return array{0: Page, 1: Layout} */
function canvasFramePage(): array
{
    $theme = Theme::factory()->create();
    $site = Site::factory()->create(['theme_id' => $theme->getKey()]);
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => []]]]);
    $page = Page::factory()->create(['site_id' => $site->getKey(), 'layout_id' => $layout->getKey()]);

    return [$page, $layout];
}

function canvasFrameUrlFor(Page $page, int|string $userId): string
{
    $drafts = resolve(LayoutCanvasDraftStore::class);
    $token = $drafts->newToken();
    $drafts->put($token, $userId, $page->id, (int) $page->layout_id, [
        'main' => ['widgets' => []],
        'unsaved' => ['widgets' => [['widget_key' => 'kept-in-place', 'occurrence' => 1, 'meta' => ['hidden' => true]]], 'meta' => ['hidden' => true]],
    ], []);

    return route('capell-layout-builder.canvas', ['token' => $token]);
}

/** @return ArrayObject<string, mixed> what the theme renderer was asked to render */
function fakeCanvasRenderer(): ArrayObject
{
    /** @var ArrayObject<string, mixed> $seen */
    $seen = new ArrayObject;
    app()->instance(ThemePreviewRendererInterface::class, new readonly class($seen) implements ThemePreviewRendererInterface
    {
        /** @param ArrayObject<string, mixed> $seen */
        public function __construct(private ArrayObject $seen) {}

        public function render(Theme $theme, Site $site, Page $page, ?Language $language = null, ?SiteDomain $siteDomain = null): Response
        {
            $this->seen['sections'] = array_keys($page->layout->containers ?? []);
            $this->seen['widgets'] = data_get($page->layout, 'containers.unsaved.widgets');
            $this->seen['theme'] = $theme->getKey();
            $this->seen['scopeWasActive'] = resolve(LayoutCanvasRenderScope::class)->isActive();

            return new Response('themed page');
        }
    });

    return $seen;
}

it('renders the unsaved layout through the theme for the editor who holds it, uncacheable and frameable only by the admin', function (): void {
    $this->actingAsAdmin();
    [$page, $layout] = canvasFramePage();
    $renderer = fakeCanvasRenderer();

    $response = get(canvasFrameUrlFor($page, auth()->id() ?? 0))
        ->assertOk()
        ->assertSee('themed page')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($renderer['sections'])->toBe(['main', 'unsaved'])
        // The theme draws a hidden widget too, or it could not be shown again and those after it would have another place.
        ->and($renderer['widgets'])->toBe([['widget_key' => 'kept-in-place', 'occurrence' => 1, 'meta' => []]])
        ->and($renderer['scopeWasActive'])->toBeTrue()
        ->and(resolve(LayoutCanvasRenderScope::class)->isActive())->toBeFalse()
        ->and(array_keys($layout->refresh()->containers ?? []))->toBe(['main']);
});

it('draws the page in the theme its visitors see', function (bool $layoutHasItsOwn): void {
    // Bug caught: a layout with its own theme was drawn in the theme of the site, without the stylesheet of its own.
    $this->actingAsAdmin();
    [$page, $layout] = canvasFramePage();
    $renderer = fakeCanvasRenderer();
    $expected = $page->site()->firstOrFail()->theme_id;

    if ($layoutHasItsOwn) {
        $expected = Theme::factory()->create()->getKey();
        $layout->forceFill(['theme_id' => $expected])->save();
    }

    get(canvasFrameUrlFor($page, auth()->id() ?? 0))->assertOk();

    expect($renderer['theme'])->toBe($expected);
})->with(['theme of the site' => [false], 'theme of the layout' => [true]]);

it('refuses a token that belongs to another user', function (): void {
    $this->actingAsAdmin();
    [$page] = canvasFramePage();
    $renderer = fakeCanvasRenderer();

    get(canvasFrameUrlFor($page, 'someone-else'))->assertForbidden();

    expect($renderer->count())->toBe(0);
});

it('has nothing to show for an unknown or expired token', function (): void {
    $this->actingAsAdmin();
    fakeCanvasRenderer();
    [$page] = canvasFramePage();
    $url = canvasFrameUrlFor($page, auth()->id() ?? 0);

    $this->travel(3)->hours();

    get($url)->assertNotFound();
});

it('sends a guest to sign in', function (): void {
    [$page] = canvasFramePage();
    $renderer = fakeCanvasRenderer();

    get(canvasFrameUrlFor($page, 1))->assertRedirect();

    expect($renderer->count())->toBe(0);
});

it('refuses someone who may view the page but not edit it', function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    [$page] = canvasFramePage();
    $renderer = fakeCanvasRenderer();

    $config = Utils::getConfig()->permissions;
    $permissions = array_map(
        static fn (string $affix): string => FilamentShield::defaultPermissionKeyBuilder(affix: $affix, separator: $config->separator, subject: 'Page', case: $config->case),
        ['viewAny', 'view'],
    );
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $role = Role::findOrCreate('canvas-frame-viewer');
    $role->syncPermissions($permissions);

    /** @var User $viewer */
    $viewer = $this->createUser();
    $viewer->assignRoleForSite(Site::query()->findOrFail($page->site_id), $role->name);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($page->site_id);
    $this->actingAs($viewer);

    get(canvasFrameUrlFor($page, $viewer->id))->assertForbidden();

    expect($renderer->count())->toBe(0);
});
