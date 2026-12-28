<?php

declare(strict_types=1);

use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Database\Factories\TranslationFactory;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\Frontend\Actions\BuildPublicMainLayoutDataAction;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\MainContentRenderHookData;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Facades\Frontend;
use Capell\Frontend\Support\State\FrontendState;
use Capell\LayoutBuilder\Actions\BuildPublicLayoutGraphAction;
use Capell\LayoutBuilder\Actions\Fragments\BuildLayoutBuilderFragmentReferenceAction;
use Capell\LayoutBuilder\Actions\WidgetSnapshots\BuildPublicWidgetInteractionLocatorsAction;
use Capell\LayoutBuilder\Actions\WidgetSnapshots\RebuildPublicWidgetSnapshotsAction;
use Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadContributor;
use Capell\LayoutBuilder\Data\PublicLayoutContainerData;
use Capell\LayoutBuilder\Enums\LayoutTypeEnum;
use Capell\LayoutBuilder\Models\PublicWidgetSnapshot;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\LayoutBuilderRuntimeManifestContributor;
use Capell\LayoutBuilder\Support\RenderHooks\RegisterMainContentLayoutHook;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderRuntimePreloadWidget;
use Capell\LayoutBuilder\Tests\Fixtures\WidgetExtensions\ExampleWidgetExtensionDefinition;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;

use function Pest\Laravel\get;

require_once dirname(__DIR__, 5) . '/tests/Packages/Support/ThemeLayoutNativeSupport.php';

beforeEach(function (): void {
    CapellLayoutManager::clearContainerWidgets();
    // The probe prints the container it rendered in, so each container's output is distinct.
    $path = dirname(__DIR__, 2) . '/Fixtures/views/prepared-layout';
    View::addNamespace('lb-prepared', $path);
    Blade::anonymousComponentPath($path, 'lb-prepared');
    resolve(RenderableRegistry::class)->register(new RenderableDefinitionData(
        key: 'prepared-test-widget',
        type: 'layout-widget',
        blade: 'lb-prepared::probe',
    ));
});

afterEach(function (): void {
    CapellLayoutManager::clearContainerWidgets();
});

/**
 * @return array<string, array<string, mixed>>
 */
function hiddenContainerLayout(string $widgetKey): array
{
    return [
        'main' => ['widgets' => [['widget_key' => $widgetKey, 'occurrence' => 1]]],
        'promo' => [
            'meta' => ['hidden' => true, 'html_class' => 'hidden-promo-shell'],
            'widgets' => [['widget_key' => $widgetKey, 'occurrence' => 1]],
        ],
    ];
}

it('leaves a hidden container out of the public page and still renders the other containers', function (): void {
    [$pageUrl] = layoutNativeThemeCreatePage('default', 'Hidden container');
    $page = Page::query()->where('meta->theme_demo->surface', 'homepage')->firstOrFail();
    $layout = $page->layout ?? throw new LogicException('Expected a layout.');
    $widget = Widget::factory()->create(['key' => 'hidden-container-probe', 'component' => 'prepared-test-widget']);
    $layout->forceFill(['containers' => hiddenContainerLayout($widget->key)])->save();
    CapellLayoutManager::clearContainerWidgets();

    // Anonymous request through the real page route: what a visitor receives.
    $html = (string) get($pageUrl->full_url)->assertOk()->getContent();

    expect($html)->toContain('Third-party widget main:1')
        ->not->toContain('Third-party widget promo:1')
        ->not->toContain('hidden-promo-shell')
        ->not->toContain('layout-container-' . substr(hash('sha256', 'promo'), 0, 16));
});

/**
 * @param  array<string, mixed>  $containers
 */
function publicPageWithOwnContent(string $themeKey, array $containers): string
{
    [$pageUrl] = layoutNativeThemeCreatePage($themeKey, 'Own content');
    $page = Page::query()
        ->where('meta->theme_demo->theme_key', $themeKey)
        ->where('meta->theme_demo->surface', 'homepage')
        ->firstOrFail();
    $page->translations()->get()->each(fn (Translation $translation): bool => $translation->forceFill([
        'title' => 'Opening soon',
        'content' => '<p>Wording that is still being checked.</p>',
    ])->save());
    $layout = $page->layout ?? throw new LogicException('Expected a layout.');
    $layout->forceFill(['containers' => $containers])->save();
    CapellLayoutManager::clearContainerWidgets();

    return (string) get($pageUrl->full_url)->assertOk()->getContent();
}

