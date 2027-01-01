<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Bridges\AiOrchestrator;

use Capell\AIOrchestrator\Support\Ai\EditorText;
use Capell\AIOrchestrator\Support\Assistant\AdminNames;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Exceptions\LayoutNeedsPublishRightException;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Livewire\Filament\Support\LayoutBuilderActionFactory;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\PageHeadline;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * The words of the page that is open in the editor, area by area, as the person has it in front of them: with changes to
 * the layout that are not saved yet. Only fields that hold words for visitors are read. A setting, a key or an address
 * that a widget stores beside its words never leaves the site. Words this person may change get a mark, such as
 * "[t12.title]", so that an answer can say which ones it means.
 */
final class PageWordsForAssistant
{
    /** What the fields for words are called, in widgets and in the lists inside them. */
    private const array WORDS = [
        'title', 'subtitle', 'heading', 'subheading', 'eyebrow', 'summary', 'description', 'content', 'text', 'body',
        'caption', 'quote', 'question', 'answer', 'features', 'bio', 'note', 'label', 'button_label', 'action_label',
        'primary_button_text', 'secondary_button_text', 'price', 'period', 'hero', 'hero_title', 'hero_subtitle',
    ];

    private const string HEADLINE = 'page.headline';

    /** @var array<string, MarkedWords> */
    private array $marked = [];

    private readonly bool $marks;

    /** @param  bool|null  $marks  whether words get a mark; null for the words of a new question */
    public function __construct(private readonly LayoutBuilder $editor, ?bool $marks = null)
    {
        $this->marks = $marks ?? $editor->assistantChangesWords();
    }

    /**
     * The words this person may change here and now, by the mark they have in the text.
     *
     * @return array<string, MarkedWords>
     */
    public function marked(): array
    {
        $this->text();

        return $this->marked;
    }

    public function text(): string
    {
        $this->forgetMarks();
        $areas = [];

        foreach ($this->editor->containers ?? [] as $key => $container) {
            $area = [];

            foreach (is_array($container['widgets'] ?? null) ? $container['widgets'] : [] as $index => $placed) {
                // A theme can put a block of its own in an area, such as a sign-in menu. It is no widget.
                if (LayoutWidgetData::key(LayoutWidgetData::normalize($placed)) !== null && ! $this->editor->isContainerWidgetMissing((string) $key, (int) $index)) {
                    $area = [...$area, ...$this->widget((string) $key, (int) $index)];
                }
            }

            if ($area !== []) {
                $name = is_array($container['meta'] ?? null) ? ($container['meta']['name'] ?? null) : null;
                $areas = [...$areas, '# Area: ' . (is_string($name) && $name !== '' ? $name : $key), ...$area];
            }
        }

        $page = $this->editor->page;
        // The heading a Hero shows is the page's own. It stands with the Hero, where it can be changed.
        $headline = $this->headline();
        $words = $page instanceof Model ? array_filter($this->wordsOf($page), static fn (string $text): bool => $text !== $headline) : [];

        return implode("\n\n", [...$page instanceof Model ? ['# Page', ...$words] : [], ...$areas]);
    }

    private function forgetMarks(): void
    {
        $this->marked = [];
    }

    private function headline(): string
    {
        return isset($this->marked[self::HEADLINE]) ? trim($this->marked[self::HEADLINE]->text) : '';
    }

    /** @return list<string> */
    private function widget(string $area, int $index): array
    {
        $widget = $this->editor->getContainerWidget($area, $index);
        $mayChange = $this->marks && $this->isAllowed(function () use ($widget): void {
            $this->editor->assertCanUpdateLayout();
            $this->editor->assertCanChangeSharedWidget($widget);
        });
        $headlines = new PageHeadline($this->editor);
        $headline = $mayChange && $headlines->offeredFor($widget) ? $headlines->stored($widget) : null;
        $words = [];

        if ($headline !== null) {
            // Visitors see the formatted form where there is one, so other plain words would change nothing for them.
            $words[] = $headlines->storedFormatted($widget) !== null ? $headline : $this->mark(self::HEADLINE, new MarkedWords($widget, null, null, 'headline', $headline, $widget->name, $headlines->asStored($widget) ?? $headline));
        }

        $holder = $mayChange ? new MarkedWords($widget, null, null, '', '', $widget->name) : null;
        $words = [...$words, ...$this->wordsOf($widget, $holder), ...$this->wordsIn($widget->meta, $widget, 'meta', $holder)];

        foreach ($widget->assets as $asset) {
            $item = $asset->loadMissing('asset')->asset;

            if (! $item instanceof Model) {
                continue;
            }

            if ($item instanceof Pageable) {
                // A linked page is shown by its name here and keeps its words on its own page. Visitors do not see a link to
                // a draft or private page, so its name stays here.
                $words = [...$words, ...$this->isPublic($item) ? array_slice($this->wordsOf($item), 0, 1) : []];

                continue;
            }

            $name = $item->getAttribute('name');
            $mayChangeItem = $this->marks && $this->isAllowed(fn () => new LayoutBuilderActionFactory($this->editor)
                ->assertCanChangeWidgetAssetContent($asset, ['containerKey' => $area, 'widgetIndex' => $index]));
            $words = [...$words, ...$this->wordsOf($item, $mayChangeItem ? new MarkedWords($widget, $asset, null, '', '', is_string($name) && $name !== '' ? $name : $widget->name) : null)];
        }

        return $words === [] ? [] : ['## Widget: ' . $widget->name, ...$words];
    }

