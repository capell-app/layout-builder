<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Media\RecordPictureCopier;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Copying a page copies the items placed on it, but not the pictures uploaded to them. This adds those.
 *
 * @method static void run(Page $original, Page $copy)
 */
final class CopyPicturesOfPageItemsAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $original, Page $copy): void
    {
        $pictured = $this->items($original)->whereHas('media')->with('media')->get();

        if ($pictured->isEmpty()) {
            return;
        }

        $copies = $this->items($copy)->whereDoesntHave('media')->get()->keyBy($this->place(...));
        $pictures = resolve(RecordPictureCopier::class);

        foreach ($pictured as $item) {
            $itemCopy = $copies->get($this->place($item));

            if ($itemCopy instanceof WidgetAsset) {
                $pictures->copy($item, $itemCopy);
            }
        }
    }

    /** @return Builder<WidgetAsset> */
    private function items(Page $page): Builder
    {
        return WidgetAsset::query()->where(['pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey()]);
    }

    /** No two items of a page share all of these. */
    private function place(WidgetAsset $item): string
    {
        return implode('|', [$item->widget_id, $item->container, $item->occurrence, $item->asset_type, $item->asset_id]);
    }
}
