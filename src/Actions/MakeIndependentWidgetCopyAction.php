<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Media\RecordPictureCopier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static Widget run(Widget $source, Collection<int, WidgetAsset> $assets, ?string $name = null) */
final class MakeIndependentWidgetCopyAction
{
    use AsFake;
    use AsObject;

    /** @param Collection<int, WidgetAsset> $assets */
    public function handle(Widget $source, Collection $assets, ?string $name = null): Widget
    {
        return DB::transaction(function () use ($source, $assets, $name): Widget {
            $copy = $this->replicatePersisted($source);
            $copy->key = $source->keyForCopy();
            $copy->name = $name ?? $source->name;
            $copy->save();

            $pictures = resolve(RecordPictureCopier::class);
            $uuids = $pictures->copy($source, $copy);

            foreach ($source->translations()->get() as $translation) {
                $translationCopy = $this->replicatePersisted($translation);
                $copy->translations()->save($translationCopy);
                $pictures->copy($translation, $translationCopy, $uuids);
            }

            foreach ($assets as $asset) {
                $assetCopy = $this->replicatePersisted($asset);
                $assetCopy->occurrence = 1;
                $copy->assets()->save($assetCopy);
                $pictures->copy($asset, $assetCopy, $uuids);
            }

            return $copy->load('assets.asset');
        });
    }

    /**
     * Replicate only attributes that exist as columns. Admin queries load
     * aggregates such as layouts_count or page_assets_count onto the model,
     * and a plain replicate() would try to insert them.
     *
     * @template TModel of Model
     *
     * @param  TModel  $model
     * @return TModel
     */
    private function replicatePersisted(Model $model): Model
    {
        $columns = Schema::connection($model->getConnectionName())->getColumnListing($model->getTable());
        $transient = array_values(array_diff(array_keys($model->getAttributes()), $columns));

        $copy = $model->replicate($transient)->unsetRelations();
        // Said as the copy button says it, so that whoever listens knows which record this one comes from.
        event('cloner::cloning: ' . $copy::class, [$copy, $model]);

        return $copy;
    }
}
