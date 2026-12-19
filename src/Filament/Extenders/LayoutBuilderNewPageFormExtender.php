<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\NewPageFormExtender;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Actions\ResolveReadyMadeLayoutAction;
use Capell\LayoutBuilder\Enums\ReadyMadeLayout;
use Filament\Forms\Components\ToggleButtons;
use Override;

/**
 * Ready-made layouts on the New page form: Article, Landing page or Contact, or the
 * site's default layout when none is picked.
 */
final class LayoutBuilderNewPageFormExtender implements NewPageFormExtender
{
    public const string FIELD = 'layout_builder_ready_made_layout';

    #[Override]
    public function fields(): array
    {
        return [
            ToggleButtons::make(self::FIELD)
                ->label(__('capell-layout-builder::generic.ready_made_layout'))
                ->helperText(__('capell-layout-builder::generic.ready_made_layout_helper'))
                ->options(ReadyMadeLayout::options())
                ->inline(),
        ];
    }

    #[Override]
    public function created(Page $page, array $data): void
    {
        $choice = $data[self::FIELD] ?? null;
        $readyMade = is_string($choice) ? ReadyMadeLayout::tryFrom($choice) : null;
        $base = $page->layout;

        if (! $readyMade instanceof ReadyMadeLayout || ! $base instanceof Layout) {
            return;
        }

        $page->forceFill(['layout_id' => ResolveReadyMadeLayoutAction::run($readyMade, $base)->getKey()])->save();
    }
}
