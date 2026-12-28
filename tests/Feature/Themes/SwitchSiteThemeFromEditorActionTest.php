<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\LayoutBuilder\Actions\Themes\SwitchSiteThemeFromEditorAction;
use Capell\LayoutBuilder\Actions\WidgetExtensions\RestoreWidgetInteractionContextAction;
use Capell\LayoutBuilder\Actions\WidgetSnapshots\BuildPublicWidgetInteractionLocatorsAction;
use Capell\LayoutBuilder\Jobs\RebuildPublicWidgetSnapshotsJob;
use Capell\LayoutBuilder\Support\Themes\EditorThemeProfile;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Capell\LayoutBuilder\Tests\Fixtures\WidgetExtensions\ExampleWidgetExtensionDefinition;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

function switchableTheme(string $key, bool $enabled = true): Theme
{
    $registry = resolve(ThemeRegistry::class);

    if (! $registry->has($key)) {
        $registry->register(new ThemeDefinitionData(
            key: $key,
            name: ucfirst($key) . ' theme',
            description: 'Theme for the switch test.',
            package: 'capell-app/' . $key,
            previewImage: '/' . $key . '.webp',
            tags: [],
            bestFit: [],
            presets: [new ThemePresetData('default', 'Default', 'Default.', '/' . $key . '.webp', values: [
                'primaryColor' => $key === 'old' ? '#111111' : '#222222',
            ])],
        ));
    }

    return Theme::factory()->create(['key' => $key, 'status' => $enabled]);
}

/** The theme a request renders, in the order the frontend resolves it. */
function renderedTheme(Page $page): ?Theme
{
    $fresh = freshPage($page);

    return $fresh->layout->theme ?? Site::query()->whereKey($fresh->site_id)->firstOrFail()->theme;
}

function renderedThemeKey(Page $page): ?string
{
    return renderedTheme($page)?->key;
}

function freshPage(Page $page): Page
{
    $fresh = Page::query()->whereKey($page->getKey())->first();
    throw_unless($fresh instanceof Page, RuntimeException::class, 'Expected the page.');

    return $fresh;
}

function freshSite(Site|int $site): Site
{
    $fresh = Site::query()->whereKey($site instanceof Site ? $site->getKey() : $site)->first();
    throw_unless($fresh instanceof Site, RuntimeException::class, 'Expected the site.');

    return $fresh;
}

function siteThemeKey(Site $site): ?string
{
    return freshSite($site)->theme?->key;
}

/**
 * @return array{0: Site, 1: Page, 2: Layout}
 */
function switchableSite(Theme $theme, ?Theme $layoutTheme = null, string $title = 'Switch me'): array
{
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->id, 'theme_id' => $theme->getKey()]);
    $layout = Layout::factory()->createOne([
        'site_id' => $site->id,
        'theme_id' => $layoutTheme?->getKey(),
        'containers' => ['main' => ['widgets' => []]],
    ]);
    $page = Page::factory()
        ->site($site)
        ->state(['layout_id' => $layout->id, 'content_structure_override' => ContentStructure::Blocks->value])
        ->withTranslations($language, ['content' => [[
            'type' => 'capell-app.slideshow',
            'data' => [
                'title' => $title,
                '__capell' => ['instance_id' => 'switch-target', 'state_version' => 2],
            ],
        ]]], slug: '/switch', contentStructure: ContentStructure::Blocks)
        ->createOne();
    PageWorkflowState::query()->updateOrCreate(
        ['page_uuid' => $page->uuid],
        ['status' => PageWorkflowStatus::Published, 'aggregate_version' => 1],
    );
    SiteDomain::query()->updateOrCreate(
        ['site_id' => $site->id, 'domain' => 'localhost', 'path' => null],
        ['scheme' => 'http', 'port' => request()->getPort(), 'language_id' => $language->id, 'status' => true, 'default' => true],
    );
    app()->instance('request', Request::create('http://localhost/switch'));

    return [$site, $page, $layout];
}

/** @return array<string, string> */
function interactionLocators(Site $site, Page $page): array
{
    $site = freshSite($site);
    $page = freshPage($page);
    $page->setRelation('translation', $page->translations()->firstOrFail());

    $language = Language::query()->whereKey($site->language_id)->firstOrFail();

    return resolve(BuildPublicWidgetInteractionLocatorsAction::class)
        ->build(new FrontendRenderContextData($page, $site, $language, $page->layout, renderedTheme($page)));
}

