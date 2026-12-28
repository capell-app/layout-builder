<?php

declare(strict_types=1);

use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Filament\Resources\Sections\RelationManagers\SectionAssetsRelationManager;
use Capell\ContentSections\Filament\Resources\Sections\SectionResource;
use Capell\ContentSections\Models\Section;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm as ItemForm;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(fn () => ItemForm::useSitePermissions());
afterEach(fn () => ItemForm::forgetSitePermissions());

$openScreen = static function (Section $section): Testable {
    // The screen takes words only in the languages of the section's site.
    foreach ($section->translations()->pluck('language_id') as $languageId) {
        SiteDomain::factory()->create(['site_id' => $section->site_id, 'language_id' => $languageId]);
    }

    return Livewire::test(EditSection::class, ['record' => $section->getRouteKey()]);
};

$wordsPath = static function (Testable $screen): string {
    $key = array_find_key(
        (array) $screen->get('data.translations'),
        static fn (mixed $words): bool => ! in_array(data_get($words, 'title'), [null, ItemForm::OTHER_LANGUAGE_TITLE], true),
    );
    throw_if($key === null, RuntimeException::class, 'The screen holds no words.');

    return 'data.translations.' . $key;
};

it('saves a section as a draft without touching its live words or its own fields', function () use ($openScreen, $wordsPath): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site, ['name' => 'Live name']);
    AssetAttachment::factory()->related($section)->create();
    Translation::factory()->translatable($section)->for(Language::factory())->create(['title' => ItemForm::OTHER_LANGUAGE_TITLE]);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $before = ItemForm::storedWords($section);

    $screen = $openScreen($section);
    $screen->set($wordsPath($screen) . '.title', 'Draft title')
        ->set('data.name', 'Draft name')
        ->callAction('saveAsDraft')
        ->assertHasNoErrors();

    $drafts = ItemForm::drafts($section);
    expect($drafts)->toHaveCount(1);

    $words = ItemForm::storedWords($drafts[0]);

    expect(ItemForm::storedWords($section))->toBe($before)
        ->and(Section::query()->withoutGlobalScopes()->whereKey($section->getKey())->value('name'))->toBe('Live name')
        ->and($section->assets()->count())->toBe(1)
        ->and($drafts[0]->name)->toBe('Draft name')
        ->and(array_column($words, 'title'))->toBe(['Draft title', ItemForm::OTHER_LANGUAGE_TITLE])
        ->and(array_column($words, 'language_id'))->toBe(array_column($before, 'language_id'))
        ->and($words[0]['content'])->toBe($before[0]['content'])
        ->and(ItemForm::meta($drafts[0]))->toEqualCanonicalizing(['summary' => 'Live summary', 'kept' => 'Set elsewhere'])
        ->and($drafts[0]->assets()->count())->toBe(1);
});

it('puts a new picture on the draft of a section and leaves the live one in place', function () use ($openScreen): void {
    Storage::fake('public');
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $section->addMedia(UploadedFile::fake()->image('live.jpg', 40, 40))->toMediaCollection(MediaCollectionEnum::Image->value);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);

    $openScreen($section)
        ->set('data.meta.image', [UploadedFile::fake()->image('draft.jpg', 40, 40)])
        ->callAction('saveAsDraft')
        ->assertHasNoErrors();

    $names = static fn (Section $item): array => $item->media()->orderBy('id')->pluck('name')->all();

    expect($names($section))->toBe(['live'])
        ->and($names(ItemForm::drafts($section)[0]))->toBe(['draft']);
});

it('keeps one open draft of a section for each person', function () use ($openScreen, $wordsPath): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $before = ItemForm::storedWords($section);

    $openBefore = $openScreen($section);

    $screen = $openScreen($section);
    $screen->set($wordsPath($screen) . '.title', 'First')->callAction('saveAsDraft')->assertHasNoErrors();

    // A tab opened before the draft was started must not start another, or put the live words over it.
    $openBefore->set($wordsPath($openBefore) . '.title', 'Second')->call('mountAction', 'saveAsDraft');

    $openScreen($section)->assertActionHidden('saveAsDraft')->assertActionVisible('openDraft');

    $drafts = ItemForm::drafts($section);

    expect($drafts)->toHaveCount(1)
        ->and(Workspace::query()->count())->toBe(1)
        ->and(ItemForm::title($drafts[0]))->toBe('First')
        ->and(ItemForm::storedWords($section))->toBe($before);
});

