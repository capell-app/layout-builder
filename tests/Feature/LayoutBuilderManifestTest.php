<?php

declare(strict_types=1);

use Capell\Core\Contracts\Extensions\RegistersExtensionPageType;
use Capell\Core\Contracts\Extensions\RegistersExtensionPublicRenderData;
use Capell\Core\Contracts\Extensions\RegistersExtensionRoute;
use Capell\Core\Contracts\Extensions\RunsExtensionMigration;
use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Filament\Resources\LayoutBuilderResource;
use Capell\LayoutBuilder\Filament\Resources\Widgets\WidgetResource;
use Capell\LayoutBuilder\Manifest\LayoutBuilderMigrationsContribution;
use Capell\LayoutBuilder\Manifest\LayoutBuilderModelsContribution;
use Capell\LayoutBuilder\Manifest\LayoutBuilderPageTypesContribution;
use Capell\LayoutBuilder\Manifest\LayoutBuilderRoutesContribution;
use Capell\LayoutBuilder\Models\LayoutBulkChangeResult;
use Capell\LayoutBuilder\Models\LayoutBulkChangeRun;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\LayoutPresetSyncResult;
use Capell\LayoutBuilder\Models\LayoutPresetSyncRun;
use Capell\LayoutBuilder\Models\LayoutPresetUsage;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Models\WidgetWidget;
use Capell\LayoutBuilder\Support\BuilderBlockPublicRenderDataContributor;
use Composer\Semver\Intervals;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;

it('declares the admin resources and extension points owned by layout builder', function (): void {
    $manifestContents = file_get_contents(dirname(__DIR__, 2) . '/capell.json');
    $manifest = json_decode(
        $manifestContents !== false ? $manifestContents : '[]',
        true,
    );

    $contributionTypes = capell_test_collect($manifest['contributes'] ?? [])->pluck('type')->all();
    $deferredTypes = $manifest['contributionTraceability']['deferredContributions'] ?? [];

    expect($contributionTypes)->toContain(
        'admin-resource',
        'asset',
        'configurator',
        'migration',
        'model',
        'page-type',
        'route',
        'schema-extender',
    )
        ->and($deferredTypes)->toBe([]);
});

it('advertises package-owned layout builder admin classes in its manifest', function (): void {
    $manifestContents = file_get_contents(dirname(__DIR__, 2) . '/capell.json');
    $manifest = json_decode(
        $manifestContents !== false ? $manifestContents : '[]',
        true,
    );

    $manifestStrings = capell_test_collect($manifest['contributes'] ?? [])
        ->flatMap(fn (array $contribution): array => Arr::flatten($contribution))
        ->filter(fn (mixed $value): bool => is_string($value));

    expect($manifestStrings->filter(fn (string $value): bool => str_starts_with($value, 'Capell\\Admin\\LayoutBuilder\\')))->toBeEmpty()
        ->and($manifestStrings)->toContain(
            LayoutBuilderResource::class,
            WidgetResource::class,
            ConfiguratorTypeEnum::class,
        );
});

it('keeps manifest hard dependencies aligned with composer requirements', function (): void {
    $manifest = layoutBuilderJson('capell.json');
    $composer = layoutBuilderJson('composer.json');

    $manifestRequires = $manifest['dependencies']['requires'] ?? [];
    $composerRequirements = $composer['require'] ?? null;

    throw_unless(is_array($composerRequirements), RuntimeException::class, 'Expected Layout Builder Composer requirements to be an array.');

    $composerRequires = array_keys($composerRequirements);

    expect($manifestRequires)->toContain(
        'capell-app/admin',
        'capell-app/core',
        'capell-app/frontend',
    );

    foreach ($manifestRequires as $requiredPackage) {
        expect($composerRequires)->toContain($requiredPackage);
    }

    $coreConstraint = $composerRequirements['capell-app/core'] ?? null;

    throw_unless(is_string($coreConstraint), RuntimeException::class, 'Expected Layout Builder to require capell-app/core.');

    // Widget logs activity through Core's activity-log compatibility layer, which
    // first ships in Core 1.0.66; an older Core must fail to resolve, not fatal.
    $adminConstraint = $composerRequirements['capell-app/admin'] ?? null;

    throw_unless(is_string($adminConstraint), RuntimeException::class, 'Expected Layout Builder to require capell-app/admin.');
    $frontendConstraint = $composerRequirements['capell-app/frontend'] ?? null;
    throw_unless(is_string($frontendConstraint), RuntimeException::class, 'Expected Layout Builder to require capell-app/frontend.');
    $parser = new VersionParser;

    // The installed-runtime admin bridge relies on receipt attribution and the
    // provider registers commands through the current-process helper; both first
    // ship in the 1.0.72 foundation release. LayoutBuilderCoreRegistrar imports Core's
    // EventSourcing PageStateContributor contract, which first ships in Core 1.0.76.
    // A later admin floor is still valid, so assert the lower bound rather than one accepted version.
    expect(Semver::satisfies('1.0.71', $adminConstraint))->toBeFalse()
        ->and(Intervals::isSubsetOf($parser->parseConstraints($adminConstraint), $parser->parseConstraints('>=1.0.72')))->toBeTrue()
        ->and(data_get($composer, 'replace.capell-app/block-library'))->toBe('self.version')
        ->and(data_get($composer, 'replace.capell-app/hero'))->toBe('self.version')
        // Core 1.0.76 is the first release with what Layout Builder needs; a later floor is still valid.
        ->and(Semver::satisfies('1.0.75', $coreConstraint))->toBeFalse()
        ->and(Intervals::isSubsetOf($parser->parseConstraints($coreConstraint), $parser->parseConstraints('>=1.0.76')))->toBeTrue()
        ->and(Intervals::isSubsetOf($parser->parseConstraints($frontendConstraint), $parser->parseConstraints('>=1.0.31')))->toBeTrue()
        ->and($manifest['capellApiVersion'] ?? null)->toBe('^1.0');
});

