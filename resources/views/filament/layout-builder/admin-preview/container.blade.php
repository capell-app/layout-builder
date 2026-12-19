@php
    use Capell\LayoutBuilder\Enums\LayoutBreakpoint;
    use Capell\LayoutBuilder\Models\Widget;
    use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
    use Illuminate\Support\Str;

    $containerKey = (string) $entry['key'];
    $container = $entry['container'];
    $containerHandle = $handleForContainer($containerKey);
    $containerTitle = (string) ($container['meta']['name'] ?? Str::of($containerKey)->headline());
    $colspan = min(12, max(1, (int) data_get($container, 'meta.colspan', 12)));
    $responsiveStyles = collect(LayoutBreakpoint::cases())
        ->map(function (LayoutBreakpoint $breakpoint) use ($container, $colspan): string {
            $responsiveColspan = min(12, max(1, (int) data_get($container, 'meta.responsive.' . $breakpoint->value . '.colspan', $colspan)));

            return '--clb-preview-' . $breakpoint->value . '-colspan: ' . $responsiveColspan;
        })
        ->implode('; ');
    $widgets = is_array($container['widgets'] ?? null) ? $container['widgets'] : [];
    $widgetCount = count($widgets);
    // A container linked to a preset changes only after it is detached, so it offers no edits.
    $canEditLayout = (bool) ($canEditLayout ?? true) && ! in_array($containerKey, $lockedContainerKeys ?? [], true);
    $addWidgetLabel = __('capell-layout-builder::button.canvas_add_widget');
    $extensionLabel = static function (object $extension): string {
        $filamentWidget = $extension->filamentWidget;
        $label = is_string($filamentWidget) && is_subclass_of($filamentWidget, \Capell\Admin\Contracts\Widgets\FilamentWidget::class)
            ? $filamentWidget::make()->getLabel()
            : null;

        $label = $label instanceof \Illuminate\Contracts\Support\Htmlable ? strip_tags($label->toHtml()) : $label;

        return filled($label) ? (string) $label : (string) Str::of($extension->key)->afterLast('.')->headline();
    };
@endphp

<section
    class="clb-preview-container"
    style="--clb-preview-colspan: {{ $colspan }}; {{ $responsiveStyles }}"
    data-clb-preview-container-position="{{ $entry['position'] }}"
    data-clb-preview-node="{{ $containerHandle }}"
    data-clb-preview-node-type="container"
    aria-label="{{ __('capell-layout-builder::button.select_container', ['container' => $containerTitle]) }}"
