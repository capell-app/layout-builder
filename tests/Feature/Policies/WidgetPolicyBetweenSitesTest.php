<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\ContentSections\Filament\Resources\Sections\Pages\ListSections;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate(CapellPermission::PublishPage->name());
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/** A widget on a live page of each site, through one layout that belongs to no site. */
function widgetShownOn(Site ...$sites): Widget
{
    $widget = Widget::factory()->create(['key' => 'banner', 'name' => 'Original name']);
    $layout = Layout::factory()->create([
        'site_id' => null,
        'containers' => ['main' => ['widgets' => [['widget_key' => 'banner', 'occurrence' => 1]]]],
    ]);

    foreach ($sites as $site) {
        Page::factory()->site($site)->layout($layout)->create(['visible_from' => now()->subDay(), 'visible_until' => null]);
    }

    return $widget;
}

/** Somebody who publishes the pages of one site and may change widgets there. */
function widgetEditorOn(Site $site): User
{
    return PersonOnSite::signIn(test()->createUser(), $site, RoleTemplate::Editor, [
        ['view_any', 'Widget'], ['view', 'Widget'], ['update', 'Widget'], ['delete', 'Widget'], ['restore', 'Widget'], ['force_delete', 'Widget'],
        ['view_any', 'Section'], ['update', 'Section'], ['delete', 'Section'], ['delete_any', 'Section'], ['restore', 'Section'], ['force_delete', 'Section'],
    ]);
}

it('closes a widget that another site shows to somebody with one site', function (string $ability): void {
    $own = Site::factory()->create();
    $widget = widgetShownOn($own, Site::factory()->create());
    $item = new WidgetAsset(['widget_id' => $widget->getKey()]);
    $person = widgetEditorOn($own);

    expect(Gate::forUser($person)->allows($ability, $widget))->toBeFalse()
        ->and(Gate::forUser($person)->allows($ability, $item))->toBeFalse();
})->with(['update', 'delete', 'restore', 'forceDelete']);

it('leaves a widget that only their own site shows open to them', function (string $ability): void {
    $own = Site::factory()->create();
    Site::factory()->create();
    $widget = widgetShownOn($own);

    expect(Gate::forUser(widgetEditorOn($own))->allows($ability, $widget))->toBeTrue();
})->with(['update', 'delete', 'restore', 'forceDelete']);

it('does not open the widget screen for a widget that another site shows', function (): void {
    $own = Site::factory()->create();
    $widget = widgetShownOn($own, Site::factory()->create());
    widgetEditorOn($own);

    Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()])->assertForbidden();
});

it('asks the same of a section without a site', function (string $ability): void {
    $own = Site::factory()->create();
    $theirs = LayoutBuilderItemForm::section(null);
    LayoutBuilderItemForm::pageShowing(Site::factory()->create(), $theirs, 'theirs');
    $ours = LayoutBuilderItemForm::section(null);
    LayoutBuilderItemForm::pageShowing($own, $ours, 'ours');
    $person = widgetEditorOn($own);

    expect(Gate::forUser($person)->allows($ability, $theirs))->toBeFalse()
        ->and(Gate::forUser($person)->allows($ability, $ours))->toBeTrue();
})->with(['update', 'delete', 'restore', 'forceDelete']);

it('keeps a section that another site shows when several are deleted at once', function (): void {
    $theirs = LayoutBuilderItemForm::section(null);
    LayoutBuilderItemForm::pageShowing(Site::factory()->create(), $theirs, 'theirs');
    $unused = LayoutBuilderItemForm::section(null);
    widgetEditorOn(Site::factory()->create());

    Livewire::test(ListSections::class)->callTableBulkAction('delete', [$theirs->getKey(), $unused->getKey()]);

    expect($theirs->fresh()?->trashed())->toBeFalse()
        ->and($unused->fresh()?->trashed())->toBeTrue();
});
