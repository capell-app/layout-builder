<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Enums;

/**
 * The ready-made layouts the New page form offers. Each one copies the site's default
 * layout, keeps its header, footer and sidebars, and fills the main area with the
 * widgets that suit that kind of page.
 */
enum ReadyMadeLayout: string
{
    case Article = 'article';

    case LandingPage = 'landing-page';

    case Contact = 'contact';

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    public function label(): string
    {
        return __('capell-layout-builder::generic.ready_made_layout_' . str_replace('-', '_', $this->value));
    }

    public function layoutKey(): string
    {
        return 'ready-' . $this->value;
    }
}
