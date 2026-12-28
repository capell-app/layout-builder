<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\LayoutPreviews\LayoutPreviewMetaKey;
use Capell\LayoutBuilder\Tests\Support\PutsEditorDraftLive;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Capell\Tests\Support\TypedWords;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class, TestingFrontend::class);

const PAGE_ONLY_ACTION = 'useLayoutOnThisPageOnly';

beforeEach(function (): void {
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/**
 * Two published pages that share one layout: the page's content in the first section and again in the second.
 *
 * @return array{site: Site, layout: Layout, page: Page, other: Page}
 */
function sharedLayoutFixture(): array
{
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations(
        [$language],
        siteDomainData: ['domain' => 'localhost', 'path' => null],
    )->create();
    resolve(WidgetCreator::class)->pageContentWidget();
    $layout = resolve(LayoutCreator::class)->create(LayoutEnum::Default);
    $layout->forceFill(['name' => 'Workshop layout', 'site_id' => $site->getKey(), 'default' => false, 'containers' => [
        'main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]]],
        'aside' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 2]]],
    ]])->save();
    $make = static fn (string $title, string $slug): Page => Page::factory()->site($site)->layout($layout)->withTranslations(
        [$language],
        data: ['title' => $title, 'content' => '<p>Words of ' . $title . '</p>'],
        slug: $slug,
    )->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    return ['site' => $site, 'layout' => $layout->refresh(), 'page' => $make('First page', 'first'), 'other' => $make('Second page', 'second')];
}

function pageOnlyEditor(Page $page): Testable
{
    $page = $page->fresh();
    throw_unless($page instanceof Page, RuntimeException::class, 'The page is gone.');

    return Livewire::test(LayoutBuilder::class, [
        'siteId' => $page->site_id,
        'layoutId' => $page->layout_id,
        'pageId' => $page->getKey(),
        'pageClass' => Page::class,
        'fullScreen' => true,
    ]);
}

/** The page form, as it is when the editor opens it: it keeps what it was filled with until it is loaded again. */
function pageOnlyForm(Page $page): Testable
{
    return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
}

/** @return array<array-key, mixed> */
function pageOnlyDraft(Page $page): array
{
    return TypedWords::of($page)->payload ?? [];
}

/**
 * The split saved the page after the form was opened, so the form is refused with what was typed in it kept. Restore
 * puts it back once the page is loaded again.
 */
function keepWordsOfOlderPageForm(Testable $form, Page $page): Testable
{
    $live = $page->refresh()->only(['name', 'layout_id']);
    $form->call('save');
    $form->assertNotified(__('capell-admin::message.newer_save_blocked_own', ['time' => $form->get('newerOwnSaveAt')]));
    expect($page->refresh()->only(['name', 'layout_id']))->toBe($live);

    return TypedWords::restore(pageOnlyForm($page));
}

/** What a visitor gets, without the parts that differ between any two requests. */
function publicPageBody(Page $page): string
{
    $url = PageUrl::query()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->firstOrFail();
    $html = (string) get($url->fullUrl() . '?without_html_cache=1')->assertOk()->getContent();
    preg_match('/<body\b.*<\/body>/s', $html, $body);

    return (string) preg_replace(['/\bnonce="[^"]*"/', '/name="_token" value="[^"]*"/', '/<script\b.*?<\/script>/s'], '', $body[0] ?? '');
}

/** The same, without the two things that name the layout itself: the body's layout class and each widget's anchor. */
function publicPageContent(Page $page): string
{
    return (string) preg_replace(['/\blayout-widget-[0-9a-f]{32}\b/', '/(site-app-body) layout-[\w-]+/'], ['layout-widget', '$1'], publicPageBody($page));
}

/** @return list<string> */
function widgetKeysBySection(Layout $layout): array
{
    $sections = [];

    foreach ($layout->containers ?? [] as $key => $container) {
        $widgets = is_array($container) && is_array($container['widgets'] ?? null) ? $container['widgets'] : [];
        $sections[] = $key . ':' . implode(',', array_column($widgets, 'widget_key'));
    }

    return $sections;
}

