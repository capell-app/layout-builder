<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\ListWidgets;
use Capell\LayoutBuilder\Filament\Resources\Widgets\WidgetResource;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Collection as NotificationCollection;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

/**
 * The widget list's tiles as a person sees them: label => [count, link query].
 *
 * @return array<string, array{count: string, query: array<int|string, mixed>}>
 */
function renderedWidgetListTiles(): array
{
    $html = Livewire::test(ListKitStatsWidget::class, ['resource' => WidgetResource::class])->html();

    preg_match_all(
        '/<(?:a|div)\b([^>]*)>\s*<div class="fi-wi-stats-overview-stat-content">.*?fi-wi-stats-overview-stat-label">\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value">\s*(.*?)\s*</s',
        $html,
        $matches,
        PREG_SET_ORDER,
    );

    $tiles = [];

    foreach ($matches as $match) {
        preg_match('/href="([^"]*)"/', $match[1], $href);
        parse_str((string) parse_url(html_entity_decode($href[1] ?? ''), PHP_URL_QUERY), $query);
        $tiles[html_entity_decode($match[2])] = ['count' => html_entity_decode($match[3]), 'query' => $query];
    }

    return $tiles;
}

function placeWidgetInLayout(Widget $widget): Layout
{
    return Layout::factory()->create(['containers' => ['main' => ['widgets' => [
        ['widget_key' => $widget->key, 'occurrence' => 1],
    ]]]]);
}

/** @return list<string> */
function sentNotificationBodies(): array
{
    resolve(NotificationMailbox::class)->flush();
    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    /** @var NotificationCollection $sent */
    $sent = $notifications->notifications;

    return array_values(array_map(
        static fn (mixed $notification): string => $notification instanceof Notification ? (string) $notification->getBody() : '',
        $sent->all(),
    ));
}

beforeEach(function (): void {
    Cache::flush();
    Livewire::withoutLazyLoading();
});

it('counts only live widgets in the tiles, so a trashed or placed widget never inflates the Unused tile', function (): void {
    $this->actingAsAdmin();
    placeWidgetInLayout(Widget::factory()->create(['status' => true]));
    Widget::factory()->create(['status' => true]);
    placeWidgetInLayout(Widget::factory()->create(['status' => false]));
    Widget::factory()->create(['status' => true])->delete();

    $counts = array_map(static fn (array $tile): string => $tile['count'], renderedWidgetListTiles());

    expect($counts)->toBe([
        __('capell-layout-builder::list_kit.all_widgets') => '3',
        __('capell-admin::form.disabled') => '1',
        __('capell-layout-builder::table.widget_usage_unused') => '1',
    ]);
});

it('opens the list showing only the unused widgets when the Unused tile is followed', function (): void {
    $this->actingAsAdmin();
    $placed = Widget::factory()->create();
    placeWidgetInLayout($placed);
    $unused = Widget::factory()->create();

    $query = renderedWidgetListTiles()[__('capell-layout-builder::table.widget_usage_unused')]['query'];

    expect($query)->toBe(['filters' => ['unused' => ['isActive' => '1']]]);

    Livewire::withQueryParams($query)
        ->test(ListWidgets::class)
        ->assertCanSeeTableRecords([$unused])
        ->assertCanNotSeeTableRecords([$placed]);
});

it('leaves the Unused tile out for an editor who cannot see every layout, so a partial count is never called unused', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(array_map(Permission::findOrCreate(...), ['ViewAny:Widget', 'View:Widget']));
    $this->actingAs($editor);
    placeWidgetInLayout(Widget::factory()->create());

    expect(array_keys(renderedWidgetListTiles()))
        ->toContain(__('capell-layout-builder::list_kit.all_widgets'))
        ->not->toContain(__('capell-layout-builder::table.widget_usage_unused'));
});

it('renders the tiles, collapsed filters and one Create button with Move or replace in the More actions menu', function (): void {
    $this->actingAsAdmin();

    Livewire::test(ListWidgets::class)
        ->assertSuccessful()
        ->assertSeeLivewire(ListKitStatsWidget::class) // @phpstan-ignore method.notFound
        ->assertSeeHtml('x-show="areFiltersOpen"')
        ->assertActionVisible('create')
        ->assertActionExists('bulkChangeLayouts')
        ->assertActionDoesNotExist('layouts')
        ->assertSeeText(__('capell-admin::list_kit.more_actions'));
});