it('rebuilds interaction locators for the new theme after a site switch', function (): void {
    // Bug caught: after a switch every widget interaction (forms, load more) stopped working until each page was saved again.
    resolve(WidgetExtensionRegistry::class)->register(ExampleWidgetExtensionDefinition::make());
    test()->actingAsAdmin();
    [$site, $page] = switchableSite(switchableTheme('old'));
    switchableTheme('fresh');
    $page->translations()->firstOrFail();
    PageSavedAction::run($page);
    expect(interactionLocators($site, $page))->toHaveKey('switch-target');

    SwitchSiteThemeFromEditorAction::run($site, 'fresh');

    expect(siteThemeKey($site))->toBe('fresh')
        ->and(interactionLocators($site, $page))->toHaveKey('switch-target');
});

it('rebuilds snapshots when a site is saved with a new theme by any route', function (): void {
    // Bug caught: the Themes screen and the CLI switch a theme without the editor action and left snapshots on the old theme.
    resolve(WidgetExtensionRegistry::class)->register(ExampleWidgetExtensionDefinition::make());
    [$site, $page] = switchableSite(switchableTheme('old'));
    $fresh = switchableTheme('fresh');
    PageSavedAction::run($page);

    freshSite($site)->forceFill(['theme_id' => $fresh->id])->save();

    expect(interactionLocators($site, $page))->toHaveKey('switch-target');
});

it('builds snapshots for the layout theme when the layout is pinned to another theme', function (): void {
    // Bug caught: snapshots were stored under the site theme while the page renders the layout theme, so a pinned layout lost its interactions.
    resolve(WidgetExtensionRegistry::class)->register(ExampleWidgetExtensionDefinition::make());
    $third = switchableTheme('third');
    [$site, $page] = switchableSite(switchableTheme('old'), $third);

    PageSavedAction::run($page);

    expect(interactionLocators($site, $page))->toHaveKey('switch-target');
});

it('moves the layouts of a demo with the site and leaves every theme that somebody chose', function (): void {
    // Bug caught: the window said a page stays in its own theme, and the change took it along and forgot the choice.
    test()->actingAsAdmin();
    $old = switchableTheme('old');
    $third = switchableTheme('third');
    switchableTheme('fresh');
    [$site, $page, $ofDemo] = switchableSite($old, $old);
    $ofDemo->update(['meta' => ['theme_demo' => ['theme_key' => 'old']]]);
    $chosen = Layout::factory()->createOne(['site_id' => $site->id, 'theme_id' => $old->id]);
    $pinnedToThird = Layout::factory()->createOne(['site_id' => $site->id, 'theme_id' => $third->id]);
    $otherSiteLayout = Layout::factory()->createOne(['site_id' => Site::factory()->createOne()->id, 'theme_id' => $old->id]);
    expect(renderedThemeKey($page))->toBe('old');

    SwitchSiteThemeFromEditorAction::run($site, 'fresh');

    expect(renderedThemeKey($page))->toBe('fresh')
        ->and($ofDemo->refresh()->theme_id)->toBeNull()
        ->and($chosen->refresh()->theme_id)->toBe($old->id)
        ->and($pinnedToThird->refresh()->theme_id)->toBe($third->id)
        ->and($otherSiteLayout->refresh()->theme_id)->toBe($old->id);
});

it('creates the theme row when the theme is installed but not yet saved', function (): void {
    test()->actingAsAdmin();
    [$site] = switchableSite(switchableTheme('old'));
    resolve(ThemeRegistry::class)->register(new ThemeDefinitionData(
        key: 'unsaved',
        name: 'Unsaved theme',
        description: 'Not in the database.',
        package: 'capell-app/unsaved',
        previewImage: '/unsaved.webp',
        tags: [],
        bestFit: [],
        presets: [new ThemePresetData('default', 'Default', 'Default.', '/unsaved.webp', values: ['primaryColor' => '#333333'])],
    ));
    expect(Theme::query()->where('key', 'unsaved')->exists())->toBeFalse();

    SwitchSiteThemeFromEditorAction::run($site, 'unsaved');

    expect(siteThemeKey($site))->toBe('unsaved');
});

it('refuses a theme missing from the registry', function (): void {
    test()->actingAsAdmin();
    [$site] = switchableSite(switchableTheme('old'));

    expect(fn () => SwitchSiteThemeFromEditorAction::run($site, 'not-installed'))->toThrow(ValidationException::class)
        ->and(siteThemeKey($site))->toBe('old');
});

