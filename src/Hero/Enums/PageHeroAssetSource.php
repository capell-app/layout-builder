<?php

declare(strict_types=1);

namespace Capell\Hero\Enums;

enum PageHeroAssetSource: string
{
    case Element = 'element';
    case Page = 'page';
    case Mixed = 'mixed';

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $source): array => [$source->value => (string) __('capell-layout-builder::hero.form.page_hero.asset_sources.' . $source->value)])
            ->all();
    }
}
