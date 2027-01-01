<?php

declare(strict_types=1);

namespace Capell\ContentSections\Support;

use Capell\ContentSections\Actions\PreparePublicSectionMetaAction;
use Capell\ContentSections\Actions\ResolveSectionComponentAction;
use Capell\ContentSections\Actions\ResolveSectionMediaAction;
use Capell\ContentSections\Actions\SanitizeSectionHtmlAction;
use Capell\ContentSections\Data\SectionMediaData;
use Capell\ContentSections\Data\SectionPublicRenderData;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Security\PublicHtmlSanitizer;
use Capell\Frontend\Support\SafeHtml;
use Capell\LayoutBuilder\Actions\LayoutWidgets\SectionNotTranslatedHintAction;
use Capell\LayoutBuilder\Actions\LayoutWidgets\WidgetShowsNothingAction;
use Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadContributor;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Canvas\PageBeingEdited;
use Capell\LayoutBuilder\Support\FullPageAddress;
use Capell\LayoutBuilder\Support\OwnSectionWidgetRegistry;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use Illuminate\View\ComponentAttributeBag;
use WeakMap;

final class SectionPublicLayoutWidgetPayloadContributor implements PublicLayoutWidgetPayloadContributor
{
    /**
     * @var WeakMap<Widget, array<int|string, Collection<int, array<string, mixed>>>>
     */
    private WeakMap $sectionDataByWidgetObject;

    /**
     * What is drawn around the words of a block with a picture, by the mark that stands in its place while the words are
     * cleaned. A mark is made anew each time, so nothing an editor types can pass for one.
     *
     * @var array<string, string>
     */
    private array $blockFrames = [];

    public function __construct(private readonly OwnSectionWidgetRegistry $ownSections)
    {
        $this->sectionDataByWidgetObject = new WeakMap;
    }

    public function priority(): int
    {
        return 10;
    }

    /**
     * @return array<string, mixed>
     */
    public function data(Widget $widget, Page $page, Language $language, string $containerKey, int $occurrence): array
    {
        $sections = $this->sectionDataForWidget($widget, $language)
            ->values()
            ->all();

        if ($sections === []) {
            return [];
        }

        return ['sections' => $sections];
    }

