<?php

declare(strict_types=1);

use Capell\ContentSections\Http\Controllers\PublicSectionFragmentController;
use Capell\ContentSections\Support\SectionFragmentThrottle;
use Illuminate\Support\Facades\Route;

Route::get('/_capell/content-sections/fragments/{reference}', PublicSectionFragmentController::class)
    ->where('reference', '.*')
    ->middleware('throttle:' . SectionFragmentThrottle::PURPOSE)
    ->name('capell-content-sections.fragments.show');
