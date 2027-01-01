<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\PageHeadline;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** @return array{Page, Widget} a live page with one widget that has words of its own */
function pageForEditorInForm(): array
{
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations([$language], siteDomainData: ['domain' => 'localhost', 'path' => null])->create();
    $widget = resolve(WidgetCreator::class)->defaultWidget();
    resolve(WidgetCreator::class)->pageContentWidget();
    $widget->translations()->delete();
    Translation::factory()->translatable($widget)->language($language)->create(['title' => 'Come and see us', 'content' => '<p>Every day.</p>', 'meta' => []]);
    $layout = resolve(LayoutCreator::class)->create(LayoutEnum::Default);
    $layout->forceFill(['site_id' => $site->getKey(), 'default' => false, 'containers' => ['main' => ['widgets' => [
        ['widget_key' => $widget->key, 'occurrence' => 1], ['widget_key' => 'page-content', 'occurrence' => 1],
    ]]]])->save();
    $page = Page::factory()->site($site)->layout($layout)->withTranslations([$language], data: ['title' => 'Home', 'content' => '<p>Words</p>', 'meta' => []], slug: 'home')
        ->createOne(['name' => 'Home', 'visible_from' => now()->subDay(), 'visible_until' => null])->refresh();

    return [$page, $widget->refresh()];
}

function editorInForm(Page $page): Testable
{
    app()->forgetScopedInstances();
    CapellLayoutManager::clearContainerWidgets();

    return Livewire::test(LayoutBuilder::class, [
        'siteId' => $page->site_id, 'layoutId' => $page->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'inPageForm' => true,
    ]);
}

/** @return array<string, mixed> what the form tells the editor in it after a save */
function saidWhenSaved(Testable $form): array
{
    foreach ((array) ($form->effects['dispatches'] ?? []) as $event) {
        if (is_array($event) && ($event['name'] ?? null) === 'page-editor-saved') {
            /** @var array<string, mixed> $said */
            $said = $event['params'];

            return $said;
        }
    }

    throw new RuntimeException('The form did not say that it saved.');
}

it('puts the words of the form and the change in the editor live with the one Save of the form', function (): void {
    // Bug caught: the form did not know the draft the editor had saved, and refused with "saved meanwhile".
    [$page, $widget] = pageForEditorInForm();
    $words = $page->translations()->sole();
    $form = Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->set('data.translations.record-' . $words->id . '.title', 'Winter hours');

    $editor = editorInForm($page);
    $editor->call('moveWidgetDown', 'main', 0)->call('keepForPageForm')->assertReturned(true)->assertDispatched('page-draft-saved-in-editor');
    $draft = PageDraft::of($page);
    expect($draft)->not->toBeNull();
    $layout = $page->layout()->sole();
    expect(data_get($layout->containers, 'main.widgets.0.widget_key'))->toBe((string) $widget->key);

    app()->forgetScopedInstances();
    $form->dispatch('page-draft-saved-in-editor', pageId: $page->getKey(), revision: (string) $draft?->revision)
        ->callAction('save')->assertHasNoErrors()->assertDispatched('page-editor-saved');

    expect(Translation::query()->whereKey($words->id)->value('title'))->toBe('Winter hours')
        ->and(data_get($page->layout()->sole()->containers, 'main.widgets.0.widget_key'))->toBe('page-content')
        ->and(PageDraft::of($page))->toBeNull();

    // The editor goes on from there: its next change is not taken for one over somebody else's.
    app()->forgetScopedInstances();
    $editor->dispatch('page-editor-saved', pageId: $page->getKey())
        ->call('moveWidgetDown', 'main', 0)->call('keepForPageForm')->assertReturned(true);
    expect(PageDraft::of($page))->not->toBeNull();
});

it('goes on from the draft of the editor only when this person saved it', function (): void {
    [$page] = pageForEditorInForm();
    $form = Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    editorInForm($page)->call('moveWidgetDown', 'main', 0)->call('keepForPageForm')->assertReturned(true);
    $draft = PageDraft::of($page);
    $draft?->forceFill(['saved_by' => User::factory()->createOne()->getKey()])->save();

    $form->dispatch('page-draft-saved-in-editor', pageId: $page->getKey(), revision: (string) $draft?->revision)
        ->assertSet('pageDraftRevision', null)
        ->callAction('save');

    expect(PageDraft::of($page))->not->toBeNull();
});

