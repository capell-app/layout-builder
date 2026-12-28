<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\Pages\ResolveContentLockHolderNameAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Contracts\Pages\PageEditorProvider;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\PageOpeningChoice;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\Pages\PageOpeningPreference;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Support\Admin\VisualEditorPageEditorProvider;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Laravel\get;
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

function visualEditorPermission(string $affix): string
{
    $permissions = Utils::getConfig()->permissions;

    return FilamentShield::defaultPermissionKeyBuilder(affix: $affix, separator: $permissions->separator, subject: 'Page', case: $permissions->case);
}

/** @return array{0: Page, 1: Layout} */
function visualEditorPageWithLayout(string $pageName = 'Spring workshop', string $layoutName = 'Workshop layout'): array
{
    $site = Site::factory()->create();
    $layout = Layout::factory()->site($site)->create([
        'name' => $layoutName,
        'containers' => ['main' => ['widgets' => []]],
    ]);
    $page = Page::factory()->create([
        'site_id' => $site->getKey(),
        'layout_id' => $layout->getKey(),
        'name' => $pageName,
    ]);

    return [$page, $layout];
}

function visualEditorPageEditorProvider(): PageEditorProvider
{
    $provider = collect(app()->tagged(PageEditorProvider::TAG))
        ->first(fn (object $provider): bool => $provider instanceof VisualEditorPageEditorProvider);
    throw_unless($provider instanceof PageEditorProvider, RuntimeException::class, 'The visual editor is not registered as a page editor.');

    return $provider;
}

it('offers the visual editor as the page editor for a page whose layout it can edit', function (): void {
    $this->actingAsAdmin();
    [$page] = visualEditorPageWithLayout();

    expect(visualEditorPageEditorProvider()->urlFor($page))->toBe(VisualEditorPage::getUrl(['record' => $page]));
});

it('leaves a page to its form editor when its layout has switched the builder off', function (): void {
    $this->actingAsAdmin();
    [$page, $layout] = visualEditorPageWithLayout();
    $layout->forceFill(['admin' => ['disable_layout_builder' => true]])->saveQuietly();

    expect(visualEditorPageEditorProvider()->urlFor($page->refresh()))->toBeNull();
});

it('counts a page as edited only once a person has saved its layout', function (): void {
    $this->actingAsAdmin();
    [$page, $layout] = visualEditorPageWithLayout();
    $layout->forceFill(['updated_by' => null])->saveQuietly();

    expect(visualEditorPageEditorProvider()->editedByPerson($page->refresh()))->toBeFalse();

    $layout->forceFill(['updated_by' => auth()->id()])->saveQuietly();

    expect(visualEditorPageEditorProvider()->editedByPerson($page->refresh()))->toBeTrue();
});

it('opens the layout builder full screen, without the admin sidebar or top bar, with a way back to the page form', function (): void {
    $this->actingAsAdmin();
    [$page] = visualEditorPageWithLayout();

    $editor = livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()])->instance();
    throw_unless($editor instanceof VisualEditorPage, RuntimeException::class, 'Expected the visual editor page.');

    // No page form here: the builder saves for itself and opens as the full-screen editor.
    expect($editor->layoutBuilderParameters())->toMatchArray(['fullScreen' => true]);

    get(VisualEditorPage::getUrl(['record' => $page]))
        ->assertOk()
        ->assertSee('data-layout-builder-surface="fullscreen-editor"', escape: false)
        ->assertSee('data-layout-builder-surface="visual-editor"', escape: false)
        ->assertSee(PageResource::getUrl('edit', ['record' => $page]), escape: false)
        ->assertSeeText(__('capell-layout-builder::button.page_details'))
        ->assertSeeText('Spring workshop')
        ->assertDontSee('fi-sidebar', escape: false)
        ->assertDontSee('fi-topbar', escape: false);
});

