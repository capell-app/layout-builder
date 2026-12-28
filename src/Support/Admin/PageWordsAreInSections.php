<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Admin;

use Capell\Admin\Support\Pages\TextBoxWords;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Support\LayoutAreas\LayoutAreaRegistry;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\PublicPageText\PageTextWidgetKeys;
use Illuminate\Database\Eloquent\Model;

/**
 * Whether a page is built from sections: visitors see a section in its main area, and the page
 * has no text of its own beside it, or none that a visitor sees. An article under a banner has
 * its words in the page, so it is not. A home page with a section is, whatever else it holds: its
 * first words are in the section at its top.
 *
 * It reads the page's layout, blueprint and translations, which a list loads for all its rows, and
 * the widgets once for the request.
 */
final readonly class PageWordsAreInSections
{
    public function __construct(
        private LayoutAreaRegistry $areas,
        private PageTextWidgetKeys $pageText,
        private SectionWidgetKeys $sections,
    ) {}

    public function check(Page $page): bool
    {
        [$hasSection, $printsPageText] = $this->mainArea($page);

        if (! $hasSection) {
            return false;
        }

        return ! $printsPageText || $page->blueprint?->key === 'home' || ! $this->hasTextOfItsOwn($page);
    }

    /** @return array{bool, bool} whether visitors see a section in the main area, and the page's own text anywhere */
    private function mainArea(Page $page): array
    {
        $hasSection = false;
        $printsPageText = false;

        foreach (LayoutContainerVisibility::visible($page->layout?->getAttribute('containers')) as $container) {
            if (! is_array($container)) {
                continue;
            }

            /** @var array<string, mixed> $container */
            $isMain = $this->areas->containerArea($container) === LayoutAreaRegistry::MAIN;

            foreach (LayoutWidgetData::fromContainer($container) as $widget) {
                $key = (string) LayoutWidgetData::key($widget);

                if (! $this->pageText->renders($key)) {
                    continue;
                }

                if ($this->pageText->printsPageText($key, $widget)) {
                    $printsPageText = true;
                } elseif ($isMain && $this->sections->isSection($key)) {
                    $hasSection = true;
                }
            }
        }

        return [$hasSection, $printsPageText];
    }

    private function hasTextOfItsOwn(Page $page): bool
    {
        return $page->translations->contains(
            static fn (Model $translation): bool => TextBoxWords::areIn($translation->getAttribute('content'))
                || TextBoxWords::areIn(data_get($translation->getAttribute('meta'), 'hero')),
        );
    }
}
