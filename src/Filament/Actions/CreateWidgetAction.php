<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Actions;

use Capell\Admin\Actions\BuildDefaultTranslationsAction;
use Capell\Admin\Filament\Actions\CreateAction;
use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Enums\LayoutTypeEnum;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Override;

class CreateWidgetAction extends CreateAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->slideOver()
            ->modalWidth(Width::ScreenLarge);
    }

    #[Override]
    protected function mutateFormData(array $data): array
    {
        $data['blueprint_id'] = Blueprint::query()->where('type', LayoutTypeEnum::Widget)->default()->value('id');

        $data['status'] = true;

        if (! isset($data['translations'])) {
            $data['translations'] = BuildDefaultTranslationsAction::run($data['site_id'] ?? null);
        }

        return $data;
    }

    /** The form asks for no key, and the table needs one: it is made from the name. */
    #[Override]
    protected function mutateRecordBeforeSave(Model $record, array $data): array
    {
        if (blank($record->getAttribute('key'))) {
            $name = $record->getAttribute('name');

            $record->setAttribute('key', $this->uniqueKeyFor(is_string($name) ? $name : ''));
        }

        return parent::mutateRecordBeforeSave($record, $data);
    }

    private function uniqueKeyFor(string $name): string
    {
        // Cut short so a number still fits.
        $base = mb_substr(Str::slug($name), 0, 120);
        $base = $base === '' ? 'widget' : $base;
        $key = $base;
        $suffix = 2;

        while (Widget::query()->withoutGlobalScopes()->where('key', $key)->exists()) {
            $key = $base . '-' . $suffix++;
        }

        return $key;
    }
}