it('says once that the layout is shared, and offers one way to give this page its own', function (): void {
    $this->actingAsAdmin();
    [$page, $layout] = visualEditorPageWithLayout();
    Page::factory()->create(['site_id' => $page->site_id, 'layout_id' => $layout->getKey()]);

    $html = livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()])->html();

    // The bar says it under the page's name; More has the answers and does not repeat it.
    expect(substr_count(strip_tags($html), 'Also changes 1 other page'))->toBe(1)
        ->and($html)->not->toContain('hared with 1 other page')
        ->and(substr_count($html, 'wire:click="mountAction(\'useLayoutOnThisPageOnly\''))->toBe(1);
});

function visualEditorPageOnAnotherSitesLayout(): Page
{
    [$page] = visualEditorPageWithLayout();
    $otherSiteLayout = Layout::factory()->site(Site::factory()->create())->create(['containers' => ['main' => ['widgets' => []]]]);
    $page->forceFill(['layout_id' => $otherSiteLayout->getKey()])->saveQuietly();

    return $page->refresh();
}

it('does not open a layout that belongs to another site, and shows one sentence and the way back instead', function (): void {
    $this->actingAsAdmin();
    $page = visualEditorPageOnAnotherSitesLayout();

    expect(VisualEditorPage::layoutFor($page))->toBeNull();

    livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeText(__('capell-layout-builder::message.visual_editor_no_layout'))
        ->assertSee(PageResource::getUrl('edit', ['record' => $page]), escape: false)
        ->assertDontSee('data-layout-builder-surface="visual-editor"', escape: false);
});

it('refuses someone who can see the page but not edit it', function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;

    [$page] = visualEditorPageWithLayout();
    $permissions = [visualEditorPermission('viewAny'), visualEditorPermission('view')];

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $role = Role::findOrCreate('visual-editor-page-viewer');
    $role->syncPermissions($permissions);

    /** @var User $viewer */
    $viewer = $this->createUser();
    $site = $page->site;
    throw_unless($site instanceof Site, RuntimeException::class, 'Expected the page to have a site.');
    $viewer->assignRoleForSite($site, $role->name);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($page->site_id);
    $this->actingAs($viewer);

    // They may see the page, so the refusal is the editor's own edit check.
    expect(Gate::forUser($viewer)->allows('view', $page))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows('update', $page))->toBeFalse()
        ->and(VisualEditorPage::canAccess(['record' => $page]))->toBeFalse();

    livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()])->assertForbidden();
});

it('offers a Visual editor link beside the layout name in the page editor', function (): void {
    $this->actingAsAdmin();
    [$page] = visualEditorPageWithLayout();

    get(PageResource::getUrl('edit', ['record' => $page]))
        ->assertOk()
        ->assertSee(VisualEditorPage::getUrl(['record' => $page]), escape: false);
});

it('lets each person choose in the menu behind the arrow to open every page in the page form, with Page details still going there', function (): void {
    $this->actingAsAdmin();
    [$page] = visualEditorPageWithLayout();
    resolve(PageOpeningPreference::class)->choose(auth()->user(), PageOpeningChoice::Editor);

    $editor = livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeHtml('data-layout-builder-action="open-pages-in-form"')
        ->assertSeeText('Always open pages in the page form');

    // Page details goes to the form, whatever was chosen.
    $screen = $editor->instance();
    assert($screen instanceof VisualEditorPage);
    expect($screen->backUrl())->toBe(PageResource::getUrl('edit', ['record' => $page]));

    $bar = livewire(LayoutBuilder::class, ['siteId' => $page->site_id, 'layoutId' => $page->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => true])
        ->callAction('openPagesInForm')
        ->assertNotified(__('capell-layout-builder::message.pages_open_in_form'))
        ->assertSeeHtml('aria-checked="true"');
    expect(resolve(PageOpeningPreference::class)->of(auth()->user()))->toBe(PageOpeningChoice::Form);

    $bar->callAction('openPagesInForm');
    expect(resolve(PageOpeningPreference::class)->of(auth()->user()))->toBeNull();
});

