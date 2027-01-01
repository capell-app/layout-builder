<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\LayoutWidgets;

use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Widgets\EmptyWidgetRules;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The widget as it is drawn: without a placeholder text stored in it by an earlier release.
 * A copy is changed, so what is stored stays.
 *
 * @method static Widget run(Widget $widget)
 */
final class WithoutFillerTextAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly EmptyWidgetRules $rules) {}

    public function handle(Widget $widget): Widget
    {
        $translation = $widget->relationLoaded('translation') ? $widget->getRelation('translation') : null;

        if (! $translation instanceof Model) {
            return $widget;
        }

        $content = $translation->getAttribute('content');
        $fillers = array_keys(array_filter([
            'content' => is_string($content) && $this->rules->isFiller($content),
            'title' => $this->rules->isInstalledName($widget->getMetaComponent(), $translation->getAttribute('title')),
        ]));

        if ($fillers === []) {
            return $widget;
        }

        $shown = clone $translation;

        foreach ($fillers as $part) {
            $shown->setAttribute($part, null);
            $shown->syncOriginalAttribute($part);
        }

        return (clone $widget)->setRelation('translation', $shown);
    }
}
