<?php

declare(strict_types=1);

namespace Capell\ContentSections\Bridges\PublishingStudio;

use Capell\ContentSections\Models\Section;
use Capell\Core\Facades\CapellCore;
use Capell\LayoutBuilder\Support\ContentRights\OtherSites;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Actions\PublishingRevisionsHeaderAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\ApproveAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\SubmitForApprovalAction;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\References\RecordReference;
use Capell\PublishingStudio\References\RecordRule;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\PublishingStudio\WorkspaceContextScope;
use Capell\PublishingStudio\WorkspaceRegistry;
use Filament\Actions\Action;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/**
 * The only place Content Sections touches Publishing Studio's workspaces, drafts and publishing.
 * Every method does nothing, and returns null or false, unless Publishing Studio is installed.
 */
final class SectionWorkspaceBridge
{
    public static function registerWorkspace(): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return;
        }

        WorkspaceRegistry::register(
            Section::class,
            cloneUsing: fn (Model $source, Workspace $workspace): Model => CloneSectionIntoWorkspaceAction::run($source, $workspace),
            rule: RecordRule::replacesLive(
                references: [RecordReference::treeParent('sections')],
                copiedWithDraft: ['media.model_id', 'asset_attachments.related_id'],
            ),
        );
    }

    public static function revisionsHeaderAction(): ?object
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        return PublishingRevisionsHeaderAction::make();
    }

    public static function workspaceFor(Model $record): ?Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        if (! Schema::hasTable((new Workspace)->getTable())) {
            return null;
        }

        $workspaceId = $record->getAttribute('workspace_id');

        return is_numeric($workspaceId) ? Workspace::query()->find((int) $workspaceId) : null;
    }

    public static function mayPublish(?Model $workspace): bool
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return false;
        }

        return $workspace instanceof Workspace && Gate::allows('publish', $workspace);
    }

    /**
     * Which of these drafts another site shows, where this person may not publish workspaces.
     *
     * @param  Collection<int, Section>  $drafts
     * @return Collection<int, Section>
     */
    public static function draftsOfOtherSites(Authenticatable $actor, Collection $drafts): Collection
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return new Collection;
        }

        OtherSites::rows($drafts);

        return $drafts->filter(static fn (Section $draft): bool => OtherSites::showSection($actor, $draft, PublishingStudioPermission::PublishWorkspace->value))->values();
    }

    public static function isReadyToPublish(?Model $workspace): bool
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return false;
        }

        return $workspace instanceof Workspace
            && in_array($workspace->status, [WorkspaceStatusEnum::Approved, WorkspaceStatusEnum::Scheduled], true);
    }

    /** Returns false, publishing nothing, when the model is not a workspace. */
    public static function publish(Application $app, ?Model $workspace, ?Authenticatable $actor): bool
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return false;
        }

        if (! $workspace instanceof Workspace) {
            return false;
        }

        Gate::authorize('publish', $workspace);

        $app->make(Publisher::class)->publish($workspace, $actor);

        return true;
    }

    /**
     * Finds a section's draft by its own address, outside its workspace, for someone who may use that workspace, until
     * it has been published or discarded.
     *
     * @param  Builder<Model>  $sections  the sections the person may reach
     * @param  bool  $alreadyOpen  whether the draft is on the person's screen, where it stays when workspaces are switched off
     */
    public static function openDraftByKey(Builder $sections, int|string $key, ?Authenticatable $actor, bool $alreadyOpen = false): ?Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        if (! CapellCore::isPackageInstalled('capell-app/publishing-studio')) {
            return null;
        }

        // With workspaces switched off nobody can publish a draft, so there is nothing to carry on with.
        if (! $alreadyOpen && ! PublishingStudioSettings::workspacesEnabled()) {
            return null;
        }

        if (! $actor instanceof Authenticatable) {
            return null;
        }

        $draft = $sections
            ->withoutGlobalScope(WorkspaceContextScope::class)
            ->whereKey($key)
            ->where($sections->qualifyColumn('workspace_id'), '>', 0)
            ->whereNull($sections->qualifyColumn('deleted_at'))
            ->first();

        $workspace = $draft instanceof Model ? self::workspaceFor($draft) : null;

        return $workspace instanceof Workspace
            && ($workspace->isEditable() || $workspace->status->isInApprovalPipeline())
            && WorkspaceAccess::actorCanUseWorkspace($actor, $workspace) ? $draft : null;
    }

    /** False for a draft that has gone to review, been published or been discarded. */
    public static function takesChanges(Model $record): bool
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return true;
        }

        $workspaceId = $record->getAttribute('workspace_id');
        $workspace = is_numeric($workspaceId) && $workspaceId > 0 ? self::workspaceFor($record) : null;

        return ! $workspace instanceof Workspace || $workspace->isEditable();
    }

    /**
     * Publishing Studio's own buttons that take a draft to the point where it can be published.
     *
     * @return list<Action>
     */
    public static function approvalActions(?Model $workspace): array
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return [];
        }

        return $workspace instanceof Workspace
            ? [SubmitForApprovalAction::make()->record($workspace), ApproveAction::make()->record($workspace)]
            : [];
    }

    /** What happens next to a draft, and that someone else does it when this person cannot. */
    public static function nextStep(?Model $workspace): ?string
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        if (! $workspace instanceof Workspace) {
            return null;
        }

        [$ability, $line, $button] = match ($workspace->status) {
            WorkspaceStatusEnum::Open => ['submitForApproval', 'draft_open', 'capell-admin::workspace.actions.submit_for_approval'],
            WorkspaceStatusEnum::InReview => ['approve', 'draft_in_review', ''],
            WorkspaceStatusEnum::Approved, WorkspaceStatusEnum::Scheduled => ['publish', 'draft_approved', 'capell-layout-builder::sections.button.publish'],
            default => [null, '', ''],
        };

        if ($ability === null) {
            return null;
        }

        $lines = [(string) __('capell-layout-builder::sections.message.' . $line, [
            'action' => (string) __($button),
            'given' => $workspace->currentRoundApprovals()->count(),
            'needed' => $workspace->requiredApprovalLevels(),
        ])];

        if (Gate::denies($ability, $workspace)) {
            $lines[] = (string) __('capell-layout-builder::sections.message.draft_ask');
        }

        return implode(' ', $lines);
    }
}
