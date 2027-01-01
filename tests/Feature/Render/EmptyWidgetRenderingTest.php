<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\FrontendRenderPayload;
use Capell\Frontend\Enums\FrontendRenderAudience;
use Capell\Frontend\Facades\Frontend;
use Capell\LayoutBuilder\Actions\InstallLayoutBuilderWidgetCatalogAction;
use Capell\LayoutBuilder\Actions\LayoutWidgets\WidgetShowsNothingAction;
use Capell\LayoutBuilder\Data\LayoutWidgetCatalogDefinitionData;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Enums\WidgetGeneralFieldEnum;
use Capell\LayoutBuilder\Enums\WidgetSourceEnum;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasRenderScope;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\ViewErrorBag;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

afterEach(function (): void {
    CapellLayoutManager::clearContainerWidgets();
});

// Outcome: a widget added to the catalogue is proved to show a visitor nothing until it is filled in.
// Read from the source, because a data set is built before the application can translate the names.
dataset('every catalog widget', static function (): array {
    preg_match_all("/\\bkey: '([^']+)'/", (string) file_get_contents(dirname(__DIR__, 3) . '/src/Data/LayoutWidgetCatalogDefinitionData.php'), $matches);

    // The hero is not in the catalogue: a site makes its own.
    $keys = [...$matches[1], 'hero'];

    return array_combine($keys, array_map(static fn (string $key): array => [$key], $keys));
});

/** @return array{string, Widget, Language} one section of a page that holds only this widget, drawn */
function drawWidgetSection(string $key, ?FrontendRenderAudience $audience = FrontendRenderAudience::Public, ?Closure $fill = null): array
{
    $language = Language::factory()->create(['code' => 'en']);
    $site = Site::factory()->create(['language_id' => $language->id]);
    resolve(InstallLayoutBuilderWidgetCatalogAction::class)->handle(collect([$language]), extraWidgets: true);
    if ($key === 'hero') {
        Widget::factory()->create(['key' => 'hero', 'name' => 'Hero', 'admin' => ['configurator' => 'Hero', 'asset_types' => ['section']], 'meta' => ['component' => WidgetComponentEnum::Hero->value]]);
    }

    $widget = Widget::query()->where('key', $key)->firstOrFail();
    $fill?->__invoke($widget, $language);
    $widget->load(['blueprint', 'media', 'image', 'assets.asset.translation', 'translation' => fn ($query) => $query->where('language_id', $language->id)]);

    $container = ['meta' => ['padding' => ['lg']], 'widgets' => [['widget_key' => $key, 'occurrence' => 1]]];
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => $container]]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();
    $page->load('translation', 'blueprint');
    $page->setRelation('site', $site);

    $reader = Mockery::mock(FrontendContextReader::class);
    foreach (['page' => $page, 'site' => $site, 'language' => $language, 'layout' => $layout, 'theme' => Theme::factory()->create(), 'params' => [], 'isError' => false, 'getFrontendData' => null] as $method => $value) {
        $reader->shouldReceive($method)->andReturn($value);
    }

    $reader->shouldReceive('setFrontendData')->andReturnSelf();
    $reader->shouldReceive('renderPayload')->andReturn(FrontendRenderPayload::fromBag(['renderAudience' => $audience]));
    Frontend::swap($reader);
    CapellLayoutManager::clearContainerWidgets();
    CapellLayoutManager::storeContainerWidget('main', $key, $widget, 1);

    $html = view('capell-layout-builder::components.layout.container', [
        'container' => $container,
        'containerKey' => 'main',
        'layout' => $layout,
        'page' => $page,
        'containerIndex' => 0,
        'colspan' => 12,
        'columnStart' => 0,
        'htmlClass' => '',
        'pageSlot' => null,
        'previousColspan' => null,
    ])->render();

    return [$html, $widget, $language];
}

function catalogComponent(string $key): ?WidgetComponentEnum
{
    if ($key === 'hero') {
        return WidgetComponentEnum::Hero;
    }

    foreach ([...LayoutWidgetCatalogDefinitionData::defaultCatalog(), ...LayoutWidgetCatalogDefinitionData::extraCatalog()] as $definition) {
        if ($definition->key === $key) {
            $component = $definition->meta['component'] ?? null;

            return $component instanceof WidgetComponentEnum ? $component : null;
        }
    }

    return null;
}

