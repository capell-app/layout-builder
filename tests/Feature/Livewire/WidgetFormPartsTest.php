<?php

declare(strict_types=1);

use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Contracts\Extenders\WidgetContentExtender;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Enums\WidgetConfiguratorEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WidgetPart;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WidgetPicture;
use Capell\LayoutBuilder\Filament\Components\Forms\WidgetFileUpload;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\LayoutBuilder\Testing\WidgetFormRules;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedDocument;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * What a widget says and shows is in sight; how it looks, and what only some styles or pages use, is behind a line.
 */

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
    app()->bind('test.widget-parts', static fn (): WidgetContentExtender => new class implements WidgetContentExtender
    {
        public function contentComponents(Schema $schema, string $component): array
        {
            return match ($component) {
                'acme.hero' => [
                    TextInput::make('meta.heading')->label('Heading'),
                    WidgetPicture::make(
                        WidgetFileUpload::make('meta.upload')->label('Photograph'),
                        description: [TextInput::make('meta.alt')->label('What it shows')],
                        more: [TextInput::make('meta.address')->label('Address')],
                        address: 'meta.address',
                    ),
                    WidgetPart::group('Screen', [
                        TextInput::make('meta.screenTitle')->label('Title of the screen'),
                        Repeater::make('meta.rows')->label('Rows')->schema([TextInput::make('name')]),
                    ], static fn (Get $get): bool => $get('meta.style') === 'window'),
                    WidgetPart::group('Way back', [
                        // Side by side: the line of the group could not be drawn for fields inside a grid.
                        Grid::make(2)->schema([TextInput::make('meta.back')->label('Words'), TextInput::make('meta.backUrl')->label('Goes to')]),
                    ], WidgetPart::belowHomePage()),
                    WidgetPart::look(
                        Select::make('meta.style')->label('Style')->options(['plain' => 'Plain', 'window' => 'With a screen'])->default('plain'),
                        TextInput::make('meta.kicker')->label('Small line'),
                    ),
                ],
                'acme.photograph' => [
                    TextInput::make('meta.heading')->label('Heading'),
                    WidgetPart::drawsGeneralPicture(),
                    WidgetPart::look(TextInput::make('meta.kicker')->label('Small line')),
                ],
                'acme.sample' => [
                    TextInput::make('meta.heading')->label('Heading'),
                    WidgetPart::drawsGeneralPicture(otherwise: 'photoUrl'),
                ],
                'acme.long' => array_map(static fn (int $number): TextInput => TextInput::make('meta.field' . $number)->label('Field ' . $number), range(1, 7)),
                'acme.twice' => [
                    TextInput::make('meta.heading')->label('Heading'),
                    WidgetPart::group('Screen', [TextInput::make('meta.kicker')->label('Heading')]),
                    WidgetPart::group('Screen', [TextInput::make('meta.title')->label('Screen')]),
                ],
                default => [],
            };
        }
    });
    app()->tag(['test.widget-parts'], WidgetContentExtender::TAG);
});

/** @param  array<string, mixed>  $meta */
function partsPanel(array $meta, ?PageTypeEnum $page = PageTypeEnum::Home, WidgetConfiguratorEnum $configurator = WidgetConfiguratorEnum::Default): Testable
{
    $site = Site::factory()->create();
    Widget::factory()->create([
        'key' => 'parts',
        'blueprint_id' => Blueprint::factory()->create(['type' => 'widget', 'admin' => [
            'type_configurator' => ConfiguratorTypeEnum::Widget->value,
            'configurator' => $configurator->value::getKey(),
        ]])->getKey(),
        'meta' => $meta,
    ]);
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'parts', 'occurrence' => 1]]]]]);
    $context = $page instanceof PageTypeEnum ? [
        'pageId' => Page::factory()->create([
            'site_id' => $site->getKey(),
            'layout_id' => $layout->getKey(),
            'blueprint_id' => Blueprint::factory()->create(['type' => 'page', 'key' => $page->value])->getKey(),
        ])->getKey(),
        'pageClass' => Page::class,
    ] : [];

    return Livewire::test(LayoutBuilder::class, ['layoutId' => $layout->getKey(), 'siteId' => $site->getKey(), ...$context])
        ->call('openInspectorWidget', 'main', 0);
}

/** @return array<string, string> the line on each group in the panel, by the name of the group */
function partLines(Testable $panel): array
{
    $document = new RenderedDocument($panel->html());
    $lines = [];

    foreach ($document->elements('//*[@data-layout-builder-surface="inspector-group"]//button[contains(@class, "layout-builder-inspector-group-button")]') as $button) {
        $words = array_values(array_filter(array_map(trim(...), explode("\n", $button->textContent)), static fn (string $line): bool => $line !== ''));
        $lines[$words[0]] = $words[1] ?? '';
    }

    return $lines;
}

