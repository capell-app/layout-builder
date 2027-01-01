<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm as ItemForm;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(fn () => ItemForm::useSitePermissions());
afterEach(fn () => ItemForm::forgetSitePermissions());

$path = static function (Testable $panel): string {
    $translations = (array) data_get($panel->get('inspectorWordsData'), 'asset.translations');
    throw_if($translations === [], RuntimeException::class, 'The panel holds no words.');

    return 'inspectorWordsData.asset.translations.' . array_key_first($translations) . '.title';
};

$editorOfSections = [['publish', 'Page'], ['update', 'Section']];

$panel = static function (Page $page): Testable {
    $builder = ItemForm::builder($page)->call('openInspectorWidget', 'main', 0)->assertOk();
    throw_if($builder->get('inspectorWidgetId') === null, RuntimeException::class, 'The panel did not open.');

    return $builder;
};

$withoutDrafts = static function (): void {
    CapellCore::forcePackageInstalled('capell-app/publishing-studio', false);
};

it('offers no words of a section the person may only view', function () use ($panel, $withoutDrafts): void {
    $withoutDrafts();
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    ItemForm::actAs(test()->createUser(), $site, [['publish', 'Page']]);

    $panel($page)
        ->assertSetStrict('inspectorAssetIndex', null)
        ->call('showInspectorAsset', 0)
        ->assertSetStrict('inspectorAssetIndex', null)
        ->call('showInspectorWords', 'Live title')
        ->assertSetStrict('inspectorAssetIndex', null)
        ->assertSet('inspectorWordsData', null);
});

it('refuses a save once the person may no longer change the section', function () use ($panel, $path, $withoutDrafts, $editorOfSections): void {
    $withoutDrafts();
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    $editor = test()->createUser();
    ItemForm::actAs($editor, $site, $editorOfSections);
    $before = ItemForm::storedWords($section);

    $open = $panel($page)->assertSetStrict('inspectorAssetIndex', 0);
    $open->set($path($open), 'Typed');

    ItemForm::actAs($editor, $site, [['publish', 'Page']]);
    $open->call('saveInspectorWords')->assertOk();

    expect(ItemForm::storedWords($section))->toBe($before);
});

it('refuses a request that names another section in the place of the one that is open', function () use ($panel, $path, $withoutDrafts, $editorOfSections): void {
    // Bug caught: the panel saved into whatever section the browser said was there.
    $withoutDrafts();
    $site = Site::factory()->create();
    $shown = ItemForm::section($site);
    $other = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $shown, 'hero');
    ItemForm::actAs(test()->createUser(), $site, $editorOfSections);
    $before = [ItemForm::storedWords($shown), ItemForm::storedWords($other)];

    $open = $panel($page)->assertSetStrict('inspectorAssetIndex', 0);
    $open->set($path($open), 'Typed');

    $assets = $open->get('assets');
    data_set($assets, 'main.0.0.asset_id', $other->getKey());

    expect(fn (): Testable => $open->set('assets', $assets))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and([ItemForm::storedWords($shown), ItemForm::storedWords($other)])->toBe($before);
});

it('leaves a linked page out of the panel, whatever name its row gives the type', function (string $type) use ($panel, $withoutDrafts): void {
    $withoutDrafts();
    $site = Site::factory()->create();
    $linked = ItemForm::linkedPage($site);
    $page = ItemForm::pageShowing($site, $linked, 'links');
    WidgetAsset::query()->where('asset_id', $linked->getKey())->where('asset_type', $linked->getMorphClass())->update(['asset_type' => $type]);
    ItemForm::actAs(test()->createUser(), $site, [['publish', 'Page']]);

    $panel($page)
        ->assertSetStrict('inspectorAssetIndex', null)
        ->call('showInspectorAsset', 0)
        ->assertSet('inspectorWordsData', null);
})->with(['page', Page::class]);

it('keeps a draft out of the public words, and carries on from it', function () use ($panel, $path, $editorOfSections): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    ItemForm::actAs(test()->createUser(), $site, $editorOfSections);
    $before = ItemForm::storedWords($section);

    $open = $panel($page)->assertSee(__('capell-layout-builder::button.save_asset_draft'));
    $open->set($path($open), 'First')->call('saveInspectorWords')->assertHasNoErrors();
    expect($open->get($path($open)))->toBe('First');
    $open->set($path($open), 'Second')->call('saveInspectorWords')->assertHasNoErrors();

    $drafts = ItemForm::drafts($section);

    expect(ItemForm::storedWords($section))->toBe($before)
        ->and($drafts)->toHaveCount(1)
        ->and(ItemForm::title($drafts[0]))->toBe('Second');

    $again = $panel($page);
    expect($again->get($path($again)))->toBe('Second');
});

