<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Listeners;

use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Actions\AnnouncePageTextChangeAction;
use Capell\LayoutBuilder\Models\Widget;

/** Switching a widget off, dating it, deleting it or changing what it prints can hide or show a page's text. */
final class AnnouncePageTextChange
{
    /** A new widget may take the key of one that a layout already places. */
    public function handleWidgetCreated(Widget $widget): void
    {
        $this->announce($widget, [$widget->key], componentChanged: true);
    }

    public function handleWidgetUpdated(Widget $widget): void
    {
        $printsSomethingElse = $widget->wasChanged(['key', 'component', 'blueprint_id'])
            || $this->textSettings($widget->getAttribute('meta')) !== $this->textSettings($widget->getOriginal('meta'));

        if ($printsSomethingElse || $widget->wasChanged(['status', 'visible_from', 'visible_until', 'deleted_at'])) {
            $keys = array_values(array_unique(array_filter([$widget->key, $widget->getOriginal('key')], is_string(...))));

            $this->announce($widget, $keys, $printsSomethingElse);
        }
    }

    public function handleWidgetDeleted(Widget $widget): void
    {
        $this->announce($widget, [$widget->key], componentChanged: $widget->isForceDeleting());
    }

    public function handleTypeUpdated(Blueprint $type): void
    {
        if ($type->wasChanged(['status', 'component', 'meta', 'deleted_at'])) {
            $this->handleTypeDeleted($type);
        }
    }

    public function handleTypeDeleted(Blueprint $type): void
    {
        $keys = Widget::query()->where('blueprint_id', $type->getKey())->pluck('key')->all();

        $this->announce($type, array_values(array_filter($keys, is_string(...))), componentChanged: true);
    }

    /** @return list<mixed> the settings that say which part of a page a widget prints */
    private function textSettings(mixed $meta): array
    {
        return [data_get($meta, 'component'), data_get($meta, 'page_content')];
    }

    /** @param  list<string>  $widgetKeys */
    private function announce(Widget|Blueprint $changed, array $widgetKeys, bool $componentChanged): void
    {
        // After commit, so nothing can store a copy made from the widget as it was.
        $changed->getConnection()->afterCommit(static fn (): array => AnnouncePageTextChangeAction::run($widgetKeys, $componentChanged));
    }
}
