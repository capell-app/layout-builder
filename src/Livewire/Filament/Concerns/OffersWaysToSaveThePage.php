<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;
use Capell\Admin\Filament\Components\Forms\ScheduleDateTimePicker;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Core\Models\Page;
use Filament\Actions\Action;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Size;

/**
 * The buttons themselves. Every one that stores something calls `savePageAs()`, which takes unsaved text and layout
 * changes along; the guard in VisualEditorSavingTest goes through all that Core can offer.
 */
trait OffersWaysToSaveThePage
{
    public function buttonFor(SaveButtonEnum|SaveMenuEnum $way): Action
    {
        return match ($way) {
            SaveButtonEnum::Save => $this->savePageAction,
            SaveButtonEnum::Publish => $this->publishPageAction,
            SaveButtonEnum::SaveDraft => $this->savePageDraftAction,
            SaveButtonEnum::SendForReview => $this->sendPageForReviewAction,
            SaveMenuEnum::SaveDraft => $this->savePageDraftAction,
            SaveMenuEnum::SaveAsDraft => $this->savePageAsDraftAction,
            SaveMenuEnum::Schedule => $this->schedulePageAction,
            SaveMenuEnum::Unpublish => $this->unpublishPageAction,
        };
    }

    public function savePageAction(): Action
    {
        return $this->barButton('savePage', SaveButtonEnum::Save)
            ->action(fn (): bool => $this->savePageAs(SaveButtonEnum::Save));
    }

    public function publishPageAction(): Action
    {
        return $this->barButton('publishPage', SaveButtonEnum::Publish)
            ->action(fn (): bool => $this->savePageAs(SaveButtonEnum::Publish));
    }

    public function savePageDraftAction(): Action
    {
        return $this->barButton('savePageDraft', SaveButtonEnum::SaveDraft)
            // Alone it is the main button; otherwise it stands behind the arrow.
            ->color(fn (): string => $this->pageSaving?->main === SaveButtonEnum::SaveDraft ? 'primary' : 'gray')
            ->icon(fn (): ?string => $this->pageSaving?->main === SaveButtonEnum::SaveDraft ? null : SaveMenuEnum::SaveDraft->getIcon())
            ->visible(fn (): bool => $this->savesInPageDraft && $this->pageSaving?->offers(SaveButtonEnum::SaveDraft) === true)
            ->action(fn (): bool => $this->savePageAs(SaveButtonEnum::SaveDraft));
    }

    /** Where a copy of the page is reviewed, that starts in the page form. Otherwise the draft is what somebody looks at. */
    public function sendPageForReviewAction(): Action
    {
        return $this->barButton('sendPageForReview', SaveButtonEnum::SendForReview)
            ->action(function (): void {
                if (! $this->savesInPageDraft) {
                    if ($this->hasUnsavedChanges()) {
                        $this->tellNothingWasSaved((string) __('capell-layout-builder::message.changes_need_review'));

                        return;
                    }

                    $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->page]));

                    return;
                }

