<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\ContentBlocks;

use Capell\BlockLibrary\Contracts\BlockRenderer;
use Capell\BlockLibrary\Data\BlockDefinitionData;
use Capell\BlockLibrary\Data\BuilderBlockRenderData;
use Capell\Core\Actions\Interactions\ResolveInteractionTriggersAction;
use Capell\Core\Actions\Presentation\ResolvePresentationSettingsAction;
use Capell\Frontend\Exceptions\WidgetLibraryException;
use Capell\LayoutBuilder\Actions\WidgetExtensions\RenderPublicWidgetExtensionAction;
use Capell\LayoutBuilder\Data\WidgetExtensions\WidgetExtensionDefinitionData;
use Capell\LayoutBuilder\Enums\LayoutWidgetTarget;
use Capell\LayoutBuilder\Support\ContentBlocks\ContentBlockFaults;
use Capell\LayoutBuilder\Support\ContentBlocks\PublicContentBlocks;
use Capell\LayoutBuilder\Support\LayoutBuilderLayoutWidgetResourceUsageContributor;
use Capell\LayoutBuilder\Support\LayoutWidgets\LayoutWidgetRegistry;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\View\ComponentAttributeBag;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Draws one content block of a page. A block that cannot be drawn is left out, and never takes the page down.
 *
 * @method static string run(mixed $block, mixed $context, ComponentAttributeBag $attributes, ?BuilderBlockRenderData $prepared = null)
 */
final class RenderContentBlockAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly PublicContentBlocks $blocks,
        private readonly ContentBlockFaults $faults,
        private readonly LayoutWidgetRegistry $widgets,
        private readonly WidgetExtensionRegistry $extensions,
        private readonly RenderPublicWidgetExtensionAction $extensionRenderer,
    ) {}

    public function handle(mixed $block, mixed $context, ComponentAttributeBag $attributes, ?BuilderBlockRenderData $prepared = null): string
    {
        $type = is_array($block) ? ($block['type'] ?? null) : null;

        if (is_array($block) && is_string($type) && $this->extensions->definition($type) instanceof WidgetExtensionDefinitionData) {
            return $this->extensionRenderer->render($block);
        }

        $draw = fn (): string => $this->render($block, $type, $context, $attributes, $prepared);

        return $this->faults->shield(
            $draw,
            fn (Throwable $fault): string => $this->faults->areLoud() ? throw $fault : $this->faults->leaveOut($type, $fault),
        );
    }

    private function render(mixed $block, mixed $type, mixed $context, ComponentAttributeBag $attributes, ?BuilderBlockRenderData $prepared): string
    {
        throw_unless(is_array($block) && is_string($type), WidgetLibraryException::class, 'A content block has no type.');

        $component = $this->blocks->component($type);
        $rendered = $this->blocks->rendered($type);
        throw_if($component === null && ! $rendered instanceof BlockDefinitionData, WidgetLibraryException::class, sprintf("Widget component for type '%s' not found.", $type));

        $data = $block['data'] ?? null;
        throw_unless(is_array($data), WidgetLibraryException::class, sprintf("Widget data for type '%s' is missing or invalid.", $type));
        unset($data['__capell']);

        // Hydrated and sanitised before the page is drawn; saved authoring state never reaches the view.
        $isBuilderBlock = $component !== null && str_starts_with($component, 'capell-block-library::builder.');
        throw_if($isBuilderBlock && ! $prepared instanceof BuilderBlockRenderData, WidgetLibraryException::class, sprintf("Render data for builder block '%s' was not prepared.", $type));

        $definition = $this->widgets->definition($type, LayoutWidgetTarget::FrontendBlade);

        return view('capell-layout-builder::components.layout-widgets.block', [
            'blockComponent' => $component,
            'blockAttributes' => $isBuilderBlock
                ? new ComponentAttributeBag(['renderData' => $prepared])
                : $attributes->merge($data, escape: false),
            'context' => $context,
            'html' => $rendered instanceof BlockDefinitionData ? $this->renderedHtml($rendered, $data) : null,
            'settings' => ResolvePresentationSettingsAction::make()->fromWidgetBlockData($block, $definition->defaultPresentationSettings ?? []),
            'interactions' => ResolveInteractionTriggersAction::make()->fromWidgetBlockData($block, $definition->defaultInteractionTriggers ?? []),
            'resourcePublicIds' => array_map(
                LayoutBuilderLayoutWidgetResourceUsageContributor::resourceGroupPublicId(...),
                array_values($definition->resourceGroups ?? []),
            ),
        ])->render();
    }

    /** @param array<array-key, mixed> $data */
    private function renderedHtml(BlockDefinitionData $definition, array $data): string
    {
        $renderer = $definition->renderer === null ? null : resolve($definition->renderer);
        throw_unless($renderer instanceof BlockRenderer, WidgetLibraryException::class, sprintf("The renderer of block '%s' cannot be used.", $definition->key));
        $html = $renderer->render($definition, $data);

        return $html instanceof Htmlable ? $html->toHtml() : $html;
    }
}