it('refuses a disabled theme and changes nothing', function (): void {
    test()->actingAsAdmin();
    [$site, , $layout] = switchableSite(switchableTheme('old'), Theme::query()->where('key', 'old')->firstOrFail());
    switchableTheme('off', enabled: false);

    expect(fn () => SwitchSiteThemeFromEditorAction::run($site, 'off'))->toThrow(ValidationException::class)
        ->and(siteThemeKey($site))->toBe('old')
        ->and($layout->refresh()->theme?->key)->toBe('old');
});

/**
 * Signs in an editor holding exactly the named abilities on one site.
 *
 * @param  list<array{0: string, 1: string}>  $grants
 */
function editorWithGrants(Site $site, array $grants): void
{
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $config = Utils::getConfig()->permissions;
    $names = array_map(
        static fn (array $grant): string => FilamentShield::defaultPermissionKeyBuilder(affix: $grant[0], separator: $config->separator, subject: $grant[1], case: $config->case),
        $grants,
    );
    foreach ($names as $name) {
        Permission::findOrCreate($name);
    }

    $role = Role::findOrCreate('switch-editor-' . md5(implode(',', $names)));
    $role->syncPermissions($names);

    $editor = test()->createUser();
    throw_unless($editor instanceof User, RuntimeException::class, 'Expected the fixture user.');

    $editor->assignRoleForSite($site, $role->name);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);

    test()->actingAs($editor);
}

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

it('refuses an editor of the site who lacks Theme update', function (): void {
    // Bug caught: with only the site check in place, any site editor could re-theme the site.
    [$site] = switchableSite(switchableTheme('old'));
    switchableTheme('fresh');
    editorWithGrants($site, [['view', 'Site'], ['update', 'Site']]);

    expect(fn () => SwitchSiteThemeFromEditorAction::run($site, 'fresh'))->toThrow(AuthorizationException::class)
        ->and(siteThemeKey($site))->toBe('old');
});

it('refuses a site the actor cannot see even with Theme update', function (): void {
    // Bug caught: the shared action skips an unseen site without a word, reporting a switch that did not happen.
    [$site] = switchableSite(switchableTheme('old'));
    switchableTheme('fresh');
    $ownSite = Site::factory()->createOne();
    editorWithGrants($ownSite, [['view', 'Site'], ['update', 'Site'], ['update', 'Theme']]);

    expect(fn () => SwitchSiteThemeFromEditorAction::run($site, 'fresh'))->toThrow(AuthorizationException::class)
        ->and(siteThemeKey($site))->toBe('old');
});

it('refuses a theme row whose package has been removed', function (): void {
    // Bug caught: a leftover theme row passed the check, so the site ended on a theme that cannot render.
    test()->actingAsAdmin();
    [$site] = switchableSite(switchableTheme('old'));
    Theme::factory()->create(['key' => 'removed-package', 'status' => true]);

    expect(fn () => SwitchSiteThemeFromEditorAction::run($site, 'removed-package'))->toThrow(ValidationException::class)
        ->and(siteThemeKey($site))->toBe('old');
});

it('leaves the themes that somebody chose for layouts when the site switches there and back', function (): void {
    // Bug caught: going there and back forgot the choice, so the next change of theme took the layout along.
    test()->actingAsAdmin();
    $old = switchableTheme('old');
    $fresh = switchableTheme('fresh');
    [$site, , $pinnedToOld] = switchableSite($old, $old);
    $pinnedToFresh = Layout::factory()->createOne(['site_id' => $site->id, 'theme_id' => $fresh->id]);

    SwitchSiteThemeFromEditorAction::run($site, 'fresh');
    SwitchSiteThemeFromEditorAction::run($site, 'old');

    expect($pinnedToFresh->refresh()->theme_id)->toBe($fresh->id)
        ->and($pinnedToOld->refresh()->theme_id)->toBe($old->id);
});

it('accepts a snapshot restore for a layout pinned to a third theme', function (): void {
    // Bug caught: the snapshot was stored under the layout theme but the restore demanded the site theme, so the form showed and then failed on submit.
    $third = switchableTheme('third');
    [$site, $page, $layout] = switchableSite(switchableTheme('old'), $third);
    $envelope = [
        'version' => 1,
        'purpose' => 'widget-interaction',
        'site_id' => $site->getKey(),
        'page_id' => $page->getKey(),
        'page_type' => $page->getMorphClass(),
        'language_id' => $site->language_id,
        'layout_id' => $layout->getKey(),
        'theme_id' => $third->getKey(),
    ];

    expect(RestoreWidgetInteractionContextAction::run($envelope))->not->toBeNull()
        ->and(RestoreWidgetInteractionContextAction::run(array_merge($envelope, ['theme_id' => $site->theme_id])))->toBeNull();
});

