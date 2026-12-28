<?php

declare(strict_types=1);

use Capell\ContentSections\Bridges\PublishingStudio\CloneSectionIntoWorkspaceAction;
use Capell\ContentSections\Models\Section;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Support\WidgetItemFormState;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm as ItemForm;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    ItemForm::useSitePermissions();
});

afterEach(function (): void {
    ItemForm::forgetSitePermissions();
});

$editor = [['publish', 'Page'], ['update', 'Section']];

it('does not change or draft an item the person may only view', function (): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, [['publish', 'Page']]);
    $before = ItemForm::storedWords($section);

    $builder = ItemForm::open($page);

    if (ItemForm::isOpen($builder)) {
        $builder->set(ItemForm::words($builder) . '.title', 'Changed')->callMountedAction();
    }

    expect(ItemForm::storedWords($section))->toBe($before)
        ->and(ItemForm::drafts($section))->toBe([]);
});

it('does not change or draft an item without a site that another site shows', function () use ($editor): void {
    $site = Site::factory()->create();
    $section = ItemForm::section(null);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::pageShowing(Site::factory()->create(), $section, 'theirs');
    ItemForm::actAs(test()->createUser(), $site, $editor);
    $before = ItemForm::storedWords($section);

    $builder = ItemForm::open($page);
    $builder->set(ItemForm::words($builder) . '.title', 'Changed')->callMountedAction()->assertForbidden();

    expect(ItemForm::storedWords($section))->toBe($before)
        ->and(ItemForm::drafts($section))->toBe([]);
});

it('says why and writes nothing when the page needs its changes reviewed', function (): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $before = ItemForm::storedWords($section);

    $builder = ItemForm::open($page);
    $builder->set(ItemForm::words($builder) . '.title', 'Changed')->callMountedAction()
        ->assertNotified(PageReviewGuard::canStage($page) ? __('capell-layout-builder::message.changes_need_review') : __('capell-layout-builder::message.changes_need_publish_right'))
        ->assertActionMounted();

    expect(ItemForm::storedWords($section))->toBe($before)
        ->and(ItemForm::drafts($section))->toBe([]);
});

it('says at once that a linked page visitors see needs review, and writes nothing if it went live since', function (bool $liveWhenOpened): void {
    $site = Site::factory()->create();
    $linked = ItemForm::linkedPage($site);
    $page = ItemForm::pageShowing($site, $linked, 'own');
    // The page being edited was never published, so its own changes need no review.
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->saveQuietly();
    $linked->forceFill(['visible_from' => $liveWhenOpened ? now()->subDay() : PublishSentinel::draftValue()])->saveQuietly();
    ItemForm::actAs(test()->createUser(), $site, []);
    $before = ItemForm::storedWords($linked);

    $builder = ItemForm::open($page, 'page');

    if ($liveWhenOpened) {
        $builder->assertNotified(__('capell-layout-builder::message.item_needs_review'));
        expect(ItemForm::isOpen($builder))->toBeFalse();
    } else {
        $linked->forceFill(['visible_from' => now()->subMinute()])->saveQuietly();
        $builder->set(ItemForm::words($builder) . '.title', 'Changed')->callMountedAction()->assertForbidden();
    }

    expect(ItemForm::storedWords($linked))->toBe($before);
})->with(['live when opened' => [true], 'live since' => [false]]);

it('keeps a draft of an item without touching its live words', function () use ($editor): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    AssetAttachment::factory()->related($section)->create();
    Translation::factory()->translatable($section)->for(Language::factory())->create(['title' => ItemForm::OTHER_LANGUAGE_TITLE]);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, $editor);
    $before = ItemForm::storedWords($section);

    $builder = ItemForm::open($page);
    $builder->set(ItemForm::words($builder) . '.title', 'Draft title')
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertDispatched('capell-layout-builder-authoring-saved', status: 'pending_approval');

    $drafts = ItemForm::drafts($section);
    expect($drafts)->toHaveCount(1);
    $words = ItemForm::storedWords($drafts[0]);

    expect(ItemForm::isOpen($builder))->toBeFalse()
        ->and(ItemForm::storedWords($section))->toBe($before)
        ->and(array_column($words, 'title'))->toBe(['Draft title', ItemForm::OTHER_LANGUAGE_TITLE])
        ->and(array_column($words, 'language_id'))->toBe(array_column($before, 'language_id'))
        ->and($words[0]['content'])->toBe($before[0]['content'])
        ->and(ItemForm::meta($drafts[0]))->toEqualCanonicalizing(['summary' => 'Live summary', 'kept' => 'Set elsewhere'])
        ->and($drafts[0]->assets()->count())->toBe(1)
        ->and($section->assets()->count())->toBe(1);
});

