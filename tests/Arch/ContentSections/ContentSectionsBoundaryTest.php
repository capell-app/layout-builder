<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Actions\ResolvePublicWidgetAssetsAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Loader\LayoutLoader;
use Symfony\Component\Finder\Finder;

// Outcome: sections go on working when the page builder's own classes change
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
        // Asks for a page's address by the same rule as every widget, also on a site without a domain.
        'packages/layout-builder/src/ContentSections/Actions/BuildSectionAssetRenderDataAction.php',
        'packages/layout-builder/src/ContentSections/Actions/BuildSectionUsageSummaryAction.php',
        'packages/layout-builder/src/ContentSections/Actions/Fragments/RenderPublicSectionFragmentAction.php',
        // Takes the same items as a widget does, by the same rule.
        'packages/layout-builder/src/ContentSections/Filament/Concerns/HasAssetsRelationManager.php',
        // Saves drafts through the same bridge as the item form, so the two cannot come to treat live words differently.
        'packages/layout-builder/src/ContentSections/Filament/Resources/Sections/Pages/EditSection.php',
        'packages/layout-builder/src/ContentSections/Filament/Resources/Sections/Tables/SectionsTable.php',
        // Ask whether another site shows the section by the one rule that widgets follow, so the two cannot differ on rights.
        'packages/layout-builder/src/ContentSections/Bridges/PublishingStudio/SectionWorkspaceBridge.php',
        'packages/layout-builder/src/ContentSections/Filament/Resources/Sections/RelationManagers/SectionAssetsRelationManager.php',
        'packages/layout-builder/src/ContentSections/Policies/SectionPolicy.php',
        // The one place the sections ask who may change what published pages show, by the rule layouts and widgets follow.
        'packages/layout-builder/src/ContentSections/Support/SectionReview.php',
        'packages/layout-builder/src/ContentSections/Support/SectionUsageScope.php',
        'packages/layout-builder/src/ContentSections/Support/SectionPublicLayoutWidgetPayloadContributor.php',
    ]);
});

it('distinguishes public contracts from implementation imports and inline references', function (): void {
    expect(contentSectionsLayoutBuilderImplementationReferences('use Capell\\LayoutBuilder\\Contracts\\PublicLayoutAssetMembership;'))->toBe([])
        ->and(contentSectionsLayoutBuilderImplementationReferences('use Capell\\LayoutBuilder\\Models\\Widget;'))->toBe([Widget::class])
        ->and(contentSectionsLayoutBuilderImplementationReferences('use Capell\\LayoutBuilder as Builder;'))->toBe(['Capell\\LayoutBuilder'])
        ->and(contentSectionsLayoutBuilderImplementationReferences('resolve(' . LayoutLoader::class . '::class)'))->toBe([LayoutLoader::class])
        ->and(contentSectionsLayoutBuilderImplementationReferences(ResolvePublicWidgetAssetsAction::class . '::run()'))->toBe([ResolvePublicWidgetAssetsAction::class]);
});

/** @return list<string> */
function contentSectionsLayoutBuilderImplementationReferences(string $source): array
{
    preg_match_all('~Capell\\\\LayoutBuilder(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*~', $source, $matches);

    return array_values(array_filter(array_unique($matches[0]), static fn (string $reference): bool => $reference !== 'Capell\\LayoutBuilder\\Contracts' && ! str_starts_with($reference, 'Capell\\LayoutBuilder\\Contracts\\')));
}
