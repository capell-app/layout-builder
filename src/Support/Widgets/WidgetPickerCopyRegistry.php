<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Widgets;

use Capell\LayoutBuilder\Enums\WidgetGeneralFieldEnum;
use Capell\LayoutBuilder\Enums\WidgetSourceEnum;
use Closure;

/**
 * What the Add widget window says about a widget a package brings: its icon, a plain name, one line on what it is for,
 * where what it shows comes from, and everyday words that find it. Without an entry a widget falls back to its editor notes, its blueprint's icon and
 * the words of its own name.
 */
final class WidgetPickerCopyRegistry
{
    /** @var array<string, array{name: string|Closure, description: string|Closure, generated: Closure|null, icon: string|null, words: string|Closure, source: WidgetSourceEnum|null}> */
    private array $copy = [];

    /** @var array<string, list<WidgetGeneralFieldEnum>> */
    private array $drawn = [];

    /**
     * Pass a closure for the name, description or words to translate it when read, not when registered, so a
     * long-lived worker follows the request's locale. `$isGeneratedName` receives a widget's stored
     * name and says whether the package wrote it; only those names are replaced by the plain name,
     * so a name an editor chose is kept. Without it the stored name is always kept.
     *
     * `$source` is a case of {@see WidgetSourceEnum} or its value. A package that also runs beside a Layout Builder without
     * it passes the value, in its place and not by name.
     */
    public function register(string $component, string|Closure $name, string|Closure $description, ?Closure $isGeneratedName = null, ?string $icon = null, string|Closure $words = '', WidgetSourceEnum|string|null $source = null): void
    {
        $this->copy[$component] = ['name' => $name, 'description' => $description, 'generated' => $isGeneratedName, 'icon' => $icon, 'words' => $words, 'source' => is_string($source) ? WidgetSourceEnum::tryFrom($source) : $source];
    }

    /**
     * Registers a widget whose name, description and words stand in a language file. `$lines` is asked for `name`,
     * `description` and `words`; the package translates them itself, so its keys stay visible to the language key check.
     *
     * @param  Closure(string): mixed  $lines
     */
    public function registerLines(string $component, Closure $lines, string $icon, ?Closure $isGeneratedName = null, WidgetSourceEnum|string|null $source = null): void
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
            $source,
        );
    }

    /**
     * @return array{name: string, description: string, icon: string|null, words: string, source: WidgetSourceEnum|null}|null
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
            'source' => $entry['source'],
        ];
    }

    /**
     * Says which of the fields every widget can have this one shows on the page. The form leaves the others out while
     * they are empty. A widget that says nothing keeps them all.
     */
    public function registerDrawn(string $component, WidgetGeneralFieldEnum ...$fields): void
    {
        $this->drawn[$component] = array_values($fields);
    }

    /** @return list<WidgetGeneralFieldEnum>|null null when the widget does not say */
    public function drawnBy(?string $component): ?array
    {
        return $component === null ? null : ($this->drawn[$component] ?? null);
    }

    /**
     * The words of one widget a package creates, registered under the widget's key, before those of its component. Two
     * lists drawn by one component can show different things.
     *
     * @return array{name: string, description: string, icon: string|null, words: string, source: WidgetSourceEnum|null}|null
     */
    public function forWidget(?string $key, ?string $component): ?array
    {
        return $this->forComponent($key) ?? $this->forComponent($component);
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
