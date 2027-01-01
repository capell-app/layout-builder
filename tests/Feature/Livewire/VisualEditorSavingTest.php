<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishDuePageDraftsAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;
use Capell\Admin\Support\Publishing\SavingMoment;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Storage::fake('public');
    test()->actingAsAdmin();
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/** @return array{page: Page, layout: Layout, welcome: Widget, reviews: Widget} */
function savedPage(bool $isLive = true): array
{
    $language = Language::query()->first() ?? Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations([$language])->create();
    $widgets = resolve(WidgetCreator::class);
    $welcome = $widgets->defaultWidget();
    $reviews = $widgets->apCtaSectionWidget();

    foreach (['Come and see us' => $welcome, 'What people say' => $reviews] as $title => $widget) {
        $widget->update(['name' => $title]);
        $widget->translations()->delete();
        Translation::factory()->translatable($widget)->language($language)->create(['title' => $title, 'content' => '<p>Every day.</p>', 'meta' => []]);
    }

    $layout = resolve(LayoutCreator::class)->create(LayoutEnum::Default);
    $layout->forceFill(['name' => 'Home', 'site_id' => $site->getKey(), 'default' => false, 'containers' => ['main' => ['widgets' => [
        ['widget_key' => $welcome->key, 'occurrence' => 1],
        ['widget_key' => $reviews->key, 'occurrence' => 1],
    ]]]])->save();

    return ['page' => savedPageOn($layout, $language, 'First page', 'first', $isLive), 'layout' => $layout->refresh(), 'welcome' => $welcome->refresh(), 'reviews' => $reviews->refresh()];
}

function savedPageOn(Layout $layout, Language $language, string $title, string $slug, bool $isLive = true): Page
{
    return Page::factory()->site(Site::query()->findOrFail($layout->site_id))->layout($layout)->withTranslations([$language], data: ['title' => $title], slug: $slug)
        ->create(['name' => $title, 'visible_from' => $isLive ? now()->subDay() : PublishSentinel::draftValue(), 'visible_until' => null])->refresh();
}

function savingEditor(Page $page): Testable
{
    CapellLayoutManager::clearContainerWidgets();
    app()->forgetScopedInstances();

    return Livewire::test(LayoutBuilder::class, ['siteId' => $page->site_id, 'layoutId' => $page->refresh()->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => true]);
}

function typedHeading(Widget $widget): string
{
    return 'inspectorWidgetData.translations.record-' . $widget->translations()->sole()->id . '.title';
}

/** Somebody typed a heading in the panel, moved a widget, and saved neither. */
function savingEditorWithUnsaved(Page $page, Widget $widget, string $heading = 'Open all summer'): Testable
{
    return savingEditor($page)->call('moveWidgetDown', 'main', 0)->call('openInspectorWidget', 'main', 1)->set(typedHeading($widget), $heading);
}

function savingRole(Site $site, RoleTemplate $role): User
{
    ContentLock::query()->delete();
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate(CapellPermission::PublishPage->name());

    return PersonOnSite::signIn(test()->createUser(), $site, $role, [['create', 'Layout'], ['update', 'Layout'], ['view', 'Widget'], ['update', 'Widget']]);
}

function savedHeading(Widget $widget): string
{
    return (string) $widget->translations()->sole()->title;
}

/** @return list<string> */
function savedOrder(Layout $layout): array
{
    return array_values(array_map(strval(...), Arr::pluck((array) data_get($layout->refresh()->containers, 'main.widgets'), 'widget_key')));
}

