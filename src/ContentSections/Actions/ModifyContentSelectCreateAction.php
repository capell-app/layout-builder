<?php

declare(strict_types=1);

namespace Capell\ContentSections\Actions;

use Capell\ContentSections\Enums\LayoutTypeEnum;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static Select run(Select $select)
 */
class ModifyContentSelectCreateAction
{
    use AsFake;
    use AsObject;

    public function handle(Select $select): Select
    {
        return $select
            ->createOptionAction(
                fn (Action $action): Action => $action
                    ->modal()
                    ->modalHeading(__('capell-layout-builder::sections.form.blueprint'))
                    ->fillForm(function (): array {
                        $site = Site::getDefault();
                        $translations = $site instanceof Site ? $site->translations : collect();

                        /** @var class-string<Blueprint> $model */
                        $model = Blueprint::class;

                        return [
                            'blueprint_id' => $model::query()
                                ->where('type', LayoutTypeEnum::Section)
                                ->default()
                                ->value('id'),
                            'translations' => $translations->mapWithKeys(fn (Translation $translation): array => [
                                (string) Str::uuid() => [
                                    'language_id' => $translation->language_id,
                                ],
                            ])
                                ->all(),
                        ];
                    })
                    ->modalWidth(Width::ScreenLarge)
                    ->slideOver()
                    ->visible(fn (?int $state, Section $record): bool => filled($state))
                    ->successNotificationTitle(
                        function (Action $action): string {
                            $heading = $action->getModalHeading();

                            return __(
                                'capell-admin::notification.created_successfully',
                                ['name' => $heading instanceof Htmlable ? $heading->toHtml() : $heading],
                            );
                        },
                    )
                    ->after(function (Action $action): void {
                        $action->success();
                    }),
            );
    }
}
