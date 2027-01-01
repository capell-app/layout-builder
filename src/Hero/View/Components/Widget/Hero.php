<?php

declare(strict_types=1);

namespace Capell\Hero\View\Components\Widget;

use Capell\Core\Actions\Presentation\ResolvePresentationSettingsAction;
use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Enums\PresentationDeviceVisibility;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Content\PageHeading;
use Capell\Frontend\Actions\GetPageVariablesAction;
use Capell\Frontend\Actions\RenderHtmlContentAction;
use Capell\Frontend\Facades\Frontend;
use Capell\Hero\Actions\ResolveHeroBackgroundDataAction;
use Capell\Hero\Actions\ResolveHeroMediaDataAction;
use Capell\Hero\Data\HeroAssetSlideData;
use Capell\Hero\Data\HeroBackgroundData;
use Capell\Hero\Data\HeroMediaData;
use Capell\Hero\Data\HeroWidgetRenderData;
use Capell\LayoutBuilder\Actions\GetWidgetContainerWidthAction;
use Capell\LayoutBuilder\Actions\HeroWidgetHasPrimaryHeadingAction;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\LayoutAreas\LayoutAreaRegistry;
use Capell\LayoutBuilder\Support\Widgets\EmptyWidgetRules;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Override;

class Hero extends AbstractWidget
{
    public ?int $containerIndex = null;

    public ?HeroWidgetRenderData $hero = null;

    public bool $saysPageHeading = false;

    protected static string $defaultView = 'capell-hero::components.widget.hero';

