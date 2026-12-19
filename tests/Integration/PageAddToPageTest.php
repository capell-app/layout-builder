<?php

declare(strict_types=1);

use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Filament\Components\Forms\Page\Tab\ArrangeTab;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBulkChangeScopedUser;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
});

function addToPageAction(): TestAction
{
    // One button for the page, in the sidebar.
    return TestAction::make('addToPage')->schemaComponent('add-to-page-actions', schema: 'form');
}

/**
 * @param  array<string, mixed>  $containers
 * @return array{0: Page, 1: Testable}
 */
function editorFor(array $containers = ['main' => ['widgets' => []]], bool $twoLanguages = false): array
{
    config(['capell-layout-builder.layout_builder.lazy' => false]);
    $layout = Layout::factory()->createOne(['name' => 'Landing layout', 'site_id' => null, 'containers' => $containers]);

    if ($twoLanguages) {
        $english = Language::factory()->createOne(['default' => true]);
        $french = Language::factory()->createOne(['default' => false]);
        $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne();
        $page = Page::factory()->site($site)->withTranslations([$english, $french])->createOne(['layout_id' => $layout->getKey()]);
    } else {
        $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);
    }

    return [$page, Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])];
}

it('shows Add to this page once for a page in two languages', function (): void {
    [$page, $editor] = editorFor(twoLanguages: true);

    expect($page->translations()->count())->toBe(2)
        ->and(substr_count(strip_tags($editor->html()), __('capell-layout-builder::button.add_to_page')))->toBe(1);
});

it('keeps the layout choice in the Layout tab and puts the builder in its Arrange section', function (): void {
    [, $editor] = editorFor();

    $editor->assertSeeInOrder([
        'Uses layout Landing layout',
        __('capell-layout-builder::tab.arrange'),
        'capell-layout-builder::filament.layout-builder',
    ]);

    $livewire = $editor->instance();
    assert($livewire instanceof EditPage);

    $section = Arr::first(
        $livewire->getSchema('form')?->getFlatComponents(withHidden: true) ?? [],
        fn (mixed $component): bool => $component instanceof Section && $component->getKey(isAbsolute: false) === ArrangeTab::KEY,
    );

    expect($section)->toBeInstanceOf(Section::class)
        ->and(ArrangeTab::KEY)->toStartWith(DefaultPageConfigurator::LAYOUT_SECTION_KEY_PREFIX);

    $tab = $section;

    while ($tab instanceof Component && ! $tab instanceof Tab) {
        $tab = $tab->getContainer()->getParentComponent();
    }

    // A section of the Layout tab, not of Advanced.
    expect($tab)->toBeInstanceOf(Tab::class);
    assert($tab instanceof Tab);
    expect($tab->getLabel())->toBe(__('capell-admin::tab.layout'));
});

it('sends the picked widget to the one container of the layout and says to save', function (): void {
    [, $editor] = editorFor();
    $widget = Widget::factory()->create(['status' => true]);

    $editor->callAction(addToPageAction(), arguments: ['widget' => $widget->getKey()])
        ->assertHasNoErrors()
        ->assertDispatched('add-widgets-to-container', containerKey: 'main', widgets: [$widget->getKey()])
        ->assertNotified(__('capell-layout-builder::message.widget_added_to_page'));
});

it('asks which container only when the layout has more than one, and sends to the chosen one', function (): void {
    [, $editor] = editorFor(['main' => ['widgets' => []], 'sidebar' => ['widgets' => []]]);
    $widget = Widget::factory()->create(['status' => true]);

    $editor->callAction(addToPageAction(), data: ['container' => 'sidebar'], arguments: ['widget' => $widget->getKey()])
        ->assertHasNoErrors()
        ->assertDispatched('add-widgets-to-container', containerKey: 'sidebar', widgets: [$widget->getKey()]);
});

it('refuses a widget that is switched off', function (): void {
    [, $editor] = editorFor();
    $widget = Widget::factory()->create(['status' => false]);

    $editor->callAction(addToPageAction(), arguments: ['widget' => $widget->getKey()])
        ->assertNotDispatched('add-widgets-to-container')
        ->assertNotified(__('capell-layout-builder::message.widget_unavailable'));
});

it('refuses the action when the user cannot update the page', function (): void {
    [, $editor] = editorFor();
    $widget = Widget::factory()->create(['status' => true]);

    // Another user takes over the session, one with no right to update pages.
    test()->actingAs(User::factory()->createOne());

    expect(fn () => $editor->callAction(addToPageAction(), arguments: ['widget' => $widget->getKey()]))
        ->toThrow(ActionNotResolvableException::class);

    $editor->assertNotDispatched('add-widgets-to-container');
});

it('refuses the action when the layout has no container to add to', function (): void {
    [, $editor] = editorFor([]);
    $widget = Widget::factory()->create(['status' => true]);

    expect(fn () => $editor->callAction(addToPageAction(), arguments: ['widget' => $widget->getKey()]))
        ->toThrow(ActionNotResolvableException::class);

    $editor->assertNotDispatched('add-widgets-to-container');
});

