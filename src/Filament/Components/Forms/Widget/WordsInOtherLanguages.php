<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Actions\LayoutWidgets\WidgetLanguageIdsAction;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Support\Words\WordsByLanguage;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Collection;
use Livewire\Component as LivewireComponent;

/**
 * Gives the fields of a widget that keeps its words in `meta` a closed part for each other language of the site. The
 * rows of a list have parts of their own. {@see WordsByLanguage} puts the words on the page.
 */
final class WordsInOtherLanguages
{
    /** What is typed as words or as an address. A number, a date or a telephone number is the same in every language. */
    public const array TYPES = ['text', 'url'];

    /**
     * @param  list<Component>  $components
     * @return list<Component>
     */
    public static function offer(array $components): array
    {
        // A list that is drawn again brings the parts it was given before.
        $components = array_values(array_filter($components, static fn (Component $component): bool => $component->getMeta(WidgetPart::PART) !== WidgetPart::LANGUAGE));
        $fields = WidgetPart::fields($components);

        foreach ($fields as $field) {
            self::offerInRows($field);
        }

        $words = [];

        foreach ($fields as $field) {
            if (($field instanceof Textarea || $field instanceof TextInput) && self::holdsWords($field)) {
                $words[] = $field;
            }
        }

        if ($words === []) {
            return $components;
        }

        $parts = self::languages()->map(static fn (Language $language): WidgetPart => WidgetPart::language(
            $language->name,
            array_map(static fn (TextInput|Textarea $field): Field => self::translated($field, $language->code), $words),
        )
            ->visible(static fn (LivewireComponent $livewire): bool => self::isOffered($language, $livewire))
            // Words in a language that this person does not see are kept.
            ->dehydratedWhenHidden());

        return [...$components, ...array_values($parts->all())];
    }

    /** @return Collection<int, Language> */
    private static function languages(): Collection
    {
        return once(static fn (): Collection => Language::query()->ordered()->get(['id', 'name', 'code', 'default']));
    }

    private static function offerInRows(Field $field): void
    {
        if (! $field instanceof Repeater || $field->isSimple()) {
            return;
        }

        // A list that makes its fields only when it is drawn calls this by itself.
        $rows = (fn (): mixed => $this->childComponents['default'] ?? null)->call($field);

        if (is_array($rows)) {
            $field->schema(self::offer(array_values(array_filter($rows, static fn (mixed $row): bool => $row instanceof Component))));
        }
    }

    /** Read as it was written down: a field that stands in no form yet cannot work out its own type. */
    private static function holdsWords(TextInput|Textarea $field): bool
    {
        return $field instanceof Textarea || ($field->getMeta(WidgetPicture::ADDRESS) !== true && (fn (): bool => $this->isEmail === false && $this->isNumeric === false && $this->isTel === false && in_array($this->type ?? 'text', WordsInOtherLanguages::TYPES, true))->call($field));
    }

    private static function translated(TextInput|Textarea $field, string $language): Field
    {
        $name = $field->getName();
        $in = str_starts_with($name, 'meta.') ? 'meta.' : '';
        $path = $in . WordsByLanguage::KEY . '.' . $language . '.' . substr($name, strlen($in));

        return (clone $field)
            ->name($path)
            ->statePath($path)
            ->required(false)
            ->helperText(null)
            // An empty box leaves nothing behind, unless it was emptied.
            ->dehydrated(static fn (Field $component, mixed $state): bool => filled($state) || filled(data_get($component->getRecord(), $path)))
            // Until it is filled in, this is what a visitor reads.
            ->placeholder(static fn (Get $get): ?string => is_string($get($name)) ? $get($name) : null);
    }

    private static function isOffered(Language $language, LivewireComponent $livewire): bool
    {
        $site = $livewire instanceof LayoutBuilder ? $livewire->getSite() : null;
        $own = $site instanceof Site ? $site->language_id : self::languages()->firstWhere('default', true)?->id;

        return $language->getKey() !== $own && in_array($language->getKey(), WidgetLanguageIdsAction::run($site), true);
    }
}
