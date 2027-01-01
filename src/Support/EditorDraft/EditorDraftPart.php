<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\EditorDraft;

use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Admin\Support\Pages\PageLayoutEditAccess;
use Capell\Admin\Support\SiteScope;
use Capell\ContentSections\Models\Section;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PageDrafts\PageDraftParts;
use Capell\LayoutBuilder\Actions\CreateLayoutPresetSyncRunAction;
use Capell\LayoutBuilder\Actions\InvalidateLayoutPreviewImageAction;
use Capell\LayoutBuilder\Actions\SyncLayoutPresetUsagesAction;
use Capell\LayoutBuilder\Enums\LayoutPresetMode;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentAccess;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentFields;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Capell\LayoutBuilder\Support\Rollback\LayoutContentSharing;
use Capell\LayoutBuilder\Support\SharedWidgetAccess;
use Capell\LayoutBuilder\Support\WidgetItemAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Override;
use Spatie\MediaLibrary\Conversions\FileManipulator;

/**
 * What the visual editor changed on a page: its layout, the widgets in it, their items, words and pictures, and the heading
 * a Hero shows.
 *
 * @phpstan-import-type Row from EditorDraftRows
 * @phpstan-import-type Rows from EditorDraftRows
 * @phpstan-import-type Change from EditorDraftRows
 * @phpstan-import-type Changes from EditorDraftRows
 * @phpstan-import-type Words from EditorDraftHeadline
 */
final class EditorDraftPart implements PageDraftPart
{
    public const string KEY = 'editor';

    /** @var Words what was live when the draft was compared with it */
    private array $headlineSeen = [];

    public function __construct(private readonly LayoutContentSharing $sharing) {}

    #[Override]
    public function key(): string
    {
        return self::KEY;
    }

    #[Override]
    public function name(): string
    {
        return (string) __('capell-layout-builder::message.draft_part');
    }

    /**
     * What this draft changes, in words for people.
     *
     * @param  array<array-key, mixed>|null  $part
     * @return list<string>
     */
    public function changes(?array $part): array
    {
        $rows = EditorDraftWorld::rowsIn($part);
        $named = EditorDraftRows::named($rows);
        $names = [];

        foreach (EditorDraftWorld::headlineIn($part) as $words) {
            array_push($names, ...array_map($this->nameOfWords(...), array_keys($words)));
        }

        foreach ($rows as $class => $changes) {
            foreach ($changes as $id => $change) {
                $names[] = $this->belongsTo($class, $id, $named[$class][$id] ?? null, $change, $rows)['name'];
            }
        }

        return array_values(array_unique($names));
    }

    #[Override]
    public function changedSince(Model $record, array $part): array
    {
        $rows = EditorDraftWorld::rowsIn($part);
        $live = EditorDraftRows::named($rows, lock: true);
        $changed = [];

        if ($this->changesAnotherLayout($rows, $record)) {
            $changed['layout-' . $this->numberIn($record->getAttribute('layout_id'))] = (string) __('capell-layout-builder::message.draft_layout_replaced');
        }

        foreach ($rows as $class => $changes) {
            foreach ($changes as $id => $change) {
                $row = $live[$class][$id] ?? null;

                if (! $this->isOnAnotherPage($class, $change, $row, $record) && EditorDraftRows::isOvertaken($change, $row)) {
                    // Another change after this one was accepted has another key, and is asked about again.
                    $changed[$class . '-' . $id . '-' . hash('xxh128', serialize($row))] = $this->belongsTo($class, $id, $row, $change, $rows)['name'];
                }

                $replaced = $class === WidgetAsset::class ? $this->replacedItem($id, $row, $change, $rows) : null;

                if ($replaced !== null) {
                    $changed[$class . '-' . $id . '-' . $replaced] = $this->belongsTo($class, $id, $row, $change, $rows)['name'];
                }
            }
        }

        $this->headlineSeen = $record instanceof Page ? EditorDraftHeadline::of($record, lock: true) : [];

        foreach (EditorDraftWorld::headlineIn($part) as $id => $words) {
            foreach ($words as $key => $change) {
                $now = $this->headlineSeen[$id][$key] ?? null;
                $typed = $record instanceof Page ? $this->typedInThePageForm($record, $id, $key, $change['was']) : $change['was'];

                foreach ([$now, $typed] as $other) {
                    if (! PageFormChanges::isSame($other, $change['was']) && ! PageFormChanges::isSame($other, $change['now'])) {
                        $changed['heading-' . $id . '-' . hash('xxh128', serialize($other))] = $this->nameOfWords($key);
                    }
                }
            }
        }

        return $changed;
    }