it('keeps a draft of a linked page without touching its live words', function (): void {
    $site = Site::factory()->create();
    $linked = ItemForm::linkedPage($site);
    $page = ItemForm::pageShowing($site, $linked, 'own');
    ItemForm::actAs(test()->createUser(), $site, [['publish', 'Page']]);
    // Publishing Studio marks which draft took a copy of the words; the words themselves may not change.
    $live = static fn (): array => array_map(static fn (array $row): array => Arr::except($row, ['shadowed_by_workspace_id']), ItemForm::storedWords($linked));
    $before = $live();

    $builder = ItemForm::open($page, 'page');
    $builder->set(ItemForm::words($builder) . '.title', 'Draft title')->callMountedAction()->assertHasNoErrors();

    $draft = Page::query()->withoutGlobalScopes()->where('uuid', $linked->uuid)->where('workspace_id', '>', 0)->firstOrFail();
    $words = ItemForm::storedWords($draft);

    expect($live())->toBe($before)
        ->and($words)->toHaveCount(1)
        ->and($words[0]['title'])->toBe('Draft title')
        ->and($words[0]['workspace_id'])->toBe($draft->workspace_id);
});

it('sends the person to their open draft of a linked page instead of starting another', function (): void {
    $site = Site::factory()->create();
    $linked = ItemForm::linkedPage($site);
    $page = ItemForm::pageShowing($site, $linked, 'own');
    ItemForm::actAs(test()->createUser(), $site, [['publish', 'Page']]);

    $builder = ItemForm::open($page, 'page');
    $builder->set(ItemForm::words($builder) . '.title', 'Draft title')->callMountedAction()->assertHasNoErrors();
    $workspace = Workspace::query()->firstOrFail();

    $again = ItemForm::open($page, 'page')
        ->assertNotified(__('capell-layout-builder::message.item_has_draft', ['workspace' => $workspace->name]));

    expect(ItemForm::isOpen($again))->toBeFalse()
        ->and(Workspace::query()->count())->toBe(1);
});

it("carries on with the person's open draft of an item", function () use ($editor): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, $editor);
    $before = ItemForm::storedWords($section);

    $builder = ItemForm::open($page);
    $builder->set(ItemForm::words($builder) . '.title', 'Draft title')->callMountedAction()->assertHasNoErrors();

    $again = ItemForm::open($page);
    expect($again->get(ItemForm::words($again) . '.title'))->toBe('Draft title');
    $again->set('mountedActions.0.data.asset.name', 'Draft name')->callMountedAction()->assertHasNoErrors();

    $drafts = ItemForm::drafts($section);

    expect($drafts)->toHaveCount(1)
        ->and(Workspace::query()->count())->toBe(1)
        ->and($drafts[0]->name)->toBe('Draft name')
        ->and(ItemForm::storedWords($drafts[0]))->toHaveCount(1)
        ->and(ItemForm::title($drafts[0]))->toBe('Draft title')
        ->and(ItemForm::storedWords($section))->toBe($before);
});

it('drafts an item in the workspace the person has open', function () use ($editor): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    $user = ItemForm::actAs(test()->createUser(), $site, $editor);
    $workspace = Workspace::factory()->create(['created_by' => $user->getKey()]);
    $live = static fn (): array => array_map(static fn (array $row): array => Arr::except($row, ['shadowed_by_workspace_id']), ItemForm::storedWords($section));
    $before = $live();

    WorkspaceContext::runWith($workspace, function () use ($page): void {
        $builder = ItemForm::open($page);
        $builder->set(ItemForm::words($builder) . '.title', 'Draft title')->callMountedAction()->assertHasNoErrors();
    });

    $drafts = ItemForm::drafts($section);

    expect($live())->toBe($before)
        ->and($drafts)->toHaveCount(1)
        ->and($drafts[0]->workspace_id)->toBe($workspace->id)
        ->and(array_column(ItemForm::storedWords($drafts[0]), 'title'))->toBe(['Draft title']);
});