it('stores the widget in the chosen container once the page is saved', function (): void {
    [$page, $editor] = editorFor(['main' => ['widgets' => []], 'sidebar' => ['widgets' => []]]);
    $widget = Widget::factory()->create(['status' => true]);

    $editor->callAction(addToPageAction(), data: ['container' => 'sidebar'], arguments: ['widget' => $widget->getKey()]);

    /** @var array<int, array{name: string, params: array<string, mixed>}> $dispatches */
    $dispatches = $editor->effects['dispatches'] ?? [];
    $dispatch = Arr::first($dispatches, static fn (array $event): bool => $event['name'] === 'add-widgets-to-container');
    $params = $dispatch['params'] ?? throw new RuntimeException('The page editor sent no add-widgets-to-container event.');

    // The browser hands the event to the page's mounted builder; the page save then tells it to save.
    $builder = Livewire::test(LayoutBuilder::class, [
        'record' => null,
        'siteId' => $page->site_id,
        'layoutId' => $page->layout_id,
        'pageId' => $page->getKey(),
        'pageClass' => $page::class,
        'lazy' => false,
    ])->dispatch('add-widgets-to-container', ...$params);

    $editor->call('save')->assertHasNoFormErrors()->assertDispatched('save-layout');

    $builder->dispatch('save-layout', withNotifications: true);

    $containers = Layout::query()->whereKey($page->layout_id)->firstOrFail()->containers;

    expect(data_get($containers, 'sidebar.widgets.0.widget_key'))->toBe($widget->key)
        ->and(data_get($containers, 'main.widgets'))->toBe([]);
});

it('offers the containers of the layout picked in the form, before it is saved', function (): void {
    [, $editor] = editorFor(['main' => ['widgets' => []]]);
    $other = Layout::factory()->createOne(['name' => 'Footer layout', 'site_id' => null, 'containers' => ['footer' => ['widgets' => []]]]);
    $widget = Widget::factory()->create(['status' => true]);

    $editor->set('data.layout_id', $other->getKey())
        ->callAction(addToPageAction(), arguments: ['widget' => $widget->getKey()])
        ->assertDispatched('add-widgets-to-container', containerKey: 'footer', widgets: [$widget->getKey()]);
});

/**
 * Signs in someone limited to the page's site, with only these permissions.
 *
 * @param  array<int, string>  $permissions
 */
function actAsSiteUserWith(Page $page, array $permissions): void
{
    config()->set('auth.providers.users.model', LayoutBulkChangeScopedUser::class);

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $user = LayoutBulkChangeScopedUser::query()->create([
        'name' => 'Site editor',
        'email' => 'add-to-page-editor-' . count($permissions) . '@example.test',
        'password' => 'password',
    ]);
    $user->givePermissionTo($permissions);

    $userId = $user->getKey();
    $siteId = $page->site_id;
    assert(is_int($userId) && is_int($siteId));
    LayoutBulkChangeScopedUser::$assignedSiteIdsByUser[$userId] = [$siteId];

    test()->actingAs($user);
}

it('refuses the action to someone who can update the page but not edit its layout', function (): void {
    [$page, $editor] = editorFor();
    $widget = Widget::factory()->create(['status' => true]);

    // The editor is open; the session now belongs to someone with page rights only.
    actAsSiteUserWith($page, ['Update:Page']);

    // Page rights are real; only the layout is out of reach.
    expect(Gate::allows('update', $page))->toBeTrue()
        ->and(Gate::allows('update', $page->layout))->toBeFalse();

    expect(fn () => $editor->callAction(addToPageAction(), arguments: ['widget' => $widget->getKey()]))
        ->toThrow(ActionNotResolvableException::class);
});

it('leaves one Save in the admin page editor, and keeps Save layout wherever no page form saves it', function (): void {
    [$page] = editorFor();
    $mount = [
        'siteId' => $page->site_id,
        'layoutId' => $page->layout_id,
        'pageId' => $page->getKey(),
        'pageClass' => $page::class,
        'lazy' => false,
    ];

    // The admin page editor: its Save dispatches save-layout to the builder.
    Livewire::test(LayoutBuilder::class, [...$mount, 'savedByPageForm' => true])->assertActionHidden('saveLayout');

    // The front-end editing modal mounts the builder for a page with no page form around it.
    Livewire::test(LayoutBuilder::class, $mount)->assertActionVisible('saveLayout');

    // The Layout screen.
    Livewire::test(LayoutBuilder::class, ['layoutId' => $page->layout_id, 'lazy' => false])->assertActionVisible('saveLayout');
});

it('keeps Save layout in the page editor when a draft handler saves the page without saving the layout', function (): void {
    app()->offsetUnset('capell.workspace.page-draft-handler');
    expect(ArrangeTab::pageSaveSavesLayout())->toBeTrue();

    app()->bind('capell.workspace.page-draft-handler', static fn (): object => new stdClass);
    expect(ArrangeTab::pageSaveSavesLayout())->toBeFalse();
});

it('says the layout was not saved when the page saved but its layout save failed', function (): void {
    [$page] = editorFor();
    $layout = $page->layout()->firstOrFail();
    $layout->forceFill(['updated_at' => now()->subMinute()])->saveQuietly();

    $builder = Livewire::test(LayoutBuilder::class, [
        'siteId' => $page->site_id,
        'layoutId' => $layout->getKey(),
        'pageId' => $page->getKey(),
        'pageClass' => $page::class,
        'savedByPageForm' => true,
        'lazy' => false,
    ])->set('layoutModified', true);

    // Another editor saves the layout first, so this save is refused as stale.
    $layout->forceFill(['updated_at' => now()])->save();

    $builder->call('saveLayoutAfterRecordSaved', withNotifications: true)
        ->assertHasErrors('layoutConflict')
        ->assertNotified(__('capell-layout-builder::message.layout_not_saved_with_page'));
});
