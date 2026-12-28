{{-- What waits, and the one button. Somebody who may not arrange the layout has no canvas, and gets these all the same. --}}
@php
    $saving = $this->pageSaving;
    $barButtons = $this->barButtons($hasCanvas ?? true);
@endphp

@if ($saving?->line !== null)
    <template x-teleport='[data-layout-builder-surface="bar-waiting"]'>
        <p class="layout-builder-fullscreen-note layout-builder-bar-waiting">
            <span
                data-layout-builder-surface="bar-draft"
                @if ($saving->line->hint !== null) title="{{ $saving->line->hint }}" @endif
            >
                {{ $saving->line->text }}
                @if ($saving->line->draftBy !== null)
                    · {{ $saving->line->draftBy }}
                @endif
            </span>

            {{-- With a date the line has Change and Cancel. Without one, what waits can be compared and thrown away. --}}
            @if ($this->cancelPageDatesAction->isVisible())
                <button
                    type="button"
                    data-layout-builder-action="change-page-dates"
                    wire:click="mountAction('schedulePage')"
                >
                    {{ __('capell-admin::page_saving.change') }}
                </button>
                {{ $this->cancelPageDatesAction }}
            @else
                @if ($saving->line->liveUrl !== null)
                    <a
                        href="{{ $saving->line->liveUrl }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        data-layout-builder-action="see-live-page"
                        >{{ __('capell-admin::page_saving.see_live') }}</a
                    >
                @endif

                @if ($this->discardPageDraftAction->isVisible())
                    {{ $this->discardPageDraftAction }}
                @endif
            @endif
        </p>
    </template>
@endif

@if ($barButtons !== [])
    <template x-teleport='[data-layout-builder-surface="bar-save"]'>
        {{--
            How this person saves this page: Core decides (pageSaving), and the page form shows the same. Each way takes
            what is typed in the panel along, so none of them has to know whether something changed.
        --}}
        <div
            class="layout-builder-bar-primary"
            data-layout-builder-surface="fullscreen-publish"
            x-on:click.capture="showSavePress($event)"
            x-bind:inert="inspectorUploading"
        >
            @foreach ($barButtons as $barButton)
                {{ $barButton }}
            @endforeach
        </div>
    </template>
@endif
