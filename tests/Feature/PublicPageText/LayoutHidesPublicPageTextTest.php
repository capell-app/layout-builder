<?php

declare(strict_types=1);

use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\LayoutBuilder\Enums\LayoutTypeEnum;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\PublicPageText\LayoutHidesPublicPageText;
use Illuminate\Support\Facades\DB;

/** @return array<string, mixed> */
function pageTextContainer(bool $hidden, string $widget, string $area = 'main', bool $showsPageText = false): array
{
    return [
        'meta' => ['hidden' => $hidden, 'area' => $area],
        'widgets' => [['widget_key' => $widget, 'meta' => ['show_page_content' => $showsPageText]]],
    ];
}

/**
 * @param  array<string, bool>  $widgets  whether each is hidden by itself, by its key
 * @return array<string, mixed>
 */
function pageTextWidgets(array $widgets, string $area = 'main'): array
{
    return ['meta' => ['area' => $area], 'widgets' => array_map(
        static fn (string $key, bool $hidden): array => ['widget_key' => $key, 'meta' => ['hidden' => $hidden]],
        array_keys($widgets),
        $widgets,
    )];
}

it("says a page's text is hidden only when no visible section prints it", function (array $containers, bool $hidden): void {
    Widget::factory()->create(['key' => 'article-body', 'component' => WidgetComponentEnum::PageContent->value]);
    Widget::factory()->create(['key' => 'page-content', 'component' => WidgetComponentEnum::BannerImage->value]);
    Widget::factory()->create(['key' => 'tags']);
    Widget::factory()->create(['key' => 'banner']);
    Widget::factory()->create(['key' => 'article-off', 'component' => WidgetComponentEnum::PageContent->value, 'status' => false]);
    Widget::factory()->create(['key' => 'tags-off', 'status' => false]);
    $page = Page::factory()->create();
    $page->setRelation('layout', new Layout(['containers' => $containers]));

    expect(resolve(PublicPageTextRegistry::class)->isHidden($page))->toBe($hidden);
})->with([
    'its only section is hidden' => [fn (): array => ['a' => pageTextContainer(true, 'page-content')], true],
    'its section is hidden beside a visible one without the text' => [fn (): array => ['a' => pageTextContainer(true, 'page-content'), 'b' => pageTextContainer(false, 'banner')], true],
    'a widget with another key prints it in the hidden section' => [fn (): array => ['a' => pageTextContainer(true, 'article-body'), 'b' => pageTextContainer(false, 'banner')], true],
    'a widget set to show page content is in the hidden section' => [fn (): array => ['a' => pageTextContainer(true, 'tags', showsPageText: true), 'b' => pageTextContainer(false, 'banner')], true],
    'every main section is hidden and none prints it' => [fn (): array => ['a' => pageTextContainer(true, 'banner')], true],
    'another visible section also prints it' => [fn (): array => ['a' => pageTextContainer(true, 'page-content'), 'b' => pageTextContainer(false, 'article-body')], false],
    'a visible widget set to show page content prints it' => [fn (): array => ['a' => pageTextContainer(true, 'page-content'), 'b' => pageTextContainer(false, 'tags', showsPageText: true)], false],
    'the visible widget that would print it is switched off' => [fn (): array => ['a' => pageTextContainer(true, 'page-content'), 'b' => pageTextContainer(false, 'article-off')], true],
    'nothing is hidden' => [fn (): array => ['a' => pageTextContainer(false, 'article-body')], false],
    'a placed key has no widget, so nobody can say what it showed' => [fn (): array => ['a' => pageTextContainer(false, 'gone'), 'b' => pageTextContainer(false, 'banner')], true],
    'a placed key has no widget and nothing else is shown' => [fn (): array => ['a' => pageTextContainer(false, 'gone')], false],
    'a placed key has no widget and the text is shown elsewhere' => [fn (): array => ['a' => pageTextContainer(true, 'gone'), 'b' => pageTextContainer(false, 'article-body')], false],
    'the page content widget shows another component' => [fn (): array => ['a' => pageTextContainer(false, 'page-content'), 'b' => pageTextContainer(true, 'article-body')], true],
    'an unrelated widget is switched off beside the text' => [fn (): array => ['a' => pageTextContainer(false, 'tags-off'), 'b' => pageTextContainer(false, 'article-body')], false],
    'no section prints it, and another is hidden' => [fn (): array => ['a' => pageTextContainer(true, 'banner'), 'b' => pageTextContainer(false, 'banner')], true],
    'no section prints it, and none is hidden' => [fn (): array => ['a' => pageTextContainer(false, 'banner')], true],
    'only a footer section is hidden' => [fn (): array => ['a' => pageTextContainer(true, 'banner', 'footer')], false],
    'it has no sections' => [fn (): array => [], false],
    'its only widget is hidden' => [fn (): array => ['a' => pageTextWidgets(['article-body' => true])], true],
    'the widget with the text is hidden beside one without' => [fn (): array => ['a' => pageTextWidgets(['article-body' => true, 'banner' => false])], true],
    'a widget without the text is hidden and nothing else is there' => [fn (): array => ['a' => pageTextWidgets(['banner' => true])], true],
    'a widget without the text is hidden beside the one with it' => [fn (): array => ['a' => pageTextWidgets(['article-body' => false, 'banner' => true])], false],
    'only a widget in the footer is hidden' => [fn (): array => ['a' => pageTextWidgets(['banner' => true], 'footer')], false],
]);