it('takes what is typed in the panel along in every way of saving that Core can offer', function (SaveButtonEnum|SaveMenuEnum $way): void {
    // Bug caught: Save draft in the bar said and stored nothing, and Publish put an older draft live, while a heading was typed in the panel.
    $isLive = in_array($way, [SaveButtonEnum::Save, SaveMenuEnum::SaveAsDraft, SaveMenuEnum::Unpublish], true);
    ['page' => $page, 'layout' => $layout, 'welcome' => $welcome, 'reviews' => $reviews] = savedPage($isLive);
    $editor = savingEditorWithUnsaved($page, $welcome);

    if ($way === SaveButtonEnum::SendForReview) {
        // Without a package that takes reviews nobody gets this button.
        $editor->assertActionHidden('sendPageForReview');

        return;
    }

    $action = match ($way) {
        SaveButtonEnum::Save => 'savePage',
        SaveButtonEnum::Publish => 'publishPage',
        SaveButtonEnum::SaveDraft => 'savePageDraft',
        SaveMenuEnum::SaveDraft => 'savePageDraft',
        SaveMenuEnum::SaveAsDraft => 'savePageAsDraft',
        SaveMenuEnum::Schedule => 'schedulePage',
        SaveMenuEnum::Unpublish => 'unpublishPage',
    };
    $builder = $editor->instance();
    throw_unless($builder instanceof LayoutBuilder);
    expect($builder->buttonFor($way)->getName())->toBe($action);

    $editor->callAction($action, $way === SaveMenuEnum::Schedule ? ['goes_live_on' => now()->addWeek()->toDateTimeString()] : [])
        ->assertHasNoErrors()->assertNotified();

    if ($way === SaveMenuEnum::Unpublish) {
        // Nothing is saved, and nothing is lost: it is all still on the screen.
        $editor->assertSet(typedHeading($welcome), 'Open all summer')->assertSet('layoutModified', true);
        expect(savedHeading($welcome))->toBe('Come and see us');

        return;
    }

    $isStored = in_array($way, [SaveButtonEnum::SaveDraft, SaveMenuEnum::SaveDraft, SaveMenuEnum::SaveAsDraft], true);
    expect(savedHeading($welcome))->toBe($isStored ? 'Come and see us' : 'Open all summer')
        ->and(savedOrder($layout))->toBe($isStored ? [$welcome->key, $reviews->key] : [$reviews->key, $welcome->key])
        ->and(str_contains((string) json_encode(PageDraft::of($page)?->part(EditorDraftPart::KEY)), 'Open all summer'))->toBe($isStored);
    $editor->assertSet('layoutModified', false);

    // It is all there for whoever opens the page next.
    ContentLock::query()->delete();
    savingEditor($page)->call('openInspectorWidget', 'main', 1)->assertSet(typedHeading($welcome), 'Open all summer');
})->with([...SaveButtonEnum::cases(), ...SaveMenuEnum::cases()]);

it('does not change the theme while words typed in the panel are not saved', function (): void {
    // Bug caught: changing the theme opens the editor again, and only a moved widget counted as unsaved, so the words were gone.
    resolve(ThemeRegistry::class)->register(new ThemeDefinitionData(
        key: 'saving-next',
        name: 'Meadow',
        description: 'Theme for the saving test.',
        package: 'capell-app/saving-next',
        previewImage: '/theme.webp',
        tags: [],
        bestFit: [],
        presets: [new ThemePresetData('default', 'Default', 'Default.', '/theme.webp', values: ['primaryColor' => '#1c1917'])],
    ));
    Theme::factory()->createOne(['key' => 'saving-next', 'name' => 'Meadow', 'status' => true]);
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $before = Site::query()->findOrFail($page->site_id)->theme_id;

    savingEditor($page)
        ->call('openInspectorWidget', 'main', 0)
        ->set(typedHeading($welcome), 'Open all summer')
        ->assertSet('layoutModified', false)
        ->callAction('themeSettings')
        ->callAction('changeSiteTheme', ['theme' => 'saving-next'])
        ->assertNotified(__('capell-layout-builder::message.theme_not_saved'))
        ->assertNoRedirect()
        ->assertSet(typedHeading($welcome), 'Open all summer');

    expect(Site::query()->findOrFail($page->site_id)->theme_id)->toBe($before);
});

it('says that chosen colours are not saved when the page is, and keeps them in the panel', function (string $action, bool $isLive): void {
    // Bug caught: Save answered "Visitors see your changes now" to somebody who had only chosen a colour, and stored no colour.
    ['page' => $page] = savedPage($isLive);
    $stillUnsaved = __('capell-layout-builder::message.theme_still_unsaved');

    savingEditor($page)
        ->callAction('themeSettings')
        ->set('themeData.primaryColor', '#0b3d2e')
        ->callAction($action)
        ->assertHasNoErrors()
        ->assertNotified($stillUnsaved)
        ->assertSet('themeRailOpen', true)
        ->assertSet('themeData.primaryColor', '#0b3d2e')
        ->call('saveTheme')
        ->assertNotified(__('capell-layout-builder::message.theme_saved'))
        ->callAction('savePage')
        ->assertNotNotified($stillUnsaved);
})->with(['Save' => ['savePage', true], 'Publish' => ['publishPage', false]]);

it('puts the newest words live when a draft was already waiting', function (): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $editor = savingEditor($page)->call('openInspectorWidget', 'main', 0)->set(typedHeading($welcome), 'Older')->callAction('savePageAsDraft');
    expect(savedHeading($welcome))->toBe('Come and see us');

    $editor->set(typedHeading($welcome), 'Newest')->callAction('publishPage')->assertHasNoErrors();

    expect(savedHeading($welcome))->toBe('Newest')->and(PageDraft::query()->count())->toBe(0);
});

