<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\LayoutWidgets;

use Capell\LayoutBuilder\Support\Widgets\EmptyWidgetRules;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The one rule for an empty widget, judged on what it would put on the page, so it holds for
 * every widget whoever made it: nothing to read but the words it was installed with, and no
 * picture, film, field, button, link or hook for a script. Anything else counts, so a doubtful one is shown.
 *
 * @method static bool run(string $html)
 */
final class WidgetShowsNothingAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly EmptyWidgetRules $rules) {}

    public function handle(string $html): bool
    {
        $html = (string) preg_replace('~<!--.*?-->|<(script|style|template)\b[^>]*>.*?</\1\s*>~is', ' ', $html);

        $somethingToSeeOrUse = '~<(?:img|picture|video|audio|iframe|embed|object|svg|canvas|form|input|select|textarea|button|table|hr)\b'
            . '|<a\b[^>]*\shref\s*='
            . '|<[a-z]+-[a-z-]+[\s/>]'
            . '|\s(?:wire:id|x-data)\b'
            // A script or a link may fill or point at an element with its own data or id.
            . '|\sdata-(?!capell-widget-(?:runtime|settings|resources)\b)[a-z]'
            . '|\sid="(?!(?:layout-|widget-))'
            . '|--widget-background-image|background-image\s*:~i';

        if (preg_match($somethingToSeeOrUse, $html) === 1) {
            return false;
        }

        $installed = $this->rules->installedTexts();

        foreach (preg_split('~<[^>]*>~', $html) ?: [$html] as $text) {
            $text = (string) preg_replace('~^[\s\x{00A0}]+|[\s\x{00A0}]+$~u', '', html_entity_decode($text, ENT_QUOTES | ENT_HTML5));

            if ($text !== '' && ! in_array($text, $installed, true)) {
                return false;
            }
        }

        return true;
    }
}
