<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Actions\RenderAdminLayoutPreviewAction;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Livewire\Livewire;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

function canvasLookClass(string $class): string
{
    return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
}

function canvasLookLayout(): Layout
{
    $widget = Widget::factory()->create(['key' => 'hero', 'name' => 'Hero banner']);
    Translation::factory()->translatable($widget)->create(['title' => 'Summer sale']);

    return Layout::factory()->create(['containers' => [
        'main' => [
            'widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]],
            'meta' => ['area' => 'main', 'name' => 'Main content', 'colspan' => 8],
        ],
        'sidebar' => [
            'widgets' => [],
            'meta' => ['area' => 'sidebar', 'name' => 'Sidebar', 'colspan' => 4],
        ],
    ]]);
}

it('renders each widget as a compact row with edit, clone and delete actions', function (): void {
    $component = Livewire::test(LayoutBuilder::class, ['layout' => canvasLookLayout()]);
    $document = new RenderedHtml($component->html());
    $widget = '//article[@data-clb-preview-node-type="widget"]';

    expect($document->count($widget))->toBe(1)
        ->and($document->count($widget . '/div[' . canvasLookClass('clb-preview-row') . ']//*[' . canvasLookClass('clb-preview-row-name') . ' and normalize-space()="Hero banner"]'))->toBe(1)
        ->and($document->count($widget . '/div[' . canvasLookClass('clb-preview-rendered') . ']'))->toBe(1)
        ->and($document->count($widget . '//div[' . canvasLookClass('clb-preview-widget-actions') . ']/button[@data-clb-preview-action="edit"]'))->toBe(1)
        ->and($document->count($widget . '//button[@data-clb-preview-action="menu"][@aria-haspopup="menu"]'))->toBe(1)
        ->and($document->count($widget . '//*[@role="menu"]/button[@data-clb-preview-action="edit"][normalize-space()="' . __('capell-layout-builder::button.edit') . '"]'))->toBe(1)
        ->and($document->count($widget . '//*[@role="menu"]/button[@data-clb-preview-action="clone"][normalize-space()="' . __('capell-layout-builder::button.clone') . '"]'))->toBe(1)
        ->and($document->count($widget . '//*[@role="menu"]/button[@data-clb-preview-action="delete"][normalize-space()="' . __('capell-layout-builder::button.delete') . '"]'))->toBe(1)
        ->and($document->count('//*[' . canvasLookClass('clb-preview-container-header') . ']/div/button[last()][@data-clb-preview-action="add-widget"][@title]'))->toBe(1)
        ->and($document->count('//*[' . canvasLookClass('clb-preview-container-header') . ']/h3[normalize-space()="Main content"]'))->toBe(1)
        ->and($document->count('//*[' . canvasLookClass('clb-preview-region-heading') . ']'))->toBe(2)
        ->and($document->count('//*[' . canvasLookClass('clb-preview-region-label') . ' or ' . canvasLookClass('clb-preview-container-label') . ']'))->toBe(0)
        ->and($component->html())
        ->not->toContain('clb-preview-node-affordance');
});

it('shows a filament style empty state with an add widget button in an empty container', function (): void {
    $component = Livewire::test(LayoutBuilder::class, ['layout' => canvasLookLayout()])
        ->assertSee(__('capell-layout-builder::message.container_no_widgets_heading'))
        ->assertSee(__('capell-layout-builder::message.container_no_widgets_description'))
        ->assertDontSee('This container is empty.');

    $document = new RenderedHtml($component->html());
    $emptyState = '//*[' . canvasLookClass('clb-preview-empty-state') . ']';

    expect(__('capell-layout-builder::message.container_no_widgets_heading'))->toBe('No widgets yet')
        ->and($document->count($emptyState))->toBe(1)
        ->and($document->count($emptyState . '/h4[normalize-space()="No widgets yet"]'))->toBe(1)
        ->and($document->count($emptyState . '/button[@data-clb-preview-action="add-widget"][normalize-space()="' . __('capell-layout-builder::button.canvas_add_widget') . '"]'))->toBe(1)
        ->and($document->count('//*[@data-layout-builder-tree-container]//*[' . canvasLookClass('layout-builder-tree-empty') . ' and normalize-space()="No widgets yet"]'))->toBeGreaterThan(0);
});

