<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Data;

use Spatie\LaravelData\Data;

class WidgetScaffoldData extends Data
{
    public function __construct(
        public readonly string $viewPath,
        public readonly bool $created,
        public readonly string $providerPath,
        public readonly bool $providerRegistered,
        public readonly string $seederSnippet,
    ) {}
}
