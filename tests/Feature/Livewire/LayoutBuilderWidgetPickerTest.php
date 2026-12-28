<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Actions\MakeIndependentWidgetCopyAction;
use Capell\LayoutBuilder\Enums\LayoutTypeEnum;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Livewire\Filament\WidgetPicker;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Capell\LayoutBuilder\Support\Widgets\SampleWidget;
use Capell\LayoutBuilder\Tests\Fixtures\WidgetExtensions\ExampleFilamentWidget;
use Capell\LayoutBuilder\Tests\Fixtures\WidgetExtensions\ExampleWidgetExtensionDefinition;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function pickerWidget(string $name, string $blueprintKey, array $attributes = []): Widget
{
    $blueprint = Blueprint::query()->where('type', LayoutTypeEnum::Widget->value)->where('key', $blueprintKey)->first()
        ?? Blueprint::factory()->type(LayoutTypeEnum::Widget->value)->create(['key' => $blueprintKey]);

    return Widget::factory()->create([
        'name' => $name,
        'blueprint_id' => $blueprint->getKey(),
        'status' => true,
        ...$attributes,
    ]);
}

it('shows the most used widgets first and then all the others, in one request without a query per widget', function (): void {
    $used = pickerWidget('Used everywhere', 'default');
    pickerWidget('Retired banner', 'hero', ['status' => false]);
    Layout::factory()->create([
        'containers' => ['main' => ['widgets' => [['widget_key' => $used->key, 'occurrence' => 1]]]],
    ]);

    foreach (range(1, 8) as $number) {
        pickerWidget(sprintf('Spare widget %02d', $number), 'default');
    }

    $queries = static function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(WidgetPicker::class, ['area' => 'main'])
            ->assertOk()
            ->assertSeeInOrder(['Most used', 'Used everywhere', 'All the others', 'Spare widget 01', 'Spare widget 08'])
            ->assertDontSee('Retired banner');

        return count(DB::getQueryLog());
    };
    $withNine = $queries();

    foreach (range(9, 59) as $number) {
        pickerWidget(sprintf('Spare widget %02d', $number), 'default');
    }

    expect($queries())->toBe($withNine);
});

it('does not call widgets most used when no layout uses any, and puts those that suit the area first', function (): void {
    pickerWidget('Article text', 'default', ['admin' => ['notes' => 'Formatted text for the page body.']]);
    pickerWidget('Site menu', 'navigation');

    Livewire::test(WidgetPicker::class, ['area' => 'header'])
        ->assertDontSee('Most used')
        ->assertSeeInOrder(['Suggested for this area', 'Site menu', 'Adds Site menu to this area.', 'Article text', 'Formatted text for the page body.']);
});

it('gives each widget its icon, plain name, line and everyday words, and keeps a name somebody chose', function (): void {
    pickerWidget('Accordion', 'sections', ['component' => WidgetComponentEnum::AssetAccordion->value]);
    pickerWidget('Media - carousel', 'media', ['component' => WidgetComponentEnum::AssetCarousel->value]);
    pickerWidget('What we offer', 'sections', ['component' => WidgetComponentEnum::AssetFeatures->value]);
    Widget::query()->where('name', 'Media - carousel')->update(['name' => __('capell-admin::generic.media_carousel')]);

    $html = Livewire::test(WidgetPicker::class, ['area' => 'main'])
        ->assertSee(['Questions and answers', 'Slides', 'What we offer', 'Shows the items you add as a list of points.'])
        ->html();
    $searches = [];
    preg_match_all('/data-search="([^"]*)"/', $html, $searches);

    expect(array_filter($searches[1], static fn (string $words): bool => str_contains($words, 'price')))->toHaveCount(1)
        // What it was called before still finds it.
        ->and(array_filter($searches[1], static fn (string $words): bool => str_contains($words, 'accordion')))->toHaveCount(1)
        ->and(Widget::query()->pluck('name')->all())->toContain('Accordion');
});

it('sends the picture of a widget only when it is asked for', function (): void {
    $pictured = pickerWidget('Site menu', 'navigation', ['admin' => ['image' => 'previews/menu.webp']]);
    $plain = pickerWidget('Plain text', 'default');
    $disabled = pickerWidget('Retired banner', 'hero', ['status' => false, 'admin' => ['image' => 'previews/old.webp']]);

    $picker = Livewire::test(WidgetPicker::class, ['area' => 'main'])->assertDontSeeHtml('previews/menu.webp');

    $picker->call('picture', $pictured->getKey())->assertReturned(static fn (mixed $url): bool => is_string($url) && str_ends_with($url, 'previews/menu.webp'));
    $picker->call('picture', $plain->getKey())->assertReturned(null);
    $picker->call('picture', $disabled->getKey())->assertReturned(null);
});

