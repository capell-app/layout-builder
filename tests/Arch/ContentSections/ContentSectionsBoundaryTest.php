<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('only depends on the layout-builder package through public contracts', function (): void {
    $rootPath = dirname(__DIR__, 5);
    $contentSectionsPath = $rootPath . '/packages/layout-builder/src/ContentSections';
    $violations = [];

    $files = (new Finder)
        ->files()
        ->in([
            $contentSectionsPath,
            $rootPath . '/packages/layout-builder/resources/modules/content-sections',
        ])
        ->name(['*.php', '*.blade.php', '*.md', '*.json'])
        ->contains('Capell\LayoutBuilder');

    foreach ($files as $file) {
        if (contentSectionsLayoutBuilderImplementationReferences($file->getContents()) !== []) {
            $violations[] = str_replace($rootPath . '/', '', $file->getPathname());
        }
    }

    expect($violations)->toEqualCanonicalizing([
        'packages/layout-builder/src/ContentSections/Actions/BuildSectionUsageSummaryAction.php',
        'packages/layout-builder/src/ContentSections/Actions/Fragments/RenderPublicSectionFragmentAction.php',
        'packages/layout-builder/src/ContentSections/Filament/Resources/Sections/Tables/SectionsTable.php',
        'packages/layout-builder/src/ContentSections/Support/SectionUsageScope.php',
        'packages/layout-builder/src/ContentSections/Support/SectionPublicLayoutWidgetPayloadContributor.php',
    ]);
});

it('distinguishes public contracts from implementation imports and inline references', function (): void {
    expect(contentSectionsLayoutBuilderImplementationReferences('use Capell\\LayoutBuilder\\Contracts\\PublicLayoutAssetMembership;'))->toBe([])
        ->and(contentSectionsLayoutBuilderImplementationReferences('use Capell\\LayoutBuilder\\Models\\Widget;'))->toBe(['Capell\\LayoutBuilder\\Models\\Widget'])
        ->and(contentSectionsLayoutBuilderImplementationReferences('use Capell\\LayoutBuilder as Builder;'))->toBe(['Capell\\LayoutBuilder'])
        ->and(contentSectionsLayoutBuilderImplementationReferences('resolve(\\Capell\\LayoutBuilder\\Support\\Loader\\LayoutLoader::class)'))->toBe(['Capell\\LayoutBuilder\\Support\\Loader\\LayoutLoader'])
        ->and(contentSectionsLayoutBuilderImplementationReferences('Capell\\LayoutBuilder\\Actions\\ResolvePublicWidgetAssetsAction::run()'))->toBe(['Capell\\LayoutBuilder\\Actions\\ResolvePublicWidgetAssetsAction']);
});

/** @return list<string> */
function contentSectionsLayoutBuilderImplementationReferences(string $source): array
{
    preg_match_all('~Capell\\\\LayoutBuilder(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*~', $source, $matches);

    return array_values(array_filter(array_unique($matches[0]), static fn (string $reference): bool => $reference !== 'Capell\\LayoutBuilder\\Contracts' && ! str_starts_with($reference, 'Capell\\LayoutBuilder\\Contracts\\')));
}
