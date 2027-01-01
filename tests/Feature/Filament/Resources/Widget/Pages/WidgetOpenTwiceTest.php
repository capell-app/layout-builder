<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\NotificationMailbox;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('widget');

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    $this->anna = test()->createUserWithRole('super_admin', ['name' => 'Anna Colleague']);
    $this->me = test()->createUserWithRole('super_admin', ['name' => 'Me']);
    test()->actingAs($this->me);
});

function openWidget(Widget $widget): Testable
{
    return Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()]);
}

/** @param  array<string, mixed>  $words */
function saveWidget(User $person, Testable $form, array $words): Testable
{
    $before = auth()->user();
    throw_unless($before instanceof User, LogicException::class);
    test()->actingAs($person);

    foreach ($words as $field => $value) {
        $form->set('data.' . $field, $value);
    }

    $form->call('save')->assertHasNoErrors();
    test()->actingAs($before);

    return $form;
}

it('keeps what somebody else saved in the widget, and saves what this person changed', function (): void {
    $widget = Widget::factory()->create(['name' => 'Before', 'meta' => ['max_width' => null]]);
    [$mine, $theirs] = [openWidget($widget), openWidget($widget)];

    saveWidget($this->anna, $theirs, ['meta.max_width' => 'lg']);
    saveWidget($this->me, $mine, ['name' => 'Mine']);

    expect($widget->fresh())->name->toBe('Mine')->meta->toMatchArray(['max_width' => 'lg']);
});

it('asks before it replaces what somebody else wrote in the same field of the widget', function (): void {
    $widget = Widget::factory()->create(['name' => 'Before']);
    [$mine, $theirs] = [openWidget($widget), openWidget($widget)];
    saveWidget($this->anna, $theirs, ['name' => 'Theirs']);
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();
    $mailbox->pull();

    saveWidget($this->me, $mine, ['name' => 'Mine'])->assertSet('data.name', 'Mine');

    expect($widget->fresh()->name)->toBe('Theirs');
    $mailbox->flush();
    expect(json_encode($mailbox->pull()))->toContain('Anna Colleague');

    $mine->dispatch('capell-save-mine-anyway', form: $mine->id());

    expect($widget->fresh()->name)->toBe('Mine');
});

it('keeps an item somebody else put in the widget', function (): void {
    $blueprint = Blueprint::factory()->create(['type' => 'widget', 'admin' => ['configurator' => 'Assets', 'asset_types' => ['page']]]);
    $widget = Widget::factory()->create(['name' => 'Before', 'blueprint_id' => $blueprint->getKey()]);
    $first = WidgetAsset::factory()->widget($widget)->asset(Page::factory()->create())->create();
    $mine = openWidget($widget);
    $second = WidgetAsset::factory()->widget($widget)->asset(Page::factory()->create())->create();
    $first->delete();

    saveWidget($this->me, $mine, ['name' => 'Mine']);

    expect($widget->fresh()->name)->toBe('Mine')
        ->and($widget->widgetAssets()->pluck('id')->all())->toBe([$second->getKey()]);
});
