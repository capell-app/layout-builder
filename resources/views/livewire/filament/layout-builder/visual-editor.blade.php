@php
    use Capell\Core\Facades\CapellCore;
    use Capell\LayoutBuilder\Enums\LayoutBreakpoint;
    use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
    use Illuminate\Support\Js;

    $tree = $this->layoutBuilderTree;
    $activePreviewBreakpoint = $this->activeBreakpoint ?? LayoutBreakpoint::Desktop;
    $breakpointWidths = collect(LayoutBreakpoint::cases())
        ->mapWithKeys(fn (LayoutBreakpoint $breakpoint): array => [$breakpoint->value => $breakpoint->maxCanvasWidth()])
        ->all();
    $editorPageLabel = (string) (data_get($this->page, 'title') ?: data_get($this->page, 'name') ?: $this->layout->name);
    $reorderIsLocked = $this->reorderIsLocked();
    $pageWordsUrl = $this->pageWordsUrl();
    $pageTextOpensHere = $this->pageText()->page() !== null;
    $previewContainerActions = [];
    $previewWidgetActions = [];

    foreach ($tree->containers as $containerPosition => $treeContainer) {
        $container = $this->containers[$treeContainer->key] ?? [];
        $containerMeta = is_array($container['meta'] ?? null) ? $container['meta'] : [];
        $containerColspan = min(12, max(1, (int) ($containerMeta['colspan'] ?? 12)));
        $containerArea = $this->layoutAreaForContainer(is_array($container) ? $container : []);
        $containerIsHidden = LayoutContainerVisibility::isHidden($container);
        $containerIsLinked = $this->containerIsLinkedToPreset($treeContainer->key);

        $previewContainerActions[$treeContainer->nodeId] = [
            'type' => 'container',
            'domId' => 'layout-container-' . substr(hash('sha256', (string) $treeContainer->key), 0, 16),
            'containerKey' => $treeContainer->key,
            'label' => $treeContainer->label,
            'area' => $containerArea,
            'summary' => trim(
                trans_choice('capell-layout-builder::message.inspector_area_summary', $treeContainer->widgetCount, ['count' => $treeContainer->widgetCount])
                . ' '
                . ($containerIsHidden ? __('capell-layout-builder::message.container_hidden_from_visitors') : ''),
            ),
            'widgetCount' => $treeContainer->widgetCount,
            // The theme draws this area from what the layout keeps for it, so it is not an empty place on the page.
            'isDrawnByTheme' => filled($containerMeta['navigation'] ?? null) || filled($containerMeta['footer'] ?? null),
            'colspan' => $containerColspan,
            'position' => $containerPosition,
            'canEditLayout' => $this->canEditLayout(),
            'isHidden' => $containerIsHidden,
            'isShown' => ! $containerIsHidden,
            'isLinkedToPreset' => $containerIsLinked,
            'isReorderLocked' => $reorderIsLocked,
            'canToggleHidden' => $this->canEditLayout() && ! $containerIsLinked,
        ];

        foreach ($treeContainer->widgets as $treeWidget) {
            if ($treeWidget->isMissing) {
                $previewWidgetActions[$treeWidget->nodeId] = [
                    'type' => 'widget',
                    'nodeId' => $treeWidget->nodeId,
                    'containerKey' => $treeWidget->containerKey,
                    'widgetIndex' => $treeWidget->widgetIndex,
                    'label' => $treeWidget->label,
                    'isMissing' => true,
                    'summary' => __('capell-layout-builder::message.inspector_missing_summary'),
                    'isLinkedToPreset' => $containerIsLinked,
                    'canEditContent' => false,
                    'canEditLayout' => $this->canEditLayout(),
                ];

                continue;
            }

            $widget = $this->getContainerWidget($treeWidget->containerKey, $treeWidget->widgetIndex);
            $hasPageAssets = $this->hasPageAssets($treeWidget->containerKey, $treeWidget->widgetIndex);
            $takesContent = $this->widgetTakesContent($widget, $treeWidget->assetCount);
            $canChangeItemList = $this->inPageContext() && $this->widgetTakesContent($widget, 0) && $treeWidget->assetCount > 0;
            $assetTypes = collect($takesContent ? $this->getWidgetAssetTypes($widget) : [])
                ->map(static fn (string $assetType): array => [
                    'type' => $assetType,
                    'label' => CapellCore::getAsset($assetType)->getLabel(),
                    'selectLabel' => __('capell-layout-builder::button.select_asset_type', ['asset' => CapellCore::getAsset($assetType)->getLabel()]),
                    'createLabel' => __('capell-layout-builder::button.add_new_asset_type', ['asset' => CapellCore::getAsset($assetType)->getLabel()]),
                ])
                ->values()
                ->all();

            $previewWidgetActions[$treeWidget->nodeId] = [
                'type' => 'widget',
                'domId' => $this->canvasWidgetDomId($treeWidget->containerKey, $treeWidget->widgetIndex),
                'nodeId' => $treeWidget->nodeId,
                'containerKey' => $treeWidget->containerKey,
                'widgetIndex' => $treeWidget->widgetIndex,
                'widgetId' => $widget->id,
                'label' => $treeWidget->label,
                'summary' => $treeWidget->isHidden ? __('capell-layout-builder::message.widget_hidden_from_visitors') : $this->widgetSummary($widget),
                'source' => $treeWidget->isHidden ? null : $this->widgetSource($widget)?->label(),
                'nextStep' => $treeWidget->isHidden ? null : $this->widgetSource($widget)?->nextStep(! $this->changesOnlyContentOf($widget)),
                'wordsUrl' => $treeWidget->usesPageContent && ! $pageTextOpensHere && ! $this->inPageForm ? $pageWordsUrl : null,
                'opensPageText' => $treeWidget->usesPageContent && ($pageTextOpensHere || $this->inPageForm),
                'takesContent' => $takesContent && $assetTypes !== [],
                'assetTypes' => $assetTypes,
                'isLinkedToPreset' => $containerIsLinked,
                'canEditContent' => $this->canEditContent(),
                'canEditLayout' => $this->canEditLayout(),
                'hasLayoutSettings' => (bool) $this->getContainerWidgetConfigurator($treeWidget->containerKey, $treeWidget->widgetIndex),
                'canGivePageItsOwnItems' => $canChangeItemList && ! $hasPageAssets,
                'canUseSharedItems' => $canChangeItemList && $hasPageAssets,
                'isHidden' => $treeWidget->isHidden,
                'isShown' => ! $treeWidget->isHidden,
                'canToggleHidden' => $this->canEditLayout() && ! $containerIsLinked,
            ];
        }
    }
