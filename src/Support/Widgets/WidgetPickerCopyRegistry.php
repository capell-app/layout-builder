<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Widgets;

use Closure;

/**
 * Plain names and one-line descriptions for widgets a package creates from a component key, shown on
 * the Add widget picker cards. Without an entry a widget falls back to its editor notes and then its
 * blueprint's notes, which for a package's own widgets is only the shared "general-purpose" text.
 */
final class WidgetPickerCopyRegistry
{
    /** @var array<string, array{name: string|Closure, description: string|Closure, generated: Closure|null}> */
    private array $copy = [];

    /**
     * Pass a closure for the name or description to translate it when read, not when registered, so a
     * long-lived worker follows the request's locale. `$isGeneratedName` receives a widget's stored
     * name and says whether the package wrote it; only those names are replaced by the plain name,
     * so a name an editor chose is kept. Without it the stored name is always kept.
     */
    public function register(string $component, string|Closure $name, string|Closure $description, ?Closure $isGeneratedName = null): void
    {
        $this->copy[$component] = ['name' => $name, 'description' => $description, 'generated' => $isGeneratedName];
    }

    /**
     * @return array{name: string, description: string}|null
     */
    public function forComponent(?string $component): ?array
    {
        $entry = $component === null ? null : ($this->copy[$component] ?? null);

        if ($entry === null) {
            return null;
        }

        return [
            'name' => $entry['name'] instanceof Closure ? (string) ($entry['name'])() : $entry['name'],
            'description' => $entry['description'] instanceof Closure ? (string) ($entry['description'])() : $entry['description'],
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
}