it('renders one toolbar row with the switch to rows, history, a labelled structure button and save', function (): void {
    $component = Livewire::test(LayoutBuilder::class, ['layout' => canvasLookLayout()])
        ->call('layoutUpdated')
        ->assertDontSee('Preview breakpoint');

    $document = new RenderedHtml($component->html());
    $toolbar = '//*[@data-layout-builder-surface="toolbar"]';
    $actions = $toolbar . '/*[' . canvasLookClass('layout-builder-visual-actions') . ']';

    expect($document->count($toolbar . '/*[@data-layout-builder-surface="breakpoint-controls"]/following-sibling::*[1][' . canvasLookClass('layout-builder-visual-actions') . ']'))->toBe(1)
        ->and($document->count($actions . '/button[@data-layout-builder-action="show-as-rows"][normalize-space()="' . __('capell-layout-builder::button.show_as_rows') . '"]'))->toBe(1)
        ->and($document->count($actions . '/button[@data-layout-builder-action="show-as-rows"]/following-sibling::*[1][@data-layout-builder-surface="history-actions"]'))->toBe(1)
        ->and($document->count($actions . '/button[' . canvasLookClass('layout-builder-panel-toggle') . '][@x-ref="treeToggle"][@title="Layout structure"][normalize-space()="' . __('capell-layout-builder::button.structure') . '"]'))->toBe(1)
        ->and($document->count($actions . '/*[' . canvasLookClass('layout-builder-editor-status-unsaved') . '][normalize-space()="' . __('capell-layout-builder::message.layout_unsaved_badge') . '"]/following-sibling::*[' . canvasLookClass('layout-builder-command-save') . ']'))->toBe(1)
        ->and($document->count('//*[' . canvasLookClass('layout-builder-preview-context') . ']'))->toBe(0)
        ->and($document->count('//*[@data-layout-builder-surface="editor-mode"]'))->toBe(0);
});

it('says in the full-screen bar that a shared layout changes other pages, with its answers behind the arrow', function (): void {
    $site = Site::factory()->createOne();
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => []]]]);
    $page = Page::factory()->for($site)->createOne(['layout_id' => $layout->getKey()]);
    Page::factory()->count(2)->for($site)->create(['layout_id' => $layout->getKey()]);

    $component = Livewire::test(LayoutBuilder::class, [
        'siteId' => $site->getKey(),
        'layoutId' => $layout->getKey(),
        'pageId' => $page->getKey(),
        'pageClass' => Page::class,
        'fullScreen' => true,
    ])
        ->assertDontSee('Shared with 2 other pages')
        ->assertDontSee('Changes here will affect every other page using this layout.')
        ->assertDontSee('This layout is shared with 2 other pages.');

    $document = new RenderedHtml($component->html());
    $place = static fn (string $name): string => '//template[contains(@x-teleport, "' . $name . '")]';

    expect($document->count('//aside[@data-layout-builder-surface="layout-usage"]'))->toBe(0)
        ->and($document->count($place('bar-now') . '//span[normalize-space()="Also changes 2 other pages"]'))->toBe(1)
        ->and($document->count($place('bar-save') . '//*[@role="menu"]//a[normalize-space()="' . __('capell-layout-builder::button.view_pages_using_layout') . '"]'))->toBe(1)
        ->and($document->count($place('bar-save') . '//*[@role="menu"]//*[@*[name()="wire:click" and contains(., "useLayoutOnThisPageOnly")]][normalize-space()="' . __('capell-layout-builder::button.use_layout_on_this_page_only') . '"]'))->toBe(1);
});