/** @param  array<string, list<Widget>>  $containers */
function pickerLayout(array $containers): Layout
{
    return Layout::factory()->create([
        'containers' => array_map(static fn (array $widgets): array => [
            'widgets' => array_map(static fn (Widget $widget): array => ['widget_key' => $widget->key, 'occurrence' => 1], $widgets),
        ], $containers),
    ]);
}

it('adds a widget with one click below the chosen one and chooses it, without asking where', function (): void {
    $first = Widget::factory()->create(['name' => 'Opening hours']);
    $last = Widget::factory()->create();
    $widget = pickerWidget('Site menu', 'navigation');
    $disabled = pickerWidget('Retired banner', 'hero', ['status' => false]);

    $builder = Livewire::test(LayoutBuilder::class, ['layout' => pickerLayout(['header' => [], 'main' => [$first, $last]])])
        ->call('selectWidget', 'main', 0)
        ->mountAction('addWidget')
        ->assertMountedActionModalSee('It goes below “Opening hours”. You can move it.')
        ->assertMountedActionModalDontSeeHtml('fi-fo-select')
        ->call('callMountedAction', ['widget' => $widget->getKey()])
        ->assertHasNoActionErrors()
        ->assertSet('containers.main.widgets.1.widget_key', $widget->key)
        ->assertSet('containers.main.widgets.2.widget_key', $last->key)
        ->assertSet('selectedContainerKey', 'main')
        ->assertSet('selectedWidgetIndex', 1);

    // The next one goes below the one just added.
    $builder->callAction('addWidget', arguments: ['widget' => $first->getKey()])
        ->assertSet('containers.main.widgets.2.widget_key', $first->key)
        ->assertSet('selectedWidgetIndex', 2)
        ->callAction('addWidget', arguments: ['containerKey' => 'main', 'widget' => $disabled->getKey()])
        ->assertNotified(__('capell-layout-builder::message.widget_unavailable'))
        ->assertCount('containers.main.widgets', 4);
});

it('puts a widget at the end of the section whose button was pressed, and in the main section when nothing is chosen', function (): void {
    $first = Widget::factory()->create();
    $widget = pickerWidget('Site menu', 'navigation');

    Livewire::test(LayoutBuilder::class, ['layout' => pickerLayout(['header' => [], 'main' => [$first]])])
        ->call('selectWidget', 'main', 0)
        ->callAction('addWidget', arguments: ['containerKey' => 'header', 'widget' => $widget->getKey()])
        ->assertSet('containers.header.widgets.0.widget_key', $widget->key)
        ->set('selectedContainerKey', null)
        ->set('selectedWidgetIndex', null)
        ->mountAction('addWidget')
        ->assertMountedActionModalSee('It goes at the end of “Main”. You can move it.')
        ->call('callMountedAction', ['widget' => $widget->getKey()])
        ->assertSet('containers.main.widgets.1.widget_key', $widget->key);
});