/** Whether the field with this label is in the panel, but not behind the line of a group. */
function isInSight(Testable $panel, string $label): bool
{
    return new RenderedDocument($panel->html())->elements(
        '//*[@data-layout-builder-surface="inspector-fields"]//label[normalize-space()="' . $label . '"][not(ancestor::*[@data-layout-builder-surface="inspector-group"])]',
    ) !== [];
}

it('shows at most six fields of each of our own kinds of widget at first, and no name twice', function (WidgetConfiguratorEnum $configurator): void {
    expect(WidgetFormRules::broken(partsPanel([], configurator: $configurator)->instance()))->toBe([]);
})->with(WidgetConfiguratorEnum::cases());

it('refuses a form with more than six fields in sight, or with one name on two things', function (): void {
    expect(WidgetFormRules::broken(partsPanel(['component' => 'acme.long'])->instance()))->toBe(['7 fields in sight, at most 6: Field 1, Field 2, Field 3, Field 4, Field 5, Field 6, Field 7'])
        ->and(WidgetFormRules::broken(null))->toBe(['No form is open']);
});

it('refuses a form with one name on two groups, or on a field and a group', function (): void {
    expect(WidgetFormRules::broken(partsPanel(['component' => 'acme.twice'])->instance()))->toBe(['Two groups named "Screen"']);
});

it('leaves its look, and the general picture and buttons, out of the panel', function (): void {
    // Bug caught: two groups named Look and two named Picture in one panel, one of each for nothing.
    $lines = partLines(partsPanel(['component' => 'acme.hero', 'heading' => 'Bread', 'style' => 'window', 'kicker' => 'Since 1901', 'rows' => [['name' => 'Rye'], ['name' => 'Spelt']]]));

    expect($lines)->toMatchArray(['Screen' => '2 rows'])
        ->not->toHaveKeys([__('capell-layout-builder::generic.inspector_look')])
        ->not->toHaveKeys([__('capell-layout-builder::generic.inspector_buttons')])
        ->not->toHaveKeys([__('capell-layout-builder::generic.inspector_picture')]);
});

it('shows a part only where it is used, or while it holds what somebody typed', function (): void {
    // Bug caught: a part that is out of sight while it holds words, so nobody can find or clear them.
    $unused = partsPanel(['component' => 'acme.hero', 'heading' => 'Bread']);
    expect(partLines($unused))->not->toHaveKey('Screen')->not->toHaveKey('Way back');

    Widget::query()->where('key', 'parts')->sole()->update(['meta' => ['component' => 'acme.hero', 'style' => 'window']]);
    $used = Livewire::test(LayoutBuilder::class, ['layout' => Layout::query()->latest('id')->firstOrFail()])->call('openInspectorWidget', 'main', 0);
    expect(partLines($used))->toHaveKey('Screen');
});

it('keeps a part that holds something, with what it holds on its line', function (): void {
    expect(partLines(partsPanel(['component' => 'acme.hero', 'style' => 'plain', 'rows' => [['name' => 'Rye']], 'back' => 'To the shop'])))
        ->toMatchArray(['Screen' => '1 row', 'Way back' => 'To the shop']);
});

it('offers the way back on every page but the home page', function (PageTypeEnum $page): void {
    // Bug caught: a new page under another one with no field for the link to the page above it.
    expect(partLines(partsPanel(['component' => 'acme.hero'], $page)))->toHaveKey('Way back')->not->toHaveKey('Screen');
})->with([PageTypeEnum::Default, PageTypeEnum::NotFound]);

it('keeps offering the general picture to a widget that draws it', function (): void {
    // Bug caught: a widget with parts whose photograph nobody could choose any more.
    expect(partLines(partsPanel(['component' => 'acme.photograph'])))
        ->toHaveKey(__('capell-layout-builder::generic.inspector_picture'), __('capell-layout-builder::generic.inspector_no_picture'))
        ->not->toHaveKey(__('capell-layout-builder::generic.inspector_buttons'));
});

it('says that a picture came with the design, shows it, and lets it be replaced', function (): void {
    // Bug caught: the panel said "Picture: None" beside the photograph of the sample site.
    $name = __('capell-layout-builder::generic.inspector_picture');
    $shown = '//*[@data-layout-builder-surface="picture-from-elsewhere"]//img[@src="/images/bread.jpg"]';
    $panel = partsPanel(['component' => 'acme.sample', 'photoUrl' => '/images/bread.jpg']);

    expect(partLines($panel)[$name])->toBe(__('capell-layout-builder::generic.inspector_picture_from_design'))
        ->and(new RenderedDocument($panel->html())->elements($shown))->toHaveCount(1)
        ->and($panel->html())->not->toContain(__('capell-admin::button.add_image'));

    // What the Replace button sets.
    $panel->assertSeeHtml("inspectorWidgetData.meta.image_source_choosing', true")
        ->set('inspectorWidgetData.meta.image_source_choosing', true);

    expect(new RenderedDocument($panel->html())->elements($shown))->toBe([])
        ->and($panel->html())->toContain(__('capell-admin::button.cancel'));

    $panel->set('inspectorWidgetData.meta.heading', 'Rolls')->call('saveInspectorWidget')->assertHasNoErrors();

    expect(Widget::query()->where('key', 'parts')->sole()->meta)
        ->toHaveKey('photoUrl', '/images/bread.jpg')
        ->not->toHaveKey('image_source_choosing');
});

