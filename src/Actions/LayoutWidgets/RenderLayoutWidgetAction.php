<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\LayoutWidgets;

use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Facades\Frontend;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Enums\WidgetSourceEnum;
use Capell\LayoutBuilder\Filament\Resources\Widgets\WidgetResource;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasRenderScope;
use Capell\LayoutBuilder\Support\Canvas\PageBeingEdited;
use Capell\LayoutBuilder\Support\ContentBlocks\ContentBlockFaults;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentAccess;
use Capell\LayoutBuilder\Support\Widgets\EmptyWidgetRules;
use Capell\LayoutBuilder\Support\Words\WordsByLanguage;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Draws one widget of a layout, so that a widget that fails does not take its page down.
 *
 * @method static string run(Widget $widget, Factory $views, array<string, mixed> $data)
 */
final class RenderLayoutWidgetAction
{
    use AsFake;
    use AsObject;

    private const string HINT = '<!--capell-empty-widget-hint-->';

    public function __construct(
        private readonly ContentBlockFaults $faults,
        private readonly EmptyWidgetRules $rules,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(Widget $widget, Factory $views, array $data): string
    {
        $headingAbove = Frontend::getFrontendData('hero_shows_page_heading');

        $shown = WordsByLanguage::show(WithoutFillerTextAction::run($widget), Frontend::language()?->code);
        $untranslated = UntranslatedSectionsAction::run($shown);

        if ($untranslated !== []) {
            $shown = UntranslatedSectionsAction::leaveOut($shown);
        }

        $data = [...$data, 'widget' => $shown];

        $isEdited = PageBeingEdited::isDrawn();
        $notTranslated = $isEdited ? $this->notTranslated($untranslated) : '';

        // The place for the hint stands inside the widget, so that a click on it selects the widget.
        if ($isEdited) {
            $data['emptyWidgetHint'] = self::HINT;
        }

        $failed = false;
        $draw = function (array $data) use ($views, $widget, $headingAbove, &$failed): string {
            return $this->faults->shield(
                static fn (): string => $views->make('capell-layout-builder::components.layout.widget', $data)->render(),
                function (Throwable $fault) use ($widget, $headingAbove, &$failed): string {
                    throw_if($this->faults->areLoud(), $fault);

                    $failed = true;
                    // The heading that this widget said is left out with it, so Page content shows it again.
                    Frontend::setFrontendData('hero_shows_page_heading', $headingAbove);

                    return $this->faults->leaveOut($widget->key, $fault, $widget->name);
                },
            );
        };
        $html = $draw($data);

        // A widget that printed nothing itself was withheld or left out. Its section stays as it was: only
        // an exactly empty answer says that nobody has filled the widget in.
        if (trim($html) === '') {
            return "\n";
        }

        // Judged outside the guard round the widget's own view, which may not read the database.
        // The words of the page are never a leftover of the installation: a page may well be called "Blog" or "Gallery".
        $isOfThePage = $shown->getMetaComponent() === WidgetComponentEnum::PageContent->value;

        if ($failed || $isOfThePage || $this->rules->isAlwaysShown((string) $shown->getComponent()) || ! WidgetShowsNothingAction::run($html)) {
            return str_replace(self::HINT, $notTranslated, $html);
        }

        Frontend::setFrontendData('hero_shows_page_heading', $headingAbove);

        if (! $isEdited) {
            return '';
        }

        // The heading it was installed with is no heading of the page, so the editor shows the hint alone.
        $withoutWords = $draw([...$data, 'widget' => (clone $shown)->setRelation('translation', null)]);
        Frontend::setFrontendData('hero_shows_page_heading', $headingAbove);

        return str_replace(self::HINT, $notTranslated === '' ? $this->hint($widget, $views, $data) : $notTranslated, str_contains($withoutWords, self::HINT) ? $withoutWords : $html);
    }

    /** @param  list<Section>  $sections */
    private function notTranslated(array $sections): string
    {
        $language = Frontend::language();

        return $language instanceof Language
            ? implode('', array_map(static fn (Section $section): string => SectionNotTranslatedHintAction::run($section, $language), $sections))
            : '';
    }

    /** @param array<string, mixed> $data */
    private function hint(Widget $widget, Factory $views, array $data): string
    {
        $component = WidgetComponentEnum::tryFrom((string) $widget->getMetaComponent());
        $source = $component?->source() ?? WidgetSourceEnum::Written;
        $mayChange = $widget->exists && Gate::allows('update', $widget);
        $isOnCanvas = resolve(LayoutCanvasRenderScope::class)->isActive();
        $mayType = $mayChange || ($isOnCanvas && $this->mayTypeIn($widget, $data['layout'] ?? null));

        // Says what this person can do. Somebody who may not do it is told who can.
        $message = match (true) {
            $source === WidgetSourceEnum::Automatic => 'empty_widget_nothing_to_list',
            $source === WidgetSourceEnum::Chosen => $mayChange ? 'empty_widget_add_items' : 'empty_widget_ask_items',
            $isOnCanvas && ! $mayType => 'empty_widget_ask_words',
            $component === WidgetComponentEnum::Hero && $mayChange => 'empty_widget_hint_hero',
            default => 'empty_widget_hint',
        };

        return $views->make('capell-layout-builder::components.layout-widgets.empty-hint', [
            'name' => $widget->name,
            'fill' => $source === WidgetSourceEnum::Chosen ? 'items' : 'words',
            'message' => __('capell-layout-builder::message.' . $message),
            // On the canvas a click on the hint opens the panel at the first field, so the link has no address of its own.
            'isLink' => match ($source) {
                WidgetSourceEnum::Automatic => false,
                WidgetSourceEnum::Chosen => $mayChange,
                default => $mayType,
            },
            'url' => $isOnCanvas ? null : $this->editUrl($widget),
        ])->render();
    }

    /** An editor may change the words of a widget, and not the widget, where the page keeps a draft. */
    private function mayTypeIn(Widget $widget, mixed $layout): bool
    {
        $page = app()->bound(FrontendContextReader::class) ? resolve(FrontendContextReader::class)->page() : null;
        $actor = Auth::user();

        return WidgetContentAccess::allows($actor, $page instanceof Model ? $page : null, $layout instanceof Layout ? $layout : null)
            && WidgetContentAccess::reachesOnlyOwnSites($actor, $widget);
    }

    private function editUrl(Widget $widget): ?string
    {
        if (! $widget->exists || Gate::denies('update', $widget)) {
            return null;
        }

        return rescue(static fn (): string => WidgetResource::getUrl('edit', ['record' => $widget]), null, false);
    }
}