it('leaves one hidden widget out of the public page, with nothing that says it is there', function (): void {
    [$pageUrl] = layoutNativeThemeCreatePage('default', 'Hidden widget');
    $page = Page::query()->where('meta->theme_demo->surface', 'homepage')->firstOrFail();
    $layout = $page->layout ?? throw new LogicException('Expected a layout.');
    $widget = Widget::factory()->create(['key' => 'hidden-widget-probe', 'component' => 'prepared-test-widget']);
    $place = static fn (int $occurrence, bool $hidden): array => ['widget_key' => $widget->key, 'occurrence' => $occurrence, 'meta' => ['hidden' => $hidden]];
    $layout->forceFill(['containers' => [
        'main' => ['widgets' => [$place(1, false), $place(2, true), $place(3, false)]],
        'promo' => ['meta' => ['html_class' => 'emptied-promo-shell'], 'widgets' => [$place(1, true)]],
    ]])->save();
    CapellLayoutManager::clearContainerWidgets();

    $html = (string) get($pageUrl->full_url)->assertOk()->getContent();

    expect($html)->toContain('Third-party widget main:1')
        ->toContain('Third-party widget main:3')
        ->not->toContain('Third-party widget main:2')
        ->not->toContain('Third-party widget promo:1')
        // A section with nothing left in it leaves no empty band.
        ->not->toContain('emptied-promo-shell')
        ->not->toContain('hidden-widget-probe')
        ->not->toContain('data-clb');
});

it('shows nothing of the page when everything in its only main container is hidden', function (string $themeKey, bool $wholeContainer): void {
    $hidden = ['meta' => ['hidden' => true]];
    $html = publicPageWithOwnContent($themeKey, [
        'main' => [
            ...($wholeContainer ? $hidden : []),
            'widgets' => [['widget_key' => 'page-content', 'occurrence' => 1, ...($wholeContainer ? [] : $hidden)]],
        ],
    ]);
    preg_match('/<main\b.*?<\/main>/s', $html, $main);

    expect($main[0] ?? '')->not->toBe('')
        ->not->toContain('Wording that is still being checked.')
        ->not->toContain('Opening soon');
})->with(['default', 'blog', 'business', 'knowledge', 'platform'])->with(['the container' => true, 'its one widget' => false]);

it('still shows the content of a page without main containers', function (array $containers): void {
    expect(publicPageWithOwnContent('default', $containers))->toContain('Wording that is still being checked.');
})->with([
    'no containers' => [[]],
    'only a hidden footer container' => [['footer' => ['meta' => ['hidden' => true, 'area' => 'footer'], 'widgets' => []]]],
]);

it('gives the default Core layout no page content to print for a hidden main container', function (): void {
    $layout = Layout::factory()->create(['containers' => ['main' => ['meta' => ['hidden' => true], 'widgets' => []]]]);
    $page = Page::factory()->layout($layout)->withTranslations(Language::factory()->create(), ['title' => 'Opening soon', 'content' => '<p>Wording that is still being checked.</p>'])->create();
    $page->setRelation('translation', $page->translations()->firstOrFail());

    $data = BuildPublicMainLayoutDataAction::run($layout, $page, null, [], null, null, null);

    expect(trim($data->contentHtml))->toBe('');
});

it('counts the page slot as handled only when the slot itself is hidden', function (string $widgetKey, bool $wholeContainer, bool $handled): void {
    resolve(WidgetCreator::class)->pageSlotWidget();
    Widget::factory()->create(['key' => 'opening-hours', 'meta' => null]);
    $layout = Layout::factory()->create(['containers' => [
        'main' => ['meta' => ['hidden' => $wholeContainer], 'widgets' => [['widget_key' => $widgetKey, 'occurrence' => 1, 'meta' => ['hidden' => ! $wholeContainer]]]],
    ]]);
    $data = new MainContentRenderHookData(layout: $layout, page: Page::factory()->layout($layout)->create(), pageSlot: 'Listing');

    $output = new RegisterMainContentLayoutHook()->render(new RenderHookContext(RenderHookLocation::MainContent->value, $data));

    expect(trim($output))->toBe('')
        ->and($data->slotRendered)->toBe($handled);
})->with([
    'the slot in a hidden container' => ['page-slot', true, true],
    'the slot by itself' => ['page-slot', false, true],
    'another widget in a hidden container' => ['opening-hours', true, false],
    'another widget by itself' => ['opening-hours', false, false],
]);