it('declares all package-owned storage tables in the manifest', function (): void {
    $manifest = layoutBuilderJson('capell.json');

    expect(data_get($manifest, 'database.requiredTables', []))->toBe([
        'layouts',
        'widgets',
        'widget_assets',
        'widget_widgets',
        'layout_presets',
        'layout_bulk_change_runs',
        'layout_bulk_change_results',
        'layout_preset_usages',
        'layout_preset_sync_runs',
        'layout_preset_sync_results',
        'public_widget_snapshots',
        'sections',
    ]);
});

it('declares runtime model page type route and migration contribution metadata', function (): void {
    $manifest = layoutBuilderJson('capell.json');
    $contributes = $manifest['contributes'] ?? [];
    $security = $manifest['security'] ?? null;

    throw_unless(is_array($contributes), RuntimeException::class, 'Expected Layout Builder contributions array.');
    throw_unless(is_array($security), RuntimeException::class, 'Expected Layout Builder security metadata array.');
    throw_unless(is_array($security['publicSurface'] ?? null), RuntimeException::class, 'Expected Layout Builder public surface metadata array.');

    $contributions = collect($contributes);

    $models = $contributions->firstWhere('class', LayoutBuilderModelsContribution::class);
    $pageTypes = $contributions->firstWhere('class', LayoutBuilderPageTypesContribution::class);
    $routes = $contributions->firstWhere('class', LayoutBuilderRoutesContribution::class);
    $migrations = $contributions->firstWhere('class', LayoutBuilderMigrationsContribution::class);

    throw_unless(is_array($models), RuntimeException::class, 'Expected Layout Builder model contribution array.');
    throw_unless(is_array($pageTypes), RuntimeException::class, 'Expected Layout Builder page type contribution array.');
    throw_unless(is_array($routes), RuntimeException::class, 'Expected Layout Builder route contribution array.');
    throw_unless(is_array($migrations), RuntimeException::class, 'Expected Layout Builder migration contribution array.');

    expect($models)->toBeArray()
        ->and($models['modelClasses'])->toBe([
            Widget::class,
            WidgetAsset::class,
            WidgetWidget::class,
            LayoutPreset::class,
            LayoutPresetUsage::class,
            LayoutPresetSyncRun::class,
            LayoutPresetSyncResult::class,
            LayoutBulkChangeRun::class,
            LayoutBulkChangeResult::class,
        ])
        ->and($models['morphAliases'])->toBe([
            'widget' => Widget::class,
            'widget_asset' => WidgetAsset::class,
            'widget_widget' => WidgetWidget::class,
        ])
        ->and($pageTypes['pageTypes'])->toBe([
            [
                'name' => 'widget',
                'modelClass' => Widget::class,
            ],
        ])
        ->and(class_implements(LayoutBuilderPageTypesContribution::class))->toContain(RegistersExtensionPageType::class)
        ->and($routes['routes'])->toBe([
            'capell-layout-builder.fragments.show',
            'capell-layout-builder.layout-widgets.show',
            'capell-layout-builder.layout-widgets.localized.show',
        ])
        ->and($routes['reservedFrontendPath'])->toBe('_fragments')
        ->and($security['publicSurface']['routeNames'])->toEqualCanonicalizing([
            'GET /_capell/layout-widgets/{reference} (capell-layout-builder.layout-widgets.show)',
            'GET /_fragments/{reference} (capell-layout-builder.fragments.show)',
            'GET /{siteDomainPath}/_capell/layout-widgets/{reference} (capell-layout-builder.layout-widgets.localized.show)',
            'GET /_capell/content-sections/fragments/{reference} (capell-content-sections.fragments.show)',
            'GET /admin/layout-builder/canvas/{token} (capell-layout-builder.canvas)',
        ])
        ->and($security['publicSurface']['auth'])->toBe('mixed')
        ->and(class_implements(LayoutBuilderRoutesContribution::class))->toContain(RegistersExtensionRoute::class)
        ->and($migrations['migrationFiles'])->toBe([
            '2026_05_10_190841_02_create_widgets_table',
            '2026_05_10_190841_03_create_widget_assets_table',
            '2026_05_10_190841_04_create_widget_widgets_table',
            '2026_05_10_190841_05_add_container_widgets_to_layouts_table',
            '2026_05_10_190841_06_create_layout_presets_table',
            '2026_05_10_190844_01_create_sections_table',
            '2026_06_07_000001_create_layout_bulk_change_tables',
            '2026_07_09_000001_create_public_widget_snapshots_table',
            '2026_07_10_000001_add_linked_preset_fields_to_layout_presets_table',
            '2026_07_10_000002_create_layout_preset_usages_table',
            '2026_07_10_000003_create_layout_preset_sync_runs_table',
            '2026_08_28_000003_change_section_visibility_to_datetime',
            '2026_08_28_000003_change_widget_visibility_to_datetime',
            '2026_09_01_000001_add_shadowed_by_workspace_id_to_widgets_table',
            '2026_11_14_000001_grant_layout_builder_editor_permissions',
            '2026_11_22_000001_store_widget_asset_keys_as_text',
            '2026_12_23_000001_store_widget_asset_keys_without_padding_on_postgresql',
            '2026_12_23_000020_repair_starter_main_areas_beside_sidebars',
            '2026_12_30_000010_index_the_columns_layout_builder_looks_up',
        ])
        ->and(class_implements(LayoutBuilderMigrationsContribution::class))->toContain(RunsExtensionMigration::class);
});