it('saves with the keyboard as the bar does', function (bool $isLive): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage($isLive);

    savingEditorWithUnsaved($page, $welcome)->call('savePageByShortcut')->assertHasNoErrors()->assertNotified();

    // On a page nobody sees, the shortcut never publishes.
    expect(savedHeading($welcome))->toBe($isLive ? 'Open all summer' : 'Come and see us')
        ->and($page->refresh()->publishVisibilityState() === PublishVisibilityStateEnum::published)->toBe($isLive)
        ->and(PageDraft::query()->count())->toBe($isLive ? 0 : 1);
})->with(['a live page' => true, 'a page nobody sees' => false]);

it('puts panel and layout live together or not at all, and keeps both on the screen', function (): void {
    ['page' => $page, 'layout' => $layout, 'welcome' => $welcome, 'reviews' => $reviews] = savedPage();
    $editor = savingEditorWithUnsaved($page, $welcome);
    Layout::updating(static function (Layout $changed): void {
        throw_if($changed->isDirty('containers'), RuntimeException::class, 'The disk is full.');
    });

    expect(fn (): Testable => $editor->callAction('savePage'))->toThrow(RuntimeException::class, 'The disk is full.')
        ->and(savedHeading($welcome))->toBe('Come and see us')
        ->and(savedOrder($layout))->toBe([$welcome->key, $reviews->key])
        ->and(PageDraft::query()->count())->toBe(0);
});

it('asks and names the other pages before a shared layout changes, and stores nothing until the answer', function (): void {
    ['page' => $page, 'layout' => $layout, 'welcome' => $welcome, 'reviews' => $reviews] = savedPage();
    savedPageOn($layout, Language::query()->firstOrFail(), 'Second page', 'second');
    $editor = savingEditorWithUnsaved($page, $welcome)
        ->set('inspectorWidgetData.image', [])
        ->set('inspectorWidgetData.image.' . Str::uuid(), UploadedFile::fake()->image('beach.jpg', 60, 60))
        ->callAction('savePage')
        ->assertActionMounted('answerSaveQuestion')->assertMountedActionModalSee('Second page');

    expect(savedHeading($welcome))->toBe('Come and see us')
        ->and(savedOrder($layout))->toBe([$welcome->key, $reviews->key])
        ->and(PageDraft::query()->count())->toBe(0);
    $editor->assertSet(typedHeading($welcome), 'Open all summer')->assertSet('layoutModified', true);

    $editor->callMountedAction()->assertHasNoErrors()->assertActionNotMounted('answerSaveQuestion');
    expect(savedHeading($welcome))->toBe('Open all summer')
        ->and(savedOrder($layout))->toBe([$reviews->key, $welcome->key])
        ->and($welcome->refresh()->getMedia('image')->sole()->file_name)->toContain('jpg');
});

it('asks once before Save goes live while a workspace is open in preview, with a draft as the way out', function (bool $asDraft): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    app()->instance('capell.workspace.page-draft-handler', new class
    {
        /** @return array{id: int, name: string} */
        public function openWorkspaceFor(): array
        {
            return ['id' => 7, 'name' => 'Spring campaign'];
        }
    });

    $editor = savingEditorWithUnsaved($page, $welcome)->callAction('savePage')
        ->assertActionMounted('answerSaveQuestion')
        ->assertMountedActionModalSee('Spring campaign');
    expect(savedHeading($welcome))->toBe('Come and see us')->and(PageDraft::query()->count())->toBe(0);

    $editor->callMountedAction($asDraft ? ['asDraft' => true] : [])->assertHasNoErrors()->assertActionNotMounted('answerSaveQuestion');
    expect(savedHeading($welcome))->toBe($asDraft ? 'Come and see us' : 'Open all summer')
        ->and(PageDraft::of($page) instanceof PageDraft)->toBe($asDraft);
})->with(['save as draft' => true, 'save' => false]);

it('refuses to save over the newer draft of a colleague, says whose it is, and keeps what was typed', function (string $action): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    savingEditor($page)->call('openInspectorWidget', 'main', 0)->set(typedHeading($welcome), 'First draft')->callAction('savePageAsDraft');
    $mine = savingEditor($page)->call('openInspectorWidget', 'main', 0)->set(typedHeading($welcome), 'Mine');
    savingEditor($page)->call('openInspectorWidget', 'main', 0)->set(typedHeading($welcome), 'Theirs')->callAction('savePageDraft');
    PageDraft::of($page)?->forceFill(['saved_by' => User::factory()->create(['name' => '<a href="https://evil.example">Cleo</a>'])->id])->save();

    $mine->callAction($action)
        ->assertNotified(__('capell-admin::page_drafts.saved_meanwhile', ['name' => e('<a href="https://evil.example">Cleo</a>')]))
        ->assertSet(typedHeading($welcome), 'Mine');

    expect(savedHeading($welcome))->toBe('Come and see us')
        ->and(json_encode(PageDraft::of($page)?->parts))->toContain('Theirs')->not->toContain('Mine');
})->with(['Save draft' => 'savePageDraft', 'Publish' => 'publishPage']);

