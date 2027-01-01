<?php

declare(strict_types=1);

use BladeUI\Icons\Factory as IconFactory;
use BladeUI\Icons\IconsManifest;
use Capell\Admin\Data\Pages\PageSavingData;
use Capell\Admin\Data\Pages\PageSavingLineData;
use Capell\Admin\Enums\PageStandingEnum;
use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;
use Capell\LayoutBuilder\Data\AdminWidgetPreviewData;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\View\Components\ButtonComponent;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Fluent;
use Illuminate\Support\HtmlString;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// Render the editor's own Blade, without a database, for the browser tests that measure it.
// "fullScreen" adds the page around it: the one bar.
// Reads {"locale": "de", "areas": [{"name": "Main", "colspan": 9, "widgets": [{"name": "Tags", "heading": "Tags"}]}]}.
$read = static fn (mixed $value): Fluent => new Fluent(is_array($value) ? $value : []);
$options = $read(json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR));
$locale = $options->string('locale', 'en')->toString();
$package = dirname(__DIR__, 2);
$cache = sys_get_temp_dir() . '/layout-builder-blade-' . bin2hex(random_bytes(8));
mkdir($cache);
$files = new Filesystem;
$app = new Application(dirname(__DIR__, 4));
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new Repository(['app' => ['locale' => $locale, 'fallback_locale' => 'en'], 'data' => []]));
$app->instance('events', new Dispatcher($app));
$loader = new FileLoader($files, $package . '/resources/lang');
$loader->addNamespace('capell-layout-builder', $package . '/resources/lang');
$loader->addNamespace('capell-admin', dirname(__DIR__, 4) . '/vendor/capell-app/admin/resources/lang');
$loader->addNamespace('capell-ai-orchestrator', dirname($package) . '/ai-orchestrator/resources/lang');
$translator = new Translator($loader, $locale);
$translator->setFallback('en');
$app->instance('translator', $translator);
$icons = new IconFactory($files, new IconsManifest($files, $cache . '/icons.php'));
$icons->add('heroicons', ['path' => dirname(__DIR__, 4) . '/vendor/blade-ui-kit/blade-heroicons/resources/svg', 'prefix' => 'heroicon']);
$app->instance(IconFactory::class, $icons);
$blade = new BladeCompiler($files, $cache);
$blade->directive('svg', static fn (string $expression): string => "<?php echo svg({$expression})->toHtml(); ?>");
// The toolbar is part of a Livewire component; here the component is a plain object.
$blade->prepareStringsForCompilationUsing(static fn (string $source): string => str_replace('$this->', '$editor->', $source));
// Filament's own tags and the builder inside the page are not there without the whole admin: they stand in as plain ones.
$blade->prepareStringsForCompilationUsing(static fn (string $source): string => (string) preg_replace(
    ['/@livewire\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/', '/<x-filament-actions::group\b.*?\/>/s', '/<x-filament-actions::modals \/>/', '/<(\/?)x-filament::(?:button|link)\b/', '/\s:href="/'],
    ['{!! $builder !!}', '<button type="button" title="Schedule">Schedule</button>', '', '<$1a', ' data-href="'],
    $source,
));
$engines = new EngineResolver;
$engines->register('blade', static fn (): CompilerEngine => new CompilerEngine($blade, $files));
$finder = new FileViewFinder($files, [$package . '/resources/views']);
$finder->addNamespace('capell-layout-builder', $package . '/resources/views');
$finder->addNamespace('capell-ai-orchestrator', dirname($package) . '/ai-orchestrator/resources/views');
$views = new Factory($engines, $finder, $app->make('events'));
$views->setContainer($app);
$views->share('__env', $views);
$app->instance('view', $views);
$app->instance(ViewFactory::class, $views);

// An action as Filament prints it: the label of a button has no element of its own.
$action = static fn (string $html, bool $visible = true): HtmlString => new class($html, $visible) extends HtmlString
{
    public function __construct(string $html, private readonly bool $visible)
    {
        parent::__construct($html);
    }

    public function isVisible(): bool
    {
        return $this->visible;
    }
};
$label = static fn (string $key): string => e((string) __('capell-layout-builder::button.' . $key));
$iconButton = static fn (string $key, string $icon): HtmlString => $action('<button type="button" class="fi-ac-icon-btn-action fi-icon-btn fi-size-sm" x-tooltip aria-label="' . $label($key) . '">' . svg($icon, 'fi-icon fi-size-md')->toHtml() . '</button>');
$button = static fn (string $key, ?string $icon, string $classes, bool $visible = true): HtmlString => $action('<button type="button" class="fi-ac-btn-action fi-btn fi-size-sm ' . $classes . '" title="' . $label($key) . '">' . ($icon === null ? '' : svg($icon, 'fi-icon fi-size-sm')->toHtml()) . ' ' . $label($key) . ' </button>', $visible);

