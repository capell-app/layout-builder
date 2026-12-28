<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\PublicPageText\LayoutHidesPublicPageText;
use Capell\LayoutBuilder\Support\PublicPageText\PageTextWidgetKeys;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Tells every package that keeps a copy of page text that some of it may now be shown or hidden,
 * because of what happened to these widgets.
 *
 * The event names each layout as `layout-{id}`, for a copy kept by page, and each site as `site-{id}`,
 * for one that lists pages. A widget that changes no page's text announces nothing.
 *
 * @method static list<string> run(list<string> $widgetKeys, bool $componentChanged = false)
 */
final class AnnouncePageTextChangeAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly LayoutHidesPublicPageText $rule) {}

    /**
     * @param  list<string>  $widgetKeys
     * @param  bool  $componentChanged  Whether the widgets may print something else than before, which only their old component could tell.
     * @return list<string> the site keys of every layout that places the widgets
     */
    public function handle(array $widgetKeys, bool $componentChanged = false): array
    {
        $layouts = $this->layoutsPlacing($widgetKeys);

        if ($layouts === []) {
            return [];
        }

        $widgets = resolve(PageTextWidgetKeys::class);
        $widgets->forget();
        $changed = array_values(array_filter($layouts, fn (Layout $layout): bool => $componentChanged || array_any(
            $widgetKeys,
            fn (string $key): bool => $this->rule->hidesTextIn($layout->getAttribute('containers'), $widgets->assuming($key, renders: true))
                !== $this->rule->hidesTextIn($layout->getAttribute('containers'), $widgets->assuming($key, renders: false)),
        )));

        if ($changed !== []) {
            event(new FrontendSurrogateKeysInvalidated([
                ...array_map(static fn (Layout $layout): string => 'layout-' . $layout->id, $changed),
                ...$this->siteKeys($changed),
            ]));
        }

        return $this->siteKeys($layouts);
    }

    /**
     * @param  list<string>  $widgetKeys
     * @return list<Layout>
     */
    private function layoutsPlacing(array $widgetKeys): array
    {
        if ($widgetKeys === []) {
            return [];
        }

        return array_values(Layout::query()
            ->select(['id', 'site_id', 'containers'])
            ->lazyById(100)
            ->filter(static function (Layout $layout) use ($widgetKeys): bool {
                $containers = $layout->getAttribute('containers');

                return array_any(is_array($containers) ? $containers : [], static fn (mixed $container): bool => is_array($container) && array_any(
                    LayoutWidgetData::normalizeMany($container['widgets'] ?? []),
                    static fn (array $widget): bool => in_array(LayoutWidgetData::key($widget), $widgetKeys, true),
                ));
            })
            ->all());
    }

    /**
     * A layout without a site is shared by all of them.
     *
     * @param  list<Layout>  $layouts
     * @return list<string>
     */
    private function siteKeys(array $layouts): array
    {
        $siteIds = array_map(static fn (Layout $layout): ?int => $layout->site_id, $layouts);
        $siteIds = in_array(null, $siteIds, true) ? Site::query()->pluck('id')->all() : $siteIds;

        return array_values(array_unique(array_map(static fn (mixed $id): string => 'site-' . (is_scalar($id) ? $id : ''), $siteIds)));
    }
}