it('puts nothing live, dates nothing and throws nothing away that a colleague typed in the page form since the editor was opened', function (string $action, array $data, bool $hadDraft): void {
    // Bug caught: the editor's own part of the draft had not changed, so it took the newer draft for the one that was open.
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    if ($hadDraft) {
        savingEditor($page)->call('openInspectorWidget', 'main', 0)->set(typedHeading($welcome), 'First draft')->callAction('savePageAsDraft');
    }

    $mine = savingEditor($page)->call('openInspectorWidget', 'main', 0);
    $draft = PageDraft::of($page);
    SavePageDraftAction::run($page, auth()->user(), [...($draft->parts ?? []), 'form' => ['name' => 'A name nobody here has seen']], $draft?->revision);
    PageDraft::of($page)?->forceFill(['saved_by' => User::factory()->create(['name' => 'Cleo Colleague'])->id])->save();
    $theirs = PageDraft::of($page)?->only(['parts', 'goes_live_at']);

    $mine->set(typedHeading($welcome), 'Mine')->callAction($action, $data)
        ->assertNotified(__('capell-admin::page_drafts.saved_meanwhile', ['name' => 'Cleo Colleague']))
        ->assertSet(typedHeading($welcome), 'Mine');

    expect($page->refresh()->name)->not->toBe('A name nobody here has seen')
        ->and(savedHeading($welcome))->toBe('Come and see us')
        ->and(PageDraft::of($page)?->only(['parts', 'goes_live_at']))->toEqual($theirs);
})->with([
    'Schedule' => ['schedulePage', ['goes_live_on' => '2099-01-01 09:00:00'], true],
    'Publish' => ['publishPage', [], true],
    'Discard' => ['discardPageDraft', [], true],
    'Publish, with no draft when it was opened' => ['publishPage', [], false],
]);

it('gives a live page back as it was when the draft is discarded, with what was typed', function (): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $editor = savingEditor($page)->call('openInspectorWidget', 'main', 0)->set(typedHeading($welcome), 'Older')->callAction('savePageAsDraft')->set(typedHeading($welcome), 'Newest');

    $editor->mountAction('discardPageDraft')->assertMountedActionModalSee(__('capell-layout-builder::message.discard_takes_unsaved'))->callMountedAction();

    $editor->assertSet(typedHeading($welcome), 'Come and see us');
    expect(PageDraft::query()->count())->toBe(0);
});

it('keeps a live page as it is and gives its draft the chosen time, which can be changed and cancelled', function (): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $first = CarbonImmutable::now()->addWeek()->startOfMinute();
    $editor = savingEditorWithUnsaved($page, $welcome)->callAction('schedulePage', ['goes_live_on' => $first->toDateTimeString()])->assertHasNoErrors();

    expect(savedHeading($welcome))->toBe('Come and see us')
        ->and($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and(PageDraft::of($page)?->goes_live_at?->equalTo($first))->toBeTrue()
        ->and(PageDraft::of($page)?->scheduled_by)->toEqual(auth()->id());

    $later = $first->addDay();
    $editor->assertActionVisible('cancelPageDates')->callAction('schedulePage', ['goes_live_on' => $later->toDateTimeString()])->assertHasNoErrors();
    expect(PageDraft::of($page)?->goes_live_at?->equalTo($later))->toBeTrue();

    $editor->callAction('cancelPageDates');
    expect(PageDraft::of($page)?->goes_live_at)->toBeNull()
        ->and(json_encode(PageDraft::of($page)?->parts))->toContain('Open all summer');
});

it('puts everything in a dated draft live when its time comes, and not before', function (): void {
    ['page' => $page, 'layout' => $layout, 'welcome' => $welcome, 'reviews' => $reviews] = savedPage();
    $at = CarbonImmutable::now()->addWeek()->startOfMinute();
    savingEditorWithUnsaved($page, $welcome)->callAction('schedulePage', ['goes_live_on' => $at->toDateTimeString()])->assertHasNoErrors();

    Date::setTestNow($at->subMinute());
    PublishDuePageDraftsAction::run();
    expect(savedHeading($welcome))->toBe('Come and see us')->and(PageDraft::of($page))->not->toBeNull();

    Date::setTestNow($at->addMinute());
    app()->forgetScopedInstances();
    PublishDuePageDraftsAction::run();
    expect(savedHeading($welcome))->toBe('Open all summer')
        ->and(savedOrder($layout))->toBe([$reviews->key, $welcome->key])
        ->and(PageDraft::of($page))->toBeNull();
});