    #[Override]
    public function otherPages(Model $record, array $part): array
    {
        if (! $record instanceof Page) {
            return [];
        }

        $rows = EditorDraftWorld::rowsIn($part);
        $named = EditorDraftRows::named($rows);
        $layout = $this->numberIn($part['layout'] ?? null);
        $layouts = isset($rows[Layout::class]) ? [$layout] : [];
        $widgets = [];
        $pages = [];

        foreach (array_diff_key($rows, [Layout::class => true, LayoutPreset::class => true]) as $class => $changes) {
            foreach ($changes as $id => $change) {
                $row = $named[$class][$id] ?? null;

                // An item of this page alone shows nowhere else, whatever its widget does.
                if ($class !== WidgetAsset::class || ($row['pageable_id'] ?? null) === null) {
                    ['class' => $owner, 'id' => $ownerId] = $this->belongsTo($class, $id, $row, $change, $rows);
                    $placed = $owner === Widget::class ? [] : WidgetAsset::query()->withoutGlobalScopes()->where('workspace_id', 0)
                        ->whereIn('asset_type', [$owner, (new $owner)->getMorphClass()])->where('asset_id', $ownerId)->get();
                    $widgets[] = $owner === Widget::class ? $ownerId : null;

                    foreach ($placed as $item) {
                        $item->pageable_id === null ? $widgets[] = $item->widget_id : $pages[] = $item->pageable_id;
                    }
                }
            }
        }

        foreach (Widget::query()->withoutGlobalScopes()->whereKey(array_filter($widgets))->get() as $widget) {
            $layouts = [...$layouts, $layout, ...$this->sharing->otherLayouts($layout, $widget->key)];
        }

        $others = Page::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('uuid', '!=', $record->uuid)
            ->where(static fn (Builder $shown): Builder => $shown->whereIn('layout_id', $layouts)->orWhereIn('id', $pages))
            ->orderBy('name')->get(['id', 'name', 'site_id']);

        return $this->namesForThisPerson($others);
    }

    #[Override]
    public function publish(Model $record, array $part, Authenticatable $actor): void
    {
        $rows = $this->withoutAnotherLayout(EditorDraftWorld::rowsIn($part), $record);

        $this->authorise($rows, $actor, $record);
        $items = EditorDraftRows::named([WidgetAsset::class => $rows[WidgetAsset::class] ?? []])[WidgetAsset::class] ?? [];
        $pictures = [];

        foreach ($rows as $class => $changes) {
            if ($class === WidgetAsset::class) {
                // Saving the layout moved them already, by what the areas look like. The draft knows which widget each came from.
                EditorDraftRows::put($changes, $items);
                WidgetAsset::query()->withoutGlobalScopes()->whereKey(array_keys($changes))->get()->each(static fn (WidgetAsset $item): bool => $item->touch());

                continue;
            }

            foreach ($changes as $id => $change) {
                $written = $this->write($class, $id, $change);

                if ($written instanceof Media && isset($change['was']['model_id'])) {
                    $pictures[] = $written;
                }

                if ($written instanceof LayoutPreset && $written->mode === LayoutPresetMode::Linked) {
                    CreateLayoutPresetSyncRunAction::run($written, initiatedBy: is_numeric($actor->getAuthIdentifier()) ? (int) $actor->getAuthIdentifier() : null);
                }
            }
        }

        if ($record instanceof Page) {
            $this->publishHeadline($record, $part);
        }

        DB::afterCommit(static function () use ($pictures): void {
            // Their sizes depend on what they belong to, which is known from now on.
            foreach ($pictures as $picture) {
                resolve(FileManipulator::class)->createDerivedFiles($picture->refresh());
            }
        });

        if (isset($rows[Layout::class]) || isset($rows[Widget::class])) {
            $layout = Layout::query()->withoutGlobalScopes()->find($part['layout']);

            if ($layout instanceof Layout) {
                SyncLayoutPresetUsagesAction::run($layout);
                DB::afterCommit(static fn (): bool => InvalidateLayoutPreviewImageAction::run($layout));
            }
        }

        if ($record instanceof Page) {
            PageSavedAction::run($record->fresh() ?? $record);
        }
    }

