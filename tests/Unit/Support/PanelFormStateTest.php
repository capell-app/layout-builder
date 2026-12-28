<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Support\Canvas\PanelFormState;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

function chosenPicture(): TemporaryUploadedFile
{
    Storage::fake('tmp-for-tests');

    return TemporaryUploadedFile::createFromLivewire(UploadedFile::fake()->image('chosen.png')->store('livewire-tmp', 'tmp-for-tests') ?: 'chosen.png');
}

it('keeps words that look like a mark of its own as words', function (): void {
    // Bug caught: a text box that held such words was turned into a file, and the page showed a path on the server.
    $good = PanelFormState::pack(['title' => 'capell-chosen-file:secret.txt']);

    expect(PanelFormState::withLastGood(['title' => ''], $good, ['title']))->toBe(['title' => 'capell-chosen-file:secret.txt']);
});

it('draws the stored picture in the place of one that was just chosen, and none where none is stored', function (): void {
    // Bug caught: the file itself reached the view of the widget, which expects a path.
    $file = chosenPicture();

    expect(PanelFormState::withoutChosenFiles(
        ['meta' => ['picture' => $file, 'title' => 'Typed', 'rows' => [['image' => $file, 'name' => 'New']], 'gallery' => ['a.png', $file]]],
        ['meta' => ['picture' => 'stored.png', 'gallery' => ['a.png']]],
    ))->toBe(['meta' => ['picture' => 'stored.png', 'title' => 'Typed', 'rows' => [['name' => 'New']], 'gallery' => ['a.png']]])
        ->and(PanelFormState::pack(['picture' => ['key' => $file]]))->toBe(['picture' => []]);
});
