<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/**
 * What a person can press or fill in without opening anything: closed menus, closed groups, the closed Structure column,
 * windows and what only a phone shows are left out.
 *
 * @return list<string> the name of each control
 */
function controlsInView(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR);
    $class = static fn (string $name): string => 'contains(concat(" ", normalize-space(@class), " "), " ' . $name . ' ")';
    $closed = implode(' or ', [
        '@x-cloak', 'self::template', 'self::script', '@type="hidden"', '@type="file"', '@role="menu"',
        $class('fi-dropdown-panel'), $class('fi-modal'), $class('layout-builder-phone-only'),
        $class('layout-builder-visual-panel-tree'), $class('layout-builder-responsive-drawer'), $class('layout-builder-inspector-menu-list'),
    ]);
    $controls = new DOMXPath($document)->query(
        '//*[self::button or self::a or self::input or self::select or self::textarea or self::summary or @contenteditable="true"]'
        . '[not(ancestor-or-self::*[' . $closed . '])]',
    );

    return array_map(static function (DOMNode|DOMNameSpaceNode $control): string {
        assert($control instanceof DOMElement);
        $named = array_filter(array_map($control->getAttribute(...), ['aria-label', 'title', 'id']));

        return trim((string) preg_replace('/\s+/', ' ', $control->textContent)) ?: (string) reset($named);
    }, iterator_to_array($controls ?: [], false));
}

it('shows sixteen controls at most in the bar and the panel when a headline is chosen, each with a name', function (): void {
    // Bug caught: choosing a headline put 46 controls in view. With the four over the page, twenty is the most.
    test()->actingAsAdmin();
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations($language)->create();
    $widget = Widget::factory()->create(['key' => 'headline', 'name' => 'Headline']);
    Translation::factory()->translatable($widget)->language($language)->create(['title' => 'Come and see us']);
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'headline', 'occurrence' => 1]]]]]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();

    $html = Livewire::test(LayoutBuilder::class, [
        'siteId' => $site->getKey(), 'layoutId' => $layout->getKey(), 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => true,
    ])->call('openInspectorWidget', 'main', 0)->html();
    $controls = controlsInView($html);

    expect(count($controls))->toBeLessThanOrEqual(16)->toBeGreaterThan(8)
        ->and(array_filter($controls, static fn (string $name): bool => $name === ''))->toBe([]);
});
