<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Illuminate\Foundation\Auth\User;
use Throwable;

final class LayoutPresetPolicy
{
    use ResolvesShieldPermission;

    private const string SUBJECT = 'Layout';

    public function viewAny(User $user): bool
    {
        return $this->allows(fn (): bool => resolve(UserAccess::class)->hasPermission($user, self::permission('view_any', self::SUBJECT)));
    }

    public function view(User $user, LayoutPreset $preset): bool
    {
        return $this->update($user, $preset);
    }

    public function create(User $user, Site $site): bool
    {
        return $this->canManagePresetsForSite($user, $site);
    }

    public function apply(User $user, LayoutPreset $preset, Site $site): bool
    {
        return $preset->site_id === $site->getKey()
            && $this->canManagePresetsForSite($user, $site);
    }

    public function update(User $user, LayoutPreset $preset): bool
    {
        $site = $preset->site;

        return $site instanceof Site && $this->canManagePresetsForSite($user, $site);
    }

    public function delete(User $user, LayoutPreset $preset): bool
    {
        $site = $preset->site;

        return $site instanceof Site && $this->canManagePresetsForSite($user, $site);
    }

    public function deleteAny(User $user): bool
    {
        // Presets must be authorised against their individual sites.
        return false;
    }

    private function canManagePresetsForSite(User $user, Site $site): bool
    {
        if ($user->getAuthIdentifier() === null || ! $site->exists) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        $assignedSiteIds = resolve(UserAccess::class)->assignedSiteIds($user);

        if ($assignedSiteIds->isNotEmpty() && ! $assignedSiteIds->contains($site->getKey())) {
            return false;
        }

        foreach (['edit_layout', 'update', 'create'] as $ability) {
            $permission = self::permission($ability, self::SUBJECT);

            if ($this->allows(fn (): bool => CapellAbility::allowsOnSite($user, $permission, $site))) {
                return true;
            }

            if ($this->allows(fn (): bool => resolve(UserAccess::class)->hasPermission($user, $permission))) {
                return true;
            }
        }

        return false;
    }

    private function isSuperAdmin(User $user): bool
    {
        return SiteScope::isGlobalActor($user);
    }

    private function allows(callable $callback): bool
    {
        try {
            return $callback() === true;
        } catch (Throwable) {
            return false;
        }
    }
}
