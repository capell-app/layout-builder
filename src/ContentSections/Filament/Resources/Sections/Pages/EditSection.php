<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Resources\Sections\Pages;

use Capell\Admin\Filament\Actions\DeleteAction;
use Capell\Admin\Filament\Actions\ReplicateAction;
use Capell\Admin\Filament\Concerns\HasAncestorBreadcrumbs;
use Capell\Admin\Filament\Concerns\HasBlueprintRelationManagers;
use Capell\Admin\Filament\Concerns\HasExtensibleRecordHeading;
use Capell\Admin\Filament\Concerns\KeepsTypedWork;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\ContentSections\Actions\BuildSectionRevisionSnapshotAction;
use Capell\ContentSections\Actions\BuildSectionUsageSummaryAction;
use Capell\ContentSections\Actions\CancelScheduledSectionUnpublishAction;
use Capell\ContentSections\Actions\ReplicateContentAction;
use Capell\ContentSections\Actions\RestoreSectionRevisionAction;
use Capell\ContentSections\Actions\UnpublishSectionAction;
use Capell\ContentSections\Bridges\PublishingStudio\SectionWorkspaceBridge;
use Capell\ContentSections\Data\SectionUsageSummaryData;
use Capell\ContentSections\Enums\LivewireComponentsEnum;
use Capell\ContentSections\Enums\ResourceEnum;
use Capell\ContentSections\Filament\Actions\CreateContentAction;
use Capell\ContentSections\Filament\Resources\Sections\Widgets\SectionAlertsWidget;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionReview;
use Capell\ContentSections\Support\SectionRevisions;
use Capell\ContentSections\Support\SectionUsageWarnings;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Publishing\PublishAbility;
use Capell\LayoutBuilder\Bridges\PublishingStudio\WidgetItemDraftBridge;
use Capell\LayoutBuilder\Support\WidgetItemFormOpening;
use Capell\LayoutBuilder\Support\WidgetItemFormState;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\RelationManagers\RelationManagerConfiguration;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Override;
use RuntimeException;
use Throwable;

/**
 * @property Section $record
 * @property-read bool $needsPublishRight
 */
#[On('$refresh')]
class EditSection extends EditRecord
{
    use HasAncestorBreadcrumbs;
    use HasBlueprintRelationManagers {
        getAllRelationManagers as private everyRelationManager;
    }
    use HasExtensibleRecordHeading;
    use KeepsTypedWork;

    /** @var array{drafts: bool, version: string}|null What the form was opened on. */
    #[Locked]
    public ?array $formOpening = null;

    /**
     * Related copies are made during the save, so they must commit or roll back with the section.
     */
    protected ?bool $hasDatabaseTransactions = true;

    /** Whether the save asked for in this request was made, or refused with the reason shown. */
    protected bool $formWasSaved = false;

    /** @var array<string, mixed>|null The section as it was before this save, kept to record a revision afterwards. */
    private ?array $revisionBefore = null;

    #[Override]
    public static function getResource(): string
    {
        return AdminSurfaceLookup::resource(ResourceEnum::Section);
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        if (filled(static::$title)) {
            return static::$title;
        }

        $recordTitle = $this->getRecordTitle();

        return (string) __(
            'capell-layout-builder::sections.heading.edit_content_record',
            ['name' => Str::limit($recordTitle instanceof Htmlable ? strip_tags($recordTitle->toHtml()) : $recordTitle, 40)],
        );
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        $blueprint = $this->record->blueprint;
        $impact = $this->liveUsage()->impactSummary();

        $lines = array_filter([
            $blueprint === null ? null : (string) __('capell-layout-builder::sections.heading.content_blueprint', ['type' => $blueprint->name]),
            $impact,
            SectionWorkspaceBridge::nextStep($this->draftWorkspace()),
            $this->draftInReview() instanceof Model
                ? (string) __('capell-layout-builder::sections.message.draft_sent_to_review')
                : null,
            WidgetItemDraftBridge::hasDraftOutOfReach($this->record, auth()->user())
                ? (string) __('capell-layout-builder::message.item_draft_out_of_reach')
                : null,
        ]);

        if ($lines === []) {
            return null;
        }

        $escaped = [];

        foreach ($lines as $line) {
            $escaped[] = e($line);
        }

        return new HtmlString(implode(' &middot; ', $escaped));
    }

