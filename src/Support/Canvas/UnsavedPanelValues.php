<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Canvas;

use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\WidgetItemAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * What is typed in the editor's panel and not saved, put on the models one canvas drawing has loaded. The models are
 * never saved: only the drawing sees the values.
 *
 * @phpstan-type Words array<int, array<string, mixed>>
 * @phpstan-type PanelValues array{
 *     widget?: array{id: int, attributes: array<string, mixed>, words: Words},
 *     item?: array{types: list<string>, id: string, words: Words},
 *     page?: array{words: Words},
 * }
 */
final readonly class UnsavedPanelValues
{
    /** @param PanelValues $values */
    public function __construct(private array $values) {}

    /**
     * The same values without those this person may not change now.
     *
     * @param  callable(Widget): bool  $mayChangeWidget
     * @param  bool  $byContentRight  see {@see WidgetItemAccess::assertCanChange()}
     */
    public function allowedFor(Authenticatable $actor, callable $mayChangeWidget, bool $byContentRight = false): self
    {
        $values = $this->values;
        $widget = isset($values['widget']) ? Widget::query()->find($values['widget']['id']) : null;

        if (! $widget instanceof Widget || ! $mayChangeWidget($widget)) {
            unset($values['widget'], $values['page']);
        }

        if (isset($values['item']) && ! WidgetItemAccess::canChange($actor, $values['item']['types'][0] ?? '', $values['item']['id'], $byContentRight)) {
            unset($values['item']);
        }

        return new self($values);
    }

    public function putOnWidget(Widget $widget): void
    {
        $values = $this->values['widget'] ?? null;

        if ($values === null || $widget->getKey() !== $values['id']) {
            return;
        }

        $kind = $widget->getAttribute('blueprint_id');
        $this->putAttributes($widget, $values['attributes']);

        if ($widget->getAttribute('blueprint_id') !== $kind) {
            $widget->load('blueprint');
        }

        $this->putWords($widget, $values['words']);
    }

    public function putOnItem(?Model $item): void
    {
        $values = $this->values['item'] ?? null;
        $key = $item?->getKey();

        if ($values === null || ! $item instanceof Model || ! is_scalar($key) || (string) $key !== $values['id'] || array_intersect(WidgetItemAccess::typeNames($item), $values['types']) === []) {
            return;
        }

        $this->putWords($item, $values['words']);
    }

    /** A copy of the page's words with the typed heading, or null when none is typed for this language. */
    public function pageWords(Translation $stored): ?Translation
    {
        $attributes = $this->values['page']['words'][$stored->language_id] ?? null;

        if ($attributes === null) {
            return null;
        }

        $copy = clone $stored;
        $this->putAttributes($copy, $attributes);
        // The preview renderer keeps a supplied translation only while it is not a stored one.
        $copy->exists = false;

        return $copy;
    }

    /** @param Words $words */
    private function putWords(Model $model, array $words): void
    {
        foreach (['translation', 'translations'] as $relation) {
            if (! $model->relationLoaded($relation)) {
                continue;
            }

            $loaded = $model->getRelation($relation);

            foreach ($loaded instanceof Collection ? $loaded : [$loaded] as $translation) {
                if ($translation instanceof Translation && isset($words[$translation->language_id])) {
                    $this->putAttributes($translation, $words[$translation->language_id]);
                }
            }
        }
    }

    /** @param array<string, mixed> $attributes as they would be written to the database */
    private function putAttributes(Model $model, array $attributes): void
    {
        $model->setRawAttributes([...$model->getAttributes(), ...$attributes], sync: true);
    }
}