it('refuses to replace a missing block with a disabled widget', function (): void {
    $first = Widget::factory()->create();
    $disabled = pickerWidget('Retired banner', 'hero', ['status' => false]);
    $layout = Layout::factory()->create([
        'containers' => ['main' => ['widgets' => [
            ['widget_key' => $first->key, 'occurrence' => 1],
            ['widget_key' => 'removed-package-widget', 'occurrence' => 1],
        ]]],
    ]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('replaceMissingWidget', 'main', 1, $disabled->getKey())
        ->assertNotified(__('capell-layout-builder::message.widget_unavailable'))
        ->assertCount('containers.main.widgets', 2)
        ->assertSet('containers.main.widgets.1.widget_key', 'removed-package-widget');
});

it('keeps a layout with a deleted widget editable as a missing block that can be replaced or removed', function (): void {
    $first = Widget::factory()->create();
    $last = Widget::factory()->create();
    $replacement = pickerWidget('Replacement text', 'default');
    $layout = Layout::factory()->create([
        'containers' => ['main' => ['widgets' => [
            ['widget_key' => $first->key, 'occurrence' => 1],
            ['widget_key' => 'removed-package-widget', 'occurrence' => 1],
            ['widget_key' => $last->key, 'occurrence' => 1],
        ]]],
    ]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->assertOk()
        ->call('showAdvancedLayout')
        ->assertSee('Missing block')
        ->assertSee('The widget removed-package-widget was deleted or its package was removed.')
        ->assertSee('Replace')
        ->assertActionHidden(TestAction::make('editWidget')->arguments(['containerKey' => 'main', 'widgetIndex' => 1]))
        ->assertActionVisible(TestAction::make('editWidget')->arguments(['containerKey' => 'main', 'widgetIndex' => 0]))
        ->callAction('addWidget', arguments: [
            'containerKey' => 'main',
            'position' => 1,
            'replaceIndex' => 1,
            'widget' => $replacement->getKey(),
        ])
        ->assertHasNoActionErrors()
        ->assertSet('containers.main.widgets.0.widget_key', $first->key)
        ->assertSet('containers.main.widgets.1.widget_key', $replacement->key)
        ->assertSet('containers.main.widgets.2.widget_key', $last->key)
        ->assertDontSee('Missing block');

    $builder = Livewire::test(LayoutBuilder::class, ['layout' => $layout->refresh()])
        ->callAction('removeWidget', arguments: ['containerKey' => 'main', 'widgetIndex' => 1])
        ->assertHasNoActionErrors()
        ->callAction('removeWidget', arguments: ['containerKey' => 'main', 'widgetIndex' => 0])
        ->assertHasNoActionErrors()
        ->callAction('saveLayout');

    $savedWidgets = data_get($layout->refresh()->containers, 'main.widgets');

    expect(is_array($savedWidgets) ? array_column($savedWidgets, 'widget_key') : null)
        ->toBe([$last->key]);

    $builder->assertDontSee('Missing block');
});

it('names a block an extension places by type instead of calling it missing', function (): void {
    // Catches: a fresh install's header showing "Missing block (widget Unknown was deleted)" for the theme's sign-in menu.
    $definition = ExampleWidgetExtensionDefinition::make();
    resolve(WidgetExtensionRegistry::class)->register($definition);
    $layout = Layout::factory()->create([
        'containers' => ['header' => ['widgets' => [
            ['type' => $definition->key, 'data' => ['__capell' => ['instance_id' => 'header-slideshow', 'state_version' => 2]]],
        ]]],
    ]);

    $label = ExampleFilamentWidget::make()->getLabel();
    expect($label)->toBeString()->not->toBe('');

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->assertOk()
        ->call('showAdvancedLayout')
        ->assertSee(is_string($label) ? $label : '')
        ->assertSee(__('capell-layout-builder::message.extension_widget_description'))
        ->assertDontSee('Missing block')
        ->assertDontSee('was deleted or its package was removed');
});

it('still reports a block whose type no extension provides as missing', function (): void {
    $layout = Layout::factory()->create([
        'containers' => ['header' => ['widgets' => [['type' => 'capell-app.removed-extension']]]],
    ]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('showAdvancedLayout')
        ->assertSee('Missing block');
});

it('does not offer a widget whose package was removed', function (): void {
    // Bug caught: the window offered it, and the panel could then only offer to remove it again.
    $kind = Blueprint::factory()->type(LayoutTypeEnum::Widget->value)->create(['key' => 'gone-kind', 'admin' => ['configurator' => 'RemovedPackageKind']]);
    $gone = pickerWidget('Left behind', $kind->key);
    pickerWidget('Still here', 'default');

    Livewire::test(WidgetPicker::class)->assertSee('Still here')->assertDontSee('Left behind');

    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => []]]]);
    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->callAction(TestAction::make('addWidget')->arguments(['containerKey' => 'main']), arguments: ['widget' => $gone->getKey()])
        ->assertNotified(__('capell-layout-builder::message.widget_unavailable'))
        ->assertCount('containers.main.widgets', 0);
});

/**
 * The name and line of each widget in the window, apart for those offered and those found only by typing a word.
 *
 * @param  list<string>  $placedKeys
 * @return array{offered: list<string>, bySearch: list<string>}
 */
