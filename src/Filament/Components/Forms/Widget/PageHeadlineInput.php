<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget;

use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Support\PageHeadline;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Override;

/**
 * The big heading a Hero shows, as a plain Headline in the Hero widget's panel in the visual editor.
 *
 * It only collects the words. Nothing is written from this field: the widget save writes the heading to the page, after
 * the checks a page save makes ({@see PageHeadline}). It is offered only when the page has a heading to edit, and still
 * sent when hidden, so a save can say why a heading was not saved.
 * Use {@see self::seen()} beside it, so a save can tell that the page changed after the form was filled.
 */
final class PageHeadlineInput extends TextInput
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-layout-builder::form.page_headline'))
            ->helperText(__('capell-layout-builder::form.page_headline_help'))
            ->columnSpanFull()
            ->maxLength(PageHeadline::MAX_LENGTH)
            ->dehydratedWhenHidden()
            ->visible(fn (): bool => self::offered($this))
            ->afterStateHydrated(function (self $component): void {
                $component->state(self::headline($component)?->stored($component->getRecord()) ?? '');
            });
    }

    public static function getDefaultName(): string
    {
        return PageHeadline::FIELD;
    }

    /**
     * The heading as the form was filled with it.
     */
    public static function seen(): Hidden
    {
        return Hidden::make(PageHeadline::SEEN_FIELD)
            ->dehydratedWhenHidden()
            ->visible(fn (Hidden $component): bool => self::offered($component))
            ->afterStateHydrated(function (Hidden $component): void {
                $component->state(self::headline($component)?->stored($component->getRecord()) ?? '');
            });
    }

    private static function offered(TextInput|Hidden $component): bool
    {
        return self::headline($component)?->offeredFor($component->getRecord()) === true;
    }

    private static function headline(TextInput|Hidden $component): ?PageHeadline
    {
        $livewire = $component->getLivewire();

        return $livewire instanceof LayoutBuilder ? new PageHeadline($livewire) : null;
    }
}
