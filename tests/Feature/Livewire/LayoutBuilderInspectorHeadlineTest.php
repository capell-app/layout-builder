<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Events\PageSaved;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Actions\CreateHeroWidgetAction;
use Capell\LayoutBuilder\Exceptions\PageHeadlineNotSavedException;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasDraftStore;
use Capell\LayoutBuilder\Support\Canvas\UnsavedPanelValues;
use Capell\LayoutBuilder\Support\PageHeadline;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/**
 * A home page whose Hero shows `hero_title` as its heading, with a paragraph (`hero`) below it.
 *
 * @param  array<string, mixed>  $meta  replaces the stored hero_title and hero when given
 * @return array{Page, Translation, Widget, Widget, Testable}
 */
function headlineFixture(array $meta = [], bool $withBlueprint = false, bool $live = false, ?bool $heroTitled = null): array
{
    $site = Site::factory()->withTranslations()->createOne();
    // Core's --demo Hero has no title of its own when the page has no hero_title, so by default the fixture matches.
    $heroTitled ??= ! array_key_exists('hero_title', $meta) || $meta['hero_title'] !== null;
    $heroWidget = $withBlueprint
        ? CreateHeroWidgetAction::run(label: 'Hero')
        : Widget::factory()->create(['key' => 'hero', 'name' => 'Hero']);
    $quote = Widget::factory()->create(['key' => 'quote', 'name' => 'Customer quote']);

    foreach ([$heroWidget, $quote] as $widget) {
        Translation::factory()->translatable($widget)->create([
            'language_id' => $site->language_id,
            'title' => $widget->is($heroWidget) && ! $heroTitled ? '' : $widget->name,
        ]);
    }

    $layout = Layout::factory()->site($site)->create(['containers' => [
        'main' => ['widgets' => [
            ['widget_key' => 'hero', 'occurrence' => 1],
            ['widget_key' => 'quote', 'occurrence' => 1],
        ]],
    ]]);
    $page = Page::factory()->for($site)->createOne(['layout_id' => $layout->getKey(), ...($live ? ['visible_from' => now()->subDay(), 'visible_until' => null] : [])]);
    $translation = Translation::factory()->translatable($page)->create([
        'language_id' => $site->language_id,
        'title' => 'Capell Demo',
        // A null leaves the key out, as Core's page creator does for a hero_title.
        'meta' => array_filter(['slug' => '/', 'hero' => '<p>Shape this page around your content.</p>', 'hero_title' => 'Welcome to Capell Demo', ...$meta], static fn (mixed $value): bool => $value !== null),
    ]);

    return [$page, $translation, $heroWidget, $quote, headlineEditor($page)];
}

function headlineEditor(Page $page): Testable
{
    return Livewire::test(LayoutBuilder::class, [
        'siteId' => $page->site_id,
        'layoutId' => $page->layout_id,
        'pageId' => $page->getKey(),
        'pageClass' => Page::class,
    ]);
}

function headlineHeroMeta(Translation $translation, string $key): mixed
{
    $meta = $translation->refresh()->meta;

    return is_array($meta) ? ($meta[$key] ?? null) : null;
}

function headlineText(Translation $translation): mixed
{
    return headlineHeroMeta($translation, 'hero_title');
}

function headlineCanvasVersion(Testable $component): string
{
    $builder = $component->instance();
    $query = [];

    if ($builder instanceof LayoutBuilder) {
        parse_str((string) parse_url((string) $builder->canvasFrameUrl(), PHP_URL_QUERY), $query);
    }

    $version = $query['v'] ?? '';

    return is_string($version) ? $version : '';
}

function headlineInputCount(Testable $component): int
{
    return new RenderedHtml($component->html())->count('//input[@*[name()="wire:model" and contains(., "page_headline") and not(contains(., "page_headline_"))]]');
}

function headlineFor(Testable $component): PageHeadline
{
    $builder = $component->instance();
    assert($builder instanceof LayoutBuilder);

    return new PageHeadline($builder);
}

/**
 * A person with only these permissions on the site, as a role would give them.
 *
 * @param  list<string>  $permissions  Shield permission keys
 */
function headlineRoleEditor(Page $page, array $permissions): User
{
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    Permission::findOrCreate(CapellPermission::PublishPage->name());

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $role = Role::findOrCreate('headline-contributor-' . count($permissions));
    $role->syncPermissions($permissions);

    $site = Site::query()->findOrFail($page->site_id);

    /** @var User $editor */
    $editor = test()->createUser();
    $editor->assignRoleForSite($site, $role->name);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);

    return $editor;
}

