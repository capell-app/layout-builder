<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Admin;

use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Support\Str;

/**
 * Which stored widgets say or show something of their own, read once for each request.
 *
 * A menu, a trail, a footer or a list of other pages can stand on any page, also on one that is
 * nothing but text, so it says nothing about where that page's words are.
 */
final class SectionWidgetKeys
{
    /** The last part of a component's name, which themes and packages share: `capell.widget.foundation.footer`. */
    private const array NOT_A_SECTION = [
        'archives', 'breadcrumbs', 'children', 'footer', 'latest', 'navigation', 'siblings', 'slot', 'tabs', 'tags',
    ];

    /** @var array<string, bool>|null */
    private ?array $sections = null;

    /**
     * The first of these that is set, in the order in which Widget::getMetaComponent() looks for it. MySQL gives the
     * word "null" for a setting that is stored as null, which names no component.
     *
     * @param  list<mixed>  $candidates
     */
    public static function componentOf(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate !== 'null') {
                return is_string($candidate) ? $candidate : '';
            }
        }

        return '';
    }

    public function isSection(string $widgetKey): bool
    {
        return ($this->sections ??= $this->read())[$widgetKey] ?? false;
    }

    /** @return array<string, bool> */
    private function read(): array
    {
        $widgets = (new Widget)->getTable();
        $types = (new Blueprint)->getTable();
        $sections = [];

        Widget::query()
            ->leftJoin($types, $types . '.id', '=', $widgets . '.blueprint_id')
            ->toBase()
            ->get([
                $widgets . '.key as widget_key',
                $widgets . '.component as own',
                $widgets . '.meta->component as own_setting',
                $types . '.component as type',
                $types . '.meta->component as type_setting',
            ])
            ->each(static function (object $widget) use (&$sections): void {
                $component = self::componentOf([$widget->own, $widget->own_setting, $widget->type, $widget->type_setting]);

                $sections[(string) $widget->widget_key] = $component !== ''
                    && ! in_array(Str::afterLast($component, '.'), self::NOT_A_SECTION, true);
            });

        return $sections;
    }
}
