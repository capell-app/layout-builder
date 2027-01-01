<?php

declare(strict_types=1);

return [
    'delete_bulk_modal' => [
        'heading' => 'Diese Widgets löschen?',
        'description' => 'Für jeden ausgewählten Datensatz: Das Widget wird aus der öffentlichen Darstellung ausgeblendet. Layout-Verweise bleiben erhalten, und das Widget kann über den Filter für gelöschte Datensätze wiederhergestellt werden.',
    ],
    'delete_modal' => [
        'heading' => 'Dieses Widget löschen?',
        'description' => 'Das Widget wird aus der öffentlichen Darstellung ausgeblendet. Layout-Verweise bleiben erhalten, und das Widget kann über den Filter für gelöschte Datensätze wiederhergestellt werden.',
    ],
    'delete_unused' => [
        'label' => 'Nicht verwendete Widgets löschen',
        'heading' => 'Alle nicht verwendeten Widgets löschen?',
        'description' => '{1} Dadurch wird das eine Widget gelöscht, das kein Layout verwendet. Es wird aus der öffentlichen Darstellung ausgeblendet und kann über den Filter für gelöschte Datensätze wiederhergestellt werden.|[2,*] Dadurch werden die :count Widgets gelöscht, die kein Layout verwendet. Sie werden aus der öffentlichen Darstellung ausgeblendet und können über den Filter für gelöschte Datensätze wiederhergestellt werden.',
        'deleted' => '{0} Es wurden keine nicht verwendeten Widgets gelöscht.|{1} 1 nicht verwendetes Widget gelöscht.|[2,*] :count nicht verwendete Widgets gelöscht.',
    ],
    'force_delete_bulk_modal' => [
        'heading' => 'Diese Widgets endgültig löschen?',
        'description' => 'Für jeden ausgewählten Datensatz: Dadurch werden das Widget, die zugehörigen hochgeladenen Medien und die Inhalte, die Seiten in das Widget gelegt haben, endgültig entfernt. Layout-Verweise können ohne Widget zurückbleiben. Dies kann nicht rückgängig gemacht werden.',
    ],
    'force_delete_modal' => [
        'heading' => 'Dieses Widget endgültig löschen?',
        'description' => 'Dadurch werden das Widget und die zugehörigen hochgeladenen Medien endgültig entfernt. Layout-Verweise können ohne Widget zurückbleiben. Dies kann nicht rückgängig gemacht werden.',
        'page_items' => '{1} Eine Seite hat Inhalte in dieses Widget gelegt. Sie werden mit entfernt.|[2,*] :count Seiten haben Inhalte in dieses Widget gelegt. Sie werden mit entfernt.',
    ],
];
