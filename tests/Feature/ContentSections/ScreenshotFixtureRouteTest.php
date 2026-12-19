<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// The selector and widget gallery screenshot states once lived in the package's shipped routes: registered in every
// testing application, and in any installed site that set their config flag.
it('ships no screenshot fixture route in an installed copy', function (string $name, string $path): void {
    expect(Route::has($name))->toBeFalse();

    $this->get($path)->assertNotFound();
})->with([
    'selector modal' => ['capell-content-sections.screenshot-fixtures.section-selector-modal', '/screenshot-fixtures/content-sections/section-selector-modal'],
    'widget gallery' => ['capell-content-sections.screenshot-fixtures.section-widget-gallery', '/screenshot-fixtures/content-sections/section-widget-gallery'],
]);

it('renders the screenshot states in the selected disposable capture application', function (string $path, string $expectedText): void {
    $original = ['CAPELL_SCREENSHOT_FIXTURE' => getenv('CAPELL_SCREENSHOT_FIXTURE'), 'CAPELL_SCREENSHOT_APP_PATH' => getenv('CAPELL_SCREENSHOT_APP_PATH')];
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());

    try {
        require dirname(__DIR__, 3) . '/workbench/routes/content-sections-screenshot-fixtures.php';

        $this->get($path)
            ->assertOk()
            ->assertSee($expectedText)
            ->assertDontSee('CapellFrontendAuthoring')
            ->assertDontSee('signed');
    } finally {
        foreach ($original as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }
})->with([
    'selector modal' => ['/screenshot-fixtures/content-sections/section-selector-modal', 'Choose a reusable section'],
    'widget gallery' => ['/screenshot-fixtures/content-sections/section-widget-gallery', 'Content Sections widget gallery'],
]);

it('keeps the screenshot states closed in a selected application that is not disposable', function (string $path): void {
    $application = sys_get_temp_dir() . '/capell-not-disposable-' . bin2hex(random_bytes(6));
    mkdir($application, 0700);
    $basePath = base_path();
    $original = ['CAPELL_SCREENSHOT_FIXTURE' => getenv('CAPELL_SCREENSHOT_FIXTURE'), 'CAPELL_SCREENSHOT_APP_PATH' => getenv('CAPELL_SCREENSHOT_APP_PATH')];
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . $application);

    try {
        require dirname(__DIR__, 3) . '/workbench/routes/content-sections-screenshot-fixtures.php';
        app()->setBasePath((string) realpath($application));

        $this->get($path)->assertNotFound();
    } finally {
        app()->setBasePath($basePath);
        rmdir($application);
        foreach ($original as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }
})->with([
    'selector modal' => ['/screenshot-fixtures/content-sections/section-selector-modal'],
    'widget gallery' => ['/screenshot-fixtures/content-sections/section-widget-gallery'],
]);
