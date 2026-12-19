<?php

declare(strict_types=1);

use Capell\Hero\Filament\Components\Forms\HeroBackgroundSchema;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\ViewErrorBag;
use Livewire\Component;

it('stacks every hero background and media field full width so none is squeezed into a narrow column', function (string $context): void {
    $host = new class extends Component implements HasSchemas
    {
        use InteractsWithSchemas;

        /** @var array<string, mixed> */
        public array $data = [];
    };
    $schema = Schema::make($host)->statePath('data')->components(HeroBackgroundSchema::{$context}());
    $schema->fill();
    view()->share('errors', new ViewErrorBag);

    $html = $schema->toHtml();

    expect($html)->toContain(__('capell-layout-builder::hero.form.hero_background.label'))
        ->and($html)->toContain(__('capell-layout-builder::hero.form.hero_media.uploads_label'))
        ->and($html)->not->toMatch('/repeat\\([2-9],/');
})->with(['theme', 'widget', 'asset']);