it('keeps row actions in one menu and disables Delete with the reason while a layout places the widget', function (): void {
    $this->actingAsAdmin();
    $placed = Widget::factory()->create(['name' => 'Placed promo']);
    placeWidgetInLayout($placed);
    $unused = Widget::factory()->create(['name' => 'Spare promo']);

    $component = Livewire::test(ListWidgets::class)
        ->assertActionVisible(TestAction::make('moveOrReplaceInLayouts')->table($placed))
        ->assertActionVisible(TestAction::make('replicate')->table($placed))
        ->assertActionDisabled(TestAction::make('delete')->table($placed))
        ->assertActionEnabled(TestAction::make('delete')->table($unused))
        ->assertDontSeeText(__('capell-layout-builder::button.move_or_replace_widget_in_layouts', ['widget' => 'Placed promo']))
        ->assertDontSeeText(__('capell-layout-builder::button.move_or_replace_widget_in_layouts', ['widget' => 'Spare promo']));

    $page = $component->instance();
    assert($page instanceof ListWidgets);
    $delete = $page->getTable()->getAction('delete');
    assert($delete instanceof Action);

    expect($delete->record($placed)->getTooltip())
        ->toBe(trans_choice('capell-layout-builder::list_kit.delete_in_use_tooltip', 1, ['count' => 1]))
        ->and($delete->record($unused)->getTooltip())->toBeNull();
});

it('refuses row and bulk Delete for a widget that only a layout preset still refers to', function (): void {
    $this->actingAsAdmin();
    $presetOnly = Widget::factory()->create(['name' => 'Preset promo']);
    LayoutPreset::factory()->create(['snapshot' => ['containers' => ['main' => ['widgets' => [['widget_key' => $presetOnly->key, 'occurrence' => 1]]]]]]);
    $unused = Widget::factory()->create(['name' => 'Spare promo']);

    $component = Livewire::test(ListWidgets::class)
        ->assertSee('Preset promo')
        ->assertActionDisabled(TestAction::make('delete')->table($presetOnly))
        ->assertActionEnabled(TestAction::make('delete')->table($unused));

    $page = $component->instance();
    assert($page instanceof ListWidgets);
    $delete = $page->getTable()->getAction('delete');
    assert($delete instanceof Action);

    expect($delete->record($presetOnly)->getTooltip())
        ->toBe(__('capell-layout-builder::list_kit.delete_kept_elsewhere_tooltip'));

    // Calling the disabled row Delete directly, as a crafted request would, still leaves the widget in place.
    $component->callAction(TestAction::make('delete')->table($presetOnly));
    expect($presetOnly->refresh()->trashed())->toBeFalse();

    $component->callTableBulkAction('delete', [$presetOnly->getKey(), $unused->getKey()]);

    expect($unused->refresh()->trashed())->toBeTrue()
        ->and($presetOnly->refresh()->trashed())->toBeFalse()
        ->and(implode(' ', sentNotificationBodies()))
        ->toContain(trans_choice('capell-layout-builder::list_kit.delete_skipped_in_use', 1, ['count' => 1]));
});

it('refuses row and bulk Delete for a widget that only a deleted layout still places, since restoring the layout brings it back', function (): void {
    $this->actingAsAdmin();
    $inDeletedLayout = Widget::factory()->create(['name' => 'Archived promo']);
    placeWidgetInLayout($inDeletedLayout)->delete();
    $unused = Widget::factory()->create(['name' => 'Spare promo']);

    $component = Livewire::test(ListWidgets::class)
        ->assertSee('Archived promo')
        ->assertActionDisabled(TestAction::make('delete')->table($inDeletedLayout))
        ->assertActionEnabled(TestAction::make('delete')->table($unused))
        ->callTableBulkAction('delete', [$inDeletedLayout->getKey(), $unused->getKey()]);

    expect($unused->refresh()->trashed())->toBeTrue()
        ->and($inDeletedLayout->refresh()->trashed())->toBeFalse();
});

it('bulk deletes only the selected unused widgets and says which placed ones it skipped', function (): void {
    $this->actingAsAdmin();
    $placed = Widget::factory()->create();
    placeWidgetInLayout($placed);
    $unused = Widget::factory()->create();

    Livewire::test(ListWidgets::class)
        ->callTableBulkAction('delete', [$placed->getKey(), $unused->getKey()]);

    expect($unused->refresh()->trashed())->toBeTrue()
        ->and($placed->refresh()->trashed())->toBeFalse()
        ->and(implode(' ', sentNotificationBodies()))
        ->toContain(trans_choice('capell-layout-builder::list_kit.delete_skipped_in_use', 1, ['count' => 1]));
});
