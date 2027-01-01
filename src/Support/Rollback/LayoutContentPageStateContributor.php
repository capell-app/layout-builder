<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Rollback;

use Capell\Admin\Support\Pages\PageLayoutEditAccess;
use Capell\Core\EventSourcing\Contracts\LimitsRestoredState;
use Capell\Core\EventSourcing\Contracts\PageStateContributor;
use Capell\Core\EventSourcing\Rollback\RestorableSectionData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\PageItemsLock;
use Capell\LayoutBuilder\Support\SharedWidgetAccess;
use Capell\LayoutBuilder\Support\StoredJson;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Override;
use stdClass;

/**
 * Adds what the visual editor changes to page revisions: the areas of the page's layout, and of each widget in them its
 * settings, words and pictures. Restoring puts them back when this page alone shows them. What another page or layout shows
 * too stays as it is, and the preview says so.
 *
 * Settings and areas are kept as the text the database holds, so they come back byte for byte. Pictures are kept by id: a
 * replaced one waits in the trash, see {@see WidgetPicturesInHistory}.
 *
 * @phpstan-type WidgetState array{id: int, key: string, meta: string|null, translations: list<array{language_id: int, title: string|null, content: string|null, meta: string|null}>, pictures: array<string, list<string>>}
 * @phpstan-type ContentState array{layout_id: int, containers: string|null, widgets: list<WidgetState>}
 */
