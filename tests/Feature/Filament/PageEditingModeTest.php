<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Filament\Extenders\VisualEditorPageHeaderActionExtender;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

/**
 * A page whose layout has a hero in its header and the page's content in main.
 *
 * @param  array<string, mixed>  $containers
 */
function editingModePage(?string $mode, ?array $containers = null): Page
{
    $site = Site::factory()
        ->withTranslations(siteDomainData: ['domain' => 'localhost', 'scheme' => 'http', 'path' => null])
        ->create(['default' => true]);
    Widget::factory()->create(['key' => 'mode-hero', 'name' => 'Spring hero']);
    resolve(WidgetCreator::class)->pageContentWidget();
    $layout = Layout::factory()->site($site)->create([
        'name' => 'Spring layout',
        'containers' => $containers ?? [
            'header' => ['widgets' => [['widget_key' => 'mode-hero', 'occurrence' => 1]]],
            'main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]]],
        ],
    ]);
    $type = Blueprint::factory()->page()->create(['meta' => $mode === null ? [] : [PageEditingMode::META_KEY => $mode]]);

    return Page::factory()->site($site)->type($type)->layout($layout)
        ->withTranslations(data: ['title' => 'Spring workshop', 'content' => '<p>Bring your own seeds</p>'])
        ->create();
}

/** @return list<string> */
function editingModeFieldNames(Testable $editor): array
{
    $livewire = $editor->instance();
    throw_unless($livewire instanceof HasSchemas, RuntimeException::class, 'Expected a schema-backed page.');
    $form = $livewire->getSchema('form');
    throw_unless($form instanceof Schema, RuntimeException::class, 'Expected the page form.');

    return array_values(array_map(static fn ($field): string => (string) $field->getName(), $form->getFlatFields()));
}

it('shows only the title and content for title and content, with no visual editor, outline or builder', function (): void {
    $this->actingAsAdmin();
    $page = editingModePage('simple');

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden(VisualEditorPageHeaderActionExtender::ACTION)
        ->assertDontSeeHtml('data-layout-builder-surface="page-outline"')
        ->assertDontSeeHtml(VisualEditorPage::getUrl(['record' => $page]))
        ->assertDontSeeHtml('capell-layout-builder::filament.layout-builder');

    expect(editingModeFieldNames($editor))->toContain('content');

    // The editor itself is closed to a page that has no layout tools.
    Livewire::test(VisualEditorPage::class, ['record' => $page->getRouteKey()])->assertForbidden();
});

it('shows the content, the Visual editor button and an outline linking each section into the editor for title, content and layout', function (?string $mode): void {
    $this->actingAsAdmin();
    $page = editingModePage($mode);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible(VisualEditorPageHeaderActionExtender::ACTION)
        ->assertSeeHtml('data-layout-builder-surface="page-outline"')
        ->assertSeeInOrder(['Header', 'Spring hero', 'Main'])
        ->assertSeeHtml(e(VisualEditorPage::urlFor($page, 'header')))
        ->assertSeeHtml(e(VisualEditorPage::urlFor($page, 'header', 0)))
        ->assertSeeHtml(e(VisualEditorPage::urlFor($page, 'main', 0)))
        // The full builder now lives in the visual editor only.
        ->assertDontSeeHtml('capell-layout-builder::filament.layout-builder');

    expect(editingModeFieldNames($editor))->toContain('content');
})->with([
    'chosen' => ['simple_visual'],
    'the default, when the page type never chose' => [null],
]);

it('leaves the content field out and keeps the outline and the button for title and layout', function (): void {
    $this->actingAsAdmin();
    $page = editingModePage('layout_first');

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible(VisualEditorPageHeaderActionExtender::ACTION)
        ->assertSeeHtml('data-layout-builder-surface="page-outline"');

    expect(editingModeFieldNames($editor))->not->toContain('content')
        ->and(editingModeFieldNames($editor))->toContain('title');
});

it('says in one line that a layout has no sections yet', function (): void {
    $this->actingAsAdmin();
    $page = editingModePage('simple_visual', containers: []);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeHtml('data-layout-builder-surface="page-outline-empty"')
        ->assertSeeText(__('capell-layout-builder::message.page_outline_empty'));
});