// How the page stands, and with it what the bar offers: a live page, one with a draft, one with a date, or one nobody sees.
$standing = $options->string('standing', 'live')->toString();
$saving = match ($standing) {
    'live' => new PageSavingData(PageStandingEnum::Live, SaveButtonEnum::Save, [SaveMenuEnum::SaveAsDraft, SaveMenuEnum::Schedule, SaveMenuEnum::Unpublish]),
    'draft' => new PageSavingData(PageStandingEnum::Live, SaveButtonEnum::Publish, [SaveMenuEnum::SaveDraft, SaveMenuEnum::Schedule, SaveMenuEnum::Unpublish], new PageSavingLineData((string) __('capell-admin::page_saving.waiting'), 'Draft by Anna, today 14:10', '#live', canDiscard: true)),
    'scheduled' => new PageSavingData(PageStandingEnum::Live, SaveButtonEnum::Publish, [SaveMenuEnum::SaveDraft, SaveMenuEnum::Unpublish], new PageSavingLineData('Goes live 3 January, 09:00', 'Draft by Anna, today 14:10', '#live', canDiscard: true, canChangeSchedule: true)),
    'editor' => new PageSavingData(PageStandingEnum::Live, SaveButtonEnum::SaveDraft),
    // Somebody who may not save this page at all.
    'reader' => new PageSavingData(PageStandingEnum::Live),
    default => new PageSavingData(PageStandingEnum::Draft, SaveButtonEnum::Publish, [SaveMenuEnum::SaveDraft, SaveMenuEnum::Schedule]),
};
$said = static fn (string $key): string => e((string) __('capell-admin::page_saving.' . $key));
$link = static fn (string $key, bool $visible): HtmlString => $action('<button type="button" class="fi-ac-link-action fi-link fi-size-xs" title="' . $said($key) . '">' . $said($key) . '</button>', $visible);

// The one button and its menu, as Filament prints what ArrangesTheBar gives it. The names and order are checked there, in PHP.
$primary = implode(' ', FilamentColor::getComponentClasses(ButtonComponent::class, 'primary'));
$menuItem = static fn (string $name, string $words, string $attributes): string => '<button type="button" role="menuitem" tabindex="-1" class="fi-dropdown-list-item fi-ac-grouped-action" data-layout-builder-action="' . $name . '" ' . $attributes . '>' . svg('heroicon-o-bars-4', 'fi-icon')->toHtml() . '<span class="fi-dropdown-list-item-label">' . $words . '</span></button>';
$ways = implode('', array_map(static fn (SaveButtonEnum|SaveMenuEnum $way): string => str_replace('data-layout-builder-action=""', '', $menuItem('', e($way->getLabel()), 'wire:click="' . $way->value . '"')), $saving->menu));
$rest = implode('', [
    $menuItem('toggle-structure', $label('structure'), 'x-on:click="compactPanels ? openTree(toolbarButton()) : toggleTreeCollapsed()"'),
    $menuItem('show-as-rows', $label('show_as_rows'), 'x-on:click="toggleCanvasView()"'),
    $menuItem('theme', $label('theme'), 'x-init="followPageLock($el)"'),
    $menuItem('switch-page', $label('switch_page'), ''),
]);
// Undo stands here for a phone only, whose bar has no room for it.
$tools = implode('', [
    str_replace('class="fi-dropdown-list-item', 'class="layout-builder-phone-only fi-dropdown-list-item', $menuItem('menu-undo', $label('undo'), 'x-init="followPageLock($el)"')),
    $menuItem('menu-redo', $label('redo'), 'x-init="followPageLock($el)"'),
    ...array_map(static fn (string $size): string => $menuItem('preview-' . $size, $label('preview_as_' . $size), 'x-on:click="setActiveBreakpointPreview(\'' . $size . '\')"'), ['desktop', 'tablet', 'mobile']),
]);
$barButtons = array_values(array_filter([
    $saving->main instanceof SaveButtonEnum ? new HtmlString('<button type="button" wire:click="' . $saving->main->value . '" class="fi-ac-btn-action fi-btn fi-size-sm ' . $primary . '" title="' . e($saving->main->getLabel()) . '">' . e($saving->main->getLabel()) . '</button>') : null,
    new HtmlString('<div x-data="filamentDropdown({ isMenu: true })" class="fi-dropdown"><div x-on:mousedown="$event.button === 0 && toggle($event)" class="fi-dropdown-trigger"><button type="button" class="fi-ac-btn-group fi-btn fi-size-md ' . $primary . '" x-tooltip aria-label="' . $label('toolbar_more') . '" data-publish-menu="1" data-layout-builder-action="menu">' . svg('heroicon-m-chevron-down', 'fi-icon fi-size-md')->toHtml() . '</button></div><div x-cloak x-float.placement.bottom-end.flip.offset="{ offset: 8 }" x-ref="panel" role="menu" class="fi-dropdown-panel fi-scrollable">' . ($ways === '' ? '' : '<div class="fi-dropdown-list">' . $ways . '</div>') . '<div class="fi-dropdown-list">' . $tools . '</div><div class="fi-dropdown-list">' . $rest . '</div></div></div>'),
]));

