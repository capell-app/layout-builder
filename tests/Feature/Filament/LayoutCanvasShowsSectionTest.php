<?php

declare(strict_types=1);

use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasDraftStore;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Capell\Tests\Support\SectionInAssetsWidget;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class, TestingFrontend::class);

it('shows the section an Assets widget holds on the editor canvas', function (bool $domainIsOn): void {
    // Bug caught: the canvas answered 500, because nothing told the theme how to draw a section.
    $this->actingAsAdmin();
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations([$language], siteDomainData: ['domain' => 'localhost', 'path' => null])
        ->create(['theme_id' => Theme::factory()->create()->getKey()]);
    $layout = resolve(LayoutCreator::class)->create(LayoutEnum::Default);
    SectionInAssetsWidget::place($layout, $language, 'Opening hours');
    SiteDomain::query()->whereBelongsTo($site)->update(['default' => true, 'status' => $domainIsOn]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations([$language], data: ['title' => 'First page'], slug: 'first')->create();

    $drafts = resolve(LayoutCanvasDraftStore::class);
    $token = $drafts->newToken();
    $drafts->put($token, auth()->id() ?? 0, $page->id, $layout->id, $layout->refresh()->containers ?? [], []);

    get(route('capell-layout-builder.canvas', ['token' => $token]))->assertOk()->assertSeeText('Opening hours');
})->with(['a domain that is on' => [true], 'a domain that is switched off' => [false]]);