it('hides the button and outline from someone who may edit the page but not change its layout', function (): void {
    $page = editingModePage('simple_visual');

    // A page editor who may change this page's layout, but holds no rights on the layout itself.
    foreach (['View:Page', 'Update:Page', 'EditLayout:Page'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;

    $role = Role::findOrCreate('page-only-editor', 'web');
    $role->givePermissionTo(['View:Page', 'Update:Page', 'EditLayout:Page']);
    $site = $page->site;
    throw_unless($site instanceof Site, RuntimeException::class, 'Expected the page to have a site.');

    $editor = User::factory()->create();
    $editor->assignRoleForSite($site, $role);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);

    $this->actingAs($editor);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSuccessful()
        ->assertActionHidden(VisualEditorPageHeaderActionExtender::ACTION)
        ->assertDontSeeHtml('data-layout-builder-surface="page-outline"')
        ->assertDontSeeHtml(VisualEditorPage::getUrl(['record' => $page]));
});

it('opens the visual editor at the container and widget an outline link names', function (): void {
    $this->actingAsAdmin();
    $page = editingModePage('simple_visual');

    $editor = Livewire::withQueryParams(['container' => 'main', 'widget' => '0'])
        ->test(VisualEditorPage::class, ['record' => $page->getRouteKey()])
        ->instance();
    throw_unless($editor instanceof VisualEditorPage, RuntimeException::class, 'Expected the visual editor page.');

    expect($editor->layoutBuilderParameters())->toMatchArray(['initialContainerKey' => 'main', 'initialWidgetIndex' => 0]);

    $containerOnly = Livewire::withQueryParams(['container' => 'header'])
        ->test(VisualEditorPage::class, ['record' => $page->getRouteKey()])
        ->instance();
    throw_unless($containerOnly instanceof VisualEditorPage, RuntimeException::class, 'Expected the visual editor page.');

    expect($containerOnly->layoutBuilderParameters())->toMatchArray(['initialContainerKey' => 'header', 'initialWidgetIndex' => null]);

    // The builder selects the container itself when the link names no widget.
    Livewire::test(LayoutBuilder::class, [...$containerOnly->layoutBuilderParameters()])
        ->assertSet('selectedContainerKey', 'header')
        ->assertSet('selectedWidgetIndex', null);
});

it('passes on no container or widget from a malformed link', function (array $query): void {
    $this->actingAsAdmin();
    $page = editingModePage('simple_visual');

    $editor = Livewire::withQueryParams($query)
        ->test(VisualEditorPage::class, ['record' => $page->getRouteKey()])
        ->assertSuccessful()
        ->instance();
    throw_unless($editor instanceof VisualEditorPage, RuntimeException::class, 'Expected the visual editor page.');

    expect($editor->layoutBuilderParameters())->toMatchArray(['initialContainerKey' => null, 'initialWidgetIndex' => null]);
})->with([
    'container given as a list' => [['container' => ['main'], 'widget' => '0']],
    'empty container' => [['container' => '', 'widget' => '0']],
    'widget with no container' => [['widget' => '0']],
]);

it('opens on the named container, or the first one, when a link names a container or widget the layout does not have', function (array $query, ?int $widgetIndex, string $selected): void {
    $this->actingAsAdmin();
    $page = editingModePage('simple_visual');

    $editor = Livewire::withQueryParams($query)
        ->test(VisualEditorPage::class, ['record' => $page->getRouteKey()])
        ->instance();
    throw_unless($editor instanceof VisualEditorPage, RuntimeException::class, 'Expected the visual editor page.');

    expect($editor->layoutBuilderParameters()['initialWidgetIndex'])->toBe($widgetIndex);

    Livewire::test(LayoutBuilder::class, [...$editor->layoutBuilderParameters()])
        ->assertSet('selectedContainerKey', $selected)
        ->assertSet('selectedWidgetIndex', null);
})->with([
    'unknown container' => [['container' => 'footer', 'widget' => '0'], 0, 'header'],
    'widget past the end' => [['container' => 'main', 'widget' => '4'], 4, 'main'],
    'widget that is not a number' => [['container' => 'main', 'widget' => '0 or 1'], null, 'main'],
]);

it('renders the same public page in every mode', function (): void {
    $page = editingModePage('simple_visual');
    SetupPageUrlsAction::run($page);
    $url = $page->pageUrl()->firstOrFail()->full_url;
    $type = $page->blueprint;
    throw_unless($type instanceof Blueprint, RuntimeException::class, 'Expected the page to have a page type.');

    $html = [];

    foreach (PageEditingMode::cases() as $mode) {
        $type->forceFill(['meta' => [PageEditingMode::META_KEY => $mode->value]])->save();
        $html[$mode->value] = get($url)->assertOk()->getContent();
    }

    expect($html[PageEditingMode::Simple->value])->toContain('Bring your own seeds')
        ->and($html[PageEditingMode::SimpleVisual->value])->toBe($html[PageEditingMode::Simple->value])
        ->and($html[PageEditingMode::LayoutFirst->value])->toBe($html[PageEditingMode::Simple->value]);
});
