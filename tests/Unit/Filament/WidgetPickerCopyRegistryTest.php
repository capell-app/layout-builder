<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Actions\ResolveWidgetPickerPreviewAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;

/** @param  array<string, mixed>  $admin */
function copyRegistryWidget(string $name, array $admin = []): Widget
{
    $widget = new Widget(['key' => 'sample', 'name' => $name, 'component' => 'sample.timeline', 'status' => true, 'admin' => $admin]);
    $widget->setRelation('image', null);
    $widget->setRelation('blueprint', null);

    return $widget;
}

it("shows a package's plain name and description for a widget it created from a component", function (): void {
    resolve(WidgetPickerCopyRegistry::class)->register('sample.timeline', 'Timeline', 'Adds a dated list of what happened.', fn (string $stored): bool => str_starts_with($stored, 'Sample '));

    $card = ResolveWidgetPickerPreviewAction::run(copyRegistryWidget('Sample Timeline (homepage)'));

    expect($card->name)->toBe('Timeline (Homepage)')
        ->and($card->description)->toBe('Adds a dated list of what happened.');
});

it("puts an editor's own notes before the package description and leaves other widgets alone", function (): void {
    resolve(WidgetPickerCopyRegistry::class)->register('sample.timeline', 'Timeline', 'Adds a dated list of what happened.', fn (string $stored): bool => str_starts_with($stored, 'Sample '));

    $mine = ResolveWidgetPickerPreviewAction::run(copyRegistryWidget('Our history', ['notes' => 'Company milestones.']));
    $other = new Widget(['key' => 'other', 'name' => 'Other', 'component' => 'sample.other', 'status' => true]);
    $other->setRelation('image', null);
    $other->setRelation('blueprint', null);

    expect($mine->description)->toBe('Company milestones.')
        ->and(ResolveWidgetPickerPreviewAction::run($other)->name)->toBe('Other');
});

it('keeps a name an editor chose and only replaces a name the package generated', function (): void {
    resolve(WidgetPickerCopyRegistry::class)->register('sample.timeline', 'Timeline', 'Adds a dated list.', fn (string $stored): bool => str_starts_with($stored, 'Sample '));

    expect(ResolveWidgetPickerPreviewAction::run(copyRegistryWidget('Spring timeline'))->name)->toBe('Spring timeline')
        ->and(ResolveWidgetPickerPreviewAction::run(copyRegistryWidget('Sample Timeline (homepage)'))->name)->toBe('Timeline (Homepage)');
});

it('keeps every stored name when the package gives no way to spot its generated names', function (): void {
    resolve(WidgetPickerCopyRegistry::class)->register('sample.timeline', 'Timeline', 'Adds a dated list.');

    expect(ResolveWidgetPickerPreviewAction::run(copyRegistryWidget('Sample Timeline (homepage)'))->name)->toBe('Sample Timeline (homepage)');
});

it('reads closure copy when asked, not when registered', function (): void {
    $word = 'first';
    $registry = new WidgetPickerCopyRegistry;
    $registry->register('sample.timeline', function () use (&$word): string {
        return $word;
    }, function () use (&$word): string {
        return $word . ' text';
    });
    $word = 'second';

    expect($registry->forComponent('sample.timeline'))->toBe(['name' => 'second', 'description' => 'second text', 'icon' => null, 'words' => '', 'source' => null]);
});

it('takes the icon and the words a package gives, and finds something sensible when it gives none', function (): void {
    $registry = resolve(WidgetPickerCopyRegistry::class);
    $bare = ResolveWidgetPickerPreviewAction::run(copyRegistryWidget('Our history'));

    $registry->register('sample.timeline', 'Timeline', 'Adds a dated list.', icon: 'heroicon-o-clock', words: 'years history');
    $described = ResolveWidgetPickerPreviewAction::run(copyRegistryWidget('Our milestones'));

    expect($bare->icon)->toBe('heroicon-o-squares-2x2')
        ->and($bare->words)->toBe('Our history sample')
        ->and($described->icon)->toBe('heroicon-o-clock')
        ->and($described->words)->toBe('years history Our milestones sample');
});

it('shows and searches nothing where a package has no line, and keeps the stored name', function (): void {
    // Bug caught: the key of the missing line was shown, and "widget" found every such widget.
    resolve(WidgetPickerCopyRegistry::class)->registerLines('sample.timeline', static fn (string $field): mixed => trans('capell-sample::widget_picker.timeline.' . $field), 'heroicon-o-clock', static fn (string $stored): bool => true);

    $card = ResolveWidgetPickerPreviewAction::run(copyRegistryWidget('Sample Timeline (homepage)'));

    expect($card->name)->toBe('Sample Timeline (homepage)')
        ->and($card->description)->not->toContain('::')
        ->and($card->words)->not->toContain('::');
});
