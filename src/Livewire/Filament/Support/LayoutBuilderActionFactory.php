<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Support;

use BackedEnum;
use Capell\Admin\Actions\ReplicateLayoutAction;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Actions\MergeWidgetMetadataAction;
use Capell\LayoutBuilder\Bridges\HtmlCache\LayoutBuilderHtmlCacheBridge;
use Capell\LayoutBuilder\Bridges\PublishingStudio\WidgetItemDraftBridge;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Exceptions\MissingWidgetAssetException;
use Capell\LayoutBuilder\Exceptions\PageHeadlineNotSavedException;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\DefaultWidgetConfigurator;
use Capell\LayoutBuilder\Filament\Resources\Pages\Tables\PageSelectionTable;
use Capell\LayoutBuilder\Filament\Resources\Sections\Tables\PlaceableSectionTable;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Schemas\WidgetAssetForm;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Schemas\WidgetForm;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Livewire\Filament\WidgetPicker;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Canvas\PanelFormState;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentAccess;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentFields;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Capell\LayoutBuilder\Support\PageHeadline;
use Capell\LayoutBuilder\Support\SharedWidgetAccess;
use Capell\LayoutBuilder\Support\WidgetItemAccess;
use Capell\LayoutBuilder\Support\WidgetItemFormOpening;
use Capell\LayoutBuilder\Support\WidgetItemFormState;
use Capell\LayoutBuilder\Support\Widgets\WidgetPlaces;
use Capell\LayoutBuilder\Support\WidgetSwitches;
use Closure;
use Exception;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TableSelect;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use LogicException;
use RuntimeException;
use Throwable;

final class LayoutBuilderActionFactory
{
    private bool $itemDraftSaved = false;

    public function __construct(private LayoutBuilder $livewire) {}

    public function saveLayoutAction(): Action
    {
        return Action::make('saveLayout')
            ->label(__('capell-layout-builder::button.save_layout'))
            ->tooltip(__('capell-layout-builder::button.save_layout_tooltip'))
            ->color('primary')
            ->size(Size::Small)
            ->button()
            ->disabled(fn (): bool => $this->livewire->pageIsHeldBySomeoneElse)
            ->action(function (Action $action, LayoutBuilder $livewire): void {
                if (! $livewire->saveOutsideThePageDraft()) {
                    $action->failure();

                    return;
                }

                $action->success();
            });
    }

    public function takeOverContentLockAction(): Action
    {
        return Action::make('take-over-content-lock')
            ->label(__('capell-admin::button.take_over_content_lock'))
            ->icon('heroicon-o-lock-open')
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::button.take_over_content_lock'))
            ->modalDescription(__('capell-admin::message.content_lock_takeover_confirmation'))
            ->visible(fn (): bool => $this->livewire->pageIsHeldBySomeoneElse)
            ->action(function (LayoutBuilder $livewire): void {
                $livewire->takeOverPageLock();
            });
    }

    public function duplicateLayoutAction(): Action
    {
        return Action::make('duplicateLayout')
            ->label(__('capell-layout-builder::button.copy_layout'))
            ->groupedIcon('heroicon-o-square-2-stack')
            ->modalWidth(Width::ScreenSmall)
            ->requiresConfirmation()
            ->modalDescription(__('capell-layout-builder::message.copy_layout_confirmation'))
            ->visible(fn (): bool => $this->livewire->inPageContext() && $this->livewire->canEditLayout())
            ->action(function (Action $action, LayoutBuilder $livewire): void {
                $this->duplicateLayout();

                $livewire->layoutUpdated();

                $action->success();
            });
    }

    public function undoLayoutMutationAction(): Action
    {
        return Action::make('undoLayoutMutation')
            ->label(__('capell-layout-builder::button.undo'))
            ->tooltip(__('capell-layout-builder::button.undo_tooltip'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->size(Size::Small)
            ->iconButton()
            ->extraAttributes(['data-layout-builder-action' => 'undo'])
            ->visible(fn (): bool => $this->livewire->layoutUndoSnapshots !== [])
            ->action(fn (): null => $this->livewire->undoLayoutMutation());
    }

    public function redoLayoutMutationAction(): Action
    {
        return Action::make('redoLayoutMutation')
            ->label(__('capell-layout-builder::button.redo'))
            ->tooltip(__('capell-layout-builder::button.redo_tooltip'))
            ->icon('heroicon-o-arrow-uturn-right')
            ->color('gray')
            ->size(Size::Small)
            ->iconButton()
            ->extraAttributes(['data-layout-builder-action' => 'redo'])
            ->visible(fn (): bool => $this->livewire->layoutRedoSnapshots !== [])
            ->action(fn (): null => $this->livewire->redoLayoutMutation());
    }

    /** Adds the section at once: its key is made for it, and what it needs is chosen in the panel afterwards. */
    public function addContainerAction(): Action
    {
        return Action::make('addContainer')
            ->label(__('capell-layout-builder::button.container'))
            ->tooltip(__('capell-layout-builder::button.add_container'))
            ->icon('heroicon-m-plus')
            ->color('gray')
            ->outlined()
            ->size(Size::Small)
            ->extraAttributes([
                'class' => 'layout-builder-add-container-button',
                'data-layout-builder-action' => 'add-container',
            ])
            ->action(static function (LayoutBuilder $livewire, array $arguments): void {
                $position = $arguments['position'] ?? null;

                $livewire->insertContainerAtPosition(is_numeric($position) ? (int) $position : null);
            });
    }

    public function editContainerAction(): Action
    {
        return Action::make('editContainer')
            ->label(__('capell-layout-builder::button.edit_container'))
            ->groupedIcon('heroicon-o-pencil')
            ->size(Size::Small)
            ->color('gray')
            ->grouped()
            ->record(fn (): Layout => $this->livewire->layout)
            ->modalWidth(Width::ScreenLarge)
            ->modalHeading(fn (Action $action): string => $this->labelText($action->getLabel()))
            ->modalSubmitActionLabel(fn (Action $action): string => $this->labelText($action->getLabel()))
            ->schema(
                static fn (LayoutBuilder $livewire, Schema $schema, array $arguments): Schema => $schema->operation('editOption')
                    ->schema($livewire->getContainerSchema($schema, $arguments)),
            )
            ->fillForm(fn (LayoutBuilder $livewire, array $arguments): array => [
                'key' => $arguments['containerKey'],
                'meta' => $livewire->containers[$arguments['containerKey']]['meta'] ?? [],
            ])
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => ! $livewire->containerIsLinkedToPreset($arguments['containerKey']))
            ->action(function (Action $action, LayoutBuilder $livewire, array $data, array $arguments): void {
                $livewire->saveContainer($data, $arguments['containerKey']);

                $action->success();
            });
    }

    public function editLinkedContainerAction(): Action
    {
        return Action::make('editLinkedContainer')
            ->label(__('capell-layout-builder::button.update_linked_container'))
            ->groupedIcon('heroicon-o-arrow-path')
            ->size(Size::Small)
            ->color('warning')
            ->grouped()
            ->record(fn (): Layout => $this->livewire->layout)
            ->modalWidth(Width::ScreenLarge)
            ->modalHeading(
                fn (array $arguments): string|array => __(
                    'capell-layout-builder::heading.update_linked_container',
                    ['key' => (string) str($arguments['containerKey'])->title()],
                ),
            )
            ->modalDescription(function (array $arguments, LayoutBuilder $livewire): string {
                $count = $livewire->linkedPresetUsageCount($arguments['containerKey']);

                return trans_choice('capell-layout-builder::message.update_linked_container_confirmation', $count, ['count' => $count]);
            })
            ->modalSubmitActionLabel(fn (Action $action): string => $this->labelText($action->getLabel()))
            ->schema(
                static fn (LayoutBuilder $livewire, Schema $schema, array $arguments): Schema => $schema->operation('editOption')
                    ->schema($livewire->getContainerSchema($schema, $arguments)),
            )
            ->fillForm(fn (LayoutBuilder $livewire, array $arguments): array => [
                'key' => $arguments['containerKey'],
                'meta' => $livewire->containers[$arguments['containerKey']]['meta'] ?? [],
            ])
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => $livewire->containerIsLinkedToPreset($arguments['containerKey']))
            ->action(function (Action $action, LayoutBuilder $livewire, array $data, array $arguments): void {
                $livewire->saveLinkedContainer($data, $arguments['containerKey']);

                $action->success();
            });
    }

    public function detachContainerFromPresetAction(): Action
    {
        return Action::make('detachContainerFromPreset')
            ->label(__('capell-layout-builder::button.detach_linked_container'))
            ->groupedIcon('heroicon-o-link-slash')
            ->color('gray')
            ->size(Size::Small)
            ->grouped()
            ->requiresConfirmation()
            ->modalDescription(__('capell-layout-builder::message.detach_linked_container_confirmation'))
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => $livewire->containerIsLinkedToPreset($arguments['containerKey']))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->detachContainerFromPreset($arguments['containerKey']);

