<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Admin\Actions\ReplicateLayoutAction;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Support\LayoutPreviews\LayoutPreviewMetaKey;
use Capell\LayoutBuilder\Support\Media\RecordPictureCopier;
use Capell\LayoutBuilder\Support\PageLayoutSplits;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Copies the layout a page shares with others and points that page at the copy, so later layout changes stay on it. The
 * copy starts identical, so visitors see no difference until it is changed and saved.
 *
 * @method static Layout run(Layout $layout, Page $page, ?CarbonImmutable $expectedUpdatedAt = null, ?Closure $change = null)
 */
final class GiveThePageItsOwnLayoutAction
{
    use AsFake;
    use AsObject;

    /** @param  (Closure(Layout): void)|null  $change  what else to do to the copy before the page shows it, so no item of the page moves for it */
    public function handle(Layout $layout, Page $page, ?CarbonImmutable $expectedUpdatedAt = null, ?Closure $change = null): Layout
    {
        $copy = DB::transaction(function () use ($layout, $page, $expectedUpdatedAt, $change): Layout {
            $lockedLayout = Layout::query()->lockForUpdate()->find($layout->getKey());
            throw_unless($lockedLayout instanceof Layout, LogicException::class, (string) __('capell-layout-builder::message.page_only_layout_stale'));

            $lockedPage = Page::query()->lockForUpdate()->find($page->getKey());

            throw_if(
                ! $lockedPage instanceof Page
                    || $lockedPage->getAttribute('layout_id') !== $lockedLayout->getKey()
                    || ($expectedUpdatedAt instanceof CarbonImmutable && $lockedLayout->updated_at?->format('Y-m-d H:i:s.u') !== $expectedUpdatedAt->format('Y-m-d H:i:s.u')),
                LogicException::class,
                (string) __('capell-layout-builder::message.page_only_layout_stale'),
            );

            $copy = ReplicateLayoutAction::run($lockedLayout);
            // A site's default layout stays the default; this copy belongs to one page. The generated preview picture
            // stays with the original: saving a copy that still named it would delete the file.
            $copy->forceFill([
                'default' => false,
                'admin' => Arr::except((array) $copy->getAttribute('admin'), [
                    LayoutPreviewMetaKey::IMAGE,
                    LayoutPreviewMetaKey::SIGNATURE,
                    LayoutPreviewMetaKey::STATUS,
                    LayoutPreviewMetaKey::ERROR,
                ]),
            ])->save();
            // The background pictures of its areas belong to the layout.
            resolve(RecordPictureCopier::class)->copy($lockedLayout, $copy);

            if ($change instanceof Closure) {
                $change($copy);
            }

            $lockedPage->update([
                'layout_id' => $copy->getKey(),
                'meta' => PageLayoutSplits::metaAfterSplit($lockedPage, $lockedLayout->id),
            ]);
            PageLayoutSplits::moveKeptForms($lockedPage, $lockedLayout->id, $copy->id);

            return $copy;
        });

        SyncLayoutPresetUsagesAction::run($copy);

        $freshCopy = $copy->fresh();
        throw_unless($freshCopy instanceof Layout, LogicException::class, (string) __('capell-layout-builder::message.page_only_layout_stale'));

        return $freshCopy;
    }
}
