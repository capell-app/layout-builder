@php
    use Capell\Core\Facades\CapellCore;
    use Capell\LayoutBuilder\Enums\LayoutBreakpoint;
    use Illuminate\Support\Js;

    $tree = $this->layoutBuilderTree;
    $activePreviewBreakpoint = $this->activeBreakpoint ?? LayoutBreakpoint::Desktop;
    $breakpointWidths = collect(LayoutBreakpoint::cases())
        ->mapWithKeys(fn (LayoutBreakpoint $breakpoint): array => [$breakpoint->value => $breakpoint->maxCanvasWidth()])
        ->all();
    $editorPageLabel = (string) (data_get($this->page, 'title') ?: data_get($this->page, 'name') ?: $this->layout->name);
    $previewContainerActions = [];
    $previewWidgetActions = [];

    foreach ($tree->containers as $containerPosition => $treeContainer) {
        $container = $this->containers[$treeContainer->key] ?? [];
        $containerMeta = is_array($container['meta'] ?? null) ? $container['meta'] : [];
        $containerColspan = min(12, max(1, (int) ($containerMeta['colspan'] ?? 12)));
        $containerArea = $this->layoutAreaForContainer(is_array($container) ? $container : []);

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
            init() {
                this.canvasView = this.readCanvasView();
                this.previewMenuCloseHandler = () => this.closePreviewMenus();
                this.beforeUnloadHandler = (event) => {
                    if (!this.hasUnsavedLayoutChanges()) return;

                    event.preventDefault();
                    event.returnValue = '';
                };
                this.livewireNavigateHandler = (event) => {
                    if (!this.hasUnsavedLayoutChanges()) return;
                    if (window.confirm(this.actionLabels.unsavedNavigationWarning)) return;

                    event.preventDefault();
                };
                window.addEventListener('beforeunload', this.beforeUnloadHandler);
                document.addEventListener('livewire:navigate', this.livewireNavigateHandler);
                document.addEventListener('click', this.previewMenuCloseHandler);
                this.syncPanelLayout();
                this.previewResizeObserver = new ResizeObserver(() => this.syncPanelLayout());
                this.previewResizeObserver.observe(this.$el);
                this.renderPreview();
                this.previewStatus = this.$wire.visualPreviewStatus || this.previewStatus;
                this.applyPreviewBreakpoint();
            },
            destroy() {
                this.previewResizeObserver?.disconnect();
                window.removeEventListener('beforeunload', this.beforeUnloadHandler);
                document.removeEventListener('livewire:navigate', this.livewireNavigateHandler);
                document.removeEventListener('click', this.previewMenuCloseHandler);
            },
            shadowStyles() {
                return `
                    :host { all: initial; --clb-preview-surface: #fff; color: #030712; font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; font-size: 14px; line-height: 1.43; }
                    *, *::before, *::after { box-sizing: border-box; }
                    a, button, input, select, textarea, form { pointer-events: none !important; }
                    .clb-preview-page { min-height: 100%; container-type: inline-size; border-radius: inherit; background: radial-gradient(circle, rgba(3,7,18,.07) 1px, transparent 1.2px) 0 0 / 18px 18px, var(--gray-50, #f9fafb); color: #030712; }
                    .clb-preview-main { display: grid; gap: 1.125rem; padding: 1.375rem; }
                    .clb-preview-content-layout { display: grid; gap: 1.125rem; align-items: start; }
                    .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr) minmax(13.5rem, 18.75rem); }
                    .clb-preview-region { display: grid; min-width: 0; gap: .625rem; align-self: start; }
                    .clb-preview-region-heading { margin: 0; color: var(--gray-500, #6b7280); font-size: .8125rem; font-weight: 600; line-height: 1.25; }
                    .clb-preview-container-list { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 1.125rem; }
                    .clb-preview-region-sidebar .clb-preview-container-list { grid-template-columns: minmax(0, 1fr); }
                    .clb-preview-container { position: relative; grid-column: span var(--clb-preview-colspan) / span var(--clb-preview-colspan); min-width: 0; overflow: visible; border-radius: .75rem; background: #fff; box-shadow: 0 0 0 1px rgba(3,7,18,.05), 0 1px 2px rgba(0,0,0,.04); transition: box-shadow .15s ease; }
                    .clb-preview-region-sidebar .clb-preview-container { grid-column: 1 / -1; }
                    :host([data-active-breakpoint="tablet"]) .clb-preview-container { grid-column: span var(--clb-preview-tablet-colspan, var(--clb-preview-colspan)) / span var(--clb-preview-tablet-colspan, var(--clb-preview-colspan)); }
                    :host([data-active-breakpoint="tablet"]) .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr); }
                    :host([data-active-breakpoint="mobile"]) .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr); }
                    @container (max-width: 52rem) { .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr); } }
                    :host([data-active-breakpoint="mobile"]) .clb-preview-container { grid-column: 1 / -1; }
                    .clb-preview-container-header { display: flex; min-width: 0; flex-wrap: wrap; align-items: center; gap: .5rem; border-top: 3px solid var(--primary-500, #f59e0b); border-bottom: 1px solid var(--gray-100, #f3f4f6); border-radius: .75rem .75rem 0 0; background: linear-gradient(var(--gray-50, #f9fafb), #fff); padding: .5625rem .75rem; }
                    .clb-preview-container-grip { width: .625rem; height: 1rem; flex: 0 0 auto; color: var(--gray-300, #d1d5db); cursor: grab; }
                    .clb-preview-container-title { min-width: 0; margin: 0; overflow: hidden; font-size: .8125rem; font-weight: 600; line-height: 1.25; text-overflow: ellipsis; white-space: nowrap; }
                    .clb-preview-container-meta { flex: 0 0 auto; color: var(--gray-400, #9ca3af); font-size: .75rem; }
                    .clb-preview-control { pointer-events: auto !important; cursor: pointer; font: inherit; }
                    .clb-preview-control:focus-visible { outline: 2px solid var(--primary-500, #f59e0b); outline-offset: 2px; }
                    .clb-preview-control:disabled { cursor: wait; opacity: .7; }
                    .clb-preview-control-icon { width: 1rem; height: 1rem; flex: 0 0 auto; }
                    .clb-preview-ghost-button { display: inline-flex; margin-left: auto; align-items: center; gap: .3125rem; border: 0; border-radius: .4375rem; background: transparent; padding: .25rem .5rem; color: var(--gray-500, #6b7280); font-size: .75rem; font-weight: 600; white-space: nowrap; }
                    .clb-preview-ghost-button:hover { background: var(--gray-100, #f3f4f6); color: var(--gray-700, #374151); }
                    .clb-preview-widgets { display: grid; gap: .375rem; padding: .5rem; }
                    .clb-preview-widget { position: relative; min-width: 0; border-radius: .5625rem; background: #fff; box-shadow: inset 0 0 0 1px var(--gray-200, #e5e7eb); transition: box-shadow .15s ease; }
                    .clb-preview-widget:hover, .clb-preview-widget:focus-within, .clb-preview-widget.is-menu-open { box-shadow: inset 0 0 0 1px var(--primary-500, #f59e0b), 0 2px 8px rgba(0,0,0,.06); }
                    .clb-preview-row { display: flex; min-width: 0; align-items: center; gap: .625rem; padding: .625rem 5rem .625rem .75rem; }
                    .clb-preview-row-icon { display: grid; width: 1.875rem; height: 1.875rem; flex: 0 0 auto; place-items: center; border-radius: .5rem; background: var(--gray-100, #f3f4f6); color: var(--gray-500, #6b7280); }
                    .clb-preview-row-icon-svg { width: 1rem; height: 1rem; }
                    .clb-preview-row-text { display: grid; min-width: 0; }
                    .clb-preview-row-name { font-weight: 600; overflow-wrap: anywhere; }
                    .clb-preview-missing-actions { display: flex; flex-wrap: wrap; gap: .5rem; padding: .5rem .75rem .75rem; }
                    .clb-preview-row-summary { overflow: hidden; color: var(--gray-500, #6b7280); font-size: .75rem; text-overflow: ellipsis; white-space: nowrap; }
                    .clb-preview-rendered { display: none; overflow: hidden; border-radius: .5625rem; }
                    :host([data-canvas-view="preview"]) .clb-preview-row { display: none; }
                    :host([data-canvas-view="preview"]) .clb-preview-rendered { display: block; }
                    .clb-preview-widget-actions { position: absolute; top: .5625rem; right: .5rem; z-index: 3; display: flex; gap: .125rem; opacity: 0; transition: opacity .15s ease; }
                    .clb-preview-widget:hover > .clb-preview-widget-actions, .clb-preview-widget:focus-within > .clb-preview-widget-actions, .clb-preview-widget.is-selected > .clb-preview-widget-actions, .clb-preview-widget.is-menu-open > .clb-preview-widget-actions { opacity: 1; }
                    @media (hover: none) { .clb-preview-widget-actions { opacity: 1; } }
                    :host([data-canvas-view="preview"]) .clb-preview-widget-actions { border-radius: .5rem; background: var(--clb-preview-surface); padding: .125rem; box-shadow: 0 0 0 1px rgba(3,7,18,.06), 0 2px 6px rgba(0,0,0,.08); }
                    .clb-preview-icon-button { display: grid; width: 1.75rem; height: 1.75rem; place-items: center; border: 0; border-radius: .4375rem; background: transparent; padding: 0; color: var(--gray-500, #6b7280); }
                    .clb-preview-icon-button:hover, .clb-preview-icon-button[aria-expanded="true"] { background: var(--gray-100, #f3f4f6); color: var(--gray-700, #374151); }
                    .clb-preview-menu { position: relative; }
                    .clb-preview-menu-list { position: absolute; top: calc(100% + .25rem); right: 0; z-index: 10; display: grid; width: 10.5rem; gap: .125rem; border-radius: .625rem; background: var(--clb-preview-surface); padding: .25rem; box-shadow: 0 0 0 1px rgba(3,7,18,.05), 0 10px 24px rgba(0,0,0,.12); }
                    .clb-preview-menu-list[hidden] { display: none; }
                    .clb-preview-menu-item { display: flex; width: 100%; align-items: center; gap: .5rem; border: 0; border-radius: .4375rem; background: transparent; padding: .4375rem .5625rem; color: var(--gray-700, #374151); font-size: .8125rem; text-align: left; }
                    .clb-preview-menu-item:hover, .clb-preview-menu-item:focus-visible { background: var(--gray-50, #f9fafb); }
                    .clb-preview-menu-item-danger { color: var(--danger-600, #dc2626); }
                    .clb-preview-empty-state { display: grid; justify-items: center; padding: 1.625rem 1rem 1.75rem; text-align: center; }
                    .clb-preview-empty-state-icon { display: grid; width: 2.75rem; height: 2.75rem; margin-bottom: .625rem; place-items: center; border-radius: 999px; background: var(--gray-100, #f3f4f6); color: var(--gray-400, #9ca3af); }
                    .clb-preview-empty-state-icon-svg { width: 1.375rem; height: 1.375rem; }
                    .clb-preview-empty-state-heading { margin: 0; font-size: .875rem; font-weight: 600; }
                    .clb-preview-empty-state-description { max-width: 20rem; margin: .25rem 0 .875rem; color: var(--gray-500, #6b7280); font-size: .8125rem; }
                    .clb-preview-primary-button { display: inline-flex; height: 2.125rem; align-items: center; gap: .375rem; border: 0; border-radius: .5rem; background: var(--primary-600, #d97706); padding: 0 .75rem; color: #fff; font-size: .8125rem; font-weight: 600; }
                    .clb-preview-primary-button:hover { background: var(--primary-500, #f59e0b); }
                    .clb-preview-control.is-loading { position: relative; color: transparent; }
                    .clb-preview-control.is-loading::after { position: absolute; inset: calc(50% - .4375rem) auto auto calc(50% - .4375rem); width: .875rem; height: .875rem; border: 2px solid rgba(107,114,128,.25); border-top-color: var(--gray-500, #6b7280); border-radius: 999px; content: ''; animation: clb-preview-spin .65s linear infinite; }
                    @keyframes clb-preview-spin { to { transform: rotate(360deg); } }
                    .clb-preview-widget h2, .layout-builder-widget-preview h2 { margin: 0; font-size: 1rem; line-height: 1.35; font-weight: 700; letter-spacing: 0; }
                    .clb-preview-widget p { margin: .375rem 0 0; color: #475569; font-size: .875rem; line-height: 1.5; }
                    .clb-preview-widget-body { display: flex; gap: .75rem; padding: .875rem; }
                    .clb-preview-widget-icon { display: inline-flex; width: 2rem; height: 2rem; flex: 0 0 auto; align-items: center; justify-content: center; border-radius: 999px; background: var(--gray-100, #f3f4f6); color: var(--gray-500, #6b7280); }
                    .clb-preview-widget-type { margin-bottom: .25rem; color: #64748b; font-size: .75rem; font-weight: 600; }
                    .layout-builder-widget-preview { overflow: hidden; border-radius: .5625rem; background: transparent; box-shadow: none; padding: .75rem; }
                    .layout-widget-preview-actions, .layout-widget-assets-toggle { display: none !important; }
                    .clb-preview-fallback { padding: .75rem; color: var(--gray-500, #6b7280); }
                    .clb-preview-empty { width: 100%; border-radius: .75rem; background: rgba(255,255,255,.7); padding: .75rem; color: #71717a; text-align: center; }
                    .clb-preview-empty-page { grid-column: 1 / -1; }
                    [data-clb-preview-node] { cursor: pointer; pointer-events: auto; }
                    [data-clb-preview-node]:focus-visible { outline: 2px solid var(--primary-500, #f59e0b); outline-offset: 2px; }
                    .clb-preview-container.is-selected { box-shadow: 0 0 0 2px var(--primary-500, #f59e0b), 0 8px 18px rgba(15,23,42,.06); }
                    .clb-preview-widget.is-selected { box-shadow: inset 0 0 0 2px var(--primary-500, #f59e0b), 0 2px 8px rgba(0,0,0,.06); }
                    @container(max-width: 58rem) { .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr); } }
                    @media (max-width: 720px) { .clb-preview-content-layout-with-sidebar { grid-template-columns: minmax(0, 1fr); } .clb-preview-container { grid-column: 1 / -1; } }
                    :host-context(.dark) { --clb-preview-surface: #1f2937; color: #e2e8f0; }
                    :host-context(.dark) .clb-preview-page { background: #111827; color: #f8fafc; }
                    :host-context(.dark) .clb-preview-page { background-image: radial-gradient(circle, rgba(255,255,255,.06) 1px, transparent 1.2px); background-size: 18px 18px; }
                    :host-context(.dark) .clb-preview-region-heading { color: #9ca3af; }
                    :host-context(.dark) .clb-preview-container { background: #111827; box-shadow: 0 0 0 1px rgba(255,255,255,.1); }
                    :host-context(.dark) .clb-preview-container-header { border-bottom-color: rgba(255,255,255,.08); background: linear-gradient(rgba(255,255,255,.04), rgba(255,255,255,0)); }
                    :host-context(.dark) .clb-preview-container-grip { color: #4b5563; }
                    :host-context(.dark) .clb-preview-container-meta { color: #6b7280; }
                    :host-context(.dark) .clb-preview-ghost-button { color: #9ca3af; }
                    :host-context(.dark) .clb-preview-ghost-button:hover, :host-context(.dark) .clb-preview-icon-button:hover, :host-context(.dark) .clb-preview-icon-button[aria-expanded="true"] { background: rgba(255,255,255,.08); color: #f3f4f6; }
                    :host-context(.dark) .clb-preview-widget { background: #1e293b; box-shadow: inset 0 0 0 1px rgba(255,255,255,.1); }
                    :host-context(.dark) .clb-preview-widget:hover, :host-context(.dark) .clb-preview-widget:focus-within, :host-context(.dark) .clb-preview-widget.is-menu-open { box-shadow: inset 0 0 0 1px var(--primary-400, #fbbf24), 0 2px 8px rgba(0,0,0,.28); }
                    :host-context(.dark) .clb-preview-row-icon, :host-context(.dark) .clb-preview-empty-state-icon, :host-context(.dark) .clb-preview-widget-icon { background: rgba(255,255,255,.08); color: #9ca3af; }
                    :host-context(.dark) .clb-preview-row-summary, :host-context(.dark) .clb-preview-empty-state-description, :host-context(.dark) .clb-preview-icon-button { color: #9ca3af; }
                    :host-context(.dark) .clb-preview-menu-list { box-shadow: 0 0 0 1px rgba(255,255,255,.1), 0 10px 24px rgba(0,0,0,.4); }
                    :host-context(.dark) .clb-preview-menu-item { color: #e5e7eb; }
                    :host-context(.dark) .clb-preview-menu-item:hover, :host-context(.dark) .clb-preview-menu-item:focus-visible { background: rgba(255,255,255,.06); }
                    :host-context(.dark) .clb-preview-menu-item-danger { color: #f87171; }
                    :host-context(.dark) .clb-preview-widget-type { color: #94a3b8; }
                    :host-context(.dark) .clb-preview-widget p { color: #cbd5e1; }
                    :host-context(.dark) a { color: #7dd3fc; text-decoration-color: rgba(125,211,252,.56); }
                    :host-context(.dark) a:hover,
                    :host-context(.dark) a:focus-visible { color: #bae6fd; text-decoration-color: #bae6fd; }
                    :host-context(.dark) .clb-preview-empty { background: rgba(255,255,255,.06); color: #cbd5e1; }
                    :host-context(.dark) .clb-preview-container.is-selected { box-shadow: 0 0 0 2px var(--primary-400, #fbbf24), 0 8px 18px rgba(0,0,0,.28); }
                    :host-context(.dark) .clb-preview-widget.is-selected { box-shadow: inset 0 0 0 2px var(--primary-400, #fbbf24), 0 2px 8px rgba(0,0,0,.28); }
                `;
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
            renderPreview() {
                this.syncPreviewPayload();

                const host = this.$refs.previewHost;

                if (!host) return;

                const root = host.shadowRoot || host.attachShadow({ mode: 'open' });
                const template = this.previewTemplateElement();
                const html = template ? template.innerHTML : '';

                host.dataset.activeBreakpoint = this.activeBreakpoint;
                host.dataset.canvasView = this.canvasView;
                root.innerHTML = `<style>${this.shadowStyles()}</style>${html}`;
                root.querySelectorAll('[data-clb-preview-node]').forEach((node) => {
                    if (node.dataset.clbPreviewNode === this.selectedNode) {
                        node.classList.add('is-selected');
                    }

                    if (node.dataset.clbPreviewNodeType === 'container') {
                        this.preparePreviewContainerNode(node);
                    }

                    if (node.dataset.clbPreviewNodeType === 'widget') {
                        this.preparePreviewWidgetNode(node);
                    }

                    node.addEventListener('click', (event) => {
                        const selectedTarget = event
                            .composedPath()
                            .find((target) => target instanceof HTMLElement && target.dataset.clbPreviewNode);

                        if (selectedTarget !== node) {
                            return;
                        }

                        event.preventDefault();
                        event.stopPropagation();
                        this.closePreviewMenus();
                        this.selectPreviewNode(node.dataset.clbPreviewNode, node);
                    });
                });
                root.querySelectorAll('[data-clb-preview-action]').forEach((control) => {
                    control.addEventListener('click', (event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        this.handlePreviewControl(control);
                    });
                });
            },
            syncPreviewPayload() {
                this.previewWidgetActions = this.parsePreviewPayload(
                    this.previewPayloadElement('previewWidgetActionsPayload'),
                    this.previewWidgetActions,
                );
                this.previewContainerActions = this.parsePreviewPayload(
                    this.previewPayloadElement('previewContainerActionsPayload'),
                    this.previewContainerActions,
                );
            },
            previewTemplateElement() {
                return this.$el.querySelector('[x-ref="previewTemplate"]') || this.$refs.previewTemplate;
            },
            previewPayloadElement(reference) {
                return this.$el.querySelector(`[x-ref="${reference}"]`) || this.$refs[reference];
            },
            parsePreviewPayload(element, fallback) {
                if (!element?.textContent) return fallback;

                try {
                    return JSON.parse(element.textContent);
                } catch (error) {
                    return fallback;
                }
            },
            preparePreviewContainerNode(node) {
                const action = this.previewContainerActions[node.dataset.clbPreviewNode];
                const label = action?.label
                    ? `${this.actionLabels.editContainer}: ${action.label}`
                    : this.actionLabels.editContainer;

                node.tabIndex = 0;
                node.setAttribute('role', 'button');
                node.setAttribute('aria-label', label);
                node.addEventListener('keydown', (event) => {
                    if (!['Enter', ' '].includes(event.key)) return;
                    if (event.target !== node) return;

                    event.preventDefault();
                    event.stopPropagation();
                    this.selectPreviewNode(node.dataset.clbPreviewNode, node);
                });
            },
            preparePreviewWidgetNode(node) {
                const action = this.previewWidgetActions[node.dataset.clbPreviewNode];
                const label = action?.label ? `${this.actionLabels.edit}: ${action.label}` : this.actionLabels.edit;

                node.tabIndex = 0;
                node.setAttribute('role', 'button');
                node.setAttribute('aria-label', label);
                node.addEventListener('keydown', (event) => {
                    if (!['Enter', ' '].includes(event.key)) return;
                    if (event.target !== node) return;

                    event.preventDefault();
                    event.stopPropagation();
                    this.selectPreviewNode(node.dataset.clbPreviewNode, node);
                });
            },
            handlePreviewControl(control) {
                const controlAction = control.dataset.clbPreviewAction;
                const node = control.closest('[data-clb-preview-node]');
                const handle = node?.dataset.clbPreviewNode;

                if (controlAction === 'menu') {
                    this.togglePreviewMenu(control);

                    return null;
                }

                this.closePreviewMenus();

                if (controlAction === 'add-widget') {
                    const containerAction = this.previewContainerActions[handle];

                    if (!containerAction?.canEditLayout) return null;

                    return this.runPreviewAction('addWidget', { containerKey: containerAction.containerKey }, {}, control);
                }

                const widgetAction = this.previewWidgetActions[handle];

                if (!widgetAction) return null;

                if (controlAction === 'edit') {
                    if (widgetAction.isMissing) return null;

                    return this.openWidgetEditor(handle);
                }

                if (!widgetAction.canEditLayout) return null;

                if (controlAction === 'clone') {
                    return this.runPreviewAction('duplicateWidget', widgetAction, {}, control);
                }

                if (controlAction === 'replace') {
                    return this.runPreviewAction(
                        'addWidget',
                        {
                            containerKey: widgetAction.containerKey,
                            position: widgetAction.widgetIndex,
                            replaceIndex: widgetAction.widgetIndex,
                        },
                        {},
                        control,
                    );
                }

                if (controlAction === 'delete') {
                    return this.runPreviewAction('removeWidget', widgetAction, {}, control);
                }

                return null;
            },
            togglePreviewMenu(trigger) {
                const menu = trigger.parentElement?.querySelector('[role="menu"]');

                if (!menu) return;

                const opening = menu.hidden;

                this.closePreviewMenus();

                if (!opening) return;

                menu.hidden = false;
                trigger.setAttribute('aria-expanded', 'true');
                trigger.closest('[data-clb-preview-node]')?.classList.add('is-menu-open');
                menu.querySelector('[role="menuitem"]')?.focus();
            },
            closePreviewMenus() {
                const root = this.$refs.previewHost?.shadowRoot;

                if (!root) return false;

                let closed = false;

                root.querySelectorAll('.clb-preview-menu-list[role="menu"]').forEach((menu) => {
                    if (!menu.hidden) closed = true;

                    menu.hidden = true;
                });
                root.querySelectorAll('[data-clb-preview-action="menu"]').forEach((trigger) => {
                    trigger.setAttribute('aria-expanded', 'false');
                });
                root.querySelectorAll('.is-menu-open').forEach((node) => node.classList.remove('is-menu-open'));

                return closed;
            },
            readCanvasView() {
                try {
                    const stored = window.localStorage?.getItem(this.canvasViewStorageKey);

                    return stored === 'preview' ? 'preview' : 'rows';
                } catch (error) {
                    return 'rows';
                }
            },
            setCanvasView(view) {
                this.canvasView = view === 'preview' ? 'preview' : 'rows';

                try {
                    window.localStorage?.setItem(this.canvasViewStorageKey, this.canvasView);
                } catch (error) {
                    // Storage can be unavailable in private windows; the choice then lasts for this visit only.
                }

                if (this.$refs.previewHost) {
                    this.$refs.previewHost.dataset.canvasView = this.canvasView;
                }
            },
            toggleCanvasView() {
                this.setCanvasView(this.canvasView === 'preview' ? 'rows' : 'preview');
            },
            markSelectedPreviewNode() {
                const root = this.$refs.previewHost?.shadowRoot;

                if (!root) return;

                root.querySelectorAll('[data-clb-preview-node]').forEach((node) => {
                    node.classList.toggle('is-selected', node.dataset.clbPreviewNode === this.selectedNode);
                });
            },
            markSelectedTreeNode() {
                this.$el.querySelectorAll('[data-layout-builder-tree-node]').forEach((node) => {
                    const row = node.matches('.layout-builder-tree-row')
                        ? node
                        : node.querySelector(':scope > .layout-builder-tree-row');

                    row?.classList.toggle(
                        'layout-builder-tree-row-selected',
                        node.dataset.layoutBuilderTreeNode === this.selectedNode,
                    );
                });
            },
            setActiveBreakpointPreview(breakpoint) {
                this.activeBreakpoint = breakpoint || 'desktop';
                this.applyPreviewBreakpoint();
            },
            applyPreviewBreakpoint() {
                const maxWidth = this.activeBreakpointMaxCanvasWidth();
                const minWidth = this.activeBreakpointMinCanvasWidth();
                const canvas = this.$refs.previewCanvas;
                const host = this.$refs.previewHost;

                canvas?.style.setProperty('--layout-builder-preview-max-width', maxWidth);
                canvas?.style.setProperty('--layout-builder-preview-min-width', minWidth);

                if (!host) return;

                host.dataset.activeBreakpoint = this.activeBreakpoint;
                host.style.maxWidth = maxWidth;
                host.style.minWidth = minWidth;
            },
            activeBreakpointMaxCanvasWidth() {
                return this.breakpointWidths[this.activeBreakpoint] || '100%';
            },
            activeBreakpointMinCanvasWidth() {
                return '0';
            },
            shouldStackContainersForActiveBreakpoint() {
                return this.activeBreakpoint !== 'desktop';
            },
            normalizedTreeSearch() {
                return this.search.trim().toLowerCase();
            },
            treeSearchActive() {
                return this.normalizedTreeSearch() !== '';
            },
            treeItemMatches(element) {
                const term = this.normalizedTreeSearch();

                if (!term) return true;

                return (element.dataset.layoutBuilderTreeSearch || '').toLowerCase().includes(term);
            },
            containerHasMatchingChild(element) {
                if (!this.treeSearchActive()) return false;

                return [...element.querySelectorAll('[data-layout-builder-tree-widget]')].some((widget) =>
                    this.treeItemMatches(widget),
                );
            },
            containerMatches(element) {
                if (!this.treeSearchActive()) return true;

                return this.treeItemMatches(element) || this.containerHasMatchingChild(element);
            },
            widgetMatches(element) {
                return !this.treeSearchActive() || this.treeItemMatches(element);
            },
            treeSearchScope() {
                return this.$el.closest('.layout-builder-visual-editor') || this.$el;
            },
            treeSearchResultCount() {
                if (!this.treeSearchActive()) return 0;

                const scope = this.treeSearchScope();
                const nodes = new Set();

                [...scope.querySelectorAll('[data-layout-builder-tree-container]')]
                    .filter((container) => this.treeItemMatches(container))
                    .forEach((container) => nodes.add(container.dataset.layoutBuilderTreeNode));
                [...scope.querySelectorAll('[data-layout-builder-tree-widget]')]
                    .filter((widget) => this.treeItemMatches(widget))
                    .forEach((widget) => nodes.add(widget.dataset.layoutBuilderTreeNode));

                return nodes.size;
            },
            treeSearchResultLabel() {
                const count = this.treeSearchResultCount();

                return count === 1
                    ? this.actionLabels.treeSearchResult
                    : (this.actionLabels.treeSearchResults || '').replace(':count', count);
            },
            hasTreeSearchResults() {
                return !this.treeSearchActive() || this.treeSearchResultCount() > 0;
            },
            clearTreeSearch() {
                this.search = '';
                this.$nextTick(() => this.$refs.treeSearchInput?.focus());
            },
            treeContainerOpen(open, element) {
                return this.treeSearchActive() ? this.containerMatches(element) : open;
            },
            handleTreeKeydown(event, item) {
                if (! event || ! item) return;

                const visibleNodes = (scope, selector = '[role="treeitem"]') => [...scope.querySelectorAll(selector)]
                    .filter((node) => node.offsetParent !== null);
                const items = visibleNodes(this.treeSearchScope());
                const index = items.indexOf(item);
                const focusItem = (target) => {
                    target?.focus();
                    event.preventDefault();
                };

                if (event.key === 'ArrowDown') {
                    focusItem(items[index + 1]);
                    return;
                }

                if (event.key === 'ArrowUp') {
                    focusItem(items[index - 1]);
                    return;
                }

                if (event.key === 'Home') {
                    focusItem(items[0]);
                    return;
                }

                if (event.key === 'End') {
                    focusItem(items.at(-1));
                    return;
                }

                const container = item.matches('[data-layout-builder-tree-container]')
                    ? item
                    : item.closest('[data-layout-builder-tree-container]');

                if (event.key === 'ArrowRight' && container) {
                    const widgets = container.querySelector('.layout-builder-tree-widgets');

                    if (widgets?.hidden) {
                        container.querySelector('.layout-builder-tree-chevron')?.click();
                    } else {
                        visibleNodes(container, '[data-layout-builder-tree-widget]')[0]?.focus();
                    }

                    event.preventDefault();
                    return;
                }

                if (event.key === 'ArrowLeft' && container === item && !container.querySelector('.layout-builder-tree-widgets')?.hidden) {
                    container.querySelector('.layout-builder-tree-chevron')?.click();
                    event.preventDefault();
                    return;
                }

                if (event.key === 'ArrowLeft' && container && item !== container) {
                    container.focus();
                    event.preventDefault();
                    return;
                }

                if (['Enter', ' '].includes(event.key)) {
                    const trigger = item.matches('[data-layout-builder-tree-container]')
                        ? item.querySelector('.layout-builder-tree-row-container')
                        : item;
                    trigger?.click();
                    event.preventDefault();
                }
            },
            openTree(trigger = null) {
                this.treeReturnFocus = trigger instanceof HTMLElement ? trigger : document.activeElement;
                this.treeOpen = true;
                this.$nextTick(() => this.$refs.treeDrawer?.focus());
            },
            closeTree(restoreFocus = true) {
                this.treeOpen = false;
                if (!restoreFocus) return;

                this.$nextTick(() => {
                    const target = this.treeReturnFocus?.isConnected
                        ? this.treeReturnFocus
                        : this.$refs.treeToggle;
                    target?.focus();
                });
            },
            handleEscape() {
                if (this.closePreviewMenus()) return;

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
                return Boolean(this.$wire.layoutModified);
            },
            refreshPreview(trigger = null) {
                this.previewStatus = 'refreshing';
                this.markPreviewActionLoading(trigger, true);

                return Promise.resolve(this.$wire.$call('refreshVisualPreview'))
                    .then(() => this.afterLivewirePreviewMutation())
                    .then(() => {
                        this.previewStatus = this.$wire.visualPreviewStatus || 'current';
                    })
                    .catch((error) => {
                        this.previewStatus = 'error';
                        throw error;
                    })
                    .finally(() => this.markPreviewActionLoading(trigger, false));
            },
            handleGlobalShortcut(event) {
                if (!event || event.defaultPrevented || event.isComposing) return;

                const modifier = event.metaKey || event.ctrlKey;
                const key = (event.key || '').toLowerCase();

                if (modifier && key === 's') {
                    event.preventDefault();
                    if (this.$wire.layoutModified) {
                        this.$wire.$call('saveLayout', true);
                    }
                    return;
                }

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
                if (this.isEditableTarget(event.target)) return;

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
            toggleTreeCollapsed() {
                this.treeCollapsed = !this.treeCollapsed;
            },
            selectPreviewNode(node, trigger = null) {
                this.inspectorReturnFocus = trigger instanceof HTMLElement ? trigger : document.activeElement;
                this.selectedNode = node;
                this.markSelectedPreviewNode();
                this.markSelectedTreeNode();
                this.scrollSelectedTreeNodeIntoView();

                if (this.compactPanels) {
                    this.$nextTick(() => this.$refs.inspectorPanel?.focus());
                }
            },
            clearSelectedPreviewNode() {
                this.selectedNode = null;
                this.markSelectedPreviewNode();
                this.markSelectedTreeNode();
                this.$nextTick(() => {
                    const target = this.inspectorReturnFocus?.isConnected
                        ? this.inspectorReturnFocus
                        : this.$refs.treeToggle;
                    target?.focus();
                });
            },
            openWidgetEditor(node) {
                const action = this.previewWidgetActions[node];

                if (action?.isMissing) return;

                if (!action) {
                    this.selectNode(node, () => this.$wire.selectPreviewNode(node));

                    return;
                }

                this.selectedNode = node;
                this.markSelectedPreviewNode();
                this.runPreviewAction('editWidget', action);
            },
            openContainerEditor(node) {
                const action = this.previewContainerActions[node];

                if (!action) {
                    this.selectNode(node, () => this.$wire.selectPreviewNode(node));

                    return;
                }

                this.selectedNode = node;
                this.markSelectedPreviewNode();
                this.runPreviewAction('editContainer', action);
            },
            selectNode(node, callback) {
                this.selectedNode = node;
                this.markSelectedPreviewNode();
                this.markSelectedTreeNode();

                let result;

                try {
                    result = callback();
                } catch (error) {
                    throw error;
                }

                Promise.resolve(result).then(() => {
                    this.markSelectedPreviewNode();
                    this.markSelectedTreeNode();
                    this.scrollSelectedTreeNodeIntoView();
                    if (this.compactPanels) {
                        this.$nextTick(() => this.$refs.inspectorPanel?.focus());
                    }
                });
            },
            selectFromTree(node, callback) {
                this.inspectorReturnFocus = this.$refs.treeToggle;
                this.selectNode(node, callback);

                if (this.compactPanels) this.closeTree(false);
            },
            scrollSelectedTreeNodeIntoView() {
                if (!this.selectedNode) return;

                const panel = this.$refs.treePanel;
                const node = panel?.querySelector(`[data-layout-builder-tree-node="${this.selectedNode}"]`);

                if (!panel || !node) return;

                const panelRect = panel.getBoundingClientRect();
                const nodeRect = node.getBoundingClientRect();

                if (nodeRect.top < panelRect.top) {
                    panel.scrollTop -= panelRect.top - nodeRect.top + 12;
                } else if (nodeRect.bottom > panelRect.bottom) {
                    panel.scrollTop += nodeRect.bottom - panelRect.bottom + 12;
                }
            },
            runPreviewAction(actionName, action, extra = {}, trigger = null) {
                const args = {};

                if (action.containerKey !== undefined) {
                    args.containerKey = action.containerKey;
                }

                if (Number.isInteger(action.widgetIndex)) {
                    args.widgetIndex = action.widgetIndex;
                }

                if (Number.isInteger(action.position)) {
                    args.position = action.position;
                }

                if (Number.isInteger(action.replaceIndex)) {
                    args.replaceIndex = action.replaceIndex;
                }

                if (extra.type) {
                    args.type = extra.type;
                }

                if (extra.types) {
                    args.types = extra.types;
                }

                return this.dispatchPreviewAction(actionName, args, trigger);
            },
            dispatchPreviewAction(actionName, args, trigger = null) {
                this.actionLoading = true;
                this.markPreviewActionLoading(trigger, true);

                const directActions = {
                    duplicateContainer: async () => {
                        await this.$wire.$call('duplicateContainer', args.containerKey);
                        await this.$wire.$call('refreshVisualPreview');
                    },
                    removeContainer: async () => {
                        await this.$wire.$call('removeContainer', args.containerKey);
                        await this.$wire.$call('refreshVisualPreview');
                    },
                    removeWidget: async () => {
                        await this.$wire.$call('removeWidget', args.containerKey, args.widgetIndex);
                        await this.$wire.$call('refreshVisualPreview');
                    },
                };

                if (directActions[actionName]) {
                    return Promise.resolve(directActions[actionName]())
                        .then(() => this.afterLivewirePreviewMutation())
                        .finally(() => {
                            this.markPreviewActionLoading(trigger, false);
                            this.actionLoading = false;
                        });
                }

                return Promise.resolve(this.$wire.mountAction(actionName, args)).finally(() => {
                    this.markPreviewActionLoading(trigger, false);
                    this.actionLoading = false;
                });
            },
            afterLivewirePreviewMutation() {
                return new Promise((resolve) => {
                    this.$nextTick(() => {
                        window.requestAnimationFrame(() => {
                            window.setTimeout(() => {
                                this.renderPreview();
                                this.syncSelectedPreviewNode();
                                this.markSelectedPreviewNode();
                                this.markSelectedTreeNode();
                                this.scrollSelectedTreeNodeIntoView();
                                resolve();
                            }, 50);
                        });
                    });
                });
            },
            markPreviewActionLoading(trigger, loading) {
                if (!(trigger instanceof HTMLElement)) return;

                trigger.classList.toggle('is-loading', loading);
                trigger.toggleAttribute('disabled', loading);
                trigger.setAttribute('aria-busy', loading ? 'true' : 'false');
            },
            selectedPreviewAction() {
                return this.previewWidgetActions[this.selectedNode] || this.previewContainerActions[this.selectedNode] || null;
            },
            syncSelectedPreviewNode() {
                if (this.selectedPreviewAction()) return;

                this.selectedNode =
                    Object.keys(this.previewContainerActions)[0] || Object.keys(this.previewWidgetActions)[0] || null;
            },
            selectedPreviewLabel() {
                return this.selectedPreviewAction()?.label || this.actionLabels.layout || '';
            },
            selectedPreviewKind() {
                return this.actionLabels[this.selectedPreviewAction()?.type] || this.actionLabels.layout;
            },
            selectedPreviewMetaRows() {
                const action = this.selectedPreviewAction();

                if (!action) return [];

                if (action.type === 'container') {
                    return [
                        {
                            label: this.actionLabels.area,
                            value: action.areaLabel || this.actionLabels.layout,
                        },
                        {
                            label: this.actionLabels.widgets,
                            value: action.widgetCountLabel || '',
                        },
                        {
                            label: this.actionLabels.width,
                            value: action.colspanLabel || '',
                        },
                    ].filter((row) => row.value);
                }

                return [
                    {
                        label: this.actionLabels.type,
                        value: action.typeLabel || this.actionLabels.widget,
                    },
                    {
                        label: this.actionLabels.placement,
                        value: [action.areaLabel, action.containerLabel].filter(Boolean).join(' / '),
                    },
                    {
                        label: this.actionLabels.assets,
                        value: action.assetCountLabel || '',
                    },
                ].filter((row) => row.value);
            },
            selectedPreviewAssetType() {
                const action = this.selectedPreviewAction();
                const assetTypes = Array.isArray(action?.assetTypes) ? action.assetTypes : [];

                return assetTypes[0]?.type || '';
            },
            selectedPreviewAssetTypes() {
                const action = this.selectedPreviewAction();
                const assetTypes = Array.isArray(action?.assetTypes) ? action.assetTypes : [];

                return assetTypes.map((assetType) => assetType.type);
            },
            selectedPreviewAssetTypeDescriptors() {
                const action = this.selectedPreviewAction();

                return Array.isArray(action?.assetTypes) ? action.assetTypes : [];
            },
            selectedPreviewHasWidgetControls() {
                const action = this.selectedPreviewAction();

                if (!action || action.type !== 'widget') return false;

                return Boolean(
                    action.hasLayoutSettings ||
                    action.canTogglePageAssets ||
                    this.selectedPreviewAssetTypeDescriptors().length > 0,
                );
            },
            runSelectedPreviewAction(actionName, trigger = null, typeOverride = null) {
                const action = this.selectedPreviewAction();

                if (!action) return;

                this.runPreviewAction(
                    actionName,
                    action,
                    {
                        type: typeOverride || this.selectedPreviewAssetType(),
                        types: this.selectedPreviewAssetTypes(),
                    },
                    trigger,
                );
            },
        });
    </script>
@endscript
{{-- format-ignore-end --}}

@unless ($scriptOnly ?? false)
    @include('capell-layout-builder::livewire.filament.layout-builder.visual-editor-markup')
@endunless
