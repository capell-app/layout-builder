<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Enums\LayoutTypeEnum;
use Capell\LayoutBuilder\Filament\Extenders\LayoutBuilderNewPageFormExtender;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** @param  array<string, mixed>  $attributes */
function readyMadeLayoutWidget(string $key, string $blueprintKey, array $attributes = []): Widget
{
    $blueprint = Blueprint::query()->where('type', LayoutTypeEnum::Widget->value)->where('key', $blueprintKey)->first()
        ?? Blueprint::factory()->type(LayoutTypeEnum::Widget->value)->create(['key' => $blueprintKey]);

    return Widget::factory()->create(['key' => $key, 'blueprint_id' => $blueprint->getKey(), 'status' => true, ...$attributes]);
}

/** @return list<mixed> */
function readyMadeLayoutMainWidgets(string $pageName): array
{
    $layout = Page::query()->where('name', $pageName)->sole()->layout;

    return array_column((array) data_get($layout?->containers, 'main.widgets'), 'widget_key');
}

function readyMadeLayoutSite(): void
{
    Blueprint::factory()->page()->default()->createOne();
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne([
        'site_id' => $site->getKey(),
        'containers' => [
            'header' => ['widgets' => [['widget_key' => 'site-menu', 'occurrence' => 1]]],
            'main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]]],
        ],
    ]);
    readyMadeLayoutWidget('page-content', 'page-content');
    readyMadeLayoutWidget('spring-hero', 'hero');
    readyMadeLayoutWidget('book-a-call', 'cta-section');
    readyMadeLayoutWidget('contact-form', 'form', ['component' => 'capell-form-builder::widget.form']);
    readyMadeLayoutWidget('retired-form', 'form', ['component' => 'capell-form-builder::widget.form', 'status' => false]);
}

it('gives an article page content only and a contact page content and the first enabled form', function (): void {
    readyMadeLayoutSite();

    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => 'Our story', LayoutBuilderNewPageFormExtender::FIELD => 'article'])
        ->assertHasNoFormErrors();
    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => 'Get in touch', LayoutBuilderNewPageFormExtender::FIELD => 'contact'])
        ->assertHasNoFormErrors();

    expect(readyMadeLayoutMainWidgets('Our story'))->toBe(['page-content'])
        ->and(readyMadeLayoutMainWidgets('Get in touch'))->toBe(['page-content', 'contact-form'])
        ->and(Page::query()->where('name', 'Our story')->sole()->layout?->name)->toBe('Article')
        ->and(Page::query()->where('name', 'Get in touch')->sole()->layout?->name)->toBe('Contact');
});

it('offers ready-made layouts on New page and gives a landing page its own copy of the default layout', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    $default = Layout::factory()->default()->createOne([
        'site_id' => $site->getKey(),
        'containers' => [
            'header' => ['widgets' => [['widget_key' => 'site-menu', 'occurrence' => 1]]],
            'main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]]],
        ],
    ]);
    readyMadeLayoutWidget('page-content', 'page-content');
    readyMadeLayoutWidget('spring-hero', 'hero');
    readyMadeLayoutWidget('book-a-call', 'cta-section');

    Livewire::test(ListPages::class)
        ->mountAction('create')
        ->assertFormFieldVisible(LayoutBuilderNewPageFormExtender::FIELD)
        ->fillForm(['name' => 'Spring launch', LayoutBuilderNewPageFormExtender::FIELD => 'landing-page'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $page = Page::query()->where('name', 'Spring launch')->sole();
    $layout = $page->layout;

    expect($layout)->toBeInstanceOf(Layout::class)
        ->and($layout?->getKey())->not->toBe($default->getKey())
        ->and($layout?->name)->toBe('Landing page')
        ->and($layout?->default)->toBeFalse()
        ->and(data_get($layout?->containers, 'header.widgets.0.widget_key'))->toBe('site-menu')
        ->and(array_column((array) data_get($layout?->containers, 'main.widgets'), 'widget_key'))
        ->toBe(['spring-hero', 'page-content', 'book-a-call']);

    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => 'Autumn launch', LayoutBuilderNewPageFormExtender::FIELD => 'landing-page'])
        ->assertHasNoFormErrors();

    expect(Page::query()->where('name', 'Autumn launch')->sole()->layout_id)->toBe($layout?->getKey());
});

it('keeps the default layout when no ready-made layout is picked', function (): void {
    Blueprint::factory()->page()->default()->createOne();
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    $default = Layout::factory()->default()->createOne(['site_id' => $site->getKey()]);

    Livewire::test(ListPages::class)
        ->callAction('create', ['name' => 'Plain page'])
        ->assertHasNoFormErrors();

    expect(Page::query()->where('name', 'Plain page')->sole()->layout_id)->toBe($default->getKey())
        ->and(Layout::query()->count())->toBe(1);
});
