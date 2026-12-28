<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\ContentSections\Models\Section;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\LayoutBuilder\Contracts\Extenders\WidgetContentExtender;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasDraftStore;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\Loader\LayoutLoader;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Capell\Tests\Support\SectionInAssetsWidget;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class, TestingFrontend::class);

beforeEach(function (): void {
    CapellCore::forcePackageInstalled('capell-app/publishing-studio', false);
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

/**
 * A page that shows one widget with words of its own twice, and one with a section in it.
 *
 * @return array{component: Testable, widget: Widget, section: Section, row: string, item: string}
 */
function canvasWithOpenPanel(string $open = 'words'): array
{
    test()->actingAsAdmin();
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations([$language], siteDomainData: ['domain' => 'localhost', 'path' => null])
        ->create(['theme_id' => Theme::factory()->create()->getKey()]);
    $layout = resolve(LayoutCreator::class)->create(LayoutEnum::Default);
    $section = SectionInAssetsWidget::place($layout, $language, 'Opening hours');
    SiteDomain::query()->whereBelongsTo($site)->update(['default' => true, 'scheme' => 'http']);

    $widget = resolve(WidgetCreator::class)->defaultWidget();
    $widget->translations()->delete();
    $words = $widget->translations()->create(['language_id' => $language->getKey(), 'title' => 'Stored heading', 'content' => '<p>Stored text</p>']);
    $placed = ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]];
    $layout->refresh()->update(['containers' => [...$layout->containers ?? [], 'words' => $placed, 'again' => $placed]]);
    Page::factory()->site($site)->layout($layout)->withTranslations([$language], data: ['title' => 'First page'], slug: 'first')->create();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout->refresh(), 'page' => Page::query()->latest('id')->firstOrFail(), 'fullScreen' => true])
        ->call('openInspectorWidget', $open, 0);

    return [
        'component' => $component,
        'widget' => $widget,
        'section' => $section,
        'row' => 'inspectorWidgetData.translations.record-' . $words->id . '.title',
        'item' => 'inspectorWordsData.asset.translations.record-' . $section->translations()->firstOrFail()->id . '.title',
    ];
}

function canvasUrl(Testable $component): string
{
    $builder = $component->instance();
    assert($builder instanceof LayoutBuilder);

    return (string) $builder->canvasFrameUrl();
}

function drawnCanvas(Testable $component, ?string $url = null): string
{
    $url ??= canvasUrl($component);
    // Each drawing is a request of its own, and the widgets one request loaded are not kept for the next.
    app()->forgetInstance(LayoutLoader::class);

    return (string) get($url)->assertOk()->getContent();
}

it('draws what is typed in the panel in every place of the widget, and stores nothing', function (): void {
    // Bug caught: the page keeps the stored heading until Save, or drawing it writes the widget.
    ['component' => $component, 'widget' => $widget, 'row' => $row] = canvasWithOpenPanel();
    expect(substr_count(drawnCanvas($component), 'Stored heading'))->toBe(2);

    $written = [];
    DB::listen(static function ($query) use (&$written): void {
        if (preg_match('/^\s*(insert|update|delete)\b.*\b(widgets|translations|widget_assets|sections|pages|layouts|media|activity_log)\b/i', (string) $query->sql) === 1) {
            $written[] = $query->sql;
        }
    });

    $component->set($row, 'Typed heading')->call('drawInspector', false, true);
    $answer = $component->effects['returns'][0] ?? null;
    $page = drawnCanvas($component);

    expect($written)->toBe([])
        ->and($answer['widgets'] ?? null)->toHaveCount(2)
        ->and($page)->toContain('id="' . ($answer['widgets'][0] ?? '') . '"', 'id="' . ($answer['widgets'][1] ?? '') . '"')
        ->and(substr_count($page, 'Typed heading'))->toBe(2)
        ->and($page)->not->toContain('Stored heading')
        ->and($widget->translations()->firstOrFail()->getAttribute('title'))->toBe('Stored heading');
});