/** @param  list<string>  $abilities  "ability Subject" pairs */
function actAsPageOnlyEditor(Site $site, array $abilities): void
{
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    $permissions = Utils::getConfig()->permissions;
    $names = array_map(static function (string $pair) use ($permissions): string {
        [$ability, $subject] = explode(' ', $pair);

        return FilamentShield::defaultPermissionKeyBuilder(affix: $ability, separator: $permissions->separator, subject: $subject, case: $permissions->case);
    }, $abilities);

    foreach ($names as $name) {
        Permission::findOrCreate($name);
    }

    $role = Role::findOrCreate('page-only-' . md5(implode('|', $names)));
    $role->syncPermissions($names);

    /** @var User $user */
    $user = test()->createUser();
    $user->assignRoleForSite($site, $role->name);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);

    test()->actingAs($user);
}

it('offers it under More and says that other pages change too, in the full-screen editor only', function (): void {
    test()->actingAsAdmin();
    ['page' => $page] = sharedLayoutFixture();

    $editor = pageOnlyEditor($page)
        ->assertSee('Also changes 1 other page')
        ->assertDontSee('Shared with 1 other page')
        ->assertActionVisible(PAGE_ONLY_ACTION)
        ->assertSee(__('capell-layout-builder::button.use_layout_on_this_page_only'));

    expect(substr_count($editor->html(), 'wire:click="mountAction(\'' . PAGE_ONLY_ACTION . "'"))->toBe(1);
});

it('offers nothing when the layout is only used by this page', function (): void {
    test()->actingAsAdmin();
    ['page' => $page, 'other' => $other] = sharedLayoutFixture();
    $other->forceDelete();

    pageOnlyEditor($page)->assertActionHidden(PAGE_ONLY_ACTION);
});

it('gives this page its own copy and reopens the editor on it', function (): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page, 'other' => $other] = sharedLayoutFixture();
    $before = ['page' => publicPageContent($page), 'other' => publicPageBody($other)];
    $sharedContainers = $layout->containers;

    $editor = pageOnlyEditor($page)->callAction(PAGE_ONLY_ACTION)->assertHasNoActionErrors();

    $copy = $page->refresh()->layout()->firstOrFail();
    $scripts = implode("\n", array_column($editor->effects['xjs'] ?? [], 'expression'));

    expect($copy->getKey())->not->toBe($layout->getKey())
        ->and($copy->containers)->toEqual($sharedContainers)
        ->and($copy->default)->toBeFalse()
        ->and($copy->name)->not->toBe($layout->name)
        ->and($other->refresh()->layout_id)->toBe($layout->getKey())
        ->and($layout->refresh()->containers)->toBe($sharedContainers)
        ->and($scripts)->toContain('capellLayoutBuilderLeaveConfirmed = true')
        ->and($scripts)->toContain('window.location.href = ' . json_encode(VisualEditorPage::urlFor($page)))
        ->and(publicPageContent($page))->toBe($before['page'])
        ->and(publicPageBody($other))->toBe($before['other']);
});

it('leaves the other page exactly as it was when this page is then changed and saved', function (): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page, 'other' => $other] = sharedLayoutFixture();
    $sharedContainers = $layout->containers;
    $otherBefore = publicPageBody($other);
    $pageBefore = publicPageBody($page);
    expect($otherBefore)->toContain('Words of Second page');

    pageOnlyEditor($page)->callAction(PAGE_ONLY_ACTION);
    pageOnlyEditor($page)->call('removeWidget', 'main', 0)->call('removeWidget', 'aside', 0)->call('saveLayout');
    PutsEditorDraftLive::of($page);

    expect(widgetKeysBySection($page->refresh()->layout()->firstOrFail()))->toBe(['main:', 'aside:'])
        ->and($layout->refresh()->containers)->toBe($sharedContainers)
        ->and(publicPageBody($other))->toBe($otherBefore)
        ->and(substr_count(publicPageBody($page), 'Words of First page'))->toBeLessThan(substr_count($pageBefore, 'Words of First page'));

    foreach (['wire:snapshot', 'data-authoring', 'data-layout-builder', 'capell-layout-builder::', 'widget_key', PAGE_ONLY_ACTION] as $marker) {
        expect($otherBefore)->not->toContain($marker);
    }
});