/** A person who can edit the page and its layout but whose changes to a live page go to review. */
function headlineReviewEditor(Page $page): User
{
    // An installed handler that stages page edits for review, such as Publishing Studio's.
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stageForReview(): bool
        {
            return true;
        }
    });

    return headlineRoleEditor($page, [
        headlineShieldPermission('view', 'Page'),
        headlineShieldPermission('update', 'Page'),
        headlineShieldPermission('update', 'Layout'),
    ]);
}

function headlineShieldPermission(string $affix, string $subject): string
{
    $permissions = Utils::getConfig()->permissions;

    return FilamentShield::defaultPermissionKeyBuilder(affix: $affix, separator: $permissions->separator, subject: $subject, case: $permissions->case);
}

it('shows the heading the Hero displays in its panel and saves a new one onto the page', function (): void {
    // Bug caught: a new user opens the Hero widget in the visual editor and finds no way to change the heading they can see.
    [, $translation, , , $component] = headlineFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->assertSet('inspectorWidgetData.page_headline', 'Welcome to Capell Demo')
        ->set('inspectorWidgetData.page_headline', 'Hello & welcome')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors()
        ->assertSet('inspectorWidgetData.page_headline', 'Hello & welcome');

    // The paragraph under the heading and the rest of the page's meta are not touched.
    expect(headlineText($translation))->toBe('Hello & welcome')
        ->and(headlineHeroMeta($translation, 'hero'))->toBe('<p>Shape this page around your content.</p>')
        ->and(headlineHeroMeta($translation, 'slug'))->toBe('/');
});

it('shows and saves the headline for a hero that has the Hero blueprint too', function (): void {
    // Bug caught: the field exists only for plain widgets, so the seeded Hero blueprint still shows only Action.
    [, $translation, , , $component] = headlineFixture(withBlueprint: true);

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->assertSet('inspectorWidgetData.page_headline', 'Welcome to Capell Demo')
        ->set('inspectorWidgetData.page_headline', 'Blueprint hero')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect(headlineText($translation))->toBe('Blueprint hero');
});

it('puts the headline field in the panel, ahead of the widget fields', function (): void {
    // Bug caught: the field is built but never drawn, or is drawn after the closed groups where a new user will not look.
    [, , , , $component] = headlineFixture();

    $document = new RenderedHtml($component->call('openInspectorWidget', 'main', 0)->html());
    $form = '//form[@data-layout-builder-surface="inspector-fields"]';

    $field = '//input[@*[name()="wire:model" and contains(., "inspectorWidgetData.page_headline") and not(contains(., "page_headline_"))]]';

    expect($document->count($form . $field))->toBe(1)
        ->and($document->count($form . '//label[@for="inspectorWidgetForm.page_headline"][contains(., "' . __('capell-layout-builder::form.page_headline') . '")]'))->toBe(1)
        ->and($document->count($form . $field . '/following::*[@data-layout-builder-surface="inspector-group"]'))->toBeGreaterThan(0);
});

it('leaves the stored heading alone when the headline is left as it was or cleared', function (?string $submitted): void {
    // Bug caught: the field is required, so a user who only wants to change a button cannot save the panel at all.
    [, $translation, , , $component] = headlineFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.page_headline', $submitted ?? 'Welcome to Capell Demo')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors()
        ->assertNotified(__('capell-layout-builder::message.widget_updated'));

    expect(headlineText($translation))->toBe('Welcome to Capell Demo');
})->with([
    'left as it was' => [null],
    'cleared' => [''],
    'spaces only' => ['   '],
]);

it('offers no headline when the page has no heading and no single plain paragraph, and still saves the panel', function (array $meta): void {
    // Bug caught: the field edits text the Hero never shows as its heading, or blocks Save on a page with nothing to edit.
    [, $translation, , , $component] = headlineFixture(['hero_title' => null, ...$meta]);
    $before = $translation->refresh()->meta;

    $component->call('openInspectorWidget', 'main', 0);

    expect(headlineInputCount($component))->toBe(0);

    $component
        ->call('saveInspectorWidget')
        ->assertHasNoErrors()
        ->assertNotified(__('capell-layout-builder::message.widget_updated'));

    expect($translation->refresh()->meta)->toBe($before);
})->with([
    'rich hero with other tags' => [['hero' => '<p>Welcome to <strong>Capell</strong></p>']],
    'two paragraphs' => [['hero' => '<p>One</p><p>Two</p>']],
    'a paragraph with attributes' => [['hero' => '<p class="lead">Welcome</p>']],
    'an empty paragraph' => [['hero' => '<p></p>']],
    'no hero text' => [['hero' => null]],
]);

