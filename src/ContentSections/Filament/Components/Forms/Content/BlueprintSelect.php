<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Components\Forms\Content;

use Capell\Admin\Filament\Components\Forms\BlueprintSelect as BaseBlueprintSelect;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Admin\Support\Filament\RecoverableSchemaComponents;
use Capell\ContentSections\Enums\LayoutTypeEnum;
use Capell\ContentSections\Filament\Resources\Sections\Schemas\SectionForm;
use Capell\ContentSections\Models\Section;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Support\TableName;
use Closure;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Override;

class BlueprintSelect extends BaseBlueprintSelect
{
    #[Override]
    protected function setUp(?string $label = null): void
    {
        parent::setUp($label);

        $this->subject(LayoutTypeEnum::Section->value);

        $this->helperText(fn (self $component): ?string => $component->getOtherKindsNotice() ?? $component->getFieldsLaterNotice());

        $this->afterStateUpdated(function (self $component, mixed $state, mixed $old): void {
            $component->followChosenType($old);
        });
    }

    #[Override]
    public function withRelation(): static
    {
        return $this->relationship(
            name: 'blueprint',
            titleAttribute: 'name',
            modifyQueryUsing: fn (Builder $query): Builder => $query->select(TableName::resolve('blueprints') . '.*')
                ->when(
                    $this->getBlueprint(),
                    fn (Builder $query, string $type): Builder => $query->where('type', $type),
                )
                ->when(
                    $this->getTypeIdsOfAnotherKind(),
                    fn (Builder $query, array $ids): Builder => $query->whereKeyNot($ids),
                )
                ->when(
                    $this->modifySelectOptionsQueryUsing instanceof Closure,
                    fn (Builder $query): mixed => $this->evaluate($this->modifySelectOptionsQueryUsing, [
                        'query' => $query,
                        'record' => $this->getRecord(),
                    ]),
                )
                ->enabled()
                ->ordered(),
        )
            ->preload()
            ->savesBelongsToRelation();
    }

    /**
     * A section that exists keeps the kind of text it has: switching between one text and content blocks
     * can lose some of it, so types of the other kind are not offered.
     *
     * @return list<int|string>
     */
    private function getTypeIdsOfAnotherKind(): array
    {
        $record = $this->getRecord();

        if (! $record instanceof Section || ! $record->exists) {
            return [];
        }

        $types = Blueprint::query()->where('type', $this->getBlueprint())->get();
        $current = $types->firstWhere('id', $record->getAttribute('blueprint_id'));
        $structure = $current->content_structure ?? ContentStructure::Html;

        return array_values($types
            ->filter(fn (Blueprint $type): bool => ($type->content_structure ?? ContentStructure::Html) !== $structure)
            ->modelKeys());
    }

    private function getOtherKindsNotice(): ?string
    {
        $ids = $this->getTypeIdsOfAnotherKind();

        if ($ids === []) {
            return null;
        }

        $othersUseBlocks = Blueprint::query()->whereKey($ids)->get()
            ->contains(fn (Blueprint $type): bool => $type->content_structure === ContentStructure::Blocks);

        return (string) ($othersUseBlocks
            ? __('capell-layout-builder::sections.form.type_blocks_not_offered')
            : __('capell-layout-builder::sections.form.type_text_not_offered'));
    }

    /** A section added to a widget sits inside the widget's own window, which keeps the fields it opened with. */
    private function sitsInAnotherForm(): bool
    {
        return $this->getRootContainer()->getStatePath() !== Str::beforeLast((string) $this->getStatePath(), '.');
    }

    private function getFieldsLaterNotice(): ?string
    {
        if ($this->getRecord() instanceof Section || ! $this->sitsInAnotherForm()) {
            return null;
        }

        return (string) __('capell-layout-builder::sections.form.type_fields_after_create');
    }

