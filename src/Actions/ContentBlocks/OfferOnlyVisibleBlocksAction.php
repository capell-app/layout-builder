<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\ContentBlocks;

use Capell\Admin\Filament\Components\Forms\Editor\ContentBuilder;
use Capell\Admin\Support\Widgets\UnavailableContentWidgetState;
use Capell\LayoutBuilder\Support\ContentBlocks\PublicContentBlocks;
use Filament\Forms\Components\Builder\Block;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Keeps blocks that visitors cannot see out of the list of blocks to add. Such a block that a page already holds keeps
 * its place in the editor, its fields and everything typed in it, under a note that visitors do not get it.
 *
 * @method static void run(ContentBuilder $builder)
 */
final class OfferOnlyVisibleBlocksAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly PublicContentBlocks $blocks) {}

    public function handle(ContentBuilder $builder): void
    {
        $components = $builder->getDefaultChildComponents();

        foreach ($components instanceof Schema ? [] : $components as $block) {
            if ($block instanceof Block && ! $this->blocks->canBeShown($block->getName())) {
                // Filament offers a block until the page holds its maximum, and shows the ones that are there regardless.
                $block->maxItems(static fn (Block $component): ?int => self::canBeCounted($component) ? 0 : null);

                // The editor already says that the package of this one is gone.
                if ($block->getName() !== UnavailableContentWidgetState::PLACEHOLDER_TYPE) {
                    self::sayThatVisitorsDoNotGetIt($block);
                }
            }
        }
    }

    private static function sayThatVisitorsDoNotGetIt(Block $block): void
    {
        $fields = clone $block;

        $block->schema(static function (Block $component) use ($fields): array {
            $children = $fields->container($component->getContainer())->getDefaultChildComponents();
            $label = $component->getLabel();
            $label = $label instanceof Htmlable ? strip_tags($label->toHtml()) : $label;

            return [
                Callout::make(__('capell-layout-builder::message.block_not_shown', ['block' => $label]))->warning(),
                ...($children instanceof Schema ? $children->getComponents(withHidden: true) : $children),
            ];
        });
    }

    /** Filament's count fails on content that is empty or damaged, and with it the whole editor. */
    private static function canBeCounted(Block $block): bool
    {
        $builder = $block->getContainer()->getParentComponent();
        $content = $builder instanceof ContentBuilder ? $builder->getRawState() : null;

        return is_array($content) && array_all($content, static fn (mixed $item): bool => is_array($item) && isset($item['type']));
    }
}
