<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Bridges\PublishingStudio;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Actions\CopyItemPicturesAction;
use Capell\LayoutBuilder\Actions\FinishCopiedPicturesAction;
use Capell\LayoutBuilder\Bridges\HtmlCache\LayoutBuilderHtmlCacheBridge;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\ItemPictureUse;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\Support\RecordUuidResolver;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceRegistry;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Keeps what someone types in an item's form as a draft of that item, so visitors see it only once it is
 * published. Without Publishing Studio, or with its workspaces switched off, the form saves the item itself.
 */
final class WidgetItemDraftBridge
{
    /**
     * Clears the stored pages of a widget whose items a publish or rollback moved. That happens without model events, and
     * a page stored while its item was missing was recorded against the widget only.
     */
    public static function clearPagesWhenItemsMove(): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return;
        }

        Event::listen('capell.references-moved: widget_assets', static function (array $itemIds): void {
            Widget::query()->withoutGlobalScopes()
                ->whereIn('id', WidgetAsset::query()->withoutGlobalScopes()->whereKey($itemIds)->select('widget_id'))
                ->get()->each(LayoutBuilderHtmlCacheBridge::clearForModelAfterCommit(...));
        });
    }

    /**
     * A page's draft starts with its own copy of the items on the page. The pictures an item has of its own are copied with
     * it, and go when the draft is discarded.
     */
    public static function copyPicturesWithDraftItems(): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return;
        }

        Event::listen('capell.references-copied: widget_assets', self::copyPictures(...));

        // A file that could not be copied then is tried again, because without it the live page would lose the picture.
        Event::listen('capell.references-publishing: widget_assets', static fn (array $itemIds) => FinishCopiedPicturesAction::run(array_values($itemIds), mustFinish: true));

        Event::listen('capell.references-discarding: widget_assets', static function (array $itemIds): void {
            $pictures = WidgetAsset::query()->withoutGlobalScopes()->whereKey($itemIds)->get()
                ->flatMap(static fn (WidgetAsset $item): Collection => $item->media()->withoutGlobalScopes()->get())
                ->reject(static fn (Model $picture): bool => $picture instanceof Media && ItemPictureUse::isUsedOutside($picture, array_values($itemIds)));

            // A file cannot be put back when the transaction fails.
            DB::afterCommit(static fn (): mixed => WorkspaceContext::runWith(null, static fn () => $pictures->each(static fn (Model $picture): ?bool => $picture->forceDelete())));
        });
    }

    /**
     * Gives copied items their own copies of the pictures. They are as live as the item itself, so a draft shows them
     * inside its workspace and outside it.
     *
     * @param  array<int, int>  $copies  the id of each copy, by the id of the item it was made from
     */
    public static function copyPictures(array $copies): void
    {
        $items = WidgetAsset::query()->withoutGlobalScopes()->whereKey([...array_keys($copies), ...$copies])->get()->keyBy('id');

        self::outsideWorkspaces(static function () use ($copies, $items): void {
            foreach ($copies as $sourceId => $copyId) {
                $copy = $items->get($copyId);

                if ($copy instanceof WidgetAsset) {
                    // An item that went with an earlier version of the page left its pictures behind.
                    CopyItemPicturesAction::run($items->get($sourceId) ?? new WidgetAsset()->forceFill(['id' => $sourceId]), $copy);
                }
            }
        });

        DB::afterCommit(static fn () => self::outsideWorkspaces(static fn () => FinishCopiedPicturesAction::run(array_values($copies))));
    }

    /**
     * Which of these items a page's draft may not take over as they are, because they have pictures. Those can be the live
     * page's, and what a draft has is removed with it.
     *
     * @param  list<int>  $itemIds
     * @return list<int>
     */
    public static function itemsToCopyIntoDraft(Page $page, array $itemIds): array
    {
        if ($itemIds === [] || self::workspaceIdOf($page) === 0) {
            return [];
        }

        $item = new WidgetAsset;

        return array_values($item->getMediaModel()::query()->withoutGlobalScopes()
            ->where('model_type', $item->getMorphClass())
            ->whereIn('model_id', $itemIds)
            // The pictures that are copied. One made in a workspace stays with the item it is on.
            ->where('workspace_id', 0)
            ->whereNull('deleted_at')
            ->get(['id', 'model_id'])
            ->map(static fn (Media $picture): int => (int) $picture->model_id)
            ->unique()
            ->all());
    }

    /**
     * Whether a save goes to the draft of the workspace this person has open, while the page itself is the live one. Items
     * are stored with the page, so they have no draft to go to.
     */
    public static function savesLivePageToWorkspace(?Model $page): bool
    {
        return CapellCore::isPackageAvailable('capell-app/publishing-studio')
            && WorkspaceContext::current() instanceof Workspace
            && (! $page instanceof Model || self::workspaceIdOf($page) === 0);
    }

    /** @param  class-string<Model>  $itemClass */
    public static function handles(string $itemClass): bool
    {
        // With workspaces switched off nobody can review or publish a draft, and the setting promises a live save.
        return CapellCore::isPackageAvailable('capell-app/publishing-studio')
            && self::canStoreDraftsOf($itemClass)
            && PublishingStudioSettings::workspacesEnabled();
    }

    public static function keepsDraftsOf(?Model $item): bool
    {
        // In the visual editor the item's words are part of the page's draft, so that all of it goes live together.
        return $item instanceof Model
            && ! resolve(EditorDraftWorld::class)->isOpen()
            && self::handles($item::class)
            && array_key_exists('workspace_id', $item->getAttributes());
    }

    /**
     * The draft of a live item that this person is still working on: the one in the workspace they have open, or
     * else the newest single-item draft they started that has not gone to review.
     */
    public static function openDraftOf(Model $item, ?Authenticatable $actor): ?Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        if (! $actor instanceof Authenticatable || ! self::keepsDraftsOf($item) || self::workspaceIdOf($item) !== 0) {
            return null;
        }

        $active = WorkspaceContext::current();
        $workspaces = $active instanceof Workspace
            ? Workspace::query()->whereKey($active->getKey())
            : Workspace::query()
                ->where('kind', WorkspaceKindEnum::SinglePageDraft->value)
                ->where('status', WorkspaceStatusEnum::Open->value)
                ->where('created_by', $actor->getAuthIdentifier());

        return self::newestDraftIn($item, $workspaces);
    }

    /** The newest draft of a live item, whoever started it, that has gone to review and is not published yet. */
    public static function draftInReviewOf(Model $item): ?Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        if (! self::keepsDraftsOf($item) || self::workspaceIdOf($item) !== 0) {
            return null;
        }

        return self::newestDraftIn($item, Workspace::query()->whereIn('status', array_filter(
            WorkspaceStatusEnum::cases(),
            static fn (WorkspaceStatusEnum $status): bool => $status->isInApprovalPipeline(),
        )));
    }

    /**
     * Whether this person has a draft of a live item that cannot be opened now, because workspaces were switched off
     * after it was started.
     */
    public static function hasDraftOutOfReach(Model $item, ?Authenticatable $actor): bool
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return false;
        }

        if (! $actor instanceof Authenticatable || ! self::canStoreDraftsOf($item::class) || PublishingStudioSettings::workspacesEnabled() || self::workspaceIdOf($item) !== 0) {
            return false;
        }

        return self::newestDraftIn($item, Workspace::query()
            ->whereNotIn('status', [WorkspaceStatusEnum::Published->value, WorkspaceStatusEnum::Abandoned->value])
            ->where('created_by', $actor->getAuthIdentifier())) instanceof Model;
    }

    /**
     * A page's draft keeps its words in the workspace, where only that workspace's own editor can read them; a
     * section's draft keeps its words with itself.
     */
    public static function opensInItemForm(Model $draft): bool
    {
        return ! method_exists($draft, 'translations')
            || $draft->translations()->exists()
            || ! $draft->translations()->withoutGlobalScopes()->exists();
    }

    public static function workspaceNameOf(Model $draft): string
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return '';
        }

        return Workspace::query()->find(self::workspaceIdOf($draft))->name ?? '';
    }

    /**
     * Saves the form onto a draft and leaves the live item, its words and its pictures as they are.
     *
     * @param  array<string, mixed>  $data  the item's own fields, as the form submitted them
     * @param  Closure(Model): void  $saveForm  saves the form's words, pictures and other related rows onto the draft
     * @return array{draft: Model, workspaceId: int, workspaceName: string}|null
     */
    public static function save(Model $item, array $data, AuthenticatedUser $user, Closure $saveForm): ?array
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        $workspace = self::workspaceIdOf($item) > 0
            ? Workspace::query()->findOrFail(self::workspaceIdOf($item))
            : WorkspaceContext::current();

        $saved = SaveRecordDraftAction::run(
            record: $item,
            data: $data,
            user: $user,
            workspace: $workspace,
            saveRelationships: static function (Model $draft, Workspace $workspace) use ($item, $saveForm): void {
                if ($item instanceof Page && $draft instanceof Page && $draft->isNot($item)) {
                    AnchorStagedPageContentAction::run($item, $draft, $workspace);
                }

                // Outside its workspace a page's draft has no words. A section's words are not workspace rows, and
                // saving them inside one would copy them again.
                WorkspaceContext::runWith(
                    self::keepsWordsInWorkspace($draft) ? $workspace : null,
                    static fn () => $saveForm($draft),
                );
            },
        );

        return [
            'draft' => $saved->record,
            'workspaceId' => $saved->workspace->id,
            'workspaceName' => $saved->workspace->name,
        ];
    }

    /**
     * Available only means the code is there; without an install there are no tables to draft into.
     *
     * @param  class-string<Model>  $itemClass
     */
    private static function canStoreDraftsOf(string $itemClass): bool
    {
        return CapellCore::isPackageAvailable('capell-app/publishing-studio')
            && CapellCore::isPackageInstalled('capell-app/publishing-studio')
            && WorkspaceRegistry::isRegistered($itemClass);
    }

    /** @param  Builder<Workspace>  $workspaces */
    private static function newestDraftIn(Model $item, Builder $workspaces): ?Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        $uuid = RecordUuidResolver::resolve($item);

        if ($uuid === null) {
            return null;
        }

        return $item::query()
            ->withoutGlobalScopes()
            ->where('uuid', $uuid)
            ->whereIn('workspace_id', $workspaces->select('id'))
            ->when(
                in_array(SoftDeletes::class, class_uses_recursive($item), true),
                static fn (Builder $query): Builder => $query->whereNull('deleted_at'),
            )
            ->orderByDesc('workspace_id')
            ->first();
    }

    private static function keepsWordsInWorkspace(Model $draft): bool
    {
        return method_exists($draft, 'translations')
            && $draft->translations()->withoutGlobalScopes()->where('workspace_id', '>', 0)->exists();
    }

    /** Saving a live picture inside a workspace would make a draft of it. */
    private static function outsideWorkspaces(Closure $callback): void
    {
        CapellCore::isPackageAvailable('capell-app/publishing-studio') ? WorkspaceContext::runWith(null, $callback) : $callback();
    }

    private static function workspaceIdOf(Model $item): int
    {
        $workspaceId = $item->getAttributes()['workspace_id'] ?? 0;

        return is_numeric($workspaceId) ? (int) $workspaceId : 0;
    }
}
