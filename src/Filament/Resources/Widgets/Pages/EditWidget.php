<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\Widgets\Pages;

use Capell\Admin\Filament\Actions\DeleteAction;
use Capell\Admin\Filament\Actions\ReplicateAction;
use Capell\Admin\Filament\Concerns\HasBlueprintRelationManagers;
use Capell\Admin\Filament\Concerns\HasConfigurableFormActionPosition;
use Capell\Admin\Filament\Concerns\HasExtensibleRecordHeading;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Concerns\KeepsTypedWork;
use Capell\Admin\Filament\Concerns\SavesAllOrNothing;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\LayoutBuilder\Actions\BuildWidgetDeletionImpactAction;
use Capell\LayoutBuilder\Actions\MergeWidgetMetadataAction;
use Capell\LayoutBuilder\Enums\ResourceEnum;
use Capell\LayoutBuilder\Filament\Actions\CreateWidgetAction;
use Capell\LayoutBuilder\Filament\Resources\Layouts\Tables\LayoutsTable;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\PublicPageText\PageTextWidgetKeys;
use Carbon\CarbonInterface;
use Filament\Actions\ActionGroup;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Override;

/**
 * @property Widget $record
 */
class EditWidget extends EditRecord
{
    use HasBlueprintRelationManagers;
    use HasConfigurableFormActionPosition;
    use HasExtensibleRecordHeading;
    use HasPrimaryHeaderAction;
    use KeepsTypedWork;
    use SavesAllOrNothing;

    /** The key under which layouts show the page's text by this widget, before it is saved. */
    private ?string $pageTextKey = null;

    /** @return class-string<resource> */
    #[Override]
    public static function getResource(): string
    {
        return AdminSurfaceLookup::resource(ResourceEnum::Widget);
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        $recordTitle = $this->getRecordTitle();

        return (string) __('capell-layout-builder::heading.edit_widget_record', [
            'name' => Str::limit($recordTitle instanceof Htmlable ? strip_tags($recordTitle->toHtml()) : $recordTitle, 40),
        ]);
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        $subheading = '';

        $type = $this->record->type;

        if ($type !== null) {
            $subheading .= __('capell-layout-builder::heading.widget_type', [
                'type' => e($type->name),
            ]);
        }

        if ($this->record->isDisabled()) {
            if ($subheading !== '') {
                $subheading .= ' | ';
            }

            $subheading .= '<span class="text-red-600 dark:text-red-400 font-medium">'
                . __('capell-admin::generic.disabled') . '</span>';
        }

        $impact = BuildWidgetDeletionImpactAction::run($this->record);

        if ($subheading !== '') {
            $subheading .= ' | ';
        }

        $subheading .= $impact->layouts === 0
            ? '<span class="text-amber-600 dark:text-amber-400 font-medium">'
                . __(
                    $impact->isAuthoritative
                        ? 'capell-layout-builder::table.widget_usage_unused'
                        : 'capell-layout-builder::table.widget_usage_no_tracked_uses',
                )
                . '</span>'
            : trans_choice('capell-layout-builder::table.widget_usage_layouts', $impact->layouts, ['count' => $impact->layouts]);

        return new HtmlString($subheading);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];

        foreach (['margin', 'padding'] as $key) {
            if (is_string($meta[$key] ?? null)) {
                $meta[$key] = [$meta[$key]];
            }
        }

        if ($meta !== []) {
            $data['meta'] = $meta;
        }

