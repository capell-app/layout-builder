<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class);

it("says so when a saved widget no longer shows the page's text", function (string $before, array $form, bool $says): void {
    $this->actingAsAdmin();
    $widget = Widget::factory()->create(['key' => 'our-text', 'component' => $before]);

    $page = livewire(EditWidget::class, ['record' => $widget->getRouteKey()])->fillForm($form)->call('save')->assertHasNoFormErrors();

    $title = __('capell-layout-builder::message.widget_page_text_gone_title');
    $says ? $page->assertNotified($title) : $page->assertNotNotified($title);
})->with([
    'another component' => [WidgetComponentEnum::PageContent->value, ['component' => WidgetComponentEnum::Default->value], true],
    'another key' => [WidgetComponentEnum::PageContent->value, ['key' => 'renamed-text'], true],
    'a new name' => [WidgetComponentEnum::PageContent->value, ['name' => 'Our words'], false],
    'a widget that never showed it' => [WidgetComponentEnum::Default->value, ['name' => 'Banner'], false],
]);
