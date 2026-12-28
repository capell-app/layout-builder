<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Widgets;

use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Creator\DemoFingerprint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * A widget that an installer made for a page of a sample: a theme's demo or the Demo Kit. The Add widget window does
 * not offer it for other layouts. The demo fingerprint is the record, so a widget that somebody changed or copied is
 * theirs and is offered as any other, and so is one without a record.
 */
final class SampleWidget
{
    /** Records the widget as it stands now, after the installer's last change, and saves it. */
    public static function record(Widget $widget): Widget
    {
        $widget->save();
        // What the database fills in belongs to the record too.
        $widget->refresh();
        DemoFingerprint::mark($widget, self::content($widget));
        $widget->save();

        return $widget;
    }

    /** Whether the widget is as the installer left it. */
    public static function is(Widget $widget): bool
    {
        return self::isRecorded($widget) && DemoFingerprint::matches($widget, self::content($widget));
    }

    /** Whether an installer recorded the widget, whatever somebody did to it since. */
    public static function isRecorded(Widget $widget): bool
    {
        return is_array($widget->admin) && array_key_exists(DemoFingerprint::KEY, $widget->admin);
    }

    /** Takes the record off a copy, without saving it: whoever made the copy wants it for themselves. */
    public static function forget(Widget $widget): void
    {
        if (self::isRecorded($widget)) {
            $widget->setAttribute('admin', Arr::except($widget->admin ?? [], DemoFingerprint::KEY));
        }
    }

    /**
     * What the fingerprint of a widget covers: what somebody can change in it, without its type, which a refresh leaves
     * alone. Words, pictures and items count only when there are any, so a record from before they counted still holds.
     * Items placed for one page belong to that page.
     *
     * @return array<string, mixed>
     */
    public static function content(Widget $widget): array
    {
        return [
            ...$widget->only(['name', 'component', 'component_item', 'view_file', 'is_livewire', 'meta', 'status']),
            'visible_from' => $widget->visible_from?->format('Y-m-d H:i:s'),
            'visible_until' => $widget->visible_until?->format('Y-m-d H:i:s'),
            ...array_filter([
                'translations' => self::related($widget, 'translations')
                    ->map(static fn (Model $translation): array => array_filter(
                        ['title' => $translation->getRawOriginal('title'), 'content' => $translation->getRawOriginal('content')],
                        static fn (mixed $words): bool => $words !== null && $words !== '',
                    ))
                    ->filter()
                    ->mapWithKeys(static fn (array $words, int $id): array => ['language ' . $id => $words])
                    ->all(),
                'media' => self::related($widget, 'media')->keys()->sort()->values()->all(),
                'items' => self::related($widget, 'layoutWidgetAssets')->sortBy([['order', 'asc'], ['id', 'asc']])->pluck('id')->all(),
            ]),
        ];
    }

    /**
     * The rows as they are in the database, or as the caller loaded them for many widgets at once. They are not kept on
     * the widget: an installer goes on to change them.
     *
     * @return Collection<array-key, Model>
     */
    private static function related(Widget $widget, string $relation): Collection
    {
        if (! $widget->exists) {
            return new Collection;
        }

        $rows = $widget->relationLoaded($relation) ? $widget->getRelation($relation) : $widget->{$relation}()->get();

        return $rows->toBase()->keyBy($relation === 'translations' ? 'language_id' : 'id');
    }
}
