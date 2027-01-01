<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Actions\MakeIndependentWidgetCopyAction;
use Capell\LayoutBuilder\Actions\ResolveReadyMadeLayoutAction;
use Capell\LayoutBuilder\Enums\ReadyMadeLayout;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;

it('says what a ready-made layout and an own widget were copied from, before they are saved', function (Closure $original, Closure $copy): void {
    // Outcome: Media Library lets somebody copy what is there with the files it names, although they chose none of them.
    $source = $original();
    $told = [];
    Event::listen('cloner::cloning: *', function (string $event, array $payload) use (&$told): void {
        [$new, $from] = $payload;
        assert($new instanceof Model && $from instanceof Model);
        $told[] = [$new->exists, $from->getKey()];
    });

    $made = $copy($source);

    expect($made->getKey())->not->toBe($source->getKey())
        ->and($told[0] ?? null)->toBe([false, $source->getKey()]);
})->with([
    'a ready-made layout' => [fn (): Layout => Layout::factory()->createOne(), fn (Layout $layout): Layout => ResolveReadyMadeLayoutAction::run(ReadyMadeLayout::cases()[0], $layout)],
    'an own widget' => [fn (): Widget => Widget::factory()->createOne(), fn (Widget $widget): Widget => MakeIndependentWidgetCopyAction::run($widget, new Collection)],
]);

it('lets a copy of a widget, and a copy of that copy, look as the first one does', function (): void {
    // Themes style a list of latest pages by its key, and a copy needs a key of its own.
    $widget = Widget::factory()->createOne(['key' => 'latest-pages']);

    $copy = MakeIndependentWidgetCopyAction::run($widget, new Collection);
    $again = MakeIndependentWidgetCopyAction::run($copy, new Collection);

    expect([$widget->designKey(), $copy->designKey(), $again->designKey()])->toBe(['latest-pages', 'latest-pages', 'latest-pages'])
        ->and(array_unique([$widget->key, $copy->key, $again->key]))->toHaveCount(3)
        ->and(strlen(new Widget(['key' => str_repeat('a', 128)])->keyForCopy()))->toBeLessThanOrEqual(128);
});
