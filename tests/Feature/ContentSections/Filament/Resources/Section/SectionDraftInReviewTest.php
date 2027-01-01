<?php

declare(strict_types=1);

use Capell\ContentSections\Actions\EnsureSectionBlueprintForKeyAction;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Filament\Resources\Sections\RelationManagers\SectionAssetsRelationManager;
use Capell\ContentSections\Filament\Resources\Sections\SectionResource;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\LayoutBuilder\Actions\BuildPublicLayoutGraphAction;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm as ItemForm;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    ItemForm::useSitePermissions();
});
afterEach(fn () => ItemForm::forgetSitePermissions());

$screenOf = static function (Section $section): Testable {
    // The screen takes words only in the languages of the section's site.
    foreach ($section->translations()->pluck('language_id') as $languageId) {
        if (! SiteDomain::query()->where(['site_id' => $section->site_id, 'language_id' => $languageId])->exists()) {
            SiteDomain::factory()->create(['site_id' => $section->site_id, 'language_id' => $languageId]);
        }
    }

    return Livewire::test(EditSection::class, ['record' => $section->getRouteKey()]);
};

$type = static function (Testable $screen, string $title): Testable {
    $key = array_key_first(array_filter((array) $screen->get('data.translations'), static fn (mixed $words): bool => data_get($words, 'title') !== null));
    throw_if($key === null, RuntimeException::class, 'The screen holds no words.');

    return $screen->set('data.translations.' . $key . '.title', $title);
};

$draftWith = static function (Section $section, string $title) use ($screenOf, $type): Section {
    $type($screenOf($section), $title)->callAction('saveAsDraft')->assertHasNoErrors();
    $drafts = ItemForm::drafts($section);

    return $drafts[count($drafts) - 1];
};

$moveTo = static function (Section $draft, WorkspaceStatusEnum $status): void {
    Workspace::query()->findOrFail($draft->workspace_id)->forceFill(['status' => $status])->save();
};

$mayUseWorkflow = static function (): void {
    foreach ([PublishingStudioPermission::SubmitWorkspaceForApproval, PublishingStudioPermission::ApproveWorkspace, PublishingStudioPermission::PublishWorkspace] as $permission) {
        Permission::findOrCreate($permission->value);
        Role::findByName('item-form-editor')->givePermissionTo($permission->value);
    }

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
};

$attachmentsOf = static fn (Section $draft): array => AssetAttachment::query()
    ->where('related_type', $draft->getMorphClass())
    ->where('related_id', $draft->getKey())
    ->orderBy('id')
    ->pluck('asset_id')
    ->all();

$attachmentsList = static fn (Section $draft): Testable => Livewire::test(SectionAssetsRelationManager::class, [
    'ownerRecord' => $draft,
    'pageClass' => EditSection::class,
])->assertOk();

/** The draft takes a copy of the live section's two attachments with it. */
$draftWithAttachments = static function (?Site $site = null) use ($draftWith): Section {
    $site ??= Site::factory()->create();
    $section = ItemForm::section($site);
    AssetAttachment::factory()->related($section)->count(2)->create();
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);

    return $draftWith($section, 'Draft title');
};

// Both are sent as a browser that still has the old list on the screen would send them.
$openWindow = static fn (Testable $list, string $action, Section $draft): Testable => $action === 'delete'
    ? $list->set('selectedTableRecords', $draft->assets()->pluck('id')->all())->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
    : $list->call('mountAction', 'create', [], ['table' => true]);

$confirmWindow = static function (Testable $list, string $action, Page $page): void {
    if ($action === 'create' && $list->get('mountedActions') !== []) {
        $list->set('mountedActions.0.data.asset_type', $page->getMorphClass())->set('mountedActions.0.data.asset_id', [$page->getKey()]);
    }

    $list->call('callMountedAction');
};

