<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Models\Media as CoreMedia;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Gives a copied item its own pictures and videos, with their alt text, so that changing one item leaves the other alone.
 * Settings that name a picture by its uuid follow it to the copy. The files are not copied here: that can take long, and
 * nobody should wait for it to save the page.
 *
 * @method static void run(WidgetAsset $source, WidgetAsset $copy)
 */
final class CopyItemPicturesAction
{
    use AsFake;
    use AsObject;

    public function handle(WidgetAsset $source, WidgetAsset $copy): void
    {
        $uuids = [];

        /** @var Media $media */
        foreach ($source->media()->withoutGlobalScopes()->where('workspace_id', 0)->whereNull('deleted_at')->orderBy('order_column')->get() as $media) {
            $picture = $this->copyPicture($media, $copy);

            $uuids[(string) $media->uuid] = (string) $picture->uuid;

            foreach ($media instanceof CoreMedia ? $media->translations()->get() : [] as $words) {
                if ($words instanceof Translation) {
                    $words->replicate()->forceFill(['translatable_id' => $picture->id])->save();
                }
            }
        }

        $meta = $copy->getRawOriginal('meta');

        if ($uuids !== [] && is_string($meta) && strtr($meta, $uuids) !== $meta) {
            $copy->newQuery()->toBase()->where('id', $copy->id)->update(['meta' => strtr($meta, $uuids)]);
        }
    }

    /** The row only, inside the transaction. Its file follows once that is over, see {@see FinishCopiedPicturesAction}. */
    private function copyPicture(Media $media, WidgetAsset $copy): Media
    {
        $picture = $media->replicate();
        $picture->forceFill(['model_id' => $copy->id, 'uuid' => (string) Str::uuid()]);

        if (! $media instanceof CoreMedia || ! $media->isExternalVideo()) {
            $picture->forceFill(['generated_conversions' => [], 'responsive_images' => []]);
            // One whose own file is still to come has it from the same place.
            $picture->setCustomProperty(FinishCopiedPicturesAction::COPIED_FROM, $media->getCustomProperty(FinishCopiedPicturesAction::COPIED_FROM, $media->id));
        }

        $picture->save();

        return $picture;
    }
}
