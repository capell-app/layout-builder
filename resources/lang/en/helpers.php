<?php

declare(strict_types=1);

return [
    'AbstractCatalogBuilderBlock' => [
        'first_open' => 'Open the first item when visitors first view this block.',
        'alignment' => 'Choose how the block content is aligned.',
        'heading_level' => 'Choose the heading level that fits where this block sits in the page outline. Use Heading 1 only once per page.',
        'button_label' => 'Text shown on the button. Leave empty to use Read more. The button only appears when a URL is set.',
        'highlighted' => 'Give this item stronger visual emphasis in the block.',
        'values' => 'Separate cell values with | in the same order as the comparison columns.',
        'prefix' => 'Show this text immediately before the counter value.',
        'suffix' => 'Show this text immediately after the counter value.',
        'style' => 'Choose the appearance of the divider.',
        'columns' => 'Choose the number of columns used on wider screens.',
        'period' => 'Show this text after the price, following a slash, such as month or site.',
        'features' => 'Enter one feature per line to display a list for this plan.',
        'cells' => 'Separate cell values with | in the same order as the table headings.',
        'price' => 'Enter the price as it should appear, including any currency symbol.',
        'action_url' => 'Enter the destination for this plan button.',
        'date' => 'Enter the date text as it should appear beside the milestone.',
        'gallery_layout' => 'Even grid crops images to the same shape. Masonry keeps each image at its own height.',
        'hero_layout' => 'Side by side and full-image layouts need an image; without one the hero shows centred.',
        'media_position' => 'Choose which side the image sits on wide screens. On phones the text always comes first.',
        'newsletter_button_label' => 'Shown on the link when the Newsletter package is not installed. Leave empty to use Subscribe.',
        'newsletter_url' => 'Where the link goes if the Newsletter package is not installed. Once installed, the sign-up form replaces it.',
        'newsletter_note' => 'A short line under the form, such as how often you send email.',
    ],
    'BuilderBlockMediaFields' => [
        'image' => 'Choose an image uploaded to this block.',
    ],
];