it('does not draft a section the person may only view', function () use ($openScreen): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $user = ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $before = ItemForm::storedWords($section);
    $screen = $openScreen($section);

    ItemForm::actAs($user, $site, []);
    $screen->call('mountAction', 'saveAsDraft')->assertForbidden();

    expect(ItemForm::storedWords($section))->toBe($before)
        ->and(ItemForm::drafts($section))->toBe([]);
});

it('opens the draft it saved, and saves changes to it there', function () use ($openScreen, $wordsPath): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $before = ItemForm::storedWords($section);

    $screen = $openScreen($section);
    $screen->set($wordsPath($screen) . '.title', 'First')->callAction('saveAsDraft')->assertHasNoErrors();
    $draft = ItemForm::drafts($section)[0];

    $draftScreen = Livewire::test(EditSection::class, ['record' => $draft->getRouteKey()])->assertOk();
    $draftScreen->set($wordsPath($draftScreen) . '.title', 'Second')->call('save')->assertHasNoErrors();

    expect(array_column(ItemForm::storedWords($draft), 'title'))->toBe(['Second'])
        ->and(ItemForm::storedWords($section))->toBe($before)
        ->and(ItemForm::drafts($section))->toHaveCount(1);
});

it('keeps a draft out of reach of other people, and closes it once it has gone to review', function () use ($openScreen, $wordsPath): void {
    $site = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $section = ItemForm::section($site);
    $author = test()->createUser();
    ItemForm::actAs($author, $site, [['update', 'Section'], ['delete', 'Section']]);

    $screen = $openScreen($section);
    $screen->set($wordsPath($screen) . '.title', 'First')->callAction('saveAsDraft')->assertHasNoErrors();
    $draft = ItemForm::drafts($section)[0];
    $address = ['record' => $draft->getRouteKey()];
    $open = Livewire::test(EditSection::class, $address)->assertOk()->assertActionVisible('delete');

    ItemForm::actAs(test()->createUser(), $otherSite, [['update', 'Section']]);
    Livewire::test(EditSection::class, $address)->assertNotFound();

    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    Livewire::test(EditSection::class, $address)->assertNotFound();

    ItemForm::actAs($author, $site, [['update', 'Section'], ['delete', 'Section']]);
    Workspace::query()->findOrFail($draft->workspace_id)->forceFill(['status' => WorkspaceStatusEnum::InReview])->save();

    $open->set($wordsPath($open) . '.title', 'Too late')->call('save')
        ->assertNotified(__('capell-layout-builder::sections.message.draft_closed'));
    Livewire::test(EditSection::class, $address)
        ->assertOk()
        ->assertSee(__('capell-layout-builder::sections.message.draft_in_review', ['given' => 0, 'needed' => 1]))
        ->assertDontSee(__('capell-layout-builder::sections.button.save_draft'))
        ->assertActionHidden('delete')
        ->assertDontSeeLivewire(SectionAssetsRelationManager::class); // @phpstan-ignore method.notFound

    expect(array_column(ItemForm::storedWords($draft), 'title'))->toBe(['First']);
});

it('saves straight to the live section while workspaces are switched off', function () use ($openScreen, $wordsPath): void {
    // Bug caught: the words went into a draft that nobody could open, review or publish.
    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);

    $screen = $openScreen($section)->assertActionHidden('saveAsDraft');
    $screen->set($wordsPath($screen) . '.title', 'New title')->call('save')->assertHasNoErrors();

    expect(array_column(ItemForm::storedWords($section), 'title'))->toBe(['New title'])
        ->and(ItemForm::drafts($section))->toBe([]);
});

it('does not open a draft while workspaces are switched off, and leaves it as it was', function () use ($openScreen, $wordsPath): void {
    // Bug caught: the draft's own address still opened, and took more changes that nobody could publish.
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);

    $screen = $openScreen($section);
    $screen->set($wordsPath($screen) . '.title', 'First')->callAction('saveAsDraft')->assertHasNoErrors();
    $draft = ItemForm::drafts($section)[0];
    $before = ItemForm::storedWords($draft);

    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    // Asked directly, because a panel on the screen can fail for a reason of its own and look like a refusal.
    expect(SectionResource::resolveRecordRouteBinding($draft->id))->toBeNull();
    Livewire::test(EditSection::class, ['record' => $draft->getRouteKey()])->assertNotFound();
    $openScreen($section)->assertActionHidden('openDraft')->assertActionHidden('saveAsDraft');

    PublishingStudioSettings::fake(['workspaces_enabled' => true, 'approvals' => null]);
    Livewire::test(EditSection::class, ['record' => $draft->getRouteKey()])->assertOk();
    expect(ItemForm::storedWords($draft))->toBe($before);
});

