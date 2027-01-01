<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\LayoutWidgets;

use Capell\ContentSections\Models\Section;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The saved sections of a widget that have nothing to show in the language of the page: no words, and no picture either.
 * A section whose words stand with its place on the page is no such one, as the pages of the demo have it.
 * Only what is loaded is looked at, as a page is drawn without asking the database.
 *
 * @method static list<Section> run(Widget $widget)
 */
final class UntranslatedSectionsAction
{
    use AsFake;
    use AsObject;

    /** The widget without those sections. A copy is changed. */
    public static function leaveOut(Widget $widget): Widget
    {
        return (clone $widget)->setRelation('assets', self::itemsOf($widget)->reject(static fn (mixed $item): bool => self::sectionOf($item) instanceof Section)->values());
    }

    /** @return list<Section> */
    public function handle(Widget $widget): array
    {
        $sections = [];

        foreach (self::itemsOf($widget) as $item) {
            $section = self::sectionOf($item);

            if ($section instanceof Section) {
                $sections[] = $section;
            }
        }

        return $sections;
    }

    /** @return Collection<array-key, mixed> */
    private static function itemsOf(Widget $widget): Collection
    {
        $items = $widget->relationLoaded('assets') ? $widget->getRelation('assets') : null;

        return $items instanceof Collection ? $items : new Collection;
    }

    /** The section of this item, when it has nothing to show. */
    private static function sectionOf(mixed $item): ?Section
    {
        $section = $item instanceof WidgetAsset && $item->relationLoaded('asset') ? $item->getRelation('asset') : null;

        if (! $section instanceof Section || ! $section->relationLoaded('translation') || $section->getRelation('translation') !== null) {
            return null;
        }

        $words = $item->meta['title'] ?? null;

        if (is_string($words) && trim($words) !== '') {
            return null;
        }

        return $section->relationLoaded('media') && $section->media->isNotEmpty() ? null : $section;
    }
}