it('opens a page in the page form, whatever was chosen, when its layout is not one the person may use', function (): void {
    $this->actingAsAdmin();
    $page = visualEditorPageOnAnotherSitesLayout();
    resolve(PageOpeningPreference::class)->choose(auth()->user(), PageOpeningChoice::Editor);

    expect(ResolvePageEditorProviderAction::run($page)['url'])->toBe(PageResource::getUrl('edit', ['record' => $page]));
});

it('leaves the way into the visual editor out when the page has no layout it may use', function (): void {
    $this->actingAsAdmin();
    $page = visualEditorPageOnAnotherSitesLayout();

    get(PageResource::getUrl('edit', ['record' => $page]))
        ->assertOk()
        ->assertDontSee(VisualEditorPage::getUrl(['record' => $page]), escape: false);
});

/** The buttons of the bar are the builder's own. */
function visualEditorBuilder(Page $page): Testable
{
    CapellLayoutManager::clearContainerWidgets();
    app()->forgetScopedInstances();

    return livewire(LayoutBuilder::class, ['siteId' => $page->site_id, 'layoutId' => $page->refresh()->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => true]);
}

it('publishes a draft page from the top bar, and takes a live page down again', function (): void {
    // Bug caught: the editor's Publish button reports success but leaves the page a draft, or offers Unpublish on a draft.
    $this->actingAsAdmin();
    [$page] = visualEditorPageWithLayout();
    $page->forceFill(['visible_from' => PublishSentinel::draftValue(), 'visible_until' => null])->saveQuietly();

    $editor = visualEditorBuilder($page)->assertActionVisible('publishPage')->assertActionHidden('unpublishPage')->callAction('publishPage');
    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);

    $editor->assertActionHidden('publishPage')->assertActionVisible('savePage')->callAction('unpublishPage');
    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);
});

it('quotes the advice setup wrote before a page that still shows it goes live', function (string $action): void {
    // Bug caught: Publish in the editor puts "Give the best way to reach you first" in front of visitors without a word.
    $this->actingAsAdmin();
    [$page] = visualEditorPageWithLayout();
    $page->forceFill(['visible_from' => PublishSentinel::draftValue(), 'visible_until' => null])->saveQuietly();
    $advice = '<p>Give the best way to reach you first, whether that is a phone number or a form.</p>';
    Translation::factory()->translatable($page)->createOne(['content' => $advice]);
    $site = Site::query()->findOrFail($page->site_id);
    $site->forceFill(['meta' => [...$site->meta ?? [], 'guided_setup' => [
        'page_uuids' => [$page->uuid],
        'spec' => ['pages' => [['slug' => 'contact', 'sections' => [['content' => $advice]]]]],
    ]]])->save();

    visualEditorBuilder($page)
        ->callAction($action, $action === 'schedulePage' ? ['goes_live_on' => now()->addWeek()->toDateTimeString()] : [])
        ->assertActionMounted('answerSaveQuestion')
        ->assertMountedActionModalSee('Give the best way to reach you first');
    expect($page->refresh()->isDraftSentinel())->toBeTrue();
})->with(['Publish' => 'publishPage', 'Schedule' => 'schedulePage']);

it('offers no publish actions to someone who may edit the page but not publish it', function (): void {
    // Bug caught: page edit access alone puts a draft in front of visitors from the editor.
    [$page] = visualEditorPageWithLayout();
    $page->forceFill(['visible_from' => PublishSentinel::draftValue(), 'visible_until' => null])->saveQuietly();

    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    $permissions = array_map(visualEditorPermission(...), ['view', 'update']);
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $role = Role::findOrCreate('visual-editor-without-publish');
    $role->syncPermissions($permissions);

    $editor = test()->createUser();
    throw_unless($editor instanceof User, RuntimeException::class, 'Expected the fixture user.');
    $editor->assignRoleForSite(Site::query()->findOrFail($page->site_id), $role->name);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($page->site_id);
    $this->actingAs($editor);

    visualEditorBuilder($page)
        ->assertActionHidden('publishPage')
        ->assertActionHidden('schedulePage')
        ->assertActionHidden('unpublishPage');

    expect($page->refresh()->isDraftSentinel())->toBeTrue();
});

