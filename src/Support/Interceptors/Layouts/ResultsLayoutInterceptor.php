<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Interceptors\Layouts;

use Capell\Core\Contracts\ModelInterceptors\LayoutInterceptorInterface;
use Capell\Core\Models\Layout;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\TableName;

final class ResultsLayoutInterceptor implements LayoutInterceptorInterface
{
    public function beforeCreate(array $data): array
    {
        return $data;
    }

    public function afterCreated(Layout $layout, array $data): void
    {
        if (! resolve(RuntimeSchemaState::class)->hasColumn(TableName::resolve('layouts'), 'containers')) {
            return;
        }

        // This also runs for a layout that is there already, and what an editor put on it stays.
        if (is_array($layout->containers) && $layout->containers !== []) {
            return;
        }

        $layout->update([
            'containers' => [],
        ]);
    }
}
