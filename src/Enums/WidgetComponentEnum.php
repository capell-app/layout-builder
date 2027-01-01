<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Enums;

use Illuminate\Support\Str;

enum WidgetComponentEnum: string
{
    case AssetAccordion = 'capell.widget.asset.accordion';
    case AssetBanner = 'capell.widget.asset.banners';
    case AssetWidget = 'capell.widget.asset.widgets';
    case AssetCarousel = 'capell.widget.asset.carousel';
    case AssetFeatures = 'capell.widget.asset.features';
    case AssetMedia = 'capell.widget.asset.media';
    case AssetTestimonials = 'capell.widget.asset.testimonials';
    case AnnouncementBar = 'capell.widget.announcement-bar';
    case Assets = 'capell.widget.asset';
    case BannerImage = 'capell.widget.banner-image';
    case Default = 'capell.widget.default';
    case Hero = 'capell.widget.hero';
    case Navigation = 'capell.widget.navigation';
    case NavigationTabs = 'capell.widget.navigation.tabs';
    case PageBreadcrumbs = 'capell.widget.page.breadcrumbs';
    case PageChildren = 'capell.widget.page.children';
    case PageContent = 'capell.widget.page.content';
    case PageLatest = 'capell.widget.page.latest';
    case PageSiblings = 'capell.widget.page.siblings';
    case PageSlot = 'capell.widget.slot';
    case Pages = 'capell.widget.asset.pages';
    case Snippet = 'capell.widget.snippet';
    case ApHeroBanner = 'capell.widget.modern.hero-banner';
    case ApCardGrid = 'capell.widget.modern.card-grid';
    case ApFeatureList = 'capell.widget.modern.feature-list';
    case ApCTASection = 'capell.widget.modern.cta-section';
    case ApImageGallery = 'capell.widget.modern.image-gallery';
    case ApTeamMembers = 'capell.widget.modern.team-members';
    case ApPricingTable = 'capell.widget.modern.pricing-table';
    case ApTestimonials = 'capell.widget.modern.testimonials';
    case ApFaqSection = 'capell.widget.modern.faq-section';
    case ApStatsSection = 'capell.widget.modern.stats-section';
    case ApAlternatingContent = 'capell.widget.modern.alternating-content';
    case ApProcessSteps = 'capell.widget.modern.process-steps';
    case KitchenSinkRichText = 'capell.widget.kitchen-sink.rich-text';
    case KitchenSinkStructuredText = 'capell.widget.kitchen-sink.structured-text';
    case KitchenSinkDataDisplay = 'capell.widget.kitchen-sink.data-display';
    case KitchenSinkForms = 'capell.widget.kitchen-sink.forms';
    case KitchenSinkInteractions = 'capell.widget.kitchen-sink.interactions';
    case KitchenSinkEmbeds = 'capell.widget.kitchen-sink.embeds';
    case KitchenSinkUtilityStates = 'capell.widget.kitchen-sink.utility-states';

    /** True where the widget's own view shows the title and text of every item it holds, inside the widget's own layout. */
    public function drawsItsItems(): bool
    {
        return match ($this) {
            self::AssetAccordion,
            self::ApAlternatingContent,
            self::ApCardGrid,
            self::ApFaqSection,
            self::ApFeatureList,
            self::ApImageGallery,
            self::ApPricingTable,
            self::ApProcessSteps,
            self::ApStatsSection,
            self::ApTeamMembers,
            self::ApTestimonials => true,
            default => false,
        };
    }

    /**
     * The fields every widget can have that this one shows on the page.
     *
     * @return list<WidgetGeneralFieldEnum>
     */
    public function draws(): array
    {
        return match ($this) {
            self::Default, self::BannerImage => [WidgetGeneralFieldEnum::Words, WidgetGeneralFieldEnum::Buttons, WidgetGeneralFieldEnum::Picture],
            self::AnnouncementBar => [WidgetGeneralFieldEnum::Words, WidgetGeneralFieldEnum::Buttons],
            self::Hero, self::AssetFeatures, self::ApHeroBanner, self::ApImageGallery => [WidgetGeneralFieldEnum::Words, WidgetGeneralFieldEnum::Picture],
            self::AssetBanner, self::NavigationTabs, self::PageBreadcrumbs, self::PageContent, self::PageSlot => [],
            default => [WidgetGeneralFieldEnum::Words],
        };
    }

    /** Where what the widget shows comes from. */
    public function source(): WidgetSourceEnum
    {
        return match ($this) {
            self::PageBreadcrumbs, self::PageChildren, self::PageLatest, self::PageSiblings => WidgetSourceEnum::Automatic,
            self::PageContent, self::PageSlot => WidgetSourceEnum::Page,
            self::Navigation, self::NavigationTabs, self::Pages, self::Assets, self::AssetAccordion, self::AssetBanner,
            self::AssetCarousel, self::AssetFeatures, self::AssetMedia, self::AssetTestimonials, self::AssetWidget => WidgetSourceEnum::Chosen,
            default => WidgetSourceEnum::Written,
        };
    }

