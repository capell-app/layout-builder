<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Bridges\AiOrchestrator;

use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\PageHeadline;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Words on the open page that the assistant may suggest new ones for, and where they are stored. Only plain text, and
 * paragraphs of plain text, can be replaced: new words would take a link, a list or bold text away unseen.
 */
final readonly class MarkedWords
{
    /** What the words' column or list entry is called when they are a heading. */
    private const array HEADINGS = ['title', 'heading', 'hero_title', 'headline'];

    private const int LONGEST_LINE = 255;

    private const int LONGEST_TEXT = 5_000;

    private const string PARAGRAPHS = '~^(?:<p>(?:[^<]|<br\s*/?>)*</p>\s*)+$~u';

    /**
     * @param  Model|null  $row  null for the page's own heading, which a Hero shows
     * @param  string  $path  a column, or a place inside `meta`
     */
    public function __construct(
        public Widget $widget,
        public ?WidgetAsset $item,
        public ?Model $row,
        public string $path,
        public string $text,
        public string $name,
        public string $stored = '',
    ) {}

    /** Whether nothing but these words is lost when others take their place. */
    public static function canBeReplaced(mixed $stored, string $text): bool
    {
        return is_string($stored) && ($text === trim($stored) || preg_match(self::PARAGRAPHS, $stored) === 1);
    }

    public function isHeading(): bool
    {
        return in_array(last(explode('.', $this->path)), self::HEADINGS, true);
    }

    public function label(): string
    {
        return $this->name . ': ' . ($this->isHeading() ? __('capell-layout-builder::assistant.words_heading') : __('capell-layout-builder::assistant.words_text'));
    }

    public function fits(string $words): bool
    {
        $words = trim($words);

        return $words !== ''
            && strip_tags($words) === $words
            && html_entity_decode($words, ENT_QUOTES | ENT_HTML5) === $words
            && mb_strlen($words) <= ($this->isHeading() ? self::LONGEST_LINE : self::LONGEST_TEXT);
    }

    /**
     * Stores other words here. Only for a request that works on the page's draft.
     *
     * @param  string|null  $asStored  what was stored here for these words before, to put back to the letter
     */
    public function replaceWith(LayoutBuilder $editor, string $words, ?string $asStored = null): void
    {
        if (! $this->row instanceof Model) {
            $headlines = new PageHeadline($editor);
            $headline = $headlines->requested($this->widget, [PageHeadline::FIELD => $words, PageHeadline::SEEN_FIELD => $this->text]);

            if ($headline !== null) {
                $headlines->write($headline, $asStored);
            }

            return;
        }

        $column = Str::before($this->path, '.');
        $place = $column === $this->path ? null : Str::after($this->path, '.');
        $stored = $this->row->getAttribute($column);
        $new = $asStored ?? $this->inTheFormOf($place === null ? $stored : data_get($stored, $place), self::spaced($words));

        if ($place !== null) {
            $meta = is_array($stored) ? $stored : [];
            data_set($meta, $place, $new);
            $new = $meta;
        }

        $this->row->update([$column => $new]);
    }

    /** With the spaces and line ends the words are read back with. Others would hide the words from Undo. */
    private static function spaced(string $words): string
    {
        return trim((string) preg_replace(['/[^\S\n]+/u', '/ *\n */', '/\n{3,}/'], [' ', "\n", "\n\n"], $words));
    }

    private function inTheFormOf(mixed $stored, string $words): string
    {
        if (! is_string($stored) || preg_match(self::PARAGRAPHS, $stored) !== 1) {
            return $this->isHeading() ? (string) preg_replace('~\s*\R\s*~u', ' ', $words) : $words;
        }

        $paragraphs = preg_split('~\R\s*\R~u', $words) ?: [];

        return implode('', array_map(
            static fn (string $paragraph): string => '<p>' . preg_replace('~\R~u', '<br>', htmlspecialchars(trim($paragraph), ENT_NOQUOTES)) . '</p>',
            $paragraphs,
        ));
    }
}