    /**
     * @param  array<array-key, mixed>  $morphRelations
     */
    public static function loadWidgetAssets(array &$morphRelations, ?Language $language = null): void
    {
        $morphRelations[Page::class]['related'] = fn (BuilderContract $query): BuilderContract => $query->with(Page::getMorphRelations($language))
            ->withWhereHas('translation', fn (BuilderContract $query): BuilderContract => $query->with('language'));

        foreach (array_keys($morphRelations) as $assetModel) {
            if ($assetModel === Page::class) {
                continue;
            }

            if (! is_a($assetModel, Model::class, true)) {
                continue;
            }

            if (! method_exists($assetModel, 'getMorphRelations')) {
                continue;
            }

            $morphRelations[$assetModel]['related'] = fn (BuilderContract $query): BuilderContract => $query
                ->with($assetModel::getMorphRelations($language))
                ->withWhereHas('translation', fn (BuilderContract $query): BuilderContract => $query->with('language'));
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    #[Override]
    public function render(array $data = []): View|string|Closure
    {
        $data['hero'] = $this->hero;
        $data['saysPageHeading'] = $this->saysPageHeading;
        $data['containerKey'] = $this->containerKey;
        $data['widgetIndex'] = $this->widgetIndex;
        $data['loop'] = $this->loop;

        return parent::render($data);
    }

    protected function mountWidget(): void
    {
        $page = Frontend::page();
        $site = Frontend::site();
        $theme = Frontend::theme();
        $resolvedPage = $page instanceof Page ? $page : null;
        $resolvedSite = $site instanceof Site ? $site : null;
        $resolvedTheme = $theme instanceof Theme ? $theme : null;
        $paginationResults = $this->widgetData['results'] ?? Frontend::getFrontendData('pagination_results');

        $this->hero = $this->resolveRenderData($resolvedPage, $resolvedSite, $resolvedTheme, $paginationResults);

        if (! $this->hero->shouldRender) {
            $this->skipRender = true;

            return;
        }

        if ($this->hero->hasPaginationSummary) {
            Frontend::setFrontendData('has_pagination_summary', true);
        }

        if (! $resolvedPage instanceof Page) {
            return;
        }

        HeroWidgetHasPrimaryHeadingAction::run($this->widget, $resolvedPage);

        // The view tells Page content, once it has drawn the heading, so the page does not say it twice.
        $this->saysPageHeading = $this->showsPageHeading($this->hero, $resolvedPage, $resolvedSite);
    }

    /**
     * Whether every visitor reads the page's own heading in this hero: the hero heading typed on the page, or the
     * page's title. Other words, such as those of the widget itself, do not take the place of the page's heading.
     */
    private function showsPageHeading(HeroWidgetRenderData $hero, Page $page, ?Site $site): bool
    {
        $firstSlide = $hero->slides->first();
        $shown = match (true) {
            $firstSlide instanceof HeroAssetSlideData => $firstSlide->title,
            filled($hero->pageHeroTitle) || filled($hero->pageHeroContentHtml) || $hero->paginationResults instanceof LengthAwarePaginator => $hero->pageHeroTitle ?: $hero->widgetFallbackTitle,
            default => null,
        };

        if (blank($shown) || ! $this->isInPlainSight() || ! $this->isOnEveryDevice()) {
            return false;
        }

        $translation = $this->loadedRelation($page, 'translation');
        $heading = $this->translatedString(
            data_get($translation, 'meta.hero_title') ?: data_get($translation, 'title'),
            $this->pageVariables($page, $site),
        );

        return $heading !== null && Str::squish($shown) === Str::squish($heading);
    }

    /** A hero in an area that some screens do not get, or beside the page itself, leaves the heading to the page content. */
    private function isInPlainSight(): bool
    {
        $area = data_get($this->container, 'meta.area');

        return blank(data_get($this->container, 'meta.hidden_on')) && (blank($area) || $area === LayoutAreaRegistry::MAIN);
    }

    /** A hero that phones do not get leaves the heading to the page content. */
    private function isOnEveryDevice(): bool
    {
        $blueprint = $this->loadedRelation($this->widget, 'blueprint');
        $own = data_get($this->widgetData, 'meta.presentation');
        $defaults = $blueprint instanceof Blueprint ? data_get($blueprint->meta, 'presentation') : null;

        return ResolvePresentationSettingsAction::run(
            instanceSettings: is_array($own) ? $own : [],
            typeDefaults: is_array($defaults) ? $defaults : [],
        )->deviceVisibility === PresentationDeviceVisibility::All;
    }

    private function resolveRenderData(
        ?Page $page,
        ?Site $site,
        ?Theme $theme,
        mixed $paginationResults,
    ): HeroWidgetRenderData {
        $pageVariables = $this->pageVariables($page, $site);
        $pageTranslation = $this->loadedRelation($page, 'translation');
        $widgetTranslation = $this->loadedRelation($this->widget, 'translation');
        $rawPageHero = data_get($pageTranslation, 'meta.hero');
        $rawPageHeroTitle = data_get($pageTranslation, 'meta.hero_title');
        $backgroundColor = $this->stringMeta('background_color');
        $color = $this->stringMeta('color', $this->themeStringMeta($theme, 'color', 'dark') ?? 'dark') ?? 'dark';
        $contentAlign = $this->stringMeta('content_align', 'center');
        $contentWidth = $this->stringMeta('content_width', 'balanced');
        $heroBackgroundResolver = resolve(ResolveHeroBackgroundDataAction::class);
        $heroMediaResolver = resolve(ResolveHeroMediaDataAction::class);
        $baseHeroBackground = $heroBackgroundResolver->base($theme, $this->widget);
        $baseHeroMedia = $heroMediaResolver->base($theme, $this->widget);
        $slides = $this->slides($page, $site, $theme, $color, $baseHeroBackground, $baseHeroMedia);
        $pageHeroContentHtml = is_string($rawPageHero) && $rawPageHero !== ''
            ? RenderHtmlContentAction::run($this->replacePlaceholders($rawPageHero, $pageVariables), array_filter(['page' => $page, 'site' => $site]))
            : null;
        $pageHeroTitle = is_string($rawPageHeroTitle) && $rawPageHeroTitle !== ''
            ? $this->replacePlaceholders($rawPageHeroTitle, $pageVariables)
            : null;
        $widgetFallbackTitle = $this->translatedString(data_get($widgetTranslation, 'title'), $pageVariables);
        // With slides the hero shows the slides; without them the widget's own words and picture are the hero.
        $hasOwnContent = false;

        if ($slides->isEmpty()) {
            $rules = resolve(EmptyWidgetRules::class);

            // The name a widget was installed with is not a heading somebody typed.
            if (in_array($widgetFallbackTitle, $rules->installedTexts(), true)) {
                $widgetFallbackTitle = null;
            }

            $ownContent = data_get($widgetTranslation, 'content');
            $ownContent = is_string($ownContent) && ! $rules->isFiller($ownContent) ? $ownContent : '';
            $hasOwnContent = filled($widgetFallbackTitle)
                || filled($ownContent)
                || $this->loadedRelation($this->widget, 'image') instanceof MediaContract;

            // The page's own hero text stands before the widget's.
            if ($pageHeroContentHtml === null && filled($ownContent)) {
                $pageHeroContentHtml = RenderHtmlContentAction::run($this->replacePlaceholders($ownContent, $pageVariables), array_filter(['page' => $page, 'site' => $site]));
            }
        }

        $resolvedPaginationResults = $paginationResults instanceof LengthAwarePaginator ? $paginationResults : null;
        $hasPaginationSummary = $resolvedPaginationResults instanceof LengthAwarePaginator && $resolvedPaginationResults->hasPages();
        $hasFallbackSlide = $hasOwnContent || filled($pageHeroTitle) || filled($pageHeroContentHtml) || $resolvedPaginationResults instanceof LengthAwarePaginator;
        $shouldRender = $slides->isNotEmpty()
            || $hasFallbackSlide
            || ! config('capell-layout-builder.widget.skip_render_empty', true);

        return new HeroWidgetRenderData(
            backgroundColor: $backgroundColor,
            color: $color,
            carousel: $this->carousel(),
            containerClass: GetWidgetContainerWidthAction::run($this->widget)->getContainerClass(),
            contentAlignmentClass: match ($contentAlign) {
                'left', 'start' => 'items-start text-left',
                default => 'items-center text-center',
            },
            contentWidthClass: match ($contentWidth) {
                'compact' => 'max-w-[42rem]',
                'wide' => 'max-w-[72rem]',
                default => 'max-w-[min(62rem,100%)]',
            },
            height: match ($this->stringMeta('height')) {
                // A title and a line over a drawn background need less room than a picture, a video or slides.
                'small' => $slides->isEmpty() && ! $baseHeroMedia->enabled && ! $this->loadedRelation($this->widget, 'image') instanceof MediaContract ? '13em' : '24em',
                'medium' => '36em',
                'large' => '60vh',
                'full' => 'full',
                default => null,
            },
            mediaPosition: $this->stringMeta('media_position', 'right') ?? 'right',
            mediaSize: $this->stringMeta('media_size', 'default') ?? 'default',
            pageBackgroundImage: $this->loadedRelation($this->widget, 'image') instanceof MediaContract ? $this->loadedRelation($this->widget, 'image') : null,
            pageBackgroundColor: $this->stringMeta('background_color', $this->themeStringMeta($theme, 'background_color')),
            pageBackgroundSize: $this->stringMeta('background_size', 'cover') ?? 'cover',
            pageBackgroundPosition: $this->stringMeta('background_position', 'center') ?? 'center',
            pageBackgroundAttachment: $this->stringMeta('background_attachment', 'scroll') ?? 'scroll',
            pageBackgroundRepeat: $this->stringMeta('background_repeat', 'no-repeat') ?? 'no-repeat',
            pageHeroBackground: $hasFallbackSlide ? $baseHeroBackground : null,
            pageHeroMedia: $hasFallbackSlide ? $baseHeroMedia : null,
            pageHeroContentHtml: $pageHeroContentHtml,
            pageHeroTitle: $pageHeroTitle,
            widgetFallbackTitle: $widgetFallbackTitle,
            paginationResults: $resolvedPaginationResults,
            hasPaginationSummary: $hasPaginationSummary,
            slideClass: $this->slideClass($theme),
            slides: $slides,
            total: $slides->count(),
            shouldRender: $shouldRender,
            pageHeroHeading: $pageHeroTitle === null ? null : PageHeading::show(PageHeading::ofHero($pageTranslation), $pageHeroTitle, $pageVariables),
            hasFallbackSlide: $hasFallbackSlide,
        );
    }

    /**
     * @return array<string, string>
     */
    private function pageVariables(?Page $page, ?Site $site): array
    {
        return new Collection(GetPageVariablesAction::run($page, $site))
            ->filter(static fn (mixed $value): bool => is_scalar($value) || $value === null)
            ->map(static fn (mixed $value): string => (string) $value)
            ->all();
    }

    /**
     * @return Collection<int, HeroAssetSlideData>
     */
    private function slides(
        ?Page $page,
        ?Site $site,
        ?Theme $theme,
        string $color,
        HeroBackgroundData $baseHeroBackground,
        HeroMediaData $baseHeroMedia,
    ): Collection {
        $assets = $this->loadedRelation($this->widget, 'assets');

        if (! $assets instanceof Collection) {
            return collect();
        }

        $heroBackgroundResolver = resolve(ResolveHeroBackgroundDataAction::class);
        $heroMediaResolver = resolve(ResolveHeroMediaDataAction::class);

        return $assets
            ->filter(fn (mixed $widgetAsset): bool => $widgetAsset instanceof WidgetAsset)
            ->map(function (WidgetAsset $widgetAsset) use (
                $baseHeroBackground,
                $baseHeroMedia,
                $heroBackgroundResolver,
                $heroMediaResolver,
                $page,
                $site,
                $theme,
                $color,
            ): HeroAssetSlideData {
                $slide = HeroAssetSlideData::fromWidgetAsset($widgetAsset, $this->widget, $color, $page, $site);

                return $slide->withResolvedLayers(
                    heroBackground: $heroBackgroundResolver->forAsset($baseHeroBackground, $widgetAsset),
                    heroMedia: $heroMediaResolver->forAsset($baseHeroMedia, $widgetAsset),
                    backgroundAttachment: $this->stringMeta('background_attachment', 'scroll'),
                    backgroundColor: $this->stringMeta('background_color', $this->themeStringMeta($theme, 'background_color')),
                    backgroundPosition: $this->stringMeta('background_position', 'center'),
                    backgroundRepeat: $this->stringMeta('background_repeat', 'no-repeat'),
                    backgroundSize: $this->stringMeta('background_size', 'cover'),
                );
            })
            ->values();
    }

    /**
     * @return array{
     *     align: string,
     *     arrows: bool,
     *     autoPlay: bool,
     *     autoDelay: int,
     *     buttonClass: string,
     *     disableOnInteraction: bool,
     *     drag: bool,
     *     effect: string,
     *     fade: bool,
     *     loop: bool,
     *     pagination: bool,
     *     pauseOnHover: bool,
     *     rewind: bool,
     *     speed: int,
     *     touch: bool|null,
     *     wheel: bool
     * }
     */
    private function carousel(): array
    {
        $touch = $this->widgetMeta('carousel_touch');

        return [
            'align' => $this->stringMeta('carousel_align', 'center') ?? 'center',
            'arrows' => $this->boolMeta('carousel_arrows', true),
            'autoPlay' => $this->boolMeta('carousel_auto_play', true),
            'autoDelay' => $this->intMeta('carousel_auto_delay', 8000),
            'buttonClass' => 'hover:bg-primary focus:bg-primary pointer-events-auto bg-white/80 shadow-md transition hover:text-white focus:text-white disabled:pointer-events-none disabled:opacity-50',
            'disableOnInteraction' => $this->boolMeta('carousel_disable_on_interaction', true),
            'drag' => $this->boolMeta('carousel_drag', true),
            'effect' => $this->stringMeta('carousel_effect', 'slide') ?? 'slide',
            'fade' => $this->boolMeta('carousel_fade', false),
            'loop' => $this->boolMeta('carousel_loop', true),
            'pagination' => $this->boolMeta('carousel_pagination', true),
            'pauseOnHover' => $this->boolMeta('carousel_pause_on_hover', true),
            'rewind' => $this->boolMeta('carousel_rewind', false),
            'speed' => $this->intMeta('carousel_speed', 300),
            'touch' => is_bool($touch) ? $touch : (is_numeric($touch) ? (bool) $touch : null),
            'wheel' => $this->boolMeta('carousel_wheel', true),
        ];
    }

    private function slideClass(?Theme $theme): string
    {
        if ($this->containerIndex === 0 && $this->themeStringMeta($theme, 'header_position') === 'fixed') {
            return ' pt-20 lg:pt-32';
        }

        return '';
    }

    private function stringMeta(string $key, ?string $fallback = null): ?string
    {
        $value = $this->widgetMeta($key, $fallback);

        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    private function themeStringMeta(?Theme $theme, string $key, ?string $fallback = null): ?string
    {
        $value = $theme?->getMeta($key, $fallback);

        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    private function boolMeta(string $key, bool $fallback): bool
    {
        return filter_var($this->widgetMeta($key, $fallback), FILTER_VALIDATE_BOOL);
    }

    private function intMeta(string $key, int $fallback): int
    {
        $value = $this->widgetMeta($key, $fallback);

        return is_numeric($value) ? (int) $value : $fallback;
    }

    private function widgetMeta(string $key, mixed $fallback = null): mixed
    {
        $meta = $this->widget->meta ?? [];

        if (is_array($meta) && Arr::has($meta, $key)) {
            $value = data_get($meta, $key);

            if (filled($value)) {
                return $value;
            }
        }

        $blueprint = $this->loadedRelation($this->widget, 'blueprint');

        if (! $blueprint instanceof Blueprint) {
            $blueprint = $this->loadedRelation($this->widget, 'type');
        }

        if ($blueprint instanceof Blueprint) {
            $blueprintMeta = $blueprint->meta ?? [];

            if (is_array($blueprintMeta) && Arr::has($blueprintMeta, $key)) {
                $value = data_get($blueprintMeta, $key);

                if (filled($value)) {
                    return $value;
                }
            }
        }

        return $fallback;
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function translatedString(mixed $value, array $variables): ?string
    {
        return is_string($value) && $value !== '' ? $this->replacePlaceholders($value, $variables) : null;
    }

    /**
     * Editor-authored copy is never looked up as a translation key; only the
     * page, site and title placeholders are substituted.
     *
     * @param  array<string, mixed>  $variables
     */
    private function replacePlaceholders(string $value, array $variables): string
    {
        $replacements = [];

        foreach ($variables as $name => $replacement) {
            if (! is_scalar($replacement)) {
                continue;
            }

            $name = (string) $name;
            $replacement = (string) $replacement;
            $replacements[':' . $name] = $replacement;
            $replacements[':' . Str::ucfirst($name)] = Str::ucfirst($replacement);
            $replacements[':' . Str::upper($name)] = Str::upper($replacement);
        }

        uksort($replacements, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return strtr($value, $replacements);
    }

    private function loadedRelation(?Model $model, string $relation): mixed
    {
        if (! $model instanceof Model || ! $model->relationLoaded($relation)) {
            return null;
        }

        return $model->getRelation($relation);
    }
}