    public function html(Widget $widget, Page $page, Language $language, string $containerKey, int $occurrence): ?string
    {
        $html = $this->sectionDataForWidget($widget, $language)
            ->map(fn (array $section): string => is_string($section['html'] ?? null) ? $section['html'] : '')
            ->filter(fn (string $html): bool => trim($html) !== '')
            ->implode("\n");

        return $html === '' ? null : $html;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function sectionDataForWidget(Widget $widget, Language $language): Collection
    {
        $languageKey = $language->getKey();
        $languageKey = is_int($languageKey) || is_string($languageKey) ? $languageKey : 0;

        $cached = $this->sectionDataByWidgetObject[$widget] ?? [];

        if (isset($cached[$languageKey])) {
            return $cached[$languageKey];
        }

        /** @var Collection<int, array<string, mixed>> $sections */
        $sections = $this->sectionAssets($widget)
            ->map(fn (WidgetAsset $widgetAsset): array => $this->sectionData($widgetAsset, $language))
            // Nothing to show in this language.
            ->reject(static fn (array $section): bool => blank($section['html'] ?? null))
            ->values();
        $cached[$languageKey] = $sections;
        $this->sectionDataByWidgetObject[$widget] = $cached;

        return $cached[$languageKey];
    }

    /**
     * @return Collection<int, WidgetAsset>
     */
    private function sectionAssets(Widget $widget): Collection
    {
        if (! $widget->relationLoaded('assets') || $this->ownSections->draws($widget)) {
            return collect();
        }

        $assets = $widget->getRelation('assets');

        if (! $assets instanceof EloquentCollection && ! $assets instanceof Collection) {
            return collect();
        }

        $visibleAssets = [];

        foreach ($assets as $widgetAsset) {
            if (! $widgetAsset instanceof WidgetAsset) {
                continue;
            }

            $section = $this->loadedSection($widgetAsset);

            if ($section instanceof Section
                && ! $section->isPending()
                && ! $section->isExpired()) {
                $visibleAssets[] = $widgetAsset;
            }
        }

        return collect($visibleAssets);
    }

    /**
     * @return array<string, mixed>
     */
    private function sectionData(WidgetAsset $widgetAsset, Language $language): array
    {
        /** @var Section $section */
        $section = $this->loadedSection($widgetAsset);
        if (! $section instanceof Section) {
            return [];
        }

        $translation = $this->translationFor($section);
        $component = $this->componentFor($section);
        $meta = $this->metaFor($section, $widgetAsset, $language);

        // The name of a section is for the people who edit the site. A visitor never reads it.
        $title = $translation?->label;
        $html = $this->framed($this->renderSection($widgetAsset, [
            'component' => $component,
            'meta' => $meta,
            'summary' => $this->summaryFor($translation, $language),
            'title' => $title,
            'linkText' => $translation?->link_text,
            'url' => $this->linkedPageUrl($section),
        ]));

        if (! $translation instanceof Translation) {
            $html = (WidgetShowsNothingAction::run($html) ? '' : $html) . (PageBeingEdited::isDrawn() ? SectionNotTranslatedHintAction::run($section, $language) : '');
        }

        $data = new SectionPublicRenderData(
            key: $this->blueprintKey($section),
            title: $title,
            summary: $this->summaryFor($translation, $language),
            meta: $meta,
            linkText: $translation?->link_text,
            url: $this->linkedPageUrl($section),
            html: $html,
        );

        $drawn = $data->toArray();

        foreach (['summary', 'html'] as $part) {
            if (is_string($drawn[$part] ?? null)) {
                $drawn[$part] = strtr($drawn[$part], $this->blockFrames);
            }
        }

        $this->blockFrames = [];

        return $drawn;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderSection(WidgetAsset $widgetAsset, array $data): string
    {
        /** @var Section $section */
        $section = $this->loadedSection($widgetAsset);
        if (! $section instanceof Section) {
            return '';
        }

        $viewData = [
            'asset' => $section,
            'meta' => $data['meta'],
            'summary' => SafeHtml::sanitize(
                (string) ($data['summary'] ?? ''),
                static fn (string $html): string => resolve(PublicHtmlSanitizer::class)->sanitize($html),
            ),
            'title' => $data['title'],
            'linkText' => $data['linkText'],
            'url' => $data['url'],
            'attributes' => new ComponentAttributeBag,
        ];

        $viewName = $this->componentViewName((string) $data['component']);

        if ($viewName !== null && view()->exists($viewName)) {
            return view($viewName, $viewData)->render();
        }

        return Blade::render(
            '<x-dynamic-component :component="$component" :asset="$asset" :meta="$meta" :summary="$summary" :title="$title" :link-text="$linkText" :url="$url" />',
            ['component' => $data['component'], ...$viewData],
        );
    }

    private function componentViewName(string $component): ?string
    {
        if (Str::startsWith($component, 'capell-block-library::blocks.catalog.')) {
            return $component;
        }

        if (! Str::startsWith($component, 'capell-content-sections::section.widgets.')) {
            return null;
        }

        return Str::replaceFirst(
            'capell-content-sections::section.widgets.',
            'capell-content-sections::components.section.widgets.',
            $component,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function metaFor(Section $section, WidgetAsset $widgetAsset, Language $language): array
    {
        $meta = array_replace_recursive(
            is_array($section->meta) ? $section->meta : [],
            is_array($widgetAsset->meta) ? $widgetAsset->meta : [],
        );

        return PreparePublicSectionMetaAction::run($section, $meta, $language);
    }

    private function componentFor(Section $section): string
    {
        $blueprint = $section->relationLoaded('blueprint') ? $section->getRelation('blueprint') : null;
        $configurator = $blueprint instanceof Blueprint ? ($blueprint->admin['configurator'] ?? null) : null;

        return ResolveSectionComponentAction::run(
            configurator: is_string($configurator) ? $configurator : null,
            fallbackComponent: 'capell-block-library::blocks.catalog.content',
        );
    }

    private function blueprintKey(Section $section): string
    {
        $blueprint = $section->relationLoaded('blueprint') ? $section->getRelation('blueprint') : null;

        return $blueprint instanceof Blueprint && is_string($blueprint->key)
            ? $blueprint->key
            : 'section';
    }

    private function linkedPageUrl(Section $section): ?string
    {
        if (! $section->relationLoaded('linkedPage')) {
            return null;
        }

        $linkedPage = $section->getRelation('linkedPage');

        if (! $linkedPage instanceof Page || ! $linkedPage->relationLoaded('pageUrl')) {
            return null;
        }

        return FullPageAddress::of($linkedPage->pageUrl);
    }

    private function translationFor(Section $section): ?Translation
    {
        if (! $section->relationLoaded('translation')) {
            return null;
        }

        $translation = $section->getRelationValue('translation');

        return $translation instanceof Translation ? $translation : null;
    }

    /** Keeps a section clear of the window's edge and of its neighbours. */
    private function framed(string $html): string
    {
        return trim($html) === '' ? '' : '<div class="capell-sections">' . $html . '</div>';
    }

    private function blocksHtml(Translation $translation, Language $language): string
    {
        $html = '';
        $blocks = is_array($translation->content) ? $translation->content : [];

        foreach ($blocks as $block) {
            $content = is_array($block) ? data_get($block, 'data.content', data_get($block, 'content')) : null;

            if (is_array($content)) {
                $content = RichContentRenderer::make(collect($content)->mapWithKeys(static fn (mixed $value, int|string $key): array => [(string) $key => $value])->all())->toUnsafeHtml();
            }

            $content = is_string($content) && trim($content) !== '' ? $content : '';
            $settings = data_get($block, 'data');
            $pictures = data_get($block, 'type') === 'content' && is_array($settings)
                ? ResolveSectionMediaAction::make()->contentBlock($translation, $settings, $language)
                : [];

            if ($pictures !== []) {
                $html .= $this->pictured($content, $pictures, $settings);
            } elseif ($content !== '') {
                $html .= '<div>' . $content . '</div>';
            }
        }

        return $html;
    }

    /**
     * The words between two marks. Top and bottom say where the picture stands whatever the position says.
     *
     * @param  list<SectionMediaData>  $pictures
     * @param  array<array-key, mixed>  $settings
     */
    private function pictured(string $words, array $pictures, array $settings): string
    {
        $alignment = $settings['mediaAlign'] ?? null;
        [$before, $after] = explode('<!--words-->', view('capell-content-sections::section.content-block', [
            'pictures' => $pictures,
            'alignment' => $alignment,
            'after' => $alignment === 'bottom' || ($alignment !== 'top' && ($settings['mediaOrdering'] ?? null) === 'after'),
        ])->render(), 2);

        $mark = 'capell-block-mark-' . bin2hex(random_bytes(8));
        $opening = '<p>' . $mark . '-from</p>';
        $closing = '<p>' . $mark . '-to</p>';
        $this->blockFrames[$opening] = $before;
        $this->blockFrames[$closing] = $after;

        return $opening . $words . $closing;
    }

    private function loadedSection(WidgetAsset $widgetAsset): ?Section
    {
        if (! $widgetAsset->relationLoaded('asset')) {
            return null;
        }

        $asset = $widgetAsset->getRelation('asset');

        return $asset instanceof Section ? $asset : null;
    }

    private function summaryFor(?Translation $translation, Language $language): ?string
    {
        if (! $translation instanceof Translation) {
            return null;
        }

        if (is_string($translation->content) && $translation->content !== '') {
            return SanitizeSectionHtmlAction::run($translation->content);
        }

        // Content blocks are drawn one after another; reduced to a summary their words would run together.
        if (is_array($translation->content)) {
            $blocks = SanitizeSectionHtmlAction::run($this->blocksHtml($translation, $language));

            return is_string($blocks) ? $blocks : null;
        }

        if (is_string($translation->summary)) {
            return SanitizeSectionHtmlAction::run($translation->summary);
        }

        return $translation->summary;
    }
}
