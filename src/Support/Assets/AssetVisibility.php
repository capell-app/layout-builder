<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Assets;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Throwable;

/** Whether the person signed in may be shown an item that a widget holds. */
final class AssetVisibility
{
    public static function allows(Model $asset): bool
    {
        if (Gate::getPolicyFor($asset) === null) {
            return true;
        }

        // The policies read these, and one that cannot be read would count as "may not see".
        $model = $asset::class;
        $relations = method_exists($model, 'getMorphRelations') ? $model::getMorphRelations() : [];
        $asset->loadMissing([
            ...(is_array($relations) ? $relations : []),
            ...(method_exists($asset, 'site') ? ['site'] : []),
        ]);

        try {
            return Gate::allows('view', $asset);
        } catch (Throwable) {
            return false;
        }
    }
}