it('changes the attachments of a draft that is still open', function (string $action, int $left) use ($draftWithAttachments, $attachmentsList, $attachmentsOf, $openWindow, $confirmWindow): void {
    $site = Site::factory()->create();
    // Only what belongs to the sites of the person can be attached.
    $page = Page::factory()->site($site)->create();
    $draft = $draftWithAttachments($site);
    $list = $attachmentsList($draft);

    $openWindow($list, $action, $draft);
    $confirmWindow($list, $action, $page);

    expect($attachmentsOf($draft))->toHaveCount($left);
})->with(['bulk delete' => ['delete', 0], 'add' => ['create', 3]]);

it('leaves the attachments of a draft alone once it has gone to review, on a list opened before', function (string $action, bool $windowWasOpen, WorkspaceStatusEnum $status) use ($draftWithAttachments, $attachmentsList, $attachmentsOf, $openWindow, $confirmWindow, $moveTo): void {
    $site = Site::factory()->create();
    // Only what belongs to the sites of the person can be attached.
    $page = Page::factory()->site($site)->create();
    $draft = $draftWithAttachments($site);
    $before = $attachmentsOf($draft);
    $list = $attachmentsList($draft);

    if ($windowWasOpen) {
        $openWindow($list, $action, $draft);
    }

    $moveTo($draft, $status);

    if (! $windowWasOpen) {
        $openWindow($list, $action, $draft);
    }

    $confirmWindow($list, $action, $page);

    expect($before)->toHaveCount(2)
        ->and($attachmentsOf($draft))->toBe($before);
})->with(['bulk delete' => 'delete', 'add' => 'create'])
    ->with(['window open when review started' => true, 'window opened afterwards' => false])
    ->with([WorkspaceStatusEnum::InReview, WorkspaceStatusEnum::Approved]);

it('makes the whole list read-only in review, so a later edit, reorder or delete button is refused too', function () use ($draftWithAttachments, $attachmentsList, $moveTo): void {
    $draft = $draftWithAttachments();
    $isReadOnly = static function () use ($attachmentsList, $draft): bool {
        $list = $attachmentsList($draft)->instance();
        throw_unless($list instanceof SectionAssetsRelationManager, RuntimeException::class, 'Expected the attachments list.');

        return $list->isReadOnly();
    };

    expect($isReadOnly())->toBeFalse();
    $moveTo($draft, WorkspaceStatusEnum::InReview);
    expect($isReadOnly())->toBeTrue();
});

it('says on the live screen that a draft has gone to review, and starts no other', function (WorkspaceStatusEnum $status) use ($screenOf, $draftWith, $moveTo): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $line = __('capell-layout-builder::sections.message.draft_sent_to_review');

    $screenOf($section)->assertDontSee($line)->assertActionVisible('saveAsDraft');
    $draft = $draftWith($section, 'First');
    $moveTo($draft, $status);

    $screenOf($section)
        ->assertSee($line)
        ->assertActionHidden('saveAsDraft')
        ->assertActionVisible('openDraft')
        ->assertActionHasUrl('openDraft', SectionResource::getUrl('edit', ['record' => $draft->getKey()]));

    // Sent back, it is the author's open draft again.
    $moveTo($draft, WorkspaceStatusEnum::Open);
    $screenOf($section)->assertDontSee($line)->assertActionVisible('openDraft');

    $moveTo($draft, WorkspaceStatusEnum::Abandoned);
    $screenOf($section)->assertDontSee($line)->assertActionVisible('saveAsDraft');
})->with([WorkspaceStatusEnum::InReview, WorkspaceStatusEnum::Approved, WorkspaceStatusEnum::Scheduled]);

