<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\Pages\Pages\Concerns;

use Capell\Admin\Actions\Pages\ResolvePublishPanelViewAction;
use Capell\Admin\Actions\Publishing\PublishRecordAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordPublishAction;
use Capell\Admin\Actions\Publishing\UnpublishRecordAction;
use Capell\Admin\Data\Pages\PublishPanelViewData;
use Capell\Core\Data\Publishing\PublicationTransitionResultData;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishAbility;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;

/**
 * Publish, Schedule and Unpublish for the full-screen editor's top bar. They run Core's own page publication Actions,
 * so the rules for who may publish and what blocks a page going live are the page form's.
 */
trait PublishesFromTheVisualEditor
{
    /** Layout changes not saved yet. Publishing now would put the older layout in front of visitors. */
    public bool $layoutHasUnsavedChanges = false;

    #[On('capell-layout-builder-authoring-dirty')]
    public function markLayoutUnsaved(): void
    {
        $this->layoutHasUnsavedChanges = true;
    }

    #[On('capell-layout-builder-authoring-saved')]
    public function markLayoutSaved(): void
    {
        $this->layoutHasUnsavedChanges = false;
    }

    public function publishPageAction(): Action
    {
        return Action::make('publishPage')
            ->label(__('capell-admin::button.publish'))
            ->size('sm')
            ->visible(fn (): bool => $this->canChangePublication() && ! $this->publishState()->isLive())
            ->disabled(fn (): bool => $this->layoutHasUnsavedChanges)
            ->tooltip(function (): ?string {
                $hint = __('capell-layout-builder::message.publish_save_layout_first');

                return $this->layoutHasUnsavedChanges && is_string($hint) ? $hint : null;
            })
            ->requiresConfirmation()
            ->action(fn () => $this->changePublication(
                fn (User $actor): PublicationTransitionResultData => PublishRecordAction::run($this->record, $actor),
                __('capell-admin::message.published_notification'),
            ));
    }

    public function schedulePageAction(): Action
    {
        return Action::make('schedulePage')
            ->label(__('capell-admin::button.schedule'))
            ->icon('heroicon-m-calendar')
            ->visible(fn (): bool => $this->canChangePublication() && ! $this->publishState()->isLive() && ! $this->publishState()->isExpired())
            ->disabled(fn (): bool => $this->layoutHasUnsavedChanges)
            ->schema([
                DateTimePicker::make('publish_at')
                    ->label(__('capell-admin::publish_panel.schedule'))
                    ->seconds(false)
                    ->required()
                    ->minDate(now())
                    ->rules(['after:now']),
            ])
            ->action(fn (array $data) => $this->changePublication(
                fn (User $actor): PublicationTransitionResultData => ScheduleRecordPublishAction::run($this->record, $actor, CarbonImmutable::parse((string) $data['publish_at'])),
                __('capell-admin::message.scheduled_publish_notification'),
            ));
    }

    public function unpublishPageAction(): Action
    {
        return Action::make('unpublishPage')
            ->label(__('capell-admin::button.unpublish'))
            ->icon('heroicon-m-eye-slash')
            ->visible(fn (): bool => $this->canChangePublication() && $this->publishState()->isLive())
            ->requiresConfirmation()
            ->modalDescription(__('capell-admin::message.unpublish_page_confirmation'))
            ->action(fn () => $this->changePublication(
                fn (User $actor): PublicationTransitionResultData => UnpublishRecordAction::run($this->record, $actor),
                __('capell-admin::message.unpublished_notification'),
            ));
    }

    /**
     * Someone whose changes to this page go to review sends them from the page form, where the review starts.
     */
    public function sendsChangesForReview(): bool
    {
        return PageReviewGuard::requiresReview(Filament::auth()->user(), $this->record, includingStagedCopies: true);
    }

    public function publishState(): PublishPanelViewData
    {
        return ResolvePublishPanelViewAction::run($this->record);
    }

    private function canChangePublication(): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof User
            && ! $this->record->trashed()
            && ! $this->sendsChangesForReview()
            && ! PageReviewGuard::refusesPublicationChange($actor, $this->record)
            && Gate::forUser($actor)->allows('update', $this->record)
            && PublishAbility::allows($actor, $this->record);
    }

    /** @param Closure(User): PublicationTransitionResultData $transition */
    private function changePublication(Closure $transition, string $message): void
    {
        $actor = Filament::auth()->user();

        abort_unless($actor instanceof User && $this->canChangePublication(), 403);

        if (! $transition($actor)->changed()) {
            Notification::make()
                ->title(__('capell-layout-builder::message.publication_not_changed'))
                ->warning()
                ->send();

            return;
        }

        $this->record->refresh();

        $publicPageUrl = $this->publicPageUrl();

        Notification::make()
            ->title($message)
            ->success()
            ->actions($publicPageUrl === null ? [] : [
                Action::make('view-page')
                    ->label(__('capell-admin::button.view_page'))
                    ->url($publicPageUrl)
                    ->openUrlInNewTab()
                    ->button(),
            ])
            ->send();
    }
}
