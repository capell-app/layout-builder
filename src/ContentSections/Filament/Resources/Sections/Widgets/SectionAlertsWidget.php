<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Resources\Sections\Widgets;

use Capell\Admin\Data\MessageData;
use Capell\Admin\Enums\AlertTypeEnum;
use Capell\Admin\Filament\Concerns\HasBlankPlaceholder;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionReview;
use Capell\Core\Enums\PublishStatusEnum;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;

#[On('refresh-alerts')]
class SectionAlertsWidget extends Widget implements HasActions, HasForms
{
    use HasBlankPlaceholder;
    use InteractsWithActions;
    use InteractsWithForms;

    public ?Section $record = null;

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = 'full';

    protected string $view = 'capell-admin::components.widgets.alerts';

    public function mount(): void
    {
        $this->loadRecord();
    }

    public function hydrate(): void
    {
        $this->loadRecord();
    }

    /**
     * @return Collection<string, MessageData>
     */
    #[Computed]
    public function alerts(): Collection
    {
        $alerts = collect();
        $record = $this->record;

        if (! $record instanceof Section) {
            return $alerts;
        }

        if ($record->trashed()) {
            $alerts->put('trashed', new MessageData(
                message: __(
                    'capell-admin::message.resource_deleted',
                    ['name' => __('capell-layout-builder::sections.generic.content')],
                ),
                type: AlertTypeEnum::Warning,
                icon: 'heroicon-m-exclamation-triangle',
            ));
        }

        if (SectionReview::isNeeded(auth()->user(), $record)) {
            $alerts->put('needs-publish-right', new MessageData(
                message: SectionReview::reason(),
                type: AlertTypeEnum::Warning,
                icon: 'heroicon-o-lock-closed',
            ));
        }

        switch ($record->publish_status) {
            case PublishStatusEnum::pending:
                $alerts->put('pending', new MessageData(
                    message: __('capell-admin::message.resource_pending', [
                        'date' => $record->visible_from?->diffForHumans(),
                        'name' => __('capell-layout-builder::sections.generic.content'),
                    ]),
                    type: AlertTypeEnum::Warning,
                    icon: 'heroicon-o-clock',
                ));
                break;
            case PublishStatusEnum::expired:
                $alerts->put('expired', new MessageData(
                    message: __('capell-admin::message.resource_expired', [
                        'date' => $record->visible_until?->diffForHumans(),
                        'name' => __('capell-layout-builder::sections.generic.content'),
                    ]),
                    type: AlertTypeEnum::Warning,
                    icon: 'heroicon-o-clock',
                ));
                break;
        }

        return $alerts;
    }

    protected function loadRecord(): void
    {
        if (! $this->record instanceof Section) {
            return;
        }

        $this->record->loadMissing([
            'site' => fn (Relation $query) => $query->withTrashed(),
        ]);
    }
}
