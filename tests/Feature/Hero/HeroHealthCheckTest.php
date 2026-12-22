<?php

declare(strict_types=1);

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\Hero\Actions\InstallHeroLayoutDefaultsAction;
use Capell\Hero\Health\HeroHealthCheck;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Illuminate\Support\Facades\View;

it('reports a compatible capell api version', function (): void {
    expect(HeroHealthCheck::compatibleCapellApiVersion())->toBe('^1.0');
});

it('runs real diagnostics returning doctor check results', function (): void {
    $results = HeroHealthCheck::runDiagnostics();

    expect($results)->toHaveCount(3)
        ->and($results->every(static fn (mixed $result): bool => $result instanceof DoctorCheckResultData))->toBeTrue();
});

it('passes when the hero widget component and view namespace are registered', function (): void {
    InstallHeroLayoutDefaultsAction::run(force: true);

    $check = new HeroHealthCheck;

    expect(HeroHealthCheck::passed())->toBeTrue()
        ->and($check->isWidgetComponentRegistered())->toBeTrue()
        ->and($check->widgetComponentCheck()->passed)->toBeTrue()
        ->and($check->viewNamespaceResolves())->toBeTrue()
        ->and($check->viewNamespaceCheck()->passed)->toBeTrue()
        ->and($check->hasSeededHomeLayoutState())->toBeTrue()
        ->and($check->homeLayoutDefaultsCheck()->passed)->toBeTrue();
});

it('fails the home layout defaults check when the hero container is missing', function (): void {
    resolve(LayoutCreator::class)->setup();

    Layout::query()
        ->where('key', LayoutEnum::Home->value)
        ->firstOrFail()
        ->update(['containers' => ['main' => ['widgets' => [['widget_key' => 'page-content']]]]]);

    $check = new HeroHealthCheck;

    expect($check->hasSeededHomeLayoutState())->toBeFalse()
        ->and($check->homeLayoutDefaultsCheck()->passed)->toBeFalse()
        ->and($check->homeLayoutDefaultsCheck()->remediation)->toBe('Run capell:hero-setup --force to install the Hero-managed home layout defaults.');
});

/**
 * @param  array<string, mixed>  $containers
 */
function heroHealthSetHomeContainers(array $containers): void
{
    resolve(LayoutCreator::class)->setup();

    Layout::query()
        ->where('key', LayoutEnum::Home->value)
        ->firstOrFail()
        ->update(['containers' => $containers]);
}

function heroHealthStarterHero(): Widget
{
    return Widget::factory()->create(['key' => 'starter-hero', 'status' => true]);
}

it('accepts a starter home layout whose hero is the first widget in the main area', function (): void {
    heroHealthStarterHero();
    heroHealthSetHomeContainers(['main' => ['widgets' => [
        ['widget_key' => 'starter-hero'],
        ['widget_key' => 'starter-services'],
    ]]]);

    $result = (new HeroHealthCheck)->homeLayoutDefaultsCheck();

    expect($result->passed)->toBeTrue()
        ->and($result->remediation)->toBeNull();
});

it('accepts a string-form first widget entry', function (): void {
    heroHealthStarterHero();
    heroHealthSetHomeContainers(['main' => ['widgets' => ['starter-hero', 'starter-services']]]);

    expect((new HeroHealthCheck)->hasSeededHomeLayoutState())->toBeTrue();
});

it('fails when the starter hero widget is disabled, deleted or unpublished', function (string $state): void {
    $widget = heroHealthStarterHero();
    heroHealthSetHomeContainers(['main' => ['widgets' => [['widget_key' => 'starter-hero']]]]);

    match ($state) {
        'disabled' => $widget->update(['status' => false]),
        'deleted' => $widget->delete(),
        default => $widget->update(['visible_from' => now()->addDay()]),
    };

    expect((new HeroHealthCheck)->hasSeededHomeLayoutState())->toBeFalse();
})->with(['disabled', 'deleted', 'unpublished']);

it('fails when the hero widget is not the first widget in the main area', function (): void {
    heroHealthStarterHero();
    Widget::factory()->create(['key' => 'pricing-hero', 'status' => true]);
    heroHealthSetHomeContainers(['main' => ['widgets' => [
        ['widget_key' => 'page-content'],
        ['widget_key' => 'pricing-hero'],
    ]]]);

    expect((new HeroHealthCheck)->hasSeededHomeLayoutState())->toBeFalse();
});

it('fails when a hero container already has widgets, so a second hero band is not accepted', function (): void {
    heroHealthStarterHero();
    heroHealthSetHomeContainers([
        'hero' => ['widgets' => [['widget_key' => 'something-else']]],
        'main' => ['widgets' => [['widget_key' => 'starter-hero']]],
    ]);

    expect((new HeroHealthCheck)->hasSeededHomeLayoutState())->toBeFalse();
});

it('fails the view namespace check when the hero views cannot be resolved', function (): void {
    View::replaceNamespace('capell-hero', sys_get_temp_dir() . '/capell-hero-missing-' . uniqid());

    $check = new HeroHealthCheck;

    expect($check->viewNamespaceResolves())->toBeFalse()
        ->and($check->viewNamespaceCheck()->passed)->toBeFalse()
        ->and($check->viewNamespaceCheck()->remediation)->not->toBeNull()
        ->and(HeroHealthCheck::passed())->toBeFalse();
});

it('declares cacheable public output with concrete invalidation sources', function (): void {
    /** @var array{performance: array{cacheSafety: array{cacheable: bool, variesBy: list<string>, sensitiveOutput: bool, invalidationSources: list<array{model: string}>}}} $manifest */
    $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../../capell.json'), true, 512, JSON_THROW_ON_ERROR);
    $cacheSafety = $manifest['performance']['cacheSafety'];

    expect($cacheSafety['cacheable'])->toBeTrue()
        ->and($cacheSafety['variesBy'])->toContain('page')
        ->and($cacheSafety['sensitiveOutput'])->toBeFalse()
        ->and(collect($cacheSafety['invalidationSources'])->pluck('model')->all())->toContain(
            Media::class,
            Page::class,
            Theme::class,
            Translation::class,
            Widget::class,
            WidgetAsset::class,
        );
});