    /**
     * A new section's form takes the fields of the chosen type straight away, and the words already typed
     * move to that type's editor. The New section window is otherwise drawn for the type it opened with, and
     * only swaps to the chosen type while saving, which drops fields nobody saw.
     */
    private function followChosenType(mixed $old): void
    {
        $form = $this->getRootContainer();

        if ($this->getRecord() instanceof Section || $this->sitsInAnotherForm()) {
            return;
        }

        $typePath = (string) $this->getStatePath();

        $livewire = $this->getLivewire();
        $path = Str::beforeLast($typePath, '.') . '.translations';
        $rows = data_get($livewire, $path);
        $rows = is_array($rows) ? $rows : [];

        // Looking for the languages builds their editors, and the block editor cannot be built over one text.
        data_set($livewire, $path, array_map(
            fn (mixed $row): mixed => is_array($row) ? [...$row, 'content' => null] : $row,
            $rows,
        ));

        SectionForm::configure($form);
        $this->fitStateToNewFields($form);
        $this->fillDefaultsOfNewFields($form);

        foreach (RecoverableSchemaComponents::in($form) as $component) {
            if (! $component instanceof TranslationsRepeater || $component->getStatePath() !== $path) {
                continue;
            }

            $component->rawState($rows);

            if (! $this->wouldDropBlockPictures($rows) && $component->hydrateRestoredContent()) {
                return;
            }

            data_set($livewire, $typePath, $old);
            data_set($livewire, $path, $rows);
            SectionForm::configure($form);

            Notification::make('section-type-keeps-blocks')
                ->warning()
                ->title(__('capell-layout-builder::sections.message.type_kept_for_blocks'))
                ->send();

            return;
        }

        data_set($livewire, $path, $rows);
    }

    /**
     * A picture chosen inside a content block has no place in a single text, even when the block has no words
     * whose loss would otherwise stop the change.
     *
     * @param  array<array-key, mixed>  $rows
     */
    private function wouldDropBlockPictures(array $rows): bool
    {
        $type = Blueprint::query()->find($this->getState());

        return ($type->content_structure ?? ContentStructure::Html) !== ContentStructure::Blocks
            && collect(Arr::dot($rows))->contains(fn (mixed $value): bool => $value instanceof TemporaryUploadedFile);
    }

    /**
     * Two types can use one name for different things: `columns` is a number for one and a list for another.
     * The value that does not fit is put aside, so choosing the first type again brings it back. The picture
     * is kept with the section or with its settings, depending on the type, so it follows.
     */
    private function fitStateToNewFields(Schema $form): void
    {
        $livewire = $this->getLivewire();
        $formPath = Str::beforeLast((string) $this->getStatePath(), '.');
        $pictures = [$formPath . '.image', $formPath . '.meta.image'];

        foreach (RecoverableSchemaComponents::in($form) as $component) {
            $path = (string) $component->getStatePath();

            if ($component instanceof BaseFileUpload && in_array($path, $pictures, true) && blank($component->getRawState())) {
                $other = $path === $pictures[0] ? $pictures[1] : $pictures[0];
                $component->rawState(data_get($livewire, $other, []));
                data_set($livewire, $other, []);
            }

            if (! str_contains($path, '.meta.')) {
                continue;
            }

            if (! $component instanceof Repeater && ! $component instanceof Select) {
                continue;
            }

            $state = data_get($livewire, $path);

            if ($state === null || is_array($state) === $component instanceof Repeater) {
                continue;
            }

            $aside = $path . '_of_another_type';
            $previous = data_get($livewire, $aside);
            // What was put aside is only brought back to a field it fits.
            $component->rawState(is_array($previous) === $component instanceof Repeater ? $previous : null);
            data_set($livewire, $aside, $state);
        }
    }

    /** The chosen type's own settings start where they would on a form opened for that type. */
    private function fillDefaultsOfNewFields(Schema $form): void
    {
        foreach (RecoverableSchemaComponents::in($form) as $component) {
            if ($component instanceof Field
                && ! $component instanceof Repeater
                && str_contains((string) $component->getStatePath(), '.meta.')
                && $component->hasDefaultState()
                && $component->getRawState() === null
            ) {
                $component->rawState($component->getDefaultState());
            }
        }
    }
}
