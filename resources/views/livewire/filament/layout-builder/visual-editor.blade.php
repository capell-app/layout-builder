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
    $previewContainerActions = [];
    $previewWidgetActions = [];

    foreach ($tree->containers as $containerPosition => $treeContainer) {
        $container = $this->containers[$treeContainer->key] ?? [];
        $containerMeta = is_array($container['meta'] ?? null) ? $container['meta'] : [];
        $containerColspan = min(12, max(1, (int) ($containerMeta['colspan'] ?? 12)));
        $containerArea = $this->layoutAreaForContainer(is_array($container) ? $container : []);
        $containerIsHidden = LayoutContainerVisibility::isHidden($container);
        $containerIsLinked = $this->containerIsLinkedToPreset($treeContainer->key);

        $containerColspanLabel = match ($containerColspan) {
            12 => __('capell-layout-builder::generic.full_width'),
            9 => __('capell-layout-builder::generic.three_quarters'),
            8 => __('capell-layout-builder::generic.two_thirds'),
            6 => __('capell-layout-builder::generic.half_width'),
            4 => __('capell-layout-builder::generic.third_width'),
            3 => __('capell-layout-builder::generic.quarter_width'),
            default => __('capell-layout-builder::message.container_columns', ['columns' => $containerColspan]),
        };

        $previewContainerActions[$treeContainer->nodeId] = [
            'type' => 'container',
            'domId' => 'layout-container-' . substr(hash('sha256', (string) $treeContainer->key), 0, 16),
            'containerKey' => $treeContainer->key,
            'label' => $treeContainer->label,
            'area' => $containerArea,
            'areaLabel' => $this->layoutAreaLabel($containerArea),
            'widgetCount' => $treeContainer->widgetCount,
            'widgetCountLabel' => trans_choice('capell-layout-builder::message.layout_tree_widget_count', $treeContainer->widgetCount, ['count' => $treeContainer->widgetCount]),
            'colspan' => $containerColspan,
            'colspanLabel' => __('capell-layout-builder::message.container_colspan_value', ['columns' => $containerColspan, 'label' => $containerColspanLabel]),
            'position' => $containerPosition,
            'canEditLayout' => $this->canEditLayout(),
            'isHidden' => $containerIsHidden,
            'isLinkedToPreset' => $containerIsLinked,
            'isReorderLocked' => $reorderIsLocked,
            'canToggleHidden' => $this->canEditLayout() && ! $containerIsLinked,
            'visibilityLabel' => $containerIsHidden ? __('capell-layout-builder::message.container_hidden_from_visitors') : null,
        ];

        foreach ($treeContainer->widgets as $treeWidget) {
            if ($treeWidget->isMissing) {
                $previewWidgetActions[$treeWidget->nodeId] = [
                    'type' => 'widget',
                    'nodeId' => $treeWidget->nodeId,
                    'containerKey' => $treeWidget->containerKey,
                    'widgetIndex' => $treeWidget->widgetIndex,
                    'label' => $treeWidget->label,
                    'containerLabel' => $treeContainer->label,
                    'areaLabel' => $previewContainerActions[$treeContainer->nodeId]['areaLabel'],
                    'isMissing' => true,
                    'canEditContent' => false,
                    'canEditLayout' => $this->canEditLayout(),
                ];

                continue;
            }

            $widget = $this->getContainerWidget($treeWidget->containerKey, $treeWidget->widgetIndex);
            $hasPageAssets = $this->hasPageAssets($treeWidget->containerKey, $treeWidget->widgetIndex);
            $assetTypes = collect($this->getWidgetAssetTypes($widget))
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
                'domId' => 'layout-widget-' . hash('xxh128', $this->layout->getKey() . ':' . $treeWidget->containerKey . ':' . $treeWidget->widgetIndex),
                'nodeId' => $treeWidget->nodeId,
                'containerKey' => $treeWidget->containerKey,
                'widgetIndex' => $treeWidget->widgetIndex,
                'label' => $treeWidget->label,
                'containerLabel' => $treeContainer->label,
                'areaLabel' => $previewContainerActions[$treeContainer->nodeId]['areaLabel'],
                'typeLabel' => $treeWidget->typeLabel,
                'assetCount' => $treeWidget->assetCount,
                'assetCountLabel' => trans_choice('capell-layout-builder::message.layout_tree_asset_count', $treeWidget->assetCount, ['count' => $treeWidget->assetCount]),
                'usesPageContent' => $treeWidget->usesPageContent,
                'assetTypes' => $assetTypes,
                'canEditContent' => $this->canEditContent(),
                'canEditLayout' => $this->canEditLayout(),
                'hasLayoutSettings' => (bool) $this->getContainerWidgetConfigurator($treeWidget->containerKey, $treeWidget->widgetIndex),
                'canTogglePageAssets' => $this->inPageContext() && $assetTypes !== [],
                'toggleAssetsLabel' => __(
                    $hasPageAssets
                        ? 'capell-layout-builder::button.convert_widget_assets'
                        : 'capell-layout-builder::button.convert_page_assets',
                ),
            ];
        }
    }