function pickerOffer(array $placedKeys = []): array
{
    $html = Livewire::test(WidgetPicker::class, ['area' => 'main', 'placedKeys' => $placedKeys])->html();
    $offer = ['offered' => [], 'bySearch' => []];
    preg_match_all('/<div[^>]*role="option"([^>]*)>.*?<b>(.*?)<\/b>\s*<span>(.*?)<\/span>/s', $html, $options, PREG_SET_ORDER);

    foreach ($options as [, $attributes, $name, $line]) {
        $isBySearch = preg_match('/\sdata-sample\s+hidden\s/', $attributes . ' ') === 1;
        $offer[$isBySearch ? 'bySearch' : 'offered'][] = html_entity_decode($name . ': ' . trim($line));
    }

    return $offer;
}

it('offers a widget of a sample page only in the layout it stands in, and counts the plain ones as most used', function (): void {
    // Catches: five samples put 443 widgets in the window, most of them made for one page.
    $creator = resolve(WidgetCreator::class);
    $section = $creator->bespokeContentWidget('demo-prices', 'Price guide, burst pipes page', 'capell.widget.page-content', ['items' => [['label' => 'One', 'url' => '/one']]]);
    $kit = SampleWidget::record(pickerWidget('Kitchen Sink Hero', 'hero', ['admin' => ['icon' => 'heroicon-o-gift']]));
    $plain = pickerWidget('Opening hours', 'default');
    pickerWidget('Spare text', 'default');
    pickerLayout(['main' => [$section, $kit, $plain]]);
    pickerLayout(['main' => [$section, $kit]]);
    // MySQL sorts the keys of a JSON object when it stores it.
    DB::table('widgets')->where('id', $section->id)->update(['meta' => json_encode(['items' => [['url' => '/one', 'label' => 'One']]], JSON_THROW_ON_ERROR)]);

    $names = static fn (array $lines): array => array_map(static fn (string $line): string => Str::before($line, ': '), $lines);
    $elsewhere = pickerOffer();
    $here = pickerOffer([$section->key]);

    expect($names($elsewhere['offered']))->toBe(['Opening hours', 'Spare text'])
        ->and($names($elsewhere['bySearch']))->toEqualCanonicalizing(['Price guide, burst pipes page', 'Kitchen Sink Hero'])
        ->and($names($here['offered']))->toBe(['Opening hours', 'Price guide, burst pipes page', 'Spare text'])
        ->and($names($here['bySearch']))->toBe(['Kitchen Sink Hero']);
});

it('always offers a widget somebody changed or copied, and one without a record', function (Closure $own): void {
    $sample = resolve(WidgetCreator::class)->bespokeContentWidget('demo-prices', 'Price guide', 'capell.widget.page-content', ['heading' => 'Prices']);
    expect(pickerOffer()['offered'])->toBe([]);

    $widget = $own($sample);

    expect(implode("\n", pickerOffer()['offered']))->toContain($widget->name);
})->with([
    'its words' => [static fn (Widget $widget): Widget => tap($widget)->update(['meta' => ['heading' => 'Our prices']])],
    'its heading in one language' => [static function (Widget $widget): Widget {
        $widget->translations()->create(['language_id' => Language::factory()->create()->getKey(), 'title' => 'Our prices']);

        return $widget;
    }],
    'its picture' => [static function (Widget $widget): Widget {
        $widget->addMediaFromString('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>')->usingFileName('ours.svg')->toMediaCollection('image');

        return $widget;
    }],
    'its items' => [static function (Widget $widget): Widget {
        $page = Page::factory()->create();
        $widget->assets()->create(['asset_id' => $page->getKey(), 'asset_type' => $page->getMorphClass(), 'order' => 1]);

        return $widget;
    }],
    'its name' => [static fn (Widget $widget): Widget => tap($widget)->update(['name' => 'Our prices'])],
    'an exact copy' => [static fn (Widget $widget): Widget => tap($widget->duplicate()->forceFill(['key' => 'our-prices']))->save()],
    'the copy the editor makes' => [static fn (Widget $widget): Widget => MakeIndependentWidgetCopyAction::run($widget, $widget->assets()->get())],
    'no record' => [static fn (Widget $widget): Widget => tap($widget)->update(['admin' => null])],
]);

