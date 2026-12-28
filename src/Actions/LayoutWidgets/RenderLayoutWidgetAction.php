<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\LayoutWidgets;

use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\ContentBlocks\ContentBlockFaults;
use Illuminate\Contracts\View\Factory;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Draws one widget of a layout, so that a widget that fails does not take its page down.
 *
 * @method static string run(Widget $widget, Factory $views, array<string, mixed> $data)
 */
final class RenderLayoutWidgetAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly ContentBlockFaults $faults) {}

    /** @param array<string, mixed> $data */
    public function handle(Widget $widget, Factory $views, array $data): string
    {
        return $this->faults->shield(
            static fn (): string => $views->make('capell-layout-builder::components.layout.widget', $data)->render(),
            fn (Throwable $fault): string => $this->faults->areLoud() ? throw $fault : $this->faults->leaveOut($widget->key, $fault, $widget->name),
        );
    }
}
