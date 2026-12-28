<?php

declare(strict_types=1);

namespace Capell\Hero\Filament\Components\Forms\Page;

use Capell\Admin\Filament\Components\Forms\Editor\RichEditor;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Filament\Actions\Action;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;

/**
 * The per-language hero text. It shows while the page's "Add hero" switch is
 * on, and stays out of the way when a hero widget on the page supplies it.
 */
class HeroEditor extends Group
{
    /** @var list<string> */
    public const array DEFAULT_TOOLBAR = ['bold', 'italic', 'link'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->statePath('meta')
            ->columnSpanFull()
            // This group sits in a translation row: two levels up is the page form.
            ->visible(static fn (null|Translation|Pageable $record, Get $get): bool => (bool) $get('../../meta.show_hero') && self::showsTextFor($record))
            ->schema([self::textField()]);
    }

    /** Whether a page with a hero takes its text here, and not from a hero widget placed on it. */
    public static function showsTextFor(null|Translation|Pageable $record): bool
    {
        $page = $record instanceof Translation ? $record->translatable : $record;

        return $page instanceof Pageable && ! self::hasPageWidgetHeroAssets($page);
    }

    /**
     * @return array<int, string|array<int, string>>
     */
    public static function toolbarButtons(): array
    {
        $buttons = config('capell-hero.text_toolbar');

        if (! is_array($buttons) || $buttons === []) {
            return self::DEFAULT_TOOLBAR;
        }

        return array_values(array_filter(
            $buttons,
            static fn (mixed $button): bool => is_string($button) || (is_array($button) && array_filter($button, is_string(...)) === $button),
        ));
    }

    /** Puts the action on the label line of the hero text. */
    public function labelAction(Action $action): static
    {
        return $this->schema([self::textField()->hintAction($action)]);
    }

    /**
     * A compact editor: the hero holds a line or two of text. Developers choose the
     * buttons with the capell-hero.text_toolbar config option.
     */
    private static function textField(): RichEditor
    {
        return RichEditor::make('hero')
            ->label(__('capell-layout-builder::hero.form.page_hero.text'))
            ->toolbarButtons(self::toolbarButtons());
    }

    private static function hasPageWidgetHeroAssets(Pageable $page): bool
    {
        $cache = cache();

        if (method_exists($cache, 'memo')) {
            $cache = $cache->memo();
        }

        return $cache->rememberForever(
            sprintf('page-%d-has-hero-widget-assets', $page->id),
            static function () use ($page): bool {
                /** @var class-string<WidgetAsset> $model */
                $model = WidgetAsset::class;

                return $model::query()
                    ->where('pageable_type', $page->getMorphClass())
                    ->where('pageable_id', $page->getKey())
                    ->whereHas('widget', fn (Builder $query): Builder => $query->whereLike('key', 'hero%'))
                    ->exists();
            },
        );
    }
}