it('declares every package migration file exactly once', function (): void {
    $manifest = layoutBuilderJson('capell.json');
    $contributes = $manifest['contributes'] ?? [];

    throw_unless(is_array($contributes), RuntimeException::class, 'Expected Layout Builder contributions array.');

    $migrationContribution = collect($contributes)
        ->firstWhere('class', LayoutBuilderMigrationsContribution::class);

    throw_unless(is_array($migrationContribution), RuntimeException::class, 'Expected Layout Builder migration contribution array.');

    $migrationFiles = $migrationContribution['migrationFiles'] ?? [];

    throw_unless(is_array($migrationFiles), RuntimeException::class, 'Expected Layout Builder migration files array.');

    $migrationFiles = array_values(array_map(
        static function (mixed $migrationFile): string {
            throw_unless(is_string($migrationFile), RuntimeException::class, 'Expected each Layout Builder migration filename to be a string.');

            return $migrationFile;
        },
        $migrationFiles,
    ));

    $packageMigrationFiles = array_map(
        static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
        glob(dirname(__DIR__, 2) . '/database/migrations/*.php') ?: [],
    );

    sort($migrationFiles);
    sort($packageMigrationFiles);

    expect($migrationFiles)->toBe(array_values(array_unique($migrationFiles)))
        ->and($migrationFiles)->toBe($packageMigrationFiles);
});

it('declares lifecycle actions that satisfy the installer contract', function (): void {
    $manifest = layoutBuilderJson('capell.json');
    $actions = $manifest['actions'] ?? [];
    throw_unless(is_array($actions), RuntimeException::class, 'Layout Builder actions must be an array.');

    expect($actions)->toHaveKeys(['install', 'setup']);

    foreach (['install', 'setup'] as $lifecycle) {
        $actionClass = $actions[$lifecycle] ?? null;
        throw_unless(is_string($actionClass), RuntimeException::class, 'Lifecycle action class must be a string.');

        expect($actionClass)->toBeString()
            ->and(class_exists($actionClass))->toBeTrue()
            ->and(is_subclass_of($actionClass, PackageLifecycleAction::class))->toBeTrue();
    }
});

