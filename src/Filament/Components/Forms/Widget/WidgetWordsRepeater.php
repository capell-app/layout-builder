<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget;

use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Actions\LayoutWidgets\WidgetLanguageIdsAction;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Override;
use Throwable;

/**
 * The title and text of a widget. Every language of the site has its boxes, also before anything was written in it,
 * and a language whose boxes are left empty gets no row.
 */
final class WidgetWordsRepeater extends TranslationsRepeater
{
    #[Override]
    public function fillFromRelationship(): void
    {
        parent::fillFromRelationship();

        $state = $this->getRawState();
        $state = is_array($state) ? $state : [];
        $written = array_map(intval(...), array_filter(Arr::pluck($state, 'language_id'), is_numeric(...)));

        foreach (WidgetLanguageIdsAction::run($this->editedSite()) as $languageId) {
            if (! in_array($languageId, $written, true)) {
                // The same key each time, so a form that was only opened does not look changed.
                $state['language-' . $languageId] = $this->mutateRelationshipDataBeforeFill(['language_id' => $languageId, 'title' => null, 'content' => null]);
            }
        }

        $this->state($state);
    }

    #[Override]
    public function saveToRelationship(): void
    {
        $original = $this->getRawState();

        if (! is_array($original)) {
            parent::saveToRelationship();

            return;
        }

        $this->state(array_diff_key($original, array_flip($this->emptyNewItems())));

        try {
            parent::saveToRelationship();
        } catch (Throwable $throwable) {
            $this->state($original);

            throw $throwable;
        }
    }

    /** @return list<string> */
    private function emptyNewItems(): array
    {
        $existing = $this->getCachedExistingRecords();
        // A site can insist on a language, and then an empty one must be refused rather than left out in silence.
        $required = $this->resolveRequiredLanguageIds();
        $empty = [];

        foreach ($this->getItems() as $key => $item) {
            if ($existing->has($key) || ! $item instanceof Schema) {
                continue;
            }

            $words = $item->getState(shouldCallHooksBefore: false);

            $language = $words['language_id'] ?? null;

            if (! (is_numeric($language) && in_array((int) $language, $required, true)) && ! $this->saysSomething(Arr::except($words, ['language_id']))) {
                $empty[] = (string) $key;
            }
        }

        return $empty;
    }

    private function saysSomething(mixed $value): bool
    {
        if (is_array($value)) {
            return array_any($value, fn (mixed $part): bool => $this->saysSomething($part));
        }

        // A picture or a film in the text has no words of its own.
        return is_string($value)
            && preg_replace('~[\s\x{00A0}]+~u', '', html_entity_decode(strip_tags($value, '<img><iframe><video><audio><hr><table>'))) !== '';
    }

    private function editedSite(): ?Site
    {
        $livewire = $this->getLivewire();

        return $livewire instanceof LayoutBuilder ? $livewire->getSite() : null;
    }
}
