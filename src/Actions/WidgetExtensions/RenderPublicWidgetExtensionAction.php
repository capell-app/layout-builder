<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\WidgetExtensions;

use Capell\Core\Actions\Presentation\ResolvePresentationSettingsAction;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\PublicPageRenderData;
use Capell\Frontend\Exceptions\WidgetLibraryException;
use Capell\LayoutBuilder\Data\WidgetExtensions\WidgetExtensionDefinitionData;
use Capell\LayoutBuilder\Data\WidgetExtensions\WidgetExtensionRenderContextData;
use Capell\LayoutBuilder\Support\ContentBlocks\ContentBlockFaults;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionViewResolver;
use Illuminate\Contracts\View\Factory;
use Spatie\LaravelData\Data;
use Throwable;

final readonly class RenderPublicWidgetExtensionAction
{
    public function __construct(
        private WidgetExtensionRegistry $registry,
        private WidgetExtensionViewResolver $viewResolver,
        private Factory $views,
        private ContentBlockFaults $faults,
    ) {}

    /**
     * @param  array<array-key, mixed>  $widgetData
     * @param  array<string, object>|PublicPageRenderData|null  $payloadSource
     */
    public function render(array $widgetData, PublicPageRenderData|array|null $payloadSource = null): string
    {
        $type = $widgetData['type'] ?? null;
        $definition = is_string($type) ? $this->registry->definition($type) : null;
        if (! $definition instanceof WidgetExtensionDefinitionData) {
            return '';
        }

        $data = is_array($widgetData['data'] ?? null) ? $widgetData['data'] : [];
        $capell = is_array($data['__capell'] ?? null) ? $data['__capell'] : [];
        $instanceId = $capell['instance_id'] ?? null;
        $payload = is_string($instanceId) ? $this->payload($instanceId, $definition->renderData, $payloadSource) : null;

        if (! $payload instanceof Data) {
            $this->faults->prepareThePageAgain();

            return $this->leaveOut($definition, new WidgetLibraryException('There is no data to show in this block.'));
        }

        return $this->faults->shield(function () use ($definition, $widgetData, $payload, $payloadSource): string {
            $html = $this->views->make($this->viewResolver->resolve($definition), [
                'widget' => $payload,
                'renderData' => $payload,
                'context' => $this->safeContext(),
                'publicPageRenderData' => $payloadSource instanceof PublicPageRenderData
                    ? $payloadSource
                    : $this->currentRenderData(),
            ])->render();

            return $this->withRuntime($definition, $widgetData, $html);
        }, fn (Throwable $throwable): string => $this->leaveOut($definition, $throwable));
    }

    private function leaveOut(WidgetExtensionDefinitionData $definition, Throwable $fault): string
    {
        $notice = $this->faults->leaveOut($definition->key, $fault);

        return $notice === ''
            ? $this->views->make('capell-layout-builder::components.layout-widgets.extension-unavailable')->render()
            : $notice;
    }

    /**
     * The frontend runtime only activates lazily loaded resource groups for an
     * element that names them, so a widget with declared resources must carry
     * the same runtime wrapper as every other public widget.
     *
     * @param  array<string, mixed>  $widgetData
     */
    private function withRuntime(WidgetExtensionDefinitionData $definition, array $widgetData, string $html): string
    {
        $usages = BuildWidgetExtensionResourceUsagesAction::run($definition, $widgetData);
        $resourceRuntimes = [];

        foreach ($usages as $usage) {
            $strategy = $usage->presentation->loadingStrategy->value;
            $resourceRuntimes[$strategy] ??= ['settings' => $usage->presentation, 'ids' => []];
            $resourceRuntimes[$strategy]['ids'][] = $usage->publicId;
        }

        $primaryRuntime = array_shift($resourceRuntimes);
        $typeDefaults = $definition->defaultPresentationSettings;
        $typeDefaults['loading_strategy'] = $definition->defaultResourceLoadingStrategy->value;

        return $this->views->make('capell-layout-builder::components.layout-widgets.extension-runtime', [
            'settings' => $primaryRuntime['settings'] ?? ResolvePresentationSettingsAction::make()->fromWidgetBlockData($widgetData, $typeDefaults),
            'resourcePublicIds' => $primaryRuntime['ids'] ?? [],
            'resourceRuntimes' => array_values($resourceRuntimes),
            'html' => $html,
        ])->render();
    }

    /**
     * @template TRenderData of Data
     *
     * @param  class-string<TRenderData>  $renderClass
     * @param  array<string, object>|PublicPageRenderData|null  $payloadSource
     * @return TRenderData|null
     */
    private function payload(string $instanceId, string $renderClass, PublicPageRenderData|array|null $payloadSource): ?Data
    {
        $payload = is_array($payloadSource)
            ? ($payloadSource[$instanceId] ?? null)
            : ($payloadSource ?? $this->currentRenderData())?->contentWidgetPayload($instanceId);

        return $payload instanceof $renderClass ? $payload : null;
    }

    private function currentRenderData(): ?PublicPageRenderData
    {
        if (! app()->bound(FrontendContextReader::class)) {
            return null;
        }

        $data = resolve(FrontendContextReader::class)->getFrontendData('publicPageRenderData');

        return $data instanceof PublicPageRenderData ? $data : null;
    }

    private function safeContext(): WidgetExtensionRenderContextData
    {
        $languageCode = app()->bound(FrontendContextReader::class)
            ? resolve(FrontendContextReader::class)->language()?->code
            : null;

        return new WidgetExtensionRenderContextData($languageCode);
    }
}
