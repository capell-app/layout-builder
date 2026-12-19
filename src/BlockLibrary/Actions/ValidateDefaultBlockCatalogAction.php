<?php

declare(strict_types=1);

namespace Capell\BlockLibrary\Actions;

use Capell\BlockLibrary\Contracts\BlockDemoContentProvider;
use Capell\BlockLibrary\Contracts\BlockFixtureProvider;
use Capell\BlockLibrary\Data\BlockDefinitionData;
use Capell\BlockLibrary\Data\BlockFixtureData;
use Capell\BlockLibrary\Health\BlockLibraryHealthCheck;
use Capell\BlockLibrary\Support\BlockRegistry;
use Capell\BlockLibrary\Support\BuilderBlockDiscovery;
use Capell\BlockLibrary\Support\DefaultBlockCatalog;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\View;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class ValidateDefaultBlockCatalogAction
{
    use AsFake;
    use AsObject;

    private const string PACKAGE_NAME = 'capell-app/layout-builder';

    /**
     * @return Collection<int, DoctorCheckResultData>
     */
    public function handle(): Collection
    {
        return collect([
            $this->checkRegistry(),
            $this->checkCatalogDefinitions(),
            $this->checkAccessibilityContracts(),
            $this->checkSchemaLifecycleMetadata(),
            $this->checkFixtureAndDemoProviders(),
            $this->checkTranslations(),
            $this->checkViews(),
            $this->checkBuilderBlocks(),
            $this->checkScreenshots(),
            $this->checkManifest(),
        ]);
    }

    private function checkRegistry(): DoctorCheckResultData
    {
        try {
            $registry = resolve(BlockRegistry::class);
        } catch (Throwable $throwable) {
            return new DoctorCheckResultData(
                label: 'Block Library: block catalogue available',
                passed: false,
                message: 'Unable to resolve the content block registry.',
                remediation: $throwable->getMessage(),
                id: 'legacy.block.library.registry.binding',
            );
        }

        return new DoctorCheckResultData(
            label: 'Block Library: block catalogue available',
            passed: true,
            message: sprintf('Content block registry is resolvable with %d registered block definition(s).', count($registry->all())),
            id: 'legacy.block.library.registry.binding',
        );
    }

    private function checkCatalogDefinitions(): DoctorCheckResultData
    {
        $missing = [];
        $unsafe = [];
        $wrongPackage = [];

        foreach (DefaultBlockCatalog::keys() as $key) {
            $definition = $this->definitionFor($key);

            if (! $definition instanceof BlockDefinitionData) {
                $missing[] = $key;

                continue;
            }

            if (! $definition->safeForPublicOutput) {
                $unsafe[] = $key;
            }

            if ($definition->sourcePackage !== self::PACKAGE_NAME) {
                $wrongPackage[] = $key;
            }
        }

        $issues = [
            ...$this->formatIssues('missing definitions', $missing),
            ...$this->formatIssues('not marked safe for public output', $unsafe),
            ...$this->formatIssues('with unexpected source package', $wrongPackage),
        ];

        if ($issues !== []) {
            return new DoctorCheckResultData(
                label: 'Block Library: default block types available',
                passed: false,
                message: 'Catalog definition issues: ' . implode('; ', $issues) . '.',
                remediation: 'Ensure DefaultBlockDefinitionProvider registers every DefaultBlockCatalog key as a public-safe block from capell-app/layout-builder.',
                id: 'legacy.block.library.default.catalog.definitions',
            );
        }

        return new DoctorCheckResultData(
            label: 'Block Library: default block types available',
            passed: true,
            message: sprintf('All %d default catalog block definition(s) are registered and public-safe.', count(DefaultBlockCatalog::keys())),
            id: 'legacy.block.library.default.catalog.definitions',
        );
    }

    private function checkAccessibilityContracts(): DoctorCheckResultData
    {
        $missing = [];
        $incomplete = [];

        foreach (DefaultBlockCatalog::keys() as $key) {
            $definition = $this->definitionFor($key);

            if (! $definition instanceof BlockDefinitionData) {
                $missing[] = $key;

                continue;
            }

            $contract = $definition->accessibilityContract;

            if (
                $contract->semanticRules === []
                || $contract->keyboardRules === []
                || $contract->contrastPairs === []
                || $contract->mediaRules === []
            ) {
                $incomplete[] = $key;
            }
        }

        $issues = [
            ...$this->formatIssues('missing definitions', $missing),
            ...$this->formatIssues('with incomplete accessibility contracts', $incomplete),
        ];

        if ($issues !== []) {
            return new DoctorCheckResultData(
                label: 'Block Library: accessibility rules declared',
                passed: false,
                message: 'Accessibility contract issues: ' . implode('; ', $issues) . '.',
                remediation: 'Declare semantic, keyboard, contrast, and media accessibility rules for every default block definition.',
                id: 'legacy.block.library.accessibility.contracts',
            );
        }

        return new DoctorCheckResultData(
            label: 'Block Library: accessibility rules declared',
            passed: true,
            message: sprintf('All %d default catalog block definition(s) declare complete accessibility contracts.', count(DefaultBlockCatalog::keys())),
            id: 'legacy.block.library.accessibility.contracts',
        );
    }

    private function checkSchemaLifecycleMetadata(): DoctorCheckResultData
    {
        $missing = [];
        $invalidVersions = [];
        $selfReplacing = [];
        $missingDeprecationNotes = [];

        foreach (DefaultBlockCatalog::keys() as $key) {
            $definition = $this->definitionFor($key);

            if (! $definition instanceof BlockDefinitionData) {
                $missing[] = $key;

                continue;
            }

            if ($definition->schemaVersion < 1) {
                $invalidVersions[] = $key;
            }

            if ($definition->replacementKey === $definition->key) {
                $selfReplacing[] = $key;
            }

            if ($definition->deprecated && ($definition->deprecationNote === null || trim($definition->deprecationNote) === '')) {
                $missingDeprecationNotes[] = $key;
            }
        }

        $issues = [
            ...$this->formatIssues('missing definitions', $missing),
            ...$this->formatIssues('with invalid schema versions', $invalidVersions),
            ...$this->formatIssues('that replace themselves', $selfReplacing),
            ...$this->formatIssues('deprecated without notes', $missingDeprecationNotes),
        ];

        if ($issues !== []) {
            return new DoctorCheckResultData(
                label: 'Block Library: block data versions declared',
                passed: false,
                message: 'Schema lifecycle issues: ' . implode('; ', $issues) . '.',
                remediation: 'Declare schemaVersion >= 1 for every block and include deprecation notes plus a distinct replacement key for deprecated blocks.',
                id: 'legacy.block.library.schema.lifecycle.metadata',
            );
        }

        return new DoctorCheckResultData(
            label: 'Block Library: block data versions declared',
            passed: true,
            message: sprintf('All %d default catalog block definition(s) declare valid schema lifecycle metadata.', count(DefaultBlockCatalog::keys())),
            id: 'legacy.block.library.schema.lifecycle.metadata',
        );
    }

    private function checkFixtureAndDemoProviders(): DoctorCheckResultData
    {
        $missingFixtureProviders = [];
        $emptyFixtures = [];
        $missingDemoProviders = [];
        $emptyDemoContent = [];

        foreach (DefaultBlockCatalog::keys() as $key) {
            $definition = $this->definitionFor($key);

            if (! $definition instanceof BlockDefinitionData) {
                continue;
            }

            if ($definition->fixtureProvider === null) {
                $missingFixtureProviders[] = $key;
            } elseif (! $this->fixtureProviderHasFixtures($definition)) {
                $emptyFixtures[] = $key;
            }

            if ($definition->demoContentProvider === null) {
                $missingDemoProviders[] = $key;
            } elseif (! $this->demoProviderHasContent($definition)) {
                $emptyDemoContent[] = $key;
            }
        }

        $issues = [
            ...$this->formatIssues('missing fixture providers', $missingFixtureProviders),
            ...$this->formatIssues('with empty fixtures', $emptyFixtures),
            ...$this->formatIssues('missing demo content providers', $missingDemoProviders),
            ...$this->formatIssues('with empty demo content', $emptyDemoContent),
        ];

        if ($issues !== []) {
            return new DoctorCheckResultData(
                label: 'Block Library: preview and demo data available',
                passed: false,
                message: 'Fixture or demo provider issues: ' . implode('; ', $issues) . '.',
                remediation: 'Attach package-owned fixture and demo content providers that return deterministic public-safe payloads for every default block.',
                id: 'legacy.block.library.fixture.and.demo.providers',
            );
        }

        return new DoctorCheckResultData(
            label: 'Block Library: preview and demo data available',
            passed: true,
            message: sprintf('All %d default catalog block definition(s) provide fixture and demo payloads.', count(DefaultBlockCatalog::keys())),
            id: 'legacy.block.library.fixture.and.demo.providers',
        );
    }

    private function checkTranslations(): DoctorCheckResultData
    {
        $missing = [];

        foreach (DefaultBlockCatalog::keys() as $key) {
            foreach (['label', 'description'] as $field) {
                $translationKey = 'capell-layout-builder::blocks.catalog.' . $key . '.' . $field;

                if (! Lang::has($translationKey)) {
                    $missing[] = $translationKey;
                }
            }
        }

        if ($missing !== []) {
            return new DoctorCheckResultData(
                label: 'Block Library: block translations present',
                passed: false,
                message: 'Missing translation keys: ' . implode(', ', $missing) . '.',
                remediation: 'Add the missing catalog label and description keys to resources/lang/en/blocks.php.',
                id: 'legacy.block.library.catalog.translations',
            );
        }

        return new DoctorCheckResultData(
            label: 'Block Library: block translations present',
            passed: true,
            message: 'Every default catalog block has label and description translations.',
            id: 'legacy.block.library.catalog.translations',
        );
    }

    private function checkViews(): DoctorCheckResultData
    {
        $missingPublicViews = [];
        $missingPreviewViews = [];

        foreach (DefaultBlockCatalog::keys() as $key) {
            $definition = $this->definitionFor($key);

            if (! $definition instanceof BlockDefinitionData) {
                continue;
            }

            if (! View::exists($definition->publicViewName())) {
                $missingPublicViews[] = $definition->publicViewName();
            }

            if (! View::exists($definition->previewViewName())) {
                $missingPreviewViews[] = $definition->previewViewName();
            }
        }

        $issues = [
            ...$this->formatIssues('missing public views', $missingPublicViews),
            ...$this->formatIssues('missing preview views', $missingPreviewViews),
        ];

        if ($issues !== []) {
            return new DoctorCheckResultData(
                label: 'Block Library: block templates available',
                passed: false,
                message: 'Catalog view issues: ' . implode('; ', $issues) . '.',
                remediation: 'Add the missing public or preview Blade views under resources/modules/block-library/views/blocks/catalog.',
                id: 'legacy.block.library.catalog.views',
            );
        }

        return new DoctorCheckResultData(
            label: 'Block Library: block templates available',
            passed: true,
            message: 'Every default catalog block has resolvable public and preview views.',
            id: 'legacy.block.library.catalog.views',
        );
    }

    private function checkBuilderBlocks(): DoctorCheckResultData
    {
        try {
            $blocks = resolve(BuilderBlockDiscovery::class)->filamentBlocks();
        } catch (Throwable $throwable) {
            return new DoctorCheckResultData(
                label: 'Block Library: editor blocks available',
                passed: false,
                message: 'Unable to discover Filament builder blocks.',
                remediation: $throwable->getMessage(),
                id: 'legacy.block.library.filament.builder.blocks',
            );
        }

        $blockNames = collect($blocks)
            ->map(static fn (mixed $block): string => method_exists($block, 'getName') ? (string) $block->getName() : '')
            ->filter(static fn (string $name): bool => $name !== '')
            ->values()
            ->all();

        $missing = array_values(array_diff(DefaultBlockCatalog::keys(), $blockNames));

        if ($missing !== []) {
            return new DoctorCheckResultData(
                label: 'Block Library: editor blocks available',
                passed: false,
                message: 'Missing builder blocks: ' . implode(', ', $missing) . '.',
                remediation: 'Add or register matching Filament Builder block classes for every DefaultBlockCatalog key.',
                id: 'legacy.block.library.filament.builder.blocks',
            );
        }

        return new DoctorCheckResultData(
            label: 'Block Library: editor blocks available',
            passed: true,
            message: sprintf('All %d default catalog block(s) have discoverable Filament Builder blocks.', count(DefaultBlockCatalog::keys())),
            id: 'legacy.block.library.filament.builder.blocks',
        );
    }

    private function checkScreenshots(): DoctorCheckResultData
    {
        $requiredScreenshots = $this->requiredScreenshotPaths();
        $missing = array_values(array_filter(
            $requiredScreenshots,
            fn (string $path): bool => ! File::exists($this->packagePath($path)),
        ));

        if ($missing !== []) {
            return new DoctorCheckResultData(
                label: 'Block Library: block screenshots present',
                passed: false,
                message: 'Missing required screenshot files: ' . implode(', ', $missing) . '.',
                remediation: 'Capture and commit the required screenshots declared in docs/screenshots.json.',
                id: 'legacy.block.library.catalog.screenshots',
            );
        }

        return new DoctorCheckResultData(
            label: 'Block Library: block screenshots present',
            passed: true,
            message: sprintf('All %d required screenshot file(s) declared in docs/screenshots.json exist.', count($requiredScreenshots)),
            id: 'legacy.block.library.catalog.screenshots',
        );
    }

    /**
     * @return list<string>
     */
    private function requiredScreenshotPaths(): array
    {
        $contractPath = $this->packagePath('docs/screenshots.json');

        if (! File::exists($contractPath)) {
            return ['docs/screenshots.json'];
        }

        /** @var array<string, mixed> $contract */
        $contract = json_decode(File::get($contractPath), associative: true, flags: JSON_THROW_ON_ERROR);
        $entries = is_array($contract['entries'] ?? null) ? $contract['entries'] : [];

        return array_values(collect($entries)
            ->filter(static fn (mixed $entry): bool => is_array($entry) && ($entry['required'] ?? false) === true)
            ->map(static fn (array $entry): string => (string) ($entry['screenshotPath'] ?? ''))
            ->filter(static fn (string $path): bool => $path !== '')
            ->map(static fn (string $path): string => str_replace('packages/layout-builder/', '', $path))
            ->all());
    }

    private function checkManifest(): DoctorCheckResultData
    {
        $manifestPath = $this->packagePath('capell.json');

        if (! File::exists($manifestPath)) {
            return new DoctorCheckResultData(
                label: 'Block Library: health checks declared',
                passed: false,
                message: 'capell.json is missing.',
                remediation: 'Restore the package manifest with BlockLibraryHealthCheck declared under healthChecks.',
                id: 'legacy.block.library.manifest.health.declaration',
            );
        }

        /** @var array<string, mixed> $manifest */
        $manifest = json_decode(File::get($manifestPath), associative: true, flags: JSON_THROW_ON_ERROR);
        $healthChecks = is_array($manifest['healthChecks'] ?? null) ? $manifest['healthChecks'] : [];
        $healthCheck = collect($healthChecks)->first(
            static fn (mixed $check): bool => is_array($check)
                && ($check['class'] ?? null) === BlockLibraryHealthCheck::class,
        );

        if (! is_array($healthCheck)) {
            return new DoctorCheckResultData(
                label: 'Block Library: health checks declared',
                passed: false,
                message: 'BlockLibraryHealthCheck is not declared in capell.json healthChecks.',
                remediation: 'Add Capell\\BlockLibrary\\Health\\BlockLibraryHealthCheck to capell.json healthChecks.',
                id: 'legacy.block.library.manifest.health.declaration',
            );
        }

        if (($healthCheck['severity'] ?? null) !== 'critical') {
            return new DoctorCheckResultData(
                label: 'Block Library: health checks declared',
                passed: false,
                message: 'BlockLibraryHealthCheck is declared without critical severity.',
                remediation: 'Keep the Block Library catalog health check critical because it protects shared public block output.',
                id: 'legacy.block.library.manifest.health.declaration',
            );
        }

        return new DoctorCheckResultData(
            label: 'Block Library: health checks declared',
            passed: true,
            message: 'The manifest declares BlockLibraryHealthCheck as a critical shared health check.',
            id: 'legacy.block.library.manifest.health.declaration',
        );
    }

    private function definitionFor(string $key): ?BlockDefinitionData
    {
        try {
            return ResolveBlockDefinitionAction::run($key);
        } catch (Throwable) {
            return null;
        }
    }

    private function fixtureProviderHasFixtures(BlockDefinitionData $definition): bool
    {
        if ($definition->fixtureProvider === null || ! is_a($definition->fixtureProvider, BlockFixtureProvider::class, true)) {
            return false;
        }

        try {
            $provider = resolve($definition->fixtureProvider);

            if (! $provider instanceof BlockFixtureProvider) {
                return false;
            }

            foreach ($provider->fixtures($definition) as $fixture) {
                if ($fixture instanceof BlockFixtureData && $fixture->payload !== []) {
                    return true;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    private function demoProviderHasContent(BlockDefinitionData $definition): bool
    {
        if ($definition->demoContentProvider === null || ! is_a($definition->demoContentProvider, BlockDemoContentProvider::class, true)) {
            return false;
        }

        try {
            $provider = resolve($definition->demoContentProvider);

            return $provider instanceof BlockDemoContentProvider
                && $provider->demoContent($definition) !== [];
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function formatIssues(string $label, array $values): array
    {
        if ($values === []) {
            return [];
        }

        return [$label . ': ' . implode(', ', $values)];
    }

    private function packagePath(string $path): string
    {
        $path = preg_replace('#^resources/(views)(?=/|$)#', 'resources/modules/block-library/$1', ltrim($path, '/')) ?? $path;

        return dirname(__DIR__, 3) . '/' . $path;
    }
}