it('decides which widget prints the text by the component a visitor gets', function (array $widget, array $type, bool $prints): void {
    $blueprint = Blueprint::factory()->type(LayoutTypeEnum::Widget)->create();
    // Written as an import would: saving the model moves a component out of the settings.
    DB::table($blueprint->getTable())->where('id', $blueprint->id)->update(array_map(static fn (mixed $value): mixed => is_array($value) ? json_encode($value) : $value, ['component' => null, ...$type]));
    $body = Widget::factory()->for($blueprint, 'blueprint')->create(['key' => 'body', 'component' => null, ...$widget]);
    Widget::factory()->create(['key' => 'banner', 'component' => WidgetComponentEnum::BannerImage->value]);
    Widget::factory()->create(['key' => 'article', 'component' => WidgetComponentEnum::PageContent->value]);
    expect($body->load('blueprint')->getMetaComponent() === WidgetComponentEnum::PageContent->value)->toBe($prints);

    $hidden = Page::factory()->create()->setRelation('layout', new Layout(['containers' => ['a' => pageTextContainer(true, $body->key), 'b' => pageTextContainer(false, 'banner')]]));
    $shown = Page::factory()->create()->setRelation('layout', new Layout(['containers' => ['a' => pageTextContainer(true, 'article'), 'b' => pageTextContainer(false, $body->key)]]));

    expect(resolve(PublicPageTextRegistry::class)->areHidden([$hidden, $shown]))->toBe([true, ! $prints]);
})->with([
    'its own' => [['component' => WidgetComponentEnum::PageContent->value], [], true],
    'its type' => [[], ['component' => WidgetComponentEnum::PageContent->value], true],
    'the settings of its type' => [[], ['component' => null, 'meta' => ['component' => WidgetComponentEnum::PageContent->value]], true],
    'its own, over its type' => [['component' => WidgetComponentEnum::BannerImage->value], ['component' => WidgetComponentEnum::PageContent->value], false],
    'its type, over the settings of its type' => [[], ['component' => WidgetComponentEnum::BannerImage->value, 'meta' => ['component' => WidgetComponentEnum::PageContent->value]], false],
]);

it('takes the page content widget to show the text whatever component a theme gives it', function (): void {
    resolve(RenderableRegistry::class)->register(new RenderableDefinitionData(key: 'acme-theme::page-body', type: RenderableTypeEnum::LayoutWidget, blade: 'acme-theme::page-body'));
    Widget::factory()->create(['key' => 'page-content', 'component' => 'acme-theme::page-body']);
    Widget::factory()->create(['key' => 'banner']);
    $page = static fn (bool $hidden): Page => Page::factory()->create()->setRelation('layout', new Layout(['containers' => ['a' => pageTextContainer($hidden, 'page-content'), 'b' => pageTextContainer(false, 'banner')]]));

    expect(resolve(PublicPageTextRegistry::class)->areHidden([$page(true), $page(false)]))->toBe([true, false]);
});

