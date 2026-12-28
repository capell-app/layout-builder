<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Fixtures\WidgetExtensions;

use Capell\LayoutBuilder\Contracts\WidgetExtensions\WidgetExtensionBatchPayloadResolver;
use Capell\LayoutBuilder\Data\WidgetExtensions\WidgetExtensionPayloadBatchData;
use RuntimeException;

/** Stands for a package whose data cannot be read, until the test says that it can. */
final class FailingUntilToldPayloadResolver implements WidgetExtensionBatchPayloadResolver
{
    public function resolve(WidgetExtensionPayloadBatchData $batch): array
    {
        throw_if(config('testing.block_data_works') !== true, RuntimeException::class, 'private-fault-reason');

        $payloads = [];
        foreach ($batch->items as $item) {
            $payloads[$item->instanceId] = new ExampleRenderData('Prepared slides');
        }

        return $payloads;
    }
}