    /** Published pages show this section and this person may not publish them. A draft of it is still theirs to write. */
    #[Computed]
    public function needsPublishRight(): bool
    {
        return SectionReview::isNeeded(auth()->user(), $this->record);
    }

    /**
     * A draft that has gone to review is shown as it will be published, and cannot be changed. Nor can a section that
     * is not theirs to change, when what they type has no draft to go to.
     */
    #[Override]
    public function form(Schema $schema): Schema
    {
        return parent::form($schema)->disabled(! SectionWorkspaceBridge::takesChanges($this->record) || $this->isOnlyToRead());
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        $copy = ReplicateAction::make('replicate')
            ->replicaModelAction(ReplicateContentAction::class)
            ->hidden($this->record->trashed());
        // Their way on, so it is not one of the things to find in a menu.
        $copyStandsAlone = $this->isOnlyToRead();

        /** @var array<Action|ActionGroup> $actions */
        $actions = array_values(array_filter([
            $this->saveAsDraftAction(),
            $this->openDraftAction(),
            $this->reviewUsesAction(),
            $this->unpublishAction(),
            $this->cancelScheduledUnpublishAction(),
            ...$this->approvalActions(),
            $this->publishAction(),
            $this->publishingRevisionsAction(),
            $this->restoreRevisionAction(),
            $copyStandsAlone ? $copy : null,
            RestoreAction::make('restore'),
            DeleteAction::make('delete')
                ->visible(fn (): bool => SectionWorkspaceBridge::takesChanges($this->record))
                ->modalHeading(__('capell-layout-builder::sections.section.delete_modal.heading'))
                ->modalDescription(fn (): HtmlString => SectionUsageWarnings::describe(
                    $this->usage(),
                    'capell-layout-builder::sections.section.delete_modal.description',
                    alwaysDescribeConsequence: true,
                )),
            ForceDeleteAction::make('forceDelete')
                ->modalHeading(__('capell-layout-builder::sections.section.force_delete_modal.heading'))
                ->modalDescription(fn (): HtmlString => SectionUsageWarnings::describe(
                    $this->usage(),
                    'capell-layout-builder::sections.section.force_delete_modal.description',
                    alwaysDescribeConsequence: true,
                )),
            ActionGroup::make(array_values(array_filter([
                CreateContentAction::make('create')
                    ->redirectAfterCreate(),
                $copyStandsAlone ? null : $copy,
            ]))),
        ]));

        return $actions;
    }

    /** @return array<class-string<Widget>> */
    #[Override]
    protected function getHeaderWidgets(): array
    {
        return [
            SectionAlertsWidget::class,
        ];
    }

    #[Override]
    protected function fillForm(): void
    {
        parent::fillForm();

        $this->rememberFormOpening();
    }

    /** A draft on the screen when workspaces are switched off stays there, so that a save can say why it is refused. */
    #[Override]
    protected function resolveRecordFromLivewire(Model $model): Model
    {
        try {
            return parent::resolveRecordFromLivewire($model);
        } catch (ModelNotFoundException $modelNotFoundException) {
            $key = $model->getKey();
            $draft = is_int($key) || is_string($key)
                ? SectionWorkspaceBridge::openDraftByKey(static::getResource()::getEloquentQuery(), $key, auth()->user(), alreadyOpen: true)
                : null;

            return $draft ?? throw $modelNotFoundException;
        }
    }

    /** @return array<class-string<RelationManager>|RelationGroup|RelationManagerConfiguration> */
    #[Override]
    protected function getAllRelationManagers(): array
    {
        return SectionWorkspaceBridge::takesChanges($this->record) ? $this->everyRelationManager() : [];
    }