it('skips a widget with an unregistered renderable, logs it and renders the rest of the public page', function (): void {
    [$pageUrl] = layoutNativeThemeCreatePage('default', 'Unregistered widget');
    $page = Page::query()->where('meta->theme_demo->surface', 'homepage')->firstOrFail();
    $layout = $page->layout ?? throw new LogicException('Expected a layout.');
    $broken = Widget::factory()->create(['key' => 'unregistered-probe', 'component' => 'widgets.never-registered']);
    $working = Widget::factory()->create(['key' => 'registered-probe', 'component' => 'prepared-test-widget']);
    $layout->forceFill(['containers' => ['main' => ['widgets' => [
        ['widget_key' => $broken->key, 'occurrence' => 1],
        ['widget_key' => $working->key, 'occurrence' => 1],
    ]]]])->save();
    CapellLayoutManager::clearContainerWidgets();
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$warnings): void {
        if ($log->level === 'warning' && isset($log->context['widget_key'])) {
            $warnings[] = [$log->context['widget_key'], $log->context['reason']];
        }
    });

    // A visit is a request of its own; saving the layout above has already drawn the widget once.
    Context::flush();

    $html = (string) get($pageUrl->full_url)->assertOk()->getContent();

    expect($html)->toContain('Third-party widget main:1')
        ->not->toContain('never-registered')
        ->not->toContain('unregistered-probe')
        ->not->toContain('is not registered');

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0][0])->toBe('unregistered-probe')
        ->and($warnings[0][1])->toContain('widgets.never-registered');
});

it('leaves a hidden container and its widgets out of the public layout graph', function (): void {
    $language = Language::factory()->create(['status' => true]);
    $site = Site::factory()->language($language)->withTranslations($language)->create(['status' => true]);
    $widget = Widget::factory()->create(['key' => 'hidden-graph-probe', 'status' => true]);
    $layout = Layout::factory()->site($site)->create(['containers' => hiddenContainerLayout($widget->key)]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();

    $graph = BuildPublicLayoutGraphAction::run($layout, $page, $language);

    expect(array_map(static fn (PublicLayoutContainerData $container): string => $container->key, $graph->containers))->toBe(['main'])
        ->and($graph->containers[0]->widgets)->toHaveCount(1);
});

it('leaves one hidden widget out of the public layout graph', function (): void {
    $language = Language::factory()->create(['status' => true]);
    $site = Site::factory()->language($language)->withTranslations($language)->create(['status' => true]);
    Widget::factory()->create(['key' => 'shown-in-graph', 'status' => true]);
    Widget::factory()->create(['key' => 'hidden-in-graph', 'status' => true]);
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => [
        ['widget_key' => 'hidden-in-graph', 'occurrence' => 1, 'meta' => ['hidden' => true]],
        ['widget_key' => 'shown-in-graph', 'occurrence' => 1],
    ]]]]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();

    $graph = BuildPublicLayoutGraphAction::run($layout, $page, $language);

    expect($graph->containers[0]->widgets)->toHaveCount(1)
        ->and(json_encode($graph->toArray(), JSON_THROW_ON_ERROR))->toContain('shown-in-graph')->not->toContain('hidden-in-graph');
});

it('answers a fragment request for a hidden widget with a 404', function (bool $wholeContainer): void {
    $language = Language::factory()->create(['status' => true]);
    $site = Site::factory()->language($language)->withTranslations($language)->create(['status' => true]);
    $widget = Widget::factory()->create(['key' => 'hidden-fragment-widget', 'status' => true]);
    TranslationFactory::new()->translatable($widget)->language($language)->create(['title' => 'Hidden fragment widget']);
    $containers = hiddenContainerLayout($widget->key);
    if (! $wholeContainer) {
        $containers['promo'] = ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1, 'meta' => ['hidden' => true]]]];
    }
    $layout = Layout::factory()->site($site)->create(['status' => true, 'containers' => $containers]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create([
        'visible_from' => now()->subDay(),
        'visible_until' => null,
    ]);

    app()->singleton('test.hidden-container-fragment-contributor', fn (): PublicLayoutWidgetPayloadContributor => new class implements PublicLayoutWidgetPayloadContributor
    {
        public function priority(): int
        {
            return 100;
        }

        public function data(Widget $widget, Page $page, Language $language, string $containerKey, int $occurrence): array
        {
            return [];
        }

        public function html(Widget $widget, Page $page, Language $language, string $containerKey, int $occurrence): string
        {
            return '<section>Fragment from ' . $containerKey . '</section>';
        }
    });
    app()->tag('test.hidden-container-fragment-contributor', PublicLayoutWidgetPayloadContributor::TAG);

    Frontend::clearResolvedInstance(FrontendContextReader::class);
    app()->instance(FrontendContextReader::class, (new FrontendState)
        ->withSite($site)
        ->withLanguage($language)
        ->withPage($page)
        ->withLayout($layout));

    $url = static fn (string $containerKey): string => route('capell-layout-builder.fragments.show', [
        'reference' => BuildLayoutBuilderFragmentReferenceAction::run($containerKey, 1, $widget) ?? throw new LogicException('Expected a reference.'),
    ], absolute: false);

    get($url('main'))->assertOk()->assertSee('Fragment from main', false);
    get($url('promo'))->assertNotFound()->assertDontSee('Fragment from promo', false);
})->with(['with its container' => true, 'by itself' => false]);

