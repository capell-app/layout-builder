<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Admin\Filament\Components\Forms\Page\LayoutSelect;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Components\ComponentManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Remembers which shared layouts a page has been split from, so that a page form filled before a split cannot point the
 * page back: not one already open in another tab, and not one restored from an autosave. Choosing that layout in a form
 * filled after the split is a choice like any other and is kept.
 */
final class PageLayoutSplits
{
    /** Page meta: the layouts this page was given its own copy of, oldest first and only ever added to. */
    public const string META = 'layout_builder_split_layouts';

    /** Page form state, which autosaves keep too: how many splits had happened when the form was filled. */
    private const string SEEN = 'layout_builder_splits_seen';

    public static function guardPageForm(): void
    {
        // By name, so that a command or a public page does not load the class.
        ComponentManager::resolve()->configureUsing(LayoutSelect::class, static function (LayoutSelect $select): void {
            $select
                ->afterStateHydrated(static function (Set $set, ?Model $record): void {
                    if ($record instanceof Page) {
                        $set(self::SEEN, count(self::of($record)));
                    }
                })
                ->beforeStateDehydrated(static function (LayoutSelect $component, mixed $state, Get $get, Set $set, ?Model $record): void {
                    $seen = $get(self::SEEN);

                    if (! $record instanceof Page || ! is_numeric($seen) || ! is_numeric($state)) {
                        return;
                    }

                    // The form's record can be older than the split, so the page is read again.
                    $saved = Page::query()->withoutGlobalScopes()->find($record->getKey());

                    if (! $saved instanceof Page) {
                        return;
                    }

                    $splits = self::of($saved);

                    if (! in_array((int) $state, array_slice($splits, (int) $seen), true)) {
                        return;
                    }

                    $component->state($saved->getAttribute('layout_id'));
                    $set(self::SEEN, count($splits));
                }, shouldUpdateValidatedStateAfter: true);
        });
    }

    /** @return list<int> */
    public static function of(Page $page): array
    {
        $meta = $page->getAttribute('meta');
        $splits = is_array($meta) ? ($meta[self::META] ?? null) : null;

        return is_array($splits) ? array_values(array_map(intval(...), array_filter($splits, is_numeric(...)))) : [];
    }

    /**
     * The page's meta with one more split recorded.
     *
     * @return array<array-key, mixed>
     */
    public static function metaAfterSplit(Page $page, int $sharedLayoutId): array
    {
        $meta = $page->getAttribute('meta');

        return [...(is_array($meta) ? $meta : []), self::META => [...self::of($page), $sharedLayoutId]];
    }

    /**
     * Page forms that are kept and not saved follow the page to its copy, so opening one shows the layout the page now
     * uses: the page's one draft, and anyone's own autosave beside it.
     */
    public static function moveKeptForms(Page $page, int $sharedLayoutId, int $copyId): void
    {
        $draft = PageDraft::of($page, lock: true);
        $form = self::movedForm($page, $draft?->part(PageFormDraftPart::KEY) ?? [], $sharedLayoutId, $copyId);

        if ($draft instanceof PageDraft && $form !== null) {
            // The revision and the time stay: nobody typed anything, so an open editor may go on with this draft.
            $draft->forceFill(['parts' => [...$draft->parts, PageFormDraftPart::KEY => $form]])->save();
        }

        EditorScratchDraft::query()
            ->where('record_type', $page->getMorphClass())
            ->where('record_id', $page->getKey())
            ->where(static fn (Builder $drafts): Builder => $drafts->where('context', 'page-editor')->orWhere('context', 'like', 'page-editor:%'))
            ->lockForUpdate()
            ->get()
            ->each(static function (EditorScratchDraft $draft) use ($page, $sharedLayoutId, $copyId): void {
                $payload = self::movedForm($page, $draft->payload, $sharedLayoutId, $copyId);

                if ($payload === null) {
                    return;
                }

                $draft->forceFill([
                    'payload' => $payload,
                    'content_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
                ])->save();
            });
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array<array-key, mixed>|null null when the form does not name the shared layout
     */
    private static function movedForm(Page $page, array $form, int $sharedLayoutId, int $copyId): ?array
    {
        $layout = $form['layout_id'] ?? null;

        return is_numeric($layout) && (int) $layout === $sharedLayoutId
            ? [...$form, 'layout_id' => $copyId, self::SEEN => count(self::of($page))]
            : null;
    }
}
