<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Resources\Sections\Pages;

use Capell\Admin\Filament\Actions\DeleteAction;
use Capell\Admin\Filament\Actions\ReplicateAction;
use Capell\Admin\Filament\Concerns\HasAncestorBreadcrumbs;
use Capell\Admin\Filament\Concerns\HasBlueprintRelationManagers;
use Capell\Admin\Filament\Concerns\HasExtensibleRecordHeading;
use Capell\Admin\Support\AdminSurfaceLookup;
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
use Capell\ContentSections\Support\SectionRevisions;
use Capell\ContentSections\Support\SectionUsageWarnings;
use Capell\Core\Facades\CapellCore;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Override;
use Throwable;

/**
 * @property Section $record
 */
#[On('$refresh')]
class EditSection extends EditRecord
{
    use HasAncestorBreadcrumbs;
    use HasBlueprintRelationManagers;
    use HasExtensibleRecordHeading;

    /**
     * Related copies are made during the save, so they must commit or roll back with the section.
     */
    protected ?bool $hasDatabaseTransactions = true;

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

        return new HtmlString(
            __(
                'capell-layout-builder::sections.heading.edit_content_record',
                ['name' => Str::limit($recordTitle instanceof Htmlable ? $recordTitle->toHtml() : $recordTitle, 40)],
            ),
        );
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        $blueprint = $this->record->blueprint;
        $impact = $this->usage()->impactSummary();

        $lines = array_filter([
            $blueprint === null ? null : (string) __('capell-layout-builder::sections.heading.content_blueprint', ['type' => $blueprint->name]),
            $impact,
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

    #[Override]
    protected function getHeaderActions(): array
    {
        /** @var array<Action|ActionGroup> $actions */
        $actions = array_values(array_filter([
            $this->saveAsDraftAction(),
            $this->reviewUsesAction(),
            $this->unpublishAction(),
            $this->cancelScheduledUnpublishAction(),
            $this->publishAction(),
            $this->publishingRevisionsAction(),
            $this->restoreRevisionAction(),
            RestoreAction::make('restore'),
            DeleteAction::make('delete')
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
            ActionGroup::make([
                CreateContentAction::make('create')
                    ->redirectAfterCreate(),
                ReplicateAction::make('replicate')
                    ->replicaModelAction(ReplicateContentAction::class)
                    ->hidden($this->record->trashed()),
            ]),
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

    protected function beforeSave(): void
    {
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
    }

    #[Override]
    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->label(__('capell-layout-builder::sections.button.save_and_publish'));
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
                ['usage' => $this->usage()],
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
            ->visible(fn (): bool => SectionRevisions::history($this->record) !== [])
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
            ->visible(fn (): bool => (int) $this->record->getAttribute('workspace_id') === 0)
            ->action(function (): void {
                $this->saveSectionDraft();
            });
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
            ->action(function (): void {
                try {
                    if (! SectionWorkspaceBridge::publish(app(), $this->workspace(), auth()->user())) {
                        return;
                    }
                } catch (Throwable $throwable) {
                    Notification::make()
                        ->title(__('capell-layout-builder::sections.message.publish_failed'))
                        ->body($throwable->getMessage())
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

    private function unpublishAction(): Action
    {
        return Action::make('unpublish')
            ->label(__('capell-layout-builder::sections.button.unpublish'))
            ->icon('heroicon-o-exclamation-circle')
            ->color('warning')
            ->visible(fn (): bool => (int) $this->record->getAttribute('workspace_id') === 0
                && ! $this->record->isPending()
                && ! $this->record->isExpired())
            ->authorize(fn (): bool => Gate::allows('update', $this->record))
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
            ->authorize(fn (): bool => Gate::allows('update', $this->record))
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

        $result = SectionWorkspaceBridge::saveDraft(
            record: $this->record,
            data: $this->form->getState(),
            user: $user,
            saveRelationships: function (Section $draft): void {
                $this->form->model($draft)->saveRelationships();
            },
        );

        if ($result === null) {
            return;
        }

        Notification::make()
            ->title(__('capell-layout-builder::sections.message.saved_as_draft', ['workspace' => $result['workspaceName']]))
            ->success()
            ->send();

        $this->dispatch('workspace-changed', workspaceId: $result['workspaceId']);

        $this->redirect(
            static::getResource()::getUrl('edit', ['record' => $result['recordKey']]),
            navigate: false,
        );
    }

    private function workspace(): ?Model
    {
        return SectionWorkspaceBridge::workspaceFor($this->record);
    }
}