/** What an owner does: opens the widget in one of the three places it is edited, types in the boxes it finds there, saves. */
function typeIntoWidget(Widget $widget, Language $language, string $place, ?string $title = 'Quince heading', ?string $text = 'Quince sentence', bool $button = false): Testable
{
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');

    if ($place === 'own screen') {
        $form = Livewire::test(EditWidget::class, ['record' => $widget->getKey()]);
        $data = 'data';
    } else {
        $layout = Layout::factory()->site(Site::query()->latest('id')->firstOrFail())->create(['containers' => ['main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]]]]);
        $form = Livewire::test(LayoutBuilder::class, ['layout' => $layout]);
        $data = $place === 'panel' ? 'inspectorWidgetData' : 'mountedActions.0.data';
        $place === 'panel'
            ? $form->call('openInspectorWidget', 'main', 0)
            : $form->mountAction('editWidget', ['containerKey' => 'main', 'widgetIndex' => 0]);
    }

    $boxes = collect((array) $form->get($data . '.translations'))->filter(static fn (array $row): bool => (int) $row['language_id'] === $language->id);
    expect($boxes)->toHaveCount(1, $widget->key . ' has no title and text box in the ' . $place . ';');
    $box = $data . '.translations.' . $boxes->keys()->sole();

    // Typed only where the form draws the box: a value set on a box nobody can see proves nothing.
    view()->share('errors', new ViewErrorBag);
    $editor = $form->instance();
    $html = $place === 'full screen' && $editor instanceof LayoutBuilder ? $editor->getSchema('mountedActionSchema0')?->toHtml() : $form->html();
    expect($html)->toContain($box . '.title')->toContain($box . '.content');

    $form->set($box . '.title', $title)->set($box . '.content', ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $text === null ? [] : [['type' => 'text', 'text' => $text]]]]]);

    if ($button) {
        $form->set($data . '.meta.actions', ['new' => ['type' => 'link', 'url' => 'https://example.test/quince', 'label' => 'Quince button']]);
    }

    // The reference widgets for theme makers insist on a family and one section.
    if (str_starts_with((string) $widget->key, 'kitchen-sink')) {
        $form->set($data . '.meta.family', 'Quince')->set($data . '.meta.sections', ['one' => ['key' => 'one', 'heading' => 'Quince section']]);
    }

    match ($place) {
        'own screen' => $form->call('save'),
        'panel' => $form->call('saveInspectorWidget'),
        default => $form->callMountedAction(),
    };

    return $form->assertHasNoErrors();
}

it('leaves nothing of an untouched widget on the public page', function (string $key): void {
    [$html] = drawWidgetSection($key);

    expect($html)->not->toContain(' Description')
        ->not->toContain('capell-empty-widget-hint');

    // A widget somebody has to write in has nothing to say yet, so not even its section is left.
    if (catalogComponent($key)?->source() === WidgetSourceEnum::Written) {
        expect(trim(str_replace('<!-- -->', '', $html)))->toBe('');
    }

    $html = str_replace('<!-- -->', '', $html);

    // Whatever is left holds something for a visitor.
    expect(trim($html) === '' || ! WidgetShowsNothingAction::run($html))->toBeTrue();
})->with('every catalog widget');

it('shows a widget as soon as somebody has typed in it', function (string $key): void {
    if (! in_array(WidgetGeneralFieldEnum::Words, catalogComponent($key)?->draws() ?? [], true)
        || catalogComponent($key)?->source() !== WidgetSourceEnum::Written) {
        $this->expectNotToPerformAssertions();

        return;
    }

    [$html] = drawWidgetSection($key, fill: static function (Widget $widget, Language $language): void {
        $widget->translations()->updateOrCreate(['language_id' => $language->id], ['title' => 'Our own heading', 'content' => '<p>Typed by the owner</p>']);
    });

    expect($html)->toContain('layout-container-');
    expect(str_contains($html, 'Our own heading') || str_contains($html, 'Typed by the owner'))->toBeTrue();
})->with('every catalog widget');

it('keeps an empty widget in the preview, with a hint', function (): void {
    [$html] = drawWidgetSection('snippet', FrontendRenderAudience::Preview);

    expect($html)->toContain('capell-empty-widget-hint')
        ->toContain('Visitors do not see');
});