                $action->success();
            });
    }

    public function removeContainerAction(): Action
    {
        return Action::make('removeContainer')
            ->label(__('capell-layout-builder::button.remove_container'))
            ->groupedIcon('heroicon-m-trash')
            ->color('danger')
            ->size(Size::Small)
            ->grouped()
            ->requiresConfirmation()
            ->modalDescription(__('capell-layout-builder::message.remove_container_confirmation'))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->removeContainer($arguments['containerKey']);

                $action->success();
            });
    }

    public function moveContainerUpAction(): Action
    {
        return Action::make('moveContainerUp')
            ->label(__('capell-layout-builder::button.move_up'))
            ->groupedIcon('heroicon-o-arrow-up')
            ->color('gray')
            ->size(Size::Small)
            ->grouped()
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => $livewire->canMoveContainerUp($arguments['containerKey']))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->moveContainerUp($arguments['containerKey']);

                $action->success();
            });
    }

    public function moveContainerDownAction(): Action
    {
        return Action::make('moveContainerDown')
            ->label(__('capell-layout-builder::button.move_down'))
            ->groupedIcon('heroicon-o-arrow-down')
            ->color('gray')
            ->size(Size::Small)
            ->grouped()
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => $livewire->canMoveContainerDown($arguments['containerKey']))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->moveContainerDown($arguments['containerKey']);

                $action->success();
            });
    }

    public function duplicateContainerAction(): Action
    {
        return Action::make('duplicateContainer')
            ->label(__('capell-layout-builder::button.duplicate_container'))
            ->groupedIcon('heroicon-o-square-2-stack')
            ->color('gray')
            ->size(Size::Small)
            ->grouped()
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->duplicateContainer($arguments['containerKey']);

                $action->success();
            });
    }

    public function editLayoutWidgetAction(): Action
    {
        return Action::make('editLayoutWidget')
            ->label(__('capell-layout-builder::button.edit_layout_widget'))
            ->groupedIcon('heroicon-o-cog-6-tooth')
            ->color('gray')
            ->grouped()
            ->visible(
                fn (array $arguments, LayoutBuilder $livewire): bool => ! $livewire->containerIsLinkedToPreset($arguments['containerKey']) && (bool) $livewire->getContainerWidgetConfigurator(
                    $arguments['containerKey'],
                    $arguments['widgetIndex'],
                ),
            )
            ->modalHeading(__('capell-layout-builder::heading.container_widget_settings'))
            ->modalSubmitActionLabel(fn (Action $action): string => $this->labelText($action->getLabel()))
            ->modalDescription(
                fn (array $arguments, LayoutBuilder $livewire): string => __(
                    'capell-admin::generic.edit_container_widget',
                    [
                        'container' => $arguments['containerKey'],
                        'widget' => $livewire->getContainerWidget($arguments['containerKey'], $arguments['widgetIndex'])->name,
                    ],
                ),
            )
            ->modalWidth(Width::ScreenSmall)
            ->schema(function (array $arguments, LayoutBuilder $livewire, Schema $schema): Schema {
                $adminSchema = AdminSurfaceLookup::configurator(
                    ConfiguratorTypeEnum::Widget->value,
                    $livewire->getContainerWidgetConfigurator($arguments['containerKey'], $arguments['widgetIndex']) ?? DefaultWidgetConfigurator::getKey(),
                );

                $typeSchema = resolve($adminSchema)->make($schema);

                return $schema->operation('editOption')->components($typeSchema);
            })
            ->fillForm(
                fn (LayoutBuilder $livewire, array $arguments): array => $livewire->containers[$arguments['containerKey']]['widgets'][$arguments['widgetIndex']]['meta'] ?? [],
            )
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments, array $data): void {
                $livewire->editLayoutWidget($arguments['containerKey'], $arguments['widgetIndex'], $data);

                $action->success();
            });
    }

    public function addWidgetAction(): Action
    {
        return Action::make('addWidget')
            ->label(fn (array $arguments): string => isset($arguments['position'])
                ? __('capell-layout-builder::button.add_widget_here')
                : __('capell-layout-builder::button.add_widget'))
            ->tooltip(__('capell-layout-builder::button.add_widget'))
            ->modalHeading(fn (array $arguments): string => isset($arguments['replaceIndex'])
                ? __('capell-layout-builder::heading.replace_missing_widget')
                : __('capell-layout-builder::heading.add_widget_to_container'))
            ->modalDescription(fn (array $arguments, LayoutBuilder $livewire): string => $livewire->newWidgetPlaceDescription($arguments))
            ->modalSubmitAction(false)
            ->icon('heroicon-c-plus')
            ->size(Size::Small)
            ->color('primary')
            ->button()
            ->visible(fn (array $arguments): bool => $this->livewire->canEditLayout() && $this->livewire->newWidgetPlace($arguments) !== null)
            ->modalWidth(Width::FourExtraLarge)
            ->extraAttributes(['data-layout-builder-action' => 'add-widget'])
            ->extraModalWindowAttributes(['class' => 'capell-widget-picker-window'])
            ->closeModalByClickingAway(false)
            ->schema(function (Schema $schema, array $arguments, LayoutBuilder $livewire): Schema {
                $containerKey = $livewire->newWidgetPlace($arguments)['containerKey'] ?? null;
                $container = $containerKey === null ? null : ($livewire->containers[$containerKey] ?? null);

                return $schema->schema([
                    Livewire::make(WidgetPicker::class, [
                        'area' => is_array($container) ? $livewire->layoutAreaForContainer($container) : null,
                        'placedKeys' => array_values(array_unique(WidgetPlaces::keysIn($livewire->containers ?? []))),
                    ])->key('widget-picker-' . ($containerKey ?? 'any')),
                ]);
            })
            ->action(function (array $arguments, LayoutBuilder $livewire): void {
                $widgetId = $arguments['widget'] ?? null;

                if (! is_int($widgetId) && (! is_string($widgetId) || ! ctype_digit($widgetId))) {
                    return;
                }

                $widget = Widget::query()->whereKey((int) $widgetId)->where('status', true)->first();

                if (! $widget instanceof Widget || ! WidgetForm::isKnownFor($widget)) {
                    Notification::make('widget-unavailable')
                        ->title(__('capell-layout-builder::message.widget_unavailable'))
                        ->warning()
                        ->send();

                    return;
                }

                $place = $livewire->newWidgetPlace($arguments);

                if ($place === null) {
                    return;
                }

                $replaceIndex = filter_var($arguments['replaceIndex'] ?? null, FILTER_VALIDATE_INT);

                if ($replaceIndex !== false) {
                    $livewire->replaceMissingWidget(
                        containerKey: $place['containerKey'],
                        widgetIndex: $replaceIndex,
                        widgetId: (int) $widgetId,
                    );

                    return;
                }

                $livewire->addWidgetsToContainer(
                    containerKey: $place['containerKey'],
                    widgets: [(int) $widgetId],
                    position: $place['position'],
                );
            });
    }

    public function editWidgetAction(): Action
    {
        return Action::make('editWidget')
            ->hidden(fn (array $arguments, LayoutBuilder $livewire): bool => is_string($arguments['containerKey'] ?? null)
                && is_int($arguments['widgetIndex'] ?? null)
                && $livewire->isContainerWidgetMissing($arguments['containerKey'], $arguments['widgetIndex']))
            ->label(__('capell-layout-builder::button.edit_widget'))
            ->tooltip(__('capell-layout-builder::button.edit_widget'))
            ->button()
            // Escape and Cancel ask before typed text is lost, so the window's own ways to close are off.
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->modalCloseButton(false)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(static fn (): array => self::fullScreenWindow('widget-full-screen'))
            ->modalCancelAction(static fn (Action $action): Action => $action->alpineClickHandler('leave()'))
            ->icon('heroicon-o-pencil')
            ->color('gray')
            ->size(Size::Small)
            ->modalWidth(Width::Screen)
            ->record(
                fn (array $arguments): ?Widget => $this->livewire->isContainerWidgetMissing($arguments['containerKey'], $arguments['widgetIndex'])
                    ? null
                    : $this->livewire->getContainerWidget($arguments['containerKey'], $arguments['widgetIndex']),
            )
            ->modalHeading(fn (Widget $record): string => $record->name)
            ->modalDescription(fn (Widget $record): HtmlString => new HtmlString(view('capell-layout-builder::filament.actions.widget-form-head', [
                'summary' => $this->livewire->widgetSummary($record),
                'source' => $this->livewire->widgetSource($record),
                'mayAddItems' => ! $this->livewire->changesOnlyContentOf($record),
                'mayMakeOwnCopy' => $this->livewire->canEditLayout(),
                'url' => $this->livewire->widgetUrl($record),
            ])->render()))
            ->modalSubmitActionLabel(
                fn (array $arguments): string => __(
                    $this->isDraftableAssetType($arguments)
                        ? 'capell-layout-builder::button.save_asset_draft'
                        : 'capell-layout-builder::button.save_changes',
                ),
            )
            ->successNotificationTitle(fn (): string => $this->livewire->savedText('capell-layout-builder::message.widget_updated'))
            ->fillForm(fn (Widget $record): array => WidgetSwitches::formState($record))
            ->schema(
                fn (Action $action, Schema $schema): Schema => $action->getRecord() instanceof Widget ? WidgetForm::configure(
                    $schema->operation('editOption')
                        ->record(function () use ($action): Widget {
                            $record = $action->getRecord();

                            throw_unless($record instanceof Widget, RuntimeException::class, 'Widget edit action record must be a widget model.');

                            $widget = $record->fresh();

                            throw_unless($widget instanceof Widget, RuntimeException::class, 'Widget edit action record must refresh to a widget model.');

                            return $widget;
                        }),
                ) : $schema,
            )
            // Filament saves the form's relationships while reading its state, before the action runs.
            ->beforeFormValidated(function (Action $action, Widget $record): void {
                $this->livewire->assertCanUpdateLayout();
                $this->livewire->assertCanChangeSharedWidget($record);

                if ($this->livewire->refusesWhilePageIsHeld()) {
                    $action->halt();
                }

                // Reading the form saves the widget's translations, so a headline that cannot be saved stops it here.
                $rawState = $this->livewire->getLayoutBuilderMountedActionSchema()?->getRawState();

                if (! $this->headlineAllowsSave($record, is_array($rawState) ? $rawState : [])) {
                    $action->halt();
                }
            })
            ->action(function (Action $action, Widget $record, Schema $schema, array $data): void {
                if (! $this->saveWidgetForm(configurator: $schema, record: $record, data: $data)) {
                    $action->halt();
                }

                $action->success();
            });
    }

    /** The page's own text over the page, with the fields the page form has for it. */
    public function editPageTextAction(): Action
    {
        return Action::make('editPageText')
            ->label(__('capell-layout-builder::button.edit_page_text'))
            ->hidden(fn (): bool => ! $this->livewire->pageText()->page() instanceof Page)
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->modalCloseButton(false)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->extraModalWindowAttributes(static fn (): array => self::fullScreenWindow('page-text'))
            ->modalCancelAction(static fn (Action $action): Action => $action->alpineClickHandler('leave()'))
            ->modalWidth(Width::Screen)
            ->modalHeading(fn (): string => (string) __('capell-layout-builder::form.page_text_heading', ['page' => (string) $this->livewire->pageText()->page()?->name]))
            ->modalDescription(fn (): HtmlString => new HtmlString(view('capell-layout-builder::filament.actions.page-text-head', [
                'url' => $this->livewire->pageWordsUrl(),
                'refusal' => $this->livewire->pageText()->refusal(),
            ])->render()))
            ->modalSubmitActionLabel(__('capell-layout-builder::button.save_changes'))
            ->modalSubmitAction(fn (Action $action): Action => $action->visible($this->livewire->pageText()->refusal() === null))
            ->successNotificationTitle(fn (): string => $this->livewire->savedText('capell-layout-builder::message.page_text_saved'))
            ->record(fn (): ?Page => $this->livewire->pageText()->page())
            ->schema(fn (Schema $schema): Schema => $this->livewire->pageText()->form($schema)->disabled($this->livewire->pageText()->refusal() !== null))
            ->mountUsing(function (Schema $schema): void {
                // An empty state makes Filament read the stored rows. Without one it only puts the defaults in.
                $schema->fill([]);
                $this->livewire->openPageText($schema);
            })
            // Filament writes the text while it reads the form, before the action runs.
            ->beforeFormValidated(function (Action $action): void {
                if (! $this->livewire->pageTextMayBeSaved()) {
                    $action->halt();
                }
            })
            ->action(function (Action $action): void {
                $this->livewire->pageTextWasSaved();
                $action->success();
            });
    }

    public function duplicateWidgetAction(): Action
    {
        return Action::make('duplicateWidget')
            ->label(__('capell-layout-builder::button.duplicate_widget'))
            ->requiresConfirmation()
            ->modalDescription(__('capell-layout-builder::message.duplicate_widget_linked'))
            ->grouped()
            ->groupedIcon('heroicon-o-square-2-stack')
            ->color('gray')
            ->size('sm')
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => ! $livewire->containerIsLinkedToPreset($arguments['containerKey']))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->duplicateWidget(containerKey: $arguments['containerKey'], originalIndex: $arguments['widgetIndex']);

                $action->success();
            });
    }

    public function makeIndependentWidgetCopyAction(): Action
    {
        return Action::make('makeIndependentWidgetCopy')
            ->label(__('capell-layout-builder::button.make_independent_widget_copy'))
            ->grouped()
            ->groupedIcon('heroicon-o-document-duplicate')
            ->color('gray')
            ->size('sm')
            ->requiresConfirmation()
            ->modalDescription(__('capell-layout-builder::message.independent_widget_copy'))
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => ! $livewire->containerIsLinkedToPreset($arguments['containerKey']))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->makeIndependentWidgetCopy($arguments['containerKey'], $arguments['widgetIndex']);
                $action->success();
            });
    }

    public function moveWidgetUpAction(): Action
    {
        return Action::make('moveWidgetUp')
            ->label(__('capell-layout-builder::button.move_up'))
            ->grouped()
            ->groupedIcon('heroicon-o-arrow-up')
            ->color('gray')
            ->size(Size::Small)
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => ! $livewire->containerIsLinkedToPreset($arguments['containerKey']) && $livewire->canMoveWidgetUp(
                $arguments['containerKey'],
                $arguments['widgetIndex'],
            ))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->moveWidgetUp($arguments['containerKey'], $arguments['widgetIndex']);

                $action->success();
            });
    }

    public function moveWidgetDownAction(): Action
    {
        return Action::make('moveWidgetDown')
            ->label(__('capell-layout-builder::button.move_down'))
            ->grouped()
            ->groupedIcon('heroicon-o-arrow-down')
            ->color('gray')
            ->size(Size::Small)
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => ! $livewire->containerIsLinkedToPreset($arguments['containerKey']) && $livewire->canMoveWidgetDown(
                $arguments['containerKey'],
                $arguments['widgetIndex'],
            ))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->moveWidgetDown($arguments['containerKey'], $arguments['widgetIndex']);

                $action->success();
            });
    }

    public function moveWidgetToContainerAction(): Action
    {
        return Action::make('moveWidgetToContainer')
            ->label(__('capell-layout-builder::button.move_to_container'))
            ->grouped()
            ->groupedIcon('heroicon-o-arrow-right')
            ->color('gray')
            ->size(Size::Small)
            ->modalWidth(Width::ScreenSmall)
            ->modalHeading(__('capell-layout-builder::button.move_to_container'))
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => ! $livewire->containerIsLinkedToPreset($arguments['containerKey']) && $livewire->canMoveWidgetToAnotherContainer(
                $arguments['containerKey'],
                $arguments['widgetIndex'],
            ))
            ->schema(fn (LayoutBuilder $livewire, array $arguments, Schema $schema): Schema => $schema->schema([
                Select::make('target_container')
                    ->label(__('capell-admin::form.container'))
                    ->options(
                        $livewire->getContainerOptions()
                            ->reject(fn (string $label, string $containerKey): bool => $containerKey === $arguments['containerKey'])
                            ->all(),
                    )
                    ->required(),
            ]))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments, array $data): void {
                $livewire->moveWidgetToContainer(
                    $arguments['containerKey'],
                    $arguments['widgetIndex'],
                    (string) $data['target_container'],
                );

                $action->success();
            });
    }

    public function removeWidgetAction(): Action
    {
        return Action::make('removeWidget')
            ->label(__('capell-layout-builder::button.remove_widget'))
            ->grouped()
            ->groupedIcon('heroicon-m-trash')
            ->color('danger')
            ->size('sm')
            ->requiresConfirmation()
            ->modalDescription(static function (LayoutBuilder $livewire, array $arguments): string {
                $question = __('capell-layout-builder::message.remove_widget_confirmation');
                $pages = $livewire->pagesThatLoseWidgetCount((string) $arguments['containerKey'], (int) $arguments['widgetIndex']);

                if ($pages === 0) {
                    return $question;
                }

                $warning = $livewire->page === null
                    ? trans_choice('capell-layout-builder::message.remove_widget_pages', $pages)
                    : trans_choice('capell-layout-builder::message.remove_widget_other_pages', $pages);

                return $question . ' ' . $warning;
            })
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->removeWidget(containerKey: $arguments['containerKey'], widgetIndex: $arguments['widgetIndex']);

                $action->success();
            });
    }

    public function selectAssetAction(): Action
    {
        return Action::make('selectAsset')
            ->label(
                fn (array $arguments): string => __(
                    'capell-layout-builder::button.select_asset',
                    ['asset' => CapellCore::getAsset($this->assetType($arguments))->getLabel()],
                ),
            )
            ->grouped()
            ->modal()
            ->icon('heroicon-c-magnifying-glass')
            ->iconSize(IconSize::Small)
            ->size(Size::Small)
            ->extraModalWindowAttributes([
                'class' => 'capell-layout-builder-builder-assets-table',
            ])
            ->modalWidth(Width::ScreenLarge)
            ->modalHeading(function (LayoutBuilder $livewire, array $arguments): string {
                $totalAssets = $livewire->countWidgetAssets($arguments['containerKey'], $arguments['widgetIndex']);

                if ($totalAssets !== 0) {
                    $hasPageAssets = $livewire->hasPageAssets($arguments['containerKey'], $arguments['widgetIndex']);
                } else {
                    $hasPageAssets = $livewire->inPageContext();
                }

                return $hasPageAssets
                    ? __('capell-layout-builder::generic.select_page_widget_asset_description', ['type' => $arguments['type']])
                    : __('capell-layout-builder::generic.select_widget_asset_description', ['type' => $arguments['type']]);
            })
            ->closeModalByClickingAway(false)
            ->schema(function (Schema $schema, array $arguments, LayoutBuilder $livewire): Schema {
                $tableConfiguration = match (mb_strtolower($arguments['type'])) {
                    'page' => PageSelectionTable::class,
                    'section' => PlaceableSectionTable::class,
                    default => throw new LogicException(sprintf('There is no list to pick a [%s] from.', $arguments['type'])),
                };

                $excludeIds = $livewire->getWidgetAssetsByType(
                    $arguments['containerKey'],
                    (int) $arguments['widgetIndex'],
                    $arguments['type'],
                );

                return $schema->schema([
                    TableSelect::make('assets')
                        ->tableConfiguration($tableConfiguration)
                        ->multiple()
                        ->hiddenLabel()
                        ->tableArguments([
                            'excludeIds' => $excludeIds,
                            'pageId' => $livewire->page?->getKey(),
                            'siteId' => $livewire->getSite()?->getKey(),
                            'workspaceId' => $livewire->getCurrentWorkspaceId(),
                        ]),
                ]);
            })
            ->action(function (array $data, array $arguments, LayoutBuilder $livewire): void {
                $containerKey = $arguments['containerKey'];
                $widgetIndex = (int) $arguments['widgetIndex'];
                $type = $arguments['type'];

                $hasPageAssets = $livewire->countWidgetAssets($containerKey, $widgetIndex) > 0
                    ? $livewire->hasPageAssets($containerKey, $widgetIndex)
                    : $livewire->inPageContext();

                $livewire->addAssetsToWidget(
                    arguments: [
                        'containerKey' => $containerKey,
                        'widgetIndex' => $widgetIndex,
                        'hasPageAssets' => $hasPageAssets,
                    ],
                    type: $type,
                    assets: $data['assets'] ?? [],
                );
            });
    }

    public function addAssetAction(): Action
    {
        return Action::make('addAsset')
            ->label(
                fn (array $arguments): string => __(
                    'capell-layout-builder::button.add_new_asset',
                    ['asset' => CapellCore::getAsset($this->assetType($arguments))->getLabel()],
                ),
            )
            ->icon('heroicon-o-plus-circle')
            ->iconSize(IconSize::Small)
            ->size(Size::ExtraSmall)
            ->modal()
            ->grouped()
            ->outlined()
            ->slideOver()
            ->modalWidth(Width::ScreenLarge)
            ->closeModalByClickingAway(false)
            ->modalHeading(
                fn (array $arguments, LayoutBuilder $livewire): string => __(
                    'capell-layout-builder::generic.add_widget_asset',
                    [
                        'widget' => $livewire->getContainerWidget($arguments['containerKey'], $arguments['widgetIndex'])->name,
                        'asset' => $arguments['type'],
                    ],
                ),
            )
            ->modalSubmitActionLabel(
                fn (array $arguments, Action $action): string => __(
                    $this->isDraftableAssetType($arguments)
                        ? 'capell-layout-builder::button.create_asset_draft'
                        : 'capell-layout-builder::button.create_widget_asset',
                    ['type' => $arguments['type']],
                ),
            )
            ->successNotificationTitle(fn (): string => $this->livewire->savedText('capell-layout-builder::message.asset_added'))
            ->schema(
                fn (array $arguments, Schema $schema): Schema => $this->getWidgetAssetSchema(
                    $schema->operation('createOption')
                        ->record(fn (): WidgetAsset => $this->makeWidgetAssetRecordForCreate($arguments)),
                ),
            )
            ->model(fn (): string => WidgetAsset::class)
            ->fillForm(function (array $arguments): array {
                $containerKey = $arguments['containerKey'];
                $widgetIndex = $arguments['widgetIndex'];
                $assetType = $arguments['type'];

                $widget = $this->livewire->getContainerWidget($containerKey, $widgetIndex);

                $asset = CapellAdmin::getAsset($assetType);

                return [
                    'widget_id' => $widget->id,
                    'workspace_id' => $this->livewire->getCurrentWidgetAssetWorkspaceId($widget),
                    'asset_type' => $assetType,
                    'meta' => [],
                    'asset' => in_array($asset->defaultDataAction, [null, '', '0'], true)
                        ? []
                        : $asset->defaultDataAction::run(),
                ];
            })
            ->action($this->addAssetFromAction(...));
    }

    public function editWidgetAssetAction(): Action
    {
        return Action::make('editWidgetAsset')
            ->label(__('capell-admin::button.edit'))
            ->button()
            ->modal()
            ->slideOver()
            ->closeModalByClickingAway(false)
            ->color('primary')
            ->size(Size::ExtraSmall)
            ->visible(fn (LayoutBuilder $livewire): bool => $livewire->canEditContent())
            ->icon(fn (array $arguments): string|BackedEnum => CapellCore::getAsset($this->assetType($arguments))->getIcon() ?? 'heroicon-o-pencil-square')
            ->iconSize(IconSize::Small)
            ->tooltip(
                fn (array $arguments): string => __(
                    'capell-layout-builder::button.edit_asset_type',
                    ['type' => $arguments['type']],
                ),
            )
            ->modalWidth(Width::ScreenLarge)
            ->modalHeading(
                fn (LayoutBuilder $livewire, array $arguments): string => $this->getEditWidgetAssetModalHeading($livewire, $arguments),
            )
            ->modalDescription(
                fn (LayoutBuilder $livewire, array $arguments): ?string => $this->getEditWidgetAssetModalDescription($livewire, $arguments),
            )
            ->modalSubmitActionLabel(
                fn (array $arguments): string => __(
                    $this->isDraftableAssetType($arguments)
                        ? 'capell-layout-builder::button.save_asset_draft'
                        : 'capell-layout-builder::button.save_changes',
                ),
            )
            ->successNotificationTitle(fn (): string => $this->livewire->savedText('capell-layout-builder::message.asset_updated'))
            ->schema(
                fn (LayoutBuilder $livewire, Schema $schema, array $arguments): Schema => $this->getWidgetAssetSchema(
                    $schema->operation('editOption')
                        ->record(fn (): WidgetAsset => $this->itemFormRecord($this->resolveEditableWidgetAsset($arguments))),
                ),
            )
            ->mountUsing(function (WidgetAsset $record, Action $action, Schema $schema): void {
                if ($this->refuseItemNeedingReview($record) || $this->refuseDraftKeptElsewhere($record)) {
                    $action->cancel();
                }

                $item = $this->itemFormRecord($record)->asset;
                $this->livewire->itemFormOpening = $item instanceof Model ? WidgetItemFormOpening::of($item) : null;

                $schema->fill($this->itemFormState($record));
            })
            ->record(fn (array $arguments): WidgetAsset => $this->resolveEditableWidgetAsset($arguments))
            ->disabled(fn (WidgetAsset $record): bool => ! $record->exists)
            // Filament saves the item's words and pictures while it reads the form, before the action runs, so every
            // check comes first, and a draft is made and the form moved onto it before anything is written.
            ->databaseTransaction()
            ->beforeFormValidated(function (WidgetAsset $record, array $arguments, Action $action): void {
                $this->assertCanChangeWidgetAssetContent($record, $arguments);

                if (! $this->itemFormIsCurrent($record, $arguments, $this->livewire->itemFormOpening)) {
                    $action->halt();
                }
            })
            ->before(fn (WidgetAsset $record, array $data) => $this->saveItemFormAsDraft($record, $data, $this->mountedForm()))
            ->action(
                fn (WidgetAsset $record, array $data, LayoutBuilder $livewire, array $arguments, Action $action, Schema $schema) => $this->applyWidgetAssetUpdate(
                    record: $record,
                    data: $data,
                    livewire: $livewire,
                    arguments: $arguments,
                    action: $action,
                    configurator: $schema,
                ),
            );
    }

    public function moveAssetUpAction(): Action
    {
        return Action::make('moveAssetUp')
            ->label(__('capell-layout-builder::button.move_up'))
            ->grouped()
            ->groupedIcon('heroicon-o-arrow-up')
            ->color('gray')
            ->size(Size::Small)
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => $livewire->canMoveAssetUp(
                $arguments['containerKey'],
                (int) $arguments['widgetIndex'],
                (int) $arguments['assetIndex'],
            ))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->moveAssetUp($arguments['containerKey'], (int) $arguments['widgetIndex'], (int) $arguments['assetIndex']);

                $action->success();
            });
    }

    public function moveAssetDownAction(): Action
    {
        return Action::make('moveAssetDown')
            ->label(__('capell-layout-builder::button.move_down'))
            ->grouped()
            ->groupedIcon('heroicon-o-arrow-down')
            ->color('gray')
            ->size(Size::Small)
            ->visible(fn (array $arguments, LayoutBuilder $livewire): bool => $livewire->canMoveAssetDown(
                $arguments['containerKey'],
                (int) $arguments['widgetIndex'],
                (int) $arguments['assetIndex'],
            ))
            ->action(function (Action $action, LayoutBuilder $livewire, array $arguments): void {
                $livewire->moveAssetDown($arguments['containerKey'], (int) $arguments['widgetIndex'], (int) $arguments['assetIndex']);

                $action->success();
            });
    }

    public function removeAssetsAction(): Action
    {
        return Action::make('removeAssets')
            ->label(__('capell-admin::button.remove'))
            ->icon('heroicon-m-trash')
            ->color('danger')
            ->size(Size::ExtraSmall)
            ->extraAttributes(fn (array $arguments): array => [
                'class' => 'whitespace-nowrap',
                'x-cloak' => '',
                'x-show' => new HtmlString(
                    sprintf('selectedRecords[%s][%s].length', Js::from($arguments['containerKey']), Js::from($arguments['widgetIndex'])),
                ),
            ])
            ->successNotificationTitle(__('capell-layout-builder::message.assets_removed_save_layout'))
            ->action(function (LayoutBuilder $livewire, array $arguments, Action $action): void {
                $selectedAssets = $livewire->getSelectedAssets($arguments['containerKey'], $arguments['widgetIndex']);

                if ($selectedAssets === []) {
                    Notification::make('no-assets-selected')
                        ->body(__('capell-layout-builder::message.no_assets_selected'))
                        ->warning()
                        ->send();

                    $action->halt();
                }

                $livewire->removeSelectedAssets($arguments['containerKey'], $arguments['widgetIndex']);

                $action->success();
            });
    }

    public function changeLayoutAction(): Action
    {
        return Action::make('changeLayout')
            ->label(__('capell-admin::button.change'))
            ->tooltip(__('capell-layout-builder::button.change_layout'))
            ->button()
            ->size(Size::ExtraSmall)
            ->icon('heroicon-o-cog-6-tooth')
            ->color('gray')
            ->modalHeading(__('capell-layout-builder::button.change_layout'))
            ->modalWidth(Width::Small)
            ->visible(fn (): bool => $this->livewire->inPageContext())
            ->schema(
                fn (Schema $schema, LayoutBuilder $livewire): Schema => $schema->operation('editOption')
                    ->schema($this->getChangeLayoutSchema()),
            )
            ->fillForm(fn (LayoutBuilder $livewire): array => ['layout_id' => $livewire->layout->getKey()])
            ->modalSubmitActionLabel(__('capell-layout-builder::button.change_layout'))
            ->action(function (LayoutBuilder $livewire, Action $action, array $data): void {
                $this->changePageLayout($data['layout_id']);

                $this->livewire->dispatch('page-layout-changed', id: $data['layout_id']);

                $action->success();
            });
    }

    public function togglePageAssetsAction(): Action
    {
        return Action::make('togglePageAssets')
            ->label(
                function (LayoutBuilder $livewire, array $arguments): string {
                    $hasPageAssets = $livewire->hasPageAssets(
                        containerKey: $arguments['containerKey'],
                        widgetIndex: $arguments['widgetIndex'],
                    );

                    return $hasPageAssets
                        ? __('capell-layout-builder::button.convert_widget_assets')
                        : __('capell-layout-builder::button.convert_page_assets');
                },
            )
            ->grouped()
            ->icon('heroicon-o-arrows-right-left')
            ->color('warning')
            ->size(Size::ExtraSmall)
            ->visible(function (LayoutBuilder $livewire, array $arguments): bool {
                if (! $livewire->inPageContext()) {
                    return false;
                }

                $this->livewire->ensureLoaded();

                $widget = $livewire->getContainerWidget($arguments['containerKey'], $arguments['widgetIndex']);
                $blueprint = $widget->relationLoaded('blueprint') ? $widget->getRelation('blueprint') : null;

                $assetTypes = isset($widget->admin['asset_types']) && $widget->admin['asset_types'] !== []
                    ? $widget->admin['asset_types']
                    : ($blueprint instanceof Blueprint ? ($blueprint->admin['asset_types'] ?? null) : null);

                if ($assetTypes === null) {
                    return false;
                }

                $assets = $livewire->getWidgetAssets(
                    $arguments['containerKey'],
                    $arguments['widgetIndex'],
                );

                // A page with its own copies keeps the toggle, so it can go back to the shared assets.
                return $assets !== [];
            })
            ->requiresConfirmation()
            ->modalDescription(
                function (LayoutBuilder $livewire, array $arguments): string {
                    $hasPageAssets = $livewire->hasPageAssets(
                        containerKey: $arguments['containerKey'],
                        widgetIndex: $arguments['widgetIndex'],
                    );

                    return $hasPageAssets
                        ? __('capell-layout-builder::generic.convert_widget_assets')
                        : __('capell-admin::generic.convert_page_assets');
                },
            )
            ->action(function (LayoutBuilder $livewire, array $arguments, Action $action): void {
                $this->livewire->ensureLoaded();

                $hasPageAssets = $livewire->hasPageAssets(
                    containerKey: $arguments['containerKey'],
                    widgetIndex: $arguments['widgetIndex'],
                );

                $livewire->togglePageAssets(
                    $arguments['containerKey'],
                    $arguments['widgetIndex'],
                    page: $hasPageAssets ? null : $livewire->page,
                );

                $action->success();
            });
    }

    public function saveWidgetHeading(Widget $record, string $heading): bool
    {
        $this->livewire->assertCanChangeWidget($record);

        $translation = $record->translation;

        if (! $translation instanceof Translation) {
            return false;
        }

        $translation->update(['title' => $heading]);

        $this->livewire->widgetWasSaved($record);
        $this->clearCachedPagesForWidget($record);
        $this->notifyFrontendAuthoringSaved();

        return true;
    }

    /**
     * Saves the widget's fields, and the page's headline when the Hero panel changed it, in one transaction.
     *
     * Returns false, with nothing saved and the reason shown, when the headline cannot be saved now.
     *
     * @param  array<array-key, mixed>  $data
     */
    public function saveWidgetForm(Schema $configurator, Widget $record, array $data): bool
    {
        $this->livewire->ensureLoaded();

        $this->livewire->assertCanChangeWidget($record);

        $headlines = new PageHeadline($this->livewire);

        try {
            $headline = $headlines->requested($record, $data);
            $formatted = $headlines->requestedFormatted($record, $data);
            $data = PageHeadline::without($data);
            $data = $this->widgetDataToStore($configurator, $record, $data);

            DB::transaction(function () use ($configurator, $record, $data, $headline, $formatted, $headlines): void {
                $configurator->saveRelationships();

                $record->update($data);

                if ($headline !== null || $formatted !== null) {
                    $headlines->write($headline, formatted: $formatted);
                }
            });
        } catch (PageHeadlineNotSavedException $pageHeadlineNotSavedException) {
            $this->refuseHeadline($pageHeadlineNotSavedException);

            return false;
        }

        $this->livewire->widgetWasSaved($record);
        $this->clearCachedPagesForWidget($record);
        $this->notifyFrontendAuthoringSaved();

        return true;
    }

    /**
     * The widget as {@see saveWidgetForm()} would leave it, on a copy that is never saved, for a drawing of the canvas.
     *
     * @param  array<array-key, mixed>  $data
     */
    public function widgetAsTyped(Schema $configurator, Widget $record, array $data): Widget
    {
        $data = PanelFormState::withoutChosenFiles(PageHeadline::without($data), $record->attributesToArray());
        $data = $this->widgetDataToStore($configurator, $record, $data);

        $copy = clone $record;

        return $copy->fill($data);
    }

    /**
     * Checks the Headline on the form's raw state, before the form is read: reading it saves the widget's translations,
     * so a refused headline has to stop the save first. Returns false, with the reason shown, when it must stop.
     *
     * @param  array<array-key, mixed>  $rawState
     */
    public function headlineAllowsSave(Widget $record, array $rawState): bool
    {
        try {
            $headlines = new PageHeadline($this->livewire);
            $headlines->requested($record, $rawState);
            $headlines->requestedFormatted($record, $rawState);
        } catch (PageHeadlineNotSavedException $pageHeadlineNotSavedException) {
            $this->refuseHeadline($pageHeadlineNotSavedException);

            return false;
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function resolveEditableWidgetAsset(array $arguments): WidgetAsset
    {
        $type = $arguments['type'];
        $index = $arguments['index'];
        $asset = $this->widgetAssetState($arguments);

        throw_unless($asset, MissingWidgetAssetException::class, $this->livewire->getContainerWidget($arguments['containerKey'], $arguments['widgetIndex']), $type, $index, $arguments);

        $widgetAsset = $this->findEditableWidgetAsset($arguments);

        throw_unless($widgetAsset, Exception::class, sprintf('Asset of type [%s] with ID [%s] not found on this widget.', $type, $asset['asset_id']));

        return $widgetAsset;
    }

    /**
     * The widget's row at the place the arguments name, or null when the widget has no such row.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    public function findEditableWidgetAsset(array $arguments): ?WidgetAsset
    {
        $widget = $this->livewire->getContainerWidget($arguments['containerKey'], $arguments['widgetIndex']);
        $asset = $this->widgetAssetState($arguments);

        if ($asset === null) {
            return null;
        }

        $widgetAsset = isset($asset['id'])
            ? $widget->assets->first(fn (WidgetAsset $widgetAsset): bool => (int) $widgetAsset->getKey() === (int) $asset['id'])
            : null;

        $widgetAsset ??= $widget->assets
            ->where('asset_type', $arguments['type'])
            ->where('asset_id', $asset['asset_id'] ?? null)
            ->first();

        return $widgetAsset instanceof WidgetAsset && (int) $widgetAsset->getAttribute('widget_id') === (int) $widget->getKey() ? $widgetAsset : null;
    }

    /**
     * Whether this person may save the item's form. Call it before the form is read, because reading the form writes
     * the item's words and pictures.
     *
     * @param  array<array-key, mixed>  $arguments
     * @param  bool  $wordsOnly  for a form with the item's words and none of its settings: the right to edit content is enough
     */
    public function assertCanChangeWidgetAssetContent(WidgetAsset $record, array $arguments, bool $wordsOnly = false): void
    {
        $this->livewire->assertCanEditContent();
        $this->livewire->assertChangesDoNotNeedReview();

        $widget = $this->widgetHolding($arguments);
        $stored = $this->storedItemRow($record, $widget);
        $item = $stored instanceof WidgetAsset ? WidgetItemAccess::itemOf($stored) : null;
        $actor = Filament::auth()->user();

        throw_unless($stored instanceof WidgetAsset && $item instanceof Model && $actor instanceof Authenticatable, AuthorizationException::class);

        $byContentRight = $wordsOnly && $this->livewire->mayEditContentInDraft();

        WidgetItemAccess::assertCanChange($actor, $item, $byContentRight);

        // A draft of the item goes to review by itself and leaves what is published alone.
        if (! WidgetItemDraftBridge::keepsDraftsOf($item)) {
            LayoutReviewGuard::refuseUnreviewedItemChange($actor, $item);
        }

        // A page's copy of a shared asset points at the same content record as the shared row.
        $sharedOwnerIds = WidgetAsset::query()
            ->whereNull(['pageable_type', 'pageable_id'])
            ->whereIn('asset_type', WidgetItemAccess::typeNames($item))
            ->where('asset_id', $stored->asset_id)
            ->pluck('widget_id')
            ->all();

        foreach (Widget::query()->whereKey($sharedOwnerIds)->get() as $sharedOwner) {
            throw_unless($byContentRight ? WidgetContentAccess::reachesOnlyOwnSites($actor, $sharedOwner) : SharedWidgetAccess::reachesOnlyOwnSites($actor, $sharedOwner), AuthorizationException::class);
        }
    }

    /**
     * The row as the item's form edits it: showing this person's open draft of the item when they have one, so they
     * carry on from it instead of starting again from the live words.
     */
    public function itemFormRecord(WidgetAsset $record): WidgetAsset
    {
        $item = $record->loadMissing('asset')->asset;
        $draft = $item instanceof Model ? WidgetItemDraftBridge::openDraftOf($item, Filament::auth()->user()) : null;

        return $draft instanceof Model ? $this->rowShowing($record, $draft) : $record;
    }

    /**
     * @return array{meta: mixed, asset: array<string, mixed>}
     */
    public function itemFormState(WidgetAsset $record): array
    {
        $item = $this->itemFormRecord($record)->asset;

        return [
            'meta' => $record->meta,
            'asset' => $item instanceof Model ? $item->attributesToArray() : [],
        ];
    }

    /**
     * False, with the reason shown, when the form no longer matches what is stored: the content list or the item
     * changed, drafts were switched on or off, or the person's draft was started, sent for review or published since the
     * form was opened.
     *
     * @param  array<array-key, mixed>  $arguments
     * @param  array{drafts: bool, version: string}|null  $opening  what {@see WidgetItemFormOpening::of()} returned
     * @param  list<string>  $apartFrom  what the form does not hold, as given then
     */
    public function itemFormIsCurrent(WidgetAsset $record, array $arguments, ?array $opening, array $apartFrom = []): bool
    {
        $this->livewire->loadFromStore();

        $expectedSignature = $arguments['contentInventorySignature'] ?? null;
        $item = $this->itemFormRecord($record)->asset;

        $refusal = match (true) {
            is_string($expectedSignature) && ! hash_equals($expectedSignature, $this->livewire->contentInventorySignature()) => (string) __('capell-layout-builder::message.content_stale'),
            $item instanceof Model => WidgetItemFormOpening::refusal($opening, $item, $apartFrom),
            default => null,
        };

        if ($refusal !== null) {
            Notification::make('content-inventory-stale')
                ->title($refusal)
                ->warning()
                ->persistent()
                ->send();

            return false;
        }

        $widget = $this->widgetHolding($arguments);

        if (! WidgetItemDraftBridge::keepsDraftsOf($item) && ! $this->rowIsInCurrentWorkspace($record, $widget)) {
            $this->notifyItemIsReadOnly();

            return false;
        }

        return true;
    }

    /**
     * Keeps the form as a draft, when the item has drafts, and leaves the form with nothing more to save. Call it
     * once the form's values are valid and before Filament saves them.
     *
     * @param  array<array-key, mixed>  $data
     * @param  (Closure(Schema): Schema)|null  $arrange  gives the form its fields; without it the item's full form
     */
    public function saveItemFormAsDraft(WidgetAsset $record, array $data, Schema $form, ?Closure $arrange = null): void
    {
        $this->itemDraftSaved = false;

        $item = $this->itemFormRecord($record)->asset;
        $user = Filament::auth()->user();

        if (! $item instanceof Model || ! WidgetItemDraftBridge::keepsDraftsOf($item)) {
            return;
        }

        throw_unless($user instanceof AuthenticatedUser, AuthorizationException::class);

        $itemData = is_array($data['asset'] ?? null) ? $data['asset'] : [];

        $saved = WidgetItemDraftBridge::save(
            item: $item,
            data: $itemData,
            user: $user,
            saveForm: function (Model $draft) use ($record, $form, $arrange, $item, $itemData): void {
                if ($draft->isNot($item)) {
                    $this->moveItemFormOnto($draft, $item, $itemData, $record, $form, $arrange ?? $this->getWidgetAssetSchema(...));
                }

                $form->saveRelationships();
            },
        );

        throw_if($saved === null, RuntimeException::class, 'The item draft was not saved.');

        // Filament saves the form's related rows once more when this returns. The draft has them already.
        $form->components([]);
        $this->itemDraftSaved = true;

        $draftKey = $saved['draft']->getKey();
        $widget = $record->widget;

        if ((int) $record->workspace_id > 0 && $widget instanceof Widget && $this->rowIsInCurrentWorkspace($record, $widget)) {
            $record->asset_id = is_scalar($draftKey) ? (string) $draftKey : '';
            $record->save();
        }

        if (! $this->isWorkspace($this->currentWorkspace())) {
            $this->livewire->dispatch('workspace-changed', workspaceId: $saved['workspaceId']);
        }

        Notification::make('saved-asset-draft')
            ->title(__('capell-layout-builder::message.asset_draft_saved', ['workspace' => $saved['workspaceName']]))
            ->success()
            ->send();
    }

    /**
     * Finishes saving an item's form once {@see saveItemFormAsDraft()} has run and the form has been read. Returns
     * false, with the reason shown, when nothing was saved.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $arguments
     */
    public function saveWidgetAssetForm(WidgetAsset $record, array $data, array $arguments, Schema $configurator): bool
    {
        $livewire = $this->livewire;

        $livewire->assertCanEditContent();
        $livewire->assertChangesDoNotNeedReview();

        $drafted = $this->itemDraftSaved;
        $this->itemDraftSaved = false;

        if (! $drafted) {
            if (! $this->rowIsInCurrentWorkspace($record, $this->widgetHolding($arguments))) {
                $this->notifyItemIsReadOnly();

                return false;
            }

            $configurator->saveRelationships();

            if ($data !== []) {
                $record->update($data);
            }
        }

        if (isset($data['meta'])) {
            $livewire->updateWidgetAssetContentState($arguments['containerKey'], $arguments['widgetIndex'], $arguments['index'], ['meta' => $data['meta']]);
        }

        $livewire->reloadContainerWidgetAsset($arguments['containerKey'], $arguments['widgetIndex'], $arguments['index']);
        $this->notifyFrontendAuthoringSaved($drafted ? 'pending_approval' : 'published');

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function isDraftableAssetType(array $arguments): bool
    {
        $type = $arguments['type'] ?? null;

        if (! is_string($type) || $type === '') {
            return false;
        }

        try {
            $asset = CapellCore::getAsset($type);
        } catch (Throwable) {
            return false;
        }

        $modelClass = $asset->model ?? null;

        return is_string($modelClass) && is_a($modelClass, Model::class, true) && WidgetItemDraftBridge::handles($modelClass);
    }

    /**
     * What the browser keeps while the full-screen form is open: what it held at the first key or click. Filament puts
     * it into the page as it is, so there is no double quote in it.
     */
    /** @return array<string, string> */
    private static function fullScreenWindow(string $surface): array
    {
        return [
            'data-layout-builder-surface' => $surface,
            'x-data' => self::asksBeforeLeaving(),
            'x-on:pointerdown.capture' => 'remember()',
            'x-on:keydown.capture' => 'remember()',
            'x-on:input.capture' => 'remember()',
            // Before the editor behind it, whose own Escape lets the widget go.
            'x-on:keydown.window.capture.escape' => 'isTopmost() && leaveByEscape($event)',
        ];
    }

    private static function asksBeforeLeaving(): string
    {
        $question = Js::from(__('capell-layout-builder::message.leave_widget_form'));

        return <<<JS
            {
                held: null,
                // The click was on the page behind, which would keep every key pressed. A field takes the focus only once it is
                // drawn, and a text with a toolbar comes later than the rest: the words that were clicked are waited for.
                init() { this.\$nextTick(() => this.takeFocus(20)) },
                takeFocus(tries) {
                    const body = this.\$el.querySelector('.fi-modal-content')
                    if (! this.\$el.isConnected) return
                    if (body?.contains(document.activeElement)) return
                    const fields = Array.from(body?.querySelectorAll(':is(input:not([type=hidden]), textarea, [contenteditable=true])') ?? [])
                    const clicked = window.capellClickedWords?.trim()
                    const holding = clicked ? fields.find((field) => (field.value ?? field.textContent).includes(clicked)) : null
                    if (holding ?? (clicked ? tries < 10 : true)) (holding ?? fields[0])?.focus({ preventScroll: ! holding })
                    if (holding) (Array.from(holding.children).find((block) => block.textContent.includes(clicked)) ?? holding).scrollIntoView({ block: 'center' })
                    if (tries > 0) window.setTimeout(() => this.takeFocus(tries - 1), 100)
                },
                typed() { return JSON.stringify(this.\$wire.mountedActions?.[0]?.data ?? null) },
                remember() { this.held ??= this.typed() },
                leave() { if ([null, this.typed()].includes(this.held) ? true : window.confirm({$question})) this.close() },
                leaveByEscape(event) {
                    if (event.target.closest('[role=combobox][aria-expanded=true], [role=listbox], .fi-dropdown')) return
                    event.stopPropagation()
                    this.leave()
                },
            }
            JS;
    }

    /**
     * Only what was changed. The form knows some of a widget's settings and shows a missing one as empty, or as the page
     * behaves, so storing it as it stands would lose the others and fix what nobody chose.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>|null
     */
    private function widgetMetaToStore(Schema $configurator, Widget $record, array $data): ?array
    {
        $stored = is_array($record->meta) ? $record->meta : [];
        $submitted = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $shown = data_get($configurator->getRawState(), 'meta');
        $shown = is_array($shown) ? $shown : [];

        foreach ($stored as $key => $value) {
            // Another field cleared it and then hid it, as a background of "None" does with the colour.
            if (! array_key_exists($key, $submitted) && array_key_exists($key, $shown) && blank($shown[$key]) && filled($value)) {
                $submitted[$key] = null;
            }
        }

        $whileUnset = WidgetSwitches::whileUnset($record);

        $submitted = array_filter(
            $submitted,
            fn (mixed $value, int|string $key): bool => isset($stored[$key])
                || (is_bool($value) ? $value !== ($whileUnset[$key] ?? false) : ! $this->saysNothing($value)),
            ARRAY_FILTER_USE_BOTH,
        );

        return MergeWidgetMetadataAction::run($stored, $submitted) ?: null;
    }

    /**
     * Of somebody who may change only a widget's content nothing else is taken, whatever the browser sent.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function widgetDataToStore(Schema $configurator, Widget $record, array $data): array
    {
        $meta = $this->widgetMetaToStore($configurator, $record, $data);

        return $this->livewire->changesOnlyContentOf($record)
            ? ['meta' => WidgetContentFields::put($record, is_array($record->meta) ? $record->meta : [], $meta ?? []) ?: null]
            : [...$data, 'meta' => $meta];
    }

    private function saysNothing(mixed $value): bool
    {
        // A picture's source with no picture is only what the field starts on.
        return is_array($value)
            ? array_all($value, fn (mixed $part, int|string $key): bool => $key === 'type' || $this->saysNothing($part))
            : in_array($value, [null, '', false], true);
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    private function widgetAssetState(array $arguments): ?array
    {
        return $this->livewire->getWidgetAsset($arguments['containerKey'], $arguments['widgetIndex'], $arguments['index']);
    }

    /** @param  array<array-key, mixed>  $arguments */
    private function widgetHolding(array $arguments): Widget
    {
        $containerKey = $arguments['containerKey'] ?? null;
        $widgetIndex = $arguments['widgetIndex'] ?? null;

        throw_unless(is_string($containerKey) && is_numeric($widgetIndex), AuthorizationException::class);

        return $this->livewire->getContainerWidget($containerKey, (int) $widgetIndex);
    }

    private function refuseHeadline(PageHeadlineNotSavedException $exception): void
    {
        Notification::make()
            ->title(__('capell-layout-builder::message.page_headline_not_saved'))
            ->body($exception->editorMessage())
            ->danger()
            ->send();
    }

    private function labelText(Htmlable|string|null $label): string
    {
        return $label instanceof Htmlable ? $label->toHtml() : (string) $label;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @param  array<array-key, mixed>  $data
     */
    private function addAssetFromAction(Action $action, array $arguments, array $data): void
    {
        $this->livewire->assertCanUpdateLayout();

        $this->livewire->loadFromStore();

        $configurator = $this->livewire->getLayoutBuilderMountedActionSchema();

        throw_unless($configurator instanceof Schema, Exception::class, 'Mounted action schema not found.');

        $configurator->livewire($this->livewire);

        $containerKey = $arguments['containerKey'];
        $widgetIndex = $arguments['widgetIndex'];
        $type = $arguments['type'];

        $hasPageAssets = $this->livewire->shouldAddPageAssets($containerKey, $widgetIndex);

        $widget = $this->livewire->getContainerWidget($containerKey, $widgetIndex);

        $order = $this->livewire->nextWidgetAssetOrder($containerKey, $widgetIndex);

        /** @var WidgetAsset $widgetAsset */
        $widgetAsset = $configurator->getRecord();

        // Fake exists to ensure assets relations are saved correctly
        $widgetAsset->exists = true;
        $widgetAsset->wasRecentlyCreated = true; // prevent MissingAttributeException

        $data['widget_id'] = $widget->id;
        $draftableNewAssetWorkspace = $this->workspaceForNewDraftableAsset($widgetAsset, $type);
        $draftableNewAsset = $this->createDraftableAssetFromBuilderData($type, $data, $draftableNewAssetWorkspace);

        if ($draftableNewAsset instanceof Model) {
            $newAssetKey = $draftableNewAsset->getKey();
            $widgetAsset->asset_id = is_scalar($newAssetKey) ? (string) $newAssetKey : '';
            $widgetAsset->setRelation('asset', $draftableNewAsset);
        }

        // Ensure UpdatedModelAction is not triggered
        WidgetAsset::withoutEvents(function () use ($widgetAsset, $configurator, $draftableNewAssetWorkspace): void {
            if ($this->isWorkspace($draftableNewAssetWorkspace) && CapellCore::isPackageAvailable('capell-app/publishing-studio') && CapellCore::isPackageInstalled('capell-app/publishing-studio')) {
                $workspaceContextClass = 'Capell\\PublishingStudio\\WorkspaceContext';
                $workspaceContextClass::runWith($draftableNewAssetWorkspace, function () use ($widgetAsset, $configurator, $draftableNewAssetWorkspace): void {
                    $configurator->saveRelationships();
                    $this->moveCreatedDraftableAssetIntoWorkspace($widgetAsset, $draftableNewAssetWorkspace);
                });

                return;
            }

            $configurator->saveRelationships();
        });

        if ($this->isWorkspace($draftableNewAssetWorkspace) && ! $this->isWorkspace($this->currentWorkspace())) {
            Notification::make('created-asset-draft')
                ->title(__('capell-layout-builder::message.asset_draft_saved', ['workspace' => (string) $draftableNewAssetWorkspace->getAttribute('name')]))
                ->body(__('capell-layout-builder::message.asset_draft_not_on_page'))
                ->success()
                ->send();

            $this->livewire->dispatch('workspace-changed', workspaceId: $draftableNewAssetWorkspace->id);

            // Filament would still say the item was added to the layout, which it was not.
            $action->successNotificationTitle(null);
            $this->notifyFrontendAuthoringSaved('pending_approval');

            return;
        }

        $this->livewire->assets[$containerKey][$widgetIndex] ??= [];

        $assetId = is_numeric($widgetAsset->asset_id) ? (int) $widgetAsset->asset_id : $widgetAsset->asset_id;

        $widget = $this->livewire->getContainerWidget($containerKey, $widgetIndex);

        $occurrence = $this->livewire->getContainerWidgetOccurrence($containerKey, $widgetIndex);

        $meta = $data[$assetId] ?? [];

        $asset = [
            'asset_id' => $assetId,
            'asset_type' => $type,
            'meta' => $meta,
            'widget_id' => $widget->id,
            'order' => $order,
            'occurrence' => $occurrence,
        ];

        if ($hasPageAssets) {
            $asset['pageable_id'] = $this->livewire->pageContext()->getKey();
            $asset['pageable_type'] = $this->livewire->pageContext()->getMorphClass();
            $asset['container'] = $containerKey;
        }

        $this->livewire->assets[$containerKey][$widgetIndex][] = $asset;

        $widgetAsset->load([
            'asset' => fn (MorphTo $query): MorphTo => $query->morphWith($this->livewire->getAssetRelations()),
        ]);

        $widgetAsset->setRelation('widget', $widget);

        $widget->assets->add($widgetAsset);

        $this->livewire->layoutUpdated();

        $action->success();

        $this->livewire->dispatch(
            'refresh-assets',
            containerKey: $containerKey,
            widgetIndex: $widgetIndex,
        );
    }

    private function moveCreatedDraftableAssetIntoWorkspace(WidgetAsset $widgetAsset, Model $workspace): void
    {
        $asset = $widgetAsset->getRelationValue('asset');

        if (! $asset instanceof Model || ! $asset->exists) {
            return;
        }

        if (! DB::getSchemaBuilder()->hasColumn($asset->getTable(), 'workspace_id')) {
            return;
        }

        DB::table($asset->getTable())
            ->where($asset->getKeyName(), $asset->getKey())
            ->update(['workspace_id' => $workspace->id]);

        $asset->setAttribute('workspace_id', $workspace->id);
    }

    private function workspaceForNewDraftableAsset(WidgetAsset $widgetAsset, string $type): ?Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        if (! CapellCore::isPackageInstalled('capell-app/publishing-studio')) {
            return null;
        }

        $createWorkspaceAction = 'Capell\\PublishingStudio\\Actions\\CreateRecordDraftWorkspaceAction';

        if (! class_exists($createWorkspaceAction)) {
            return null;
        }

        $activeWorkspace = $this->currentWorkspace();

        if ($this->isWorkspace($activeWorkspace)) {
            return $activeWorkspace;
        }

        try {
            $asset = CapellCore::getAsset($type);
        } catch (Throwable) {
            return null;
        }

        $modelClass = $asset->model ?? null;

        if (! is_string($modelClass) || ! is_a($modelClass, Model::class, true) || ! WidgetItemDraftBridge::handles($modelClass)) {
            return null;
        }

        $user = auth()->user();

        if (! $user instanceof AuthenticatedUser) {
            return null;
        }

        $record = $widgetAsset->getRelationValue('asset');

        if (! $record instanceof Model) {
            $record = new $modelClass;
        }

        $workspace = $createWorkspaceAction::run($record, $user);

        return $this->isWorkspace($workspace) ? $workspace : null;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function createDraftableAssetFromBuilderData(string $type, array $data, ?Model $workspace): ?Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        if (! CapellCore::isPackageInstalled('capell-app/publishing-studio')) {
            return null;
        }

        $workspaceRegistry = 'Capell\\PublishingStudio\\WorkspaceRegistry';

        if (! $this->isWorkspace($workspace) || ! class_exists($workspaceRegistry)) {
            return null;
        }

        try {
            $asset = CapellCore::getAsset($type);
        } catch (Throwable) {
            return null;
        }

        $modelClass = $asset->model ?? null;

        if (! is_string($modelClass) || ! is_a($modelClass, Model::class, true) || ! $workspaceRegistry::isRegistered($modelClass)) {
            return null;
        }

        $assetData = $data['asset'] ?? [];

        if (! is_array($assetData)) {
            $assetData = [];
        }

        $record = new $modelClass;
        $record->setAttribute('workspace_id', $workspace->id);
        $record->fill($assetData);
        $record->save();

        return $record;
    }

    private function duplicateLayout(): void
    {
        $this->livewire->assertCanUpdateLayout();

        $newLayout = resolve(EditorDraftWorld::class)->outside(fn (): Layout => ReplicateLayoutAction::run($this->livewire->layout));

        $this->livewire->dispatch('page-layout-changed', id: $newLayout->getKey());
    }

    private function changePageLayout(int $layoutId): void
    {
        $this->livewire->assertCanGiveThePageAnotherLayout();

        if (! $this->livewire->inPageContext()) {
            return;
        }

        $this->livewire->layoutUpdated();

        $this->livewire->dispatch('page-layout-changed', id: $layoutId);
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    private function makeWidgetAssetRecordForCreate(array $arguments): WidgetAsset
    {
        $containerKey = $arguments['containerKey'];
        $widgetIndex = $arguments['widgetIndex'];
        $assetType = $this->assetType($arguments);

        $widget = $this->livewire->getContainerWidget($containerKey, $widgetIndex);

        /** @var class-string<WidgetAsset> $model */
        $model = WidgetAsset::class;

        $record = $model::query()->make([
            'widget_id' => $widget->id,
            'workspace_id' => $this->livewire->getCurrentWidgetAssetWorkspaceId($widget),
            'asset_type' => $assetType,
            'meta' => [],
        ]);

        $asset = CapellCore::getAsset($assetType)->model::make();

        $record->setRelation('asset', $asset);

        return $record;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    private function assetType(array $arguments): string
    {
        $assetType = $arguments['type'] ?? null;

        throw_unless(is_string($assetType), RuntimeException::class, 'Asset type must be a string.');

        return $assetType;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    private function getEditWidgetAssetModalHeading(LayoutBuilder $livewire, array $arguments): string
    {
        $name = str($arguments['type'])->title();

        if ($livewire->inPageContext()) {
            return __('capell-layout-builder::heading.edit_page_widget_asset', ['name' => (string) $name]);
        }

        return __('capell-layout-builder::heading.edit_widget_asset', ['name' => (string) $name]);
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    private function getEditWidgetAssetModalDescription(LayoutBuilder $livewire, array $arguments): ?string
    {
        $row = $livewire->getWidgetAsset($arguments['containerKey'], $arguments['widgetIndex'], $arguments['index']);
        $item = $this->resolveEditableWidgetAsset($arguments)->loadMissing('asset')->asset;

        $lines = array_filter([
            $livewire->inPageContext() && isset($row['pageable_id'], $row['pageable_type'])
                ? (string) __('capell-layout-builder::heading.page_widget_asset', ['name' => $livewire->pageContext()->name])
                : null,
            $item instanceof Model && WidgetItemDraftBridge::hasDraftOutOfReach($item, Filament::auth()->user())
                ? (string) __('capell-layout-builder::message.item_draft_out_of_reach')
                : null,
        ]);

        return $lines === [] ? null : implode(' ', $lines);
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @param  array<array-key, mixed>  $data
     */
    private function applyWidgetAssetUpdate(WidgetAsset $record, array $data, LayoutBuilder $livewire, array $arguments, Action $action, Schema $configurator): void
    {
        if (! $this->saveWidgetAssetForm($record, $data, $arguments, $configurator)) {
            $action->halt();
        }

        // The item is stored by now. Only a layout that was changed before it is still unsaved, and is kept with the item in it.
        if ($livewire->layoutModified) {
            $livewire->layoutUpdated();
        } else {
            $livewire->markCanvasStale();
        }

        $action->success();
    }

    private function mountedForm(): Schema
    {
        $form = $this->livewire->getLayoutBuilderMountedActionSchema();

        throw_unless($form instanceof Schema, RuntimeException::class, 'The item form is not open.');

        return $form;
    }

    /** The builder's rows have travelled through the browser, so what may be saved is decided from the stored one. */
    private function storedItemRow(WidgetAsset $record, Widget $widget): ?WidgetAsset
    {
        $stored = WidgetAsset::query()->whereKey($record->getKey())->where('widget_id', $widget->getKey())->first();

        if (! $stored instanceof WidgetAsset
            || $stored->asset_type !== $record->asset_type
            || (string) $stored->asset_id !== (string) $record->asset_id) {
            return null;
        }

        if ($stored->pageable_type === null && $stored->pageable_id === null) {
            return $stored;
        }

        $page = $this->livewire->inPageContext() ? $this->livewire->pageContext() : null;
        $pageKey = $page?->getKey();

        return $page instanceof Model
            && is_scalar($pageKey)
            && $stored->pageable_type === $page->getMorphClass()
            && (string) $stored->pageable_id === (string) $pageKey ? $stored : null;
    }

    /** Saving would be refused, so the person is told before they type anything. */
    private function refuseItemNeedingReview(WidgetAsset $record): bool
    {
        $item = WidgetItemAccess::itemOf($record);

        if (! $item instanceof Model || ! WidgetItemAccess::changeNeedsReview(Filament::auth()->user(), $item)) {
            return false;
        }

        Notification::make('item-needs-review')
            ->title(__('capell-layout-builder::message.item_needs_review'))
            ->warning()
            ->send();

        return true;
    }

    /**
     * A page's draft can only be read in its own workspace, so the person is told where it is. The live words are not
     * offered for another change, which would replace what the draft says.
     */
    private function refuseDraftKeptElsewhere(WidgetAsset $record): bool
    {
        $shown = $this->itemFormRecord($record)->asset;

        if (! $shown instanceof Model || $shown === $record->asset || WidgetItemDraftBridge::opensInItemForm($shown)) {
            return false;
        }

        Notification::make('item-has-draft')
            ->title(__('capell-layout-builder::message.item_has_draft', ['workspace' => WidgetItemDraftBridge::workspaceNameOf($shown)]))
            ->warning()
            ->send();

        return true;
    }

    /**
     * The form keeps the fields it was opened with: one it never filled would be saved as empty.
     *
     * @param  array<array-key, mixed>  $itemData
     * @param  Closure(Schema): Schema  $arrange
     */
    private function moveItemFormOnto(Model $draft, Model $item, array $itemData, WidgetAsset $record, Schema $form, Closure $arrange): void
    {
        $draftData = WidgetItemFormState::picturesOnCopy($itemData, $item, $draft);

        if ($draftData !== $itemData) {
            $draft->fill($draftData)->save();
        }

        $state = $form->getRawState();
        $state = $state instanceof Arrayable ? $state->toArray() : $state;

        if (is_array($state['asset'] ?? null)) {
            $state['asset'] = WidgetItemFormState::onCopy($state['asset'], $item, $draft);
        }

        $arrange($form->rawState($state)->record($this->rowShowing($record, $draft)));
    }

    private function rowShowing(WidgetAsset $record, Model $item): WidgetAsset
    {
        return (clone $record)->setRelation('asset', $item);
    }

    private function rowIsInCurrentWorkspace(WidgetAsset $record, Widget $widget): bool
    {
        return $record->workspace_id === $this->livewire->getCurrentWidgetAssetWorkspaceId($widget);
    }

    private function notifyItemIsReadOnly(): void
    {
        Notification::make('content-asset-read-only')
            ->title(__('capell-layout-builder::message.asset_not_saved'))
            ->warning()
            ->send();
    }

    private function getWidgetAssetSchema(Schema $configurator): Schema
    {
        return WidgetAssetForm::configure($configurator);
    }

    /** @return array<int, Htmlable|string> */
    private function getChangeLayoutSchema(): array
    {
        return [
            Select::make('layout_id')
                ->label(__('capell-admin::form.layout'))
                ->required()
                ->searchable()
                ->options(
                    fn (): array => Layout::query()
                        ->withCount('pages')
                        ->when(
                            $this->livewire->getSite(),
                            fn (EloquentBuilder $query, Site $site): EloquentBuilder => $query->where(
                                fn (EloquentBuilder $query): EloquentBuilder => $query->where('site_id', $site->getKey())
                                    ->orWhereNull('site_id'),
                            ),
                        )
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(
                            fn (Layout $layout): array => [$layout->id => $layout->name . ' (' . $layout->pages_count . ')'],
                        )
                        ->all(),
                )
                ->default(function () {
                    /** @var class-string<Layout> $model */
                    $model = Layout::class;

                    return $model::query()->default()->first(['id'])?->id;
                })
                ->reactive()
                ->helperText(
                    function (?int $state): ?HtmlString {
                        if ($state === null || $state === 0) {
                            return null;
                        }

                        $layout = Layout::query()
                            ->when(
                                $this->livewire->getSite(),
                                fn (EloquentBuilder $query, Site $site): EloquentBuilder => $query->where(
                                    fn (EloquentBuilder $query): EloquentBuilder => $query
                                        ->where('site_id', $site->getKey())
                                        ->orWhereNull('site_id'),
                                ),
                            )
                            ->find($state);

                        if (! $layout instanceof Layout) {
                            return null;
                        }

                        $total = $layout->pages()->count();

                        return new HtmlString(
                            trans_choice(
                                'capell-layout-builder::message.layout_count_on_pages',
                                $total,
                                [
                                    'count' => $total,
                                    'url' => AdminSurfaceLookup::resource(ResourceEnum::Page)::getUrl(
                                        'index',
                                        ['filters' => ['layout_id' => ['value' => $state]]],
                                    ),
                                ],
                            ),
                        );
                    },
                ),
        ];
    }

    private function clearCachedPagesForWidget(Widget $record): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/html-cache')) {
            return;
        }

        LayoutBuilderHtmlCacheBridge::clearForModel(
            $record,
            config('capell-admin.auto_refresh_cache') === true,
        );
    }

    private function currentWorkspace(): ?Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return null;
        }

        if (! CapellCore::isPackageInstalled('capell-app/publishing-studio')) {
            return null;
        }

        $workspaceContextClass = 'Capell\\PublishingStudio\\WorkspaceContext';

        if (! class_exists($workspaceContextClass)) {
            return null;
        }

        $workspace = $workspaceContextClass::current();

        return $workspace instanceof Model ? $workspace : null;
    }

    private function isWorkspace(mixed $workspace): bool
    {
        if (! CapellCore::isPackageAvailable('capell-app/publishing-studio')) {
            return false;
        }

        if (! CapellCore::isPackageInstalled('capell-app/publishing-studio')) {
            return false;
        }

        $workspaceClass = 'Capell\\PublishingStudio\\Models\\Workspace';

        return $workspace instanceof Model
            && class_exists($workspaceClass)
            && $workspace instanceof $workspaceClass;
    }

    private function notifyFrontendAuthoringSaved(string $status = 'published'): void
    {
        $this->livewire->dispatch('capell-layout-builder-authoring-saved', status: $status, redirectUrl: null);
    }
}
