<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Support\EditorDraft\KeptText;
use Filament\Forms\Components\RichEditor\RichContentRenderer;

it('knows the same text in both ways it is kept, and sees more than its words', function (): void {
    $document = static fn (string $html): array => RichContentRenderer::make($html)->toArray();

    expect(KeptText::isSame('<p>Come <strong>in</strong></p>', $document('<p>Come <strong>in</strong></p>')))->toBeTrue()
        ->and(KeptText::isSame(null, $document('')))->toBeTrue()
        ->and(KeptText::isSame('<p>Come in</p>', $document('<p>Come <strong>in</strong></p>')))->toBeFalse()
        ->and(KeptText::isSame('<p>Come in</p>', $document('<p><a href="https://example.com">Come in</a></p>')))->toBeFalse();
});

it('compares blocks by what is in them, not by the names the form gives them', function (): void {
    $block = ['type' => 'hero', 'data' => ['title' => 'One', 'first_open' => null]];

    expect(KeptText::isSame([$block], ['0b0e6f1c-0000-4000-8000-000000000001' => ['data' => ['title' => 'One'], 'type' => 'hero']]))->toBeTrue()
        ->and(KeptText::isSame([$block], [['type' => 'hero', 'data' => ['title' => 'Two']]]))->toBeFalse();
});