it('saves the words straight to the site while workspaces are switched off', function () use ($panel, $path, $editorOfSections): void {
    // Bug caught: the panel offered Save draft, and nobody could open or publish what it saved.
    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    $editor = test()->createUser();
    ItemForm::actAs($editor, $site, $editorOfSections);

    $open = $panel($page)
        ->assertSee(__('capell-layout-builder::button.save_changes'))
        ->assertSee(__('capell-layout-builder::message.inspector_words_live'))
        ->assertDontSee(__('capell-layout-builder::button.save_asset_draft'));
    $open->set($path($open), 'Typed')->call('saveInspectorWords')->assertHasNoErrors();

    expect(ItemForm::title($section))->toBe('Typed')
        ->and(ItemForm::drafts($section))->toBe([]);

    $saved = ItemForm::storedWords($section);
    $open->set($path($open), 'Not allowed');
    ItemForm::actAs($editor, $site, [['publish', 'Page']]);
    $open->call('saveInspectorWords')->assertOk();

    expect(ItemForm::storedWords($section))->toBe($saved);
});

it("does not put old text over a colleague's newer text", function (bool $drafts) use ($panel, $path, $withoutDrafts, $editorOfSections): void {
    if (! $drafts) {
        $withoutDrafts();
    }

    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    ItemForm::actAs(test()->createUser(), $site, $editorOfSections);

    $open = $panel($page);
    DB::table('translations')->where('translatable_type', $section->getMorphClass())->where('translatable_id', $section->getKey())
        ->update(['content' => '<p>Newer text</p>']);
    $newer = ItemForm::storedWords($section);

    $open->set($path($open), 'Typed')
        ->call('saveInspectorWords')
        ->assertNotified(__('capell-layout-builder::message.item_changed'));

    expect(ItemForm::storedWords($section))->toBe($newer)
        ->and(ItemForm::drafts($section))->toBe([])
        ->and($open->get($path($open)))->toBe('Typed');
})->with(['with drafts' => true, 'without drafts' => false]);

it('saves nothing from the panel while someone else holds the page', function () use ($panel, $path, $withoutDrafts, $editorOfSections): void {
    $withoutDrafts();
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    $colleague = test()->createUser();
    ItemForm::actAs(test()->createUser(), $site, $editorOfSections);
    $before = ItemForm::storedWords($section);

    $open = $panel($page);
    $open->set($path($open), 'Typed');
    // Opening the editor took the page; the colleague has taken it over since.
    ContentLock::query()->delete();
    AcquireContentLockAction::run($page, $colleague);

    $open->call('saveInspectorWords')
        ->assertNotified(__('capell-layout-builder::message.inspector_words_page_locked'));

    expect(ItemForm::storedWords($section))->toBe($before)
        ->and($open->get($path($open)))->toBe('Typed');
});

it('says when the text is on other pages and when a save is public at once', function () use ($panel, $withoutDrafts, $editorOfSections): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    ItemForm::actAs(test()->createUser(), $site, $editorOfSections);
    $notes = [
        'draft' => __('capell-layout-builder::message.inspector_words_elsewhere_draft'),
        'live' => __('capell-layout-builder::message.inspector_words_elsewhere_live'),
        'public' => __('capell-layout-builder::message.inspector_words_live'),
    ];
    $shown = static fn (Testable $open): array => array_keys(array_filter($notes, static fn (string $note): bool => str_contains($open->html(), $note)));

    expect($shown($panel($page)))->toBe([]);
    ItemForm::pageShowing($site, $section, 'elsewhere');
    expect($shown($panel($page)))->toBe(['draft']);

    $withoutDrafts();
    expect($shown($panel($page)))->toBe(['live']);

    WidgetAsset::query()->where('pageable_id', '!=', $page->getKey())->delete();
    expect($shown($panel($page)))->toBe(['public']);

    Page::query()->whereKey($page->getKey())->update(['visible_from' => now()->addWeek()]);
    expect($shown($panel($page->refresh())))->toBe([]);
});