it('hides the text of a page content widget whose component went with its theme', function (): void {
    Widget::factory()->create(['key' => 'page-content', 'component' => 'gone-theme::page-body']);
    $page = Page::factory()->create()->setRelation('layout', new Layout(['containers' => ['a' => pageTextContainer(false, 'page-content')]]));

    expect(resolve(PublicPageTextRegistry::class)->isHidden($page))->toBeTrue();
});

it('goes by "Show page content" only for a widget that prints the text for it', function (array $widget, array $type, bool $hidden): void {
    $blueprint = Blueprint::factory()->type(LayoutTypeEnum::Widget)->create($type);
    Widget::factory()->for($blueprint, 'blueprint')->create(['key' => 'list', ...$widget]);
    $page = Page::factory()->create()->setRelation('layout', new Layout(['containers' => ['a' => pageTextContainer(false, 'list', showsPageText: true)]]));

    expect(resolve(PublicPageTextRegistry::class)->isHidden($page))->toBe($hidden);
})->with([
    'a list of pages' => [['component' => WidgetComponentEnum::PageLatest->value], [], false],
    'a list of pages, by its type' => [['component' => null], ['component' => WidgetComponentEnum::PageLatest->value], false],
    'changed to an accordion' => [['component' => WidgetComponentEnum::AssetAccordion->value], ['component' => WidgetComponentEnum::PageLatest->value], true],
    'its type changed to an accordion' => [['component' => null], ['component' => WidgetComponentEnum::AssetAccordion->value], true],
    'a component of another package' => [['component' => 'acme::list'], [], false],
]);

it('hides the text of a section that is hidden on every screen', function (array $hiddenOn, bool $hidden): void {
    Widget::factory()->create(['key' => 'page-content', 'component' => WidgetComponentEnum::PageContent->value]);
    $page = Page::factory()->create()->setRelation('layout', new Layout(['containers' => ['a' => ['meta' => ['hidden_on' => $hiddenOn], 'widgets' => [['widget_key' => 'page-content']]]]]));

    expect(resolve(PublicPageTextRegistry::class)->isHidden($page))->toBe($hidden);
})->with([
    'every screen' => [['mobile', 'tablet', 'desktop'], true],
    'phones and tablets' => [['mobile', 'tablet'], false],
]);

it('hides the text when its widget prints nothing and another section does', function (array $text, bool $hidden): void {
    $this->travelTo('2031-06-01 12:00:00');
    Widget::factory()->create(['key' => 'page-content', 'component' => WidgetComponentEnum::PageContent->value, ...$text]);
    Widget::factory()->create(['key' => 'banner']);
    Widget::factory()->create(['key' => 'banner-off', 'status' => false]);
    $page = static fn (array $containers): Page => Page::factory()->create()->setRelation('layout', new Layout(['containers' => $containers]));

    expect(resolve(PublicPageTextRegistry::class)->areHidden([
        $page(['a' => pageTextContainer(false, 'page-content'), 'b' => pageTextContainer(false, 'banner')]),
        // Nothing else prints, so the page prints its text itself.
        $page(['a' => pageTextContainer(false, 'page-content')]),
        $page(['a' => pageTextContainer(false, 'page-content'), 'b' => pageTextContainer(false, 'banner-off')]),
        $page(['a' => pageTextContainer(false, 'page-content'), 'b' => pageTextContainer(false, 'banner', 'footer')]),
    ]))->toBe([$hidden, false, false, false]);
})->with([
    'shown' => [[], false],
    'switched off' => [['status' => false], true],
    'expired' => [['visible_until' => '2031-06-01 11:59:59'], true],
    'scheduled' => [['visible_from' => '2031-06-01 12:00:01'], true],
    'expires later' => [['visible_until' => '2031-06-01 12:00:01'], false],
    'deleted' => [['deleted_at' => '2031-06-01 11:00:00'], true],
]);

