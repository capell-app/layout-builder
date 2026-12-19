<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Frontend\Actions\RegenerateSiteErrorPagesAction;

it('does not render error pages when tests save pages and sites', function (): void {
    RegenerateSiteErrorPagesAction::shouldNotRun();

    $language = Language::factory()->default()->create();
    $site = Site::factory()->language($language)->default()->withTranslations($language)->create();
    $page = Page::factory()->for($site)->create();

    $page->update(['name' => ['en' => 'Renamed']]);

    expect($page->refresh()->site_id)->toBe($site->id);
});