it('says in the full-screen editor that Save changes other pages at once, and that a draft waits', function () use ($path, $withoutDrafts, $editorOfSections): void {
    // Bug caught: beside the button Save it said that the other pages change when the draft is published.
    $withoutDrafts();
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    ItemForm::pageShowing($site, $section, 'elsewhere');
    ItemForm::actAs(test()->createUser(), $site, $editorOfSections);
    $atOnce = (string) __('capell-layout-builder::message.inspector_words_elsewhere_live');
    $waits = (string) __('capell-layout-builder::message.inspector_words_elsewhere_draft');

    $open = Livewire::test(LayoutBuilder::class, ['layoutId' => $page->layout_id, 'siteId' => $page->site_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => true])
        ->call('openInspectorWidget', 'main', 0)
        ->assertSee($atOnce)
        ->assertDontSee($waits);

    $open->set($path($open), 'Typed')
        ->callAction('savePageAsDraft')
        ->assertSee($waits)
        ->assertDontSee($atOnce);
});

it('counts a shared widget on another page of the layout, or of another layout, as other pages', function () use ($panel, $withoutDrafts): void {
    $withoutDrafts();
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    WidgetAsset::query()->where('asset_id', $section->getKey())->update(['pageable_id' => null, 'pageable_type' => null]);
    test()->actingAsAdmin();
    $elsewhere = __('capell-layout-builder::message.inspector_words_elsewhere_live');

    $panel($page)->assertSetStrict('inspectorAssetIndex', 0)->assertDontSee($elsewhere);

    Page::factory()->create(['site_id' => $site->getKey(), 'layout_id' => $page->layout_id]);
    $panel($page)->assertSee($elsewhere);
});

it('saves no widget settings from the panel while someone else holds the page', function () use ($panel): void {
    $site = Site::factory()->create();
    $page = ItemForm::pageShowing($site, ItemForm::section($site), 'hero');
    test()->actingAsAdmin();

    $open = $panel($page)->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']]);
    ContentLock::query()->delete();
    AcquireContentLockAction::run($page, test()->createUser());

    $open->call('saveInspectorWidget')
        ->assertNotified(__('capell-layout-builder::message.inspector_words_page_locked'));

    expect(data_get(Widget::query()->where('key', 'hero')->sole(), 'meta.actions'))->toBeEmpty();
});

it('saves no words when workspaces were switched on or off after the panel was opened', function (bool $openedOn) use ($panel, $path, $editorOfSections): void {
    // Bug caught: a panel that said "Save draft" changed the public page once workspaces were switched off.
    PublishingStudioSettings::fake(['workspaces_enabled' => $openedOn, 'approvals' => null]);
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    ItemForm::actAs(test()->createUser(), $site, $editorOfSections);
    $before = ItemForm::storedWords($section);

    $open = $panel($page);
    $words = $path($open);
    PublishingStudioSettings::fake(['workspaces_enabled' => ! $openedOn, 'approvals' => null]);

    $open->set($words, 'Typed')
        ->call('saveInspectorWords')
        ->assertNotified(__('capell-layout-builder::message.item_drafts_switched_' . ($openedOn ? 'off' : 'on')));

    expect(ItemForm::storedWords($section))->toBe($before)
        ->and(ItemForm::drafts($section))->toBe([])
        ->and($open->get($words))->toBe('Typed');
})->with(['on to off' => [true], 'off to on' => [false]]);

it('says in the panel that a draft is kept while workspaces are switched off', function () use ($panel, $path, $editorOfSections): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    ItemForm::actAs(test()->createUser(), $site, $editorOfSections);
    $line = __('capell-layout-builder::message.item_draft_out_of_reach');

    $open = $panel($page)->assertDontSee($line);
    $open->set($path($open), 'Draft title')->call('saveInspectorWords')->assertHasNoErrors();

    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    $panel($page)->assertSee($line);
});

it('offers the settings of a widget only to someone who may change them everywhere it shows', function () use ($panel, $path, $withoutDrafts, $editorOfSections): void {
    // Bug caught: the settings could be typed in, and Save then refused them although it had saved the words.
    $withoutDrafts();
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    ItemForm::actAs(test()->createUser(), $site, [...$editorOfSections, ['update', 'Layout']]);
    $note = __('capell-layout-builder::message.inspector_settings_out_of_reach');

    $open = $panel($page)->assertDontSee($note)->assertSee(__('capell-layout-builder::generic.inspector_buttons'));
    expect($open->get('inspectorWidgetData'))->not->toBeNull();
    $open->set($path($open), 'Typed');

    // While the panel is open, a site of someone else starts to use the widget.
    Layout::factory()->create(['site_id' => Site::factory()->create()->getKey(), 'containers' => $page->layout?->containers]);

    $open->call('saveInspector', true, true)->assertForbidden();
    expect(ItemForm::title($section))->toBe('Live title');

    $again = $panel($page)->assertSee($note)->assertSet('inspectorWidgetData', null)->assertSetStrict('inspectorAssetIndex', 0);
    $again->set($path($again), 'Words only')->call('saveInspector', true, false)->assertHasNoErrors();
    expect(ItemForm::title($section))->toBe('Words only');
});