it('carries unsaved changes to the copy, still unsaved, and never onto the shared layout', function (): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page, 'other' => $other] = sharedLayoutFixture();
    $sharedContainers = $layout->containers;
    $publicBefore = publicPageContent($page);

    pageOnlyEditor($page)
        ->call('removeWidget', 'aside', 0)
        ->assertSet('layoutModified', true)
        ->mountAction(PAGE_ONLY_ACTION)
        ->assertMountedActionModalSee(__('capell-layout-builder::message.page_only_layout_unsaved'))
        ->callMountedAction();

    $copy = $page->refresh()->layout()->firstOrFail();

    // Nothing is saved yet: visitors and the shared layout see what they saw before.
    expect($copy->containers)->toEqual($sharedContainers)
        ->and($layout->refresh()->containers)->toBe($sharedContainers)
        ->and(publicPageContent($page))->toBe($publicBefore);

    $reopened = pageOnlyEditor($page)
        ->assertSet('layoutModified', true)
        ->assertSet('unsavedLayoutDraftAvailable', false)
        // The canvas shows the changes that were put back, so it must not ask for a refresh.
        ->assertSet('visualPreviewStatus', 'current')
        ->assertDispatched('capell-layout-builder-authoring-dirty');

    expect($reopened->get('containers.aside.widgets'))->toBe([]);

    $reopened->call('saveLayout');
    PutsEditorDraftLive::of($page);

    expect(widgetKeysBySection($copy->refresh()))->toBe(['main:page-content', 'aside:'])
        ->and($layout->refresh()->containers)->toBe($sharedContainers)
        ->and($other->refresh()->layout_id)->toBe($layout->getKey());

    // The changes made on the shared layout are not offered back to a page that still uses it.
    $page->forceFill(['layout_id' => $layout->getKey()])->save();
    pageOnlyEditor($page)->assertSet('unsavedLayoutDraftAvailable', false)->assertSet('layoutModified', false);
});

it('says once, on the reopened editor, that the page has its own layout', function (): void {
    test()->actingAsAdmin();
    ['page' => $page] = sharedLayoutFixture();
    pageOnlyEditor($page)->callAction(PAGE_ONLY_ACTION);
    // The closing tab releases its page lock in a request of its own before the editor is loaded again.
    session()->ageFlashData();
    session()->ageFlashData();

    Livewire::test(VisualEditorPage::class, ['record' => $page->getRouteKey()])
        ->assertNotified(Notification::make('page-has-own-layout')->body(__('capell-layout-builder::message.page_only_layout_done'))->success());

    Livewire::test(VisualEditorPage::class, ['record' => $page->getRouteKey()])->assertNotNotified();
});

it('keeps changes from an earlier visit on offer on the copy', function (): void {
    test()->actingAsAdmin();
    ['page' => $page] = sharedLayoutFixture();
    pageOnlyEditor($page)->call('removeWidget', 'aside', 0);

    pageOnlyEditor($page)
        ->assertSet('unsavedLayoutDraftAvailable', true)
        ->callAction(PAGE_ONLY_ACTION);

    $reopened = pageOnlyEditor($page)
        ->assertSet('unsavedLayoutDraftAvailable', true)
        ->assertSet('layoutModified', false)
        ->call('restoreUnsavedLayoutDraft');

    expect($reopened->get('containers.aside.widgets'))->toBe([]);
});

it('keeps the page on its copy when a page form that was already open is saved', function (bool $savedBeforeTheSplit): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    $form = pageOnlyForm($page);

    if ($savedBeforeTheSplit) {
        $form->call('save')->assertHasNoFormErrors();
    }

    pageOnlyEditor($page)->callAction(PAGE_ONLY_ACTION);
    $copy = $page->refresh()->layout_id;
    expect($copy)->not->toBe($layout->getKey());

    $form = keepWordsOfOlderPageForm($form->set('data.name', 'Renamed in the open form'), $page)
        ->assertSet('data.name', 'Renamed in the open form');
    $form->call('save')->assertHasNoFormErrors();

    expect($page->refresh()->layout_id)->toBe($copy)
        ->and($page->name)->toBe('Renamed in the open form');
    // The form now shows the copy, so saving it again changes nothing either.
    $form->assertSet('data.layout_id', $copy)->call('save')->assertHasNoFormErrors();
    expect($page->refresh()->layout_id)->toBe($copy);
})->with(['not saved before the split' => [false], 'saved once before the split' => [true]]);

it('keeps the page on its copy when words typed before are restored', function (bool $autosavedAfterTheSplit): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    $form = pageOnlyForm($page);

    if (! $autosavedAfterTheSplit) {
        $form->set('data.name', 'Typed before')->call('autosave');
    }

    pageOnlyEditor($page)->callAction(PAGE_ONLY_ACTION);
    $copy = $page->refresh()->layout_id;

    if ($autosavedAfterTheSplit) {
        // The form is still open in another tab and saves its own copy of the fields.
        $form->set('data.name', 'Typed before')->call('autosave');
    } else {
        expect(pageOnlyDraft($page)['layout_id'])->toEqual($copy);
    }

    TypedWords::restore(pageOnlyForm($page))
        ->assertSet('data.name', 'Typed before')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->layout_id)->toBe($copy)
        ->and($page->name)->toBe('Typed before')
        ->and($copy)->not->toBe($layout->getKey());
})->with(['autosaved before the split' => [false], 'autosaved by the open form after it' => [true]]);