it('shows an Editor the picture of the design, and lets them replace it', function (): void {
    $panel = partsPanel(['component' => 'acme.sample', 'photoUrl' => '/images/bread.jpg']);
    $site = Site::query()->latest('id')->firstOrFail();
    $page = Page::query()->latest('id')->firstOrFail();
    PersonOnSite::signIn(test()->createUser(), $site, RoleTemplate::Editor);
    $panel = Livewire::test(LayoutBuilder::class, ['layoutId' => $page->layout_id, 'siteId' => $site->getKey(), 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => true])
        ->call('openInspectorWidget', 'main', 0);
    $instance = $panel->instance();
    assert($instance instanceof LayoutBuilder);
    $shown = '//*[@data-layout-builder-surface="picture-from-elsewhere"]//img[@src="/images/bread.jpg"]';

    // Bug caught: who may change only words and pictures got an empty box named Picture.
    expect($instance->changesOnlyContentOf(Widget::query()->where('key', 'parts')->sole()))->toBeTrue()
        ->and(new RenderedDocument($panel->html())->elements($shown))->toHaveCount(1);

    $panel->set('inspectorWidgetData.meta.image_source_choosing', true);

    expect(new RenderedDocument($panel->html())->elements($shown))->toBe([])
        ->and($panel->html())->toContain(__('capell-admin::button.cancel'));
});

it('says nothing of a picture that the page would not draw, or once one is chosen', function (array $meta, string $line): void {
    expect(partLines(partsPanel(['component' => 'acme.sample', ...$meta])))
        ->toHaveKey(__('capell-layout-builder::generic.inspector_picture'), __($line));
})->with([
    'an address that is refused' => [['photoUrl' => 'data:text/html,<b>'], 'capell-layout-builder::generic.inspector_no_picture'],
    'no address' => [[], 'capell-layout-builder::generic.inspector_no_picture'],
    'one of their own' => [['photoUrl' => '/images/bread.jpg', 'image_source' => ['type' => 'url', 'url' => 'https://example.test/a.jpg']], 'capell-layout-builder::generic.inspector_set'],
]);

it('loses nothing of a part that is not shown', function (): void {
    // Bug caught: a save that empties what the panel left out.
    $panel = partsPanel(['component' => 'acme.hero', 'heading' => 'Bread', 'style' => 'plain', 'rows' => [['name' => 'Rye']], 'back' => 'To the shop', 'screenTitle' => '', 'oldKey' => 'kept']);
    $panel->set('inspectorWidgetData.meta.heading', 'Rolls')->call('saveInspectorWidget')->assertHasNoErrors();
    $meta = Widget::query()->where('key', 'parts')->sole()->meta;

    expect(data_get($meta, 'heading'))->toBe('Rolls')
        ->and(array_values((array) data_get($meta, 'rows')))->toBe([['name' => 'Rye']])
        ->and(data_get($meta, 'back'))->toBe('To the shop')
        ->and(data_get($meta, 'oldKey'))->toBe('kept');
});

it('shows a picture as the picture, and asks for its description until there is one', function (): void {
    // Bug caught: five fields for one picture, and none of them said that the description was missing.
    $image = '/images/bread.jpg';
    $without = partsPanel(['component' => 'acme.hero', 'address' => $image]);

    expect(new RenderedDocument($without->html())->elements('//*[contains(@class, "layout-builder-widget-picture-shown")]/img[@src="' . $image . '"]'))->toHaveCount(1)
        // Bug caught: three buttons that all say Replace, in a list of three pictures, for somebody who cannot see them.
        ->and(new RenderedDocument($without->html())->elements('//button[@data-layout-builder-action="replace-picture"][@aria-label="' . __('capell-layout-builder::button.replace_picture') . ': Photograph"]'))->toHaveCount(1)
        ->and(isInSight($without, 'What it shows'))->toBeTrue()
        ->and(isInSight($without, 'Address'))->toBeFalse()
        ->and(partLines($without))->toHaveKey(__('capell-layout-builder::generic.more_about_picture'));

    $without->set('inspectorWidgetData.meta.alt', 'Loaves on a rack');
    expect(isInSight($without, 'What it shows'))->toBeTrue('The field went away while somebody typed in it');

    $without->call('saveInspectorWidget')->assertHasNoErrors()->call('openInspectorWidget', 'main', 0);
    expect(isInSight($without, 'What it shows'))->toBeFalse();
});
