<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\PublicPageText;

use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Illuminate\Support\Str;

/**
 * Lists the widget components that print the page's own text.
 *
 * A package with its own version of the Page content widget registers its
 * component here, so hiding that widget's container also keeps the text out of
 * llms.txt, Markdown copies, search and the headless API.
 */
final class PageTextWidgetRegistry
{
    /** @var list<string> */
    private array $components = [WidgetComponentEnum::PageContent->value];

    public function register(string $component): self
    {
        $this->components = array_values(array_unique([...$this->components, $component]));

        return $this;
    }

    /** @return list<string> */
    public function components(): array
    {
        return $this->components;
    }

    /** Whether a component of somebody else's theme or extension, which may print the page's text, is not in this list. */
    public function mayPrintUnnamed(?string $component): bool
    {
        if ($component === null || in_array($component, $this->components, true)) {
            return false;
        }

        $definition = resolve(RenderableRegistry::class)->allForType(RenderableTypeEnum::LayoutWidget)[$component] ?? null;

        // The page leaves out a widget whose component nobody registers, such as one of a theme that was removed.
        if (! $definition instanceof RenderableDefinitionData) {
            return false;
        }

        return ! Str::startsWith(Str::lower($definition->blade ?? $definition->livewire ?? $component), 'capell');
    }

    /** Whether a widget with this component prints the page's text when "Show page content" is ticked in the layout. */
    public function followsShowPageContent(?string $component): bool
    {
        $own = $component === null ? null : WidgetComponentEnum::tryFrom($component);

        // A component of another package is taken at its word. The rest of our own print nothing for it.
        return ! $own instanceof WidgetComponentEnum || in_array($own, [
            WidgetComponentEnum::AssetCarousel,
            WidgetComponentEnum::Navigation,
            WidgetComponentEnum::PageChildren,
            WidgetComponentEnum::PageLatest,
            WidgetComponentEnum::PageSiblings,
            WidgetComponentEnum::Pages,
        ], true);
    }
}