it('refuses a form that was open before the draft was started', function () use ($editor): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, $editor);

    $older = ItemForm::open($page);
    $newer = ItemForm::open($page);
    $newer->set(ItemForm::words($newer) . '.title', 'Newer')->callMountedAction()->assertHasNoErrors();

    $older->set(ItemForm::words($older) . '.title', 'Older')
        ->callMountedAction()
        ->assertNotified(__('capell-layout-builder::message.item_changed'));

    expect(array_map(ItemForm::title(...), ItemForm::drafts($section)))->toBe(['Newer'])
        ->and(ItemForm::title($section))->toBe('Live title');
});

it("leaves a draft alone once it is someone else's or has gone to review", function (string $case) use ($editor): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, $editor);

    $builder = ItemForm::open($page);
    $builder->set(ItemForm::words($builder) . '.title', 'First draft')->callMountedAction()->assertHasNoErrors();

    if ($case === 'someone else') {
        ItemForm::actAs(test()->createUser(), $site, $editor);
    } else {
        Workspace::query()->firstOrFail()->update(['status' => WorkspaceStatusEnum::InReview]);
    }

    $again = ItemForm::open($page);
    expect($again->get(ItemForm::words($again) . '.title'))->toBe('Live title');
    $again->set(ItemForm::words($again) . '.title', 'Second draft')->callMountedAction()->assertHasNoErrors();

    expect(array_map(ItemForm::title(...), ItemForm::drafts($section)))->toBe(['First draft', 'Second draft']);
})->with(['someone else', 'in review']);

it("keeps the item's pictures on its draft and the live ones in place", function () use ($editor): void {
    Storage::fake('public');
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $section->addMedia(UploadedFile::fake()->image('live.jpg', 40, 40))->toMediaCollection(MediaCollectionEnum::Image->value);
    $block = $section->addMedia(UploadedFile::fake()->image('block.jpg', 40, 40))->toMediaCollection(Section::BLOCK_MEDIA_COLLECTION);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, $editor);

    $builder = ItemForm::open($page);
    $builder->set(ItemForm::words($builder) . '.title', 'Draft title')->callMountedAction()->assertHasNoErrors();

    $names = static fn (Section $item): array => $item->media()->orderBy('id')->pluck('file_name')->all();
    $draft = ItemForm::drafts($section)[0];

    expect($names($section))->toBe(['live.jpg', 'block.jpg'])
        ->and($names($draft))->toBe(['live.jpg', 'block.jpg'])
        ->and($draft->media()->pluck('uuid')->all())->not->toContain($block->uuid);
});

it('puts a new picture on the draft and leaves the live one in place', function () use ($editor): void {
    Storage::fake('public');
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $section->addMedia(UploadedFile::fake()->image('live.jpg', 40, 40))->toMediaCollection(MediaCollectionEnum::Image->value);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, $editor);

    ItemForm::open($page)
        ->set('mountedActions.0.data.asset.image', [UploadedFile::fake()->image('draft.jpg', 40, 40)])
        ->callMountedAction()
        ->assertHasNoErrors();

    $names = static fn (Section $item): array => $item->media()->orderBy('id')->pluck('name')->all();

    expect($names($section))->toBe(['live'])
        ->and($names(ItemForm::drafts($section)[0]))->toBe(['draft']);
});