it('tells in the hint of an empty widget what this person can do, or who can', function (string $key, bool $isAdmin, bool $onCanvas, string $says, bool $leadsOn): void {
    if ($isAdmin) {
        test()->actingAsAdmin();
    }

    $draw = static fn (): string => drawWidgetSection($key, FrontendRenderAudience::Preview)[0];
    $html = $onCanvas ? resolve(LayoutCanvasRenderScope::class)->run($draw) : $draw();

    expect($html)->toContain(e(__('capell-layout-builder::message.' . $says)));
    expect(str_contains($html, e(__('capell-layout-builder::message.empty_widget_fill_in'))))->toBe($leadsOn);
})->with([
    'a list, for who can add' => ['pages-card', true, true, 'empty_widget_add_items', true],
    'a list, for who cannot' => ['pages-card', false, true, 'empty_widget_ask_items', false],
    'a list that fills itself' => ['siblings', true, true, 'empty_widget_nothing_to_list', false],
    'words, for who can type' => ['snippet', true, true, 'empty_widget_hint', true],
    'words, for who cannot' => ['snippet', false, true, 'empty_widget_ask_words', false],
    'words in the preview' => ['snippet', true, false, 'empty_widget_hint', true],
]);

it('does not show an installed name as a heading in the editor', function (string $key): void {
    [$html] = drawWidgetSection($key, FrontendRenderAudience::Preview);

    expect($html)->toContain('capell-empty-widget-hint')->not->toMatch('~<h[1-6]\b~');
})->with(['announcement-bar', 'snippet']);

it('keeps the heading and the pictures of a gallery off the edge of the window', function (?WidgetComponentEnum $look): void {
    [$html] = drawWidgetSection('gallery', fill: static function (Widget $widget, Language $language) use ($look): void {
        $widget->update(['meta' => array_filter([...(array) $widget->meta, 'component' => $look?->value])]);
        $listed = Page::factory()->site(Site::query()->latest('id')->firstOrFail())->withTranslations($language)->create(['visible_from' => now()->subDay()]);
        $widget->assets()->create(['asset_type' => $listed->getMorphClass(), 'asset_id' => $listed->getKey(), 'order' => 1]);
    });

    expect($html)->toMatch('~class="[^"]*\bwidget-gallery\b[^"]*\bpx-4\b~');
})->with(['as installed' => [null], 'as pictures' => [WidgetComponentEnum::AssetMedia]]);

it('shows no hint where a request says nothing about who is looking', function (): void {
    [$html] = drawWidgetSection('snippet', null);

    expect(trim($html))->toBe('<!-- -->');
});

it('does not show a placeholder stored by an earlier release, and keeps it stored', function (): void {
    [$html, $widget] = drawWidgetSection('announcement-bar', fill: static function (Widget $widget, Language $language): void {
        $widget->translations()->updateOrCreate(['language_id' => $language->id], ['title' => 'Summer opening', 'content' => '<p>Announcement Bar Description</p>']);
    });

    expect($html)->toContain('Summer opening')->not->toContain('Announcement Bar Description')
        ->and($widget->translations()->sole()->getAttribute('content'))->toBe('<p>Announcement Bar Description</p>');
});

it('does not say the installed name over the words somebody typed', function (string $key, string $name): void {
    [$html] = drawWidgetSection($key, fill: static function (Widget $widget, Language $language) use ($name): void {
        $widget->translations()->updateOrCreate(['language_id' => $language->id], ['title' => $name, 'content' => '<p>Quince sentence</p>']);
    });

    expect($html)->toContain('Quince sentence')->not->toContain($name);
})->with([['snippet', 'Snippet'], ['announcement-bar', 'Announcement Bar']]);

it('shows a text that only looks like the placeholder', function (): void {
    [$html] = drawWidgetSection('snippet', fill: static function (Widget $widget, Language $language): void {
        $widget->translations()->updateOrCreate(['language_id' => $language->id], ['title' => 'Snippet', 'content' => '<p>Snippet Description of our boats</p>']);
    });

    expect($html)->toContain('Snippet Description of our boats');
});