@endphp

{{-- format-ignore-start --}}
@assets
    @if (\Capell\LayoutBuilder\Bridges\AiOrchestrator\EditorAssistant::installed())
        @include('capell-ai-orchestrator::assistant.script')
    @endif
@endassets

@script
    <script data-navigate-once>
        window.capellLayoutBuilderVisualEditor = (config = {}) => ({
            treeOpen: false,
            treeCollapsed: true,
            compactPanels: false,
            treeReturnFocus: null,
            inspectorReturnFocus: null,
            actionLoading: false,
            search: '',
            selectedNode: config.selectedNode || null,
            activeBreakpoint: config.activeBreakpoint || 'desktop',
            breakpointWidths: config.breakpointWidths || {},
            previewWidgetActions: config.previewWidgetActions || {},
            previewContainerActions: config.previewContainerActions || {},
            actionLabels: config.actionLabels || {},
            previewStatus: config.previewStatus || 'stale',
            previewSignature: config.previewSignature || '',
            canvasViewStorageKey: config.canvasViewStorageKey || 'capell-layout-builder:canvas-view',
            structureStorageKey: config.structureStorageKey || 'capell-layout-builder:structure',
            canvasView: 'rows',
            editorRoot: null,
            hasCanvasFrame: Boolean(config.hasCanvasFrame),
            init() {
                this.editorRoot = this.$el;
                this.canvasView = this.readCanvasView();
                this.treeCollapsed = !this.readStructureOpen();
                this.activeBreakpoint = this.readBreakpoint();
                // This component also starts again after a request, with the selection the server remembers.
                this.leaveRoomForOtherPanels();
                this.previewMenuCloseHandler = () => this.closePreviewMenus();
                this.beforeUnloadHandler = (event) => {
                    if (window.capellLayoutBuilderLeaveConfirmed || !this.hasUnsavedLayoutChanges()) return;

                    event.preventDefault();
                    event.returnValue = '';
                };
                this.livewireNavigateHandler = (event) => {
                    if (window.capellLayoutBuilderLeaveConfirmed || !this.hasUnsavedLayoutChanges()) return;
                    if (window.confirm(this.actionLabels.unsavedNavigationWarning)) return;

                    event.preventDefault();
                };
                this.pageShowHandler = () => { window.capellLayoutBuilderLeaveConfirmed = false; };
                window.addEventListener('pageshow', this.pageShowHandler);
                window.addEventListener('beforeunload', this.beforeUnloadHandler);
                document.addEventListener('livewire:navigate', this.livewireNavigateHandler);
                document.addEventListener('click', this.previewMenuCloseHandler);
                this.installRequestFailureHook();
                this.followSavePresses();
                this.followInspectorUploads();
                this.joinPageForm();
                this.syncPanelLayout();
                this.previewResizeObserver = new ResizeObserver(() => this.syncPanelLayout());
                this.previewResizeObserver.observe(this.$el);
                this.renderPreview();
                this.previewStatus = this.$wire.visualPreviewStatus || this.previewStatus;
                this.applyPreviewBreakpoint();
            },
            destroy() {
                this.previewResizeObserver?.disconnect();
                this.inspectorUploadListeners?.abort();
                this.pageFormListeners?.abort();
                document.documentElement.classList.remove('layout-builder-full-window-open', 'layout-builder-panel-over-form');
                window.removeEventListener('pageshow', this.pageShowHandler);
                if (typeof this.removeRequestFailureHook === 'function') this.removeRequestFailureHook();
                if (typeof this.removeSavePressHook === 'function') this.removeSavePressHook();
                window.removeEventListener('beforeunload', this.beforeUnloadHandler);
                document.removeEventListener('livewire:navigate', this.livewireNavigateHandler);
                document.removeEventListener('click', this.previewMenuCloseHandler);
            },
            syncPanelLayout() {
                const compactPanels = this.$el.offsetWidth <= 1152;
                this.isPhone = window.innerWidth < 640;

                // A drawer is not opened over the page on arrival. The component also starts again after a request,
                // and then the selection stands; the root element remembers that it has been measured.
                const root = this.$root ?? this.$el;

                if (compactPanels && !this.compactPanels && !root.clbPanelsMeasured) {
                    this.selectedNode = null;
                    this.markSelectedPreviewNode();
                    this.markSelectedTreeNode();
                }

                this.compactPanels = compactPanels;
                root.clbPanelsMeasured = true;
            },
            handleEscape() {
                // Escape closes an open window and nothing behind it.
                if (document.querySelector?.('.fi-modal-open')) return;

                if (this.closePreviewMenus() || this.closeInspectorMenus()) return;

                if (this.$refs.themeRail?.contains(document.activeElement)) {
                    this.closeThemeRail();

                    return;
                }

                if (this.treeOpen) {
                    this.closeTree();

                    return;
                }

                if (this.selectedNode) {
                    this.clearSelectedPreviewNode();

                    return;
                }

                if (this.fullWindow) this.toggleFullWindow(false);
            },
            hasUnsavedLayoutChanges() {
                return Boolean(this.$wire.layoutModified) || this.hasUnsavedThemeChanges() || this.hasUnsavedInspectorText();
            },
            handleGlobalShortcut(event) {
                if (!event || event.defaultPrevented || event.isComposing) return;

                const modifier = event.metaKey || event.ctrlKey;
                const key = (event.key || '').toLowerCase();

                // Admin's page-lock heartbeat marks the editor read-only while someone else holds the page.
                if (modifier && ['s', 'y', 'z'].includes(key) && globalThis.document?.querySelector('[data-layout-builder-lock-scope][data-capell-content-lock-read-only]')) {
                    return;
                }

                if (modifier && key === 's') {
                    event.preventDefault();
                    if (this.$wire.inPageForm) {
                        return;
                    } else if (this.$wire.fullScreen) {
                        this.saveFromKeyboard();
                    } else if (this.$wire.layoutModified || this.hasUnsavedInspectorText()) {
                        // As the toolbar's Save: what is typed in the panel goes along.
                        this.$wire.$call('saveOutsideThePageDraft');
                    }
                    return;
                }

                // In a text field, undo and redo belong to the field's own typing.
                const inTextField = this.isEditableTarget(event.composedPath?.()[0] ?? event.target);

                if (inTextField && modifier && (key === 'y' || key === 'z')) return;

                if (modifier && (key === 'y' || (event.shiftKey && key === 'z'))) {
                    event.preventDefault();
                    if (this.confirmLosingInspectorText()) this.$wire.$call('redoLayoutMutation');
                    return;
                }

                if (modifier && !event.shiftKey && key === 'z') {
                    event.preventDefault();
                    if (this.confirmLosingInspectorText()) this.$wire.$call('undoLayoutMutation');
                    return;
                }

                if (modifier || event.altKey) return;
                // The canvas is a shadow root, which retargets event.target to its host.
                if (this.isEditableTarget(event.composedPath?.()[0] ?? event.target)) return;

                if (key === '/') {
                    const input = this.$refs.treeSearchInput;
                    if (!input) return;
                    event.preventDefault();
                    if (this.treeCollapsed) this.toggleTreeCollapsed();
                    if (this.compactPanels && !this.treeOpen) this.openTree(this.toolbarButton(this.$refs.treeToggle));
                    this.$nextTick(() => {
                        input.focus();
                        input.select?.();
                    });
                    return;
                }

                const breakpointByKey = {
                    1: 'desktop',
                    2: 'tablet',
                    3: 'mobile',
                };
                if (breakpointByKey[key]) {
                    event.preventDefault();
                    this.setActiveBreakpointPreview(breakpointByKey[key]);
                }
            },
            isEditableTarget(target) {
                if (!(target instanceof HTMLElement)) return false;
                if (target.isContentEditable) return true;
                const tag = target.tagName;
                return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';
            },
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.page-form')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.canvas-styles')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.canvas')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.drag')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.frame')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.theme')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.top-bar')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.request-failures')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.tree')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.inspector')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.uploads')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.live')
        });
    </script>
@endscript
{{-- format-ignore-end --}}

@unless ($scriptOnly ?? false)
    @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor-markup')
@endunless
