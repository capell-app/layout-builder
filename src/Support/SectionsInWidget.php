<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\ContentSections\Models\Section;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * Sections bring their own look: a widget that holds them shows one below the other, whatever its own settings for a
 * grid or a carousel say.
 */
final class SectionsInWidget
{
    /** @var WeakMap<Widget, bool>|null A form asks for each of its fields. */
    private static ?WeakMap $answers = null;

    public static function drawThemselves(?Model $record): bool
    {
        if (! $record instanceof Widget || ! $record->exists) {
            return false;
        }

        self::$answers ??= new WeakMap;

        return self::$answers[$record] ??= $record->assets()->toBase()->distinct()->pluck('asset_type')->all() === [new Section()->getMorphClass()];
    }
}