                $this->sendPageForReview();
            });
    }

    public function savePageAsDraftAction(): Action
    {
        return $this->menuItem('savePageAsDraft', SaveMenuEnum::SaveAsDraft)
            ->action(fn (): bool => $this->savePageAs(SaveMenuEnum::SaveAsDraft));
    }

    public function schedulePageAction(): Action
    {
        $zone = fn (): string => ScheduleTime::zoneFor($this->page instanceof Page ? $this->page : null);

        return $this->menuItem('schedulePage', SaveMenuEnum::Schedule)
            ->visible(fn (): bool => $this->savesInPageDraft && ($this->pageSaving?->offers(SaveMenuEnum::Schedule) === true || $this->pageSaving?->line?->canChangeSchedule === true))
            ->modalSubmitActionLabel(SaveMenuEnum::Schedule->getLabel())
            ->fillForm(fn (): array => $this->pageDates())
            ->schema([
                ScheduleDateTimePicker::make('goes_live_on')
                    ->label(__('capell-admin::page_saving.goes_live_on'))
                    ->zone($zone)
                    // A page that is live can be given the day it comes down alone.
                    ->required(fn (Get $get): bool => ! $this->pageIsLive() || blank($get('comes_down_on'))),
                ScheduleDateTimePicker::make('comes_down_on')
                    ->label(__('capell-admin::page_saving.comes_down_on'))
                    ->zone($zone)
                    ->required(false)
                    ->after('goes_live_on')
                    ->validationMessages(['after' => __('capell-admin::page_saving.comes_down_first')]),
            ])
            ->action(function (array $data): void {
                $this->savePageAs(SaveMenuEnum::Schedule, [
                    'goes_live_on' => is_string($data['goes_live_on'] ?? null) ? $data['goes_live_on'] : null,
                    'comes_down_on' => is_string($data['comes_down_on'] ?? null) ? $data['comes_down_on'] : null,
                ]);
            });
    }

    public function unpublishPageAction(): Action
    {
        return $this->menuItem('unpublishPage', SaveMenuEnum::Unpublish)
            ->requiresConfirmation()
            ->modalDescription(fn (): string => implode(' ', array_filter([
                $this->heldBySomeoneElseWarning(),
                (string) __('capell-admin::page_saving.unpublish_body'),
            ])))
            ->modalSubmitActionLabel(SaveMenuEnum::Unpublish->getLabel())
            ->action(fn () => $this->unpublishPage());
    }

    public function discardPageDraftAction(): Action
    {
        return Action::make('discardPageDraft')
            ->label(__('capell-admin::page_saving.discard'))
            ->link()
            ->size(Size::ExtraSmall)
            ->color('gray')
            ->visible(fn (): bool => $this->savesInPageDraft && $this->pageSaving?->line?->canDiscard === true)
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::page_saving.discard_title'))
            ->modalDescription(fn (): string => implode(' ', array_filter([
                $this->pageIsLive() ? (string) __('capell-admin::page_saving.discard_body') : (string) __('capell-admin::page_saving.discard_body_not_live'),
                $this->hasUnsavedChanges() ? (string) __('capell-layout-builder::message.discard_takes_unsaved') : null,
            ])))
            ->modalSubmitActionLabel(__('capell-admin::page_saving.discard'))
            ->action(fn () => $this->discardPageDraft());
    }

    public function cancelPageDatesAction(): Action
    {
        return Action::make('cancelPageDates')
            ->label(__('capell-admin::page_saving.cancel'))
            ->link()
            ->size(Size::ExtraSmall)
            ->color('gray')
            ->visible(fn (): bool => $this->savesInPageDraft && $this->pageSaving?->line?->canChangeSchedule === true)
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::page_saving.cancel_schedule_title'))
            ->modalDescription(__('capell-admin::page_saving.cancel_schedule_body'))
            ->modalSubmitActionLabel(__('capell-admin::page_saving.cancel_schedule'))
            ->action(fn () => $this->cancelPageDates());
    }

    /** Asked when other pages change too, or something else has to be known first. Nothing is stored until it is answered. */
    public function answerSaveQuestionAction(): Action
    {
        return Action::make('answerSaveQuestion')
            ->requiresConfirmation()
            ->modalHeading(fn (): string => ($this->saveQuestion['live'] ?? false)
                ? (string) __('capell-admin::page_drafts.live_changed_title')
                : (string) $this->askedWay()?->getLabel())
            ->modalDescription(fn (): string => implode(' ', $this->saveQuestion['sentences'] ?? []))
            ->modalSubmitActionLabel(fn (): string => ($this->saveQuestion['live'] ?? false)
                ? (string) __('capell-admin::page_drafts.live_changed_replace')
                : (string) $this->askedWay()?->getLabel())
            // Where visitors would see the change at once, the draft is one press away.
            ->extraModalFooterActions(fn (Action $action): array => $this->askedWay() === SaveButtonEnum::Save && $this->pageSaving?->offers(SaveMenuEnum::SaveAsDraft) === true
                ? [$action->makeModalSubmitAction('saveAsDraftInstead', ['asDraft' => true])
                    ->label(SaveMenuEnum::SaveAsDraft->getLabel())
                    ->color('gray')]
                : [])
            ->action(function (Action $action, array $arguments): void {
                $question = $this->saveQuestion;
                $way = ($arguments['asDraft'] ?? false) === true ? SaveMenuEnum::SaveAsDraft : $this->askedWay();
                $this->saveQuestion = null;

                if ($question === null || $way === null) {
                    return;
                }

                $isSaved = $this->savePageAs($way, $question['dates'], $question['sentences'], $question['accepted']);

                // The answer led to a second question, which stays open.
                if (! $isSaved && $this->asksBeforeSaving()) {
                    $action->halt();
                }
            });
    }

    private function askedWay(): SaveButtonEnum|SaveMenuEnum|null
    {
        $way = $this->saveQuestion['way'] ?? '';

        return SaveButtonEnum::tryFrom($way) ?? SaveMenuEnum::tryFrom($way);
    }

    private function barButton(string $name, SaveButtonEnum $way): Action
    {
        return Action::make($name)
            ->label($way->getLabel())
            ->color('primary')
            ->size(Size::Small)
            ->button()
            ->visible(fn (): bool => $this->pageSaving?->offers($way) === true);
    }

    private function menuItem(string $name, SaveMenuEnum $way): Action
    {
        return Action::make($name)
            ->label($way->getLabel())
            ->icon($way->getIcon())
            ->visible(fn (): bool => $this->savesInPageDraft && $this->pageSaving?->offers($way) === true);
    }
}
