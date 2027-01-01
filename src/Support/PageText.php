<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Admin\Filament\Components\Forms\FormattedHeading;
use Capell\Admin\Filament\Components\Forms\Page\ContentEditor;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Content\PageHeading;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftHeadline;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\EditorDraft\KeptText;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

/**
 * The page's own text, edited in the visual editor where the page shows it: the title, the introduction, the text and the
 * description, with the fields the page form has for them. A page edit follows the rules of a page save: the person may
 * update the page, their changes do not go to review, and nobody else holds the page.
 */
final readonly class PageText
{
    public function __construct(private LayoutBuilder $builder) {}

    public function page(): ?Page
    {
        $page = $this->builder->page;

        // The builder in the page form stands beside these very fields. A second set would write over what is typed there.
        return $this->builder->fullScreen && ! $this->builder->inPageForm && $page instanceof Page && $page->exists ? $page : null;
    }

    /** Why this person cannot change the text here, or null when they can. */
    public function refusal(): ?string
    {
        $page = $this->page();
        $actor = Filament::auth()->user();

        if (! $page instanceof Page || $actor === null || ! Gate::forUser($actor)->allows('update', $page)) {
            return (string) __('capell-layout-builder::message.page_text_not_yours');
        }

        if (LayoutReviewGuard::pageRequiresReview($actor, $page)) {
            return (string) (PageReviewGuard::canStage($page)
                ? __('capell-layout-builder::message.page_text_needs_copy')
                : __('capell-layout-builder::message.page_text_needs_publish_right'));
        }

        return $this->builder->pageIsHeldBySomeoneElse ? (string) __('capell-layout-builder::message.theme_page_locked') : null;
    }

    /** @throws AuthorizationException */
    public function authorise(): Page
    {
        $page = $this->page();
        $refusal = $this->refusal();

        throw_if($refusal !== null || ! $page instanceof Page, AuthorizationException::class, $refusal ?? '');

        return $page;
    }

    public function form(Schema $schema): Schema
    {
        $page = $this->page();

        if (! $page instanceof Page) {
            return $schema->components([]);
        }

        $mayChange = $this->refusal() === null;
        $heading = new FormattedHeading('title', 'meta.' . PageHeading::TITLE_KEY, static fn (): bool => $mayChange);

        return $schema
            ->operation('editOption')
            ->record($page)
            ->components([
                TranslationsRepeater::make('translations')
                    ->hiddenLabel()
                    ->schema([
                        TextInput::make('title')
                            ->label(__('capell-admin::form.page_title'))
                            ->afterLabel($heading->afterLabel())
                            ->belowContent($heading->belowContent())
                            ->live(onBlur: true, condition: static fn (Get $get): bool => $heading->isFormatted($get))
                            ->required()
                            ->maxLength(255),
                        $heading->field(),
                        Textarea::make('meta.summary')
                            ->label(__('capell-admin::form.summary'))
                            ->autosize()
                            ->rows(2)
                            ->maxLength(160),
                        ContentEditor::make(structure: $page->content_structure)
                            ->visible(PageEditingMode::forPage($page)->showsBody()),
                        Textarea::make('meta.description')
                            ->label(__('capell-admin::form.meta_description.label'))
                            ->helperText(__('capell-layout-builder::form.page_description_help'))
                            ->autosize()
                            ->rows(2)
                            ->maxLength(320),
                    ])
                    ->addable(false)
                    ->deletable(false)
                    ->cloneable(false),
            ]);
    }

    /**
     * Words that wait in the page form's part of the draft, by the state path of this form. Without them the form would
     * show the older ones, and saving would write those over what somebody typed on the page itself.
     *
     * @return array<string, mixed>
     */
    public function waiting(): array
    {
        $page = $this->page();
        $draft = $page instanceof Page ? PageDraft::of($page) : null;
        $form = $draft?->part(PageFormDraftPart::KEY);
        $changes = EditorDraftWorld::headlineIn($draft?->part(EditorDraftPart::KEY));
        $waiting = [];

        foreach ($page instanceof Page && $form !== null ? $page->translations()->get() : [] as $translation) {
            foreach (EditorDraftHeadline::TEXT as $path) {
                $place = sprintf('translations.record-%d.%s', $translation->id, $path);
                $shown = data_get($translation, $path);
                $change = $changes[$translation->id][$path] ?? null;
                $typed = data_get($form, $place);

                // The form keeps every field, also those nobody typed in. They hold the live text, which is older than what
                // was saved here.
                if (Arr::has($form ?? [], $place) && ! KeptText::isSame($typed, $shown) && ! KeptText::isSame($typed, $change === null ? $shown : $change['was'])) {
                    $waiting[$place] = $typed;
                }
            }
        }

        return $waiting;
    }

    /** Whether a field was changed here and then again in the page form. The window opens on the newer one. */
    public function isNewerInThePageForm(): bool
    {
        $page = $this->page();
        $changes = EditorDraftWorld::headlineIn($page instanceof Page ? PageDraft::of($page)?->part(EditorDraftPart::KEY) : null);

        return array_any(array_keys($this->waiting()), static fn (string $place): bool => array_any(
            array_keys($changes),
            static fn (int $id): bool => array_any(array_keys($changes[$id]), static fn (string $path): bool => $place === sprintf('translations.record-%d.%s', $id, $path)),
        ));
    }

    /**
     * What the text was when the form was opened, so that a save can tell somebody changed it since.
     *
     * @return array<int, string>
     */
    public function version(): array
    {
        $version = [];

        $waiting = $this->waiting();

        foreach ($this->page()?->translations()->get() ?? [] as $translation) {
            if ($translation instanceof Translation) {
                $version[$translation->id] = hash('xxh128', serialize([
                    array_map(static fn (string $path): mixed => data_get($translation, $path), EditorDraftHeadline::TEXT),
                    array_filter($waiting, static fn (string $path): bool => str_starts_with($path, sprintf('translations.record-%d.', $translation->id)), ARRAY_FILTER_USE_KEY),
                ]));
            }
        }

        return $version;
    }

    /** The form has written the text. This records the page's own save, as the page form does. */
    public function saved(Page $page): void
    {
        PageSavedAction::run($page->fresh() ?? $page);
    }
}
