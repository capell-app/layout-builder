<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Widgets;

use Capell\LayoutBuilder\Enums\WidgetComponentEnum;

/**
 * What a widget can show without anybody having filled it in: the placeholder texts Capell
 * once stored in new widgets, and the headings it installs them with. A package adds its own
 * here, or keeps a widget that shows nothing a visitor can read, such as a drawn divider.
 */
final class EmptyWidgetRules
{
    private const array LANGUAGES = ['en', 'de'];

    /** @var list<string> */
    private array $fillerKeys = [
        'capell-layout-builder::generic.announcement_bar_description',
        'capell-layout-builder::generic.snippet_description',
        'capell-layout-builder::generic.latest_pages_description',
    ];

    /** @var list<string> */
    private array $headingKeys = [
        'capell-layout-builder::generic.announcement_bar',
        'capell-layout-builder::generic.snippet',
        'capell-layout-builder::heading.page_children',
        'capell-layout-builder::heading.page_siblings',
        'capell-layout-builder::heading.related_pages',
        'capell-layout-builder::heading.gallery',
        'capell-admin::heading.latest_pages',
        'capell-blog::generic.archives',
        'capell-blog::generic.tags',
        'capell-blog::generic.blog',
    ];

    /** @var list<string> */
    private array $alwaysShown = [];

    /** A translation key whose text was stored as a placeholder. It is never shown. */
    public function filler(string $key): void
    {
        $this->fillerKeys[] = $key;
    }

    /** A translation key of a heading a widget is installed with. Alone, it does not fill the widget. */
    public function heading(string $key): void
    {
        $this->headingKeys[] = $key;
    }

    public function alwaysShow(string $component): void
    {
        $this->alwaysShown[] = $component;
    }

    public function isAlwaysShown(string $component): bool
    {
        return in_array($component, $this->alwaysShown, true);
    }

    /** True only for the exact shipped text, on its own or in the paragraph it was stored in. */
    public function isFiller(string $content): bool
    {
        $content = trim($content);

        return array_any($this->texts($this->fillerKeys), fn (string $text): bool => $content === $text || $content === '<p>' . $text . '</p>');
    }

    /**
     * True where an earlier release stored the name of the widget as its title. Nobody typed it, so it counts as empty.
     */
    public function isInstalledName(?string $component, mixed $title): bool
    {
        $key = match ($component) {
            WidgetComponentEnum::AnnouncementBar->value => 'capell-layout-builder::generic.announcement_bar',
            WidgetComponentEnum::Snippet->value => 'capell-layout-builder::generic.snippet',
            default => null,
        };

        return $key !== null && is_string($title) && in_array(trim($title), $this->texts([$key]), true);
    }

    /** @return list<string> */
    public function installedTexts(): array
    {
        return $this->texts([...$this->headingKeys, ...$this->fillerKeys]);
    }

    /**
     * Every language, because a widget took the words of whoever installed it into each of them.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function texts(array $keys): array
    {
        $texts = [];

        foreach ($keys as $key) {
            foreach (self::LANGUAGES as $language) {
                $text = trans($key, [], $language);

                if (is_string($text) && $text !== $key) {
                    $texts[] = $text;
                }
            }
        }

        return array_values(array_unique($texts));
    }
}