it('edits the single plain paragraph Core seeds when the page has no hero_title', function (): void {
    // Bug caught: a fresh install's home page, which has only the seeded paragraph, gets no Headline at all.
    [, $translation, , , $component] = headlineFixture(['hero_title' => null, 'hero' => '<p>Welcome to Capell Demo &amp; friends</p>']);

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->assertSet('inspectorWidgetData.page_headline', 'Welcome to Capell Demo & friends')
        ->set('inspectorWidgetData.page_headline', 'Save <50% & welcome')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect(headlineHeroMeta($translation, 'hero'))->toBe('<p>Save &lt;50% &amp; welcome</p>')
        ->and(array_key_exists('hero_title', (array) $translation->refresh()->meta))->toBeFalse()
        ->and(headlineHeroMeta($translation, 'slug'))->toBe('/');
});

it('offers no headline when the Hero has its own title, so the line under the heading is never edited as the heading', function (): void {
    // Bug caught: a Hero with its own title shows that title as the heading, yet the field edited the paragraph under it.
    [, $translation, $hero, , $component] = headlineFixture(['hero_title' => null, 'hero' => '<p>Shape this page.</p>'], heroTitled: true);
    $before = $translation->refresh()->meta;

    $component->call('openInspectorWidget', 'main', 0);

    expect(headlineInputCount($component))->toBe(0)
        ->and(headlineFor($component)->offeredFor($hero))->toBeFalse();

    $component
        ->set('inspectorWidgetData.page_headline', 'Forged')
        ->set('inspectorWidgetData.page_headline_seen', 'Shape this page.')
        ->call('saveInspectorWidget');

    expect($translation->refresh()->meta)->toBe($before);
});

it('keeps a "<" in a saved hero_title whole', function (): void {
    // Bug caught: tags were stripped from the submitted text, so "Save <50% now" was saved as "Save".
    [, $translation, , , $component] = headlineFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.page_headline', 'Save <50% now')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect(headlineText($translation))->toBe('Save <50% now');
});

it('edits hero_title only when the page has both hero_title and a hero paragraph', function (): void {
    // Bug caught: the field rewrites the paragraph the Hero shows beneath its heading.
    [, $translation, , , $component] = headlineFixture(['hero' => '<p>The paragraph</p>']);

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->assertSet('inspectorWidgetData.page_headline', 'Welcome to Capell Demo')
        ->set('inspectorWidgetData.page_headline', 'Changed')
        ->call('saveInspectorWidget');

    expect(headlineText($translation))->toBe('Changed')
        ->and(headlineHeroMeta($translation, 'hero'))->toBe('<p>The paragraph</p>');
});

it('leaves the stored text byte for byte when the headline is not changed', function (array $meta): void {
    // Bug caught: saving the panel for another reason trims or re-encodes a stored heading that has spaces, entities or a "<".
    [, $translation, , , $component] = headlineFixture($meta);
    $before = $translation->refresh()->meta;

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']])
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect($translation->refresh()->meta)->toBe($before);
})->with([
    'hero_title with spaces and a <' => [['hero_title' => '  Tom <3 Jerry  ']],
    'hero paragraph with entities' => [['hero_title' => null, 'hero' => '<p>Tom &amp; Jerry &#039;s  show</p>']],
]);

it('offers no headline on a widget that is not a hero', function (): void {
    // Bug caught: every widget panel grows a Headline field that writes to the page.
    [, $translation, , , $component] = headlineFixture();

    $component->call('openInspectorWidget', 'main', 1);

    expect(headlineInputCount($component))->toBe(0);

    $component->set('inspectorWidgetData.page_headline', 'Injected')->call('saveInspectorWidget');

    expect(headlineText($translation))->toBe('Welcome to Capell Demo');
});