>
    <header class="clb-preview-container-header">
        <svg
            class="clb-preview-container-grip"
            aria-hidden="true"
            fill="currentColor"
            viewBox="0 0 10 16"
        >
            <circle
                cx="3"
                cy="3"
                r="1.25"
            />
            <circle
                cx="7"
                cy="3"
                r="1.25"
            />
            <circle
                cx="3"
                cy="8"
                r="1.25"
            />
            <circle
                cx="7"
                cy="8"
                r="1.25"
            />
            <circle
                cx="3"
                cy="13"
                r="1.25"
            />
            <circle
                cx="7"
                cy="13"
                r="1.25"
            />
        </svg>

        <h3 class="clb-preview-container-title">{{ $containerTitle }}</h3>

        <span class="clb-preview-container-meta">
            {{ trans_choice('capell-layout-builder::message.layout_tree_widget_count', $widgetCount, ['count' => $widgetCount]) }}
        </span>

        @if ($canEditLayout && $widgetCount > 0)
            <button
                type="button"
                class="clb-preview-control clb-preview-ghost-button"
                data-clb-preview-action="add-widget"
                data-layout-builder-action="add-widget"
                aria-label="{{ __('capell-layout-builder::button.canvas_add_widget_to', ['container' => $containerTitle]) }}"
            >
                @svg('heroicon-m-plus', 'clb-preview-control-icon')
                <span>{{ $addWidgetLabel }}</span>
            </button>
        @endif
    </header>

    @if ($widgetCount > 0)
        <div class="clb-preview-widgets">
            @foreach ($widgets as $widgetIndex => $containerWidget)
                @php
                    $widget = $containerWidgets[$containerKey][$widgetIndex] ?? null;
                    $widget = $widget instanceof Widget && ! $widget->isMissingPlaceholder() ? $widget : null;
                    $missingWidgetKey = (string) data_get($containerWidget, 'widget_key', __('capell-admin::generic.unknown'));
                    // A block an extension places inline (by type, such as the theme's sign-in menu) has no saved widget, but is not missing.
                    $extensionType = $widget === null && ! is_string(data_get($containerWidget, 'widget_key')) ? data_get($containerWidget, 'type') : null;
                    $extension = is_string($extensionType) ? resolve(WidgetExtensionRegistry::class)->definition($extensionType) : null;
                    $widgetHandle = $handleForWidget($containerKey, (int) $widgetIndex);
                    $containerWidgetState = is_array($containerWidget) ? $containerWidget : [];
                    $previewData = $widget instanceof Widget
                        ? $resolveWidgetPreviewData($widget, $containerWidgetState, $containerKey, (int) $widgetIndex)
                        : null;
                    $widgetName = $previewData?->label
                        ?? ($extension !== null ? $extensionLabel($extension) : null)
                        ?? __('capell-layout-builder::message.missing_widget_heading');
                    $widgetSummary = $previewData === null
                        ? ($extension !== null
                            ? __('capell-layout-builder::message.extension_widget_description')
                            : __('capell-layout-builder::message.missing_widget_description', ['widget' => $missingWidgetKey]))
                        : collect([$previewData->excerpt, $previewData->title !== $previewData->label ? $previewData->title : null, $previewData->typeLabel])
                            ->map(fn (?string $text): string => trim(strip_tags((string) $text)))
                            ->first(fn (string $text): bool => $text !== '');
                @endphp

                <article
                    class="clb-preview-widget"
                    data-clb-preview-node="{{ $widgetHandle }}"
                    data-clb-preview-node-type="widget"
                >
                    <div class="clb-preview-row">
                        <span
                            class="clb-preview-row-icon"
                            aria-hidden="true"
                        >
                            @svg($previewData?->icon ?: ($widget === null && $extension === null ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-cube'), 'clb-preview-row-icon-svg')
                        </span>

                        <span class="clb-preview-row-text">
                            <strong
                                class="clb-preview-row-name"
                                >{{ $widgetName }}</strong
                            >
                            @if (filled($widgetSummary))
                                <small class="clb-preview-row-summary">
                                    {{ Str::limit($widgetSummary, 140) }}
                                </small>
                            @endif
                        </span>
                    </div>

                    <div class="clb-preview-rendered">
                        @if ($widget instanceof Widget && $previewData !== null)
                            {!! $renderWidgetPreview($previewData, $widget, $containerWidgetState, $containerKey, (int) $widgetIndex) !!}
                        @elseif ($extension !== null)
                            <div
                                class="clb-preview-fallback"
                                data-clb-preview-extension-widget="{{ $extension->key }}"
                            >
                                <p>{{ __('capell-layout-builder::message.extension_widget_description') }}</p>
                            </div>
                        @else
                            <div
                                class="clb-preview-fallback"
                                data-clb-preview-missing-widget
                            >
                                <p>
                                    {{ __('capell-layout-builder::message.missing_widget_description', ['widget' => $missingWidgetKey]) }}
                                </p>
                            </div>
                        @endif
                    </div>

                    @if ($widget === null && $extension === null && $canEditLayout)
                        <div class="clb-preview-missing-actions">
                            <button
                                type="button"
                                class="clb-preview-control clb-preview-ghost-button"
                                data-clb-preview-action="replace"
                            >
                                @svg('heroicon-o-arrow-path', 'clb-preview-control-icon')
                                <span
                                    >{{ __('capell-layout-builder::button.replace_widget') }}</span
                                >
                            </button>

                            <button
                                type="button"
                                class="clb-preview-control clb-preview-ghost-button"
                                data-clb-preview-action="delete"
                            >
                                @svg('heroicon-o-trash', 'clb-preview-control-icon')
                                <span
                                    >{{ __('capell-layout-builder::button.remove') }}</span
                                >
                            </button>
                        </div>
                    @endif

                    @if ($widget instanceof Widget)
                        <div class="clb-preview-widget-actions">
                            <button
                                type="button"
                                class="clb-preview-control clb-preview-icon-button"
                                data-clb-preview-action="edit"
                                title="{{ __('capell-layout-builder::button.edit') }}"
                                aria-label="{{ __('capell-layout-builder::button.canvas_edit_widget', ['widget' => $widgetName]) }}"
                            >
                                @svg('heroicon-o-pencil-square', 'clb-preview-control-icon')
                            </button>

                            <div class="clb-preview-menu">
                                <button
                                    type="button"
                                    class="clb-preview-control clb-preview-icon-button"
                                    data-clb-preview-action="menu"
                                    aria-haspopup="menu"
                                    aria-expanded="false"
                                    title="{{ __('capell-layout-builder::generic.actions') }}"
                                    aria-label="{{ __('capell-layout-builder::button.widget_actions', ['widget' => $widgetName]) }}"
                                >
                                    @svg('heroicon-o-ellipsis-horizontal', 'clb-preview-control-icon')
                                </button>

                                <div
                                    class="clb-preview-menu-list"
                                    role="menu"
                                    hidden
                                >
                                    <button
                                        type="button"
                                        role="menuitem"
                                        class="clb-preview-control clb-preview-menu-item"
                                        data-clb-preview-action="edit"
                                    >
                                        @svg('heroicon-o-pencil-square', 'clb-preview-control-icon')
                                        <span
                                            >{{ __('capell-layout-builder::button.edit') }}</span
                                        >
                                    </button>

                                    @if ($canEditLayout)
                                        <button
                                            type="button"
                                            role="menuitem"
                                            class="clb-preview-control clb-preview-menu-item"
                                            data-clb-preview-action="clone"
                                        >
                                            @svg('heroicon-o-square-2-stack', 'clb-preview-control-icon')
                                            <span
                                                >{{ __('capell-layout-builder::button.clone') }}</span
                                            >
                                        </button>

                                        <button
                                            type="button"
                                            role="menuitem"
                                            class="clb-preview-control clb-preview-menu-item clb-preview-menu-item-danger"
                                            data-clb-preview-action="delete"
                                        >
                                            @svg('heroicon-o-trash', 'clb-preview-control-icon')
                                            <span
                                                >{{ __('capell-layout-builder::button.delete') }}</span
                                            >
                                        </button>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    @else
        <div class="clb-preview-empty-state">
            <span
                class="clb-preview-empty-state-icon"
                aria-hidden="true"
            >
                @svg('heroicon-o-squares-plus', 'clb-preview-empty-state-icon-svg')
            </span>

            <h4 class="clb-preview-empty-state-heading">
                {{ __('capell-layout-builder::message.container_no_widgets_heading') }}
            </h4>

            <p class="clb-preview-empty-state-description">
                {{ $canEditLayout ? __('capell-layout-builder::message.container_no_widgets_description') : __('capell-layout-builder::message.container_no_widgets_read_only') }}
            </p>

            @if ($canEditLayout)
                <button
                    type="button"
                    class="clb-preview-control clb-preview-primary-button"
                    data-clb-preview-action="add-widget"
                    data-layout-builder-action="add-widget"
                    aria-label="{{ __('capell-layout-builder::button.canvas_add_widget_to', ['container' => $containerTitle]) }}"
                >
                    @svg('heroicon-m-plus', 'clb-preview-control-icon')
                    <span>{{ $addWidgetLabel }}</span>
                </button>
            @endif
        </div>
    @endif
</section>
