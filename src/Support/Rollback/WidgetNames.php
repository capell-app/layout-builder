<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Rollback;

use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Support\Str;

/** What the editor calls a widget, from the key a layout has for it. One in the bin still has its name. */
final class WidgetNames
{
    public static function of(string $key): string
    {
        $name = Widget::query()->withoutGlobalScopes()->where('key', $key)->orderByRaw('deleted_at is not null')->value('name');

        return is_string($name) && $name !== '' ? $name : Str::headline($key);
    }
}
