<?php

declare(strict_types=1);

namespace Capell\ContentSections\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\SiteScope;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionReview;
use Capell\ContentSections\Support\SectionSiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Illuminate\Foundation\Auth\User;
use Throwable;

/**
 * `update` is the right to open a section and work on a draft of it. What visitors see also takes the right to publish
 * the pages that show it: {@see SectionReview}.
 */
final class SectionPolicy
{
    use ResolvesShieldPermission;

    private const string SUBJECT = 'Section';

    public function viewAny(User $user): bool
    {
        return $this->hasAnyPermission($user, ['view_any', 'view']);
    }

    public function view(User $user, Section $section): bool
    {
        return $this->hasAnyPermission($user, ['view_any', 'view'])
            && $this->canUseSectionSite($user, $section);
    }

    public function create(User $user): bool
    {
        return $this->hasPermission($user, 'create');
    }

    public function update(User $user, Section $section): bool
    {
        return $this->hasPermission($user, 'update')
            && $this->canUseSectionSite($user, $section);
    }

    /** Asked before a section goes live or comes off the site, so its own dates do not matter. */
    public function publish(User $user, Section $section): bool
    {
        return $this->update($user, $section)
            && ! SectionReview::isNeededToShow($user, $section);
    }

    public function delete(User $user, Section $section): bool
    {
        return $this->hasPermission($user, 'delete')
            && $this->canUseSectionSite($user, $section)
            && ! SectionReview::isNeeded($user, $section);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasPermission($user, 'delete_any');
    }

    public function restore(User $user, Section $section): bool
    {
        return $this->hasPermission($user, 'restore')
            && $this->canUseSectionSite($user, $section)
            && ! SectionReview::isNeededToRestore($user, $section);
    }

    public function restoreAny(User $user): bool
    {
        return $this->hasPermission($user, 'restore_any');
    }

    public function forceDelete(User $user, Section $section): bool
    {
        return $this->hasPermission($user, 'force_delete')
            && $this->canUseSectionSite($user, $section)
            && ! SectionReview::isNeeded($user, $section);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->hasPermission($user, 'force_delete_any');
    }

    public function replicate(User $user, Section $section): bool
    {
        return $this->hasPermission($user, 'replicate')
            && $this->canUseSectionSite($user, $section);
    }

    public function reorder(User $user): bool
    {
        return $this->hasPermission($user, 'reorder');
    }

    /**
     * @param  list<string>  $abilities
     */
    private function hasAnyPermission(User $user, array $abilities): bool
    {
        foreach ($abilities as $ability) {
            if ($this->hasPermission($user, $ability)) {
                return true;
            }
        }

        return false;
    }

    private function hasPermission(User $user, string $ability): bool
    {
        if (SiteScope::isGlobalActor($user)) {
            return true;
        }

        try {
            return resolve(UserAccess::class)->hasPermission($user, self::permission($ability, self::SUBJECT));
        } catch (Throwable) {
            return false;
        }
    }

    private function canUseSectionSite(User $user, Section $section): bool
    {
        return SectionSiteScope::actorCanUseSection($user, $section);
    }
}
