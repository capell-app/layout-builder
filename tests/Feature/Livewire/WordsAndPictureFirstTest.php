<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\LayoutBuilder\Actions\InstallLayoutBuilderWidgetCatalogAction;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Schemas\WidgetForm;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentFields;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
    $this->language = Language::factory()->create(['code' => 'en']);
    $this->site = Site::factory()->create(['language_id' => $this->language->id]);
    SiteDomain::factory()->create(['site_id' => $this->site->id, 'language_id' => $this->language->id]);
    InstallLayoutBuilderWidgetCatalogAction::run(collect([$this->language]), extraWidgets: true);
    Widget::factory()->create(['key' => 'hero', 'name' => 'Hero', 'admin' => ['configurator' => 'Hero', 'asset_types' => ['section']], 'meta' => ['component' => WidgetComponentEnum::Hero->value]]);
});

function editorOn(string $key): Testable
{
    $layout = Layout::factory()->site(Site::query()->sole())->create(['containers' => ['main' => ['widgets' => [['widget_key' => $key, 'occurrence' => 1]]]]]);

    return Livewire::test(LayoutBuilder::class, ['layout' => $layout]);
}

/** The title box of the site's language, as the form is filled. */
function titleIn(Testable $editor, string $data): mixed
{
    return collect((array) $editor->get($data . '.translations'))->firstWhere('language_id', Language::query()->where('code', 'en')->value('id'))['title'] ?? null;
}

function wholeFormOf(Testable $editor, Widget $widget): Schema
{
    $instance = $editor->instance();
    assert($instance instanceof LayoutBuilder);

    return WidgetForm::configure(Schema::make($instance)->statePath('inspectorWidgetData')->operation('editOption')->record($widget));
}

function nameOfTab(Tab $tab): string
{
    $label = $tab->getLabel();

    return $label instanceof Htmlable ? strip_tags($label->toHtml()) : (string) $label;
}

/** @return list<string> */
function tabsWithPictureIn(Schema $form): array
{
    $found = [];

    foreach ($form->getFlatComponents(withHidden: true) as $component) {
        if ($component instanceof Tab && array_any($component->getChildSchema()?->getFlatComponents(withHidden: true) ?? [], static fn (mixed $child): bool => $child instanceof ImageSourcePicker)) {
            $found[] = nameOfTab($component);
        }
    }

    return $found;
}

it('offers the picture of a widget beside its words when it is opened from the page', function (string $key): void {
    $widget = Widget::query()->where('key', $key)->firstOrFail();
    $editor = editorOn($key)->call('openInspectorWidget', 'main', 0);
    $instance = $editor->instance();
    assert($instance instanceof LayoutBuilder);
    $isPicture = static fn (mixed $component): bool => $component instanceof ImageSourcePicker;

    expect(array_any($instance->getSchema('inspectorWidgetForm')?->getFlatComponents(withHidden: true) ?? [], $isPicture))->toBeTrue()
        ->and(tabsWithPictureIn(wholeFormOf($editor, $widget)))->toBe([__('capell-admin::tab.content')])
        // What is left for somebody who may change words and pictures and no layout.
        ->and(array_any(WidgetContentFields::keepIn(wholeFormOf($editor, $widget), $widget)->getFlatComponents(withHidden: true), $isPicture))->toBeTrue();
})->with(['hero', 'asset-features']);

it('asks for no picture where the widget shows none', function (): void {
    expect(tabsWithPictureIn(wholeFormOf(editorOn('asset-testimonials'), Widget::query()->where('key', 'asset-testimonials')->firstOrFail())))->toBe([]);
});

it('opens on the words where the widget holds nothing else, and on its items where it holds some', function (string $key): void {
    $widget = Widget::query()->where('key', $key)->firstOrFail();
    $first = static function () use ($key, $widget): string {
        $tabs = array_find(wholeFormOf(editorOn($key), $widget->fresh() ?? $widget)->getFlatComponents(), static fn (mixed $component): bool => $component instanceof Tabs);
        assert($tabs instanceof Tabs);
        $tab = array_values($tabs->getChildSchema()?->getComponents() ?? [])[$tabs->getActiveTab() - 1] ?? null;

        return $tab instanceof Tab ? nameOfTab($tab) : '';
    };

    expect($first())->toBe(__('capell-admin::tab.content'));

    $page = Page::factory()->site($this->site)->withTranslations($this->language)->create();
    $widget->assets()->create(['asset_type' => $page->getMorphClass(), 'asset_id' => $page->getKey(), 'order' => 1]);

    expect($first())->toBe(__('capell-admin::tab.assets'));
})->with(['hero', 'asset-features']);

it('leaves the title box empty where only the installed name is stored, in every place it is typed in', function (string $key, string $name): void {
    $widget = Widget::query()->where('key', $key)->firstOrFail();
    // As an earlier release left it.
    $widget->translations()->updateOrCreate(['language_id' => $this->language->id], ['title' => $name]);

    expect(titleIn(editorOn($key)->call('openInspectorWidget', 'main', 0), 'inspectorWidgetData'))->toBeNull()
        ->and(titleIn(editorOn($key)->mountAction('editWidget', ['containerKey' => 'main', 'widgetIndex' => 0]), 'mountedActions.0.data'))->toBeNull()
        ->and($widget->translations()->where('language_id', $this->language->id)->value('title'))->toBe($name);
})->with([
    'Announcement bar' => ['announcement-bar', 'Announcement Bar'],
    'Snippet' => ['snippet', 'Snippet'],
]);

it('keeps what somebody typed as the title, also a name of another widget', function (string $key, string $title): void {
    Widget::query()->where('key', $key)->firstOrFail()->translations()->updateOrCreate(['language_id' => $this->language->id], ['title' => $title]);

    expect(titleIn(editorOn($key)->call('openInspectorWidget', 'main', 0), 'inspectorWidgetData'))->toBe($title);
})->with([['snippet', 'Snippet of our story'], ['announcement-bar', 'Snippet'], ['gallery', 'Gallery']]);

it('gives a widget that is installed now no title at all', function (): void {
    expect(Widget::query()->with('translations')->whereIn('key', ['announcement-bar', 'snippet'])->get()->flatMap->translations->pluck('title')->filter()->all())->toBe([]);
});