it('keeps a page that waits hidden until its time, and hidden when the time is cancelled', function (): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage(isLive: false);
    $from = CarbonImmutable::now()->addWeek()->startOfMinute();
    $until = $from->addMonth();
    $editor = savingEditorWithUnsaved($page, $welcome);
    $editor->callAction('schedulePage', ['goes_live_on' => $from->toDateTimeString(), 'comes_down_on' => $from->subDay()->toDateTimeString()])->assertHasActionErrors(['comes_down_on']);
    $editor->unmountAction()->callAction('schedulePage', ['goes_live_on' => $from->toDateTimeString(), 'comes_down_on' => $until->toDateTimeString()])->assertHasNoErrors();

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::scheduled)
        ->and($page->visible_from?->equalTo($from))->toBeTrue()
        ->and($page->visible_until?->equalTo($until))->toBeTrue();

    $editor->callAction('cancelPageDates');
    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)
        ->and($page->visible_until)->toBeNull()
        ->and(savedHeading($welcome))->toBe('Open all summer');
});

it('gives somebody who may edit and not publish one button, which leaves the live page alone', function (): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    savingRole(Site::query()->findOrFail($page->site_id), RoleTemplate::Author);

    $editor = savingEditorWithUnsaved($page, $welcome)->assertActionVisible('savePageDraft');

    foreach (['savePage', 'publishPage', 'savePageAsDraft', 'schedulePage', 'unpublishPage'] as $action) {
        $editor->assertActionHidden($action);
    }

    $editor->callAction('savePageDraft')->assertHasNoErrors();
    expect(savedHeading($welcome))->toBe('Come and see us')
        ->and(json_encode(PageDraft::of($page)?->parts))->toContain('Open all summer');
});

it('gives the buttons to somebody who may publish the page and not arrange its layout', function (): void {
    // Bug caught: the buttons moved into the canvas, and this person has none.
    ['page' => $page] = savedPage(isLive: false);
    ContentLock::query()->delete();
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    PersonOnSite::signIn(test()->createUser(), Site::query()->findOrFail($page->site_id), RoleTemplate::Editor, []);

    savingEditor($page)->assertSeeHtml('data-layout-builder-surface="fullscreen-publish"')->callAction('publishPage')->assertHasNoErrors();

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);
});

it('opens no panel and offers no draft of ours, where changes to a live page wait in a copy', function (string $press): void {
    // Bug caught: the bar offered Save draft and answered with an error page.
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stageForReview(): bool
        {
            return true;
        }
    });
    savingRole(Site::query()->findOrFail($page->site_id), RoleTemplate::Author);

    $editor = savingEditor($page)
        ->call('openInspectorWidget', 'main', 0)
        ->assertNotified(__('capell-layout-builder::message.changes_need_review'))
        ->assertSet('inspectorWordsData', null)
        ->assertActionVisible('sendPageForReview')
        ->assertActionHidden('savePageDraft');

    $press === 'keyboard' ? $editor->call('savePageByShortcut') : $editor->callAction($press);

    $editor->assertOk();
    expect(savedHeading($welcome))->toBe('Come and see us')
        ->and(PageDraft::of($page))->toBeNull();
})->with(['keyboard', 'saveLayout']);

/** The builder as a layout's own form and the page of a site show it: with a toolbar of its own, not full screen. */
function builderInAForm(Layout $layout): Testable
{
    CapellLayoutManager::clearContainerWidgets();
    app()->forgetScopedInstances();

    return Livewire::test(LayoutBuilder::class, ['siteId' => $layout->site_id, 'layoutId' => $layout->getKey()]);
}

it('saves what is typed in the panel with every Save around a builder that stands in a form', function (string $save, bool $isMoved): void {
    // Bug caught: somebody typed a heading in the panel and pressed the form's Save. It said "Saved", and the heading was gone with the page.
    ['layout' => $layout, 'welcome' => $welcome, 'reviews' => $reviews] = savedPage();
    $editor = builderInAForm($layout);
    if ($isMoved) {
        $editor->call('moveWidgetDown', 'main', 0);
    }

    $editor->call('openInspectorWidget', 'main', $isMoved ? 1 : 0)->set(typedHeading($welcome), 'Open all summer');

    match ($save) {
        'the form' => $editor->dispatch('save-layout', withNotifications: true),
        'the toolbar' => $editor->callAction('saveLayout'),
        default => $editor->call('saveOutsideThePageDraft'),
    };

    $editor->assertHasNoErrors()->assertSet('layoutModified', false);
    expect(savedHeading($welcome))->toBe('Open all summer')
        ->and(savedOrder($layout))->toBe($isMoved ? [$reviews->key, $welcome->key] : [$welcome->key, $reviews->key]);
})->with(['the form', 'the toolbar', 'the keyboard'])->with(['a widget was moved too' => true, 'nothing else changed' => false]);