it('does not draw the panel again, and keeps what is typed there', function (): void {
    // Bug caught: a new drawing of the panel moves the caret or puts the stored text back while somebody types.
    ['component' => $component, 'row' => $row] = canvasWithOpenPanel();

    $component->set($row, '')->call('drawInspector', false, true)
        ->assertSet($row, '')
        ->assertSet('layoutModified', false)
        ->assertHasNoErrors()
        ->assertNotDispatched('form-validation-error');

    expect($component->effects['returns'][0] ?? null)->not->toBeNull()
        ->and($component->effects['html'] ?? null)->toBeNull();
});

it('shows a visitor the stored words while somebody types', function (): void {
    // Bug caught: the unsaved words reach the public page or a stored copy of it.
    ['component' => $component, 'row' => $row] = canvasWithOpenPanel();
    $component->set($row, 'Typed heading')->call('drawInspector', false, true);
    expect(drawnCanvas($component))->toContain('Typed heading');

    get('http://localhost/first')->assertOk()->assertDontSee('Typed')->assertSee('Stored heading')->assertSee('Opening hours');
});

it('draws the typed words of the open item', function (): void {
    // Bug caught: only the widget's own heading follows, not the article or section that the panel also edits.
    ['component' => $component, 'section' => $section, 'item' => $item] = canvasWithOpenPanel('items');

    $component->set($item, 'Late opening')->call('drawInspector', true, false);

    expect(drawnCanvas($component))->toContain('Late opening')->not->toContain('Opening hours')
        ->and($component->effects['returns'][0]['widgets'] ?? null)->toHaveCount(1)
        ->and($section->translations()->firstOrFail()->getAttribute('title'))->toBe('Opening hours');
});

it('draws a button that was just added, and the page without it once it is taken away', function (): void {
    // Bug caught: only words follow; a new row, a style or a switch waits for Save.
    ['component' => $component, 'widget' => $widget] = canvasWithOpenPanel();

    $component->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book a table', 'type' => 'link', 'url' => 'https://example.com/book']])
        ->call('drawInspector', false, true);
    expect(drawnCanvas($component))->toContain('Book a table')
        ->and(data_get($widget->refresh(), 'meta.actions'))->toBeEmpty();

    $component->set('inspectorWidgetData.meta.actions', [])->call('drawInspector', false, true);
    expect(drawnCanvas($component))->not->toContain('Book a table');
});

it('puts the page back when the panel closes without saving, and shows what was saved', function (): void {
    ['component' => $component, 'row' => $row] = canvasWithOpenPanel();
    $component->set($row, 'Typed heading')->call('drawInspector', false, true)->call('closeInspectorWidget');
    expect(drawnCanvas($component))->toContain('Stored heading')->not->toContain('Typed heading');

    $component->call('openInspectorWidget', 'words', 0)->set($row, 'Saved heading')->call('drawInspector', false, true)
        ->call('saveInspector', false, true)->assertHasNoErrors();

    expect(drawnCanvas($component))->toContain('Saved heading')
        ->and(resolve(LayoutCanvasDraftStore::class)->typed($component->get('canvasDraftToken'))['values'])->toBe([]);
});

it('draws the last good value in the place of one that cannot be saved', function (): void {
    // Bug caught: a half-typed address or an emptied required box breaks the page or blanks its button.
    ['component' => $component, 'row' => $row] = canvasWithOpenPanel();
    $button = 'inspectorWidgetData.meta.actions.new';

    $component->set('inspectorWidgetData.name', '')->set($row, 'First words')->call('drawInspector', false, true)->assertHasNoErrors();
    expect(drawnCanvas($component))->toContain('First words');

    // A new button is left out while it has no address, then keeps the last one that was right.
    $component->set($button, ['label' => 'Book', 'type' => 'link', 'url' => ''])->call('drawInspector', false, true);
    expect(drawnCanvas($component))->toContain('First words');

    $component->set($button . '.url', 'https://example.com/book')->call('drawInspector', false, true);
    expect(drawnCanvas($component))->toContain('https://example.com/book');

    $component->set($button . '.url', '')->set($row, 'Second words')->call('drawInspector', false, true)->assertHasNoErrors();
    expect(drawnCanvas($component))->toContain('https://example.com/book', 'Second words');
});

