<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Themes;

use Capell\Admin\Contracts\Themes\ThemeChangeNoteProvider;
use Capell\Admin\Data\Themes\ThemeChangeNoteData;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Creator\DemoLayout;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;
use Capell\LayoutBuilder\Support\Widgets\WidgetPlaces;
use Illuminate\Support\Collection;
use Override;

/**
 * Says on the Themes screen what a change of theme does to the pages: which sections will look simpler, because they
 * were made for another theme, and which pages keep a theme because their layout has one of its own.
 */
final readonly class PagesUnderAnotherTheme implements ThemeChangeNoteProvider
{
    private const int LINES = 8;

    public function __construct(
        private ThemeSections $sections,
        private ThemeRegistry $themes,
        private WidgetPickerCopyRegistry $names,
    ) {}

    /**
     * @param  list<int>  $siteIds
     * @return list<ThemeChangeNoteData>
     */
    #[Override]
    public function themeChangeNotes(string $themeKey, array $siteIds): array
    {
        $changing = SiteAccess::current()->query(Site::class)->whereKey($siteIds)->with('theme:id,key')->get(['id', 'theme_id'])
            ->reject(static fn (Site $site): bool => $site->theme?->key === $themeKey)
            ->map(static fn (Site $site): int => $site->id);

        $pages = $this->pagesByLayout($siteIds);
        // A website that has the theme already looks as it will: its sections are not counted as changing.
        $pagesThatChange = $changing->count() === count(array_unique($siteIds)) ? $pages : $this->pagesByLayout(array_values($changing->all()));

        $layouts = Layout::query()
            ->whereKey($pages->keys())
            // Without a change only the layouts with a theme of their own have something to say.
            ->when($changing->isEmpty(), static fn ($query) => $query->whereNotNull('theme_id'))
            ->with('theme:id,key,name')
            ->orderBy('name')
            ->get(['id', 'name', 'site_id', 'theme_id', 'group', 'meta', 'admin', 'containers']);

        $keepsItsTheme = static fn (Layout $layout): bool => $layout->theme !== null
            && ! (in_array($layout->site_id, $changing->all(), true) && DemoLayout::hasThemeOfDemo($layout));

        return array_values(array_filter([
            $changing->isEmpty() ? null : $this->simplerSections(
                $themeKey,
                $layouts->reject($keepsItsTheme)->filter(static fn (Layout $layout): bool => $pagesThatChange->has($layout->id)),
                $pagesThatChange,
            ),
            $this->pagesWithTheirOwnTheme($themeKey, $layouts->filter($keepsItsTheme), $pages),
        ]));
    }

    /**
     * How many pages of these websites use a layout, by the id of the layout.
     *
     * @param  list<int>  $siteIds
     * @return Collection<int, int>
     */
    private function pagesByLayout(array $siteIds): Collection
    {
        if ($siteIds === []) {
            return new Collection;
        }

        /** @var Collection<int, int> $pages */
        $pages = SiteAccess::current()->query(Page::class)
            ->whereIn('site_id', $siteIds)
            ->whereNotNull('layout_id')
            ->toBase()
            ->groupBy('layout_id')
            ->selectRaw('layout_id, count(*) as pages')
            ->pluck('pages', 'layout_id')
            ->map(static fn (mixed $count): int => is_numeric($count) ? (int) $count : 0);

        return $pages;
    }

    /**
     * @param  Collection<int, Layout>  $layouts
     * @param  Collection<int, int>  $pages
     */
    private function simplerSections(string $themeKey, Collection $layouts, Collection $pages): ?ThemeChangeNoteData
    {
        $keys = $layouts->mapWithKeys(static fn (Layout $layout): array => [$layout->id => array_unique(WidgetPlaces::keysIn($layout->containers ?? []))]);
        $names = Widget::query()
            ->whereIn('key', $keys->flatten()->unique()->values())
            ->with('blueprint')
            ->get()
            ->filter(fn (Widget $widget): bool => $this->sections->isFromAnotherTheme($widget->getMetaComponent(), $themeKey))
            ->mapWithKeys(fn (Widget $widget): array => [$widget->key => $this->names->forComponent($widget->getMetaComponent())['name'] ?? $widget->name]);

        $counts = [];

        foreach ($keys as $layoutId => $placed) {
            // A page that shows a section twice is one page.
            foreach ($names->only($placed)->unique() as $name) {
                $counts[$name] = ($counts[$name] ?? 0) + $pages[$layoutId];
            }
        }

        if ($counts === []) {
            return null;
        }

        arsort($counts);
        $theme = $this->themes->has($themeKey) ? $this->themes->definition($themeKey)->name : $themeKey;

        return new ThemeChangeNoteData(
            title: trans_choice('capell-layout-builder::theme_change.simpler', count($counts), ['theme' => $theme]),
            lines: $this->lines(
                array_map(
                    static fn (string $name, int $count): string => trans_choice('capell-layout-builder::theme_change.simpler_section', $count, ['section' => $name]),
                    array_keys($counts),
                    $counts,
                ),
                (string) __('capell-layout-builder::theme_change.simpler_help', ['theme' => $theme]),
            ),
        );
    }

    /**
     * @param  Collection<int, Layout>  $layouts
     * @param  Collection<int, int>  $pages
     */
    private function pagesWithTheirOwnTheme(string $themeKey, Collection $layouts, Collection $pages): ?ThemeChangeNoteData
    {
        $layouts = $layouts->reject(static fn (Layout $layout): bool => $layout->theme?->key === $themeKey);

        if ($layouts->isEmpty()) {
            return null;
        }

        return new ThemeChangeNoteData(
            title: trans_choice('capell-layout-builder::theme_change.kept', $layouts->sum(static fn (Layout $layout): int => $pages->get($layout->id, 0))),
            lines: $this->lines(
                array_values($layouts->map(static fn (Layout $layout): string => trans_choice('capell-layout-builder::theme_change.kept_layout', $pages->get($layout->id, 0), [
                    'layout' => $layout->name,
                    'theme' => $layout->theme?->name,
                ]))->all()),
                (string) __('capell-layout-builder::theme_change.kept_help'),
            ),
            remains: true,
        );
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function lines(array $lines, string $help): array
    {
        $more = count($lines) - self::LINES;

        return [
            ...array_slice($lines, 0, self::LINES),
            ...($more > 0 ? [trans_choice('capell-layout-builder::theme_change.more', $more)] : []),
            $help,
        ];
    }
}
