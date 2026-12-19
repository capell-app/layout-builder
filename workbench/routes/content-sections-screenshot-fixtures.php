<?php

declare(strict_types=1);

use Capell\ContentSections\Support\SectionFragmentThrottle;
use Capell\ScreenshotFixtures\FixtureState;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

// Screenshot-only states of the section selector and the widget gallery. They live in the package workbench, which
// only the screenshot workbench loads, so an installed copy never registers them.
Route::prefix('screenshot-fixtures/content-sections')
    ->middleware('throttle:' . SectionFragmentThrottle::PURPOSE)
    ->name('capell-content-sections.screenshot-fixtures.')
    ->group(function (): void {
        Route::get('/section-selector-modal', static function (): View {
            // FixtureState is the capture checkout's own class; an installed copy of the package has none, so it stays closed.
            abort_unless(class_exists(FixtureState::class) && FixtureState::isSelectedRecordStateApplication(), 404);

            return view('capell-content-sections::screenshots.section-selector-modal');
        })
            ->name('section-selector-modal');

        Route::get('/section-widget-gallery', static function (): View {
            // FixtureState is the capture checkout's own class; an installed copy of the package has none, so it stays closed.
            abort_unless(class_exists(FixtureState::class) && FixtureState::isSelectedRecordStateApplication(), 404);

            return view('capell-content-sections::screenshots.section-widget-gallery');
        })
            ->name('section-widget-gallery');
    });