it('offers no headline on a hero built from its own slides', function (): void {
    // Bug caught: the field edits text the hero does not show, so the canvas never changes.
    [, , $hero, , $component] = headlineFixture();
    WidgetAsset::factory()->create(['widget_id' => $hero->getKey()]);

    $component->call('openInspectorWidget', 'main', 0);

    expect(headlineInputCount($component))->toBe(0);
});

it('offers no headline to someone who may edit the layout but not update the page, and refuses a forged one', function (): void {
    // Bug caught: the Gate that guards a page save is skipped because the write comes from the widget panel.
    [$page, $translation, $hero] = headlineFixture();
    // Nobody sees the page yet, so the widget opens for this person and only the headline is refused.
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->save();
    test()->actingAs(headlineRoleEditor($page, [
        headlineShieldPermission('view', 'Page'),
        headlineShieldPermission('edit_layout', 'Page'),
        headlineShieldPermission('edit_layout', 'Layout'),
    ]));
    $component = headlineEditor($page)->call('openInspectorWidget', 'main', 0);

    expect(headlineInputCount($component))->toBe(0);

    $data = ['page_headline' => 'Forged', 'page_headline_seen' => 'Welcome to Capell Demo'];

    expect(fn (): ?string => headlineFor($component)->requested($hero, $data))->toThrow(AuthorizationException::class)
        ->and(headlineText($translation))->toBe('Welcome to Capell Demo');
});

it('offers no headline while someone else holds the page, and refuses a forged one', function (): void {
    // Bug caught: the page lock that stops a layout save does not stop the headline written to the same page.
    [$page, $translation, $hero, , $component] = headlineFixture();
    ContentLock::query()->delete();
    AcquireContentLockAction::run($page, test()->createUser());
    $component = headlineEditor($page);

    $component->call('openInspectorWidget', 'main', 0);

    expect(headlineInputCount($component))->toBe(0);

    $data = ['page_headline' => 'Forged', 'page_headline_seen' => 'Welcome to Capell Demo'];

    expect(fn (): ?string => headlineFor($component)->requested($hero, $data))->toThrow(PageHeadlineNotSavedException::class)
        ->and(headlineText($translation))->toBe('Welcome to Capell Demo');
});

it('keeps the page unchanged when an editor whose changes go to review saves the Edit widget slide-over', function (): void {
    // Bug caught: the slide-over wrote the page while reading the form, before the review check ran.
    [$page, $translation, , , $component] = headlineFixture(live: true);
    $before = $translation->refresh()->meta;
    $editor = headlineReviewEditor($page);
    test()->actingAs($editor);
    $component = headlineEditor($page);

    $component
        ->callAction(
            TestAction::make('editWidget')->arguments(['containerKey' => 'main', 'widgetIndex' => 0]),
            data: ['page_headline' => 'Not reviewed', 'page_headline_seen' => 'Welcome to Capell Demo'],
        )
        ->assertNotified(__('capell-layout-builder::message.changes_need_review'));

    expect($translation->refresh()->meta)->toBe($before);
});

it('keeps the page unchanged when an editor whose changes go to review saves the panel', function (): void {
    // Bug caught: the panel saved the headline before the review check ran.
    [$page, $translation] = headlineFixture(live: true);
    $before = $translation->refresh()->meta;
    test()->actingAs(headlineReviewEditor($page));

    headlineEditor($page)
        ->call('saveInspectorWidget')
        ->assertNotified(__('capell-layout-builder::message.changes_need_review'));

    expect($translation->refresh()->meta)->toBe($before);
});

it('refuses a heading that changed on the page after the panel was opened, and saves nothing', function (): void {
    // Bug caught: the save compared with the heading read at save time, so it wrote over someone else's newer heading.
    [, $translation, $hero, , $component] = headlineFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.page_headline', 'My heading')
        ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']]);

    $translation->update(['meta' => [...(is_array($translation->meta) ? $translation->meta : []), 'hero_title' => 'Their heading']]);

    $component->call('saveInspectorWidget');

    expect(headlineText($translation))->toBe('Their heading')
        ->and(data_get($hero->refresh(), 'meta.actions'))->toBeEmpty();
});

