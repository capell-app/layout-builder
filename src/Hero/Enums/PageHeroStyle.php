<?php

declare(strict_types=1);

namespace Capell\Hero\Enums;

enum PageHeroStyle: string
{
    case Default = 'default';
    case Editorial = 'editorial';
    case Immersive = 'immersive';
    case Compact = 'compact';

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $style): array => [$style->value => (string) __('capell-layout-builder::hero.form.page_hero.styles.' . $style->value)])
            ->all();
    }
}