it('says why, and keeps the words, when the form around the builder cannot save the panel', function (): void {
    ['layout' => $layout, 'welcome' => $welcome, 'reviews' => $reviews] = savedPage();

    builderInAForm($layout)->call('moveWidgetDown', 'main', 0)->call('openInspectorWidget', 'main', 1)
        ->set(typedHeading($welcome), 'Open all summer')->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => '']])
        ->dispatch('save-layout', withNotifications: true)
        ->assertHasErrors('inspectorWidgetData.meta.actions.new.url')
        ->assertNotified(__('capell-layout-builder::message.panel_not_saved'))
        ->assertSet(typedHeading($welcome), 'Open all summer')
        ->assertSet('layoutModified', true);

    expect(savedHeading($welcome))->toBe('Come and see us')->and(savedOrder($layout))->toBe([$welcome->key, $reviews->key]);
});

it('lets a role on one site edit and publish there, and refuses it on the other site', function (): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $theirSite = Site::factory()->create();
    $theirLayout = Layout::factory()->site($theirSite)->create(['containers' => ['main' => ['widgets' => []]]]);
    $theirs = Page::factory()->create(['site_id' => $theirSite->id, 'layout_id' => $theirLayout->id, 'name' => 'Theirs', 'visible_from' => now()->subDay()]);
    savingRole(Site::query()->findOrFail($page->site_id), RoleTemplate::Editor);

    Livewire::test(VisualEditorPage::class, ['record' => $page->getKey()])->assertSuccessful();
    savingEditorWithUnsaved($page, $welcome)->callAction('savePage')->assertHasNoErrors();
    expect(savedHeading($welcome))->toBe('Open all summer');

    app()->forgetScopedInstances();
    $before = [$theirs->refresh()->getAttributes(), $theirLayout->refresh()->getAttributes()];
    expect(VisualEditorPage::canAccess(['record' => $theirs]))->toBeFalse();
    $refused = 0;

    foreach ([
        static fn (): Testable => Livewire::test(VisualEditorPage::class, ['record' => $theirs->getKey()])->assertSuccessful(),
        static fn (): Testable => savingEditor($theirs)->assertSuccessful()->callAction('savePage'),
        static fn (): Testable => savingEditor($theirs)->assertSuccessful()->call('savePageByShortcut')->assertSuccessful(),
    ] as $try) {
        try {
            $try();
        } catch (Throwable) {
            $refused++;
        }
    }

    expect($refused)->toBe(3)
        ->and([$theirs->refresh()->getAttributes(), $theirLayout->refresh()->getAttributes()])->toBe($before)
        ->and(PageDraft::query()->count())->toBe(0);
});

it('keeps Structure and Show as rows at hand while the server is at work, as they ask it for nothing', function (): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $html = savingEditorWithUnsaved($page, $welcome)->html();

    foreach (['toggle-structure' => 'toggleStructure', 'show-as-rows' => 'showAsRows'] as $item => $name) {
        // Without a target of its own, any request under way switches a menu item off.
        expect(preg_match('/<button[^>]*data-layout-builder-action="' . $item . '"[^>]*>/', $html, $found))->toBe(1)
            ->and(implode('', $found))->toContain('wire:target="' . $name . '"');
    }
});

it('changes only the end of a page that waits, and moves both dates past the old end', function (): void {
    // Bug caught: the day it goes live stayed the same, which counted as "not changed", so Change was refused.
    ['page' => $page] = savedPage(isLive: false);
    $from = CarbonImmutable::now()->addWeek()->startOfMinute();
    $editor = savingEditor($page)->callAction('schedulePage', ['goes_live_on' => $from->toDateTimeString()])->assertHasNoErrors();

    $editor->callAction('schedulePage', ['goes_live_on' => $from->toDateTimeString(), 'comes_down_on' => $from->addDay()->toDateTimeString()])->assertHasNoErrors();
    expect($page->refresh()->visible_from?->equalTo($from))->toBeTrue()
        ->and($page->visible_until?->equalTo($from->addDay()))->toBeTrue();

    $editor->callAction('schedulePage', ['goes_live_on' => $from->addMonth()->toDateTimeString(), 'comes_down_on' => $from->addMonths(2)->toDateTimeString()])->assertHasNoErrors();
    expect($page->refresh()->visible_from?->equalTo($from->addMonth()))->toBeTrue()
        ->and($page->visible_until?->equalTo($from->addMonths(2)))->toBeTrue();
});

it('gives a draft no date while it would replace what somebody changed on the live page since', function (): void {
    // Bug caught: the date was taken, and at that time the draft did not go live, with nobody there to answer.
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    savingEditor($page)->call('openInspectorWidget', 'main', 0)->set(typedHeading($welcome), 'Open all summer')->callAction('savePageAsDraft');
    $welcome->translations()->sole()->update(['title' => 'Closed on Monday']);

    savingEditor($page)->callAction('schedulePage', ['goes_live_on' => now()->addWeek()->toDateTimeString()])->assertNotified();

    expect(PageDraft::of($page)?->goes_live_at)->toBeNull()
        ->and(json_encode(PageDraft::of($page)?->parts))->toContain('Open all summer')
        ->and(savedHeading($welcome))->toBe('Closed on Monday');
});

