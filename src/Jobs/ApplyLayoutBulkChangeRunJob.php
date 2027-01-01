<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Jobs;

use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Actions\Extensions\RunUnderPackageAdmissionAction;
use Capell\LayoutBuilder\Actions\BulkChanges\ApplyLayoutBulkChangeRunAction;
use Capell\LayoutBuilder\Enums\LayoutBulkChangeRunStatus;
use Capell\LayoutBuilder\LayoutBuilderServiceProvider;
use Capell\LayoutBuilder\Models\LayoutBulkChangeRun;
use Capell\LayoutBuilder\Support\LayoutBuilderPermissionRegistrar;
use Capell\LayoutBuilder\Support\LayoutBulkChangeOutcome;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class ApplyLayoutBulkChangeRunJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        private readonly int $runId,
        private readonly ?int $actorId = null,
    ) {}

    /** A job queued before Layout Builder was disabled changes no layouts; the run stays queued. */
    public function handle(): void
    {
        RunUnderPackageAdmissionAction::run(LayoutBuilderServiceProvider::$packageName, $this->apply(...));
    }

    public function failed(Throwable $throwable): void
    {
        $run = LayoutBulkChangeRun::query()->find($this->runId);

        if ($run instanceof LayoutBulkChangeRun && ! $this->isDone($run)) {
            $run->forceFill([
                'status' => LayoutBulkChangeRunStatus::Failed,
                'summary' => [
                    'error' => $throwable->getMessage(),
                ],
            ])->save();

            $this->tellWhoApprovedIt(Notification::make()
                ->title(__('capell-layout-builder::message.bulk_change_failed'))
                ->body(__('capell-layout-builder::message.bulk_change_failed_body'))
                ->danger());
        }
    }

    private function apply(): void
    {
        $run = LayoutBulkChangeRun::query()->find($this->runId);

        // Delivered twice: the first delivery did the work and said so.
        if (! $run instanceof LayoutBulkChangeRun || $this->isDone($run)) {
            return;
        }

        if (! $this->queuedActorMayApply($run)) {
            $run->forceFill([
                'status' => LayoutBulkChangeRunStatus::Failed,
                'summary' => [
                    ...($run->summary ?? []),
                    'error' => __('capell-layout-builder::message.bulk_change_actor_unauthorized'),
                ],
            ])->save();

            $this->tellWhoApprovedIt(Notification::make()
                ->title(__('capell-layout-builder::message.bulk_change_failed'))
                ->body(__('capell-layout-builder::message.bulk_change_not_allowed_body'))
                ->danger());

            return;
        }

        $summary = ApplyLayoutBulkChangeRunAction::run($run, $this->actorId);

        $this->tellWhoApprovedIt(LayoutBulkChangeOutcome::notification($summary));
    }

    private function isDone(LayoutBulkChangeRun $run): bool
    {
        return in_array($run->status, [LayoutBulkChangeRunStatus::Applied, LayoutBulkChangeRunStatus::PartiallyApplied], true);
    }

    /** The work ends after the person has left the screen, and no screen shows how it went. */
    private function tellWhoApprovedIt(Notification $notification): void
    {
        $person = $this->actor();

        if (! $person instanceof Model) {
            return;
        }

        // The layouts are changed by now. A message that cannot be sent must not make the run look failed.
        try {
            $notification->sendToDatabase($person);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    private function queuedActorMayApply(LayoutBulkChangeRun $run): bool
    {
        if ($this->actorId === null) {
            return true;
        }

        if ((int) $run->queued_by !== $this->actorId) {
            return false;
        }

        $actor = $this->actor();

        return $actor instanceof Authenticatable
            && CapellAbility::allowsFor($actor, LayoutBuilderPermissionRegistrar::bulkMutateLayoutsPermission());
    }

    private function actor(): ?Model
    {
        $userModel = config('auth.providers.users.model');

        if ($this->actorId === null || ! is_string($userModel) || ! is_a($userModel, Model::class, true)) {
            return null;
        }

        return $userModel::query()->whereKey($this->actorId)->first();
    }
}
