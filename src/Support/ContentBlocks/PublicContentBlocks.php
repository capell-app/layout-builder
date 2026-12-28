<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentBlocks;

use Capell\BlockLibrary\Contracts\BlockRenderer;
use Capell\BlockLibrary\Data\BlockDefinitionData;
use Capell\BlockLibrary\Support\BlockRegistry;
use Capell\Core\Data\Manifest\ExtensionContributionData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\ExtensionContributionType;
use Capell\Core\Facades\CapellCore;
use Capell\LayoutBuilder\Enums\LayoutWidgetTarget;
use Capell\LayoutBuilder\Support\LayoutWidgets\LayoutWidgetRegistry;

/** Says which content blocks visitors can see. The page editor offers these and no others. */
final readonly class PublicContentBlocks
{
    public function __construct(
        private LayoutWidgetRegistry $widgets,
        private BlockRegistry $definitions,
    ) {}

    public function component(string $type): ?string
    {
        return $this->widgets->get($type, LayoutWidgetTarget::FrontendBlade);
    }

    /** The definition of a block that its package draws with a renderer of its own instead of a Blade component. */
    public function rendered(string $type): ?BlockDefinitionData
    {
        $definition = $this->component($type) === null ? $this->definitions->get($type) : null;

        return $definition instanceof BlockDefinitionData
            && $definition->safeForPublicOutput
            && $definition->renderer !== null
            && is_a($definition->renderer, BlockRenderer::class, true)
            && ! $this->isSwitchedOff($definition->sourcePackage) ? $definition : null;
    }

    public function canBeShown(string $type): bool
    {
        return $this->component($type) !== null
            || $this->rendered($type) instanceof BlockDefinitionData
            // A site with its own Inertia front end shows a block that has only an Inertia component.
            || $this->widgets->get($type, LayoutWidgetTarget::FrontendInertia) !== null;
    }

    /**
     * Whether nothing here knows the block, so that only a front end of the site's own can draw it. The manifest of an
     * extension that is off still names its blocks, and a name that starts with "capell-app." is always Capell's.
     */
    public function isUnknown(string $type): bool
    {
        return ! $this->canBeShown($type)
            && ! $this->definitions->has($type)
            && ! str_starts_with($type, 'capell-app.')
            && CapellCore::getPackages()->doesntContain(static fn (PackageData $package): bool => array_any(
                $package->getContributions(),
                static fn (ExtensionContributionData $contribution): bool => $contribution->type === ExtensionContributionType::ContentWidget
                    && $contribution->key === $type,
            ));
    }

    /** An extension that is off may still register its block. Blocks name their package in full or by its short name. */
    private function isSwitchedOff(string $sourcePackage): bool
    {
        $package = str_contains($sourcePackage, '/') ? $sourcePackage : 'capell-app/' . $sourcePackage;

        return CapellCore::hasPackage($package) && ! CapellCore::isPackageEnabled($package);
    }
}
