@php
    use Capell\Core\Enums\ContainerWidthEnum;
    use Capell\Frontend\Actions\GetLayoutContainerWidthAction;
    use Capell\Frontend\Data\MainContentRenderHookData;
    use Capell\LayoutBuilder\Actions\LayoutWidgets\RenderLayoutWidgetAction;
    use Capell\LayoutBuilder\Actions\RenderErrorRecoveryHooksAction;
    use Capell\LayoutBuilder\Actions\WidgetExtensions\RenderPublicWidgetExtensionAction;
    use Capell\LayoutBuilder\Enums\ContainerAlignmentEnum;
    use Capell\LayoutBuilder\Enums\ResponsiveVisibilityEnum;
    use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
    use Capell\LayoutBuilder\Support\CapellLayoutManager;
    use Capell\LayoutBuilder\Support\LayoutWidgetData;
    use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
    use Illuminate\Support\Arr;

    $containerWidth = ! empty($container['meta']['container'])
        ? ContainerWidthEnum::from($container['meta']['container'])
        : GetLayoutContainerWidthAction::run();
    $htmlClass = trim((string) ($htmlClass ?? ''));

    if (! empty($container['meta']['html_class'])) {
        $htmlClass = trim($htmlClass . ' ' . $container['meta']['html_class']);
    }

    $alignment = ContainerAlignmentEnum::tryFrom((string) ($container['meta']['alignment'] ?? ''))
        ?? ContainerAlignmentEnum::Stretch;

    $hiddenOn = (array) ($container['meta']['hidden_on'] ?? []);
    $hideOnMobile = in_array(ResponsiveVisibilityEnum::Mobile->value, $hiddenOn, true);
    $hideOnTablet = in_array(ResponsiveVisibilityEnum::Tablet->value, $hiddenOn, true);
    $hideOnDesktop = in_array(ResponsiveVisibilityEnum::Desktop->value, $hiddenOn, true);

    $currentColspan = (int) $colspan;
    $pageMeta = is_array($page?->meta ?? null) ? $page->meta : [];
    $showHero = ! array_key_exists('show_hero', $pageMeta) || $pageMeta['show_hero'] !== false;
    $errorRecovery = static fn (): string => ($recoveryHookContext ?? null) instanceof MainContentRenderHookData
        ? RenderErrorRecoveryHooksAction::run($recoveryHookContext)
        : '';
@endphp

@if ($colspan === 12 && $previousColspan && $previousColspan !== 12)
    </div>
    </div>
@endif

@if ($colspan !== 12)
    @if (! $previousColspan || $previousColspan === 12)
        <div
            @class([
            'layout-container-shell',
            $containerWidth->getContainerClass(),
        ])
        >
            <div
                class="flex w-full min-w-0 flex-col gap-x-12 lg:grid lg:grid-cols-12 xl:gap-x-16"
            >
    @endif

    <div
        @class([
            'min-w-0 lg:col-span-[var(--colspan)]',
            'lg:col-start-[var(--column-start)]',
        ])
        style="--colspan: {{ $colspan }}; --column-start: {{ $columnStart }};"
    >
@endif

@php
    // A section whose widgets are all left empty goes whole, with its background and space.
    ob_start();
    $leftEmpty = false;
@endphp

<div
    id="layout-container-{{ substr(hash('sha256', (string) $containerKey), 0, 16) }}"
    @class([
        'layout-container',
        ...$presentation->classes(),
        $htmlClass => $htmlClass !== '',
        'self-start justify-self-start' => $alignment === ContainerAlignmentEnum::Start,
        'self-center justify-self-center' => $alignment === ContainerAlignmentEnum::Center,
        'self-end justify-self-end' => $alignment === ContainerAlignmentEnum::End,
        'w-full self-stretch justify-self-stretch' => $alignment === ContainerAlignmentEnum::Stretch,
        'hidden' => $hideOnMobile && $hideOnTablet && $hideOnDesktop,
        'hidden lg:block' => $hideOnMobile && $hideOnTablet && ! $hideOnDesktop,
        'hidden md:block lg:hidden' => $hideOnMobile && ! $hideOnTablet && $hideOnDesktop,
        'hidden md:block' => $hideOnMobile && ! $hideOnTablet && ! $hideOnDesktop,
        'md:hidden' => ! $hideOnMobile && $hideOnTablet && $hideOnDesktop,
        'md:hidden lg:block' => ! $hideOnMobile && $hideOnTablet && ! $hideOnDesktop,
        'lg:hidden' => ! $hideOnMobile && ! $hideOnTablet && $hideOnDesktop,
    ])
