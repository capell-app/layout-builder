<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Inspector;

use Filament\Actions\Action;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Repeater;
use Illuminate\Contracts\Support\Htmlable;
use Override;

/**
 * Everything that can be done to one row of a list in the visual editor's panel, behind one button. The actions are the
 * list's own, so who may use them and what they do is decided where it always was.
 */
final class InspectorRowMenu extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::button.more'))
            ->view('capell-layout-builder::filament.components.inspector-row-menu')
            ->visible(static fn (self $action): bool => $action->getRowActions() !== []);
    }

    /** @return list<Action> */
    public function getRowActions(): array
    {
        $rows = $this->getSchemaComponent();
        $item = $this->getArguments()['item'] ?? null;

        if (! $rows instanceof Repeater && ! $rows instanceof Builder || ! is_string($item) && ! is_int($item)) {
            return [];
        }

        $state = $rows->getRawState();
        $items = is_array($state) ? array_map(strval(...), array_keys($state)) : [];
        $own = static fn (string $name): ?Action => $rows->getAction($name)?->__invoke(['item' => $item]);

        $up = $own($rows->getMoveUpActionName())?->label(__('capell-layout-builder::button.move_up'));
        $down = $own($rows->getMoveDownActionName())?->label(__('capell-layout-builder::button.move_down'));

        if ((string) $item === ($items[0] ?? null)) {
            $up?->disabled();
        }

        if ((string) $item === ($items[count($items) - 1] ?? null)) {
            $down?->disabled();
        }

        $others = array_filter(
            $rows->getExtraItemActions(),
            static fn (Action $action): bool => ! $action instanceof self,
        );

        return array_values(array_filter([
            $up,
            $down,
            ...array_map(static fn (Action $action): Action => $action(['item' => $item]), array_values($others)),
            $own($rows->getCloneActionName())?->label(__('capell-layout-builder::button.duplicate')),
            $own($rows->getDeleteActionName())?->label(__('capell-layout-builder::button.remove')),
        ], static fn (?Action $action): bool => $action?->isVisible() === true));
    }

    /** The name of the row, so that a screen reader can tell one menu from the next. */
    public function getRowName(): string
    {
        $rows = $this->getSchemaComponent();
        $item = $this->getArguments()['item'] ?? null;

        if (! $rows instanceof Repeater || ! is_string($item) && ! is_int($item) || ! $rows->hasItemLabels()) {
            return '';
        }

        $name = $rows->getItemLabel((string) $item, 0);

        return trim($name instanceof Htmlable ? strip_tags($name->toHtml()) : (string) $name);
    }
}