it('saves no widget translation either when the headline is refused', function (): void {
    // Bug caught: reading the form saved the widget's translations first, so "Nothing was saved" was false.
    [, $translation, $hero, , $component] = headlineFixture();

    $component->call('openInspectorWidget', 'main', 0);
    $translations = $component->get('inspectorWidgetData.translations');
    $key = array_key_first($translations);

    $component
        ->set('inspectorWidgetData.translations.' . $key . '.title', 'Renamed from the panel')
        ->set('inspectorWidgetData.page_headline', 'My heading');

    $translation->update(['meta' => [...(is_array($translation->meta) ? $translation->meta : []), 'hero_title' => 'Their heading']]);

    $component->call('saveInspectorWidget')->assertNotified(__('capell-layout-builder::message.page_headline_not_saved'));

    expect($hero->translations()->firstOrFail()->getAttribute('title'))->toBe('Hero')
        ->and(headlineText($translation))->toBe('Their heading');
});

it('saves no widget translation from the slide-over either when the headline is refused', function (): void {
    // Bug caught: the slide-over saved the widget's translations while reading its form, before the headline was checked.
    [, $translation, $hero, , $component] = headlineFixture();
    $translation->update(['meta' => [...(is_array($translation->meta) ? $translation->meta : []), 'hero_title' => 'Their heading']]);
    $translations = $hero->translations()->get()->map(static fn (Translation $row): array => [...$row->attributesToArray(), 'title' => 'Renamed from the slide-over'])->all();

    $component
        ->callAction(
            TestAction::make('editWidget')->arguments(['containerKey' => 'main', 'widgetIndex' => 0]),
            data: ['page_headline' => 'My heading', 'page_headline_seen' => 'Welcome to Capell Demo', 'translations' => $translations],
        )
        ->assertNotified(__('capell-layout-builder::message.page_headline_not_saved'));

    expect($hero->translations()->firstOrFail()->getAttribute('title'))->toBe('Hero')
        ->and(headlineText($translation))->toBe('Their heading');
});

it('refuses the headline, and saves nothing, when someone takes the page after the panel was opened', function (): void {
    // Bug caught: the headline field vanished from the save without a word once the page was held, so the heading looked saved.
    [$page, $translation, $hero, , $component] = headlineFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.page_headline', 'My heading')
        ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']]);

    ContentLock::query()->delete();
    AcquireContentLockAction::run($page, test()->createUser());

    $component->call('saveInspectorWidget')->assertNotified(__('capell-layout-builder::message.page_headline_not_saved'));

    expect(headlineText($translation))->toBe('Welcome to Capell Demo')
        ->and(data_get($hero->refresh(), 'meta.actions'))->toBeEmpty();
});

it('refuses a forged headline on a page with nothing to edit, and saves nothing', function (): void {
    // Bug caught: a submitted headline for a page that has none is dropped quietly while the rest saves.
    [, $translation, $hero, , $component] = headlineFixture(['hero_title' => null, 'hero' => '<p>One</p><p>Two</p>']);
    $before = $translation->refresh()->meta;

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.page_headline', 'Injected')
        ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']])
        ->call('saveInspectorWidget')
        ->assertNotified(__('capell-layout-builder::message.page_headline_not_saved'));

    expect(data_get($hero->refresh(), 'meta.actions'))->toBeEmpty()
        ->and($translation->refresh()->meta)->toBe($before);
});

it('records a page revision when the headline is saved', function (): void {
    // Bug caught: the heading changes without a page version or a PageSaved event, so history and caches never hear of it.
    [$page, , , , $component] = headlineFixture();
    $saved = 0;
    Event::listen(PageSaved::class, function () use (&$saved): void {
        $saved++;
    });
    $revisions = PageRevision::query()->where('page_uuid', $page->uuid)->count();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.page_headline', 'A new headline')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect($saved)->toBe(1)
        ->and(PageRevision::query()->where('page_uuid', $page->uuid)->count())->toBeGreaterThan($revisions);
});

it('saves the page and the widget together or neither', function (): void {
    // Bug caught: the page keeps the new heading although the widget save failed, or the other way round.
    [, $translation, $hero, , $component] = headlineFixture();
    Event::listen(PageSaved::class, static function (): never {
        throw new RuntimeException('The page save failed.');
    });

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.page_headline', 'A new headline')
        ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']]);

    expect(fn () => $component->call('saveInspectorWidget'))->toThrow(RuntimeException::class);

    expect(headlineText($translation))->toBe('Welcome to Capell Demo')
        ->and(data_get($hero->refresh(), 'meta.actions'))->toBeEmpty();
});

