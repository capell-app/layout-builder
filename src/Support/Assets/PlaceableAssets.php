<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Assets;

use Capell\Core\Facades\CapellCore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Which of the items someone asked for a widget may hold: they exist, belong to the page's site and workspace, are not
 * the page itself, and the person may see them. Every form or action that stores an item asks here.
 */
final class PlaceableAssets
{
    /**
     * @param  array<array-key, mixed>  $assetIds
     * @return list<int|string> the accepted ids, in the order given
     */
    public static function accepted(string $type, array $assetIds, int|string|null $siteId, ?int $workspaceId, ?Model $except = null): array
    {
        $registeredType = Str::ucfirst($type);
        $assetIds = array_values(array_filter($assetIds, static fn (mixed $assetId): bool => (is_int($assetId) || is_string($assetId)) && $assetId !== ''));

        if ($assetIds === [] || ! CapellCore::hasAsset($registeredType)) {
            return [];
        }

        $model = CapellCore::getAsset($registeredType)->model;

        if (! is_subclass_of($model, Model::class)) {
            return [];
        }

        /** @var Builder<Model> $query */
        $query = $model::query()->whereKey($assetIds);
        PlaceableAssetScope::apply($query, $siteId, $workspaceId);

        if ($except instanceof $model) {
            $query->whereKeyNot($except->getKey());
        }

        $accepted = $query->get()->filter(AssetVisibility::allows(...))->modelKeys();
        $ids = [];

        foreach ($assetIds as $assetId) {
            foreach ($accepted as $acceptedId) {
                if ((is_int($acceptedId) || is_string($acceptedId)) && (string) $acceptedId === (string) $assetId) {
                    $ids[] = $acceptedId;
                }
            }
        }

        return $ids;
    }
}
