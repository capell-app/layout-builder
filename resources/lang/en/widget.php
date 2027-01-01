<?php

declare(strict_types=1);

return [
    'delete_bulk_modal' => [
        'heading' => 'Delete these widgets?',
        'description' => 'Each selected widget is hidden from public pages. Layout references are kept and you can restore it from the deleted records filter.',
    ],
    'delete_modal' => [
        'heading' => 'Delete this widget?',
        'description' => 'This hides the widget from public pages. Layout references are kept, and you can restore it from the deleted records filter.',
    ],
    'delete_unused' => [
        'label' => 'Delete unused widgets',
        'heading' => 'Delete every unused widget?',
        'description' => '{1} Deletes the one widget no layout uses. It is hidden from public pages and can be restored from the deleted records filter.|[2,*] Deletes the :count widgets no layout uses. They are hidden from public pages and can be restored from the deleted records filter.',
        'deleted' => '{0} No unused widgets were deleted.|{1} Deleted 1 unused widget.|[2,*] Deleted :count unused widgets.',
    ],
    'force_delete_bulk_modal' => [
        'heading' => 'Permanently delete these widgets?',
        'description' => 'Each selected widget, its uploaded media and the items pages placed in it are permanently removed. Layout references may be left without a widget. This cannot be undone.',
    ],
    'force_delete_modal' => [
        'heading' => 'Permanently delete this widget?',
        'description' => 'This permanently removes the widget and its uploaded media. Layout references may be left without a widget. This cannot be undone.',
        'page_items' => '{1} One page placed items in this widget. They go too.|[2,*] :count pages placed items in this widget. They go too.',
    ],
];