it('offers Send for review instead of Publish to someone whose changes go to review', function (): void {
    // Bug caught: an editor whose changes must be reviewed gets a Publish button that puts them live unreviewed.
    $this->actingAsAdmin();
    [$page] = visualEditorPageWithLayout();
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stageForReview(): bool
        {
            return true;
        }
    });

    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    $permissions = array_map(visualEditorPermission(...), ['view', 'update']);
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $role = Role::findOrCreate('visual-editor-review-only');
    $role->syncPermissions($permissions);

    $editor = test()->createUser();
    throw_unless($editor instanceof User, RuntimeException::class, 'Expected the fixture user.');
    $editor->assignRoleForSite(Site::query()->findOrFail($page->site_id), $role->name);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($page->site_id);
    $page->forceFill(['visible_from' => now()->subDay(), 'visible_until' => null])->saveQuietly();
    $this->actingAs($editor);

    $html = visualEditorBuilder($page)
        ->assertSee(__('capell-admin::button.send_for_review'))
        ->assertDontSee("mountAction('unpublishPage'", escape: false)
        ->html();

    // Bug caught: beside the button stood an arrow that held the same link a second time.
    expect(substr_count($html, "wire:click=\"mountAction('sendPageForReview'"))->toBe(1);

    // Bug caught: without a package that takes reviews, the button led to a page form that cannot send anything.
    app()->forgetInstance(PageReviewGuard::HANDLER);
    visualEditorBuilder($page)
        ->assertDontSee(__('capell-admin::button.send_for_review'))
        ->assertActionHidden('publishPage');
});

it('names who is editing the page in the question before it is published, scheduled or taken down', function (string $action, bool $live): void {
    // Bug caught: the bar's own buttons work while somebody else has the page open, and nothing said so before the page changed for visitors.
    $this->actingAsAdmin();
    [$held] = visualEditorPageWithLayout();
    [$free] = visualEditorPageWithLayout('Summer workshop', 'Summer layout');

    $visibleFrom = $live ? now()->subDay() : PublishSentinel::draftValue();
    $held->forceFill(['visible_from' => $visibleFrom, 'visible_until' => null])->saveQuietly();
    $free->forceFill(['visible_from' => $visibleFrom, 'visible_until' => null])->saveQuietly();

    $colleague = test()->createUser();
    throw_unless($colleague instanceof User, RuntimeException::class, 'Expected the fixture user.');
    $warning = __('capell-layout-builder::message.publication_while_held', ['name' => ResolveContentLockHolderNameAction::run($colleague)]);
    AcquireContentLockAction::run($held, $colleague);

    $press = static fn (Page $page): Testable => match ($action) {
        'unpublishPage' => visualEditorBuilder($page)->mountAction($action),
        'schedulePage' => visualEditorBuilder($page)->callAction($action, ['goes_live_on' => now()->addWeek()->toDateTimeString()]),
        default => visualEditorBuilder($page)->callAction($action),
    };

    $press($held)->assertMountedActionModalSee($warning);
    expect(PageDraft::query()->count())->toBe(0);

    $action === 'unpublishPage'
        ? $press($free)->assertMountedActionModalDontSee($warning)
        : $press($free)->assertActionNotMounted('answerSaveQuestion');
})->with([
    'publish' => ['publishPage', false],
    'schedule' => ['schedulePage', false],
    'unpublish' => ['unpublishPage', true],
]);