it("points a form at the copies of an item's pictures and attachments", function (): void {
    Storage::fake('public');
    $section = ItemForm::section(null);
    $attachments = AssetAttachment::factory()->count(2)->related($section)->create();
    $picture = $section->addMedia(UploadedFile::fake()->image('block.jpg', 40, 40))->toMediaCollection(Section::BLOCK_MEDIA_COLLECTION);
    $copy = CloneSectionIntoWorkspaceAction::run($section, Workspace::factory()->create());
    throw_unless($copy instanceof Section, RuntimeException::class, 'Expected a section.');
    $copied = $copy->assets()->orderBy('id')->get()->map(static fn (AssetAttachment $attachment): int => $attachment->id)->all();

    $state = WidgetItemFormState::onCopy([
        'name' => 'Kept',
        'assets' => ['record-' . $attachments[0]->getKey() => ['order' => 1], 'record-' . $attachments[1]->getKey() => ['order' => 2], 'new' => ['order' => 3]],
        Section::BLOCK_MEDIA_COLLECTION => [$picture->uuid => $picture->uuid],
        'meta' => ['items' => [['media' => $picture->uuid], ['media' => null]]],
    ], $section, $copy);
    $copiedPicture = $copy->media()->firstOrFail()->uuid;

    expect($copiedPicture)->not->toBe($picture->uuid)
        ->and($state)->toBe([
            'name' => 'Kept',
            'assets' => ['record-' . $copied[0] => ['order' => 1], 'record-' . $copied[1] => ['order' => 2], 'new' => ['order' => 3]],
            Section::BLOCK_MEDIA_COLLECTION => [$copiedPicture => $copiedPicture],
            'meta' => ['items' => [['media' => $copiedPicture], ['media' => null]]],
        ]);
});

it('saves an item straight to the site while workspaces are switched off', function () use ($editor): void {
    // Bug caught: the words went into a draft that nobody could open, review or publish.
    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, $editor);

    $builder = ItemForm::open($page);

    expect(ItemForm::submitLabel($builder))->toBe(__('capell-layout-builder::button.save_changes'));

    $builder->set(ItemForm::words($builder) . '.title', 'New title')
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertNotified(__('capell-layout-builder::message.asset_updated'));

    expect(ItemForm::title($section))->toBe('New title')
        ->and(ItemForm::drafts($section))->toBe([])
        ->and(Workspace::query()->count())->toBe(0);
});

it('checks who may change an item while workspaces are switched off', function (string $case): void {
    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    $site = Site::factory()->create();
    $section = ItemForm::section($case === 'shown by another site' ? null : $site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    $grants = [['publish', 'Page'], ['update', 'Section']];
    $user = ItemForm::actAs(test()->createUser(), $site, $grants);
    $before = ItemForm::storedWords($section);

    $builder = ItemForm::open($page);
    $builder->set(ItemForm::words($builder) . '.title', 'Changed');

    if ($case === 'may only view') {
        ItemForm::actAs($user, $site, [['publish', 'Page']]);
    } else {
        // Somebody on the other site does this.
        auth()->logout();
        ItemForm::pageShowing(Site::factory()->create(), $section, 'theirs');
        auth()->login($user);
    }

    $builder->callMountedAction()->assertForbidden();

    expect(ItemForm::storedWords($section))->toBe($before)
        ->and(ItemForm::drafts($section))->toBe([]);
})->with(['may only view', 'shown by another site']);

it('adds a new item without a draft while workspaces are switched off', function (bool $workspaces) use ($editor): void {
    PublishingStudioSettings::fake(['workspaces_enabled' => $workspaces, 'approvals' => null]);
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, [...$editor, ['create', 'Section']]);

    $builder = ItemForm::builder($page)
        ->mountAction('addAsset', ['containerKey' => 'main', 'widgetIndex' => 0, 'type' => 'section'])
        ->set('mountedActions.0.data.asset.name', 'Added item')
        ->set('mountedActions.0.data.asset.blueprint_id', $section->blueprint_id);
    $label = ItemForm::submitLabel($builder);
    $builder->callMountedAction()->assertHasNoErrors();

    $added = Section::query()->withoutGlobalScopes()->where('name', 'Added item')->sole();

    expect((int) $added->workspace_id > 0)->toBe($workspaces)
        ->and(Workspace::query()->count())->toBe($workspaces ? 1 : 0)
        ->and($label)->toBe(__('capell-layout-builder::button.' . ($workspaces ? 'create_asset_draft' : 'create_widget_asset'), ['type' => 'section']));
})->with(['on' => [true], 'off' => [false]]);

