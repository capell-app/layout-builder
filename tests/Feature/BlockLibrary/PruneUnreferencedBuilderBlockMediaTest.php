<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\Editor\ContentBuilder;
use Capell\BlockLibrary\Actions\PruneUnreferencedBuilderBlockMediaAction;
use Capell\BlockLibrary\Actions\ResolveBuilderBlockMediaAction;
use Capell\BlockLibrary\Actions\SeparateClonedBuilderBlockMediaAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\Tests\Support\SchemaStateHarness;
use Filament\Schemas\Schema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

const PRUNE_KEEP_KEY = '11111111-1111-4111-8111-111111111111';
const PRUNE_DROP_KEY = '22222222-2222-4222-8222-222222222222';

/** @return list<string> */
function builderBlockCollections(Translation $translation): array
{
    $names = [];
    $owner = $translation->mediaOwner();
    foreach (Media::query()->where('model_type', $owner->getMorphClass())->where('model_id', $owner->getKey())->get() as $media) {
        $names[] = $media->collection_name;
    }

    sort($names);

    return $names;
}

/** @param  list<array<string, mixed>>  $content */
function translationWithBuilderMedia(array $content, string ...$keys): Translation
{
    $translation = Translation::factory()->translatable(Page::factory()->create())->create(['content' => $content]);
    foreach ($keys as $key) {
        $translation->mediaOwner()->addMedia(UploadedFile::fake()->image($key . '.png', 20, 20))->toMediaCollection('builder-block-' . $key);
    }

    return $translation->refresh();
}

it('removes the media of a logos block that is no longer in the saved content and keeps referenced media', function (): void {
    $translation = translationWithBuilderMedia([
        ['type' => 'logos', 'data' => ['media_key' => PRUNE_KEEP_KEY]],
        ['type' => 'content', 'data' => ['content' => '<p>Hello</p>']],
    ], PRUNE_KEEP_KEY, PRUNE_DROP_KEY);

    expect(PruneUnreferencedBuilderBlockMediaAction::run($translation))->toBe(1)
        ->and(builderBlockCollections($translation))->toBe(['builder-block-' . PRUNE_KEEP_KEY]);
});

it('treats team blocks as references and removes everything once the builder blocks are gone', function (): void {
    $translation = translationWithBuilderMedia([['type' => 'team', 'data' => ['media_key' => PRUNE_KEEP_KEY]]], PRUNE_KEEP_KEY);
    expect(PruneUnreferencedBuilderBlockMediaAction::run($translation))->toBe(0);

    $translation->update(['content' => [['type' => 'content', 'data' => ['content' => '']]]]);
    expect(PruneUnreferencedBuilderBlockMediaAction::run($translation))->toBe(1)
        ->and(builderBlockCollections($translation))->toBe([]);
});

it('keeps the file of a picture that only a draft took out, because visitors still see it', function (): void {
    // Bug caught: saving a draft in the visual editor deleted the file, and undoing the transaction brought back only the row.
    $translation = translationWithBuilderMedia([['type' => 'logos', 'data' => ['media_key' => PRUNE_DROP_KEY]]], PRUNE_DROP_KEY);
    $picture = $translation->mediaOwner()->getMedia('builder-block-' . PRUNE_DROP_KEY)->sole();
    assert($picture instanceof Media);
    $page = Page::query()->findOrFail($translation->translatable_id);
    $world = resolve(EditorDraftWorld::class);

    $world->enter($page, (int) $page->layout_id, null);
    $translation->update(['content' => [['type' => 'content', 'data' => ['content' => '']]]]);
    expect(PruneUnreferencedBuilderBlockMediaAction::run($translation, ['builder-block-' . PRUNE_DROP_KEY]))->toBe(1)
        ->and(builderBlockCollections($translation))->toBe([]);
    $world->abandon();

    expect(builderBlockCollections($translation))->toBe(['builder-block-' . PRUNE_DROP_KEY])
        ->and(Storage::disk($picture->disk)->exists($picture->getPathRelativeToRoot()))->toBeTrue();
});

