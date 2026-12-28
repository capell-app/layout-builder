@php
    use Capell\LayoutBuilder\Enums\LayoutBreakpoint;
    use Capell\LayoutBuilder\Models\Widget;
    use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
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
    $isHidden = LayoutContainerVisibility::isHidden($container);
    // A container linked to a preset changes only after it is detached, so it offers no edits.
    $canEditLayout = (bool) ($canEditLayout ?? true) && ! in_array($containerKey, $lockedContainerKeys ?? [], true);
    $addWidgetLabel = __('capell-layout-builder::button.canvas_add_widget');
    $sameText = static fn (?string $first, ?string $second): bool => Str::lower(Str::squish((string) $first)) === Str::lower(Str::squish((string) $second));
    $sectionActions = $canEditLayout ? [
        'move-up' => ['heroicon-o-arrow-up', __('capell-layout-builder::button.move_up')],
        'move-down' => ['heroicon-o-arrow-down', __('capell-layout-builder::button.move_down')],
        'duplicate-container' => ['heroicon-o-square-2-stack', __('capell-layout-builder::button.duplicate_container')],
        'toggle-hidden' => [$isHidden ? 'heroicon-o-eye' : 'heroicon-o-eye-slash', $isHidden ? __('capell-layout-builder::button.show_container') : __('capell-layout-builder::button.hide_container')],
        'delete-container' => ['heroicon-o-trash', __('capell-layout-builder::button.remove_container')],
    ] : [];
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
    @class(['clb-preview-container', 'is-hidden' => $isHidden])
    style="--clb-preview-colspan: {{ $colspan }}; {{ $responsiveStyles }}"
    data-clb-preview-container-position="{{ $entry['position'] }}"
    data-clb-preview-node="{{ $containerHandle }}"
    data-clb-preview-node-type="container"
    aria-label="{{ __('capell-layout-builder::button.select_container', ['container' => $containerTitle]) }}"