it('goes by the parts of a page chosen in the widget, or in the layout', function (array $inWidget, array $inLayout, bool $hidden): void {
    Widget::factory()->create(['key' => 'body', 'component' => WidgetComponentEnum::PageContent->value, 'meta' => $inWidget]);
    $page = Page::factory()->create()->setRelation('layout', new Layout(['containers' => ['a' => ['widgets' => [['widget_key' => 'body', 'meta' => $inLayout]]]]]));

    expect(resolve(PublicPageTextRegistry::class)->isHidden($page))->toBe($hidden);
})->with([
    'nothing chosen' => [[], [], false],
    'the title alone' => [['page_content' => ['title']], [], true],
    'the text, chosen in the layout' => [['page_content' => ['title']], ['page_content' => ['content']], false],
    'the title alone, chosen in the layout' => [['page_content' => ['title', 'content']], ['page_content' => ['title']], true],
]);

it('still knows what a deleted widget printed, unless a live one took its key', function (): void {
    Widget::factory()->create(['key' => 'banner']);
    Widget::factory()->create(['key' => 'gone', 'component' => WidgetComponentEnum::PageContent->value])->delete();
    Widget::factory()->create(['key' => 'reused', 'component' => WidgetComponentEnum::PageContent->value])->delete();
    Widget::factory()->create(['key' => 'reused', 'component' => WidgetComponentEnum::PageContent->value]);
    $page = static fn (string $key): Page => Page::factory()->create()->setRelation('layout', new Layout(['containers' => ['a' => pageTextContainer(false, $key), 'b' => pageTextContainer(false, 'banner')]]));

    expect(resolve(PublicPageTextRegistry::class)->areHidden([$page('gone'), $page('reused')]))->toBe([true, false]);
});

it('goes by the widget that holds a key now, not by a deleted one that showed the text', function (): void {
    Widget::factory()->create(['key' => 'reused', 'component' => WidgetComponentEnum::PageContent->value])->delete();
    Widget::factory()->create(['key' => 'reused', 'component' => WidgetComponentEnum::BannerImage->value]);
    Widget::factory()->create(['key' => 'article', 'component' => WidgetComponentEnum::PageContent->value]);
    $page = Page::factory()->create()->setRelation('layout', new Layout(['containers' => ['a' => pageTextContainer(true, 'article'), 'b' => pageTextContainer(false, 'reused')]]));

    expect(resolve(PublicPageTextRegistry::class)->isHidden($page))->toBeTrue();
});

it('reads the widgets once for a request, however many pages it is asked about', function (): void {
    $page = static fn (bool $hidden): Page => Page::factory()->create()->setRelation('layout', new Layout(['containers' => ['a' => pageTextContainer($hidden, 'page-content'), 'b' => pageTextContainer(false, 'banner')]]));
    Widget::factory()->create(['key' => 'page-content', 'component' => WidgetComponentEnum::PageContent->value]);
    Widget::factory()->create(['key' => 'banner']);
    $withoutSections = Page::factory()->create()->setRelation('layout', new Layout(['containers' => []]));
    $pages = [$page(true), $page(false), $page(true), $page(false)];
    $rule = resolve(LayoutHidesPublicPageText::class);
    resolve(RuntimeSchemaState::class)->hasTable('widgets');

    DB::enableQueryLog();
    expect($rule->hidesPublicPageText([$withoutSections, $withoutSections]))->toBe([false, false])
        ->and(DB::getQueryLog())->toBe([]);

    expect($rule->hidesPublicPageText([$pages[0]]))->toBe([true]);
    $queries = count(DB::getQueryLog());
    expect($rule->hidesPublicPageText($pages))->toBe([true, false, true, false])
        ->and($queries)->toBeLessThanOrEqual(3)
        ->and(DB::getQueryLog())->toHaveCount($queries);
});