it('keeps public layout output cacheable with invalidation metadata', function (): void {
    // Layout Builder renders query-free public HTML, so its frontend output is
    // origin-cacheable. The cacheable flag must agree with the public-output
    // contract and ship invalidation sources, or the manifest validator rejects
    // it ("cacheable frontend surfaces need invalidation metadata") and the
    // origin HTML cache silently stops populating for every public page.
    $manifest = layoutBuilderJson('capell.json');
    $cacheSafety = data_get($manifest, 'performance.cacheSafety');

    throw_unless(is_array($cacheSafety), RuntimeException::class, 'Expected Layout Builder cacheSafety metadata array.');

    expect($cacheSafety['cacheable'])->toBeTrue();
    expect($cacheSafety['sensitiveOutput'])->toBeFalse();
    expect(data_get($manifest, 'security.publicOutput.cacheSafe'))->toBeTrue();

    $invalidationSources = $cacheSafety['invalidationSources'] ?? [];
    throw_unless(is_array($invalidationSources), RuntimeException::class, 'Expected Layout Builder invalidation sources array.');

    $invalidationModels = collect($invalidationSources)->pluck('model')->all();

    expect($cacheSafety['invalidationSources'])->not->toBeEmpty();
    expect($invalidationModels)->toContain(
        Page::class,
        PageUrl::class,
        Widget::class,
        WidgetAsset::class,
        WidgetWidget::class,
        LayoutPreset::class,
    );
});

it('references committed marketplace and screenshot manifest images', function (): void {
    $manifest = layoutBuilderJson('capell.json');
    $screenshots = layoutBuilderJson('docs/screenshots.json');
    $packageRoot = dirname(__DIR__, 2);
    $repositoryRoot = dirname(__DIR__, 4);

    foreach ($manifest['marketplace']['screenshots'] ?? [] as $screenshot) {
        throw_unless(is_array($screenshot), RuntimeException::class, 'Expected marketplace screenshot metadata.');
        $path = $screenshot['path'] ?? null;
        throw_unless(is_string($path), RuntimeException::class, 'Expected a marketplace screenshot path.');

        expect($screenshot)->toHaveKey('path')
            ->and(is_file($packageRoot . '/' . $path))->toBeTrue();
    }

    foreach ($screenshots['entries'] ?? [] as $entry) {
        throw_unless(is_array($entry), RuntimeException::class, 'Expected screenshot manifest metadata.');
        $screenshotPath = $entry['screenshotPath'] ?? null;
        throw_unless(is_string($screenshotPath), RuntimeException::class, 'Expected a screenshot manifest path.');

        expect($entry)->toHaveKey('screenshotPath');

        if (($entry['required'] ?? false) === true) {
            expect(is_file($repositoryRoot . '/' . $screenshotPath))->toBeTrue();
        }
    }
});

/**
 * @return array<string, mixed>
 */
function layoutBuilderJson(string $path): array
{
    $contents = file_get_contents(dirname(__DIR__, 2) . '/' . $path);

    return json_decode($contents !== false ? $contents : '[]', true, flags: JSON_THROW_ON_ERROR);
}

it('declares media invalidation for the public builder block render data', function (): void {
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $sources = data_get($manifest, 'performance.cacheSafety.invalidationSources');
    throw_unless(is_array($sources), LogicException::class);

    expect(array_column($sources, 'model'))->toContain(Media::class)
        ->and(data_get($manifest, 'performance.cacheSafety.variesBy'))->toBe(['page'])
        ->and(class_implements(BuilderBlockPublicRenderDataContributor::class))->toContain(RegistersExtensionPublicRenderData::class);
});

it('registers preset recovery with Artisan and the package command manifest', function (): void {
    expect(Artisan::all())->toHaveKey('layout-builder:resync-preset');
    $this->artisan('layout-builder:resync-preset', ['preset' => 'missing-preset'])
        ->expectsOutputToContain(__('capell-layout-builder::message.linked_preset_not_found'))
        ->assertFailed();

    $manifest = layoutBuilderJson('capell.json');
    $contributions = $manifest['contributes'] ?? null;
    throw_unless(is_array($contributions), RuntimeException::class, 'Expected manifest contributions.');
    $commands = collect($contributions)->firstWhere('type', 'console-command');
    expect(data_get($manifest, 'commands.resyncPreset'))->toBe('layout-builder:resync-preset')
        ->and(data_get($commands, 'commands'))->toContain('layout-builder:resync-preset');
});