it('edits and offers the heading in the language the canvas draws, never another', function (): void {
    // Bug caught: with no translation in the site's language the field showed and rewrote another language's heading.
    [$page, $translation, , , $component] = headlineFixture();
    $other = Translation::factory()->translatable($page)->create([
        'language_id' => Language::factory()->create()->getKey(),
        'title' => 'Capell Demo (other)',
        'meta' => ['slug' => '/other', 'hero_title' => 'Other language heading'],
    ]);

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->assertSet('inspectorWidgetData.page_headline', 'Welcome to Capell Demo')
        ->set('inspectorWidgetData.page_headline', 'Site language heading')
        ->call('saveInspectorWidget');

    expect(headlineText($translation))->toBe('Site language heading')
        ->and(headlineText($other))->toBe('Other language heading');

    $translation->delete();
    $component->call('closeInspectorWidget')->call('openInspectorWidget', 'main', 0);

    expect(headlineInputCount($component))->toBe(0);
});

it('saves the headline from the Edit widget slide-over as well', function (): void {
    // Bug caught: the panel gets the field but the canvas's own Edit button opens a form that still shows only Action.
    [, $translation, , , $component] = headlineFixture();

    $component
        ->callAction(
            TestAction::make('editWidget')->arguments(['containerKey' => 'main', 'widgetIndex' => 0]),
            data: ['page_headline' => 'From the slide-over', 'page_headline_seen' => 'Welcome to Capell Demo'],
        )
        ->assertHasNoActionErrors();

    expect(headlineText($translation))->toBe('From the slide-over');
});

it('refreshes an open panel when the same widget is saved from the slide-over', function (): void {
    // Bug caught: the panel keeps the values it opened with, and its own Save later writes them back over the slide-over's.
    [, , , , $component] = headlineFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->callAction(
            TestAction::make('editWidget')->arguments(['containerKey' => 'main', 'widgetIndex' => 0]),
            data: ['page_headline' => 'From the slide-over', 'page_headline_seen' => 'Welcome to Capell Demo'],
        )
        ->assertSet('inspectorWidgetData.page_headline', 'From the slide-over');
});

it('opens the Edit widget slide-over with a plain note and no Blueprint line', function (): void {
    // Bug caught: the slide-over opens with "Blueprint: Hero" run into a sentence about every occurrence.
    [, , , , $component] = headlineFixture();

    $component->mountAction(TestAction::make('editWidget')->arguments(['containerKey' => 'main', 'widgetIndex' => 0]));

    $builder = $component->instance();
    $description = $builder instanceof LayoutBuilder ? $builder->getMountedAction()?->getModalDescription() : null;
    $description = $description instanceof Htmlable ? $description->toHtml() : (string) $description;

    expect((string) $description)->toContain(__('capell-layout-builder::message.edit_widget_linked'));
    expect($description)->not->toContain('Blueprint');
});

it('moves the canvas address after a panel save so the frame loads the new text', function (): void {
    // Bug caught: the canvas frame reloads only when the layout changes, so a saved widget change stays invisible.
    [, , $hero, , $component] = headlineFixture();

    $before = headlineCanvasVersion($component);

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']])
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect(data_get($hero->refresh(), 'meta.actions.0.label'))->toBe('Book')
        ->and($before)->not->toBe('')
        ->and(headlineCanvasVersion($component))->not->toBe($before);
});

it('moves the canvas address after a headline-only save', function (): void {
    // Bug caught: only the widget's own fields refresh the canvas, so a new headline looks lost.
    [, , , , $component] = headlineFixture();

    $before = headlineCanvasVersion($component);

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.page_headline', 'A new headline')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect(headlineCanvasVersion($component))->not->toBe($before);
});

it('moves the canvas address after a heading typed onto the canvas', function (): void {
    // Bug caught: the same stale canvas after the in-canvas heading edit.
    [, , $hero, , $component] = headlineFixture();

    $before = headlineCanvasVersion($component);

    $component
        ->call('saveCanvasWidgetHeading', 'main', 0, $hero->getKey(), 'Summer is here')
        ->assertReturned(true);

    expect(headlineCanvasVersion($component))->not->toBe($before);
});

it('keeps the canvas address steady while nothing is saved', function (): void {
    // Bug caught: a moving address on every render makes the frame reload constantly.
    [, , , , $component] = headlineFixture();

    $before = headlineCanvasVersion($component);
    $component->call('openInspectorWidget', 'main', 0)->call('closeInspectorWidget');

    expect(headlineCanvasVersion($component))->toBe($before);
});

