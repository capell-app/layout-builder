<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament;

use Capell\Admin\Actions\Pages\ResolveContentLockHolderNameAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorLockAction;
use Capell\Admin\Data\Pages\PageEditorLockRequestData;
use Capell\Admin\Data\Pages\PageSavingData;
use Capell\Admin\Enums\PageEditorLockOperation;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Contracts\HasPageResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Actions\ContentLocks\FindConflictingContentLockAction;
use Capell\Core\Actions\GetResourceFromBlueprintAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Actions\ApplyStarterLayoutPresetAction;
use Capell\LayoutBuilder\Actions\BuildLayoutBuilderTreeAction;
use Capell\LayoutBuilder\Actions\CountLinkedLayoutPresetUsagesAction;
use Capell\LayoutBuilder\Actions\CreateLayoutPresetSyncRunAction;
use Capell\LayoutBuilder\Actions\CreateLinkedLayoutPresetAction;
use Capell\LayoutBuilder\Actions\InsertLinkedLayoutPresetAction;
use Capell\LayoutBuilder\Actions\ListLayoutPresetsAction;
use Capell\LayoutBuilder\Actions\Mutations\CreateLayoutFragmentAction;
use Capell\LayoutBuilder\Actions\Mutations\PasteLayoutFragmentAction;
use Capell\LayoutBuilder\Actions\Mutations\RedoLayoutMutationSnapshotAction;
use Capell\LayoutBuilder\Actions\Mutations\UndoLayoutMutationSnapshotAction;
use Capell\LayoutBuilder\Actions\PersistLayoutBuilderStateAction;
use Capell\LayoutBuilder\Actions\RenderAdminLayoutPreviewAction;
use Capell\LayoutBuilder\Actions\SaveLayoutPresetAction;
use Capell\LayoutBuilder\Actions\StripLayoutPresetLinkAction;
use Capell\LayoutBuilder\Contracts\LayoutEditorState;
use Capell\LayoutBuilder\Data\AdminLayoutPreviewData;
use Capell\LayoutBuilder\Data\LayoutBuilderStateData;
use Capell\LayoutBuilder\Data\LayoutBuilderTreeData;
use Capell\LayoutBuilder\Data\LayoutFragmentData;
use Capell\LayoutBuilder\Data\LayoutPresetData;
use Capell\LayoutBuilder\Data\LayoutPresetLinkData;
use Capell\LayoutBuilder\Enums\LayoutBreakpoint;
use Capell\LayoutBuilder\Enums\LayoutBuilderEditorMode;
use Capell\LayoutBuilder\Enums\LayoutPresetMode;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\ArrangesTheBar;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\AsksTheAssistant;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\AuthorizesLayoutBuilderAccess;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\ChoosesTheSitesTheme;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\DescribesInspectorSelection;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\DrawsUnsavedInspectorValues;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\EditsPageText;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\EditsPageWordsInInspector;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\EditsThemeInEditor;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\EditsWidgetInInspector;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\GivesThePageItsOwnLayout;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\HasLayoutActions;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\KeepsEditsInHistory;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\KeepsOneUndoStepPerAction;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\KeepsThePanelOnItsWidget;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\KeepsUnsavedLayoutDraft;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\ManagesAssets;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\ManagesContainers;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\ManagesLayoutBuilderState;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\ManagesWidgets;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\OffersWaysToSaveThePage;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\SavesInThePageDraft;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\SavesTheWholePage;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\SavesWidgetAssets;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\SaysSiteHasNoAddress;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\StandsInThePageForm;
use Capell\LayoutBuilder\Livewire\Filament\Concerns\SwitchesEditorPage;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\LayoutPresetUsage;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasDraftStore;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\LayoutAreas\LayoutAreaRegistry;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\LayoutBuilder\Support\LayoutClipboard;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session as SessionFacade;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use LogicException;
use Throwable;

/**
 * @property-read ?Pageable $page
 * @property-read bool $pageIsHeldBySomeoneElse
 * @property-read bool $layoutIsSharedWithOtherPages
 * @property-read bool $layoutNeedsPublishRight
 * @property-read array<string, mixed>|null $pageLockConfiguration
 * @property-read PageSavingData|null $pageSaving
 * @property-read Action $savePageAction
 * @property-read Action $publishPageAction
 * @property-read Action $savePageDraftAction
 * @property-read Action $savePageAsDraftAction
 * @property-read Action $sendPageForReviewAction
 * @property-read Action $schedulePageAction
 * @property-read Action $unpublishPageAction
 * @property-read Action $discardPageDraftAction
 * @property-read Action $saveLayoutAction
 * @property-read Action $toggleStructureAction
 * @property-read Action $showAsRowsAction
 * @property-read Action $themeSettingsAction
 * @property-read Action $switchPageAction
 * @property-read Action $viewPageAction
 * @property-read Action $viewPagesUsingLayoutAction
 * @property-read mixed $changeLayoutAction
 * @property-read Action $useLayoutOnThisPageOnlyAction
 * @property-read mixed $duplicateLayoutAction
 * @property-read mixed $addWidgetAction
 * @property-read mixed $editWidgetAssetAction
 * @property-read Schema $inspectorWidgetForm
 * @property-read Schema $inspectorWordsForm
 * @property-read Schema $themeForm
 * @property-read string $themePreviewCss
 * @property-read string $themeOwnPreviewCss
 * @property-read array<string, string> $themesToChooseFrom
 * @property-read mixed $changeSiteThemeAction
 * @property-read bool $themeModified
 */
class LayoutBuilder extends Component implements HasActions, HasForms, HasPageResource, LayoutEditorState
{
    use ArrangesTheBar;
    use AsksTheAssistant;
    use AuthorizesLayoutBuilderAccess;
    use ChoosesTheSitesTheme;
    use DescribesInspectorSelection;
    use DrawsUnsavedInspectorValues;
    use EditsPageText;
    use EditsPageWordsInInspector;
    use EditsThemeInEditor;
    use EditsWidgetInInspector;
    use GivesThePageItsOwnLayout;
    use HasLayoutActions;
    use InteractsWithActions {
        callMountedAction as private callMountedFilamentAction;
    }
    use InteractsWithForms;
    use KeepsEditsInHistory;
    use KeepsOneUndoStepPerAction;
    use KeepsThePanelOnItsWidget;
    use KeepsUnsavedLayoutDraft;
    use ManagesAssets;
    use ManagesContainers;
    use ManagesLayoutBuilderState;
    use ManagesWidgets;
    use OffersWaysToSaveThePage;
    use SavesInThePageDraft;
    use SavesTheWholePage;
    use SavesWidgetAssets;
    use SaysSiteHasNoAddress;
    use StandsInThePageForm;
    use SwitchesEditorPage;

    private const int SERVER_SIDE_STATE_THRESHOLD_BYTES = 131072;

    #[Locked]
    public ?Pageable $page = null;

    #[Locked]
    public ?Site $site = null;

    #[Locked]
    public Layout $layout;

    #[Locked]
    public ?string $expectedLayoutUpdatedAt = null;

    /** Which items the page held in its widgets, and in which order, when the editor last read or saved them. */
    #[Locked]
    public string $expectedPageItems = '';

    /** The workspace the page was in when it was opened, 0 for the live page. */
    #[Locked]
    public ?int $pageOpenedInWorkspaceId = null;

    /** @var array{drafts: bool, version: string}|null What the open item form was opened on. */
    #[Locked]
    public ?array $itemFormOpening = null;

    /**
     * @var array<array-key, mixed>
     */
    #[Locked]
    public ?array $originalAssets = null;

    /**
     * @var array<int, string>
     */
    #[Locked]
    public array $knownContainerKeys = [];