it('saves what is typed in a tab that was open before the update', function (): void {
    // Bug caught: such a tab does not say what its panel was filled with, so Save said "Saved" and left the words out.
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $opened = (array) savingEditor($page)->call('openInspectorWidget', 'main', 0)->__get('snapshot');
    $snapshot = Arr::except($opened, ['data.panelFilled', 'data.saveQuestion', 'data.restOfDraftPrint', 'checksum']);
    $snapshot['checksum'] = Checksum::generate($snapshot);
    app()->forgetScopedInstances();

    Livewire::update($snapshot, [typedHeading($welcome) => 'Open all summer'], [['method' => 'savePageByShortcut', 'params' => [], 'path' => '']]);

    expect(savedHeading($welcome))->toBe('Open all summer');
});

it('makes no draft of the panel when somebody may not save the layout that goes with it', function (): void {
    // Bug caught: it said that nothing was saved, and the words of the panel became a draft for everybody.
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $editor = savingEditorWithUnsaved($page, $welcome);
    Layout::updating(static function (Layout $changed): void {
        throw_if($changed->isDirty('containers'), AuthorizationException::class, 'Not your layout.');
    });

    $editor->callAction('savePage')->assertNotified('Not your layout.')
        ->assertSet(typedHeading($welcome), 'Open all summer')->assertSet('layoutModified', true);

    expect(PageDraft::query()->count())->toBe(0)->and(savedHeading($welcome))->toBe('Come and see us');
});

it('says when a draft with a date goes live after it is saved', function (): void {
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $at = now()->addWeek()->startOfHour()->toImmutable();
    $editor = savingEditorWithUnsaved($page, $welcome)->callAction('schedulePage', ['goes_live_on' => $at->toDateTimeString()])->assertNotified(__('capell-admin::page_saving.scheduled'));

    $editor->call('openInspectorWidget', 'main', 0)->set(typedHeading(Widget::query()->where('name', 'What people say')->sole()), 'Said by everyone')->callAction('savePageDraft')
        ->assertNotified(__('capell-admin::page_saving.dated_draft_saved', ['date' => SavingMoment::say($at, ScheduleTime::zoneFor($page))]));

    expect(PageDraft::of($page)?->goes_live_at?->equalTo($at))->toBeTrue();
});

/**
 * A page that nobody sees yet, with the day it goes live.
 *
 * @return array{page: Page, layout: Layout, welcome: Widget, reviews: Widget}
 */
function savedPageWithDate(CarbonImmutable $at): array
{
    $fixture = savedPage(isLive: false);
    savingEditor($fixture['page'])->callAction('schedulePage', ['goes_live_on' => $at->toDateTimeString()])->assertHasNoErrors();

    return $fixture;
}

it('takes what somebody who may publish saves as a draft along to the date of the page', function (): void {
    // Bug caught: the words stayed in the draft, and at its time the page went live with the older ones.
    $at = now()->addWeek()->startOfHour()->toImmutable();
    ['page' => $page, 'layout' => $layout, 'welcome' => $welcome, 'reviews' => $reviews] = savedPageWithDate($at);
    savingRole(Site::query()->findOrFail($page->site_id), RoleTemplate::Editor);

    savingEditorWithUnsaved($page, $welcome)->callAction('savePageDraft')->assertHasNoErrors()
        ->assertNotified(__('capell-admin::page_saving.dated_draft_saved', ['date' => SavingMoment::say($at, ScheduleTime::zoneFor($page))]));

    expect(savedHeading($welcome))->toBe('Open all summer')
        ->and(savedOrder($layout))->toBe([$reviews->key, $welcome->key])
        ->and(PageDraft::of($page))->toBeNull()
        ->and($page->refresh()->visible_from?->equalTo($at))->toBeTrue()
        ->and($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::scheduled);
});

it('asks before a saved draft of a page with a date changes other pages at once', function (): void {
    $at = now()->addWeek()->startOfHour()->toImmutable();
    ['page' => $page, 'layout' => $layout, 'welcome' => $welcome] = savedPageWithDate($at);
    savedPageOn($layout, Language::query()->firstOrFail(), 'Second page', 'second');

    $editor = savingEditorWithUnsaved($page, $welcome)->callAction('savePageDraft')
        ->assertActionMounted('answerSaveQuestion')->assertMountedActionModalSee('Second page');
    expect(savedHeading($welcome))->toBe('Come and see us')->and(PageDraft::query()->count())->toBe(0);

    $editor->callMountedAction()->assertHasNoErrors();
    expect(savedHeading($welcome))->toBe('Open all summer')
        ->and($page->refresh()->visible_from?->equalTo($at))->toBeTrue();
});