it('keeps drawing with the stored picture when a file was just chosen in a plain field', function (): void {
    // Bug caught: the file itself was drawn, the canvas request failed and the page stopped following until Save.
    app()->bind('test.picture-field', static fn (): WidgetContentExtender => new class implements WidgetContentExtender
    {
        public function contentComponents(Schema $schema, string $component): array
        {
            return [TextInput::make('meta.kicker'), FileUpload::make('meta.picture')->disk('public')];
        }
    });
    app()->tag(['test.picture-field'], WidgetContentExtender::TAG);
    Storage::fake('public')->put('stored.png', 'stored');
    ['component' => $component, 'widget' => $widget] = canvasWithOpenPanel();
    $widget->update(['meta' => [...$widget->meta ?? [], 'component' => WidgetComponentEnum::Default->value, 'picture' => 'stored.png']]);
    $component->call('closeInspectorWidget')->call('openInspectorWidget', 'words', 0);

    // The field lets the stored picture go before it takes the new one.
    $component->set('inspectorWidgetData.meta.picture', [])
        ->set('inspectorWidgetData.meta.picture.new', UploadedFile::fake()->image('chosen.png'))
        ->set('inspectorWidgetData.meta.kicker', 'Typed')
        ->call('drawInspector', false, true)
        ->assertHasNoErrors();
    drawnCanvas($component);

    $token = $component->get('canvasDraftToken');
    $drawn = resolve(LayoutCanvasDraftStore::class)->typed(is_string($token) ? $token : '')['values']['widget']['attributes']['meta'] ?? null;

    expect(json_decode(is_string($drawn) ? $drawn : '', true))->toMatchArray(['kicker' => 'Typed', 'picture' => 'stored.png'])
        ->and(data_get($widget->refresh(), 'meta.picture'))->toBe('stored.png');
});

it('draws typed markup as text, as a saved heading is', function (): void {
    ['component' => $component, 'row' => $row] = canvasWithOpenPanel();
    $component->set($row, '<script>steal()</script>')->call('drawInspector', false, true);

    expect(drawnCanvas($component))->not->toContain('<script>steal()')->toContain('&lt;script&gt;steal()');
});

it('leaves typed values out of a drawing once their widget may not be changed', function (): void {
    // Bug caught: rights are asked when the text is taken and not again when the page is drawn.
    ['component' => $component, 'widget' => $widget, 'row' => $row] = canvasWithOpenPanel();
    $component->set($row, 'Typed heading')->call('drawInspector', false, true);
    $url = canvasUrl($component);

    $user = auth()->user();
    assert($user instanceof User);
    $user->syncRoles([]);
    LayoutBuilderItemForm::useSitePermissions();
    LayoutBuilderItemForm::actAs($user, Site::query()->sole(), []);
    $user->assignRoleForSite(Site::query()->sole(), Role::findOrCreate(Utils::getPanelUserRoleName())->name);
    Layout::query()->update(['site_id' => Site::query()->sole()->getKey()]);
    expect(drawnCanvas($component, $url))->toContain('Typed heading');

    // The widget is now on a site this person has no part in.
    Layout::factory()->site(Site::factory()->create())->create(['containers' => ['main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]]]]);

    expect(drawnCanvas($component, $url))->toContain('Stored heading')->not->toContain('Typed heading');
})->after(fn () => LayoutBuilderItemForm::forgetSitePermissions());