it('says nothing about other pages in the full-screen bar while the layout is used by this page alone', function (): void {
    $site = Site::factory()->createOne();
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => []]]]);
    $page = Page::factory()->for($site)->createOne(['layout_id' => $layout->getKey()]);

    $document = new RenderedHtml(Livewire::test(LayoutBuilder::class, [
        'siteId' => $site->getKey(),
        'layoutId' => $layout->getKey(),
        'pageId' => $page->getKey(),
        'pageClass' => Page::class,
        'fullScreen' => true,
    ])->html());

    expect($document->count('//template[contains(@x-teleport, "bar-now")]'))->toBe(1)
        ->and($document->count('//template[contains(@x-teleport, "bar-now")]//span'))->toBe(0);
});

it('leaves layout changes out of the canvas for people who can only edit content', function (): void {
    $widget = Widget::factory()->create(['key' => 'hero', 'name' => 'Hero banner']);

    $preview = RenderAdminLayoutPreviewAction::run(
        containers: [
            'main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]], 'meta' => ['name' => 'Main content']],
            'sidebar' => ['widgets' => [], 'meta' => ['name' => 'Sidebar']],
        ],
        containerWidgets: ['main' => [0 => $widget]],
        assets: [],
        page: null,
        canEditLayout: false,
    );
    $document = new RenderedHtml($preview->html);

    expect($document->count('//button[@data-clb-preview-action="edit"]'))->toBe(2)
        ->and($document->count('//button[@data-clb-preview-action="clone" or @data-clb-preview-action="delete" or @data-clb-preview-action="add-widget"]'))->toBe(0)
        ->and($preview->html)
        ->toContain(e(__('capell-layout-builder::message.container_no_widgets_read_only')))
        ->not->toContain(e(__('capell-layout-builder::message.container_no_widgets_description')));
});

it('offers no layout changes on a container linked to a preset until it is detached', function (): void {
    $widget = Widget::factory()->create(['key' => 'hero', 'name' => 'Hero banner']);

    $preview = RenderAdminLayoutPreviewAction::run(
        containers: [
            'main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]], 'meta' => ['name' => 'Main content']],
            'sidebar' => ['widgets' => [], 'meta' => ['name' => 'Sidebar']],
        ],
        containerWidgets: ['main' => [0 => $widget]],
        assets: [],
        page: null,
        lockedContainerKeys: ['main'],
    );
    $document = new RenderedHtml($preview->html);
    $main = '//section[@data-clb-preview-node-type="container"][.//h3[normalize-space()="Main content"]]';

    expect($document->count($main . '//button[@data-clb-preview-action="clone" or @data-clb-preview-action="delete" or @data-clb-preview-action="add-widget"]'))->toBe(0)
        ->and($document->count($main . '//button[@data-clb-preview-action="edit"]'))->toBeGreaterThan(0)
        ->and($document->count('//button[@data-clb-preview-action="add-widget"]'))->toBe(1);
});