it('knows the words, pictures and items an installer wrote, and reads them once for all widgets', function (): void {
    // Catches: a sample with a heading of its own counting as changed, and a query for each sample.
    $language = Language::factory()->create();
    $page = Page::factory()->create();
    $samples = static function (int $from, int $to) use ($language, $page): void {
        foreach (range($from, $to) as $number) {
            $widget = pickerWidget(sprintf('Sample %02d', $number), 'default');
            $widget->translations()->updateOrCreate(['language_id' => $language->getKey()], ['title' => 'Prices', 'content' => '<p>From £80.</p>']);
            $widget->assets()->create(['asset_id' => $page->getKey(), 'asset_type' => $page->getMorphClass(), 'order' => 1]);
            SampleWidget::record($widget);
            // What a page places in the widget belongs to the page.
            $widget->assets()->create(['asset_id' => $page->getKey(), 'asset_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass(), 'container' => 'main', 'occurrence' => 1, 'order' => 1]);
        }
    };
    $queries = static function (int $count): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(pickerOffer())->offered->toBe([])->bySearch->toHaveCount($count);

        return count(DB::getQueryLog());
    };
    $samples(1, 2);
    $withTwo = $queries(2);
    $samples(3, 12);

    expect($queries(12))->toBe($withTwo);
});

it('says how to find a widget of a sample page when there is nothing else', function (): void {
    $hint = __('capell-layout-builder::table.widget_picker_samples_hint');
    SampleWidget::record(pickerWidget('Kitchen Sink Hero', 'hero'));

    expect(Livewire::test(WidgetPicker::class, ['area' => 'main'])->html())->toContain($hint);

    pickerWidget('Opening hours', 'default');

    // A search finds samples like any other widget, so nothing more has to be said.
    expect(Livewire::test(WidgetPicker::class, ['area' => 'main'])->html())->not->toContain($hint);
});

it('says where widgets with the same name are used, without a query per widget', function (): void {
    $site = Site::factory()->create(['name' => 'Rapid Response']);
    [$onSite, $first, $second, $twice] = array_map(static fn (): Widget => pickerWidget('List of pages', 'default'), range(1, 5));
    pickerWidget('Opening hours', 'default');
    pickerLayout(['main' => [$onSite]])->update(['name' => 'Services', 'site_id' => $site->getKey()]);
    pickerLayout(['header' => [$first], 'main' => [$second]])->update(['name' => 'Home', 'site_id' => null]);
    pickerLayout(['main' => [$twice]])->update(['name' => 'About', 'site_id' => null]);
    pickerLayout(['main' => [$twice]])->update(['name' => 'Contact', 'site_id' => null]);

    DB::enableQueryLog();
    $lines = pickerOffer()['offered'];
    $queries = count(DB::getQueryLog());

    foreach ([
        'List of pages: In the layout “Services (Rapid Response)”.',
        'List of pages: In the layout “Home”, block 1.',
        'List of pages: In the layout “Home”, block 2.',
        'List of pages: In the layout “About” and 1 other.',
        'List of pages: Not used yet.',
    ] as $start) {
        expect(array_filter($lines, static fn (string $line): bool => str_starts_with($line, $start)))->toHaveCount(1, $start);
    }

    expect(implode("\n", $lines))->toContain('Opening hours: ')->not->toContain('Opening hours: Not used yet.');

    foreach (range(1, 10) as $number) {
        pickerLayout(['main' => [pickerWidget('List of pages', 'default')]])->update(['site_id' => $site->getKey()]);
    }

    DB::flushQueryLog();
    pickerOffer();
    expect(count(DB::getQueryLog()))->toBe($queries);
});

it('does not name a layout of a site the person may not see', function (): void {
    $layout = pickerLayout(['main' => [pickerWidget('List of pages', 'default')]]);
    $layout->update(['name' => 'Secret plans', 'site_id' => Site::factory()->create()->getKey()]);
    pickerWidget('List of pages', 'default');
    test()->actingAsUser();

    $lines = implode("\n", pickerOffer()['offered']);

    expect($lines)->toContain('Used on another site.')->toContain('Not used yet.')->not->toContain('Secret plans');
});

it('tells the window which widgets stand in the layout as it is now', function (): void {
    $sample = SampleWidget::record(pickerWidget('Price guide', 'default'));
    $builder = Livewire::test(LayoutBuilder::class, ['layout' => pickerLayout(['main' => [$sample]])])->mountAction('addWidget');

    expect($builder->html())->toContain('Price guide')->not->toContain('data-full-name="Price guide"');
});
