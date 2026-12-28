<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Enums\WidgetConfiguratorEnum;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

const INSPECTOR_PANEL = '//aside[@data-layout-builder-surface="inspector"]';

/** The panel for a widget with no items, whose fields come from the given configurator. */
function inspectorPanelFor(WidgetConfiguratorEnum $configurator): RenderedHtml
{
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');

    $blueprint = Blueprint::factory()->create(['type' => 'widget', 'admin' => [
        'type_configurator' => ConfiguratorTypeEnum::Widget->value,
        'configurator' => $configurator->value::getKey(),
    ]]);
    $widget = Widget::factory()->create(['key' => 'panel-widget', 'name' => 'Panel widget', 'blueprint_id' => $blueprint->getKey()]);
    Translation::factory()->translatable($widget)->create(['title' => 'Panel widget']);
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'panel-widget', 'occurrence' => 1]]]]]);

    return new RenderedHtml(Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('openInspectorWidget', 'main', 0)->html());
}

/**
 * Wording that only repeats its key, such as "Page Model Helper" for `page_model_helper`.
 *
 * @return list<string>
 */
function standInWording(): array
{
    $words = static fn (string $text): string => trim((string) preg_replace('/[^a-z]+/', ' ', strtolower($text)));
    $found = [];

    foreach (Lang::getLoader()->namespaces() as $namespace => $path) {
        if (! str_starts_with((string) $namespace, 'capell-')) {
            continue;
        }

        foreach (glob($path . '/en/*.php') ?: [] as $file) {
            foreach (Arr::dot(require $file) as $key => $text) {
                $name = (string) str($key)->afterLast('.');

                if (is_string($text) && preg_match('/_(helper|help|hint|info|description)$/', $name) === 1 && str_ends_with($words($text), $words($name))) {
                    $found[] = $text;
                }
            }
        }
    }

    return $found;
}

it('shows only real wording in the panel', function (WidgetConfiguratorEnum $configurator): void {
    // Bug caught: "Layout Widget Assets Repeater Hint" was shown to editors as the hint of the items list.
    $panel = inspectorPanelFor($configurator);
    $aside = $panel->element(INSPECTOR_PANEL);
    $xpath = new DOMXPath($aside->ownerDocument ?? new DOMDocument);
    $shown = [];

    foreach (['.//text()[normalize-space()]', './/@title', './/@aria-label', './/@placeholder'] as $part) {
        foreach ($xpath->query($part, $aside) ?: [] as $node) {
            $shown[] = trim((string) $node->nodeValue);
        }
    }

    expect($panel->count(INSPECTOR_PANEL . '//form[@data-layout-builder-surface="inspector-fields"]'))->toBe(1)
        ->and(array_values(preg_grep('/^[a-z][a-z0-9_-]*(::|\.)[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $shown) ?: []))->toBe([])
        ->and(array_values(array_intersect($shown, standInWording())))->toBe([]);
})->with(WidgetConfiguratorEnum::cases());

it('keeps the title and the Save button outside the part of the panel that scrolls', function (): void {
    // Bug caught: Save was below the window's edge, and pressing it scrolled the whole editor.
    $panel = inspectorPanelFor(WidgetConfiguratorEnum::Default);
    $scroll = INSPECTOR_PANEL . '/div[@class="layout-builder-inspector-scroll"]';
    $save = '//button[@type="submit"][@form="layout-builder-inspector-fields"]';
    // On a phone Hide stands beside it and looks the same.
    $close = '//button[contains(@class, "layout-builder-inspector-close") and not(contains(@class, "layout-builder-phone-only"))]';

    expect($panel->count($scroll . '//form[@id="layout-builder-inspector-fields"]'))->toBe(1)
        ->and($panel->count(INSPECTOR_PANEL . $save))->toBe(1)
        ->and($panel->count($scroll . $save))->toBe(0)
        ->and($panel->count(INSPECTOR_PANEL . $close))->toBe(1)
        ->and($panel->count($scroll . $close))->toBe(0);
});