it('lists what is on the page by its own words, without empty areas or the names of the layout', function (): void {
    [$page, $widget] = pageForEditorInForm();
    $layout = $page->layout()->sole();
    $layout->forceFill(['containers' => ['header' => ['widgets' => []], ...($layout->containers ?? [])]])->save();
    $rows = static function (Page $page): array {
        $html = HTMLDocument::createFromString(editorInForm($page->refresh())->html(), LIBXML_NOERROR);
        $texts = static fn (string $selector): array => array_map(
            static fn (Element $element): string => mb_trim((string) preg_replace('/\\s+/', ' ', (string) $element->textContent)),
            iterator_to_array($html->querySelectorAll('[data-layout-builder-surface="page-rows"] ' . $selector), false),
        );

        return [$texts('[data-layout-builder-page-row]'), $texts('[data-layout-builder-action="page-rows-add"]'), $texts('[data-layout-builder-action="page-rows-start"]')];
    };

    [$items, $add] = $rows($page);
    expect($items)->toHaveCount(2)
        ->and($items[0])->toContain('Come and see us')
        ->and($items[1])->toContain('Home')
        ->and($add)->toBe(['Add to this page']);

    // A page with nothing on it has a place to start.
    $layout->forceFill(['containers' => []])->save();
    expect($rows($page))->toBe([[], [], ['Add to this page']]);
});

it('keeps the list and the ways to more room out of the full-screen editor', function (): void {
    [$page] = pageForEditorInForm();
    editorInForm($page)->assertSeeHtml(['data-layout-builder-surface="page-rows"', 'data-layout-builder-action="full-screen"', 'data-layout-builder-action="open-editor-in-new-tab"']);

    Livewire::test(LayoutBuilder::class, ['siteId' => $page->site_id, 'layoutId' => $page->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => true])
        ->assertDontSeeHtml('data-layout-builder-surface="page-rows"')
        ->assertDontSeeHtml('data-layout-builder-action="open-editor-in-new-tab"');
});

/** A second person or tab changes the title of the widget in the page's draft. */
function changeWidgetElsewhere(Page $page, string $title): void
{
    app()->forgetScopedInstances();
    CapellLayoutManager::clearContainerWidgets();
    $editor = Livewire::test(LayoutBuilder::class, ['siteId' => $page->site_id, 'layoutId' => $page->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => true])
        ->call('openInspectorWidget', 'main', 0);
    $record = array_key_first((array) $editor->get('inspectorWidgetData.translations'));
    $editor->set('inspectorWidgetData.translations.' . $record . '.title', $title)->callAction('savePageAsDraft')->assertHasNoErrors();
    app()->forgetScopedInstances();
}

it('does not write over what somebody else saved in the editor while the form was being saved', function (): void {
    [$page] = pageForEditorInForm();
    $mine = editorInForm($page)->call('openInspectorWidget', 'main', 0);
    $record = array_key_first((array) $mine->get('inspectorWidgetData.translations'));
    $this->travel(5)->seconds();
    changeWidgetElsewhere($page, 'Written elsewhere');
    $this->travel(5)->seconds();

    $mine->set('inspectorWidgetData.translations.' . $record . '.content', '<p>Typed here</p>');
    app()->forgetScopedInstances();
    $mine->dispatch('page-editor-saved', pageId: $page->getKey());
    app()->forgetScopedInstances();
    $mine->call('keepForPageForm');

    expect(json_encode(PageDraft::of($page)?->parts))->toContain('Written elsewhere')->not->toContain('Typed here');
});