it('asks for no Livewire runtime when the only Livewire widget is in a hidden container', function (): void {
    Livewire::component('hidden-container-livewire-widget', LayoutBuilderRuntimePreloadWidget::class);
    resolve(RenderableRegistry::class)->register(new RenderableDefinitionData(
        key: 'hidden-container-livewire-widget',
        type: RenderableTypeEnum::LayoutWidget,
        blade: 'capell::widget.default',
        livewire: 'hidden-container-livewire-widget',
    ));
    $livewire = Widget::factory()->create([
        'blueprint_id' => Blueprint::factory()->type(LayoutTypeEnum::Widget->value)->create(['is_livewire' => true])->getKey(),
        'component' => 'hidden-container-livewire-widget',
        'is_livewire' => null,
        'meta' => null,
    ]);
    $blade = Widget::factory()->create(['key' => 'hidden-container-blade-widget']);
    $layout = Layout::factory()->create(['containers' => [
        'main' => ['widgets' => [['widget_key' => $blade->key, 'occurrence' => 1]]],
        'promo' => ['meta' => ['hidden' => true], 'widgets' => [['widget_key' => $livewire->key, 'occurrence' => 1]]],
    ]]);
    $context = Mockery::mock(FrontendContextReader::class);
    $context->shouldReceive('layout')->andReturn($layout);
    $manifest = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);

    resolve(LayoutBuilderRuntimeManifestContributor::class)->contribute($context, $manifest);

    expect($manifest->usesAlpine)->toBeTrue()
        ->and($manifest->usesLivewire)->toBeFalse()
        ->and($manifest->usesIslands)->toBeFalse();
});

it('builds no public snapshot or lazy locator for an inline widget in a hidden container', function (): void {
    resolve(WidgetExtensionRegistry::class)->register(ExampleWidgetExtensionDefinition::make());
    $inline = static fn (string $instanceId): array => [
        'type' => 'capell-app.slideshow',
        'data' => ['title' => 'Inline ' . $instanceId, '__capell' => ['instance_id' => $instanceId, 'state_version' => 2]],
    ];
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->id]);
    SiteDomain::query()->updateOrCreate(
        ['site_id' => $site->id, 'domain' => 'localhost', 'path' => null],
        ['scheme' => 'http', 'port' => request()->getPort(), 'language_id' => $language->id, 'status' => true, 'default' => true],
    );
    $layout = Layout::factory()->site($site)->create(['containers' => [
        'main' => ['widgets' => [$inline('shown-inline')]],
        'promo' => ['meta' => ['hidden' => true], 'widgets' => [$inline('hidden-inline')]],
    ]]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language, ['title' => 'Inline page', 'content' => []])->createOne();
    $page->setRelation('translation', $page->translations()->firstOrFail());

    $context = new FrontendRenderContextData($page, $site, $language, $layout, $site->theme);

    RebuildPublicWidgetSnapshotsAction::run($context);
    $locators = resolve(BuildPublicWidgetInteractionLocatorsAction::class)->build($context);

    expect(array_keys($locators))->toBe(['shown-inline'])
        ->and(PublicWidgetSnapshot::query()->count())->toBe(1)
        ->and(json_encode(PublicWidgetSnapshot::query()->sole()->encrypted_payload, JSON_THROW_ON_ERROR))->not->toContain('Inline hidden-inline');
});