final readonly class LayoutContentPageStateContributor implements LimitsRestoredState, PageStateContributor
{
    public const string KEY = 'layoutContent';

    private const string PICTURE = 'media:';

    public function __construct(private LayoutContentSharing $sharing) {}

    /** How a version names a picture. */
    public static function pictureName(int $mediaId): string
    {
        return self::PICTURE . $mediaId;
    }

    /**
     * The keys of the widgets in the areas of a layout, each as often as it is placed.
     *
     * @return list<string>
     */
    public static function widgetKeysIn(?string $containers): array
    {
        $areas = json_decode($containers ?? '', true);
        $keys = [];

        foreach (is_array($areas) ? $areas : [] as $area) {
            foreach (LayoutWidgetData::fromContainer(is_array($area) ? $area : []) as $widget) {
                $keys[] = (string) LayoutWidgetData::key($widget);
            }
        }

        return $keys;
    }

    #[Override]
    public function key(): string
    {
        return self::KEY;
    }

    #[Override]
    public function capture(Page $page): array
    {
        return $this->contentOf((int) $page->layout_id) ?? [];
    }

    #[Override]
    public function restorable(Page $page, array $state): RestorableSectionData
    {
        $layoutId = $this->layoutIdOf($state);

        if ($layoutId === null) {
            return new RestorableSectionData($state);
        }

        $layout = $this->layout($layoutId);
        $now = $this->contentOf($layoutId);

        if (! $layout instanceof Layout || $now === null) {
            return new RestorableSectionData([], [(string) __('capell-layout-builder::history.layout_gone')]);
        }

        $reason = $this->whyLayoutStays($page, $layout);

        if ($reason !== null) {
            return new RestorableSectionData($now, $this->isSame($now, $state) ? [] : [$reason]);
        }

        $recorded = $this->widgetsOf($state);
        $today = array_column($this->widgets(ids: array_column($recorded, 'id')), null, 'id');
        $languages = Language::query()->withoutGlobalScopes()->pluck('id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all();
        $widgets = [];
        $notes = [];

        foreach ($recorded as $widget) {
            $current = $today[$widget['id']] ?? null;

            if ($current === null || $current['key'] !== $widget['key']) {
                $isInBin = $current === null && Widget::query()->withoutGlobalScopes()->whereNotNull('deleted_at')->whereKey($widget['id'])->where('key', $widget['key'])->exists();
                $notes[] = (string) __('capell-layout-builder::history.' . ($isInBin ? 'section_in_bin' : 'section_gone'), ['section' => WidgetNames::of($widget['key'])]);

                continue;
            }

            $widget['translations'] = array_values(array_filter($widget['translations'], static fn (array $words): bool => in_array($words['language_id'], $languages, true)));

            if ($this->isSame($widget, $current)) {
                $widgets[] = $current;

                continue;
            }

            $reason = $this->whyWidgetStays($layoutId, $widget);

            if ($reason !== null) {
                $widgets[] = $current;
                $notes[] = $reason;

                continue;
            }

            [$widget['pictures'], $arePicturesGone] = $this->picturesThatExist($widget, $current);
            $widgets[] = $widget;

            if ($arePicturesGone) {
                $notes[] = (string) __('capell-layout-builder::history.picture_gone', ['section' => WidgetNames::of($widget['key'])]);
            }
        }

        return new RestorableSectionData(['layout_id' => $layoutId, 'containers' => $this->text($state['containers'] ?? null), 'widgets' => $widgets], $notes);
    }

    #[Override]
    public function restore(Page $page, array $state): void
    {
        $layoutId = $this->layoutIdOf($state);

        // The words of another copy can come back without its layout. The sections of the layout it is on are not in the version.
        if ($layoutId === null || $layoutId !== (int) $page->layout_id) {
            return;
        }

        PageItemsLock::unlessBusy(fn () => DB::transaction(function () use ($page, $state, $layoutId): void {
            $layout = $this->layout($layoutId, isLocked: true);

            if (! $layout instanceof Layout) {
                return;
            }

            Widget::query()->withoutGlobalScopes()->whereKey(array_column($this->widgetsOf($state), 'id'))->lockForUpdate()->get(['id']);

            // Decided again now that nobody else can change it: another page can have started to use it since the preview.
            $target = $this->restorable($page, $state)->state;

            $this->withModelEvents(function () use ($layout, $target): void {
                $this->writeAreas($layout, $this->text($target['containers'] ?? null));

                foreach ($this->widgetsOf($target) as $widget) {
                    $this->writeWidget($widget);
                }
            });
        }));
    }

    /** @param  array<array-key, mixed>  $state */
    private function layoutIdOf(array $state): ?int
    {
        return is_numeric($state['layout_id'] ?? null) ? (int) $state['layout_id'] : null;
    }

    private function layout(int $layoutId, bool $isLocked = false): ?Layout
    {
        return Layout::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereKey($layoutId)
            ->when($isLocked, static fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /** @return ContentState|null null when there is no such layout */
    private function contentOf(int $layoutId): ?array
    {
        $layout = DB::table((new Layout)->getTable())->where('id', $layoutId)->whereNull('deleted_at')->first(['containers']);

        if ($layout === null) {
            return null;
        }

        $containers = $this->text($layout->containers);

        return ['layout_id' => $layoutId, 'containers' => $containers, 'widgets' => $this->widgets(keys: self::widgetKeysIn($containers))];
    }

    /**
     * @param  list<string>|null  $keys
     * @param  list<int>|null  $ids
     * @return list<WidgetState>
     */
    private function widgets(?array $keys = null, ?array $ids = null): array
    {
        $rows = DB::table((new Widget)->getTable())->whereNull('deleted_at')->where('workspace_id', 0)
            ->when($keys !== null, static fn ($query) => $query->whereIn('key', array_unique($keys ?? [])))
            ->when($ids !== null, static fn ($query) => $query->whereIn('id', $ids ?? []))
            ->orderBy('id')->get(['id', 'key', 'meta']);
        $type = (new Widget)->getMorphClass();
        $words = DB::table((new Translation)->getTable())->where('translatable_type', $type)->whereIn('translatable_id', $rows->pluck('id'))->whereNull('deleted_at')
            ->orderBy('language_id')->get(['translatable_id', 'language_id', 'title', 'content', 'meta'])->groupBy('translatable_id');
        $pictures = DB::table((new Media)->getTable())->where('model_type', $type)->whereIn('model_id', $rows->pluck('id'))->whereNull('deleted_at')
            ->orderBy('collection_name')->orderBy('order_column')->orderBy('id')->get(['id', 'model_id', 'collection_name'])->groupBy('model_id');
        $widgets = [];

        foreach ($rows as $row) {
            $widgets[] = [
                'id' => (int) $row->id,
                'key' => (string) $row->key,
                'meta' => $this->text($row->meta),
                'translations' => array_values(($words[$row->id] ?? collect())->map(fn (stdClass $translation): array => [
                    'language_id' => (int) $translation->language_id,
                    'title' => $this->text($translation->title),
                    'content' => $this->text($translation->content),
                    'meta' => $this->text($translation->meta),
                ])->all()),
                'pictures' => ($pictures[$row->id] ?? collect())->groupBy('collection_name')
                    ->map(static fn ($media): array => array_values($media->map(static fn (stdClass $picture): string => self::pictureName((int) $picture->id))->all()))->all(),
            ];
        }

        return $widgets;
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return list<WidgetState>
     */
    private function widgetsOf(array $state): array
    {
        $widgets = [];

        foreach (is_array($state['widgets'] ?? null) ? $state['widgets'] : [] as $widget) {
            if (! is_array($widget) || ! is_numeric($widget['id'] ?? null) || ! is_string($widget['key'] ?? null)) {
                continue;
            }

            $translations = [];
            $pictures = [];

            foreach (is_array($widget['translations'] ?? null) ? $widget['translations'] : [] as $words) {
                if (is_array($words) && is_numeric($words['language_id'] ?? null)) {
                    $translations[] = [
                        'language_id' => (int) $words['language_id'],
                        'title' => $this->text($words['title'] ?? null),
                        'content' => $this->text($words['content'] ?? null),
                        'meta' => $this->text($words['meta'] ?? null),
                    ];
                }
            }

            foreach (is_array($widget['pictures'] ?? null) ? $widget['pictures'] : [] as $collection => $names) {
                $pictures[(string) $collection] = array_values(array_filter(is_array($names) ? $names : [], is_string(...)));
            }

            ksort($pictures);
            $widgets[] = ['id' => (int) $widget['id'], 'key' => $widget['key'], 'meta' => $this->text($widget['meta'] ?? null), 'translations' => $translations, 'pictures' => $pictures];
        }

        return $widgets;
    }

    private function text(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $one
     * @param  array<array-key, mixed>  $other
     */
    private function isSame(array $one, array $other): bool
    {
        return StoredJson::same($one, $other);
    }

    private function whyLayoutStays(Page $page, Layout $layout): ?string
    {
        $others = $this->sharing->otherPages($page, [$layout->id]);

        if ($others > 0) {
            return trans_choice('capell-layout-builder::history.layout_stays', $others + 1);
        }

        // A draft shows the same layout as its published page, so putting it back would change that page without a publish.
        if (PageReviewGuard::isStagedCopy($page) && DB::table($page->getTable())->where('uuid', $page->uuid)->where('workspace_id', 0)
            ->whereNull('deleted_at')->where('layout_id', $layout->getKey())->exists()) {
            return (string) __('capell-layout-builder::history.published_layout_stays');
        }

        $actor = auth()->user();
        $isRefused = $actor !== null && (! PageLayoutEditAccess::allows($actor, $page, $layout) || LayoutReviewGuard::requiresReview($actor, $layout));

        return $isRefused ? (string) __('capell-layout-builder::history.layout_not_yours') : null;
    }

    /** @param  WidgetState  $widget */
    private function whyWidgetStays(int $layoutId, array $widget): ?string
    {
        $name = ['section' => WidgetNames::of($widget['key'])];

        if ($this->sharing->otherLayouts($layoutId, $widget['key']) !== []) {
            return (string) __('capell-layout-builder::history.section_stays', $name);
        }

        $actor = auth()->user();
        $model = Widget::query()->withoutGlobalScopes()->find($widget['id']);

        return $actor !== null && $model instanceof Widget && ! SharedWidgetAccess::canChange($actor, $model)
            ? (string) __('capell-layout-builder::history.section_not_yours', $name)
            : null;
    }

    /**
     * The pictures of a version, with today's in place of those whose record is gone for good.
     *
     * @param  WidgetState  $widget
     * @param  WidgetState  $current
     * @return array{array<string, list<string>>, bool}
     */
    private function picturesThatExist(array $widget, array $current): array
    {
        $kept = $this->pictures($widget['id'])->map(static fn (Media $media): string => self::pictureName($media->id))->all();
        $areGone = false;
        $pictures = $widget['pictures'];

        foreach ($pictures as $collection => $names) {
            if (array_diff($names, $kept) !== []) {
                $areGone = true;
                $pictures[$collection] = $current['pictures'][$collection] ?? [];
            }
        }

        return [array_filter($pictures), $areGone];
    }

    /** @return Collection<int, Media> also those in the trash */
    private function pictures(int $widgetId): Collection
    {
        return Media::query()->withoutGlobalScopes()->where('model_type', (new Widget)->getMorphClass())->where('model_id', $widgetId)->get()->toBase();
    }

    /**
     * A restore of a page runs with model events off. A layout and its widgets are written the way the editor writes them, so
     * that the items on the page move along with their widget and what visitors were served is cleared.
     *
     * @param  Closure(): void  $write
     */
    private function withModelEvents(Closure $write): void
    {
        $silenced = Model::getEventDispatcher();
        Model::setEventDispatcher(resolve(Dispatcher::class));

        try {
            $write();
        } finally {
            $silenced instanceof Dispatcher ? Model::setEventDispatcher($silenced) : Model::unsetEventDispatcher();
        }
    }

    private function writeAreas(Layout $layout, ?string $containers): void
    {
        if ($layout->getRawOriginal('containers') === $containers) {
            return;
        }

        $layout->setRawAttributes([...$layout->getAttributes(), 'containers' => $containers]);
        $layout->save();
        DB::table($layout->getTable())->where('id', $layout->getKey())->update(['containers' => $containers]);
    }

    /** @param  WidgetState  $state */
    private function writeWidget(array $state): void
    {
        $widget = Widget::query()->withoutGlobalScopes()->findOrFail($state['id']);
        $current = $this->widgets(ids: [$state['id']])[0] ?? null;

        if ($current === null || $this->isSame($current, $state)) {
            return;
        }

        if ($current['meta'] !== $state['meta']) {
            $widget->setRawAttributes([...$widget->getAttributes(), 'meta' => $state['meta']]);
            $widget->save();
            DB::table($widget->getTable())->where('id', $widget->getKey())->update(['meta' => $state['meta']]);
        }

        $this->writeWords($widget, $state['translations']);
        $this->writePictures($widget, array_merge(...array_values($state['pictures'])));
    }

    /** @param  list<array{language_id: int, title: string|null, content: string|null, meta: string|null}>  $words */
    private function writeWords(Widget $widget, array $words): void
    {
        $translations = Translation::query()->withoutGlobalScopes()
            ->where('translatable_type', $widget->getMorphClass())->where('translatable_id', $widget->getKey())
            ->get()->keyBy('language_id');

        foreach ($words as $row) {
            $translation = $translations->pull($row['language_id']) ?? new Translation;
            $translation->setRawAttributes([...$translation->getAttributes(), ...$row, 'translatable_type' => $widget->getMorphClass(), 'translatable_id' => $widget->getKey()]);

            if (! $translation->exists || $translation->trashed() || $translation->isDirty()) {
                $translation->trashed() ? $translation->restore() : $translation->save();
                DB::table($translation->getTable())->where('id', $translation->getKey())->update($row);
            }
        }

        $translations->reject(static fn (Translation $added): bool => $added->trashed())->each(static fn (Translation $added): ?bool => $added->delete());
    }

    /**
     * A picture that was replaced comes back from the trash, and the one that replaced it goes there. No file is deleted.
     *
     * @param  list<string>  $names
     */
    private function writePictures(Widget $widget, array $names): void
    {
        foreach ($this->pictures($widget->id) as $picture) {
            $isRecorded = in_array(self::pictureName($picture->id), $names, true);

            match (true) {
                $isRecorded && $picture->trashed() => $picture->restore(),
                ! $isRecorded && ! $picture->trashed() => $picture->delete(),
                default => null,
            };
        }
    }
}
