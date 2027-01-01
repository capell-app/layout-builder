<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\LayoutBuilder\Actions\InstallLayoutBuilderWidgetCatalogAction;
use Capell\LayoutBuilder\Data\LayoutWidgetCatalogDefinitionData;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Models\Widget;

it('defines every extra widget with string labels', function (): void {
    $definitions = LayoutWidgetCatalogDefinitionData::extraCatalog();

    expect($definitions)->not->toBeEmpty();

    foreach ($definitions as $definition) {
        expect($definition->name)->toBeString();

        if ($definition->hasNavigation()) {
            expect($definition->navigationName)->toBeString();
        }
    }
});

it('installs the full widget catalog with normalized enum metadata and translations', function (): void {
    $language = Language::factory()->create(['code' => 'en']);
    Widget::query()->delete();

    InstallLayoutBuilderWidgetCatalogAction::run(collect([$language]), extraWidgets: true);

    $defaultDefinitions = LayoutWidgetCatalogDefinitionData::defaultCatalog();
    $extraDefinitions = LayoutWidgetCatalogDefinitionData::extraCatalog();

    expect($defaultDefinitions)->not->toBeEmpty()
        ->and($extraDefinitions)->not->toBeEmpty()
        ->and(collect($extraDefinitions)->firstWhere('key', 'widget-navigation')?->hasNavigation())->toBeTrue()
        ->and(Widget::query()->count())->toBe(count($defaultDefinitions) + count($extraDefinitions));

    $announcementWidget = capell_test_instance(Widget::query()->firstWhere('key', 'announcement-bar'), Widget::class);
    $testimonialWidget = capell_test_instance(Widget::query()->firstWhere('key', 'asset-testimonials'), Widget::class);
    $testimonialWidgetMeta = capell_test_array($testimonialWidget->meta);
    $navigationTabsWidget = capell_test_instance(Widget::query()->firstWhere('key', 'widget-navigation-tabs'), Widget::class);

    expect($announcementWidget->component)->toBe(WidgetComponentEnum::AnnouncementBar->value)
        // Its box starts empty. The installed name stood in it, and visitors read that name.
        ->and($announcementWidget->translations()->exists())->toBeFalse()
        ->and(capell_test_instance(Widget::query()->firstWhere('key', 'gallery'), Widget::class)->translations()->where('language_id', $language->getKey())->exists())->toBeTrue()
        ->and($testimonialWidgetMeta['background_color'] ?? null)->toBe('gray')
        ->and($testimonialWidget->component)->toBe(WidgetComponentEnum::AssetTestimonials->value)
        ->and($navigationTabsWidget->component)->toBe(WidgetComponentEnum::NavigationTabs->value);
});

it('preserves existing component metadata while backfilling missing safe defaults', function (): void {
    $language = Language::factory()->create(['code' => 'en']);
    Widget::query()->delete();

    $existingWidget = Widget::factory()->create([
        'key' => 'announcement-bar',
    ]);
    $existingWidget->forceFill([
        'component' => 'custom-component',
        'meta' => [
            'component' => 'custom-component',
        ],
    ])->save();

    InstallLayoutBuilderWidgetCatalogAction::run(collect([$language]), extraWidgets: false);

    $widget = capell_test_instance(Widget::query()->firstWhere('key', 'announcement-bar'), Widget::class);
    $widgetMeta = capell_test_array($widget->meta);

    expect($widget->component)->toBe('custom-component')
        ->and($widgetMeta['container'] ?? null)->toBe('full')
        ->and($widgetMeta['padding'] ?? null)->toBe(['sm']);
});

it('seeds widget titles a visitor can read, with no unreplaced placeholder', function (string $locale): void {
    app()->setLocale($locale);
    $language = Language::factory()->create(['code' => $locale]);
    Widget::query()->delete();

    InstallLayoutBuilderWidgetCatalogAction::run(collect([$language]), extraWidgets: true);

    // Seeded titles are printed as stored, so a `:name` token would reach the page as written.
    $titles = Widget::query()->get()
        ->flatMap(fn (Widget $widget): array => $widget->translations()->pluck('title')->all())
        ->filter(fn (mixed $title): bool => is_string($title) && preg_match('/:[a-z_]+/i', $title) === 1)
        ->values()
        ->all();

    expect(Widget::query()->count())->toBeGreaterThan(0)
        ->and($titles)->toBe([]);
})->with(['en', 'de']);
