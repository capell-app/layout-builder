<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\BulkChanges;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ScopeLayoutBulkChangeQueryForActorAction
{
    use AsFake;
    use AsObject;

    /**
     * A null actor is reserved for the trusted CLI workflow. Web and queued
     * callers always provide an actor ID and fail closed if it cannot resolve.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function handle(Builder $query, ?int $actorId): Builder
    {
        if ($actorId === null) {
            return $query;
        }

        $actor = $this->actor($actorId);

        if (! $actor instanceof Authenticatable || SiteScope::isGlobalActor($actor)) {
            return $actor instanceof Authenticatable ? $query : $query->whereRaw('1 = 0');
        }

        $assignedSiteIds = resolve(UserAccess::class)->assignedSiteIds($actor);

        if ($assignedSiteIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        // Published pages show these, and this person may not publish them. The queue asks here too, with nobody signed in.
        $needReview = LayoutReviewGuard::layoutsNeedingReview($actor)?->select('id');

        return $query->when($needReview instanceof Builder, static fn (Builder $query): Builder => $query->whereNotIn($query->getModel()->getQualifiedKeyName(), $needReview))->whereIn('site_id', $assignedSiteIds->map(static fn (mixed $siteId): int => (int) $siteId)->filter(static fn (int $siteId): bool => $siteId > 0)->all());
    }

    private function actor(int $actorId): ?Authenticatable
    {
        $userModel = config('auth.providers.users.model');

        if (! is_string($userModel) || ! is_a($userModel, Model::class, true)) {
            return null;
        }

        $actor = $userModel::query()->find($actorId);

        return $actor instanceof Authenticatable ? $actor : null;
    }
}
