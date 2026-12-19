<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Enums;

use Capell\Core\Models\Blueprint;

/**
 * The groups the Add widget picker shows. A widget blueprint may name its group with
 * admin.category; otherwise the built-in widget type decides, and anything else is Content.
 */
enum WidgetPickerCategory: string
{
    case Content = 'content';

    case Media = 'media';

    case Navigation = 'navigation';

    case Marketing = 'marketing';

    case Data = 'data';

    public static function forBlueprint(?Blueprint $blueprint): self
    {
        if (! $blueprint instanceof Blueprint) {
            return self::Content;
        }

        $declared = is_array($blueprint->admin) ? ($blueprint->admin['category'] ?? null) : null;

        if (is_string($declared) && ($category = self::tryFrom($declared)) instanceof self) {
            return $category;
        }

        return match (WidgetTypeEnum::tryFrom((string) $blueprint->key)) {
            WidgetTypeEnum::Media, WidgetTypeEnum::Assets, WidgetTypeEnum::ImageGallery => self::Media,
            WidgetTypeEnum::Navigation => self::Navigation,
            WidgetTypeEnum::Hero, WidgetTypeEnum::HeroBanner, WidgetTypeEnum::CTASection,
            WidgetTypeEnum::FeatureList, WidgetTypeEnum::CardGrid => self::Marketing,
            WidgetTypeEnum::Results, WidgetTypeEnum::Pages, WidgetTypeEnum::System => self::Data,
            default => self::Content,
        };
    }

    /**
     * The groups to show first for a layout area, matched on common area names.
     *
     * @return list<self>
     */
    public static function suggestedForArea(?string $area): array
    {
        if ($area === null || $area === '') {
            return [];
        }

        return match (true) {
            str_contains($area, 'header'), str_contains($area, 'footer'),
            str_contains($area, 'nav'), str_contains($area, 'menu') => [self::Navigation],
            str_contains($area, 'sidebar'), str_contains($area, 'aside') => [self::Navigation, self::Marketing],
            str_contains($area, 'hero'), str_contains($area, 'banner') => [self::Marketing],
            str_contains($area, 'main'), str_contains($area, 'content') => [self::Content],
            default => [],
        };
    }

    public function label(): string
    {
        return __('capell-layout-builder::table.widget_category_' . $this->value);
    }
}