it('words the shared widget note without jargon', function (): void {
    // Bug caught: the panel tells a new user about "occurrences" they have never heard of.
    expect(__('capell-layout-builder::message.edit_widget_linked'))
        ->not->toContain('occurrence')
        ->not->toContain('Blueprint');
});

it('draws a headline that is only typed on a copy of the page words, and writes nothing', function (): void {
    // Bug caught: the Hero's heading is the page's own, so it would not follow the panel, or typing would store it.
    [, $translation, , , $component] = headlineFixture();
    headlineCanvasVersion($component);

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.page_headline', 'Typed headline')
        ->call('drawInspector', false, true)
        ->assertHasNoErrors();

    $token = $component->get('canvasDraftToken');
    $values = resolve(LayoutCanvasDraftStore::class)->typed(is_string($token) ? $token : '')['values'];
    $drawn = new UnsavedPanelValues($values)->pageWords($translation->refresh());

    expect($drawn?->meta['hero_title'] ?? null)->toBe('Typed headline')
        ->and($drawn?->meta['hero'] ?? null)->toBe('<p>Shape this page around your content.</p>')
        ->and($drawn?->exists)->toBeFalse()
        ->and(headlineText($translation))->toBe('Welcome to Capell Demo');
});

it('gives the headline of a Hero a formatted form, through the same window as the page title', function (): void {
    [, $translation, , , $component] = headlineFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->callAction(
            TestAction::make('editHeadingAsHtml')->schemaComponent('page_headline', 'inspectorWidgetForm'),
            ['html' => 'Welcome to <em onclick="alert(1)">Capell</em> <span class="accent" style="color:red">Demo</span><script>alert(1)</script>'],
        )
        ->assertHasNoErrors()
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect(headlineHeroMeta($translation, 'hero_title_html'))->toBe('Welcome to <em>Capell</em> <span class="accent">Demo</span>')
        ->and(headlineText($translation))->toBe('Welcome to Capell Demo')
        ->and(headlineHeroMeta($translation, 'hero'))->toBe('<p>Shape this page around your content.</p>');
});

it('keeps the formatted headline when only the plain words change, and takes it away when asked', function (): void {
    [, $translation, , , $component] = headlineFixture(['hero_title_html' => 'Welcome to <em>Capell</em> Demo']);

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.page_headline', 'Hello')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect(headlineText($translation))->toBe('Hello')
        ->and(headlineHeroMeta($translation, 'hero_title_html'))->toBe('Welcome to <em>Capell</em> Demo');

    $component
        ->callAction(TestAction::make('useNewTitle')->schemaComponent('page_headline', 'inspectorWidgetForm'))
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect(headlineText($translation))->toBe('Hello')
        ->and(headlineHeroMeta($translation, 'hero_title_html'))->toBeNull();
});

it('refuses a formatted headline over one that somebody else changed meanwhile, or from a person who may not change the page', function (): void {
    [$page, $translation, $hero, , $component] = headlineFixture(live: true);
    $asked = ['page_headline_html' => '<em>Mine</em>', 'page_headline_html_seen' => null];

    expect(headlineFor($component)->requestedFormatted($hero, $asked))->toBe('<em>Mine</em>');

    $translation->update(['meta' => [...(array) $translation->meta, 'hero_title_html' => '<b>Theirs</b>']]);

    expect(fn (): ?string => headlineFor($component)->requestedFormatted($hero, $asked))->toThrow(PageHeadlineNotSavedException::class);

    test()->actingAs(headlineReviewEditor($page));

    expect(fn (): ?string => headlineFor($component)->requestedFormatted($hero, ['page_headline_html' => '<em>Mine</em>', 'page_headline_html_seen' => '<b>Theirs</b>']))
        ->toThrow(AuthorizationException::class)
        ->and(headlineHeroMeta($translation, 'hero_title_html'))->toBe('<b>Theirs</b>');
});

it('offers no formatted form where the heading is the paragraph of a new page', function (): void {
    [, , $hero, , $component] = headlineFixture(['hero_title' => null]);

    $component->call('openInspectorWidget', 'main', 0);

    expect(headlineFor($component)->mayBeFormatted($hero))->toBeFalse()
        ->and($component->html())->not->toContain('editHeadingAsHtml');
});