it('routes canvas row actions to the existing editor actions and remembers the preview choice', function (): void {
    $component = Livewire::test(LayoutBuilder::class, ['layout' => canvasLookLayout()]);

    $outcomes = canvasLookEditorOutcomes($component->__get('effects'), <<<'JS_WRAP'
    (async () => {
    const storage = new Map();
    window.localStorage = {getItem: key => storage.has(key) ? storage.get(key) : null, setItem: (key, value) => storage.set(key, value)};
    const makeEditor = () => {
        const editor = window.capellLayoutBuilderVisualEditor({canvasViewStorageKey: 'canvas-view:7'});
        editor.$el = {querySelectorAll() { return []; }, querySelector() { return null; }};
        editor.$nextTick = callback => callback();
        return editor;
    };
    const editor = makeEditor();
    const host = {dataset: {}};
    editor.$refs = {previewHost: host};
    const defaultView = editor.readCanvasView();
    editor.setCanvasView('preview');
    const remembered = makeEditor().readCanvasView();
    editor.toggleCanvasView();
    const toggledBack = {view: editor.canvasView, host: host.dataset.canvasView, stored: storage.get('canvas-view:7')};

    editor.$refs = {previewHost: null};
    const calls = [];
    const mounted = [];
    editor.$wire = {
        async $call(action, ...args) { calls.push([action, ...args]); },
        async mountAction(name, args) { mounted.push({name, args}); },
    };
    window.Alpine = {evaluate: () => editor.$wire};
    editor.previewContainerActions = {container: {type: 'container', containerKey: 'sidebar', position: 3, widgetCount: 0, canEditLayout: true}};
    editor.previewWidgetActions = {widget: {type: 'widget', containerKey: 'main', widgetIndex: 2, label: 'Hero banner', canEditLayout: true}};
    const control = (action, node) => {
        const element = new HTMLElement();
        element.dataset = {clbPreviewAction: action};
        element.closest = () => ({dataset: {clbPreviewNode: node}});
        element.classList = {toggle() {}};
        element.toggleAttribute = () => {};
        element.setAttribute = () => {};
        return element;
    };
    await editor.handlePreviewControl(control('add-widget', 'container'));
    await editor.handlePreviewControl(control('edit', 'widget'));
    const selectedAfterEdit = editor.selectedNode;
    await editor.handlePreviewControl(control('clone', 'widget'));
    await editor.handlePreviewControl(control('delete', 'widget'));
    console.log(JSON.stringify({defaultView, remembered, toggledBack, mounted, calls, selectedAfterEdit}));
    })().catch(error => { console.error(error); process.exitCode = 1; });
    JS_WRAP);

    expect($outcomes)->toBe([
        'defaultView' => 'rows',
        'remembered' => 'preview',
        'toggledBack' => ['view' => 'rows', 'host' => 'rows', 'stored' => 'rows'],
        'mounted' => [
            ['name' => 'addWidget', 'args' => ['containerKey' => 'sidebar']],
            ['name' => 'editWidget', 'args' => ['containerKey' => 'main', 'widgetIndex' => 2]],
            ['name' => 'duplicateWidget', 'args' => ['containerKey' => 'main', 'widgetIndex' => 2]],
            ['name' => 'removeWidget', 'args' => ['containerKey' => 'main', 'widgetIndex' => 2]],
        ],
        'calls' => [],
        'selectedAfterEdit' => 'widget',
    ]);
});

/** @return array<string, mixed> */
function canvasLookEditorOutcomes(mixed $effects, string $scenario): array
{
    $node = (new ExecutableFinder)->find('node');
    if ($node === null || ! is_dir(dirname(__DIR__, 5) . '/node_modules')) {
        TestCase::markTestSkipped('Visual editor interactions require the optional Node tooling.');
    }

    $scripts = data_get($effects, 'scripts', []);
    throw_unless(is_array($scripts), RuntimeException::class, 'Expected the rendered Livewire scripts.');
    $source = '';
    foreach ($scripts as $script) {
        throw_unless(is_string($script), RuntimeException::class, 'Expected a rendered script.');
        preg_match_all('/<script[^>]*>(.*?)<\/script>/s', $script, $matches);
        $source .= implode("\n", $matches[1]);
    }

    // Through the input: one argument may hold 128 KB on Linux, and the editor's script is longer than that.
    $process = new Process([$node, '-'], dirname(__DIR__, 5), input: 'global.window = {requestAnimationFrame: callback => callback(), setTimeout: callback => callback()}; global.document = {activeElement: null}; global.HTMLElement = class {}; ' . $source . "\n" . $scenario);
    $process->setTimeout(10)->run();
    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

    $outcomes = [];
    foreach (capell_json_array($process->getOutput()) as $key => $value) {
        throw_unless(is_string($key), RuntimeException::class, 'Expected named interaction outcomes.');
        $outcomes[$key] = $value;
    }

    return $outcomes;
}