it('keeps a layout the person chooses on purpose', function (string $when): void {
    test()->actingAsAdmin();
    ['site' => $site, 'layout' => $shared, 'page' => $page] = sharedLayoutFixture();
    $third = Layout::factory()->site($site)->create(['default' => false]);
    $openBeforeTheSplit = pageOnlyForm($page);
    pageOnlyEditor($page)->callAction(PAGE_ONLY_ACTION);

    [$form, $chosen] = match ($when) {
        'another layout, in a form opened before the split' => [keepWordsOfOlderPageForm($openBeforeTheSplit->set('data.layout_id', $third->getKey()), $page), $third],
        'the shared layout, in a form opened after it' => [pageOnlyForm($page)->set('data.layout_id', $shared->getKey()), $shared],
        default => [
            keepWordsOfOlderPageForm($openBeforeTheSplit->set('data.name', 'Typed before'), $page)->call('save')->assertHasNoFormErrors()
                ->set('data.layout_id', $shared->getKey()),
            $shared,
        ],
    };

    $form->call('save')->assertHasNoFormErrors();

    expect($page->refresh()->layout_id)->toBe($chosen->getKey());
})->with([
    'another layout, in a form opened before the split',
    'the shared layout, in a form opened after it',
    'the shared layout, once the older form shows the copy',
]);

it('leaves the shared layout its preview picture when the copy is first saved', function (): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    Storage::fake('public');
    Queue::fake();
    $picture = 'generated-layout-previews/shared.png';
    Storage::disk('public')->put($picture, 'picture');
    $layout->forceFill(['admin' => [
        ...(array) $layout->admin,
        LayoutPreviewMetaKey::IMAGE => $picture,
        LayoutPreviewMetaKey::SIGNATURE => 'shared-signature',
        LayoutPreviewMetaKey::STATUS => 'ready',
    ]])->saveQuietly();

    pageOnlyEditor($page)->callAction(PAGE_ONLY_ACTION);
    $copy = Layout::query()->findOrFail($page->refresh()->layout_id);
    expect((array) $copy->admin)->not->toHaveKey(LayoutPreviewMetaKey::IMAGE);

    pageOnlyEditor($page)->call('removeWidget', 'aside', 0)->call('saveLayout');

    Storage::disk('public')->assertExists($picture);
    expect(((array) $layout->refresh()->admin)[LayoutPreviewMetaKey::IMAGE])->toBe($picture);
});

it('names what the confirmation button does', function (): void {
    test()->actingAsAdmin();
    ['page' => $page] = sharedLayoutFixture();

    pageOnlyEditor($page)
        ->mountAction(PAGE_ONLY_ACTION)
        ->assertMountedActionModalSee(__('capell-layout-builder::button.make_copy_for_this_page'));

    expect(__('capell-layout-builder::button.make_copy_for_this_page'))->toBe('Make a copy for this page');
});

it('keeps a draft page a draft and changes no dates', function (): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->saveQuietly();
    $visibleFrom = $page->refresh()->visible_from?->toIso8601String();

    pageOnlyEditor($page)->callAction(PAGE_ONLY_ACTION);

    expect($page->refresh()->layout_id)->not->toBe($layout->getKey())
        ->and($page->visible_from?->toIso8601String())->toBe($visibleFrom);
});

