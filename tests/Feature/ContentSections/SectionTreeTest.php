<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Support\PageTree\PageTreeLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** @return list<int> */
function sectionsLeft(): array
{
    return array_values(Section::query()->orderBy('id')->get()->map(static fn (Section $section): int => $section->id)->all());
}

/** Puts a section in the tree place of another one, as two changes at the same moment could. */
function placeSection(Section $section, int $left, int $right): void
{
    DB::table('sections')->where('id', $section->id)->update(['_lft' => $left, '_rgt' => $right]);
}

it('deletes only the sections beneath one, whatever the tree numbers say', function (bool $forGood): void {
    // Bug caught: a deleted section took every section with it that the tree had placed inside its numbers.
    $parent = Section::factory()->createOne();
    $child = Section::factory()->parent($parent)->createOne();
    $grandchild = Section::factory()->parent($child)->createOne();
    $stranger = Section::factory()->createOne();
    placeSection($parent, 1, 20);
    placeSection($stranger, 2, 3);
    placeSection($child, 30, 31);
    placeSection($grandchild, 40, 41);

    $fresh = $parent->fresh();
    $forGood ? $fresh?->forceDelete() : $fresh?->delete();

    expect(sectionsLeft())->toBe([$stranger->id])
        ->and(Section::withTrashed()->count())->toBe($forGood ? 1 : 4)
        // Its place was not given away with the room of the deleted one.
        ->and($stranger->fresh()?->only(['_lft', '_rgt']))->toBe(['_lft' => 2, '_rgt' => 3]);
})->with(['to the trash' => false, 'for good' => true]);

it('brings back only the sections that went with it', function (): void {
    // Bug caught: restoring one section also restored others that somebody had deleted, when the tree placed them inside it.
    $parent = Section::factory()->createOne();
    $child = Section::factory()->parent($parent)->createOne();
    $before = Section::factory()->parent($parent)->createOne();
    $stranger = Section::factory()->createOne();

    $this->travelTo(now()->subHour(), fn () => $before->delete());
    $parent->fresh()?->delete();
    $stranger->fresh()?->delete();
    placeSection($parent, 1, 20);
    placeSection($stranger, 2, 3);

    Section::withTrashed()->whereKey($parent->id)->firstOrFail()->restore();

    expect(sectionsLeft())->toBe([$parent->id, $child->id]);
});

it('brings back a section that was deleted a moment before its parent', function (): void {
    // Bug caught: the sections beneath are deleted first, and one deleted in the second before stayed in the trash.
    $this->freezeSecond();
    $parent = Section::factory()->createOne();
    $child = Section::factory()->parent($parent)->createOne();
    Event::listen('eloquent.deleted: ' . Section::class, function (Section $section) use ($child): void {
        if ($section->is($child)) {
            $this->travel(2)->seconds();
        }
    });

    $parent->fresh()?->delete();
    Section::withTrashed()->whereKey($parent->id)->firstOrFail()->restore();

    expect(sectionsLeft())->toBe([$parent->id, $child->id]);
});

it('closes the room of a section that is deleted for good', function (): void {
    [$first, $second, $third] = Section::factory()->count(3)->create()->all();

    $second->fresh()?->forceDelete();

    expect($first->fresh()?->only(['_lft', '_rgt']))->toBe(['_lft' => 1, '_rgt' => 2])
        ->and($third->fresh()?->only(['_lft', '_rgt']))->toBe(['_lft' => 3, '_rgt' => 4]);
});

it('takes its turn to change the tree, and only then', function (): void {
    // Bug caught: two people who changed sections at once read the same numbers and put two sections in one place.
    $held = [];
    foreach (['saving', 'deleting'] as $event) {
        Section::$event(static function (Section $section) use (&$held): void {
            $held[] = PageTreeLock::isHeld($section->getConnection());
        });
    }

    $parent = Section::factory()->createOne();
    $section = Section::factory()->createOne();
    $section->update(['name' => 'Renamed']);
    $section->update(['parent_id' => (string) $parent->id]);
    $place = $section->fresh()?->only(['_lft', '_rgt']);
    Section::factory()->parent($parent)->createOne();
    // A form sends the parent back as it was, as text.
    $section->fresh()?->update(['parent_id' => (string) $parent->id, 'name' => 'Same parent']);
    $moved = $section->fresh();
    $moved?->delete();

    expect($held)->toBe([true, true, false, true, true, false, true])
        ->and($moved?->only(['_lft', '_rgt']))->toBe($place)
        ->and($moved?->parent_id)->toBe($parent->id)
        ->and(PageTreeLock::isHeld($section->getConnection()))->toBeFalse();
});

it('refuses to put a section beneath its own child', function (): void {
    $parent = Section::factory()->createOne();
    $child = Section::factory()->parent($parent)->createOne();
    placeSection($child, 90, 91);

    expect(fn () => $parent->fresh()?->update(['parent_id' => $child->id]))->toThrow(LogicException::class)
        ->and($parent->fresh()?->parent_id)->toBeNull();
});