it('queues one snapshot rebuild per site however many times it is saved', function (): void {
    // Bug caught: every page was rebuilt inline after commit, so a big site timed out and nothing retried.
    test()->actingAsAdmin();
    [$site] = switchableSite(switchableTheme('old'));
    switchableTheme('fresh');
    Queue::fake();

    SwitchSiteThemeFromEditorAction::run($site, 'fresh');
    SwitchSiteThemeFromEditorAction::run($site, 'old');

    Queue::assertPushed(RebuildPublicWidgetSnapshotsJob::class, 1);
    Queue::assertPushed(RebuildPublicWidgetSnapshotsJob::class, fn (RebuildPublicWidgetSnapshotsJob $job): bool => $job->uniqueId() === 'site_id:' . $site->id);
});

it('queues a second rebuild when the site switches back while the first one is running', function (): void {
    // Bug caught: the unique lock lasted until the running job ended, so a switch back during a rebuild was dropped and the snapshots stayed on the other theme.
    test()->actingAsAdmin();
    [$site] = switchableSite(switchableTheme('old'));
    switchableTheme('fresh');
    Queue::fake();
    SwitchSiteThemeFromEditorAction::run($site, 'fresh');
    $job = new RebuildPublicWidgetSnapshotsJob('site_id', $site->id);

    $running = Mockery::mock(Job::class)->shouldIgnoreMissing();
    $running->shouldReceive('isReleased')->andReturn(false);
    $running->shouldReceive('hasFailed')->andReturn(false);
    $running->shouldReceive('isDeleted')->andReturn(false);
    $running->shouldReceive('isDeletedOrReleased')->andReturn(false);
    $switchedBack = false;
    Page::retrieved(function () use ($site, &$switchedBack): void {
        if ($switchedBack) {
            return;
        }

        $switchedBack = true;
        SwitchSiteThemeFromEditorAction::run($site, 'old');
    });

    resolve(CallQueuedHandler::class)->call($running, ['command' => serialize($job)]);

    Queue::assertPushed(RebuildPublicWidgetSnapshotsJob::class, 2);
});

it('tells the page cache to clear the site after a switch', function (): void {
    // Bug caught: nothing proved a switch reaches the cached HTML of the site, so visitors could keep the old theme. Html Cache clears every URL under this key.
    test()->actingAsAdmin();
    [$site] = switchableSite(switchableTheme('old'));
    switchableTheme('fresh');
    Event::fake([FrontendSurrogateKeysInvalidated::class]);

    SwitchSiteThemeFromEditorAction::run($site, 'fresh');

    Event::assertDispatched(FrontendSurrogateKeysInvalidated::class, fn (FrontendSurrogateKeysInvalidated $event): bool => in_array('site-' . $site->id, $event->surrogateKeys, true));
});

it('keeps every page, layout container and translation exactly as they were', function (): void {
    test()->actingAsAdmin();
    $old = switchableTheme('old');
    switchableTheme('fresh');
    [$site, $page, $layout] = switchableSite($old, $old);
    $snapshot = fn (): array => [
        'pages' => Page::query()->count(),
        'layouts' => Layout::query()->count(),
        'containers' => Layout::query()->orderBy('id')->pluck('containers')->all(),
        'translations' => freshPage($page)->translations()->get()->map(fn ($translation): mixed => $translation->content)->all(),
    ];
    $before = $snapshot();

    SwitchSiteThemeFromEditorAction::run($site, 'fresh');

    expect($snapshot())->toBe($before);
});

it('restores the old look exactly when the site switches back', function (): void {
    test()->actingAsAdmin();
    $old = switchableTheme('old');
    $fresh = switchableTheme('fresh');
    [$site, $page] = switchableSite($old, $old);
    $profiles = resolve(EditorThemeProfile::class);
    $rail = fn (): array => $profiles->current(Theme::query()->findOrFail(freshSite($site)->theme_id), freshSite($site))->toArray();
    $before = $rail();

    SwitchSiteThemeFromEditorAction::run($site, 'fresh');
    expect($rail())->not->toBe($before);
    SwitchSiteThemeFromEditorAction::run($site, 'old');

    expect($rail())->toBe($before)
        ->and(renderedThemeKey($page))->toBe('old')
        ->and($fresh->refresh()->key)->toBe('fresh');
});