>
    @foreach (array_filter(['before' => ($insertable ?? false) ? $entry['position'] : null, 'after' => ($insertableAfter ?? false) ? $entry['position'] + 1 : null], is_int(...)) as $insertEdge => $insertPosition)
        <button
            type="button"
            class="clb-preview-control clb-preview-insert clb-preview-insert-{{ $insertEdge }}"
            data-clb-preview-action="insert-container"
            data-clb-preview-position="{{ $insertPosition }}"
            title="{{ __('capell-layout-builder::button.add_container') }}"
            aria-label="{{ __('capell-layout-builder::button.' . ($insertEdge === 'before' ? 'canvas_add_section_before' : 'canvas_add_section_after'), ['container' => $containerTitle]) }}"
        >
            @svg('heroicon-m-plus', 'clb-preview-control-icon')
        </button>
    @endforeach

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

        <h3
            class="clb-preview-container-title"
            title="{{ $containerTitle }}"
        >
            {{ $containerTitle }}
        </h3>

        @if ($isHidden)
            <span
                class="clb-preview-hidden-badge"
                data-clb-preview-hidden-marker
                title="{{ __('capell-layout-builder::message.container_hidden_from_visitors') }}"
            >
                {{ __('capell-layout-builder::generic.hidden') }}
            </span>
        @endif

        <span class="clb-preview-container-meta">
            {{ trans_choice('capell-layout-builder::message.layout_tree_widget_count', $widgetCount, ['count' => $widgetCount]) }}
        </span>

        @if ($canEditLayout)
            {{-- The bar lies over the header while it is pointed at. A narrow area, or a touch screen, gets the menu instead. --}}
            <div class="clb-preview-container-end">
                <div
                    class="clb-preview-section-bar"
                    role="group"
                    aria-label="{{ __('capell-layout-builder::button.container_actions', ['container' => $containerTitle]) }}"
                >
                    @foreach ($sectionActions as $barAction => [$barIcon, $barLabel])
                        <button
                            type="button"
                            @class([
                                'clb-preview-control clb-preview-icon-button',
                                'clb-preview-icon-button-danger' => $barAction === 'delete-container',
                            ])
                            data-clb-preview-action="{{ $barAction }}"
                            title="{{ $barLabel }}"
                            aria-label="{{ $barLabel }}"
                        >
                            @svg($barIcon, 'clb-preview-control-icon')
                        </button>
                    @endforeach
                </div>

                <div class="clb-preview-menu clb-preview-section-menu">
                    <button
                        type="button"
                        class="clb-preview-control clb-preview-icon-button"
                        data-clb-preview-action="menu"
                        aria-haspopup="menu"
                        aria-expanded="false"
                        title="{{ __('capell-layout-builder::generic.actions') }}"
                        aria-label="{{ __('capell-layout-builder::button.container_actions', ['container' => $containerTitle]) }}"
                    >
                        @svg('heroicon-o-ellipsis-horizontal', 'clb-preview-control-icon')
                    </button>

                    <div
                        class="clb-preview-menu-list"
                        role="menu"
                        hidden
                    >
                        @foreach ($sectionActions as $menuAction => [$menuIcon, $menuLabel])
                            <button
                                type="button"
                                role="menuitem"
                                @class([
                                    'clb-preview-control clb-preview-menu-item',
                                    'clb-preview-menu-item-danger' => $menuAction === 'delete-container',
                                ])
                                data-clb-preview-action="{{ $menuAction }}"
                            >
                                @svg($menuIcon, 'clb-preview-control-icon')
                                <span>{{ $menuLabel }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>

                @if ($widgetCount > 0)
                    <button
                        type="button"
                        class="clb-preview-control clb-preview-ghost-button"
                        data-clb-preview-action="add-widget"
                        data-layout-builder-action="add-widget"
                        title="{{ __('capell-layout-builder::button.canvas_add_widget_to', ['container' => $containerTitle]) }}"
                        aria-label="{{ __('capell-layout-builder::button.canvas_add_widget_to', ['container' => $containerTitle]) }}"
                    >
                        @svg('heroicon-m-plus', 'clb-preview-control-icon')
                        <span>{{ $addWidgetLabel }}</span>
                    </button>
                @endif
            </div>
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
                    $storedHeading = $canEditLayout && $widget instanceof Widget && $previewData !== null && ! $previewData->usesPageContent
                        ? $widget->translation?->title
                        : null;
                    $typeableHeading = is_string($storedHeading) && trim($storedHeading) !== '' && $storedHeading === strip_tags($storedHeading)
                        ? $storedHeading
                        : null;
                    // A second line that says the name again is left out; the name then takes the typing its heading would have.
                    $nameIsHeading = $typeableHeading !== null && $sameText($typeableHeading, $widgetName);
                    $widgetSummary = $sameText($widgetSummary, $widgetName) || $sameText($widgetSummary, $typeableHeading) ? null : $widgetSummary;
                @endphp

                @php
                    $widgetIsHidden = LayoutContainerVisibility::isHidden($containerWidget);
                @endphp

                <article
                    @class(['clb-preview-widget', 'is-hidden' => $widgetIsHidden])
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
                                title="{{ $widgetName }}"
                                @if ($nameIsHeading) data-clb-preview-heading="{{ $widget->getKey() }}" @endif
                                >{{ $widgetName }}</strong
                            >
                            @if ($typeableHeading !== null && ! $nameIsHeading)
                                <span
                                    class="clb-preview-row-heading"
                                    data-clb-preview-heading="{{ $widget->getKey() }}"
                                    title="{{ __('capell-layout-builder::message.canvas_heading_hint') }}"
                                    >{{ $typeableHeading }}</span
                                >
                            @endif
                            @if (filled($widgetSummary))
                                <small class="clb-preview-row-summary">
                                    {{ Str::limit($widgetSummary, 140) }}
                                </small>
                            @endif
                        </span>

                        @if ($widgetIsHidden)
                            <span
                                class="clb-preview-hidden-badge"
                                data-clb-preview-hidden-marker
                                title="{{ __('capell-layout-builder::message.widget_hidden_from_visitors') }}"
                            >
                                {{ __('capell-layout-builder::generic.hidden') }}
                            </span>
                        @endif
                    </div>

                    {{-- A picture of the widget: its links and fields take neither a click nor the keyboard. --}}
                    <div
                        class="clb-preview-rendered"
                        inert
                    >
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
                                        @foreach (['move-up' => ['heroicon-o-arrow-up', __('capell-layout-builder::button.move_up')], 'move-down' => ['heroicon-o-arrow-down', __('capell-layout-builder::button.move_down')]] as $moveAction => [$moveIcon, $moveLabel])
                                            <button
                                                type="button"
                                                role="menuitem"
                                                class="clb-preview-control clb-preview-menu-item"
                                                data-clb-preview-action="{{ $moveAction }}"
                                            >
                                                @svg($moveIcon, 'clb-preview-control-icon')
                                                <span>{{ $moveLabel }}</span>
                                            </button>
                                        @endforeach

                                        <button
                                            type="button"
                                            role="menuitem"
                                            class="clb-preview-control clb-preview-menu-item"
                                            data-clb-preview-action="toggle-hidden"
                                        >
                                            @svg($widgetIsHidden ? 'heroicon-o-eye' : 'heroicon-o-eye-slash', 'clb-preview-control-icon')
                                            <span
                                                >{{ $widgetIsHidden ? __('capell-layout-builder::button.show_widget') : __('capell-layout-builder::button.hide_widget') }}</span
                                            >
                                        </button>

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