it('deletes the file of a picture when the save that took it out is certain, and not when it is undone', function (): void {
    // Bug caught: a publish that was refused half-way put the row back, and visitors saw a broken picture.
    $translation = translationWithBuilderMedia([['type' => 'logos', 'data' => ['media_key' => PRUNE_DROP_KEY]]], PRUNE_DROP_KEY);
    $picture = $translation->mediaOwner()->getMedia('builder-block-' . PRUNE_DROP_KEY)->sole();
    assert($picture instanceof Media);
    $save = static function () use ($translation): void {
        Translation::query()->findOrFail($translation->id)->update(['content' => [['type' => 'content', 'data' => ['content' => '']]]]);
        PruneUnreferencedBuilderBlockMediaAction::run(Translation::query()->findOrFail($translation->id), ['builder-block-' . PRUNE_DROP_KEY]);
    };

    DB::beginTransaction();
    $save();
    expect(builderBlockCollections($translation))->toBe([]);
    DB::rollBack();
    expect(builderBlockCollections($translation))->toBe(['builder-block-' . PRUNE_DROP_KEY])
        ->and(Storage::disk($picture->disk)->exists($picture->getPathRelativeToRoot()))->toBeTrue();

    DB::transaction($save);
    expect(Media::withTrashed()->find($picture->id))->toBeNull()
        ->and(Storage::disk($picture->disk)->exists($picture->getPathRelativeToRoot()))->toBeFalse();
});

it('keeps a picture that the draft of a page still shows', function (): void {
    // Bug caught: a colleague took the block off the live page, and the draft that had it went live without the picture.
    $blocks = [['type' => 'logos', 'data' => ['media_key' => PRUNE_DROP_KEY]]];
    $translation = translationWithBuilderMedia($blocks, PRUNE_DROP_KEY);
    $page = Page::query()->findOrFail($translation->translatable_id);
    $draft = PageDraft::query()->create([
        'site_id' => $page->site_id,
        'record_type' => $page->getMorphClass(),
        'record_id' => $page->id,
        'revision' => (string) Str::uuid(),
        'parts' => ['form' => ['content' => $blocks]],
        'saved_at' => now(),
    ]);
    $translation->update(['content' => [['type' => 'content', 'data' => ['content' => '']]]]);

    expect(PruneUnreferencedBuilderBlockMediaAction::run($translation, ['builder-block-' . PRUNE_DROP_KEY]))->toBe(0)
        ->and(builderBlockCollections($translation))->toBe(['builder-block-' . PRUNE_DROP_KEY]);

    $draft->delete();

    expect(PruneUnreferencedBuilderBlockMediaAction::run($translation, ['builder-block-' . PRUNE_DROP_KEY]))->toBe(1);
});

it('never touches other collections or another owner\'s media', function (): void {
    $translation = translationWithBuilderMedia([['type' => 'content', 'data' => ['content' => '']]], PRUNE_DROP_KEY);
    $translation->mediaOwner()->addMedia(UploadedFile::fake()->image('hero.png', 20, 20))->toMediaCollection('image');
    $other = translationWithBuilderMedia([['type' => 'logos', 'data' => ['media_key' => PRUNE_KEEP_KEY]]], PRUNE_DROP_KEY);

    PruneUnreferencedBuilderBlockMediaAction::run($translation);

    expect(builderBlockCollections($translation))->toBe(['image'])
        ->and(builderBlockCollections($other))->toBe(['builder-block-' . PRUNE_DROP_KEY]);
});

it('keeps media when the saved content is not a block list', function (): void {
    $translation = translationWithBuilderMedia([['type' => 'logos', 'data' => ['media_key' => PRUNE_KEEP_KEY]]], PRUNE_KEEP_KEY);
    $translation->forceFill(['content' => '<p>html</p>'])->saveQuietly();

    expect(PruneUnreferencedBuilderBlockMediaAction::run($translation))->toBe(0)
        ->and(builderBlockCollections($translation))->toHaveCount(1);
});

it('bases its decision on persisted content, not on unsaved attribute changes', function (): void {
    $translation = translationWithBuilderMedia([['type' => 'logos', 'data' => ['media_key' => PRUNE_KEEP_KEY]]], PRUNE_KEEP_KEY);
    $translation->content = [['type' => 'content', 'data' => ['content' => '']]];

    expect(PruneUnreferencedBuilderBlockMediaAction::run($translation))->toBe(0)
        ->and(builderBlockCollections($translation))->toHaveCount(1);
});

it('prunes what a page editor save dropped when it saves its relationships, not while the form state changes', function (): void {
    $translation = translationWithBuilderMedia([['type' => 'logos', 'data' => ['media_key' => PRUNE_DROP_KEY]]], PRUNE_DROP_KEY);
    $schema = Schema::make(new SchemaStateHarness)->model($translation)->components([ContentBuilder::make('content')]);

    $translation->update(['content' => [['type' => 'content', 'data' => ['content' => '']]]]);

    expect(builderBlockCollections($translation))->toHaveCount(1);

    $schema->saveRelationships();

    expect(builderBlockCollections($translation))->toBe([]);
});