it('keeps the pictures of a section when a draft of its words is published', function () use ($panel, $path, $editorOfSections): void {
    // Bug caught: the draft was saved through the full form, whose picture field the panel never filled, so publishing
    // new words took the picture off the live page.
    Storage::fake('public');
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $section->addMedia(UploadedFile::fake()->image('live.jpg', 40, 40))->toMediaCollection(MediaCollectionEnum::Image->value);
    $section->addMedia(UploadedFile::fake()->image('block.jpg', 40, 40))->toMediaCollection(Section::BLOCK_MEDIA_COLLECTION);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    ItemForm::actAs(test()->createUser(), $site, $editorOfSections);

    $open = $panel($page);
    $open->set($path($open), 'First')->call('saveInspector', true, false)->assertHasNoErrors();
    $open->set($path($open), 'Only new words')->call('saveInspector', true, false)->assertHasNoErrors();

    $pictures = static fn (Section $of): array => $of->media()->orderBy('file_name')->pluck('file_name')->all();
    $drafts = ItemForm::drafts($section);
    expect($drafts)->toHaveCount(1)
        ->and($pictures($drafts[0]))->toBe(['block.jpg', 'live.jpg'])
        ->and(ItemForm::title($section))->toBe('Live title');

    $workspace = Workspace::query()->findOrFail($drafts[0]->workspace_id);
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    resolve(Publisher::class)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true);

    $live = Section::query()->withoutGlobalScopes()->where('uuid', $section->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
    expect(ItemForm::title($live))->toBe('Only new words')
        ->and($pictures($live))->toBe(['block.jpg', 'live.jpg']);
});

it('saves neither the words nor the settings when the words are refused', function (string $why) use ($panel, $path, $withoutDrafts, $editorOfSections): void {
    // Bug caught: the message said nothing was saved, and the settings sent with the words were public.
    if ($why === 'a colleague changed the text') {
        $withoutDrafts();
    }

    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    ItemForm::actAs(test()->createUser(), $site, $editorOfSections);
    $open = $panel($page);

    $why === 'a colleague changed the text'
        ? DB::table('translations')->where('translatable_type', $section->getMorphClass())->where('translatable_id', $section->getKey())->update(['content' => '<p>Newer</p>'])
        : PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);

    $open->set($path($open), 'Typed')
        ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']])
        ->call('saveInspector', true, true)
        ->assertNotified();

    expect(ItemForm::title($section))->toBe('Live title')
        ->and(data_get(Widget::query()->where('key', 'hero')->first(), 'meta.actions'))->toBeEmpty()
        ->and($open->get($path($open)))->toBe('Typed')
        ->and(array_column((array) $open->get('inspectorWidgetData.meta.actions'), 'label'))->toBe(['Book']);
})->with(['a colleague changed the text', 'workspaces were switched off']);

it('says that a section in a separate copy stays shared, which it does', function () use ($path, $withoutDrafts): void {
    // Bug caught: the window said that changes to the copy show nowhere else, and new words were on every other page.
    $withoutDrafts();
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'hero');
    test()->actingAsAdmin();
    $original = Widget::query()->where('key', 'hero')->sole();

    $builder = ItemForm::builder($page)->mountAction('makeIndependentWidgetCopy', ['containerKey' => 'main', 'widgetIndex' => 0]);
    expect(ItemForm::description($builder))->toContain('stays shared')->not->toContain('anywhere else');

    $builder->callMountedAction()->call('openInspectorWidget', 'main', 0)->assertSetStrict('inspectorAssetIndex', 0);
    $builder->set($path($builder), 'Changed in the copy')
        ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']])
        ->call('saveInspector', true, true)
        ->assertHasNoErrors();

    $copy = Widget::query()->whereKey($builder->get('inspectorWidgetId'))->sole();
    expect($copy->is($original))->toBeFalse()
        ->and(data_get($copy, 'meta.actions.0.label'))->toBe('Book')
        ->and(data_get($original->fresh(), 'meta.actions'))->toBeEmpty()
        ->and(ItemForm::title($section))->toBe('Changed in the copy');
});
