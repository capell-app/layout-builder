<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\ContentRights\OtherSites;
use Capell\LayoutBuilder\Support\ContentRights\WidgetBeingSaved;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Throwable;

/**
 * Widgets are a global library with no owning site, so access follows the
 * Shield permission for each ability; a global actor may do everything. A
 * widget that published pages show also takes the right to publish them, and one
 * that another site shows is closed to a person without that site.
 * Registering this policy keeps the widget publish panel authorisable in an
 * application that does not ship its own Widget policy.
 */
final class WidgetPolicy
{
    use ResolvesShieldPermission;

    private const string SUBJECT = 'Widget';

    public function viewAny(User $user): bool
    {
        return $this->can($user, 'view_any');
    }

    public function view(User $user): bool
    {
        return $this->can($user, 'view');
    }

    public function create(User $user): bool
    {
        return $this->can($user, 'create');
    }

    public function update(User $user, ?Model $widget = null): bool|Response
    {
        return resolve(WidgetBeingSaved::class)->is($widget) ? true : $this->canChange($user, 'update', $widget);
    }

    public function delete(User $user, ?Model $widget = null): bool|Response
    {
        return $this->canChange($user, 'delete', $widget);
    }

    public function deleteAny(User $user): bool
    {
        return $this->can($user, 'delete_any');
    }

    public function restore(User $user, ?Model $widget = null): bool|Response
    {
        return $this->canChange($user, 'restore', $widget);
    }

    public function restoreAny(User $user): bool
    {
        return $this->can($user, 'restore_any');
    }

    public function forceDelete(User $user, ?Model $widget = null): bool|Response
    {
        return $this->canChange($user, 'force_delete', $widget);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->can($user, 'force_delete_any');
    }

    public function replicate(User $user): bool
    {
        return $this->can($user, 'replicate');
    }

    public function reorder(User $user): bool
    {
        return $this->can($user, 'reorder');
    }

    /** Items of a widget ask here too. Whether their change needs a review is asked where they are stored. */
    private function canChange(User $user, string $ability, ?Model $widget): bool|Response
    {
        if (! $this->can($user, $ability)) {
            return false;
        }

        if (($widget instanceof Widget || $widget instanceof WidgetAsset) && OtherSites::showWidget($user, $widget, self::permission($ability, self::SUBJECT))) {
            return OtherSites::refusal();
        }

        return ! $widget instanceof Widget || ! LayoutReviewGuard::widgetRequiresReview($user, $widget);
    }

    private function can(User $user, string $ability): bool
    {
        if ($user->getAuthIdentifier() === null) {
            return false;
        }

        if (SiteScope::isGlobalActor($user)) {
            return true;
        }

        try {
            return resolve(UserAccess::class)->hasPermission($user, self::permission($ability, self::SUBJECT));
        } catch (Throwable) {
            return false;
        }
    }
}