    /**
     * @var array<string, array<string, mixed>>|null
     */
    #[Locked]
    public ?array $containers = null;

    /**
     * @var array<array-key, mixed>
     */
    #[Locked]
    public array $assets = [];

    /**
     * @var array<array-key, mixed>
     */
    public array $selectedRecords = [];

    public bool $layoutModified = false;

    /**
     * Set by the full-screen visual editor, which has no page form around it:
     * it opens on the layout canvas and cannot switch the page to another layout.
     */
    #[Locked]
    public bool $fullScreen = false;

    /** The editor stands in the page form: it saves in the page's draft as the full-screen one does, and the form has the Save. */
    #[Locked]
    public bool $inPageForm = false;

    #[Locked]
    public string $canvasDraftToken = '';

    /**
     * @var array<array-key, mixed>
     */
    public array $layoutDiagnostics = [];

    /**
     * @var array<array-key, mixed>
     */
    public array $layoutChanges = [];

    /**
     * @var array<array-key, mixed>
     */
    #[Locked]
    public ?array $savedBaselineSnapshot = null;

    /**
     * @var array<int, array<string, mixed>>
     */
    #[Locked]
    public array $layoutUndoSnapshots = [];

    /**
     * @var array<int, array<string, mixed>>
     */
    #[Locked]
    public array $layoutRedoSnapshots = [];

    public ?LayoutBreakpoint $activeBreakpoint = null;

    public string $editorMode = 'content_first';

    public ?string $returnToContentItemKey = null;

    public ?string $selectedContainerKey = null;

    public ?int $selectedWidgetIndex = null;

    public ?string $selectedPreviewNodeHandle = null;

    public string $visualPreviewSignature = '';

    public string $visualPreviewStatus = 'stale';

    /**
     * Counts saves that change what the canvas shows without changing the layout (a widget's own text, the page's hero
     * text). The canvas frame reloads when its address changes, so this keeps that address moving.
     */
    #[Locked]
    public int $canvasRevision = 0;

    #[Locked]
    public bool $layoutStateStoredServerSide = false;

    /**
     * @var array<string, array{type: string, containerKey: string, widgetIndex?: int}>
     */
    public array $visualPreviewNodeMap = [];

    /**
     * @var array<array-key, mixed>
     */
    protected array $containerWidgets;

    protected ?LayoutClipboard $layoutClipboard = null;

    protected ?AdminLayoutPreviewData $visualPreview = null;

    /** @var view-string */
    protected string $view = 'capell-layout-builder::livewire.filament.layout-builder.index';

    private bool $saveFailureAnnouncedByCaller = false;

    public static function getResource(): string
    {
        return AdminSurfaceLookup::resource(ResourceEnum::Page);
    }

    public function mount(
        ?int $layoutId = null,
        ?int $siteId = null,
        ?int $pageId = null,
        ?string $pageClass = null,
        ?string $initialContainerKey = null,
        ?int $initialWidgetIndex = null,
        bool $fullScreen = false,
        bool $inPageForm = false,
    ): void {
        $this->fullScreen = $fullScreen || $inPageForm;
        $this->inPageForm = $inPageForm;
        $this->resolveMountModels($layoutId, $siteId, $pageId, $pageClass);
        $this->assertLayoutMatchesPageSite();
        $workspaceId = $this->page instanceof Model ? ($this->page->getAttributes()['workspace_id'] ?? null) : null;
        $this->pageOpenedInWorkspaceId = is_numeric($workspaceId) ? (int) $workspaceId : null;
        $this->openPageDraft();

        $this->editorMode = $this->resolveInitialEditorMode();

        if ($this->fullScreen && ($this->canEditLayout() || $this->mayEditContentInDraft())) {
            // Someone who opened the visual editor came to change the page where they see it.
            $this->editorMode = LayoutBuilderEditorMode::LayoutFirst->value;
        }

        $this->assertCanUseLayoutBuilder();

        $this->loadNew();
        $this->openLayoutEditOnTheLayoutBuilder();
        $this->rememberLayoutVersion();
        // Changes carried over with a page's own layout are put back first, so the canvas is drawn once, with them.
        $this->offerUnsavedLayoutDraft();
        $this->initializeVisualEditor($initialContainerKey, $initialWidgetIndex);
        $this->takePageLock();
    }

    public function boot(): void
    {
        throw_if(! Filament::auth()->check(), AuthenticationException::class);

        // Admin's page-lock banner opens this action by its dashed name, which no method name can match.
        $this->cacheAction($this->takeOverContentLockAction());
    }

    public function hydrate(): void
    {
        if ($this->layoutStateStoredServerSide) {
            $this->takeBackServerSideLayoutState();
        }

        $this->countPanelOfOlderTabAsTyped();
        $this->showPageDraft();
    }

    public function dehydrate(): void
    {
        $this->rememberFilledPanel();
        $this->leavePageDraft();

        if (! $this->shouldStoreLayoutStateServerSide()) {
            $this->layoutStateStoredServerSide = false;

            return;
        }

        SessionFacade::put($this->serverSideLayoutStateKey(), $this->serverSideLayoutStatePayload());

        $this->layoutStateStoredServerSide = true;
        $this->containers = [];
        $this->assets = [];
        $this->originalAssets = [];
        $this->selectedRecords = [];
        $this->savedBaselineSnapshot = [];
        $this->layoutUndoSnapshots = [];
        $this->layoutRedoSnapshots = [];
        $this->layoutDiagnostics = [];
        $this->layoutChanges = [];
        $this->visualPreviewNodeMap = [];
    }

    #[Computed]
    public function layoutPagesCount(): int
    {
        if ($this->layout->hasAttribute('pages_count')) {
            return $this->layout->pages_count;
        }

        $this->layout->loadCount('pages');

        return $this->layout->pages_count;
    }

    #[Computed]
    public function layoutIsUsedByPages(): bool
    {
        return $this->layoutPagesCount() > 0;
    }

    #[Computed]
    public function otherPagesUsingLayoutCount(): int
    {
        if ($this->page === null) {
            return $this->layoutPagesCount();
        }

        return max(0, $this->layoutPagesCount() - 1);
    }

    #[Computed]
    public function layoutIsSharedWithOtherPages(): bool
    {
        return $this->page !== null && $this->otherPagesUsingLayoutCount() > 0;
    }

    public function getPagesUsingLayoutUrl(): string
    {
        return AdminSurfaceLookup::resource(ResourceEnum::Page)::getUrl(parameters: [
            'filters' => [
                'layout_id' => [
                    'value' => $this->layout->getKey(),
                ],
            ],
        ]);
    }

    #[On('save-layout')]
    public function saveLayoutAfterRecordSaved(bool $withNotifications = false, ?LayoutPreset $linkedPreset = null, ?LayoutPresetLinkData $linkedPresetLink = null, ?string $linkedContainerKey = null): bool
    {
        $this->assertCanUseLayoutBuilder();

        // The form around the builder has one Save, so it takes what is typed in the panel along.
        if (! $this->saveTypedInPanel()) {
            return false;
        }

        // Record saves also dispatch this event when the shared layout is untouched.
        if (! $this->layoutModified) {
            $this->dispatch('capell-layout-builder-authoring-saved', status: 'published', redirectUrl: null);

            return true;
        }

        // The notice below already explains the failure, so saveLayout stays quiet.
        $this->saveFailureAnnouncedByCaller = $withNotifications;

        try {
            $saved = $this->saveLayout(
                withNotifications: $withNotifications,
                linkedPreset: $linkedPreset,
                linkedPresetLink: $linkedPresetLink,
                linkedContainerKey: $linkedContainerKey,
            );
        } finally {
            $this->saveFailureAnnouncedByCaller = false;
        }

        // The page has already saved and said so; say plainly that its layout did not.
        if (! $saved && $withNotifications) {
            Notification::make('layout-not-saved-with-page')
                ->title(__('capell-layout-builder::message.layout_not_saved_with_page'))
                ->body($this->getErrorBag()->first())
                ->danger()
                ->persistent()
                ->send();
        }

        return $saved;
    }