@endphp

{{-- format-ignore-start --}}
@script
    <script data-navigate-once>
        window.capellLayoutBuilderVisualEditor = (config = {}) => ({
            treeOpen: false,
            treeCollapsed: false,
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
            canvasView: 'rows',
            editorRoot: null,
            hasCanvasFrame: Boolean(config.hasCanvasFrame),
            init() {
                this.editorRoot = this.$el;
                this.canvasView = this.readCanvasView();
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
                this.syncPanelLayout();
                this.previewResizeObserver = new ResizeObserver(() => this.syncPanelLayout());
                this.previewResizeObserver.observe(this.$el);
                this.renderPreview();
                this.previewStatus = this.$wire.visualPreviewStatus || this.previewStatus;
                this.applyPreviewBreakpoint();
            },
            destroy() {
                this.previewResizeObserver?.disconnect();
                window.removeEventListener('pageshow', this.pageShowHandler);
                if (typeof this.removeRequestFailureHook === 'function') this.removeRequestFailureHook();
                window.removeEventListener('beforeunload', this.beforeUnloadHandler);
                document.removeEventListener('livewire:navigate', this.livewireNavigateHandler);
                document.removeEventListener('click', this.previewMenuCloseHandler);
            },
            syncPanelLayout() {
                const compactPanels = this.$el.offsetWidth <= 1152;

                if (compactPanels && !this.compactPanels) {
                    this.selectedNode = null;
                    this.markSelectedPreviewNode();
                    this.markSelectedTreeNode();
                }

                this.compactPanels = compactPanels;
            },
            handleEscape() {
                if (this.closePreviewMenus()) return;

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
            },
            hasUnsavedLayoutChanges() {
                return Boolean(this.$wire.layoutModified) || this.hasUnsavedThemeChanges();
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
                    if (this.$wire.layoutModified) {
                        this.$wire.$call('saveLayout', true);
                    }
                    return;
                }

                // In a text field, undo and redo belong to the field's own typing.
                const inTextField = this.isEditableTarget(event.composedPath?.()[0] ?? event.target);

                if (inTextField && modifier && (key === 'y' || key === 'z')) return;

                if (modifier && (key === 'y' || (event.shiftKey && key === 'z'))) {
                    event.preventDefault();
                    this.$wire.$call('redoLayoutMutation');
                    return;
                }

                if (modifier && !event.shiftKey && key === 'z') {
                    event.preventDefault();
                    this.$wire.$call('undoLayoutMutation');
                    return;
                }

                if (modifier || event.altKey) return;
                // The canvas is a shadow root, which retargets event.target to its host.
                if (this.isEditableTarget(event.composedPath?.()[0] ?? event.target)) return;

                if (key === '/') {
                    const input = this.$refs.treeSearchInput;
                    if (!input) return;
                    event.preventDefault();
                    if (this.treeCollapsed) this.treeCollapsed = false;
                    if (this.compactPanels && !this.treeOpen) this.openTree(this.$refs.treeToggle);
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
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.canvas-styles')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.canvas')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.drag')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.frame')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.theme')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.top-bar')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.request-failures')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.tree')
            @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor.scripts.inspector')
        });
    </script>
@endscript
{{-- format-ignore-end --}}

@unless ($scriptOnly ?? false)
    @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor-markup')
@endunless