it('keeps media no saved content has referenced when a page editor saves, such as another editor\'s unsaved clone', function (): void {
    $translation = translationWithBuilderMedia([['type' => 'logos', 'data' => ['media_key' => PRUNE_KEEP_KEY]]], PRUNE_KEEP_KEY, PRUNE_DROP_KEY);
    $schema = Schema::make(new SchemaStateHarness)->model($translation)->components([ContentBuilder::make('content')]);

    $translation->update(['content' => [['type' => 'logos', 'data' => ['media_key' => PRUNE_KEEP_KEY, 'title' => 'Edited']]]]);
    $schema->saveRelationships();

    expect(builderBlockCollections($translation))->toBe(['builder-block-' . PRUNE_KEEP_KEY, 'builder-block-' . PRUNE_DROP_KEY]);
});

it('shares block media across a page\'s languages and keeps it while any translation still uses it', function (): void {
    $english = translationWithBuilderMedia([['type' => 'logos', 'data' => ['media_key' => PRUNE_KEEP_KEY]]], PRUNE_KEEP_KEY);
    $page = $english->mediaOwner();
    $french = Translation::factory()->translatable($page)->language(Language::factory()->french()->create())->create([
        'content' => [['type' => 'logos', 'data' => ['media_key' => PRUNE_KEEP_KEY]]],
    ]);
    $media = $page->getMedia('builder-block-' . PRUNE_KEEP_KEY)->sole();
    throw_unless($media instanceof Media, RuntimeException::class, 'Expected Capell media.');
    $media->translations()->create(['language_id' => $english->language_id, 'meta' => ['alt' => 'Partner logo']]);
    $media->translations()->create(['language_id' => $french->language_id, 'meta' => ['alt' => 'Logo du partenaire']]);

    $englishImages = ResolveBuilderBlockMediaAction::run($english, PRUNE_KEEP_KEY);
    $frenchImages = ResolveBuilderBlockMediaAction::run($french->refresh(), PRUNE_KEEP_KEY);

    expect(array_keys($frenchImages))->toBe([$media->uuid])->and(array_keys($englishImages))->toBe([$media->uuid])
        ->and($englishImages[$media->uuid]['alt'])->toBe('Partner logo')
        ->and($frenchImages[$media->uuid]['alt'])->toBe('Logo du partenaire');

    $english->update(['content' => [['type' => 'content', 'data' => ['content' => '']]]]);
    expect(PruneUnreferencedBuilderBlockMediaAction::run($english->refresh()))->toBe(0)
        ->and(builderBlockCollections($english))->toBe(['builder-block-' . PRUNE_KEEP_KEY]);

    $french->update(['content' => [['type' => 'content', 'data' => ['content' => '']]]]);
    expect(PruneUnreferencedBuilderBlockMediaAction::run($french->refresh()))->toBe(1)
        ->and(builderBlockCollections($english))->toBe([]);
});

it('keeps a saved image block\'s media, then removes it with the block', function (string $type): void {
    $translation = translationWithBuilderMedia([['type' => $type, 'data' => ['media_key' => PRUNE_KEEP_KEY]]], PRUNE_KEEP_KEY, PRUNE_DROP_KEY);

    expect(PruneUnreferencedBuilderBlockMediaAction::run($translation))->toBe(1)
        ->and(builderBlockCollections($translation))->toBe(['builder-block-' . PRUNE_KEEP_KEY]);
})->with(['hero', 'gallery', 'media_split']);

it('gives a duplicated image block its own copy of the media', function (string $type): void {
    $translation = translationWithBuilderMedia([], PRUNE_KEEP_KEY);
    $original = $translation->mediaOwner()->getMedia('builder-block-' . PRUNE_KEEP_KEY)->sole();
    throw_unless($original instanceof Media, RuntimeException::class, 'Expected Capell media.');
    $block = ['type' => $type, 'data' => ['media_key' => PRUNE_KEEP_KEY, 'image' => $original->uuid]];
    $component = ContentBuilder::make('content');
    $component->container(Schema::make(new SchemaStateHarness)->model($translation));
    $component->rawState(['first' => $block, 'copy' => $block]);

    SeparateClonedBuilderBlockMediaAction::run($component);

    $state = $component->getRawState();
    expect(data_get($state, 'copy.data.media_key'))->not->toBe(PRUNE_KEEP_KEY)
        ->and(data_get($state, 'copy.data.image'))->not->toBe($original->uuid)
        ->and(builderBlockCollections($translation))->toHaveCount(2);
})->with(['hero', 'gallery', 'media_split']);