    /** One plain sentence on what the widget shows, for someone who has never used it. */
    public function summary(): ?string
    {
        $line = trans('capell-layout-builder::widget_summary.' . $this->key());

        return is_string($line) ? $line : null;
    }

    /** Everyday words that find the widget in the Add widget window, beside its name and its sentence. */
    public function searchWords(): string
    {
        $words = trans('capell-layout-builder::widget_words.' . $this->key());

        return is_string($words) ? $words : '';
    }

    /** The name the Add widget window shows, for the few whose installed name says little. */
    public function pickerName(): string
    {
        $name = match ($this) {
            self::AssetAccordion => __('capell-layout-builder::generic.widget_name_questions'),
            self::AssetCarousel => __('capell-layout-builder::generic.widget_name_slides'),
            self::Pages => __('capell-layout-builder::generic.widget_name_pages'),
            default => Str::headline($this->name),
        };

        return is_string($name) ? $name : Str::headline($this->name);
    }

    /** Whether Capell gave the widget this name when it was installed, in any language it is translated into. */
    public function isInstalledName(string $storedName): bool
    {
        $key = match ($this) {
            self::AssetAccordion => 'capell-layout-builder::generic.accordion',
            self::AssetCarousel => 'capell-admin::generic.media_carousel',
            self::Pages => 'capell-admin::generic.pages_card',
            default => null,
        };

        return $key !== null && in_array($storedName, array_map(
            static fn (string $locale): mixed => trans($key, [], $locale),
            array_unique(['en', 'de', app()->getLocale()]),
        ), true);
    }

    public function icon(): string
    {
        return match ($this) {
            self::Default => 'heroicon-o-bars-3-bottom-left',
            self::Hero => 'heroicon-o-photo',
            self::ApHeroBanner => 'heroicon-o-flag',
            self::BannerImage => 'heroicon-o-camera',
            self::AnnouncementBar => 'heroicon-o-megaphone',
            self::Snippet => 'heroicon-o-document-duplicate',
            self::PageContent => 'heroicon-o-document-text',
            self::PageSlot => 'heroicon-o-square-2-stack',
            self::PageBreadcrumbs => 'heroicon-o-chevron-double-right',
            self::PageChildren => 'heroicon-o-folder-open',
            self::PageLatest => 'heroicon-o-clock',
            self::PageSiblings => 'heroicon-o-arrows-right-left',
            self::Navigation => 'heroicon-o-bars-3',
            self::NavigationTabs => 'heroicon-o-ellipsis-horizontal',
            self::Assets => 'heroicon-o-queue-list',
            self::AssetWidget => 'heroicon-o-view-columns',
            self::AssetAccordion => 'heroicon-o-question-mark-circle',
            self::AssetBanner => 'heroicon-o-rectangle-group',
            self::AssetCarousel => 'heroicon-o-rectangle-stack',
            self::AssetFeatures => 'heroicon-o-star',
            self::AssetMedia => 'heroicon-o-squares-2x2',
            self::AssetTestimonials => 'heroicon-o-chat-bubble-left-right',
            self::Pages => 'heroicon-o-list-bullet',
            self::ApCardGrid => 'heroicon-o-square-3-stack-3d',
            self::ApFeatureList => 'heroicon-o-sparkles',
            self::ApCTASection => 'heroicon-o-cursor-arrow-rays',
            self::ApImageGallery => 'heroicon-o-swatch',
            self::ApTeamMembers => 'heroicon-o-user-group',
            self::ApPricingTable => 'heroicon-o-currency-pound',
            self::ApTestimonials => 'heroicon-o-heart',
            self::ApFaqSection => 'heroicon-o-lifebuoy',
            self::ApStatsSection => 'heroicon-o-chart-bar',
            self::ApAlternatingContent => 'heroicon-o-arrows-up-down',
            self::ApProcessSteps => 'heroicon-o-numbered-list',
            self::KitchenSinkRichText => 'heroicon-o-pencil-square',
            self::KitchenSinkStructuredText => 'heroicon-o-table-cells',
            self::KitchenSinkDataDisplay => 'heroicon-o-presentation-chart-line',
            self::KitchenSinkForms => 'heroicon-o-clipboard-document-list',
            self::KitchenSinkInteractions => 'heroicon-o-cursor-arrow-ripple',
            self::KitchenSinkEmbeds => 'heroicon-o-film',
            self::KitchenSinkUtilityStates => 'heroicon-o-beaker',
        };
    }

    private function key(): string
    {
        return Str::snake($this->name);
    }
}
