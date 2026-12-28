<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Models\Media as CoreMedia;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Tells whether anything besides the items that are being removed still shows a picture of theirs. */
final class ItemPictureUse
{
    /** @param  list<int>  $itemIds */
    public static function isUsedOutside(Media $picture, array $itemIds): bool
    {
        if ($picture instanceof CoreMedia && $picture->usage_count > 0) {
            return true;
        }

        if (WidgetAsset::query()->withoutGlobalScopes()->whereKeyNot($itemIds)->where('meta', 'like', '%' . $picture->uuid . '%')->exists()) {
            return true;
        }

        // A site can choose folders that two pictures share, and removing one removes the folder.
        return $picture::query()->withoutGlobalScopes()->whereKeyNot($picture->getKey())->where('disk', $picture->disk)->where('file_name', $picture->file_name)->get()
            ->contains(static fn (Media $other): bool => $other->getPathRelativeToRoot() === $picture->getPathRelativeToRoot());
    }
}