it('counts a picture, a button, a link and a film as content, and installed headings as none', function (string $html, bool $isEmpty): void {
    expect(WidgetShowsNothingAction::run($html))->toBe($isEmpty);
})->with([
    'wrappers alone' => ['<div class="a"><!-- note --><div> &nbsp; </div></div>', true],
    'an installed heading' => ['<section><h2>Snippet</h2></section>', true],
    'a typed heading' => ['<section><h2>Our news</h2></section>', false],
    'a picture' => ['<div><img src="/a.jpg" alt=""></div>', false],
    'a background picture' => ['<div style="--widget-background-image: url(/a.jpg);"></div>', false],
    'a link' => ['<div><a href="/shop"></a></div>', false],
    'a film' => ['<div><iframe src="https://example.com"></iframe></div>', false],
    'an element another package draws' => ['<div><price-table></price-table></div>', false],
    'a script alone' => ['<div><script>let a = 1;</script></div>', true],
]);

// What is typed into a field a widget's form shows reaches the visitor. A widget that does not draw a field says so in
// `draws()`, which takes the field out of its form.
it('shows the visitor everything its form asks for', function (string $key, string $place): void {
    $draws = catalogComponent($key)?->draws() ?? [];

    // Outcome: every other field of every other widget is proved to reach the visitor.
    // These three list pages, which this test does not make: WidgetsThatListReachVisitorsTest reads them as a visitor.
    if (in_array($key, ['children', 'siblings', 'pages-card'], true)) {
        $draws = [];
    }

    if ($draws === []) {
        $this->expectNotToPerformAssertions();

        return;
    }

    $listsItems = catalogComponent($key)?->source() !== WidgetSourceEnum::Written;

    [$html] = drawWidgetSection($key, fill: static function (Widget $widget, Language $language) use ($draws, $listsItems, $place): void {
        // A widget that lists things says its words over its list, so it gets one thing to list.
        if ($listsItems) {
            $listed = Page::factory()->site(Site::query()->latest('id')->firstOrFail())->withTranslations($language)->create(['visible_from' => now()->subDay()]);
            SiteDomain::factory()->create(['site_id' => $listed->site_id, 'language_id' => $language->id]);
            $widget->assets()->create(['asset_type' => $listed->getMorphClass(), 'asset_id' => $listed->getKey(), 'order' => 1]);
        }

        if (in_array(WidgetGeneralFieldEnum::Words, $draws, true)) {
            typeIntoWidget($widget, $language, $place, button: in_array(WidgetGeneralFieldEnum::Buttons, $draws, true));
        }

        if (in_array(WidgetGeneralFieldEnum::Picture, $draws, true)) {
            Media::factory()->collection(MediaCollectionEnum::Image)->create(['model_type' => $widget->getMorphClass(), 'model_id' => $widget->getKey(), 'file_name' => 'quince-picture.jpg']);
        }

        $widget->refresh();
    });

    $typed = [
        WidgetGeneralFieldEnum::Words->name => ['title' => 'Quince heading', 'text' => 'Quince sentence'],
        WidgetGeneralFieldEnum::Buttons->name => ['button' => 'Quince button', 'address' => 'https://example.test/quince'],
        WidgetGeneralFieldEnum::Picture->name => ['picture' => 'quince-picture'],
    ];
    $missing = [];

    foreach ($draws as $field) {
        foreach ($typed[$field->name] as $part => $text) {
            if (! str_contains($html, $text)) {
                $missing[] = $part;
            }
        }
    }

    expect($missing)->toBe([], $key . ' does not show: ' . implode(', ', $missing) . ';');
})->with('every catalog widget')->with(['panel', 'full screen', 'own screen']);

it('offers the boxes of every language of the site, and stores none that stay empty', function (string $place): void {
    drawWidgetSection('hero', fill: static function (Widget $widget, Language $language) use ($place): void {
        $site = Site::query()->latest('id')->firstOrFail();
        $german = Language::factory()->create(['code' => 'de']);
        SiteDomain::factory()->create(['site_id' => $site->id, 'language_id' => $german->id]);

        typeIntoWidget($widget, $language, $place);
        expect($widget->translations()->pluck('language_id')->all())->toBe([$language->id]);

        typeIntoWidget($widget, $german, $place, 'Quitte', null);
        expect($widget->translations()->pluck('title', 'language_id')->all())->toBe([$language->id => 'Quince heading', $german->id => 'Quitte']);
    });
})->with(['panel', 'full screen', 'own screen']);

