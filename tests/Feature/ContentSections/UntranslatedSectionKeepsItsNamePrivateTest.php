<?php

declare(strict_types=1);

use Capell\BlockLibrary\Support\DefaultBlockCatalog;
use Capell\ContentSections\Actions\EnsureSectionBlueprintForKeyAction;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Actions\BuildPublicLayoutGraphAction;
use Capell\LayoutBuilder\Actions\LayoutWidgets\UntranslatedSectionsAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasRenderScope;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

uses(CreatesAdminUser::class);

/** What a page in German gets of a section that is written in English only. */
function untranslatedSectionOutput(string $kind): string
{
    $english = Language::factory()->create(['code' => 'en', 'name' => 'English']);
    $german = Language::factory()->create(['code' => 'de', 'name' => 'Deutsch']);
    $site = Site::factory()->create(['language_id' => $english->id]);
    $section = Section::factory()
        ->site($site)
        ->blueprint(EnsureSectionBlueprintForKeyAction::run($kind))
        ->withTranslations($english, ['title' => 'Opening hours', 'content' => '<p>Ten to six.</p>'])
        ->create(['name' => 'Quince box 77', 'visible_until' => now()->addDay()]);
    $widget = Widget::factory()->create(['key' => 'boxes']);
    WidgetAsset::factory()->widget($widget)->asset($section)->create(['order' => 1]);
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'boxes', 'occurrence' => 1]]]]]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($german)->create();

    return json_encode(BuildPublicLayoutGraphAction::run($layout, $page, $german, includeHtml: true), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

it('never shows a visitor the name of a section that is not translated', function (string $kind): void {
    expect(untranslatedSectionOutput($kind))->not->toContain('Quince box 77')->not->toContain('quince-box-77')->not->toContain('Opening hours');
    // Those three are blocks of a text and no saved sections.
})->with(static fn (): array => array_diff(DefaultBlockCatalog::keys(), ['gallery', 'media_split', 'newsletter']));

it('leaves a visitor nothing of a plain section that is not translated', function (): void {
    expect(untranslatedSectionOutput('content'))->not->toContain('<h2')->not->toContain('capell-sections')->not->toContain('Deutsch');
});

it('tells whoever edits the page which language is missing, and leads to the words or to an administrator', function (bool $isAdmin): void {
    if ($isAdmin) {
        test()->actingAsAdmin();
    }

    $html = resolve(LayoutCanvasRenderScope::class)->run(static fn (): string => untranslatedSectionOutput('content'));

    expect($html)->toContain('Quince box 77')->toContain($isAdmin ? 'Not translated yet: Deutsch.' : 'Not translated yet: Deutsch. Ask an administrator.');
    $isAdmin ? expect($html)->toContain('/edit') : expect($html)->not->toContain('href=');
})->with(['administrator' => true, 'somebody without the right' => false]);

it('keeps a section whose words stand with its place on the page', function (array $meta, int $left): void {
    $section = Section::factory()->create()->setRelation('translation', null);
    $widget = Widget::factory()->create();
    $item = WidgetAsset::factory()->widget($widget)->asset($section)->create(['meta' => $meta]);

    // Bug caught: the prices and the address of the demo's pages were gone, because their sections have no words of their own.
    expect(UntranslatedSectionsAction::leaveOut($widget->setRelation('assets', collect([$item->setRelation('asset', $section)])))->assets)->toHaveCount($left);
})->with(['words with the place' => [['title' => 'Come and see us'], 1], 'an empty box' => [['title' => ' '], 0], 'none' => [[], 0]]);