    public function saveLayout(bool $withNotifications = false, ?LayoutPreset $linkedPreset = null, ?LayoutPresetLinkData $linkedPresetLink = null, ?string $linkedContainerKey = null): bool
    {
        return $this->keepInHistory(fn (): bool => $this->storeLayout($withNotifications, $linkedPreset, $linkedPresetLink, $linkedContainerKey));
    }

    /** @param  array<string, mixed>  $arguments */
    public function callMountedAction(array $arguments = []): mixed
    {
        $this->refuseSaveOverAnotherDraft();

        // Filament saves the pictures and words of this form while it reads it, before the action itself runs.
        return in_array($this->getMountedAction()?->getName(), ['editWidget', 'editPageText'], true)
            ? $this->keepInHistory(fn (): mixed => $this->callMountedFilamentAction($arguments))
            : $this->callMountedFilamentAction($arguments);
    }

    /**
     * @param  array<int, int|string>  $widgets
     */
    #[On('add-widgets-to-container')]
    public function addWidgetsToContainer(string $containerKey, array $widgets, ?string $actionModalId = null, ?int $position = null): void
    {
        $this->assertCanUpdateLayout();
        $this->assertValidContainerKey($containerKey);

        if ($widgets === []) {
            Notification::make('no-widgets-selected')
                ->body(__('capell-layout-builder::message.no_widgets_selected'))
                ->warning()
                ->send();

            return;
        }

        $this->ensureLoaded();

        $targetPosition = $position;

        foreach ($widgets as $widgetId) {
            $widget = $this->getWidget($widgetId);

            $widgetIndex = $this->addWidgetToContainerAtPosition($widget, $containerKey, $targetPosition);

            if ($targetPosition !== null) {
                $targetPosition++;
            }

            $widget = $this->loadNewWidget($containerKey, $widgetIndex);

            $this->assets[$containerKey][$widgetIndex] = $this->mapWidgetAssets($widget, $containerKey);

            $this->updatePageAssets($containerKey, $widgetIndex);
        }

        // The panel opens on what was just added.
        $this->selectWidget($containerKey, $widgetIndex);

        session(['layout-builder.container' => $containerKey]);

        $this->setupSelectedAssets();

        $this->layoutUpdated();

        if ($actionModalId !== null && $actionModalId !== '') {
            $this->dispatch('close-modal', id: $actionModalId);
        }
    }

    /**
     * @param  array{containerKey: string, widgetIndex: int, hasPageAssets?: bool}  $arguments
     * @param  array<int, int|string>  $assets
     */
    #[On('sync-selected-assets')]
    public function addAssetsToWidget(array $arguments, string $type, array $assets): void
    {
        $this->assertCanUpdateLayout();

        $this->ensureLoaded();

        $containerKey = $arguments['containerKey'];
        $widgetIndex = $arguments['widgetIndex'];
        $hasPageAssets = $arguments['hasPageAssets'] ?? false;

        $added = $this->addAssets($containerKey, $widgetIndex, $hasPageAssets, $type, $assets);

        if ($added < count(array_unique($assets))) {
            Notification::make('assets-not-added')
                ->title(trans_choice('capell-layout-builder::message.assets_not_added', count(array_unique($assets)) - $added))
                ->warning()
                ->send();
        }

        if ($added === 0) {
            return;
        }

        $this->layoutUpdated();
    }

    /**
     * @return class-string<resource>
     */
    public function getPageResource(): string
    {
        $page = $this->page;

        if ($page instanceof Blueprintable) {
            $resource = GetResourceFromBlueprintAction::run($page->getBlueprint());

            if (is_subclass_of($resource, Resource::class)) {
                return $resource;
            }
        }

        $resource = AdminSurfaceLookup::resource(ResourceEnum::Page);

        if (! is_subclass_of($resource, Resource::class)) {
            throw new LogicException(sprintf('Page resource [%s] must extend [%s].', $resource, Resource::class));
        }

        return $resource;
    }

    /**
     * @return class-string<resource>
     */
    public function getCurrentResource(): string
    {
        if ($this->inPageContext()) {
            return $this->getPageResource();
        }

        return AdminSurfaceLookup::resource(
            ResourceEnum::Layout,
            LayoutBuilderAdminRegistrar::LAYOUT_RESOURCE_NAME,
        );
    }

    /**
     * @param  array<array-key, mixed>  $params
     */
    public function placeholder(array $params = []): View
    {
        return resolve(Factory::class)->make('capell-admin::components.placeholder', $params);
    }

    public function render(): View
    {
        $this->keepPageDraft();
        $this->ensureLoaded();
        $this->prepareVisualPreview();

        return resolve(Factory::class)->make($this->view);
    }

    #[Computed]
    public function layoutBuilderTree(): LayoutBuilderTreeData
    {
        $this->ensureLoaded();

        return BuildLayoutBuilderTreeAction::run(
            containers: $this->containers ?? [],
            containerWidgets: $this->containerWidgets ?? [],
            assets: $this->assets,
            page: $this->page,
            selectedContainerKey: $this->selectedContainerKey,
            selectedWidgetIndex: $this->selectedWidgetIndex,
            layoutPageCount: $this->layout->exists ? $this->layout->pages()->count() : null,
        );
    }

    /**
     * @return list<LayoutPresetData>
     */
    #[Computed]
    public function starterLayoutPresets(): array
    {
        return ListLayoutPresetsAction::run();
    }

    #[Computed]
    public function selectedWidget(): ?Widget
    {
        if ($this->selectedContainerKey === null || $this->selectedWidgetIndex === null) {
            return null;
        }

        $selectedWidget = $this->containerWidgets[$this->selectedContainerKey][$this->selectedWidgetIndex] ?? null;

        return $selectedWidget instanceof Widget && ! $selectedWidget->isMissingPlaceholder() ? $selectedWidget : null;
    }

    public function selectContainer(string $containerKey): void
    {
        $this->ensureLoaded();

        if (! array_key_exists($containerKey, $this->containers ?? [])) {
            return;
        }

        $this->selectedContainerKey = $containerKey;
        $this->selectedWidgetIndex = null;
        $this->selectedPreviewNodeHandle = $this->handleForContainer($containerKey);
    }

    public function selectWidget(string $containerKey, int $widgetIndex): void
    {
        $this->ensureLoaded();

        if (! isset($this->containers[$containerKey]['widgets'][$widgetIndex])) {
            return;
        }

        $this->selectedContainerKey = $containerKey;
        $this->selectedWidgetIndex = $widgetIndex;
        $this->selectedPreviewNodeHandle = $this->handleForWidget($containerKey, $widgetIndex);
    }

    public function selectPreviewNode(string $handle): void
    {
        $node = $this->visualPreviewNodeMap[$handle] ?? $this->resolvePreviewNodeHandle($handle);

        if (! is_array($node)) {
            return;
        }

        if ($node['type'] === 'widget' && isset($node['containerKey'], $node['widgetIndex'])) {
            $this->selectWidget($node['containerKey'], $node['widgetIndex']);

            return;
        }

        if ($node['type'] === 'container' && isset($node['containerKey'])) {
            $this->selectContainer($node['containerKey']);
        }
    }