        return $data;
    }

    /** @return list<string> */
    protected function savedWithRecord(): array
    {
        return ['widgetAssets'];
    }

    protected function beforeSave(): void
    {
        $key = $this->record->getOriginal('key');
        $this->pageTextKey = is_string($key) && $this->printsPageText($key) ? $key : null;
    }

    protected function afterSave(): void
    {
        if ($this->pageTextKey !== null && ! $this->printsPageText($this->pageTextKey)) {
            Notification::make()
                ->warning()
                ->title(__('capell-layout-builder::message.widget_page_text_gone_title'))
                ->body(__('capell-layout-builder::message.widget_page_text_gone_body'))
                ->persistent()
                ->send();
        }

        if ($this->record->isDirty('updated_at') && $this->record->updated_at instanceof CarbonInterface) {
            $this->dispatch(
                'model-updated',
                date: $this->record->updated_at->toDateTimeString(),
                diffSeconds: now()->diffInSeconds($this->record->updated_at),
            );
        }

        $this->notifyEditRecordHeadingSaved();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['blueprint_id']);

        $existingMeta = is_array($this->record->meta) ? $this->record->meta : [];
        $submittedMeta = is_array($data['meta'] ?? null) ? $data['meta'] : [];

        if ($existingMeta !== [] || $submittedMeta !== []) {
            $data['meta'] = MergeWidgetMetadataAction::run($existingMeta, $submittedMeta);
        }

        return $data;
    }

    #[Override]
    protected function getActions(): array
    {
        return $this->getBaseHeaderActions();
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function getBaseHeaderActions(): array
    {
        return [
            RestoreAction::make('restore'),
            DeleteAction::make('delete')
                ->modalHeading(__('capell-layout-builder::widget.delete_modal.heading'))
                ->modalDescription(fn (Widget $record): string => __('capell-layout-builder::widget.delete_modal.description') . ' ' . $this->deletionImpactDescription($record)),
            ForceDeleteAction::make('forceDelete')
                ->modalHeading(__('capell-layout-builder::widget.force_delete_modal.heading'))
                ->modalDescription(fn (Widget $record): string => trim(__('capell-layout-builder::widget.force_delete_modal.description') . ' ' . $this->pageItemsDescription($record))),
            LayoutsTable::getBulkChangeLayoutsAction(sourceWidget: $this->record),
            ActionGroup::make([
                CreateWidgetAction::make('create')
                    ->redirectAfterCreate(),
                ReplicateAction::make('replicate')
                    ->hidden($this->record->trashed()),
            ]),
        ];
    }

    protected function getPositionedFormActions(): array
    {
        return [
            $this->getSaveFormAction(),
            $this->getCancelFormAction(),
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function getPositionedHeaderFormActions(): array
    {
        return [
            $this->getSaveFormAction()
                ->submit(null)
                ->action(function (): void {
                    $this->save();
                }),
            $this->getCancelFormAction(),
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function getRecordSwitcherColumns(): array
    {
        return ['name', 'admin'];
    }

    protected function selectChangerItemLabel(Widget $model): string
    {
        return $model->name;
    }

    protected function wasRecentlyChanged(string $attribute = 'updated_at'): bool
    {
        $model = $this->getModel();

        $updated_at = $model::query()
            ->whereKey($this->record->id)
            ->value($attribute);

        return $updated_at === null || $this->record->updated_at > $updated_at;
    }

    private function printsPageText(string $key): bool
    {
        $widgets = resolve(PageTextWidgetKeys::class);
        $widgets->forget();

        return $widgets->printsPageText($key);
    }

    /** The items pages placed in the widget go with it, which is more than the widget itself shows. */
    private function pageItemsDescription(Widget $record): ?string
    {
        $placed = WidgetAsset::query()->where('widget_id', $record->getKey())->whereNotNull('pageable_id')->distinct()->select(['pageable_type', 'pageable_id'])->toBase();
        $pages = $record->getConnection()->query()->fromSub($placed, 'placed')->count();

        return $pages === 0 ? null : trans_choice('capell-layout-builder::widget.force_delete_modal.page_items', $pages, ['count' => $pages]);
    }

    private function deletionImpactDescription(Widget $record): string
    {
        $impact = BuildWidgetDeletionImpactAction::run($record);

        if ($impact->layouts === 0 && $impact->isReferencedOutsideLayouts) {
            return (string) __('capell-layout-builder::message.widget_delete_impact_kept_elsewhere');
        }

        if ($impact->layouts === 0 && $impact->isAuthoritative) {
            return (string) __('capell-layout-builder::message.widget_delete_impact_unused');
        }

        if ($impact->layouts === 0) {
            return (string) __('capell-layout-builder::message.widget_delete_impact_no_tracked_uses');
        }

        return trans_choice(
            'capell-layout-builder::message.widget_delete_impact_layouts',
            $impact->layouts,
            ['count' => $impact->layouts],
        );
    }
}