try {
    $containers = [];
    $containerWidgets = [];
    $summaries = [];

    foreach ($options->collect('areas')->values() as $position => $areaInput) {
        $area = $read($areaInput);
        $key = 'area-' . $position;
        $containers[$key] = ['meta' => ['name' => $area->string('name')->toString(), 'colspan' => $area->integer('colspan', 12), 'hidden' => $area->boolean('hidden')], 'widgets' => []];

        foreach ($area->collect('widgets')->values() as $index => $contentInput) {
            $content = $read($contentInput);
            $widget = new Widget;
            $widget->forceFill(['id' => $index + 1, 'name' => $content->string('name')->toString()]);
            $widget->setRelation('translation', $content->filled('heading') ? (object) ['title' => $content->string('heading')->toString()] : null);
            $containers[$key]['widgets'][] = ['widget_key' => 'widget-' . $index];
            $containerWidgets[$key][] = $widget;
            $summaries[$key][$index] = $content->filled('summary') ? $content->string('summary')->toString() : null;
        }
    }

    echo json_encode([
        'canvas' => $views->make('capell-layout-builder::filament.layout-builder.admin-preview.page', [
            'containers' => $containers,
            'containerWidgets' => $containerWidgets,
            'canEditLayout' => true,
            'handleForContainer' => static fn (string $key): string => $key,
            'handleForWidget' => static fn (string $key, int $index): string => $key . '-' . $index,
            'resolveWidgetPreviewData' => static fn (Widget $widget, array $state, string $key, int $index): AdminWidgetPreviewData => new AdminWidgetPreviewData(
                view: 'default',
                label: $widget->name,
                title: null,
                excerpt: null,
                image: null,
                typeLabel: $summaries[$key][$index] ?? null,
                icon: 'heroicon-o-newspaper',
                assetCount: 0,
                hasPageAssets: false,
                usesPageContent: false,
            ),
            'renderWidgetPreview' => static fn (): string => '',
        ])->render(),
        'toolbar' => $toolbar = $views->make('capell-layout-builder::livewire.filament.layout-builder.visual-editor.top-bar', [
            'editor' => new class(['pageSaving' => $saving, 'cancelPageDatesAction' => $link('cancel', $standing === 'scheduled'), 'discardPageDraftAction' => $link('discard', $saving->line?->canDiscard === true), 'fullScreen' => $options->boolean('fullScreen'), 'assistant' => $options->boolean('assistant'), 'barButtons' => $barButtons, 'savesInPageDraft' => true, 'layout' => (object) ['name' => 'Bakery home'], 'layoutIsSharedWithOtherPages' => $options->boolean('shared'), 'otherPagesUsingLayoutCount' => 24, 'layoutModified' => $options->boolean('modified'), 'undoLayoutMutationAction' => $iconButton('undo', 'heroicon-o-arrow-uturn-left'), 'redoLayoutMutationAction' => $iconButton('redo', 'heroicon-o-arrow-uturn-right'), 'themeSettingsAction' => $button('theme', 'heroicon-o-swatch', ''), 'saveLayoutAction' => $button('save_layout', null, 'fi-color fi-color-primary')]) extends Fluent
            {
                /** @return list<HtmlString> */
                public function barButtons(): array
                {
                    return array_values(array_filter((array) $this->get('barButtons'), static fn (mixed $button): bool => $button instanceof HtmlString));
                }

                public function showsAssistant(): bool
                {
                    return (bool) $this->get('assistant');
                }

                public function saysLayoutNeedsPublishRight(): bool
                {
                    return false;
                }
            },
        ])->render(),
        // The assistant's panel, with the sentence about what is sent as a provider that hides contact details gets it.
        'assistant' => $options->boolean('assistant') ? $views->make('capell-layout-builder::livewire.filament.layout-builder.visual-editor.assistant', [
            'editor' => new class
            {
                public function assistantChangesWords(): bool
                {
                    return true;
                }

                public function assistantConversation(): string
                {
                    return 'this-sign-in';
                }

                public function assistantSiteApart(): string
                {
                    return '';
                }

                public function assistantSignOutUrl(): string
                {
                    return '/admin/logout';
                }

                public function whatTheAssistantSends(): string
                {
                    return (string) __('capell-layout-builder::assistant.sent_masked', ['service' => 'OpenAI']);
                }
            },
        ])->render() : null,
        // The whole full-screen page around the builder, with everything that one person can be offered at once.
        'page' => $options->boolean('fullScreen') ? $views->make('capell-layout-builder::filament.pages.visual-editor', [
            'builder' => $toolbar,
            'editor' => new class(['pageFormChanges' => $options->boolean('pageFormChanges')]) extends Fluent
            {
                public function layout(): stdClass
                {
                    return (object) ['name' => 'Bakery home'];
                }

                public function backUrl(): string
                {
                    return '#back';
                }

                public function pageLabel(): string
                {
                    return 'Bakery home page with a name that is far too long for any bar on any screen';
                }

                public function pageFormChangesLine(): ?string
                {
                    return ! $this->get('pageFormChanges') ? null : (string) __('capell-layout-builder::message.draft_has_page_form', ['changes' => 'title “Fresh bread every morning, and cakes to order”, text']);
                }
            },
        ])->render() : null,
    ], JSON_THROW_ON_ERROR);
} finally {
    $files->deleteDirectory($cache);
}
