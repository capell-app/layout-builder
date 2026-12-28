<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\ListWidgets;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasDraftStore;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Capell\LayoutBuilder\Support\PublishRightsMemo;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm as ItemForm;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\withSession;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class, TestingFrontend::class);

const WORKS_WITH_WIDGETS = [['create', 'Layout'], ['update', 'Layout'], ['view_any', 'Widget'], ['view', 'Widget'], ['update', 'Widget'], ['delete', 'Widget'], ['restore', 'Widget'], ['force_delete', 'Widget']];

beforeEach(function (): void {
    ItemForm::useSitePermissions();
    Permission::findOrCreate(CapellPermission::PublishPage->name());
});

afterEach(fn () => ItemForm::forgetSitePermissions());

/**
 * A layout with this many widgets, used by a published page and by a draft.
 *
 * @return array{layout: Layout, live: Page, draft: Page, widgets: list<Widget>}
 */
function layoutWithWidgets(Site $site, Language $language, int $count): array
{
    $widgets = array_map(static function (int $number) use ($language): Widget {
        $widget = Widget::factory()->create(['key' => 'widget-' . $number, 'name' => 'Widget ' . $number]);
        Translation::factory()->translatable($widget)->create(['title' => 'Widget ' . $number, 'language_id' => $language->getKey()]);

        return $widget;
    }, range(1, $count));
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => array_map(static fn (Widget $widget): array => ['widget_key' => $widget->key, 'occurrence' => 1], $widgets)]]]);
    $page = static fn (string $slug, mixed $from): Page => Page::factory()->site($site)->layout($layout)->withTranslations([$language], data: ['title' => $slug], slug: $slug)->create(['visible_from' => $from, 'visible_until' => null]);

    return ['layout' => $layout->refresh(), 'live' => $page('live', now()->subDay()), 'draft' => $page('draft', PublishSentinel::draftValue()), 'widgets' => $widgets];
}

/** Somebody with the role on three sites. */
function onThreeSites(Site $site, RoleTemplate $role): User
{
    $person = PersonOnSite::signIn(test()->createUser(), $site, $role, WORKS_WITH_WIDGETS);

    foreach (Site::factory()->count(2)->create() as $another) {
        $person->assignRoleForSite($another, PersonOnSite::roleName($role));
    }

    // The admin opens for people with this role.
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId(null);
    $person->assignRoleForSite($site, Role::findOrCreate(Utils::getPanelUserRoleName())->name);
    $registrar->setPermissionsTeamId($site->id);

    return $person;
}

/**
 * How often the rule asks the database which roles and rights somebody has, in a request that starts now. What the screens
 * and their policies ask for themselves is not counted.
 */
function rightsAskedFor(Closure $request): int
{
    app()->forgetInstance(PublishRightsMemo::class);
    $asked = 0;
    DB::listen(static function ($query) use (&$asked): void {
        if (preg_match('/model_has_roles|model_has_permissions|role_has_permissions/', $query->sql) === 1
            && in_array(LayoutReviewGuard::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
            $asked++;
        }
    });

    $request();

    return $asked;
}

it('asks who may publish as often for 20 widgets as for 2', function (RoleTemplate $role, string $screen): void {
    $counts = [];

    foreach ([2, 20] as $count) {
        // Two visits: what is set up for the second is not a change made during the first.
        app()->instance('request', Request::create('/'));
        DB::beginTransaction();
        $language = Language::factory()->english()->create();
        $site = Site::factory()->language($language)->withTranslations([$language], siteDomainData: ['domain' => 'localhost', 'path' => null])->create(['theme_id' => Theme::factory()->create()->getKey()]);
        SiteDomain::query()->whereBelongsTo($site)->update(['default' => true]);
        ['layout' => $layout, 'draft' => $draft, 'widgets' => $widgets] = layoutWithWidgets($site, $language, $count);
        $person = onThreeSites($site, $role);

        $counts[$count] = rightsAskedFor(match ($screen) {
            'the Widgets list' => static fn () => Livewire::test(ListWidgets::class)->set('tableRecordsPerPage', 50)->assertCanSeeTableRecords($widgets),
            'the builder', 'the full-screen editor' => static fn () => Livewire::test(LayoutBuilder::class, ['layoutId' => $layout->getKey(), 'siteId' => $site->getKey(), 'pageId' => $draft->getKey(), 'pageClass' => Page::class, 'fullScreen' => $screen === 'the full-screen editor'])->assertOk(),
            default => static function () use ($layout, $draft, $person, $site, $widgets): void {
                $drafts = resolve(LayoutCanvasDraftStore::class);
                $token = $drafts->newToken();
                $drafts->put($token, $person->id, $draft->id, $layout->id, $layout->containers ?? [], []);
                $drafts->putTyped($token, ['widget' => ['id' => $widgets[0]->id, 'attributes' => [], 'words' => []]], []);
                // The site chosen at the top of the admin.
                withSession(['capell.current_site_id' => $site->getKey()])->get(route('capell-layout-builder.canvas', ['token' => $token]))->assertOk();
            },
        });
        auth()->logout();
        DB::rollBack();
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    expect($counts[20])->toBe($counts[2]);
    // What is changed in the full-screen editor goes in the page's draft: Publish asks, the screen itself does not.
    $screen === 'the full-screen editor' ? expect($counts[2])->toBe(0) : expect($counts[2])->toBeGreaterThan(0);
})->with(['editor' => [RoleTemplate::Editor], 'author' => [RoleTemplate::Author]])->with(['the Widgets list', 'the builder', 'the full-screen editor', 'the canvas']);

it('keeps the answer for one request, and starts the next request or job without one', function (): void {
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->create();
    ['layout' => $layout] = layoutWithWidgets($site, $language, 1);
    $person = PersonOnSite::signIn(test()->createUser(), $site, RoleTemplate::Author, WORKS_WITH_WIDGETS);
    expect(LayoutReviewGuard::requiresReview($person, $layout))->toBeTrue();

    Role::findByName(PersonOnSite::roleName(RoleTemplate::Author))->givePermissionTo(CapellPermission::PublishPage->name());
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    $person = User::query()->findOrFail($person->id);
    expect(LayoutReviewGuard::requiresReview($person, $layout))->toBeTrue();

    // What a queue worker does before each job, and a server that keeps the application between requests.
    app()->forgetScopedInstances();
    expect(LayoutReviewGuard::requiresReview($person, $layout))->toBeFalse();
});

it('never keeps which pages are published', function (): void {
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->create();
    ['layout' => $layout, 'live' => $page] = layoutWithWidgets($site, $language, 1);
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->saveQuietly();
    $person = PersonOnSite::signIn(test()->createUser(), $site, RoleTemplate::Author, WORKS_WITH_WIDGETS);
    expect(LayoutReviewGuard::requiresReview($person, $layout))->toBeFalse();

    $page->forceFill(['visible_from' => now()->subMinute()])->saveQuietly();
    expect(LayoutReviewGuard::requiresReview($person, $layout))->toBeTrue();
});
