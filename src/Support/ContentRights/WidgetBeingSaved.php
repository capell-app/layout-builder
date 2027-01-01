<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentRights;

use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Closure;

/**
 * The widget whose content somebody saves in the page's draft, by the right to edit content alone. Core asks whether they
 * may change the widget before it takes a picture for it, and this says yes for that widget while the save runs.
 */
final class WidgetBeingSaved
{
    private ?int $widgetId = null;

    public function __construct(private readonly EditorDraftWorld $world) {}

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $save
     * @return TResult
     */
    public function during(Widget $widget, Closure $save): mixed
    {
        $before = $this->widgetId;
        $this->widgetId = $widget->id;

        try {
            return $save();
        } finally {
            $this->widgetId = $before;
        }
    }

    public function is(mixed $widget): bool
    {
        return $this->widgetId !== null && $this->world->isOpen() && $widget instanceof Widget && $widget->id === $this->widgetId;
    }
}