it('refuses a direct call from someone without the rights the change needs', function (array $abilities): void {
    test()->actingAsAdmin();
    ['site' => $site, 'layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    // Opened by someone who may, then called as someone who may not: the call itself has to refuse.
    $editor = pageOnlyEditor($page)->assertActionVisible(PAGE_ONLY_ACTION);
    actAsPageOnlyEditor($site, array_values($abilities));
    $layouts = Layout::query()->count();

    $editor->call('mountAction', PAGE_ONLY_ACTION)->call('callMountedAction');

    expect(Layout::query()->count())->toBe($layouts)
        ->and($page->refresh()->layout_id)->toBe($layout->getKey())
        ->and(implode("\n", array_column($editor->effects['xjs'] ?? [], 'expression')))->not->toContain('window.location.href');
})->with([
    'may edit content but not the layout' => [['view Page', 'update Page', 'publish Page', 'view Layout', 'edit_content Layout', 'create Layout']],
    'may edit the layout but not the page' => [['view Page', 'view Layout', 'update Layout', 'edit_content Layout', 'create Layout']],
    'may not add layouts' => [['view Page', 'update Page', 'publish Page', 'view Layout', 'update Layout']],
]);

it('gives no button to someone without the rights the change needs', function (array $abilities): void {
    ['site' => $site, 'page' => $page] = sharedLayoutFixture();
    actAsPageOnlyEditor($site, array_values($abilities));

    pageOnlyEditor($page)
        ->assertActionHidden(PAGE_ONLY_ACTION)
        ->assertDontSee(__('capell-layout-builder::button.use_layout_on_this_page_only'));
})->with([
    'may edit content but not the layout' => [['view Page', 'update Page', 'publish Page', 'view Layout', 'edit_content Layout', 'create Layout']],
    'may not add layouts' => [['view Page', 'update Page', 'publish Page', 'view Layout', 'update Layout']],
]);

it('offers it to someone who holds exactly those rights', function (): void {
    ['site' => $site, 'layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    actAsPageOnlyEditor($site, ['view Page', 'update Page', 'publish Page', 'view Layout', 'update Layout', 'create Layout']);

    pageOnlyEditor($page)->assertActionVisible(PAGE_ONLY_ACTION)->callAction(PAGE_ONLY_ACTION);

    expect($page->refresh()->layout_id)->not->toBe($layout->getKey());
});

it('does nothing while someone else holds the page', function (): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    AcquireContentLockAction::run($page, test()->createUser());
    $layouts = Layout::query()->count();

    pageOnlyEditor($page)
        ->assertActionDisabled(PAGE_ONLY_ACTION)
        ->call('mountAction', PAGE_ONLY_ACTION)
        ->call('callMountedAction');

    expect(Layout::query()->count())->toBe($layouts)
        ->and($page->refresh()->layout_id)->toBe($layout->getKey());
});

it('does nothing for someone whose changes to a live page go to review', function (): void {
    ['site' => $site, 'layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stageForReview(): bool
        {
            return true;
        }
    });
    actAsPageOnlyEditor($site, ['view Page', 'update Page', 'view Layout', 'update Layout', 'create Layout']);
    $layouts = Layout::query()->count();

    pageOnlyEditor($page)
        ->assertActionHidden(PAGE_ONLY_ACTION)
        ->call('mountAction', PAGE_ONLY_ACTION)
        ->call('callMountedAction');

    expect(Layout::query()->count())->toBe($layouts)
        ->and($page->refresh()->layout_id)->toBe($layout->getKey());
});

it('copies nothing when the shared layout was saved elsewhere since the editor opened', function (): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    $editor = pageOnlyEditor($page);
    $layout->forceFill(['updated_at' => now()->addHour()])->saveQuietly();
    $layouts = Layout::query()->count();

    $editor->callAction(PAGE_ONLY_ACTION)->assertHasErrors('layoutConflict');

    expect(Layout::query()->count())->toBe($layouts)
        ->and($page->refresh()->layout_id)->toBe($layout->getKey())
        ->and(implode("\n", array_column($editor->effects['xjs'] ?? [], 'expression')))->not->toContain('window.location.href');
});

it('copies nothing when the page cannot be pointed at the copy', function (): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    $editor = pageOnlyEditor($page);
    Page::updating(static function (): void {
        throw new RuntimeException('The page could not be written.');
    });
    $layouts = Layout::query()->count();

    expect(fn (): Testable => $editor->callAction(PAGE_ONLY_ACTION))->toThrow(RuntimeException::class, 'The page could not be written.')
        ->and(Layout::query()->count())->toBe($layouts)
        ->and($page->refresh()->layout_id)->toBe($layout->getKey());
});

it('asks for unsaved theme changes to be dealt with first', function (): void {
    test()->actingAsAdmin();
    ['layout' => $layout, 'page' => $page] = sharedLayoutFixture();
    $editor = pageOnlyEditor($page)->call('openThemeRail');
    $values = $editor->get('themeData');
    throw_unless(is_array($values) && $values !== [], RuntimeException::class, 'The theme panel has no fields.');
    $editor->set('themeData.' . array_key_first($values), 'changed-and-not-saved')->callAction(PAGE_ONLY_ACTION);

    expect($page->refresh()->layout_id)->toBe($layout->getKey());
});