it('puts nothing in a page with a date for somebody who may not publish it, and says that it goes live without', function (string $locale): void {
    // Bug caught: it said only "Draft saved", and at its time the page went live with the older words.
    $at = now()->addWeek()->startOfHour()->toImmutable();
    ['page' => $page, 'layout' => $layout, 'welcome' => $welcome, 'reviews' => $reviews] = savedPageWithDate($at);
    savingRole(Site::query()->findOrFail($page->site_id), RoleTemplate::Author);
    app()->setLocale($locale);

    $sentence = __('capell-layout-builder::message.draft_misses_page_date', ['date' => SavingMoment::say($at, ScheduleTime::zoneFor($page))]);
    expect($sentence)->toContain($locale === 'de' ? 'ohne diese Änderungen online' : 'without these changes');
    savingEditorWithUnsaved($page, $welcome)->callAction('savePageDraft')->assertHasNoErrors()->assertNotified($sentence);

    $this->travelTo($at->addMinute());
    PublishDuePageDraftsAction::run();
    expect(savedHeading($welcome))->toBe('Come and see us')
        ->and(savedOrder($layout))->toBe([$welcome->key, $reviews->key])
        ->and($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and(json_encode(PageDraft::of($page)?->parts))->toContain('Open all summer');
})->with(['en', 'de']);

it('makes a page a draft again when it is unpublished, asked once, and only for somebody who may publish it', function (): void {
    // Bug caught: Unpublish in the visual editor ended the page. It said "Not live" where the page form makes a draft of it.
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $page->forceFill(['visible_until' => now()->addMonth()])->saveQuietly();
    $editor = savingEditor($page)->mountAction('unpublishPage')
        ->assertMountedActionModalSee(__('capell-admin::page_saving.unpublish_body'));
    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);

    $editor->callMountedAction()->assertHasNoErrors()->assertActionNotMounted()
        ->assertNotified(__('capell-admin::message.unpublished_notification'))
        ->assertActionVisible('publishPage')->assertActionHidden('savePage')->assertActionHidden('unpublishPage');
    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)
        ->and($page->visible_until)->toBeNull()
        ->and(savedHeading($welcome))->toBe('Come and see us');

    // And back: Publish shows it to visitors again, with no old end left on it.
    $editor->callAction('publishPage')->assertHasNoErrors();
    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and($page->visible_until)->toBeNull();

    // Somebody who may edit and not publish gets no such entry, and a page opened while they still might is not taken down.
    $open = savingEditor($page)->mountAction('unpublishPage');
    savingRole(Site::query()->findOrFail($page->site_id), RoleTemplate::Author);
    savingEditor($page)->assertActionHidden('unpublishPage');
    $open->callMountedAction();
    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);
});

it('takes the date off the draft of a page that is unpublished', function (): void {
    // Bug caught: the date stayed, and when it came somebody was told that the draft had failed to go live.
    ['page' => $page, 'welcome' => $welcome] = savedPage();
    $editor = savingEditorWithUnsaved($page, $welcome)->callAction('schedulePage', ['goes_live_on' => now()->addWeek()->toDateTimeString()])->assertHasNoErrors();
    expect(PageDraft::of($page)?->goes_live_at)->not->toBeNull();

    $editor->callAction('unpublishPage')->assertHasNoErrors();

    expect($page->refresh()->publishVisibilityState())->not->toBe(PublishVisibilityStateEnum::published)
        ->and(PageDraft::of($page)?->goes_live_at)->toBeNull()
        ->and(PageDraft::of($page)?->scheduled_by)->toBeNull()
        ->and(json_encode(PageDraft::of($page)?->parts))->toContain('Open all summer');
});

it('keeps a saved draft beside a page with a date while a colleague changed the draft in the page form', function (): void {
    // Otherwise it is refused with the advice to choose Save draft, or words nobody here has seen go live at the date.
    $at = now()->addWeek()->startOfHour()->toImmutable();
    ['page' => $page, 'welcome' => $welcome] = savedPageWithDate($at);
    $mine = savingEditor($page)->call('openInspectorWidget', 'main', 0);
    SavePageDraftAction::run($page, auth()->user(), ['form' => ['name' => 'A name nobody here has seen']], null);

    $mine->set(typedHeading($welcome), 'Mine')->callAction('savePageDraft')->assertHasNoErrors()
        ->assertNotified(__('capell-layout-builder::message.draft_misses_page_date', ['date' => SavingMoment::say($at, ScheduleTime::zoneFor($page))]));

    expect(savedHeading($welcome))->toBe('Come and see us')
        ->and(array_keys(PageDraft::of($page)->parts ?? []))->toEqualCanonicalizing(['form', EditorDraftPart::KEY]);
});
