<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Dom\Element;
use Dom\HTMLDocument;
use Filament\Actions\Testing\TestAction;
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
        ->assertDontSeeText(__('capell-layout-builder::button.open_pages_in_visual_editor'))
        ->assertDontSeeHtml('data-layout-builder-surface="page-outline"')
        ->assertDontSeeHtml(VisualEditorPage::getUrl(['record' => $page]))
        ->assertDontSeeHtml('capell-layout-builder::filament.layout-builder');

    expect(editingModeFieldNames($editor))->toContain('content');

    // The editor itself is closed to a page that has no layout tools.
    Livewire::test(VisualEditorPage::class, ['record' => $page->getRouteKey()])->assertForbidden();
});

it('shows the content, the way into the visual editor and a list linking each item into the editor for title, content and layout', function (?string $mode): void {
    $this->actingAsAdmin();
    $page = editingModePage($mode);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeHtml('data-layout-builder-action="change-in-visual-editor"')
        ->assertSeeHtml('data-layout-builder-surface="page-outline"')
        ->assertSeeText('Spring hero')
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
        ->assertSeeHtml('data-layout-builder-action="change-in-visual-editor"')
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

function pageFormHtml(Page $page): HTMLDocument
{
    return HTMLDocument::createFromString(
        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful()->html(),
        LIBXML_NOERROR,
    );
}

/** @return list<string> */
function pageFormTexts(HTMLDocument $form, string $selector): array
{
    return array_map(
        static fn (Element $element): string => mb_trim((string) preg_replace('/\s+/', ' ', (string) $element->textContent)),
        iterator_to_array($form->querySelectorAll($selector), false),
    );
}

/** @return array{tabs: list<string>, open: int, name: string|null} */
function pageItemTabs(HTMLDocument $form): array
{
    $list = '[data-layout-builder-surface="page-outline"]';
    preg_match('/activeTab: (\d+)/', (string) $form->querySelector($list)?->getAttribute('x-data'), $open);

    return [
        'tabs' => pageFormTexts($form, $list . ' button[role="tab"]'),
        'open' => (int) ($open[1] ?? 0),
        'name' => $form->querySelector($list . ' [role="tablist"]')?->getAttribute('aria-label'),
    ];
}

it('shows each area as a tab in the layout\'s order with its number of items, and opens the first that has any', function (): void {
    $this->actingAsAdmin();
    $hero = ['widget_key' => 'mode-hero', 'occurrence' => 1];
    $page = editingModePage('simple_visual', containers: [
        'header' => ['widgets' => []],
        'sidebar' => ['widgets' => [$hero, ['widget_key' => 'mode-hero', 'occurrence' => 2]]],
        'main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]]],
    ]);

    $form = pageFormHtml($page);

    expect(pageItemTabs($form))->toBe([
        'tabs' => ['Header 0', 'Sidebar 2', 'Main 1'],
        'open' => 2,
        'name' => 'Items on this page',
    ])
        ->and(pageFormTexts($form, '[data-layout-builder-surface="page-area-empty"]'))
        ->toBe(['Nothing here yet'])
        // No heading: the tabs carry the name.
        ->and(pageFormTexts($form, 'h2, h3'))->not->toContain('Outline');
});

it('opens the first area when none has an item', function (): void {
    $this->actingAsAdmin();
    $page = editingModePage('simple_visual', containers: ['header' => ['widgets' => []], 'main' => ['widgets' => []]]);

    expect(pageItemTabs(pageFormHtml($page)))->toMatchArray(['tabs' => ['Header 0', 'Main 0'], 'open' => 1]);
});

it('opens the visual editor from one button beside the areas', function (): void {
    $this->actingAsAdmin();
    $page = editingModePage('simple_visual');
    $button = pageFormHtml($page)->querySelector('a[data-layout-builder-action="change-in-visual-editor"]');

    expect($button?->getAttribute('href'))->toBe(VisualEditorPage::urlFor($page))
        ->and(mb_trim((string) $button?->textContent))->toBe('Change in visual editor');
});

it('has one way into the visual editor in the page form, and none at its top', function (): void {
    $this->actingAsAdmin();
    $form = pageFormHtml(editingModePage('simple_visual'));

    expect($form->querySelectorAll('a[data-layout-builder-action="change-in-visual-editor"] svg')->length)->toBe(1)
        ->and($form->querySelectorAll('.fi-header-actions-ctn a[href*="visual-editor"]')->length)->toBe(0);
});

it('lets each person choose beside that button to open every page in the visual editor, and take it back', function (): void {
    $this->actingAsAdmin();
    $page = editingModePage('simple_visual');
    $choice = TestAction::make('openPagesInVisualEditor')->schemaComponent('page-opening-choice', schema: 'form');
    $opens = static fn (): mixed => ResolvePageEditorProviderAction::run($page->refresh())['url'];

    expect($opens())->toBe(EditPage::getUrl(['record' => $page]));

    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText('Always open pages in the visual editor');
    $box = static function () use ($form): string {
        preg_match('/<input[^>]*data-layout-builder-action="open-pages-in-visual-editor"[^>]*>/s', $form->html(), $found);

        return $found[0] ?? '';
    };
    // A plain tick box: empty is off, ticked is on.
    expect($box())->toContain('type="checkbox"')->not->toContain('checked=')
        // The page form saves a draft of the page on these; ticking the box changes nothing on the page.
        ->toContain('x-on:input.stop', 'x-on:change.stop');

    $form->callAction($choice);
    expect($box())->toContain('checked="checked"');

    expect($opens())->toBe(VisualEditorPage::getUrl(['record' => $page]));

    // The address of the page form still opens the page form.
    get(EditPage::getUrl(['record' => $page]))->assertOk();

    // Somebody else's pages open as before.
    $mine = auth()->user();
    assert($mine instanceof User);
    $this->actingAsAdmin();
    expect($opens())->toBe(EditPage::getUrl(['record' => $page]));

    $this->actingAs($mine);
    $form->callAction($choice);
    expect($opens())->toBe(EditPage::getUrl(['record' => $page]));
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
        ->assertDontSeeText(__('capell-layout-builder::button.open_pages_in_visual_editor'))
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
