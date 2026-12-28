<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Widgets;

use Closure;

/**
 * What the Add widget window says about a widget a package brings: its icon, a plain name, one line on what it is for,
 * and everyday words that find it. Without an entry a widget falls back to its editor notes, its blueprint's icon and
 * the words of its own name.
 */
final class WidgetPickerCopyRegistry
{
    /** @var array<string, array{name: string|Closure, description: string|Closure, generated: Closure|null, icon: string|null, words: string|Closure}> */
    private array $copy = [];

    /**
     * Pass a closure for the name, description or words to translate it when read, not when registered, so a
     * long-lived worker follows the request's locale. `$isGeneratedName` receives a widget's stored
     * name and says whether the package wrote it; only those names are replaced by the plain name,
     * so a name an editor chose is kept. Without it the stored name is always kept.
     */
    public function register(string $component, string|Closure $name, string|Closure $description, ?Closure $isGeneratedName = null, ?string $icon = null, string|Closure $words = ''): void
    {
        $this->copy[$component] = ['name' => $name, 'description' => $description, 'generated' => $isGeneratedName, 'icon' => $icon, 'words' => $words];
    }

    /**
     * Registers a widget whose name, description and words stand in a language file. `$lines` is asked for `name`,
     * `description` and `words`; the package translates them itself, so its keys stay visible to the language key check.
     *
     * @param  Closure(string): mixed  $lines
     */
    public function registerLines(string $component, Closure $lines, string $icon, ?Closure $isGeneratedName = null): void
    {
        $line = static function (string $field) use ($lines): string {
            $value = $lines($field);

            // A language file without the line gives its key back, which is nothing to show or to search.
            return is_string($value) && ! str_ends_with($value, '.' . $field) ? $value : '';
        };

        $this->register(
            $component,
            static fn (): string => $line('name'),
            static fn (): string => $line('description'),
            $isGeneratedName,
            $icon,
            static fn (): string => $line('words'),
        );
    }

    /**
     * @return array{name: string, description: string, icon: string|null, words: string}|null
     */
    public function forComponent(?string $component): ?array
    {
        $entry = $component === null ? null : ($this->copy[$component] ?? null);

        if ($entry === null) {
            return null;
        }

        return [
            'name' => $this->text($entry['name']),
            'description' => $this->text($entry['description']),
            'icon' => $entry['icon'],
            'words' => $this->text($entry['words']),
        ];
    }

    /**
     * Whether the stored name is one the registering package generated, so the plain name may replace it.
     */
    public function isGeneratedName(?string $component, string $storedName): bool
    {
        $matcher = $component === null ? null : ($this->copy[$component]['generated'] ?? null);

        return $matcher instanceof Closure && $matcher($storedName) === true;
    }

    private function text(string|Closure $value): string
    {
        return $value instanceof Closure ? (string) $value() : $value;
    }
}