    /**
     * Somebody who works on one site reads that pages of another site change too, and not what those are called.
     *
     * @param  Collection<int, Page>  $pages
     * @return list<string>
     */
    private function namesForThisPerson(Collection $pages): array
    {
        $actor = auth()->user();
        $isOpen = [];

        foreach (Site::query()->withoutGlobalScopes()->whereKey($pages->pluck('site_id')->unique()->all())->get() as $site) {
            $isOpen[$site->id] = $actor !== null && SiteScope::actorCanUseSite($actor, $site);
        }

        $known = $pages->filter(static fn (Page $page): bool => $isOpen[$page->site_id] ?? false);
        $elsewhere = $pages->count() - $known->count();
        $names = array_filter($known->pluck('name')->all(), is_string(...));

        if ($elsewhere > 0) {
            // First, because a long list of names is cut short.
            array_unshift($names, trans_choice('capell-layout-builder::message.pages_of_another_site', $elsewhere, ['count' => $elsewhere]));
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  class-string<Model>  $class
     * @param  Change  $change
     */
    private function write(string $class, int $id, array $change): ?Model
    {
        $stored = $class::query()->withoutGlobalScopes()->lockForUpdate()->find($id);

        if ($change['now'] === null) {
            $stored?->forceDelete();

            return null;
        }

        // A row that is gone was accepted as such by whoever chose to publish: there is nothing left to change.
        if (! $stored instanceof Model && $change['was'] !== null) {
            return null;
        }

        $now = array_diff_key($change['now'], array_flip(EditorDraftRows::FOLLOWS));

        if ($stored instanceof Media && ($now['deleted_at'] ?? null) !== null) {
            // Visitors saw it until now, so its days in the bin begin now.
            $now['deleted_at'] = $stored->freshTimestampString();
        }

        $model = $stored ?? new $class;
        $model->setRawAttributes([...$model->getAttributes(), ...$now]);
        $model->save();

        return $model;
    }

    /**
     * Another item that stands where this one goes, when it has settings or pictures that would be lost.
     *
     * @param  Row|null  $live
     * @param  Change  $change
     * @param  Changes  $rows
     * @return string|null a key that changes when somebody changes that item again
     */
    private function replacedItem(int $id, ?array $live, array $change, array $rows): ?string
    {
        if ($change['now'] === null || ($live === null && $change['was'] !== null)) {
            return null;
        }

        $item = [...($live ?? []), ...$change['now']];
        $other = EditorDraftRows::inTheWay($item, array_keys($rows[WidgetAsset::class] ?? []));

        if ($other === null) {
            return null;
        }

        $types = WidgetItemAccess::typeNames(new WidgetAsset);
        $pictures = Media::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereIn('model_type', $types)->where('model_id', $other['id'])
            ->orderBy('id')->get()->map(static fn (Media $picture): array => [$picture->id, $picture->name, $picture->updated_at?->toJSON()])->all();
        $isWithPictures = $pictures !== [] || array_any(
            $rows[Media::class] ?? [],
            static fn (array $picture): bool => in_array($picture['now']['model_type'] ?? null, $types, true) && (int) ($picture['now']['model_id'] ?? 0) === $id,
        );
        $settings = static fn (array $row): array => is_string($row['meta'] ?? null) ? (array) json_decode($row['meta'], true) : [];

        return $isWithPictures || $settings($item) !== $settings($other) ? hash('xxh128', serialize([$other, $pictures])) : null;
    }

    /** @param  Changes  $rows */
    private function authorise(array $rows, Authenticatable $actor, Model $page): void
    {
        $layout = Layout::query()->withoutGlobalScopes()->find($this->numberIn($page->getAttribute('layout_id')));
        $mayArrange = PageLayoutEditAccess::allows($actor, $page, $layout);
        $mayEditContent = WidgetContentAccess::allows($actor, $page, $layout);
        $beyondContent = $this->owners($rows, beyondContent: true);

        foreach ($this->owners($rows) as $class => $ids) {
            foreach (EditorDraftRows::isItem($class) || in_array($class, [Layout::class, Widget::class, LayoutPreset::class], true) ? $class::query()->withoutGlobalScopes()->whereKey($ids)->get() : [] as $record) {
                match (true) {
                    $record instanceof Layout => LayoutReviewGuard::refuseUnreviewedChange($actor, $record),
                    $record instanceof LayoutPreset => LayoutReviewGuard::refuseUnreviewedPresetChange($actor, $record),
                    $record instanceof Widget => LayoutReviewGuard::refuseUnreviewedWidgetChange($actor, $record),
                    default => LayoutReviewGuard::refuseUnreviewedItemChange($actor, $record),
                };

                $byContentRight = $mayEditContent && ! in_array($this->numberIn($record->getKey()), $beyondContent[$class] ?? [], true);

                $isAllowed = match (true) {
                    $record instanceof Layout => $mayArrange,
                    $record instanceof Widget => ($mayArrange && SharedWidgetAccess::canChange($actor, $record)) || ($byContentRight && WidgetContentAccess::reachesOnlyOwnSites($actor, $record)),
                    EditorDraftRows::isItem($class) && (WidgetItemAccess::belongsToAnotherSitesPage($actor, $record) || $this->isInWidgetOfAnotherSite($actor, $record, $byContentRight)) => false,
                    $byContentRight && $record instanceof Section && WidgetContentAccess::allowsSection($actor, $record) => true,
                    Gate::getPolicyFor($record) === null => true,
                    default => Gate::forUser($actor)->allows('update', $record),
                };

                $name = $record->getAttribute('name');

                throw_unless($isAllowed, AuthorizationException::class, (string) __('capell-layout-builder::message.draft_not_yours_to_publish', ['name' => is_string($name) ? $name : Str::headline(class_basename($class))]));
            }
        }
    }

    /** An item that a widget shows on every page changes on each site that has the widget, as the item's own form says too. */
    private function isInWidgetOfAnotherSite(Authenticatable $actor, Model $item, bool $byContentRight): bool
    {
        $widgets = WidgetAsset::query()->withoutGlobalScopes()->where('workspace_id', 0)
            ->whereNull(['pageable_type', 'pageable_id'])
            ->whereIn('asset_type', WidgetItemAccess::typeNames($item))
            ->where('asset_id', $item->getKey())
            ->pluck('widget_id')
            ->all();

        return Widget::query()->withoutGlobalScopes()->whereKey($widgets)->get()
            ->contains(static fn (Widget $widget): bool => ! ($byContentRight ? WidgetContentAccess::reachesOnlyOwnSites($actor, $widget) : SharedWidgetAccess::reachesOnlyOwnSites($actor, $widget)));
    }

    /**
     * What somebody has to be allowed to change to publish this. Words, a picture or an attachment count as the record that
     * has them, and an item that all pages share as its widget.
     *
     * @param  Changes  $rows
     * @param  bool  $beyondContent  only those with a change that takes more than the right to edit content
     * @return array<class-string<Model>, list<int>>
     */
    private function owners(array $rows, bool $beyondContent = false): array
    {
        $named = EditorDraftRows::named($rows);
        $owners = [];

        foreach ($rows as $class => $changes) {
            foreach ($changes as $id => $change) {
                $live = $named[$class][$id] ?? null;

                // A row that is gone from the live site is not written either.
                if (($beyondContent && $this->isContent($class, $id, $live, $change, $rows)) || ($live === null && $change['was'] !== null) || $this->isOfOnePage($class, $live, $change, $rows)) {
                    continue;
                }

                ['class' => $owner, 'id' => $ownerId] = $this->belongsTo($class, $id, $live, $change, $rows);
                $owners[$owner][] = $ownerId;
            }
        }

        return $owners;
    }

    /**
     * Whether a change is one of words, pictures or links and nothing else. It is compared with the live row, which is what
     * publishing replaces. What is not known here is not content.
     *
     * @param  class-string<Model>  $class
     * @param  Row|null  $live
     * @param  Change  $change
     * @param  Changes  $rows
     */
    private function isContent(string $class, int $id, ?array $live, array $change, array $rows): bool
    {
        $after = [...($live ?? []), ...($change['now'] ?? [])];
        $changed = array_keys(array_diff_assoc(array_diff_key($change['now'] ?? [], array_flip(EditorDraftRows::FOLLOWS)), $live ?? []));
        $stays = static fn (string ...$columns): bool => $live === null || array_intersect($changed, $columns) === [];

        if ($class === Widget::class) {
            $widget = Widget::query()->withoutGlobalScopes()->find($id);
            $meta = static fn (mixed $stored): array => is_string($stored) ? (array) json_decode($stored, true) : [];

            return $widget instanceof Widget && $live !== null && $change['now'] !== null && array_diff($changed, ['meta']) === []
                && WidgetContentFields::areAllThatDiffers($widget, $meta($live['meta'] ?? null), $meta($after['meta'] ?? null));
        }

        [$owner, $ownerId] = match ($class) {
            Translation::class => [$after['translatable_type'] ?? null, $after['translatable_id'] ?? null],
            Media::class => [$after['model_type'] ?? null, null],
            default => [null, null],
        };
        $owner = is_string($owner) ? Relation::getMorphedModel($owner) ?? $owner : null;

        if ($class === Translation::class && $owner === Media::class) {
            $id = $this->numberIn($ownerId);
            $picture = EditorDraftRows::named([Media::class => [$id => []]])[Media::class][$id] ?? null;

            // The words of a picture are as open as the picture.
            return $stays('translatable_type', 'translatable_id') && $this->isContent(Media::class, $id, $picture, $rows[Media::class][$id] ?? ['was' => [], 'now' => []], $rows);
        }

        return match ($class) {
            Translation::class => in_array($owner, [Widget::class, Section::class], true) && $stays('translatable_type', 'translatable_id'),
            // A background is part of the look.
            // A new picture is kept with the draft until it goes live.
            Media::class => in_array($owner, [Widget::class, Section::class], true) && ($after['collection_name'] ?? null) === MediaCollectionEnum::Image->value
                && ($stays('model_type', 'model_id', 'collection_name') || in_array($live['model_type'] ?? null, [EditorDraftRows::typeOf(PageDraft::class), PageDraft::class], true)),
            default => false,
        };
    }

    /**
     * An item of one page alone changes nothing in its widget, and neither do its pictures and their words.
     *
     * @param  class-string<Model>  $class
     * @param  Row|null  $live
     * @param  Change  $change
     * @param  Changes  $rows
     */
    private function isOfOnePage(string $class, ?array $live, array $change, array $rows): bool
    {
        $after = [...($live ?? []), ...($change['now'] ?? [])];

        if ($class === WidgetAsset::class) {
            return ($live === null || $live['pageable_id'] !== null) && ($after['pageable_id'] ?? null) !== null;
        }

        [$owner, $ownerId] = match ($class) {
            Translation::class => [$after['translatable_type'] ?? null, $after['translatable_id'] ?? null],
            Media::class => [$after['model_type'] ?? null, $after['model_id'] ?? null],
            default => [null, null],
        };
        $owner = is_string($owner) ? Relation::getMorphedModel($owner) ?? $owner : null;

        if (! in_array($owner, [Media::class, WidgetAsset::class], true) || ! is_numeric($ownerId)) {
            return false;
        }

        $ownerId = (int) $ownerId;

        return $this->isOfOnePage($owner, EditorDraftRows::named([$owner => [$ownerId => []]])[$owner][$ownerId] ?? null, $rows[$owner][$ownerId] ?? ['was' => [], 'now' => []], $rows);
    }

    /** @param  array<array-key, mixed>  $part */
    private function publishHeadline(Page $page, array $part): void
    {
        $isFormOpen = resolve(PageDraftParts::class)->isWrittenByItsEditor(PageFormDraftPart::KEY);

        foreach (EditorDraftWorld::headlineIn($part) as $id => $words) {
            $translation = $page->translations()->whereKey($id)->lockForUpdate()->first();

            if (! $translation instanceof Translation) {
                continue;
            }

            $meta = is_array($translation->meta) ? $translation->meta : [];
            $columns = [];

            foreach ($words as $key => $change) {
                $path = EditorDraftHeadline::path($key);

                // The page form had these words, so what it says is the newest: it is open and has just written them, or somebody
                // put the old ones back in it.
                if (isset($change['inForm']) && ($isFormOpen || EditorDraftHeadline::isSetBack($change, $this->typedInThePageForm($page, $id, $key, $change['now'])))) {
                    continue;
                }

                $live = data_get($translation, $path);

                // The page form was written first, and somebody typed another text in it just now: that is the newest.
                if ($live === $change['was'] || $live === ($this->headlineSeen[$id][$key] ?? null)) {
                    if (str_starts_with($path, 'meta.')) {
                        $meta[Str::after($path, 'meta.')] = $change['now'];
                    } else {
                        $columns[$path] = $change['now'];
                    }
                }

                $this->putInThePageForm($page, $id, $path, $change['now']);
            }

            $translation->fill([...$columns, 'meta' => $meta])->save();
        }
    }

    private function nameOfWords(string $key): string
    {
        return (string) (in_array($key, EditorDraftHeadline::TEXT, true) ? __('capell-layout-builder::message.draft_text') : __('capell-layout-builder::message.draft_heading'));
    }

    /** The words in the page form's part of the draft, or this when the form has none. */
    private function typedInThePageForm(Page $page, int $translationId, string $key, mixed $default): mixed
    {
        return data_get(PageDraft::of($page)?->part(PageFormDraftPart::KEY), sprintf('translations.record-%d.%s', $translationId, EditorDraftHeadline::path($key)), $default);
    }

    /** The page form is written after this, with every word it was opened on. */
    private function putInThePageForm(Page $page, int $translationId, string $path, mixed $words): void
    {
        $draft = PageDraft::of($page, lock: true);
        $form = $draft?->part(PageFormDraftPart::KEY);
        $path = sprintf('translations.record-%d.%s', $translationId, $path);

        if ($draft instanceof PageDraft && $form !== null && data_get($form, $path) !== null) {
            data_set($form, $path, EditorDraftHeadline::asKept(data_get($form, $path), $words));
            $draft->forceFill(['parts' => [...$draft->parts, PageFormDraftPart::KEY => $form]])->save();
        }
    }

    /**
     * What people know a row as: a picture or a text is part of the widget or the item that has it.
     *
     * @param  class-string<Model>  $class
     * @param  Row|null  $row
     * @param  Change  $change
     * @param  Changes  $rows  the draft, which may be the only place that has the widget or the item
     * @return array{class: class-string<Model>, id: int, name: string}
     */
    private function belongsTo(string $class, int $id, ?array $row, array $change, array $rows): array
    {
        $row = [...($row ?? $change['was'] ?? []), ...($change['now'] ?? [])];
        [$owner, $ownerId] = match ($class) {
            Translation::class => [$row['translatable_type'] ?? null, $row['translatable_id'] ?? null],
            Media::class => [$row['model_type'] ?? null, $row['model_id'] ?? null],
            AssetAttachment::class => [$row['related_type'] ?? null, $row['related_id'] ?? null],
            WidgetAsset::class => [Widget::class, $row['widget_id'] ?? null],
            default => [null, null],
        };
        $owner = is_string($owner) ? Relation::getMorphedModel($owner) ?? $owner : null;

        if ($owner !== null && is_a($owner, Model::class, true) && is_numeric($ownerId)) {
            $ownerId = (int) $ownerId;

            return $this->belongsTo($owner, $ownerId, EditorDraftRows::named([$owner => [$ownerId => []]])[$owner][$ownerId] ?? null, $rows[$owner][$ownerId] ?? ['was' => [], 'now' => []], $rows);
        }

        $name = $class === Layout::class || $class === LayoutPreset::class ? __('capell-layout-builder::message.draft_layout') : $row['name'] ?? null;

        return ['class' => $class, 'id' => $id, 'name' => is_string($name) && $name !== '' ? $name : Str::headline(class_basename($class))];
    }

    /**
     * An item another page has of its own only moves along with its widget. Nobody typed over anything.
     *
     * @param  class-string<Model>  $class
     * @param  Change  $change
     * @param  Row|null  $row
     */
    private function isOnAnotherPage(string $class, array $change, ?array $row, Model $record): bool
    {
        if ($class !== WidgetAsset::class || $change['was'] === null || $change['now'] === null) {
            return false;
        }

        return $row === null
            ? ! array_key_exists('pageable_id', $change['was'])
            : $row['pageable_id'] !== null && ($row['pageable_type'] !== $record->getMorphClass() || (int) $row['pageable_id'] !== $this->numberIn($record->getKey()));
    }

    /** @param  Changes  $rows */
    private function changesAnotherLayout(array $rows, Model $record): bool
    {
        return array_diff_key($rows[Layout::class] ?? [], [$this->numberIn($record->getAttribute('layout_id')) => true]) !== [];
    }

    /**
     * Whoever chose to publish was told that the page is on another layout: the old one stays as it is. So do the places of
     * the items that moved along with it, or they would be in an area where their page does not show them.
     *
     * @param  Changes  $rows
     * @return Changes
     */
    private function withoutAnotherLayout(array $rows, Model $record): array
    {
        if (! $this->changesAnotherLayout($rows, $record)) {
            return $rows;
        }

        $layoutId = $this->numberIn($record->getAttribute('layout_id'));
        $rows[Layout::class] = array_intersect_key($rows[Layout::class] ?? [], [$layoutId => true]);
        $items = EditorDraftRows::named([WidgetAsset::class => $rows[WidgetAsset::class] ?? []])[WidgetAsset::class] ?? [];

        foreach ($rows[WidgetAsset::class] ?? [] as $id => $change) {
            $item = $items[$id] ?? null;

            if ($item === null || $item['pageable_id'] === null || $change['was'] === null || $change['now'] === null) {
                continue;
            }

            if ($this->isOnAnotherPage(WidgetAsset::class, $change, $item, $record)) {
                $isLeftOut = $this->layoutOfPageWith($item) !== $layoutId;
            } else {
                // What the draft says about places on the layout the page has now stays.
                $place = $rows[Layout::class] === [] ? ['widget_id' => true, 'container' => true, 'occurrence' => true] : [];
                $change = ['was' => array_diff_key($change['was'], $place), 'now' => array_diff_key($change['now'], $place)];
                $rows[WidgetAsset::class][$id] = $change;
                $isLeftOut = array_diff_key($change['now'], array_flip(EditorDraftRows::FOLLOWS)) === [];
            }

            if ($isLeftOut) {
                unset($rows[WidgetAsset::class][$id]);
            }
        }

        return array_filter($rows);
    }

    /** @param  Row  $item */
    private function layoutOfPageWith(array $item): int
    {
        $type = $item['pageable_type'] ?? null;
        $class = is_string($type) ? Relation::getMorphedModel($type) ?? $type : null;

        return $class !== null && is_a($class, Model::class, true)
            ? $this->numberIn(DB::table((new $class)->getTable())->where('id', $item['pageable_id'] ?? null)->value('layout_id'))
            : 0;
    }

    private function numberIn(mixed $id): int
    {
        return is_numeric($id) ? (int) $id : 0;
    }
}
