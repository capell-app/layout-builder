<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Filament\Support\Icons\Heroicon;

return [
    'fragments' => ['owner_aliases' => [], 'cache_seconds' => 1800, 'rate_limit_per_minute' => 120],

    'assets' => [
        'section' => [
            'color' => 'info',
            'icon' => Heroicon::OutlinedClipboardDocumentList,
            'model' => Section::class,
        ],
    ],
];