    /**
     * @param  array<string, mixed>  $pageFormState
     */
    #[On('refresh-layout-builder-visual-preview')]
    public function refreshVisualPreview(array $pageFormState = []): void
    {
        $this->prepareVisualPreview($pageFormState);
    }

    /**
     * Where the canvas loads this page in its real theme, or null when there is no page to render or its site has no address.
     */
    public function canvasFrameUrl(): ?string
    {
        $page = $this->page;

        if (! $page instanceof Page || ! $page->exists || ! Route::has('capell-layout-builder.canvas')) {
            return null;
        }

        $userId = auth()->id();

        if ($userId === null || $this->siteHasNoAddress()) {
            return null;
        }

        $this->ensureLoaded();

        $drafts = resolve(LayoutCanvasDraftStore::class);

        if ($this->canvasDraftToken === '') {
            $this->canvasDraftToken = $drafts->newToken();
        }

        $containers = $this->containers ?? [];
        $drafts->put($this->canvasDraftToken, $userId, $this->integerKey($page), $this->integerKey($this->layout), $containers, $this->assets, $this->savesInPageDraft);

        return route('capell-layout-builder.canvas', [
            'token' => $this->canvasDraftToken,
            'v' => substr(hash('xxh128', (string) json_encode([$containers, $this->assets, $this->canvasRevision, $this->pageDraftRevision])), 0, 16),
        ], absolute: false);
    }

    /**
     * Makes the canvas draw again after a save that changed a widget or the page rather than the layout.
     */
    public function markCanvasStale(): void
    {
        $this->canvasRevision++;
        $this->visualPreview = null;
    }

    /**
     * Brings the editor in line with a widget that was just saved: the canvas draws it again, and an open panel on the
     * same widget shows what was saved instead of the values it opened with, so its own Save cannot put them back.
     */
    public function widgetWasSaved(Widget $widget): void
    {
        $this->markCanvasStale();

        if ($this->inspectorWidgetId === $widget->getKey()) {
            $this->fillInspectorWidget($widget->fresh() ?? $widget);
        }
    }

    public function visualPreviewHtml(): string
    {
        return $this->prepareVisualPreview()->html;
    }

    /**
     * The content editor is offered when there is content to edit, or when it is the only editor this user may open.
     */
    public function offersContentEditor(): bool
    {
        if (! $this->canEditContent()) {
            return false;
        }

        return ! $this->canEditLayout() || $this->contentInventory()->itemCount > 0;
    }

    public function showAdvancedLayout(?string $returnToContentItemKey = null): void
    {
        $this->assertCanEditLayout();

        $this->returnToContentItemKey = $returnToContentItemKey;
        $this->editorMode = LayoutBuilderEditorMode::LayoutFirst->value;

        $this->dispatch('layout-builder-editor-mode-changed', mode: $this->editorMode);
    }

    public function showContentEditor(): void
    {
        $this->assertCanEditContent();

        $this->editorMode = LayoutBuilderEditorMode::ContentFirst->value;

        $this->dispatch(
            'layout-builder-editor-mode-changed',
            mode: $this->editorMode,
            returnToContentItemKey: $this->returnToContentItemKey,
        );
    }

    /**
     * @return array<string, string>
     */
    public function layoutAreaOptions(): array
    {
        return resolve(LayoutAreaRegistry::class)->options($this->activeThemeKey());
    }

    /**
     * @param  array<array-key, mixed>  $container
     */
    public function layoutAreaForContainer(array $container): string
    {
        return resolve(LayoutAreaRegistry::class)->containerArea($container);
    }

    public function layoutAreaLabel(string $area): string
    {
        return resolve(LayoutAreaRegistry::class)->label($area, $this->activeThemeKey());
    }

    public function undoLayoutMutation(): void
    {
        $this->assertCanUpdateLayout();
        $this->assertPageIsNotHeldBySomeoneElse();

        if ($this->layoutUndoSnapshots === []) {
            return;
        }

        $navigation = UndoLayoutMutationSnapshotAction::run(
            currentState: $this->layoutState(),
            undoSnapshots: $this->layoutUndoSnapshots,
            redoSnapshots: $this->layoutRedoSnapshots,
        );

        $this->layoutUndoSnapshots = $navigation->history->undoSnapshots;
        $this->layoutRedoSnapshots = $navigation->history->redoSnapshots;

        $state = $navigation->state;
        if (! $state instanceof LayoutBuilderStateData) {
            return;
        }

        $this->showLayoutStep($state);
    }

    public function redoLayoutMutation(): void
    {
        $this->assertCanUpdateLayout();
        $this->assertPageIsNotHeldBySomeoneElse();

        if ($this->layoutRedoSnapshots === []) {
            return;
        }

        $navigation = RedoLayoutMutationSnapshotAction::run(
            currentState: $this->layoutState(),
            undoSnapshots: $this->layoutUndoSnapshots,
            redoSnapshots: $this->layoutRedoSnapshots,
        );

        $this->layoutUndoSnapshots = $navigation->history->undoSnapshots;
        $this->layoutRedoSnapshots = $navigation->history->redoSnapshots;

        $state = $navigation->state;
        if (! $state instanceof LayoutBuilderStateData) {
            return;
        }

        $this->showLayoutStep($state);
    }

    public function setActiveBreakpoint(?string $breakpoint): void
    {
        $this->activeBreakpoint = LayoutBreakpoint::fromNullable($breakpoint);
    }

    public function resetResponsiveContainerOverride(string $containerKey): void
    {
        $this->assertCanUpdateLayout();

        $this->ensureLoaded();

        if (! $this->activeBreakpoint instanceof LayoutBreakpoint || ! isset($this->containers[$containerKey])) {
            return;
        }

        unset($this->containers[$containerKey]['meta']['responsive'][$this->activeBreakpoint->value]);

        if (($this->containers[$containerKey]['meta']['responsive'] ?? []) === []) {
            $this->containers[$containerKey]['meta']['responsive'] = [];
        }

        $this->layoutUpdated();
    }

    public function copyLayoutContainer(string $containerKey): void
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();

        if (! isset($this->containers[$containerKey])) {
            return;
        }

