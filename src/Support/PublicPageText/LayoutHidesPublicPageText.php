<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\PublicPageText;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\PublicRead\HidesPublicPageText;
use Capell\LayoutBuilder\Enums\ResponsiveVisibilityEnum;
use Capell\LayoutBuilder\Support\LayoutAreas\LayoutAreaRegistry;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * A page's own text is public while a visitor can read it on the page: a visible
 * widget prints it, or the page prints it itself. It does that without main
 * containers, and when nothing in them is hidden and none has anything to show.
 *
 * What a widget showed before, or what the layout was made for, says nothing.
 * A component that prints the text has to be in {@see PageTextWidgetRegistry}.
 */
final readonly class LayoutHidesPublicPageText implements HidesPublicPageText
{
    public function __construct(private LayoutAreaRegistry $areas) {}

    #[Override]
    public function key(): string
    {
        return 'capell-app/layout-builder';
    }

    #[Override]
    public function hidesPublicPageText(array $pages): array
    {
        return array_map($this->hidesTextOf(...), $pages);
    }

    /** The answer for one layout's saved containers. */
    public function hidesTextIn(mixed $stored, PageTextWidgetKeys $widgets): bool
    {
        $containers = is_array($stored) ? array_filter($stored, is_array(...)) : [];
        $main = $this->inMainArea($containers);

        if ($main === []) {
            return false;
        }

        $visible = array_filter(
            LayoutContainerVisibility::visible($containers),
            fn (mixed $container): bool => is_array($container) && ! $this->isHiddenOnEveryScreen($container),
        );

        if ($this->showsPageText($visible, $widgets)) {
            return false;
        }

        $visibleMain = $this->inMainArea($visible);

        if ($visibleMain === []) {
            return true;
        }

        return count($visibleMain) !== count($main)
            || LayoutContainerVisibility::withheld($main) !== []
            || $this->renderAny($visibleMain, $widgets);
    }

    /** @param  Pageable<Model>  $page */
    private function hidesTextOf(Pageable $page): bool
    {
        // Resolved for each call: what was read belongs to one request, this rule to the whole process.
        return $this->hidesTextIn($page->layout?->getAttribute('containers'), resolve(PageTextWidgetKeys::class));
    }

    /**
     * @param  array<array-key, array<array-key, mixed>>  $containers
     * @return array<array-key, array<array-key, mixed>>
     */
    private function inMainArea(array $containers): array
    {
        return array_filter(
            $containers,
            fn (array $container): bool => $this->areas->containerArea($container) === LayoutAreaRegistry::MAIN,
        );
    }

    /**
     * "Hide on" with every kind of screen ticked: the section is in the page, and nobody sees it.
     *
     * @param  array<array-key, mixed>  $container
     */
    private function isHiddenOnEveryScreen(array $container): bool
    {
        $hiddenOn = (array) data_get($container, 'meta.hidden_on', []);

        return array_all(ResponsiveVisibilityEnum::cases(), static fn (ResponsiveVisibilityEnum $screen): bool => in_array($screen->value, $hiddenOn, true));
    }

    /** @param  array<array-key, array<array-key, mixed>>  $containers */
    private function showsPageText(array $containers, PageTextWidgetKeys $widgets): bool
    {
        foreach ($containers as $container) {
            foreach (LayoutWidgetData::fromContainer($container) as $widget) {
                $key = (string) LayoutWidgetData::key($widget);

                if ($widgets->renders($key) && $widgets->printsPageText($key, $widget)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param  array<array-key, array<array-key, mixed>>  $containers */
    private function renderAny(array $containers, PageTextWidgetKeys $widgets): bool
    {
        return array_any(
            $containers,
            static fn (array $container): bool => array_any(
                LayoutWidgetData::fromContainer($container),
                static fn (array $widget): bool => $widgets->renders((string) LayoutWidgetData::key($widget)),
            ),
        );
    }
}