it('saves a change that was made while the form was putting the change before it live', function (): void {
    // Bug caught: the layout that this editor had just put live was taken for somebody else's, until a reload.
    [$page] = pageForEditorInForm();
    $form = Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    $editor = editorInForm($page)->call('moveWidgetDown', 'main', 0)->call('keepForPageForm')->assertReturned(true);
    $this->travel(5)->seconds();
    app()->forgetScopedInstances();
    $form->dispatch('page-draft-saved-in-editor', pageId: $page->getKey(), revision: (string) PageDraft::of($page)?->revision)->callAction('save')->assertHasNoErrors();
    expect(data_get($page->layout()->sole()->containers, 'main.widgets.0.widget_key'))->toBe('page-content');

    app()->forgetScopedInstances();
    $editor->call('moveWidgetDown', 'main', 0);
    app()->forgetScopedInstances();
    $said = saidWhenSaved($form);
    $editor->dispatch('page-editor-saved', ...$said);
    app()->forgetScopedInstances();
    $editor->call('keepForPageForm')->assertReturned(true)->assertHasNoErrors();
});

it('does not take a layout that a colleague put live for its own when only the dates change in the form', function (): void {
    // Bug caught: Cancel beside the date told the editor that the page was saved, and its next save replaced the colleague's layout.
    [$page] = pageForEditorInForm();
    $page->forceFill(['visible_until' => now()->addDays(10)])->save();
    $form = Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    $mine = editorInForm($page->refresh())->call('moveWidgetDown', 'main', 0)->call('keepForPageForm')->assertReturned(true);
    app()->forgetScopedInstances();
    $form->dispatch('page-draft-saved-in-editor', pageId: $page->getKey(), revision: (string) PageDraft::of($page)?->revision);
    app()->forgetScopedInstances();
    $mine->call('moveWidgetDown', 'main', 0);
    $this->travel(5)->seconds();

    ContentLock::query()->delete();
    app()->forgetScopedInstances();
    CapellLayoutManager::clearContainerWidgets();
    Livewire::test(LayoutBuilder::class, ['siteId' => $page->site_id, 'layoutId' => $page->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => true])
        ->callAction('publishPage')->assertHasNoErrors();
    expect(PageDraft::of($page))->toBeNull();
    $this->travel(5)->seconds();

    ContentLock::query()->delete();
    app()->forgetScopedInstances();
    $form->callAction('cancelPageSchedule');
    $said = saidWhenSaved($form);

    app()->forgetScopedInstances();
    CapellLayoutManager::clearContainerWidgets();
    $mine->dispatch('page-editor-saved', ...$said);
    app()->forgetScopedInstances();
    $mine->call('keepForPageForm');

    expect(PageDraft::of($page))->toBeNull();
});

it('leaves a heading that the page form has a field for to that field', function (): void {
    // Bug caught: the form went on with the old heading, and its next save put it back live.
    [$page, $widget] = pageForEditorInForm();
    $widget->translations()->delete();
    DB::table($widget->getTable())->where('id', $widget->id)->update(['key' => 'hero', 'name' => 'Hero']);
    $page->layout()->sole()->update(['containers' => ['main' => ['widgets' => [['widget_key' => 'hero', 'occurrence' => 1], ['widget_key' => 'page-content', 'occurrence' => 1]]]]]);
    $page->translations()->sole()->update(['meta' => ['hero' => '<p>Hello</p>']]);

    $offers = static function (bool $inPageForm) use ($page, $widget): bool {
        app()->forgetScopedInstances();
        CapellLayoutManager::clearContainerWidgets();
        $builder = Livewire::test(LayoutBuilder::class, ['siteId' => $page->site_id, 'layoutId' => $page->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, $inPageForm ? 'inPageForm' : 'fullScreen' => true])->instance();
        assert($builder instanceof LayoutBuilder);

        return new PageHeadline($builder)->offeredFor($widget->refresh());
    };

    expect($offers(false))->toBeTrue()->and($offers(true))->toBeFalse();
});

it('keeps the editor and what is typed in it while another layout is chosen in the form', function (): void {
    [$page] = pageForEditorInForm();
    $other = resolve(LayoutCreator::class)->create(LayoutEnum::Home);
    $sentence = __('capell-layout-builder::message.save_before_editing_other_layout_live');

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertSeeHtml('page-visual-editor-' . $page->layout_id)
        ->assertDontSee($sentence)
        ->set('data.layout_id', $other->getKey())
        ->assertSeeHtml('page-visual-editor-' . $page->layout_id)
        ->assertSee($sentence)
        ->set('data.layout_id', $page->layout_id)
        ->assertDontSee($sentence);
});