    private function isPublic(Model $linked): bool
    {
        return $linked instanceof Page
            && CapellCore::isPackageAvailable('capell-app/ai-orchestrator')
            && new AdminNames()->isPublic($linked);
    }

    /**
     * The words of a record in the language the editor shows.
     *
     * @param  MarkedWords|null  $holder  what they belong to, when they may be changed
     * @return list<string>
     */
    private function wordsOf(Model $record, ?MarkedWords $holder = null): array
    {
        $translations = method_exists($record, 'translations') ? $record->loadMissing('translations')->getRelation('translations') : null;

        if (! $translations instanceof Collection) {
            return [];
        }

        $translation = $translations->firstWhere('language_id', $this->editor->getSite()?->language_id);
        // Words in another language stand in for missing ones here. New ones would change that language.
        $holder = $translation instanceof Model ? $holder : null;
        $translation ??= $translations->first();

        return $translation instanceof Model ? $this->tidy([
            $this->words($translation->getAttribute('title'), $translation, 'title', $holder),
            ...$this->wordsIn($translation->getAttribute('meta'), $translation, 'meta', $holder),
            $this->words($translation->getAttribute('content'), $translation, 'content', $holder),
        ]) : [];
    }

    /**
     * A list inside a field for words can hold settings beside them, so its entries are read by their names as well.
     *
     * @return list<string>
     */
    private function wordsIn(mixed $values, Model $row, string $path, ?MarkedWords $holder, bool $areWords = false): array
    {
        $words = [];

        foreach (is_array($values) ? $values : [] as $key => $value) {
            $isWords = is_int($key) ? $areWords : in_array($key, self::WORDS, true);

            if ($isWords && (! is_array($value) || ($value['type'] ?? null) === 'doc')) {
                $words[] = $this->words($value, $row, $path . '.' . $key, $holder);
            } elseif (is_array($value)) {
                // A name with a full stop in it could not be found again by its place.
                $words = [...$words, ...$this->wordsIn($value, $row, $path . '.' . $key, str_contains((string) $key, '.') ? null : $holder, $isWords)];
            }
        }

        return $this->tidy($words);
    }

    private function words(mixed $stored, Model $row, string $path, ?MarkedWords $holder): string
    {
        $text = CapellCore::isPackageAvailable('capell-app/ai-orchestrator') ? EditorText::from($stored) : '';
        $key = $row->getKey();

        if ($text === '' || ! $holder instanceof MarkedWords || ! is_scalar($key) || ! MarkedWords::canBeReplaced($stored, $text)) {
            return $text;
        }

        return $this->mark(
            ($row instanceof Widget ? 'w' : 't') . $key . '.' . $path,
            new MarkedWords($holder->widget, $holder->item, $row, $path, $text, $holder->name, is_string($stored) ? $stored : $text),
        );
    }

    private function mark(string $mark, MarkedWords $words): string
    {
        // A mark that a provider could read in two ways is no mark.
        if (preg_match('~^[A-Za-z0-9_.\-]+$~D', $mark) !== 1) {
            return $words->text;
        }

        $this->marked[$mark] = $words;

        return '[' . $mark . '] ' . $words->text;
    }

    /** @param  Closure(): mixed  $ask */
    private function isAllowed(Closure $ask): bool
    {
        try {
            $ask();
        } catch (AuthorizationException|LayoutNeedsPublishRightException) {
            return false;
        }

        return true;
    }

    /**
     * @param  list<string>  $words
     * @return list<string>
     */
    private function tidy(array $words): array
    {
        return array_values(array_filter($words, static fn (string $text): bool => $text !== ''));
    }
}
