<?php

declare(strict_types=1);

namespace Capell\ContentSections\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\SiteScope;
use Capell\ContentSections\Bridges\PublishingStudio\SectionWorkspaceBridge;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionReview;
use Capell\ContentSections\Support\SectionSiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\LayoutBuilder\Support\ContentRights\OtherSites;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Collection;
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

    public function update(User $user, Section $section): bool|Response
    {
        return $this->canChange($user, 'update', $section);
    }

    /** Asked before a section goes live or comes off the site, so its own dates do not matter. */
    public function publish(User $user, Section $section): bool|Response
    {
        $answer = $this->canChange($user, 'update', $section);

        return $answer === true ? ! SectionReview::isNeededToShow($user, $section) : $answer;
    }

    /**
     * Publishing Studio asks this before a workspace goes live, about all the sections in it. Whoever publishes a workspace
     * need not hold a right to sections, so the right to publish counts, on each site that shows them.
     *
     * @param  Collection<int, Section>  $drafts
     */
    public function publishDrafts(User $user, Collection $drafts): Response
    {
        $held = SectionWorkspaceBridge::draftsOfOtherSites($user, $drafts);

        return $held->isEmpty() ? Response::allow() : Response::deny((string) __('capell-layout-builder::message.sections_used_by_other_sites', [
            'names' => $held->map(static fn (Section $draft): string => '“' . $draft->name . '”')->implode(', '),
        ]));
    }

    public function delete(User $user, Section $section): bool|Response
    {
        $answer = $this->canChange($user, 'delete', $section);

        return $answer === true ? ! SectionReview::isNeeded($user, $section) : $answer;
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasPermission($user, 'delete_any');
    }

    public function restore(User $user, Section $section): bool|Response
    {
        $answer = $this->canChange($user, 'restore', $section);

        return $answer === true ? ! SectionReview::isNeededToRestore($user, $section) : $answer;
    }

    public function restoreAny(User $user): bool
    {
        return $this->hasPermission($user, 'restore_any');
    }

    public function forceDelete(User $user, Section $section): bool|Response
    {
        $answer = $this->canChange($user, 'force_delete', $section);

        return $answer === true ? ! SectionReview::isNeeded($user, $section) : $answer;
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
        return array_any($abilities, fn (string $ability): bool => $this->hasPermission($user, $ability));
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

    /** A section without a site is there for everybody to use. To change it, every site that shows it must be theirs. */
    private function canChange(User $user, string $ability, Section $section): bool|Response
    {
        if (! $this->hasPermission($user, $ability) || ! $this->canUseSectionSite($user, $section)) {
            return false;
        }

        $permission = self::permission($ability, self::SUBJECT);

        // The sections beneath it are deleted and restored with it.
        $isOfOthers = OtherSites::showSection($user, $section, $permission)
            || ($ability !== 'update' && OtherSites::haveSectionBeneath($user, $section, $permission));

        return $isOfOthers ? OtherSites::refusal() : true;
    }
}
