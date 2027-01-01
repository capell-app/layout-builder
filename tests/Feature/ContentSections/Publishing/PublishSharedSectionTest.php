<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm as ItemForm;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\PublishingStudio\Actions\ExecuteSchedulerEventAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationTestSupport;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

use function Pest\Laravel\travelTo;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    config()->set('capell.publishing-studio.publish_checks', []);
    ItemForm::useSitePermissions();
});

afterEach(fn () => ItemForm::forgetSitePermissions());

/** An administrator of a site who may publish workspaces there, and on a second site if that is given. */
function releaseManagerOn(Site $site, ?Site $second = null): User
{
    $person = PersonOnSite::signIn(test()->createUser(), $site, RoleTemplate::Administrator, [['view_any', 'Workspace'], ['view', 'Workspace']]);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    Role::findByName(PersonOnSite::roleName(RoleTemplate::Administrator))->givePermissionTo(Permission::findOrCreate('publish_workspace'));

    if ($second instanceof Site) {
        $person->assignRoleForSite($second, PersonOnSite::roleName(RoleTemplate::Administrator));
    }

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);

    test()->actingAs($person = User::query()->findOrFail($person->id));

    return $person;
}

/** The person's approved draft of the section. */
function approvedDraftOf(Section $section, User $person): Workspace
{
    $workspace = SaveRecordDraftAction::run($section, ['name' => 'New words'], $person)->workspace;
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    return $workspace->refresh();
}

/** After the draft was started, which is why nobody was asked then. */
function otherSiteBeginsToShow(Section $section, Site $other, User $person): void
{
    auth()->logout();
    ItemForm::pageShowing($other, $section, 'theirs');
    test()->actingAs($person);
}

function liveNameOf(Section $section): string
{
    return Section::query()->withoutGlobalScopes()->where('uuid', $section->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->firstOrFail()->name;
}

it('publishes a shared section only for somebody who may publish on every site that shows it', function (bool $onBothSites, string $live): void {
    [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
    $section = ItemForm::section(null, ['name' => 'Opening hours']);
    ItemForm::pageShowing($own, $section, 'ours');
    $person = releaseManagerOn($own, $onBothSites ? $other : null);
    $workspace = approvedDraftOf($section, $person);
    otherSiteBeginsToShow($section, $other, $person);

    Livewire::test(ManagePublishingStudio::class)->callTableAction('publish', $workspace);

    expect(liveNameOf($section))->toBe($live)
        ->and($workspace->refresh()->status)->toBe($onBothSites ? WorkspaceStatusEnum::Published : WorkspaceStatusEnum::Approved);

    if (! $onBothSites) {
        expect(json_encode(FilamentNotificationTestSupport::pull(), JSON_THROW_ON_ERROR))->toContain('New words');
    }
})->with(['both sites' => [true, 'New words'], 'one of the two' => [false, 'Opening hours']]);

it('leaves the section of one site to whoever may publish there', function (): void {
    [$own] = [Site::factory()->create(), Site::factory()->create()];
    $section = ItemForm::section($own, ['name' => 'Opening hours']);
    ItemForm::pageShowing($own, $section, 'ours');
    $workspace = approvedDraftOf($section, releaseManagerOn($own));

    Livewire::test(ManagePublishingStudio::class)->callTableAction('publish', $workspace);

    expect(liveNameOf($section))->toBe('New words');
});

it('asks the same when the publish was scheduled', function (bool $onBothSites, string $live): void {
    [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
    $section = ItemForm::section(null, ['name' => 'Opening hours']);
    $person = releaseManagerOn($own, $onBothSites ? $other : null);
    $workspace = approvedDraftOf($section, $person);
    otherSiteBeginsToShow($section, $other, $person);
    new SchedulePublishAction()->schedule($workspace, CarbonImmutable::now()->addHour(), $person);
    travelTo(now()->addHours(2));
    auth()->logout();

    ExecuteSchedulerEventAction::run($event = SchedulerEvent::query()->where('workspace_id', $workspace->id)->firstOrFail());

    expect(liveNameOf($section))->toBe($live);

    if (! $onBothSites) {
        expect((string) $event->refresh()->last_failure_message)->toContain('New words');
    }
})->with(['both sites' => [true, 'New words'], 'one of the two' => [false, 'Opening hours']]);

it('puts a planned section live while the scheduler has no site open', function (bool $isShared, bool $keepsRole, string $live): void {
    [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
    $section = ItemForm::section($isShared ? null : $own, ['name' => 'Opening hours']);
    ItemForm::pageShowing($own, $section, 'ours');
    // The other site is theirs as well, so losing the role here must count although they may publish there.
    $person = releaseManagerOn($own, $other);
    $workspace = approvedDraftOf($section, $person);
    new SchedulePublishAction()->schedule($workspace, CarbonImmutable::now()->addHour(), $person);

    if (! $keepsRole) {
        $person->removeRoleForSite($own, PersonOnSite::roleName(RoleTemplate::Administrator));
    }

    travelTo(now()->addHours(2));
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);

    ExecuteSchedulerEventAction::run(SchedulerEvent::query()->where('workspace_id', $workspace->id)->firstOrFail());

    expect(liveNameOf($section))->toBe($live);
})->with(['of one site' => false, 'shared' => true])->with(['keeps the role' => [true, 'New words'], 'lost it there' => [false, 'Opening hours']]);