$mayUseWorkflow = static function (PublishingStudioPermission ...$permissions): void {
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission->value);
        Role::findByName('item-form-editor')->givePermissionTo($permission->value);
    }

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
};

$startDraft = static function (Section $section) use ($openScreen, $wordsPath): Section {
    $screen = $openScreen($section);
    $screen->set($wordsPath($screen) . '.title', 'Draft title')->callAction('saveAsDraft')->assertHasNoErrors();

    return ItemForm::drafts($section)[0];
};

it("takes a draft from its own screen to the public page with Publishing Studio's own steps", function () use ($startDraft, $wordsPath, $mayUseWorkflow): void {
    // Bug caught: the draft's "Publish now" changed nothing, and the screen was gone once the draft was in review.
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $author = test()->createUser();
    $actAsAuthor = static function () use ($author, $site, $mayUseWorkflow): void {
        ItemForm::actAs($author, $site, [['update', 'Section']]);
        $mayUseWorkflow(PublishingStudioPermission::SubmitWorkspaceForApproval, PublishingStudioPermission::ApproveWorkspace, PublishingStudioPermission::PublishWorkspace);
    };
    $actAsAuthor();

    $draft = $startDraft($section);
    $screen = static fn (): Testable => Livewire::test(EditSection::class, ['record' => $draft->getRouteKey()])->assertOk();
    $status = static fn (): WorkspaceStatusEnum => Workspace::query()->findOrFail($draft->workspace_id)->status;

    $open = $screen()
        ->assertDontSeeLivewire(PublishStatusPanel::class) // @phpstan-ignore method.notFound
        ->assertSee(__('capell-layout-builder::sections.message.draft_open', ['action' => __('capell-admin::workspace.actions.submit_for_approval')]))
        ->assertDontSee(__('capell-layout-builder::sections.message.draft_ask'));

    // What is on the screen is what goes to review, saved or not.
    $open->set($wordsPath($open) . '.title', 'Ready')->callAction('submitForApproval')->assertHasNoErrors();
    expect($status())->toBe(WorkspaceStatusEnum::InReview)
        ->and(ItemForm::title($draft))->toBe('Ready');

    // Somebody asked for two sign-offs. The author may give the first, because nobody else may approve yet.
    Workspace::query()->findOrFail($draft->workspace_id)->update(['settings' => ['required_approval_levels' => 2]]);
    $screen()->assertActionHidden('submitForApproval')->callAction('approve')->assertHasNoErrors();
    $screen()
        ->assertActionHidden('approve')
        ->assertSee(__('capell-layout-builder::sections.message.draft_in_review', ['given' => 1, 'needed' => 2]))
        ->assertSee(__('capell-layout-builder::sections.message.draft_ask'));

    // A second approver has to be an administrator of every site.
    $administrator = User::factory()->createOne();
    $administrator->assignGlobalRole('super_admin');

    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    auth()->login($administrator);
    $screen()->callAction('approve')->assertHasNoErrors();
    expect($status())->toBe(WorkspaceStatusEnum::Approved)
        ->and(ItemForm::title($section))->toBe('Live title');

    $actAsAuthor();
    $screen()->assertActionHidden('approve')->assertActionEnabled('publish')->callAction('publish')->assertHasNoErrors();

    $live = Section::query()->where('uuid', $section->uuid)->sole();
    expect($status())->toBe(WorkspaceStatusEnum::Published)
        ->and(ItemForm::title($live))->toBe('Ready');
});

it('does not send a draft to review when its last changes cannot be saved', function () use ($startDraft, $wordsPath, $mayUseWorkflow): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $mayUseWorkflow(PublishingStudioPermission::SubmitWorkspaceForApproval);
    $draft = $startDraft($section);

    $open = Livewire::test(EditSection::class, ['record' => $draft->getRouteKey()]);
    Translation::query()->whereMorphedTo('translatable', $draft)->update(['content' => '<p>Newer text</p>']);

    $open->set($wordsPath($open) . '.title', 'Typed')
        ->callAction('submitForApproval')
        ->assertNotified(__('capell-layout-builder::message.item_changed'));

    expect(Workspace::query()->sole()->status)->toBe(WorkspaceStatusEnum::Open)
        ->and($open->get($wordsPath($open) . '.title'))->toBe('Typed');
});

