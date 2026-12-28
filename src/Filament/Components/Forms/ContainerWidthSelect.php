<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms;

use Capell\Core\Enums\ContainerWidthEnum;
use Filament\Forms\Components\Select;

class ContainerWidthSelect extends Select
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-layout-builder::form.container_width'))
            ->placeholder(__('capell-layout-builder::form.theme_default'))
            ->options(self::widths());
    }

    /**
     * Each choice says what it does: full width, or as wide as the page's own text. The size names are screen sizes,
     * below which the last kind fills the screen.
     *
     * @return array<string, string>
     */
    public static function widths(): array
    {
        $widths = [];

        foreach (ContainerWidthEnum::cases() as $width) {
            $widths[$width->value] = (string) match ($width) {
                ContainerWidthEnum::Default => __('capell-layout-builder::form.width_page'),
                ContainerWidthEnum::Full => __('capell-layout-builder::form.width_full'),
                default => __('capell-layout-builder::form.width_page_from', ['size' => mb_strtoupper($width->value)]),
            };
        }

        return $widths;
    }

    public static function getDefaultName(): ?string
    {
        return 'container';
    }
}
