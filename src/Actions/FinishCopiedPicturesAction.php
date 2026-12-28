<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\LayoutBuilder\Models\WidgetAsset;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsJob;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\TemporaryDirectory;
use Throwable;

/**
 * Copies the files of pictures that {@see CopyItemPicturesAction} made a row for. That happens once the transaction is over, so
 * a slow store keeps nobody from saving, and a draft that could not be started leaves no file behind. What cannot be copied
 * then is tried again in the background, because a page that is live already has no publish to come that would do it.
 *
 * @method static void run(list<int> $itemIds, bool $mustFinish = false)
 * @method static PendingDispatch dispatch(list<int> $itemIds)
 */
final class FinishCopiedPicturesAction
{
    use AsFake;
    use AsJob;
    use AsObject;

    /** On a picture whose file is still to be copied: the id of the one it is a copy of. */
    public const string COPIED_FROM = 'copied_from';

    public int $jobTries = 5;

    /** @var list<int> */
    public array $jobBackoff = [60, 300, 1800, 7200];

    /**
     * @param  list<int>  $itemIds
     * @param  bool  $mustFinish  the draft is about to go live, so a picture that cannot be copied stops that
     */
    public function handle(array $itemIds, bool $mustFinish = false): void
    {
        $later = [];

        foreach ($this->unfinished($itemIds) as $picture) {
            try {
                $this->finish($picture);
            } catch (Throwable $throwable) {
                report($throwable);

                throw_if($mustFinish, RuntimeException::class, __('capell-layout-builder::message.item_picture_not_copied', ['picture' => $picture->name]), 0, $throwable);

                $later[(int) $picture->model_id] = true;
            }
        }

        if ($later === []) {
            return;
        }

        // The items are saved already, so nothing about the queue may turn that into an error. One job for all of them:
        // two that start at the same moment would copy the same file twice, each while the other makes its sizes.
        rescue(static function () use ($later): void {
            self::dispatch(array_keys($later))->delay(60);
        });
    }

    /**
     * What fails here fails the job, so that the queue tries again. The other pictures are copied first: one whose
     * original is gone fails every time, and must not keep the rest waiting.
     *
     * @param  list<int>  $itemIds
     */
    public function asJob(array $itemIds): void
    {
        $failure = null;

        foreach ($this->unfinished($itemIds) as $picture) {
            try {
                $this->finish($picture);
            } catch (Throwable $throwable) {
                $failure ??= $throwable;
            }
        }

        if ($failure instanceof Throwable) {
            throw $failure;
        }
    }

    /**
     * @param  list<int>  $itemIds
     * @return Collection<int, Media>
     */
    private function unfinished(array $itemIds): Collection
    {
        return (new WidgetAsset)->getMediaModel()::query()->withoutGlobalScopes()
            ->where('model_type', (new WidgetAsset)->getMorphClass())
            ->whereIn('model_id', $itemIds)
            ->whereNotNull('custom_properties->' . self::COPIED_FROM)
            ->get();
    }

    private function finish(Media $picture): void
    {
        $source = $picture->newQueryWithoutScopes()->find($picture->getCustomProperty(self::COPIED_FROM));

        throw_unless($source instanceof Media, RuntimeException::class, sprintf('The original of picture #%d on page item #%d is gone, so its file cannot be copied.', $picture->id, $picture->model_id));

        if (! Storage::disk($source->disk)->exists($source->getPathRelativeToRoot())) {
            // Nobody can see this picture now either, and the item itself is still worth copying.
            report(new RuntimeException(sprintf('The file of picture #%d on page item #%d is missing, so the copy of the item has no picture.', $source->id, $source->model_id)));
            $picture->forceDelete();

            return;
        }

        $files = resolve(Filesystem::class);
        $directory = TemporaryDirectory::create();

        try {
            $files->copyToMediaLibrary($files->copyFromMediaLibrary($source, $directory->path($source->file_name)), $picture, null, $picture->file_name);
        } finally {
            $directory->delete();
        }

        $picture->forgetCustomProperty(self::COPIED_FROM);
        $picture->save();

        event(new MediaHasBeenAddedEvent($picture));
        resolve(FileManipulator::class)->createDerivedFiles($picture);
    }
}