it('tells someone who may not send a draft to review who to ask', function () use ($startDraft): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $draft = $startDraft($section);

    Livewire::test(EditSection::class, ['record' => $draft->getRouteKey()])
        ->assertActionHidden('submitForApproval')
        ->assertSee(__('capell-layout-builder::sections.message.draft_ask'));
});

it('saves nothing when workspaces were switched on or off after the screen was opened', function (bool $openedOn, string $save) use ($openScreen, $wordsPath, $startDraft): void {
    PublishingStudioSettings::fake(['workspaces_enabled' => $openedOn, 'approvals' => null]);
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $screen = $save === 'draft'
        ? Livewire::test(EditSection::class, ['record' => $startDraft($section)->getRouteKey()])
        : $openScreen($section);
    $stored = static fn (): array => [ItemForm::storedWords($section), array_map(ItemForm::storedWords(...), ItemForm::drafts($section))];
    $before = $stored();
    $words = $wordsPath($screen);

    PublishingStudioSettings::fake(['workspaces_enabled' => ! $openedOn, 'approvals' => null]);
    $screen->set($words . '.title', 'Typed');
    $save === 'saveAsDraft' ? $screen->callAction('saveAsDraft') : $screen->call('save');
    $screen->assertNotified(__('capell-layout-builder::message.item_drafts_switched_' . ($openedOn ? 'off' : 'on')));

    expect($stored())->toBe($before)
        ->and($screen->get($words . '.title'))->toBe('Typed');
})->with([
    'on to off, Save as draft' => [true, 'saveAsDraft'],
    'on to off, on a draft' => [true, 'draft'],
    'off to on, Save and publish' => [false, 'live'],
]);

it("does not save the section screen over a colleague's newer change", function (string $save, string $change) use ($openScreen, $wordsPath): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);

    $screen = $openScreen($section);
    $words = $wordsPath($screen);
    $change === 'text'
        ? Translation::query()->whereMorphedTo('translatable', $section)->update(['content' => '<p>Newer text</p>'])
        : Section::query()->whereKey($section->getKey())->update(['name' => 'Newer name']);
    $stored = static fn (): array => [ItemForm::storedWords($section), Section::query()->whereKey($section->getKey())->value('name')];
    $newer = $stored();

    $screen->set($words . '.title', 'Typed');
    $save === 'draft' ? $screen->callAction('saveAsDraft') : $screen->call('save');
    $screen->assertNotified(__('capell-layout-builder::message.item_changed'));

    expect($stored())->toBe($newer)
        ->and(ItemForm::drafts($section))->toBe([])
        ->and($screen->get($words . '.title'))->toBe('Typed');
})->with(['live', 'draft'])->with(['text', 'name']);

it('saves again from the same screen, also after its publish dates changed', function () use ($openScreen, $wordsPath): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);

    $screen = $openScreen($section);
    $words = $wordsPath($screen);
    $screen->set($words . '.title', 'First')->call('save')->assertHasNoErrors();
    Section::query()->whereKey($section->getKey())->update(['visible_until' => now()->addWeek()]);
    $screen->set($words . '.title', 'Second')->call('save')->assertHasNoErrors();

    expect(ItemForm::title($section))->toBe('Second');
});

it('counts where the live section is used on the screen of its draft', function () use ($startDraft): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::pageShowing($site, $section, 'first');
    ItemForm::pageShowing($site, $section, 'second');
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);

    Livewire::test(EditSection::class, ['record' => $startDraft($section)->getRouteKey()])
        ->assertSee(trans_choice('capell-layout-builder::sections.message.usage_count_partial', 2, ['count' => 2]))
        ->assertDontSee(__('capell-layout-builder::sections.message.usage_none'));
});

it('says that a draft is kept while workspaces are switched off', function () use ($openScreen, $startDraft): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $line = __('capell-layout-builder::message.item_draft_out_of_reach');

    $startDraft($section);
    $openScreen($section)->assertDontSee($line);

    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    $openScreen($section)->assertSee($line);
});