    protected function beforeSave(): void
    {
        $this->refuseUnlessCurrent();

        if (! SectionWorkspaceBridge::takesChanges($this->record)) {
            $this->refuseSave((string) __('capell-layout-builder::sections.message.draft_closed'));
        }

        // Asked again here: a page that shows the section may have gone live since the screen was drawn.
        if ($this->needsPublishRight) {
            $this->refuseSave(SectionReview::reason());
        }

        $this->revisionBefore = SectionRevisions::available() ? BuildSectionRevisionSnapshotAction::run($this->record) : null;
    }

    protected function afterSave(): void
    {
        if ($this->revisionBefore !== null) {
            $this->record->unsetRelation('translations');

            SectionRevisions::recordSaved($this->record, $this->revisionBefore, BuildSectionRevisionSnapshotAction::run($this->record), auth()->user());
            $this->revisionBefore = null;
        }

        $this->dispatch('refresh-alerts')->to(LivewireComponentsEnum::ContentAssetsTable->value);

        $this->notifyEditRecordHeadingSaved();
        $this->rememberFormOpening();
        $this->formWasSaved = true;
    }

    #[Override]
    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->visible(fn (): bool => SectionWorkspaceBridge::takesChanges($this->record) && ! $this->needsPublishRight)
            ->label(fn (): string => (int) $this->record->getAttribute('workspace_id') === 0
                ? __('capell-layout-builder::sections.button.save_and_publish')
                : __('capell-layout-builder::sections.button.save_draft'));
    }

    private function rememberFormOpening(): void
    {
        $this->formOpening = WidgetItemFormOpening::of($this->record, $this->notInTheForm());
    }

    private function refuseUnlessCurrent(): void
    {
        $refusal = WidgetItemFormOpening::refusal($this->formOpening, $this->record, $this->notInTheForm());

        if ($refusal !== null) {
            $this->refuseSave($refusal);
        }
    }

    /**
     * The publish buttons on this screen set the dates themselves, and only some sections list attachments in the form.
     *
     * @return list<string>
     */
    private function notInTheForm(): array
    {
        return [
            'visible_from',
            'visible_until',
            'deleted_at',
            'order',
            ...(array_key_exists('assets', $this->data ?? []) ? [] : ['assets']),
        ];
    }

    private function refuseSave(string $reason): never
    {
        Notification::make('section-not-saved')
            ->title($reason)
            ->warning()
            ->persistent()
            ->send();

        throw (new Halt)->rollBackDatabaseTransaction();
    }

    private function reviewUsesAction(): Action
    {
        return Action::make('reviewUses')
            ->label(__('capell-layout-builder::sections.button.review_uses'))
            ->icon('heroicon-o-link')
            ->color('gray')
            ->modalHeading(__('capell-layout-builder::sections.heading.usage_breakdown'))
            ->modalContent(fn (): View => view(
                'capell-content-sections::filament.sections.usage-breakdown',
                ['usage' => $this->liveUsage()],
            ))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-layout-builder::sections.button.close'));
    }

    /**
     * Computed once per request; refreshed on every render since this is called
     * fresh for the subheading, the review-uses modal, and every destructive
     * action's confirmation copy on that same request.
     */
    /**
     * Deliberately uncached: every caller (subheading, review-uses modal,
     * unpublish/delete/force-delete confirmations) needs the exact current
     * state, and each of those is itself a single, bounded query pair — never
     * an actual N+1 across page rows.
     */
    private function usage(): SectionUsageSummaryData
    {
        return BuildSectionUsageSummaryAction::run($this->record);
    }

    /** Pages show the live section, so a draft's own uses would say that nobody uses it. */
    private function liveUsage(): SectionUsageSummaryData
    {
        $live = $this->record->workspace_id > 0
            ? Section::query()->withoutGlobalScopes()->where('workspace_id', 0)->where('uuid', $this->record->uuid)->whereNull('deleted_at')->first()
            : null;

        return BuildSectionUsageSummaryAction::run($live ?? $this->record);
    }

    private function publishingRevisionsAction(): ?object
    {
        return SectionWorkspaceBridge::revisionsHeaderAction();
    }

    private function restoreRevisionAction(): ?Action
    {
        if (! SectionRevisions::available()) {
            return null;
        }

        return Action::make('restoreRevision')
            ->label(__('capell-layout-builder::sections.button.restore_revision'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->authorize('update')
            ->visible(fn (): bool => SectionWorkspaceBridge::takesChanges($this->record) && ! $this->needsPublishRight && SectionRevisions::history($this->record) !== [])
            ->modalDescription(__('capell-layout-builder::sections.message.revision_restore_help'))
            ->modalSubmitActionLabel(__('capell-layout-builder::sections.button.restore_revision_confirm'))
            ->schema([
                Select::make('revision')
                    ->label(__('capell-layout-builder::sections.message.revision'))
                    ->options(fn (): array => $this->revisionOptions())
                    ->required(),
            ])
            ->action(function (array $data): void {
                $revision = $data['revision'] ?? null;

                if (! is_numeric($revision)) {
                    return;
                }

                $this->record = RestoreSectionRevisionAction::run($this->record, (int) $revision);
                $this->fillForm();

                Notification::make()
                    ->success()
                    ->title(__('capell-layout-builder::sections.message.revision_restored'))
                    ->send();
            });
    }

    /**
     * @return array<int, string>
     */
    private function revisionOptions(): array
    {
        $options = [];

        foreach (SectionRevisions::history($this->record) as $revision) {
            $time = $revision['created_at'] === null
                ? ''
                : CarbonImmutable::parse($revision['created_at'])->setTimezone(FilamentTimezone::get())->settings(['locale' => app()->getLocale()])->translatedFormat('j M Y H:i T');
            $replacements = ['version' => $revision['version'], 'event' => $revision['event'], 'time' => $time];

            $options[$revision['id']] = $revision['changed'] === []
                ? __('capell-layout-builder::sections.message.revision_option', $replacements)
                : __('capell-layout-builder::sections.message.revision_option_changes', [...$replacements, 'fields' => implode(', ', $revision['changed'])]);
        }

        return $options;
    }

    private function saveAsDraftAction(): ?Action
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        return Action::make('saveAsDraft')
            ->label(__('capell-layout-builder::sections.button.save_as_draft'))
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->visible($this->maySaveAsDraft(...))
            ->action(function (): void {
                $this->saveSectionDraft();
            });
    }

    private function maySaveAsDraft(): bool
    {
        return (WidgetItemDraftBridge::keepsDraftsOf($this->record) || ($this->formOpening['drafts'] ?? false))
            && (int) $this->record->getAttribute('workspace_id') === 0
            && ! $this->openDraft() instanceof Section
            && ! $this->draftInReview() instanceof Model;
    }

    /** Published pages show it, and there is no draft that this person could start here. */
    private function isOnlyToRead(): bool
    {
        return $this->needsPublishRight && ! $this->maySaveAsDraft();
    }

    /**
     * What is on the screen is what goes to review, so an open draft is saved first.
     *
     * @return list<Action>
     */
    private function approvalActions(): array
    {
        return array_map(
            fn (Action $action): Action => $action
                ->before(function (Action $action): void {
                    $this->refuseUnlessCurrent();

                    if (! SectionWorkspaceBridge::takesChanges($this->record)) {
                        return;
                    }

                    $this->formWasSaved = false;
                    $this->save(shouldRedirect: false, shouldSendSavedNotification: false);

                    if (! $this->formWasSaved) {
                        $action->cancel();
                    }
                })
                ->after(fn () => $this->redirect(
                    static::getResource()::getUrl('edit', ['record' => $this->record->getKey()]),
                    navigate: false,
                )),
            SectionWorkspaceBridge::approvalActions($this->draftWorkspace()),
        );
    }

    private function publishAction(): ?Action
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        return Action::make('publish')
            ->label(__('capell-layout-builder::sections.button.publish'))
            ->icon('heroicon-o-rocket-launch')
            ->color('primary')
            ->visible(fn (): bool => (int) $this->record->getAttribute('workspace_id') > 0)
            ->authorize(fn (): bool => SectionWorkspaceBridge::mayPublish($this->workspace()))
            ->disabled(fn (): bool => ! SectionWorkspaceBridge::isReadyToPublish($this->workspace()))
            ->requiresConfirmation()
            ->modalHeading(__('capell-layout-builder::sections.heading.publish_section'))
            ->before(fn () => $this->refuseUnlessCurrent())
            ->action(function (): void {
                try {
                    if (! SectionWorkspaceBridge::publish(app(), $this->workspace(), auth()->user())) {
                        return;
                    }
                } catch (Throwable $throwable) {
                    Notification::make()
                        ->title(__('capell-layout-builder::sections.message.publish_failed'))
                        ->body(FailureReason::of($throwable)->toHtml())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title(__('capell-layout-builder::sections.message.published'))
                    ->success()
                    ->send();

                $this->redirect(
                    static::getResource()::getUrl('edit', ['record' => $this->record->getKey()]),
                    navigate: false,
                );
            });
    }

    private function mayPublishSection(): bool
    {
        $user = auth()->user();

        return $user instanceof AuthenticatedUser && PublishAbility::allows($user, $this->record);
    }

    private function unpublishAction(): Action
    {
        return Action::make('unpublish')
            ->label(__('capell-layout-builder::sections.button.unpublish'))
            ->icon('heroicon-o-exclamation-circle')
            ->color('warning')
            ->visible(fn (): bool => (int) $this->record->getAttribute('workspace_id') === 0
                && ! $this->record->isPending()
                && ! $this->record->isExpired())
            ->authorize($this->mayPublishSection(...))
            ->requiresConfirmation()
            ->modalHeading(__('capell-layout-builder::sections.button.unpublish'))
            ->modalDescription(fn (): HtmlString => SectionUsageWarnings::describe(
                $this->usage(),
                'capell-layout-builder::sections.message.unpublish_section_confirmation',
            ))
            ->action(function (): void {
                $user = auth()->user();

                if (! $user instanceof AuthenticatedUser) {
                    return;
                }

                $result = UnpublishSectionAction::run($this->record, $user);

                if (! $result->changed) {
                    return;
                }

                $this->record->refresh();

                Notification::make()
                    ->title(__('capell-layout-builder::sections.message.unpublished'))
                    ->success()
                    ->send();

                $this->dispatch('refresh-alerts')->to(LivewireComponentsEnum::ContentAssetsTable->value);
            });
    }

    private function cancelScheduledUnpublishAction(): Action
    {
        return Action::make('cancelScheduledUnpublish')
            ->label(__('capell-layout-builder::sections.button.cancel_scheduled_unpublish'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (): bool => (int) $this->record->getAttribute('workspace_id') === 0
                && $this->record->visible_until?->isFuture() === true)
            ->authorize($this->mayPublishSection(...))
            ->requiresConfirmation()
            ->modalHeading(__('capell-layout-builder::sections.button.cancel_scheduled_unpublish'))
            ->modalDescription(__('capell-layout-builder::sections.message.cancel_scheduled_unpublish_confirmation'))
            ->action(function (): void {
                $user = auth()->user();

                if (! $user instanceof AuthenticatedUser) {
                    return;
                }

                $result = CancelScheduledSectionUnpublishAction::run($this->record, $user);

                if (! $result->changed) {
                    return;
                }

                $this->record->refresh();

                Notification::make()
                    ->title(__('capell-layout-builder::sections.message.scheduled_unpublish_cancelled'))
                    ->success()
                    ->send();

                $this->dispatch('refresh-alerts')->to(LivewireComponentsEnum::ContentAssetsTable->value);
            });
    }

    private function saveSectionDraft(): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return;
        }

        $this->authorize('update', $this->record);

        $user = auth()->user();

        if (! $user instanceof AuthenticatedUser) {
            return;
        }

        if ($this->openDraft() instanceof Section) {
            Notification::make()
                ->title(__('capell-layout-builder::sections.message.has_draft'))
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        if ($this->draftInReview() instanceof Model) {
            Notification::make()
                ->title(__('capell-layout-builder::sections.message.draft_sent_to_review'))
                ->body(__('capell-layout-builder::sections.message.nothing_saved'))
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        try {
            $result = DB::transaction(function () use ($user): ?array {
                $this->refuseUnlessCurrent();
                $this->askBeforeReplacingNewerSave('saveSectionDraft');

                return $this->saveFormAsDraft($user);
            });
        } catch (Halt) {
            return;
        }

        if ($result === null) {
            return;
        }

        $this->forgetTypedWork();

        Notification::make()
            ->title(__('capell-layout-builder::sections.message.saved_as_draft', ['workspace' => $result['workspaceName']]))
            ->success()
            ->send();

        $this->dispatch('workspace-changed', workspaceId: $result['workspaceId']);

        $this->redirect(
            static::getResource()::getUrl('edit', ['record' => $result['draft']->getKey()]),
            navigate: false,
        );
    }

    /**
     * Filament saves the section's words and pictures while it reads the form, so the draft is made first, as soon as
     * the values are valid, and the form is moved onto it.
     *
     * @return array{draft: Model, workspaceId: int, workspaceName: string}|null
     */
    private function saveFormAsDraft(AuthenticatedUser $user): ?array
    {
        $saved = null;
        $form = $this->form;

        $form->getState(afterValidate: function (array $data) use ($form, $user, &$saved): void {
            $saved = WidgetItemDraftBridge::save(
                item: $this->record,
                data: $data,
                user: $user,
                saveForm: fn (Model $draft) => $this->saveFormOnto($draft, $data, $form),
            );

            throw_if($saved === null, RuntimeException::class, 'The section draft was not saved.');

            // Filament saves the form's related rows once more when this returns. The draft has them already.
            $form->components([]);
        });

        return $saved;
    }

    /** @param  array<string, mixed>  $data */
    private function saveFormOnto(Model $draft, array $data, Schema $form): void
    {
        $draftData = WidgetItemFormState::picturesOnCopy($data, $this->record, $draft);

        if ($draftData !== $data) {
            $draft->fill($draftData)->save();
        }

        $state = $form->getRawState();
        $state = $state instanceof Arrayable ? $state->toArray() : $state;

        $form->rawState(WidgetItemFormState::onCopy($state, $this->record, $draft))->model($draft);
        // The draft is theirs to write, also when the live section is not. A closed form would leave out what they typed.
        $this->form($form)->disabled(false)->saveRelationships();
    }

    /** The draft of this live section that the person is still working on. */
    private function openDraft(): ?Model
    {
        return WidgetItemDraftBridge::openDraftOf($this->record, auth()->user());
    }

    /** A draft that anyone sent to review. A second one would be refused when it is published. */
    private function draftInReview(): ?Model
    {
        return WidgetItemDraftBridge::draftInReviewOf($this->record);
    }

    /** The person's own open draft, or else the one in review if they may look at it. */
    private function draftToOpen(): ?Model
    {
        $openDraft = $this->openDraft();

        if ($openDraft instanceof Model) {
            return $openDraft;
        }

        $key = $this->draftInReview()?->getKey();

        return is_int($key) || is_string($key)
            ? SectionWorkspaceBridge::openDraftByKey(static::getResource()::getEloquentQuery(), $key, auth()->user())
            : null;
    }

    private function openDraftAction(): ?Action
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        return Action::make('openDraft')
            ->label(__('capell-layout-builder::sections.button.open_draft'))
            ->tooltip(fn (): string => $this->openDraft() instanceof Model
                ? __('capell-layout-builder::sections.button.tip_open_draft')
                : __('capell-layout-builder::sections.button.tip_open_draft_in_review'))
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->visible(fn (): bool => $this->draftToOpen() instanceof Section)
            ->url(fn (): string => static::getResource()::getUrl('edit', ['record' => $this->draftToOpen()?->getKey()]));
    }

    private function draftWorkspace(): ?Model
    {
        return $this->record->workspace_id > 0 ? $this->workspace() : null;
    }

    private function workspace(): ?Model
    {
        return SectionWorkspaceBridge::workspaceFor($this->record);
    }
}
