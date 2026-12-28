<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Listeners;

use Capell\ContentSections\Models\Section;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Exceptions\LayoutNeedsPublishRightException;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The last check before a layout, a widget, the items it shares, a section or the words of either are stored, whichever
 * screen or package the write came from. See {@see LayoutReviewGuard}.
 *
 * It asks about the signed-in person. Writes with nobody signed in (the console, queued jobs) are not a person's changes
 * and carry on, as they do for a page; what a person puts in the queue is checked before it goes there.
 */
final class RefuseUnreviewedLayoutChangeListener
{
    /** What visitors are never shown. */
    private const array NOT_SHOWN = ['updated_at', 'updated_by', 'created_by', 'deleted_by'];

    private const array NOT_SHOWN_OF_LAYOUT = [...self::NOT_SHOWN, 'name', 'group', 'admin', 'order'];

    /** Its place in the tree moves when another section is added, and a draft of it leaves a mark. */
    private const array NOT_SHOWN_OF_SECTION = [...self::NOT_SHOWN, '_lft', '_rgt', 'depth', 'shadowed_by_workspace_id'];

    public function handleLayoutUpdating(Layout $layout): void
    {
        if (array_diff(array_keys($layout->getDirty()), self::NOT_SHOWN_OF_LAYOUT) !== []) {
            $this->handleLayoutDeleting($layout);
        }
    }

    public function handleLayoutDeleting(Layout $layout): void
    {
        $actor = $this->actor();

        if ($actor instanceof Authenticatable) {
            LayoutReviewGuard::refuseUnreviewedChange($actor, $layout);
        }
    }

    /** A layout can still name the key of a widget that is gone, and shows a new one with that key at once. */
    public function handleWidgetCreating(Widget $widget): void
    {
        $actor = $this->actor();
        $key = $widget->getAttribute('key');

        throw_if(
            $actor instanceof Authenticatable && is_string($key) && $key !== '' && LayoutReviewGuard::widgetKeyRequiresReview($actor, $key),
            LayoutNeedsPublishRightException::forWidget(),
        );
    }

    public function handleWidgetUpdating(Widget $widget): void
    {
        if (array_diff(array_keys($widget->getDirty()), self::NOT_SHOWN) !== []) {
            $this->refuseWidgetChange($widget);
        }
    }

    public function handleWidgetDeleting(Widget $widget): void
    {
        $this->refuseWidgetChange($widget);
    }

    /** The dates are judged before and after, so neither putting it live nor taking it down gets round the right. */
    public function handleSectionUpdating(Section $section): void
    {
        $actor = $this->actor();

        if (! $actor instanceof Authenticatable || array_diff(array_keys($section->getDirty()), self::NOT_SHOWN_OF_SECTION) === []) {
            return;
        }

        $before = clone $section;
        $before->setRawAttributes($section->getRawOriginal(), true);

        LayoutReviewGuard::refuseUnreviewedItemChange($actor, $before);
        LayoutReviewGuard::refuseUnreviewedItemChange($actor, $section);

        // The sections deleted beneath it come back with it, without a save of their own.
        if ($before->trashed() && ! $section->trashed()) {
            foreach ($this->sectionsBeneath($section) as $child) {
                $child->setAttribute($child->getDeletedAtColumn(), null);
                LayoutReviewGuard::refuseUnreviewedItemChange($actor, $child);
            }
        }
    }

    /** The sections beneath it go with it, so they are asked about before the first of them is gone. */
    public function handleSectionDeleting(Section $section): void
    {
        $actor = $this->actor();

        if (! $actor instanceof Authenticatable) {
            return;
        }

        LayoutReviewGuard::refuseUnreviewedItemChange($actor, $section);

        foreach ($this->sectionsBeneath($section) as $child) {
            LayoutReviewGuard::refuseUnreviewedItemChange($actor, $child);
        }
    }

    /** What is attached to a section shows with it. What is attached to a page is the page's own. */
    public function handleAttachmentChanging(AssetAttachment $attachment): void
    {
        $holders = [
            [$attachment->getAttribute('related_type'), $attachment->getAttribute('related_id')],
            [$attachment->getRawOriginal('related_type'), $attachment->getRawOriginal('related_id')],
        ];

        foreach (array_unique($holders, SORT_REGULAR) as [$type, $id]) {
            if ($this->isTypeOf($type, Section::class)) {
                $this->refuseChangeOfSection($id);
            }
        }
    }

    /** The words of a widget or a section. Those of anything else have their own rules. */
    public function handleTranslationChanging(Translation $translation): void
    {
        // Words moved to another record leave the one they were on, so both are asked about.
        $holders = [
            [$translation->getAttribute('translatable_type'), $translation->getAttribute('translatable_id')],
            [$translation->getRawOriginal('translatable_type'), $translation->getRawOriginal('translatable_id')],
        ];

        foreach (array_unique($holders, SORT_REGULAR) as [$type, $id]) {
            if ($this->isTypeOf($type, Widget::class)) {
                $this->refuseChangeOfWidget($id);
            }

            if ($this->isTypeOf($type, Section::class)) {
                $this->refuseChangeOfSection($id);
            }
        }
    }

    /** An item of one page belongs to that page. One without a page shows wherever the widget does. */
    public function handleItemChanging(WidgetAsset $item): void
    {
        $isShared = $item->getAttribute('pageable_id') === null || ($item->exists && $item->getRawOriginal('pageable_id') === null);

        if ($isShared && ! PageReviewGuard::isStagedCopy($item)) {
            $this->refuseChangeOfWidget($item->widget_id);
        }
    }

    public function handleItemDeleting(WidgetAsset $item): void
    {
        if ($item->getRawOriginal('pageable_id') === null && ! PageReviewGuard::isStagedCopy($item)) {
            $this->refuseChangeOfWidget($item->widget_id);
        }
    }

    private function refuseChangeOfWidget(mixed $id): void
    {
        if (! $this->actor() instanceof Authenticatable) {
            return;
        }

        $widget = Widget::query()->withoutGlobalScopes()->whereKey($id)->first();

        if ($widget instanceof Widget) {
            $this->refuseWidgetChange($widget);
        }
    }

    private function refuseChangeOfSection(mixed $id): void
    {
        $actor = $this->actor();
        $section = $actor instanceof Authenticatable ? Section::query()->withoutGlobalScopes()->whereKey($id)->first() : null;

        if ($section instanceof Section) {
            LayoutReviewGuard::refuseUnreviewedItemChange($actor, $section);
        }
    }

    /**
     * The same sections that are deleted and restored with it, which go by their parents and not by the tree numbers.
     *
     * @return Collection<int, Section>
     */
    private function sectionsBeneath(Section $section): Collection
    {
        return Section::query()->withoutGlobalScopes()->whereKey($section->idsBeneath())->get();
    }

    /** @param  class-string<Model>  $model */
    private function isTypeOf(mixed $type, string $model): bool
    {
        return is_string($type) && is_a(Relation::getMorphedModel($type) ?? $type, $model, true);
    }

    private function refuseWidgetChange(Widget $widget): void
    {
        $actor = $this->actor();

        if ($actor instanceof Authenticatable) {
            LayoutReviewGuard::refuseUnreviewedWidgetChange($actor, $widget);
        }
    }

    private function actor(): (Authenticatable&Model)|null
    {
        $actor = auth()->user();

        return $actor instanceof Model ? $actor : null;
    }
}