        $this->clipboard()->copy(CreateLayoutFragmentAction::run($this->layoutState(), $containerKey, null));
    }

    public function copyLayoutWidget(string $containerKey, int $widgetIndex): void
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();

        if (! isset($this->containers[$containerKey]['widgets'][$widgetIndex])) {
            return;
        }

        $this->clipboard()->copy(CreateLayoutFragmentAction::run($this->layoutState(), $containerKey, $widgetIndex));
    }

    public function pasteLayoutFragment(string $targetContainerKey, ?int $targetIndex = null): void
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();
        $this->assertValidContainerKey($targetContainerKey);

        $fragment = $this->clipboard()->current();

        if (! $fragment instanceof LayoutFragmentData) {
            return;
        }

        $knownContainerKeys = array_keys($this->containers ?? []);

        $result = PasteLayoutFragmentAction::run(
            state: $this->layoutState(),
            fragment: $fragment,
            targetContainerKey: $targetContainerKey,
            targetIndex: $targetIndex,
        );
        $this->applyLayoutMutationResult($result);

        foreach ($result->changes as $change) {
            if ($change->type === 'widget_pasted' && $change->containerKey !== null && $change->widgetIndex !== null) {
                $this->followAddedWidget($change->containerKey, $change->widgetIndex);
                $this->noteWhatItTakesBack($change->containerKey, $change->widgetIndex);
            }
        }

        $this->trackNewContainerKeysSince($knownContainerKeys);
    }

    public function saveLayoutPreset(string $containerKey, string $name): void
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();
        $this->assertValidContainerKey($containerKey);

        $container = $this->containers[$containerKey] ?? null;

        if (! is_array($container)) {
            Notification::make('layout-preset-container-missing')
                ->body(__('capell-layout-builder::message.no_container_selected'))
                ->warning()
                ->send();

            return;
        }

        $name = trim($name);

        if ($name === '') {
            Notification::make('layout-preset-name-required')
                ->body(__('capell-layout-builder::message.layout_preset_name_required'))
                ->warning()
                ->send();

            return;
        }

        $site = $this->site;

        if (! $site instanceof Site) {
            Notification::make('layout-preset-site-missing')
                ->body(__('capell-layout-builder::message.site_missing_warning'))
                ->warning()
                ->send();

            return;
        }

        $this->assertCanCreateLayoutPreset($site);

        try {
            SaveLayoutPresetAction::run(
                layout: $this->layout,
                site: $site,
                name: $name,
                category: $containerKey,
                containers: [$containerKey => $container],
            );
        } catch (InvalidArgumentException) {
            Notification::make('layout-preset-save-failed')
                ->body(__('capell-layout-builder::message.layout_preset_name_required'))
                ->warning()
                ->send();

            return;
        } catch (LogicException $exception) {
            $isDuplicatePresetName = str_contains($exception->getMessage(), 'already exists');

            Notification::make('layout-preset-save-failed')
                ->body($isDuplicatePresetName
                    ? __('capell-layout-builder::message.layout_preset_duplicate')
                    : __('capell-layout-builder::message.layout_preset_save_failed'))
                ->warning()
                ->send();

            return;
        }

        Notification::make('layout-preset-saved')
            ->body(__('capell-layout-builder::message.layout_preset_saved'))
            ->success()
            ->send();
    }

    /**
     * @param  list<string>  $containerKeys
     * @param  list<string>  $tags
     */
    public function saveLinkedLayoutPreset(array $containerKeys, string $name, string $category = 'general', array $tags = [], ?string $description = null, ?string $themeKey = null): void
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();

        if (! $this->site instanceof Site) {
            throw new LogicException('A linked layout preset requires a site.');
        }

        $this->assertCanCreateLayoutPreset($this->site);
        if (! $this->site instanceof Site) {
            throw new LogicException('A site is required to create a linked layout preset.');
        }

        $preset = CreateLinkedLayoutPresetAction::run(
            layout: $this->layout,
            site: $this->site,
            containerKeys: $containerKeys,
            name: $name,
            category: $category,
            tags: $tags,
            description: $description,
            themeKey: $themeKey,
            containers: $this->containers,
        );

        $snapshot = is_array($preset->snapshot) ? $preset->snapshot : [];
        foreach (is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [] as $item) {
            if (! is_array($item) || ! is_string($item['source_key'] ?? null) || ! is_string($item['id'] ?? null)) {
                continue;
            }

            $container = $this->containers[$item['source_key']] ?? null;
            if (! is_array($container)) {
                continue;
            }

            $meta = is_array($container['meta'] ?? null) ? $container['meta'] : [];
            $presetKey = $preset->getKey();
            if (! is_numeric($presetKey)) {
                continue;
            }

            $meta['preset'] = new LayoutPresetLinkData((int) $presetKey, $item['id'], $preset->key)->toArray();
            $container['meta'] = $meta;
            $this->containers[$item['source_key']] = $container;
        }

        $this->layoutUpdated();
    }

    public function containerIsLinkedToPreset(string $containerKey): bool
    {
        return $this->linkedPresetLink($containerKey) instanceof LayoutPresetLinkData;
    }

    public function detachContainerFromPreset(string $containerKey): void
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();
        $this->assertValidContainerKey($containerKey);

        $container = $this->containers[$containerKey] ?? null;
        if (! is_array($container)) {
            return;
        }

        $this->containers[$containerKey] = StripLayoutPresetLinkAction::run($container);
        $this->layoutUpdated();
    }

    public function linkedPresetUsageCount(string $containerKey): int
    {
        $preset = $this->linkedPresetForContainer($containerKey);

        if (! $preset instanceof LayoutPreset) {
            return 0;
        }

        return CountLinkedLayoutPresetUsagesAction::run($preset, $this->layout);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveLinkedContainer(array $data, string $containerKey): void
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();

        $link = $this->linkedPresetLink($containerKey);
        $preset = $this->linkedPresetForContainer($containerKey);

        throw_unless($link instanceof LayoutPresetLinkData && $preset instanceof LayoutPreset, LogicException::class, 'The selected container is not linked to a preset.');
        $this->assertCanUpdateLayoutPreset($preset, $this->site);
        // The queue carries the change to every layout that follows the preset, with nobody signed in.
        LayoutReviewGuard::refuseUnreviewedPresetChange(Filament::auth()->user(), $preset);

        $this->saveContainer($data, $containerKey, allowLinked: true);

        if (! $this->saveLayout(linkedPreset: $preset, linkedPresetLink: $link, linkedContainerKey: $containerKey)) {
            return;
        }

        // The other areas follow when the draft is published.
        if ($this->savesInPageDraft) {
            return;
        }

        $updatedPreset = $preset->fresh();
        throw_unless($updatedPreset instanceof LayoutPreset, LogicException::class, 'The linked layout preset no longer exists.');

        $sourceUsage = LayoutPresetUsage::query()
            ->where('preset_id', $updatedPreset->getKey())
            ->where('layout_id', $this->layout->getKey())
            ->where('container_key', $containerKey)
            ->first();

        CreateLayoutPresetSyncRunAction::run(
            $updatedPreset,
            $sourceUsage instanceof LayoutPresetUsage ? $sourceUsage : null,
            Filament::auth()->id(),
        );

        Notification::make('linked-layout-preset-updated')
            ->body(__('capell-layout-builder::message.linked_layout_preset_sync_queued'))
            ->success()
            ->send();
    }

    public function updateLinkedPresetFromContainer(string $containerKey): void
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();

        $link = $this->linkedPresetLink($containerKey);
        $preset = $this->linkedPresetForContainer($containerKey);
        $container = $this->containers[$containerKey] ?? null;

        throw_unless($link instanceof LayoutPresetLinkData && $preset instanceof LayoutPreset && is_array($container), LogicException::class, 'The selected container is not linked to a preset.');

        $this->saveLinkedContainer([
            'key' => $containerKey,
            'meta' => $container['meta'] ?? [],
        ], $containerKey);
    }

    public function insertLayoutPreset(string $name, string $targetContainerKey): void
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();
        $this->assertValidContainerKey($targetContainerKey);

        if (! $this->site instanceof Site) {
            Notification::make('layout-preset-site-missing')
                ->body(__('capell-layout-builder::message.site_missing_warning'))
                ->warning()
                ->send();

            return;
        }

        $preset = LayoutPreset::query()
            ->forSite($this->site)
            ->where(fn (EloquentBuilder $query): EloquentBuilder => $this->wherePresetNameOrKey($query, $name))
            ->first();

        if (! $preset instanceof LayoutPreset) {
            Notification::make('layout-preset-missing')
                ->body(__('capell-layout-builder::message.layout_preset_not_found'))
                ->warning()
                ->send();

            return;
        }

        $snapshot = is_array($preset->snapshot) ? $preset->snapshot : [];
        $this->assertCanApplyLayoutPreset($preset, $this->site);

        if ($preset->mode === LayoutPresetMode::Linked) {
            $knownContainerKeys = array_keys($this->containers ?? []);
            $this->applyLayoutMutationResult(InsertLinkedLayoutPresetAction::run(
                state: $this->layoutState(),
                preset: $preset,
                targetContainerKey: $targetContainerKey,
            ));
            $this->trackNewContainerKeysSince($knownContainerKeys);
            $this->showSharedItemsOfNewAreas($knownContainerKeys);

            return;
        }

        $containers = is_array($snapshot['containers'] ?? null) ? $snapshot['containers'] : [];
        $containers = resolve(SaveLayoutPresetAction::class)->sanitizePresetContainers($containers);

        $sourceContainerKey = array_key_first($containers);
        $container = is_string($sourceContainerKey) ? ($containers[$sourceContainerKey] ?? null) : null;

        if (! is_string($sourceContainerKey) || ! is_array($container)) {
            Notification::make('layout-preset-invalid')
                ->body(__('capell-layout-builder::message.layout_preset_invalid'))
                ->warning()
                ->send();

            return;
        }

        $fragment = new LayoutFragmentData(
            sourceContainerKey: $sourceContainerKey,
            sourceWidgetIndex: null,
            container: $container,
            widget: null,
        );

        $knownContainerKeys = array_keys($this->containers ?? []);

        $this->applyLayoutMutationResult(PasteLayoutFragmentAction::run(
            state: $this->layoutState(),
            fragment: $fragment,
            targetContainerKey: $targetContainerKey,
        ));

        $this->trackNewContainerKeysSince($knownContainerKeys);
        $this->showSharedItemsOfNewAreas($knownContainerKeys);
    }

    public function applyStarterLayoutPreset(string $presetKey): void
    {
        $this->assertCanUpdateLayout();
        $this->ensureLoaded();

        $knownContainerKeys = array_keys($this->containers ?? []);

        try {
            $starter = ApplyStarterLayoutPresetAction::run($presetKey);
            array_map($this->noteRemovedContainer(...), $knownContainerKeys);
            $this->applyLayoutMutationResult($starter);
        } catch (InvalidArgumentException) {
            Notification::make('starter-layout-preset-missing')
                ->body(__('capell-layout-builder::message.starter_layout_preset_not_found'))
                ->warning()
                ->send();

            return;
        }

        $this->trackNewContainerKeysSince($knownContainerKeys);

        Notification::make('starter-layout-preset-applied')
            ->body(__('capell-layout-builder::message.starter_layout_preset_applied'))
            ->success()
            ->send();
    }

    /**
     * True while another editor holds this page. A computed property, so the browser cannot call it as an action.
     */
    #[Computed]
    public function pageIsHeldBySomeoneElse(): bool
    {
        return $this->pageLockConflict() instanceof ContentLock;
    }

    /**
     * What Admin's page-lock heartbeat needs: it renews the lock while this editor is open, releases it when the tab closes
     * and makes everything inside the editor read-only while someone else holds the page.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function pageLockConfiguration(): ?array
    {
        if (! $this->page instanceof Model || ! $this->changesThePageHere() || ! Route::has('capell-admin.api.pages.content-lock.heartbeat')) {
            return null;
        }

        $parameters = ['page' => $this->page, 'type' => $this->page->getMorphClass()];
        $holder = $this->pageLockConflict();

        return [
            'heartbeatUrl' => route('capell-admin.api.pages.content-lock.heartbeat', $parameters),
            'releaseUrl' => route('capell-admin.api.pages.content-lock.release', $parameters),
            'logoutUrl' => '',
            'csrfToken' => csrf_token(),
            'intervalMs' => 30_000,
            'initialConflict' => $holder instanceof ContentLock,
            'pageId' => $this->integerKey($this->page),
            'storageKey' => 'capell-layout-builder-lock-' . $this->page->getMorphClass() . '-' . $this->page->getKey(),
            'formSelector' => '[data-layout-builder-lock-scope]',
            'localDraftDebounceMs' => 750,
            'localDraftTtlMs' => 86_400_000,
            'localDraftVersion' => 1,
            'localDraftSession' => '',
            'contentLockReadOnlyMessage' => $holder instanceof ContentLock
                ? __('capell-admin::message.content_lock_held_by', ['name' => ResolveContentLockHolderNameAction::run($holder->user)])
                : __('capell-admin::message.content_lock_read_only'),
            'contentLockPermissionMessage' => __('capell-admin::message.content_lock_permission'),
            'contentLockUnavailableMessage' => __('capell-admin::message.content_lock_unavailable'),
            'contentLockTakeoverLabel' => __('capell-admin::button.take_over_content_lock'),
        ];
    }

    /**
     * Take the page from whoever holds it, for an editor who may edit it. Called by the "take over" action.
     */
    public function takeOverPageLock(): void
    {
        $user = auth()->user();

        if (! $this->page instanceof Model || $user === null) {
            return;
        }

        Gate::forUser($user)->authorize('update', $this->page);
        $page = $this->page;
        resolve(EditorDraftWorld::class)->lasting(static fn (): mixed => ResolvePageEditorLockAction::run(new PageEditorLockRequestData($page, $user, PageEditorLockOperation::TakeOver)));
        unset($this->pageIsHeldBySomeoneElse, $this->pageLockConfiguration);
        $this->dispatch('content-lock-taken-over', pageId: $this->integerKey($this->page));
    }

    protected function initializeVisualEditor(?string $initialContainerKey = null, ?int $initialWidgetIndex = null): void
    {
        if (
            $initialContainerKey !== null
            && $initialWidgetIndex !== null
            && isset($this->containers[$initialContainerKey]['widgets'][$initialWidgetIndex])
        ) {
            $this->selectedContainerKey = $initialContainerKey;
            $this->selectedWidgetIndex = $initialWidgetIndex;
            $this->selectedPreviewNodeHandle = $this->handleForWidget($initialContainerKey, $initialWidgetIndex);
        } elseif ($initialContainerKey !== null && array_key_exists($initialContainerKey, $this->containers ?? [])) {
            // A link to one section opens with that section chosen.
            $this->selectedContainerKey = $initialContainerKey;
            $this->selectedWidgetIndex = null;
            $this->selectedPreviewNodeHandle = $this->handleForContainer($initialContainerKey);
        } else {
            $firstContainerKey = array_key_first($this->containers ?? []);
            $this->selectedContainerKey ??= is_string($firstContainerKey) ? $firstContainerKey : null;
            $this->selectedWidgetIndex = null;
            $this->selectedPreviewNodeHandle = $this->selectedContainerKey === null
                ? null
                : $this->handleForContainer($this->selectedContainerKey);
        }

        $this->refreshVisualPreview();
    }

    private function storeLayout(bool $withNotifications, ?LayoutPreset $linkedPreset, ?LayoutPresetLinkData $linkedPresetLink, ?string $linkedContainerKey): bool
    {
        $this->assertCanUpdateLayout();

        if (! $this->layoutModified) {
            $this->dispatch('capell-layout-builder-authoring-saved', status: 'published', redirectUrl: null);

            return true;
        }

        $this->ensureLoaded();

        if ($this->pageIsHeldBySomeoneElse) {
            return $this->failSave('layoutConflict', __('capell-layout-builder::message.layout_page_locked'));
        }

        $this->takePageLock();

        $this->assertKnownContainerStructure();
        $this->refreshLayoutDiagnostics();

        if ($this->hasBlockingLayoutDiagnostics()) {
            return $this->failSave('layoutDiagnostics', __('capell-layout-builder::message.layout_has_blocking_diagnostics'));
        }

        $assetsBeforeSave = $this->assets;
        $containersBeforeSave = $this->containers;

        try {
            $this->layout = PersistLayoutBuilderStateAction::run(
                layout: $this->layout,
                page: $this->page instanceof Model ? $this->page : null,
                containers: $this->containers ?? [],
                persistWidgetAssets: function (): void {
                    $this->persistWidgetAssets();
                },
                expectedUpdatedAt: $this->expectedLayoutUpdatedAt === null ? null : CarbonImmutable::parse($this->expectedLayoutUpdatedAt),
                linkedPreset: $linkedPreset,
                linkedPresetLink: $linkedPresetLink,
                linkedContainerKey: $linkedContainerKey,
                pageOpenedInWorkspaceId: $this->pageOpenedInWorkspaceId,
            );
        } catch (LogicException $logicException) {
            // The rows written so far were rolled back, so the state must not point at them.
            $this->assets = $assetsBeforeSave;
            $this->containers = $containersBeforeSave;
            $this->refusedAssetCount = 0;

            return $this->failSave('layoutConflict', $logicException->getMessage());
        }

        $this->rememberLayoutVersion();
        $this->forgetAssetHistory();
        $this->notifyRefusedAssets();

        $this->dispatch('layout-builder-reset');

        $this->layoutUndoSnapshots = [];
        $this->layoutRedoSnapshots = [];
        $this->captureSavedBaselineState();
        $this->refreshLayoutChanges();
        $this->refreshLayoutDiagnostics();

        $this->layoutUpdated(false);

        if ($withNotifications) {
            Notification::make('layout-saved')
                ->body($this->savedText('capell-layout-builder::message.layout_saved'))
                ->success()
                ->send();
        }

        $this->dispatch('capell-layout-builder-authoring-saved', status: 'published', redirectUrl: null);

        return true;
    }

    private function assertPageIsNotHeldBySomeoneElse(): void
    {
        throw_if($this->pageIsHeldBySomeoneElse, AuthorizationException::class, __('capell-layout-builder::message.layout_page_locked'));
    }

    /**
     * Record why a save failed and say so, so an edit is never dropped without the editor being told.
     */
    private function failSave(string $errorKey, string $message): false
    {
        $this->addError($errorKey, $message);

        if (! $this->saveFailureAnnouncedByCaller) {
            Notification::make('layout-save-failed')
                ->title(__('capell-layout-builder::message.layout_save_failed_title'))
                ->body($message)
                ->danger()
                ->persistent()
                ->send();
        }

        return false;
    }

    private function pageLockConflict(): ?ContentLock
    {
        $user = auth()->user();

        if (! $this->page instanceof Model || $user === null) {
            return null;
        }

        return FindConflictingContentLockAction::run($this->page, $user);
    }

    /** Whoever changes the page in this editor holds it meanwhile, whether they arrange it or only change its words. */
    private function changesThePageHere(): bool
    {
        return $this->canEditLayout() || $this->mayEditContentInDraft();
    }

    private function takePageLock(): void
    {
        $user = auth()->user();

        if (! $this->page instanceof Model || $user === null || ! $this->changesThePageHere() || $this->pageLockConflict() instanceof ContentLock) {
            return;
        }

        $page = $this->page;
        resolve(EditorDraftWorld::class)->lasting(static fn (): mixed => AcquireContentLockAction::run($page, $user));
    }

    /**
     * There is one editor. The content list is only for someone who may edit content and not the layout.
     */
    private function openLayoutEditOnTheLayoutBuilder(): void
    {
        if ($this->editorMode !== LayoutBuilderEditorMode::ContentFirst->value || ! $this->canEditLayout()) {
            return;
        }

        $this->editorMode = LayoutBuilderEditorMode::LayoutFirst->value;
    }

    /**
     * The container's link is browser-editable state, so this stays private and only resolves presets on sites the
     * admin can access: otherwise a tampered link would return another site's preset.
     */
    private function linkedPresetForContainer(string $containerKey): ?LayoutPreset
    {
        $link = $this->linkedPresetLink($containerKey);

        if (! $link instanceof LayoutPresetLinkData) {
            return null;
        }

        $preset = SiteScope::applyForCurrentActor(LayoutPreset::query())->find($link->presetId);

        return $preset instanceof LayoutPreset && $preset->mode === LayoutPresetMode::Linked ? $preset : null;
    }

    /**
     * @param  array<string, mixed>  $pageFormState
     */
    private function prepareVisualPreview(array $pageFormState = []): AdminLayoutPreviewData
    {
        $this->assertCanUseLayoutBuilder();
        $this->ensureLoaded();

        if ($this->visualPreview instanceof AdminLayoutPreviewData && $pageFormState === []) {
            return $this->visualPreview;
        }

        $this->visualPreviewStatus = 'refreshing';
        $containers = $this->containers ?? [];
        $containerWidgets = $this->containerWidgets ?? [];
        $assets = $this->assets;

        /** @var array<string, array<string, mixed>> $containers */
        /** @var array<string, array<int, Widget>> $containerWidgets */
        /** @var array<string, array<int, array<int, array<string, mixed>>>> $assets */
        try {
            $preview = RenderAdminLayoutPreviewAction::run(
                containers: $containers,
                containerWidgets: $containerWidgets,
                assets: $assets,
                page: $this->page,
                pageFormState: $pageFormState,
                canEditLayout: $this->canEditLayout(),
                // A container linked to a preset changes only after it is detached.
                lockedContainerKeys: array_values(array_filter(
                    array_map(strval(...), array_keys($containers)),
                    $this->containerIsLinkedToPreset(...),
                )),
            );
            $this->visualPreview = $preview;
        } catch (Throwable $throwable) {
            report($throwable);
            $this->visualPreviewStatus = 'error';

            return new AdminLayoutPreviewData(
                html: '',
                signature: $this->visualPreviewSignature,
                nodeMap: $this->visualPreviewNodeMap,
            );
        }

        $this->visualPreviewSignature = $preview->signature;
        $this->visualPreviewNodeMap = $preview->nodeMap;
        $this->selectedPreviewNodeHandle = $this->selectedPreviewNodeHandle !== null
            && array_key_exists($this->selectedPreviewNodeHandle, $this->visualPreviewNodeMap)
                ? $this->selectedPreviewNodeHandle
                : $this->defaultPreviewNodeHandle();
        $this->visualPreviewStatus = 'current';

        return $preview;
    }

    private function shouldStoreLayoutStateServerSide(): bool
    {
        $encodedState = json_encode($this->serverSideLayoutStatePayload());

        return is_string($encodedState)
            && strlen($encodedState) >= self::SERVER_SIDE_STATE_THRESHOLD_BYTES;
    }

    /**
     * @return array<string, mixed>
     */
    private function serverSideLayoutStatePayload(): array
    {
        return [
            'containers' => $this->containers ?? [],
            'assets' => $this->assets,
            'originalAssets' => $this->originalAssets ?? [],
            'selectedRecords' => $this->selectedRecords,
            'savedBaselineSnapshot' => $this->savedBaselineSnapshot ?? [],
            'layoutUndoSnapshots' => $this->layoutUndoSnapshots,
            'layoutRedoSnapshots' => $this->layoutRedoSnapshots,
            'layoutDiagnostics' => $this->layoutDiagnostics,
            'layoutChanges' => $this->layoutChanges,
            'visualPreviewNodeMap' => $this->visualPreviewNodeMap,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function restoreServerSideLayoutState(array $state): void
    {
        $this->containers = $this->normalizeRestoredContainers($state['containers'] ?? null);
        $this->assets = is_array($state['assets'] ?? null) ? $state['assets'] : [];
        $this->originalAssets = is_array($state['originalAssets'] ?? null) ? $state['originalAssets'] : [];
        $this->selectedRecords = is_array($state['selectedRecords'] ?? null) ? $state['selectedRecords'] : [];
        $this->savedBaselineSnapshot = is_array($state['savedBaselineSnapshot'] ?? null) ? $state['savedBaselineSnapshot'] : [];
        $this->layoutUndoSnapshots = $this->normalizeLayoutMutationSnapshots($state['layoutUndoSnapshots'] ?? null);
        $this->layoutRedoSnapshots = $this->normalizeLayoutMutationSnapshots($state['layoutRedoSnapshots'] ?? null);
        $this->layoutDiagnostics = is_array($state['layoutDiagnostics'] ?? null) ? $state['layoutDiagnostics'] : [];
        $this->layoutChanges = is_array($state['layoutChanges'] ?? null) ? $state['layoutChanges'] : [];
        $this->visualPreviewNodeMap = $this->normalizeVisualPreviewNodeMap($state['visualPreviewNodeMap'] ?? null);

        $this->rebuildLoadedContainerWidgets();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function normalizeRestoredContainers(mixed $containers): array
    {
        if (! is_array($containers)) {
            return [];
        }

        $normalized = [];

        foreach ($containers as $containerKey => $container) {
            if (! is_string($containerKey) || ! is_array($container)) {
                continue;
            }

            $normalizedContainer = [];

            foreach ($container as $attributeKey => $attributeValue) {
                if (! is_string($attributeKey)) {
                    continue;
                }

                $normalizedContainer[$attributeKey] = $attributeValue;
            }

            $normalized[$containerKey] = $normalizedContainer;
        }

        return $normalized;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeLayoutMutationSnapshots(mixed $snapshots): array
    {
        if (! is_array($snapshots)) {
            return [];
        }

        $normalizedSnapshots = [];

        foreach ($snapshots as $snapshot) {
            if (! is_array($snapshot)) {
                continue;
            }

            $normalizedSnapshot = [];

            foreach ($snapshot as $key => $value) {
                if (is_string($key)) {
                    $normalizedSnapshot[$key] = $value;
                }
            }

            $normalizedSnapshots[] = $normalizedSnapshot;
        }

        return $normalizedSnapshots;
    }

    /**
     * @return array<string, array{type: string, containerKey: string, widgetIndex?: int}>
     */
    private function normalizeVisualPreviewNodeMap(mixed $nodeMap): array
    {
        if (! is_array($nodeMap)) {
            return [];
        }

        $normalized = [];

        foreach ($nodeMap as $handle => $node) {
            if (! is_string($handle)) {
                continue;
            }

            if (! is_array($node)) {
                continue;
            }

            if (! is_string($node['type'] ?? null)) {
                continue;
            }

            if (! is_string($node['containerKey'] ?? null)) {
                continue;
            }

            $normalized[$handle] = [
                'type' => $node['type'],
                'containerKey' => $node['containerKey'],
            ];

            if (is_int($node['widgetIndex'] ?? null)) {
                $normalized[$handle]['widgetIndex'] = $node['widgetIndex'];
            }
        }

        return $normalized;
    }

    private function takeBackServerSideLayoutState(): void
    {
        $state = SessionFacade::get($this->serverSideLayoutStateKey());

        // End the whole request before Livewire applies any stale edits.
        abort_unless(is_array($state), response(__('capell-layout-builder::message.layout_draft_expired'), 409, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]));

        /** @var array<string, mixed> $state */
        $this->restoreServerSideLayoutState($state);
    }

    private function serverSideLayoutStateKey(): string
    {
        return sprintf('capell-layout-builder:%s:layout-state', $this->getId());
    }

    private function defaultPreviewNodeHandle(): ?string
    {
        if ($this->selectedContainerKey !== null && $this->selectedWidgetIndex !== null) {
            return $this->handleForWidget($this->selectedContainerKey, $this->selectedWidgetIndex);
        }

        if ($this->selectedContainerKey !== null) {
            return $this->handleForContainer($this->selectedContainerKey);
        }

        return null;
    }

    private function handleForContainer(string $containerKey): string
    {
        return hash('xxh128', 'container:' . $containerKey);
    }

    private function handleForWidget(string $containerKey, int $widgetIndex): string
    {
        return hash('xxh128', 'widget:' . $containerKey . ':' . $widgetIndex);
    }

    /**
     * @return array{type: string, containerKey: string, widgetIndex?: int}|null
     */
    private function resolvePreviewNodeHandle(string $handle): ?array
    {
        foreach ($this->containers ?? [] as $containerKey => $container) {
            $normalizedContainerKey = (string) $containerKey;

            if ($this->handleForContainer($normalizedContainerKey) === $handle) {
                return [
                    'type' => 'container',
                    'containerKey' => $normalizedContainerKey,
                ];
            }

            $widgets = is_array($container) && is_array($container['widgets'] ?? null)
                ? $container['widgets']
                : [];

            foreach (array_keys($widgets) as $widgetIndex) {
                if (! is_int($widgetIndex) && ! ctype_digit($widgetIndex)) {
                    continue;
                }

                $normalizedWidgetIndex = (int) $widgetIndex;

                if ($this->handleForWidget($normalizedContainerKey, $normalizedWidgetIndex) !== $handle) {
                    continue;
                }

                return [
                    'type' => 'widget',
                    'containerKey' => $normalizedContainerKey,
                    'widgetIndex' => $normalizedWidgetIndex,
                ];
            }
        }

        return null;
    }

    private function resolveMountModels(
        ?int $layoutId,
        ?int $siteId,
        ?int $pageId,
        ?string $pageClass,
    ): void {
        if (! isset($this->layout) && $layoutId !== null) {
            $layout = Layout::query()
                ->withCount('pages')
                ->find($layoutId);

            throw_if(
                ! $layout instanceof Layout,
                InvalidArgumentException::class,
                'Layout Builder requires a valid layout.',
            );

            $this->layout = $layout;
        }

        throw_if(
            ! isset($this->layout),
            InvalidArgumentException::class,
            'Layout Builder requires a layout.',
        );

        if (! $this->site instanceof Site && $siteId !== null) {
            $this->site = Site::query()->find($siteId);
        }

        if ($this->page === null && $pageId !== null && $pageClass !== null) {
            throw_unless(
                is_a($pageClass, Model::class, true) && is_a($pageClass, Pageable::class, true),
                InvalidArgumentException::class,
                'Layout Builder requires a valid page class.',
            );

            /** @var class-string<Model&Pageable> $pageClass */
            $page = $pageClass::query()->find($pageId);

            if ($page instanceof Pageable) {
                $this->page = $page;
            }
        }

        if (! $this->site instanceof Site && $this->page instanceof Model && $this->pageContext()->hasAttribute('site_id')) {
            $pageSiteId = $this->pageContext()->getAttribute('site_id');

            if (is_numeric($pageSiteId)) {
                $this->site = Site::query()->find((int) $pageSiteId);
            }
        }

        if (! $this->site instanceof Site && $this->layout->hasAttribute('site_id') && $this->layout->site_id !== null) {
            $this->site = Site::query()->find((int) $this->layout->site_id);
        }
    }

    /**
     * @param  EloquentBuilder<LayoutPreset>  $query
     * @return EloquentBuilder<LayoutPreset>
     */
    private function wherePresetNameOrKey(EloquentBuilder $query, string $name): EloquentBuilder
    {
        return $query
            ->where('name', $name)
            ->orWhere('key', $name);
    }

    private function rememberLayoutVersion(): void
    {
        $this->expectedLayoutUpdatedAt = $this->layout->updated_at?->toIso8601String();
        $this->expectedPageItems = $this->pageItemsNow();
    }

    private function linkedPresetLink(string $containerKey): ?LayoutPresetLinkData
    {
        $container = $this->containers[$containerKey] ?? null;
        $meta = is_array($container) && is_array($container['meta'] ?? null) ? $container['meta'] : [];

        return LayoutPresetLinkData::fromMeta($meta);
    }

    private function integerKey(Pageable|Layout $record): int
    {
        $key = $record->getKey();

        return is_numeric($key) ? (int) $key : 0;
    }
}