it('starts no second draft from a screen opened before the first went to review', function () use ($screenOf, $type, $draftWith, $moveTo): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site);
    $colleague = test()->createUser();
    ItemForm::actAs($colleague, $site, [['update', 'Section']]);
    $openBefore = $type($screenOf($section), 'Second');

    ItemForm::actAs(test()->createUser(), $site, [['update', 'Section']]);
    $moveTo($draftWith($section, 'First'), WorkspaceStatusEnum::InReview);

    ItemForm::actAs($colleague, $site, [['update', 'Section']]);
    $openBefore->call('mountAction', 'saveAsDraft');

    expect(ItemForm::drafts($section))->toHaveCount(1);

    // A colleague is told too, without a button to a draft that would not open for them.
    $screenOf($section)
        ->assertSee(__('capell-layout-builder::sections.message.draft_sent_to_review'))
        ->assertActionHidden('saveAsDraft')
        ->assertActionHidden('openDraft');
});

it('keeps a section on its pages with the right words when it is drafted, approved and published from its own screen', function () use ($draftWith, $mayUseWorkflow): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($site, ['blueprint_id' => EnsureSectionBlueprintForKeyAction::run('logos')->id, 'visible_until' => null]);
    $pages = [ItemForm::pageShowing($site, $section, 'first'), ItemForm::pageShowing($site, $section, 'second')];
    $language = Language::query()->whereKey($section->translations()->sole()->language_id)->sole();
    $unrelated = Page::factory()->site($site)->withTranslations($language)->create();
    $author = test()->createUser();
    $administrator = User::factory()->createOne();
    $administrator->assignGlobalRole('super_admin');

    $actAsAuthor = static function () use ($author, $site, $mayUseWorkflow): void {
        ItemForm::actAs($author, $site, [['update', 'Section']]);
        $mayUseWorkflow();
    };
    $live = static fn (): Section => Section::query()->withoutGlobalScopes()->where('uuid', $section->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
    $everyPageShows = static function (string $title) use ($pages, $language): void {
        foreach ($pages as $page) {
            // Every visit is a new request: the layout loader remembers widgets for one request only.
            app()->forgetScopedInstances();
            $graph = BuildPublicLayoutGraphAction::run(Layout::query()->findOrFail($page->layout_id), Page::query()->findOrFail($page->id), $language, includeHtml: true);
            expect($graph->containers[0]->widgets[0]->html ?? '')->toContain($title);
        }
    };
    $approveAndPublish = static function (Section $draft) use ($actAsAuthor, $administrator): Version {
        $screen = static fn (): Testable => Livewire::test(EditSection::class, ['record' => $draft->getRouteKey()])->assertOk();
        $screen()->callAction('submitForApproval')->assertHasNoErrors();

        // The author leaves it to the administrator, who may approve it.
        $screen()->assertActionHidden('approve');
        resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
        auth()->login($administrator);
        $screen()->callAction('approve')->assertHasNoErrors();

        $actAsAuthor();
        $screen()->assertActionEnabled('publish')->callAction('publish')->assertHasNoErrors()->assertNotified(__('capell-layout-builder::sections.message.published'));

        return Version::query()->where('is_live', true)->sole();
    };

    $actAsAuthor();
    $everyPageShows('Live title');

    $approveAndPublish($draftWith($live(), 'First publish'));
    $everyPageShows('First publish');

    $second = $approveAndPublish($draftWith($live(), 'Second publish'));
    $everyPageShows('Second publish');

    // Another workspace publishes while the third draft is open.
    $third = $draftWith($live(), 'Third publish');
    $other = SaveRecordDraftAction::run($unrelated, ['name' => 'Unrelated'], $administrator)->workspace;
    $other->update(['status' => WorkspaceStatusEnum::Approved]);

    resolve(Publisher::class)->publish(Workspace::query()->findOrFail($other->id), bypassWindow: true, bypassChecks: true);
    $everyPageShows('Second publish');

    $approveAndPublish($third);
    $everyPageShows('Third publish');

    new Rollback()->rollbackTo($second->refresh());
    $everyPageShows('Second publish');

    $approveAndPublish($draftWith($live(), 'After the rollback'));
    $everyPageShows('After the rollback');
});