it('saves nothing when workspaces were switched on or off after the form was opened', function (bool $openedOn, bool $hasDraft) use ($editor): void {
    // Bug caught: a form that said "Save draft" changed the public page once workspaces were switched off.
    PublishingStudioSettings::fake(['workspaces_enabled' => $openedOn, 'approvals' => null]);
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::actAs(test()->createUser(), $site, $editor);

    if ($hasDraft) {
        $first = ItemForm::open($page);
        $first->set(ItemForm::words($first) . '.title', 'Draft title')->callMountedAction()->assertHasNoErrors();
    }

    $before = [ItemForm::storedWords($section), array_map(ItemForm::storedWords(...), ItemForm::drafts($section))];

    $builder = ItemForm::open($page);
    $words = ItemForm::words($builder);
    PublishingStudioSettings::fake(['workspaces_enabled' => ! $openedOn, 'approvals' => null]);

    $builder->set($words . '.title', 'Typed')
        ->callMountedAction()
        ->assertNotified(__('capell-layout-builder::message.item_drafts_switched_' . ($openedOn ? 'off' : 'on')));

    expect([ItemForm::storedWords($section), array_map(ItemForm::storedWords(...), ItemForm::drafts($section))])->toBe($before)
        ->and(ItemForm::isOpen($builder))->toBeTrue()
        ->and($builder->get($words . '.title'))->toBe('Typed');

    // Pressing the button again does not get round it.
    $builder->callMountedAction();
    expect(ItemForm::storedWords($section))->toBe($before[0]);
})->with([
    'on to off' => [true, false],
    'on to off with a draft' => [true, true],
    'off to on' => [false, false],
]);

it("does not save an item's form over a change made since it was opened", function (string $change, bool $workspaces) use ($editor): void {
    Storage::fake('public');
    PublishingStudioSettings::fake(['workspaces_enabled' => $workspaces, 'approvals' => null]);
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    $attachment = AssetAttachment::factory()->related(ItemForm::section($site))->create();
    ItemForm::actAs(test()->createUser(), $site, $editor);

    $builder = ItemForm::open($page);
    $words = ItemForm::words($builder);

    match ($change) {
        'text' => Translation::query()->whereMorphedTo('translatable', $section)->update(['content' => '<p>Newer text</p>']),
        'name' => Section::query()->whereKey($section->getKey())->update(['name' => 'Newer name']),
        'attachment' => AssetAttachment::query()->whereKey($attachment->getKey())->update(['related_id' => $section->getKey()]),
        default => $section->addMedia(UploadedFile::fake()->image('newer.jpg', 40, 40))->toMediaCollection(MediaCollectionEnum::Image->value),
    };

    $stored = static fn (): array => [
        ItemForm::storedWords($section),
        Section::query()->whereKey($section->getKey())->value('name'),
        $section->assets()->count(),
        $section->media()->count(),
    ];
    $newer = $stored();

    $builder->set($words . '.title', 'Typed')
        ->callMountedAction()
        ->assertNotified(__('capell-layout-builder::message.item_changed'));

    expect($stored())->toBe($newer)
        ->and(ItemForm::drafts($section))->toBe([])
        ->and($builder->get($words . '.title'))->toBe('Typed');
})->with(['text', 'name', 'attachment', 'picture'])->with(['with drafts' => true, 'without drafts' => false]);

it('says that a draft is kept while workspaces are switched off', function () use ($editor): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $section, 'own');
    $author = ItemForm::actAs(test()->createUser(), $site, $editor);
    $line = __('capell-layout-builder::message.item_draft_out_of_reach');

    $builder = ItemForm::open($page);
    expect(ItemForm::description($builder))->not->toContain($line);
    $builder->set(ItemForm::words($builder) . '.title', 'Draft title')->callMountedAction()->assertHasNoErrors();
    expect(ItemForm::description(ItemForm::open($page)))->not->toContain($line);

    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    expect(ItemForm::description(ItemForm::open($page)))->toContain($line);

    ItemForm::actAs(test()->createUser(), $site, $editor);
    expect(ItemForm::description(ItemForm::open($page)))->not->toContain($line);

    ItemForm::actAs($author, $site, $editor);
    Workspace::query()->firstOrFail()->update(['status' => WorkspaceStatusEnum::Published]);
    expect(ItemForm::description(ItemForm::open($page)))->not->toContain($line);
});
