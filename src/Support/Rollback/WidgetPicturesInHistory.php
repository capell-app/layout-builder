<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Rollback;

use Capell\Core\Contracts\Media\KeepsMediaInTrash;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Models\Media;
use Capell\LayoutBuilder\Models\Widget;
use Override;

/** Keeps a widget's replaced picture while a version of a page still names it, so that restoring the version shows it. */
final class WidgetPicturesInHistory implements KeepsMediaInTrash
{
    #[Override]
    public function needsInTrash(Media $media): bool
    {
        if ($media->getAttribute('model_type') !== (new Widget)->getMorphClass()) {
            return false;
        }

        return StoredEvent::query()->toBase()
            ->whereLike('event_properties', '%"' . LayoutContentPageStateContributor::pictureName($media->id) . '"%')
            ->exists();
    }
}
