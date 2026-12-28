<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Rollback;

use Capell\Admin\Contracts\Activity\ReadsPackageChanges;
use Capell\Admin\Data\Activity\ReadableChangeData;
use Capell\Admin\Data\Activity\ReadableChangesData;
use Capell\Admin\Support\Activity\Readable\ChangedValue;
use Capell\Admin\Support\Activity\Readable\ChangedWords;
use Capell\LayoutBuilder\Support\StoredJson;
use Illuminate\Support\Str;
use Override;

/** Says in the words of the visual editor what a version changed in the sections of a page. */
final readonly class LayoutContentChanges implements ReadsPackageChanges
{
    public function __construct(
        private ChangedValue $value,
        private ChangedWords $words,
    ) {}

    #[Override]
    public function section(): string
    {
        return LayoutContentPageStateContributor::KEY;
    }

    #[Override]
    public function changes(mixed $before, mixed $after): ReadableChangesData
    {
        // A version from before the sections were kept does not say what they were. Another layout is a change of its own.
        if (! is_array($before) || ! is_array($after) || ! $this->value->isSame($before['layout_id'] ?? null, $after['layout_id'] ?? null)) {
            return new ReadableChangesData([], []);
        }

        $changes = $this->areas($this->containers($before), $this->containers($after));
        $technical = [];
        $then = $this->widgets($before);

        foreach ($this->widgets($after) as $id => $widget) {
            // Most sections of a page are the same in two versions next to each other, and each name is one query.
            if (! isset($then[$id]) || StoredJson::same($then[$id], $widget)) {
                continue;
            }

            [$known, $rest] = $this->widget($then[$id], $widget);
            $changes = [...$changes, ...$known];
            $technical = [...$technical, ...$rest];
        }

        return new ReadableChangesData($changes, $technical);
    }

    /** @return list<ReadableChangeData> */
    private function areas(?string $before, ?string $after): array
    {
        $then = LayoutContentPageStateContributor::widgetKeysIn($before);
        $now = LayoutContentPageStateContributor::widgetKeysIn($after);
        $countThen = array_count_values($then);
        $countNow = array_count_values($now);
        $changes = [];

        foreach (array_keys($countNow + $countThen) as $key) {
            $difference = ($countNow[$key] ?? 0) - ($countThen[$key] ?? 0);

            if ($difference !== 0) {
                $changes[] = $this->sentence($difference > 0 ? 'section_added' : 'section_removed', WidgetNames::of((string) $key));
            }
        }

        if ($changes !== [] || $this->value->isSame($this->decoded($before), $this->decoded($after))) {
            return $changes;
        }

        return [$this->sentence($this->places($before) === $this->places($after) ? 'layout_changed' : 'sections_moved')];
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return array{list<ReadableChangeData>, list<ReadableChangeData>}
     */
    private function widget(array $before, array $after): array
    {
        $section = WidgetNames::of(is_string($after['key'] ?? null) ? $after['key'] : '');
        $changes = [...$this->wordsOf($before, $after), ...$this->pictures($section, $before, $after)];
        $technical = [];
        $settings = $this->settings($before, $after);

        foreach ($settings as $key => [$old, $new]) {
            $technical[] = $this->change($section . ' / ' . Str::headline((string) $key), $this->value->raw($old), $this->value->raw($new));
        }

        return [$settings === [] ? $changes : [...$changes, $this->sentence('section_changed', $section)], $technical];
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return list<ReadableChangeData>
     */
    private function wordsOf(array $before, array $after): array
    {
        $then = $this->rows($before, 'translations', 'language_id');
        $changes = [];
        $now = $this->rows($after, 'translations', 'language_id');

        foreach (array_keys($now + $then) as $language) {
            foreach (['title' => 'page_headline', 'content' => 'content'] as $field => $label) {
                $old = $then[$language][$field] ?? null;
                $new = $now[$language][$field] ?? null;

                if (! $this->value->isSame($old, $new)) {
                    $changes[] = $this->change((string) __('capell-layout-builder::form.' . $label), $this->value->text($field, $old), $this->value->text($field, $new));
                }
            }
        }

        return $changes;
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return list<ReadableChangeData>
     */
    private function pictures(string $section, array $before, array $after): array
    {
        $then = is_array($before['pictures'] ?? null) ? $before['pictures'] : [];
        $now = is_array($after['pictures'] ?? null) ? $after['pictures'] : [];
        $changes = [];

        foreach (array_keys($now + $then) as $collection) {
            [$old, $new] = [$then[$collection] ?? [], $now[$collection] ?? []];

            if ($old === $new) {
                continue;
            }

            $kind = str_contains((string) $collection, 'video') ? 'video' : 'photo';
            $changes[] = $this->sentence($kind . match (true) {
                $old === [] => '_added',
                $new === [] => '_removed',
                default => '_replaced',
            }, $section);
        }

        return $changes;
    }

    /**
     * The settings of a widget that differ, and those of its words.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return array<array-key, array{mixed, mixed}>
     */
    private function settings(array $before, array $after): array
    {
        $pairs = [[$this->decoded($before['meta'] ?? null), $this->decoded($after['meta'] ?? null)]];
        $then = $this->rows($before, 'translations', 'language_id');

        foreach ($this->rows($after, 'translations', 'language_id') as $language => $row) {
            $pairs[] = [$this->decoded($then[$language]['meta'] ?? null), $this->decoded($row['meta'] ?? null)];
        }

        $settings = [];

        foreach ($pairs as [$old, $new]) {
            foreach (array_keys($new + $old) as $key) {
                if (! $this->value->isSame($old[$key] ?? null, $new[$key] ?? null)) {
                    $settings[$key] = [$old[$key] ?? null, $new[$key] ?? null];
                }
            }
        }

        return $settings;
    }

    private function sentence(string $key, string $section = ''): ReadableChangeData
    {
        return new ReadableChangeData(
            label: $section === '' ? (string) __('capell-layout-builder::history.sections') : $section,
            sentence: (string) __('capell-layout-builder::history.' . $key, ['section' => $section]),
            sentenceSaysAll: true,
        );
    }

    private function change(string $label, string $before, string $after): ReadableChangeData
    {
        $compared = $this->words->compare($before, $after);

        return new ReadableChangeData($label, $compared['before'], $compared['after']);
    }

    /** @return array<array-key, mixed> */
    private function decoded(mixed $json): array
    {
        $value = is_string($json) ? json_decode($json, true) : null;

        return is_array($value) ? $value : [];
    }

    /** @param  array<array-key, mixed>  $state */
    private function containers(array $state): ?string
    {
        return is_string($state['containers'] ?? null) ? $state['containers'] : null;
    }

    /** @return list<array{int|string, list<string>}> the widgets of each area, in the order the page shows them */
    private function places(?string $containers): array
    {
        $areas = [];

        foreach ($this->decoded($containers) as $key => $area) {
            $position = is_array($area) && is_int($area['position'] ?? null) ? $area['position'] : PHP_INT_MAX;
            $areas[] = [$position, $key, LayoutContentPageStateContributor::widgetKeysIn((string) json_encode([$area]))];
        }

        usort($areas, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return array_map(static fn (array $area): array => [$area[1], $area[2]], $areas);
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, array<array-key, mixed>>
     */
    private function widgets(array $state): array
    {
        return $this->rows($state, 'widgets', 'id');
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, array<array-key, mixed>>
     */
    private function rows(array $state, string $part, string $key): array
    {
        $rows = is_array($state[$part] ?? null) ? array_filter($state[$part], is_array(...)) : [];

        return array_column($rows, null, $key);
    }
}
