<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Media;

use Capell\Core\Models\Media as CoreMedia;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\MediaReviewGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Gives a copied record its own pictures and videos, with their descriptions, so that changing or deleting one record
 * leaves the other alone. Settings that name a picture by its uuid follow it to the copy.
 */
final class RecordPictureCopier
{
    /**
     * @param  array<string, string>  $alsoReplace  uuids that were given to pictures of a record this one belongs to
     * @return array<string, string> the uuid of each copied picture, by the uuid of its original
     */
    public function copy(Model $source, Model $copy, array $alsoReplace = []): array
    {
        // Nobody sees a record made a moment ago, so its pictures wait for no review. One that was stored before keeps its own.
        $uuids = $source instanceof HasMedia && $copy instanceof HasMedia
            ? MediaReviewGuard::forNewRecord($copy, fn (): array => $this->copyPictures($source, $copy))
            : [];

        $this->renameIn($copy, $alsoReplace + $uuids);

        return $uuids;
    }

    /** @return array<string, string> */
    private function copyPictures(Model&HasMedia $source, Model&HasMedia $copy): array
    {
        $uuids = [];

        /** @var Media $media */
        foreach ($source->getMedia('*') as $media) {
            $picture = $this->copyPicture($media, $copy);

            if ($picture instanceof Media) {
                $uuids[(string) $media->uuid] = (string) $picture->uuid;
                $this->copyWords($media, $picture);
            }
        }

        return $uuids;
    }

    private function copyPicture(Media $media, Model&HasMedia $copy): ?Media
    {
        // A video from elsewhere is an address and has no file.
        if ($media instanceof CoreMedia && $media->isExternalVideo()) {
            $video = $media->replicate();
            $video->forceFill(['model_type' => $copy->getMorphClass(), 'model_id' => $copy->getKey(), 'uuid' => (string) Str::uuid()])->save();

            return $video;
        }

        if (! Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
            // Nobody can see this picture now either, and the record itself is still worth copying.
            report(new RuntimeException(sprintf('The file of picture #%d is missing, so the copy has no picture.', $media->id)));

            return null;
        }

        $picture = $media->copy($copy, $media->collection_name, $media->disk);

        // A rollback takes the row away, but not the file.
        DB::afterRollBack(static function () use ($picture): void {
            resolve(Filesystem::class)->removeAllFiles($picture);
        });

        return $picture;
    }

    private function copyWords(Media $media, Media $picture): void
    {
        Translation::query()
            ->where('translatable_type', $media->getMorphClass())
            ->where('translatable_id', $media->getKey())
            ->get()
            ->each(static function (Translation $words) use ($picture): void {
                $words->replicate()->forceFill(['translatable_type' => $picture->getMorphClass(), 'translatable_id' => $picture->getKey()])->save();
            });
    }

    /** @param  array<string, string>  $uuids */
    private function renameIn(Model $copy, array $uuids): void
    {
        if ($uuids === []) {
            return;
        }

        $attributes = array_map(
            static fn (mixed $value): mixed => is_string($value) ? strtr($value, $uuids) : $value,
            $copy->getAttributes(),
        );

        if ($attributes !== $copy->getAttributes()) {
            $copy->setRawAttributes($attributes);
            $copy->save();
        }
    }
}
