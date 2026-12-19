<?php

declare(strict_types=1);

use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Database\Factories\TranslationFactory;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\FrontendRenderContextData;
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
use Capell\LayoutBuilder\Support\LayoutBuilderRuntimeManifestContributor;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderRuntimePreloadWidget;
use Capell\LayoutBuilder\Tests\Fixtures\WidgetExtensions\ExampleWidgetExtensionDefinition;
use Illuminate\Support\Facades\Blade;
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

it('answers a fragment request for a widget in a hidden container with a 404', function (): void {
    $language = Language::factory()->create(['status' => true]);
    $site = Site::factory()->language($language)->withTranslations($language)->create(['status' => true]);
    $widget = Widget::factory()->create(['key' => 'hidden-fragment-widget', 'status' => true]);
    TranslationFactory::new()->translatable($widget)->language($language)->create(['title' => 'Hidden fragment widget']);
    $layout = Layout::factory()->site($site)->create(['status' => true, 'containers' => hiddenContainerLayout($widget->key)]);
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
});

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