it('lets somebody add what the widget lists', function (string $key): void {
    $component = catalogComponent($key);

    // A menu is chosen in a field of its own.
    if ($component !== WidgetComponentEnum::Hero && $component?->source() !== WidgetSourceEnum::Chosen || str_contains($component->value, 'navigation')) {
        $this->expectNotToPerformAssertions();

        return;
    }

    drawWidgetSection($key, fill: static function (Widget $widget): void {
        resolve(LayoutBuilderAdminRegistrar::class)->register();
        test()->actingAsAdmin();
        $screen = Livewire::test(EditWidget::class, ['record' => $widget->getKey()]);

        // Send what the rendered menu sends for each kind of item.
        preg_match_all('/mountAction\(\'add_asset\', JSON\.parse\(\'(.+?)\'\), JSON\.parse\(\'(.+?)\'\)\)/', html_entity_decode($screen->html(), ENT_QUOTES), $clicks, PREG_SET_ORDER);
        expect($clicks)->not->toBe([], $widget->key . ' offers nothing to add;');

        foreach ($clicks as [, $arguments, $context]) {
            $plain = static fn (string $sent): array => (array) json_decode(str_replace('\u0022', '"', $sent), true);
            $screen->call('mountAction', 'add_asset', $plain($arguments), $plain($context))->assertHasNoErrors();
        }

        expect((array) $screen->get('data.widgetAssets'))->toHaveCount(count($clicks));
    });
})->with('every catalog widget');

it('names the slides in the hint of an empty hero', function (): void {
    test()->actingAsAdmin();
    [$html] = drawWidgetSection('hero', FrontendRenderAudience::Preview);

    expect($html)->toContain('capell-empty-widget-hint')->toContain('slides');
});

it('shows a picture alone as the hero', function (): void {
    [$html] = drawWidgetSection('hero', fill: static function (Widget $widget): void {
        Media::factory()->collection(MediaCollectionEnum::Image)->create(['model_type' => $widget->getMorphClass(), 'model_id' => $widget->getKey(), 'file_name' => 'quince-picture.jpg']);
    });

    expect($html)->toContain('quince-picture')->not->toContain('mix-blend-exclusion');
});

it('shows the slides of a hero and not its own words beside them', function (): void {
    [$html] = drawWidgetSection('hero', fill: static function (Widget $widget, Language $language): void {
        $slide = Page::factory()->site(Site::query()->latest('id')->firstOrFail())->withTranslations($language)->create(['visible_from' => now()->subDay()]);
        $slide->translations()->update(['title' => 'Slide heading']);
        SiteDomain::factory()->create(['site_id' => $slide->site_id, 'language_id' => $language->id]);
        $widget->assets()->create(['asset_type' => $slide->getMorphClass(), 'asset_id' => $slide->getKey(), 'order' => 1]);
        $widget->translations()->updateOrCreate(['language_id' => $language->id], ['title' => 'Quince heading', 'content' => '<p>Quince sentence</p>']);
    });

    expect($html)->toContain('Slide heading')->not->toContain('Quince');
});

it('draws the words of the buttons in the language of the page', function (string $pageLanguage, string $drawn, string $other): void {
    // Bug caught: the buttons of a German page read English, and nobody could write them in German.
    [$html] = drawWidgetSection('default', fill: static fn (Widget $widget): bool => $widget->update(['meta' => [...(array) $widget->meta, 'actions' => [
        ['type' => 'link', 'url' => '/rooms', 'label' => 'Book a room', 'in_language' => [$pageLanguage => ['label' => 'Raum buchen']]],
    ]]]));

    expect($html)->toContain($drawn)->not->toContain($other)->not->toContain('in_language');
})->with([['en', 'Raum buchen', 'Book a room'], ['fr', 'Book a room', 'Raum buchen']]);

it('draws no card for a saved section without words in the language of the page', function (FrontendRenderAudience $audience): void {
    // Bug caught: the name was gone and its empty card stayed, a grey line across the page.
    [$html] = drawWidgetSection('assets-widget', $audience, static function (Widget $widget): void {
        $section = Section::factory()->create(['name' => 'Quince box 77']);
        WidgetAsset::factory()->widget($widget)->asset($section)->create(['order' => 1]);
    });

    $audience === FrontendRenderAudience::Public
        ? expect(trim((string) preg_replace('/<!--.*?-->/s', '', $html)))->toBe('')
        : expect($html)->toContain('Quince box 77')->toContain('Not translated yet')->not->toContain('asset-item');
})->with([FrontendRenderAudience::Public, FrontendRenderAudience::Preview]);