>
    @php
        $sectionShows = false;
    @endphp

    @foreach (LayoutWidgetData::fromContainer($container) as $widgetIndex => $widgetData)
        @php
            $widgetKey = LayoutWidgetData::key($widgetData);
            if ($widgetKey === null) {
                continue;
            }

            $widget = CapellLayoutManager::getStoredContainerWidget(
                (string) $containerKey,
                $widgetKey,
                LayoutWidgetData::occurrence($widgetData),
            );

            if (! $widget) {
                continue;
            }

            $component = $widget->getComponent();
            if (! $component) {
                continue;
            }

            $componentKey = (string) $component;
            if (! $showHero && in_array($componentKey, [
                WidgetComponentEnum::Hero->value,
                WidgetComponentEnum::BannerImage->value,
                WidgetComponentEnum::ApHeroBanner->value,
            ], true)) {
                continue;
            }

            $type = $widget->getMetaComponentType();
            $currentColspan = (int) $previousColspan + (int) $colspan;
            if ($columnStart) {
                $currentColspan += $columnStart - 1;
            }

            // Without a page content widget the suggestions still come before a footer that stands in the layout.
            $errorRecoveryOutput = str_ends_with((string) $widget->getMetaComponent(), '.footer') ? $errorRecovery() : '';
        @endphp

        @if ($errorRecoveryOutput !== '')
            @php
                $sectionShows = true;
            @endphp

            <div class="capell-error-recovery">
                {!! $errorRecoveryOutput !!}
            </div>
        @endif

        {{-- One widget that fails is left out; the rest of the page is shown. --}}
        @php
            $widgetOutput = RenderLayoutWidgetAction::run($widget, $__env, [
            ...Arr::except(get_defined_vars(), ['__data', '__path']),
            'component' => $component,
            'containerColspan' => $colspan,
            'container' => $container,
            'containerKey' => (string) $containerKey,
            'containerIndex' => $containerIndex,
            'containerWidth' => $colspan === 12 ? $containerWidth : ContainerWidthEnum::Full,
            'loop' => $loop,
            'layout' => $layout,
            'type' => $type,
            'widget' => $widget,
            'widgetIndex' => $widgetIndex,
            'widgetData' => $widgetData,
            'widgetKey' => $widgetKey,
            'publicRenderData' => $publicRenderData ?? null,
            'pageSlot' => $pageSlot,
        ]);
            $sectionShows = $sectionShows || trim($widgetOutput) !== '';
            $leftEmpty = $leftEmpty || $widgetOutput === '';
        @endphp

        {!! $widgetOutput !!}

        @if ($widgetKey === 'page-content')
            @php
                $errorRecoveryOutput = $errorRecovery();
            @endphp
            @if ($errorRecoveryOutput !== '')
                @php
                    $sectionShows = true;
                @endphp

                <div class="capell-error-recovery">
                    {!! $errorRecoveryOutput !!}
                </div>
            @endif
        @endif
    @endforeach

    @foreach ($container['widgets'] ?? [] as $widgetExtensionData)
        @if (
            is_array($widgetExtensionData)
            && LayoutWidgetData::key($widgetExtensionData) === null
            && is_string($widgetExtensionData['type'] ?? null)
            && resolve(WidgetExtensionRegistry::class)->definition($widgetExtensionData['type']) !== null
        )
            @php
                $sectionShows = true;
            @endphp

            {!! resolve(RenderPublicWidgetExtensionAction::class)->render($widgetExtensionData) !!}
        @endif
    @endforeach
</div>

@php
    $sectionHtml = ob_get_clean();
@endphp

@if ($sectionShows || ! $leftEmpty || resolve(\Capell\LayoutBuilder\Support\Canvas\LayoutCanvasRenderScope::class)->isActive())
    {!! $sectionHtml !!}
@else
    {{-- Printed so that a layout of empty widgets is not taken for no layout, which shows the page's own text. --}}
    <!-- -->
@endif

@if ($colspan !== 12)
    </div>

    @if ($currentColspan === 12)
        </div>
        </div>
    @endif
@endif
