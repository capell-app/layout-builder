<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Frontend\Actions\ResolvePublicPageSummaryAction;
use Capell\Hero\Data\HeroAssetSlideData;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\ListWidgets;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Loader\LayoutLoader;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $language = Language::factory()->createOne();
    Site::factory()->language($language)->withTranslations($language)->createOne();
    Widget::factory()->create(['key' => 'article-body', 'component' => WidgetComponentEnum::PageContent->value]);
});

/** @param  array<string, mixed>  $attributes */
function listedTextPage(bool $hidden, string $title, array $attributes = [], ?string $typed = null): Page
{
    $layout = Layout::factory()->site(Site::query()->sole())->create(['containers' => [
        'body' => ['meta' => ['hidden' => $hidden], 'widgets' => [['widget_key' => 'article-body', 'occurrence' => 1]]],
        'aside' => ['widgets' => [['widget_key' => 'banner', 'occurrence' => 1]]],
    ]]);

    return Page::factory()->site(Site::query()->sole())->layout($layout)->published()
        ->withTranslations(Language::query()->sole(), [
            'title' => $title,
            'content' => '<p>Text of ' . $title . '</p>',
            'meta' => array_filter(['summary' => $typed]),
        ])
        ->create($attributes);
}

/** A slide for the picked page, as the layout loader prepares it for a visitor. */
function listedTextHeroAsset(Page $picked): WidgetAsset
{
    $hero = Widget::factory()->create(['key' => 'top-hero', 'component' => WidgetComponentEnum::Hero->value]);
    WidgetAsset::factory()->widget($hero)->asset($picked)->occurrence(1)->create();
    $layout = Layout::factory()->site(Site::query()->sole())->create([
        'containers' => ['main' => ['widgets' => [['widget_key' => 'top-hero', 'occurrence' => 1]]]],
    ]);
    $page = Page::factory()->site(Site::query()->sole())->layout($layout)->withTranslations(Language::query()->sole())->create();

    $asset = resolve(LayoutLoader::class)
        ->getLayoutWidget($layout, 'top-hero', Language::query()->sole(), $page, 'main', 1)
        ?->assets->sole();
    assert($asset instanceof WidgetAsset);

    return $asset;
}

it('settles whether a picked page and its related pages are hidden while the layout loads', function (): void {
    $related = listedTextPage(true, 'Related');
    $asset = listedTextHeroAsset(listedTextPage(true, 'Picked', ['meta' => ['related' => [$related->id]]]))->asset;
    assert($asset instanceof Page);
    $relatedPages = $asset->getRelation('related');
    assert($relatedPages instanceof Collection);
    $relatedPage = $relatedPages->sole();
    assert($relatedPage instanceof Page);
    $registry = resolve(PublicPageTextRegistry::class);
    DB::flushQueryLog();
    DB::enableQueryLog();

    expect($registry->areHidden([$asset, $relatedPage]))->toBe([true, true])
        ->and(DB::getQueryLog())->toBe([]);
});

it('gives the card of a picked page a summary from its text only while the text is shown, without a query', function (bool $hidden): void {
    $asset = listedTextHeroAsset(listedTextPage($hidden, 'Picked'))->asset;
    DB::flushQueryLog();
    DB::enableQueryLog();

    expect(ResolvePublicPageSummaryAction::run($asset))->toBe($hidden ? null : 'Text of Picked')
        ->and(DB::getQueryLog())->toBe([]);
})->with(['hidden' => true, 'shown' => false]);

it('leaves hidden page text out of a hero slide and its related items', function (bool $hidden): void {
    $related = listedTextPage($hidden, 'Related');
    $typed = listedTextPage($hidden, 'Typed', typed: 'Somebody typed this');
    $asset = listedTextHeroAsset(listedTextPage($hidden, 'Picked', ['meta' => ['related' => [$related->id, $typed->id]]]));
    DB::flushQueryLog();
    DB::enableQueryLog();

    $slide = HeroAssetSlideData::fromWidgetAsset($asset, new Widget, 'dark');
    $summaries = $slide->related->pluck('summary', 'title');

    expect(DB::getQueryLog())->toBe([])
        ->and($slide->title)->toBe('Picked')
        ->and($slide->content)->toBe($hidden ? null : '<p>Text of Picked</p>')
        ->and((string) $slide->contentHtml?->toHtml())->when(
            $hidden,
            static fn ($html) => $html->toBe(''),
        )->unless($hidden, static fn ($html) => $html->toContain('Text of Picked'))
        ->and($summaries['Typed'])->toBe('Somebody typed this')
        ->and($summaries['Related'])->toBe($hidden ? null : 'Text of Related');
})->with(['hidden' => true, 'shown' => false]);

it('leaves the text out of a hero slide once its widget is renamed or permanently deleted in the admin', function (Closure $change): void {
    Widget::factory()->create(['key' => 'banner']);
    $asset = static fn (Page $page): ?string => HeroAssetSlideData::fromWidgetAsset(listedTextHeroAsset($page), new Widget, 'dark')->content;
    $page = listedTextPage(false, 'Picked');
    expect($asset($page))->toBe('<p>Text of Picked</p>');

    test()->actingAsAdmin();
    $change(Widget::query()->where('key', 'article-body')->sole());
    app()->forgetScopedInstances();
    Widget::query()->where('key', 'top-hero')->sole()->forceDelete();

    expect($asset($page))->toBeNull();
})->with([
    'renamed' => [static function (Widget $widget): void {
        livewire(EditWidget::class, ['record' => $widget->getRouteKey()])->fillForm(['key' => 'renamed-text'])->call('save')->assertHasNoFormErrors();
        expect($widget->refresh()->key)->toBe('renamed-text');
    }],
    'permanently deleted' => [static function (Widget $widget): void {
        livewire(EditWidget::class, ['record' => $widget->getRouteKey()])->callAction('delete');
        livewire(ListWidgets::class)->filterTable('trashed', false)->callTableBulkAction('forceDelete', [$widget->fresh()]);
        expect(Widget::query()->withTrashed()->whereKey($widget->id)->exists())->toBeFalse();
    }],
]);
