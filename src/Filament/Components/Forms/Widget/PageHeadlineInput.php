<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget;

use Capell\Admin\Filament\Components\Forms\FormattedHeading;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Support\PageHeadline;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Override;

/**
 * The big heading a Hero shows, as a plain Headline in the Hero widget's panel in the visual editor.
 *
 * It only collects the words. Nothing is written from this field: the widget save writes the heading to the page, after
 * the checks a page save makes ({@see PageHeadline}). It is offered only when the page has a heading to edit, and still
 * sent when hidden, so a save can say why a heading was not saved.
 * Use {@see self::companions()} beside it: they hold the formatted form of the heading, which the page's Title offers in
 * the same way ({@see FormattedHeading}), and what the form was filled with, so a save can tell that the page changed.
 */
final class PageHeadlineInput extends TextInput
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $heading = self::formattedHeading(fn (): bool => self::headline($this)?->mayBeFormatted($this->getRecord()) === true);

        $this->label(__('capell-layout-builder::form.page_headline'))
            ->helperText(__('capell-layout-builder::form.page_headline_help'))
            ->afterLabel($heading->afterLabel())
            ->belowContent($heading->belowContent())
            ->live(onBlur: true, condition: static fn (Get $get): bool => $heading->isFormatted($get))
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

    /** @return list<Hidden> */
    public static function companions(): array
    {
        $words = static fn (Hidden $component): string => self::headline($component)?->stored($component->getRecord()) ?? '';
        $formatted = static fn (Hidden $component): ?string => self::headline($component)?->storedFormatted($component->getRecord());

        return [
            self::filledWith(Hidden::make(PageHeadline::SEEN_FIELD), $words),
            self::filledWith(self::formattedHeading()->field(), $formatted),
            self::filledWith(Hidden::make(PageHeadline::FORMATTED_SEEN_FIELD), $formatted),
        ];
    }

    private static function formattedHeading(?Closure $offered = null): FormattedHeading
    {
        return new FormattedHeading(PageHeadline::FIELD, PageHeadline::FORMATTED_FIELD, $offered);
    }

    /** @param  Closure(Hidden): ?string  $stored */
    private static function filledWith(Hidden $field, Closure $stored): Hidden
    {
        return $field
            ->dehydratedWhenHidden()
            ->visible(fn (Hidden $component): bool => self::offered($component))
            ->afterStateHydrated(function (Hidden $component) use ($stored): void {
                $component->state($stored($component));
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
