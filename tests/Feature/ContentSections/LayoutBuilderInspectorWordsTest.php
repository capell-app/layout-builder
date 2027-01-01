<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

/**
 * @param  list<array<string, mixed>>  $sections  Translation attributes, with `section_meta` for the section itself.
 * @return array{Testable, list<Section>, Widget}
 */
function inspectorWordsFixture(array $sections): array
{
    $widget = Widget::factory()->create(['key' => 'hero', 'name' => 'Hero banner']);
    Translation::factory()->translatable($widget)->create(['title' => 'Hero banner']);

    $records = [];

    foreach ($sections as $position => $attributes) {
        $section = Section::factory()->create(['meta' => $attributes['section_meta'] ?? []]);
        unset($attributes['section_meta']);
        $section->translations()->delete();
        Translation::factory()->translatable($section)->create($attributes);
        WidgetAsset::factory()->widget($widget)->asset($section)->occurrence(1)->create(['order' => $position + 1]);
        $records[] = $section;
    }

    $layout = Layout::factory()->create(['containers' => [
        'main' => ['widgets' => [['widget_key' => 'hero', 'occurrence' => 1]]],
    ]]);

    return [Livewire::test(LayoutBuilder::class, ['layout' => $layout]), $records, $widget];
}

/** @return array{string, array<array-key, mixed>} The state path and values of the words open in the panel. */
function inspectorWords(Testable $component): array
{
    $translations = data_get($component->get('inspectorWordsData'), 'asset.translations');

    throw_unless(is_array($translations) && $translations !== [], RuntimeException::class, 'The panel has no words open.');

    $key = array_key_first($translations);

    return ['inspectorWordsData.asset.translations.' . $key, (array) $translations[$key]];
}

function sectionWords(Section $section): Translation
{
    return $section->translations()->firstOrFail();
}

it('opens the heading and text of the widget section in the panel and saves them there', function (): void {
    // Bug caught: clicking the hero offers no field for the words on it, which live on its section.
    CapellCore::forcePackageInstalled('capell-app/publishing-studio', false);

    [$component, [$section]] = inspectorWordsFixture([[
        'title' => 'See what it does',
        'content' => '<p>Sign in first</p>',
        'meta' => ['summary' => 'Built to be extended.', 'label' => 'Kept label'],
    ]]);

    $component->call('openInspectorWidget', 'main', 0)->assertSet('inspectorAssetIndex', 0);

    [$path, $words] = inspectorWords($component);

    expect($words['title'])->toBe('See what it does')
        ->and(data_get($words, 'meta.summary'))->toBe('Built to be extended.');

    $component
        ->set($path . '.title', 'See what changed')
        ->set($path . '.meta.summary', 'A new paragraph.')
        ->call('saveInspectorWords')
        ->assertHasNoErrors()
        ->assertNotified(__('capell-layout-builder::message.asset_updated'))
        ->assertSet('layoutModified', false);

    $translation = sectionWords($section);

    expect($translation->title)->toBe('See what changed')
        ->and(data_get($translation, 'meta.summary'))->toBe('A new paragraph.')
        ->and(data_get($translation, 'meta.label'))->toBe('Kept label')
        ->and($translation->content)->toBe('<p>Sign in first</p>');
});

it('leaves out the words the section says the page does not show', function (): void {
    // Bug caught: the panel offers a content editor whose text appears nowhere on the page.
    CapellCore::forcePackageInstalled('capell-app/publishing-studio', false);

    [$component, [$section]] = inspectorWordsFixture([[
        'title' => 'Heading',
        'content' => '<p>Never shown</p>',
        'meta' => ['summary' => 'Shown'],
        'section_meta' => ['content_contract' => ['title' => true, 'summary' => true, 'content' => false]],
    ]]);

    $component->call('openInspectorWidget', 'main', 0);
    [$path] = inspectorWords($component);

    $component->assertDontSee('Never shown')
        ->set($path . '.title', 'New heading')
        ->call('saveInspectorWords')
        ->assertHasNoErrors();

    expect(sectionWords($section)->content)->toBe('<p>Never shown</p>')
        ->and(sectionWords($section)->title)->toBe('New heading');
});

it('opens the item that holds the words clicked on the canvas', function (): void {
    // Bug caught: a widget with several items always opens the first one.
    [$component, [, $second]] = inspectorWordsFixture([
        ['title' => 'First card', 'content' => '<p>Alpha text</p>'],
        ['title' => 'Second card', 'content' => '<p>Bravo <strong>text</strong> here</p>'],
    ]);

    $component->call('openInspectorWidget', 'main', 0, 'Bravo text here')->assertSet('inspectorAssetIndex', 1);
    expect(inspectorWords($component)[1]['title'])->toBe($second->translations()->firstOrFail()->title);

    $component->call('showInspectorAsset', 0)->assertSet('inspectorAssetIndex', 0);
    expect(inspectorWords($component)[1]['title'])->toBe('First card');

    $component->call('showInspectorWords', 'Second card')->assertSet('inspectorAssetIndex', 1);
});

it('saves straight into the item when Publishing Studio is in the code base but not installed', function (): void {
    // Bug caught: the draft path ran on an app that never installed Publishing Studio, and Save failed.
    CapellCore::forcePackageInstalled('capell-app/publishing-studio', false);

    [$component, [$section]] = inspectorWordsFixture([['title' => 'Before', 'content' => '<p>Body</p>']]);

    $component->call('openInspectorWidget', 'main', 0)
        ->assertSee(__('capell-layout-builder::button.save_changes'))
        ->assertDontSee(__('capell-layout-builder::button.save_asset_draft'));
    [$path] = inspectorWords($component);

    $component->set($path . '.title', 'After')->call('saveInspectorWords')->assertHasNoErrors();

    expect(sectionWords($section)->title)->toBe('After')
        ->and(Section::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(Workspace::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('does not save words after the widget left its place', function (): void {
    [$component, [$section]] = inspectorWordsFixture([['title' => 'Stays', 'content' => '<p>Body</p>']]);

    $component->call('openInspectorWidget', 'main', 0);
    [$path] = inspectorWords($component);

    $component
        ->set($path . '.title', 'Lost')
        ->call('removeWidget', 'main', 0)
        ->call('saveInspectorWords')
        ->assertNotified(__('capell-layout-builder::message.inspector_widget_moved'))
        ->assertSet('inspectorAssetIndex', null);

    expect(sectionWords($section)->title)->toBe('Stays');
});

it('refuses a direct save from someone who may not edit content', function (): void {
    [$component, [$section]] = inspectorWordsFixture([['title' => 'Stays', 'content' => '<p>Body</p>']]);

    $component->call('openInspectorWidget', 'main', 0);
    [$path] = inspectorWords($component);
    $component->set($path . '.title', 'Not allowed');

    $viewer = User::factory()->create();
    test()->actingAs($viewer);
    Filament::auth()->setUser($viewer);

    $component->call('saveInspectorWords')->assertForbidden();

    expect(sectionWords($section)->title)->toBe('Stays');
});

it('shows the words first, the settings as closed groups under them, and one Save for both', function (): void {
    // Bug caught: two forms with a Save each, so pressing one left what was typed in the other unsaved.
    [$component] = inspectorWordsFixture([['title' => 'Heading', 'content' => '<p>Body</p>']]);

    $document = new RenderedHtml($component->call('openInspectorWidget', 'main', 0)->html());
    $aside = '//aside[@data-layout-builder-surface="inspector"]';
    $words = '//form[@data-layout-builder-surface="inspector-words"]';

    expect($document->count($aside . $words . '/following-sibling::form[@data-layout-builder-surface="inspector-fields"]'))->toBe(1)
        ->and($document->count($aside . '//form[@data-layout-builder-surface="inspector-fields"]//*[@data-layout-builder-surface="inspector-group"]//button[@aria-expanded]'))->toBeGreaterThan(1)
        ->and($document->count($aside . '//*[@data-layout-builder-surface="inspector-save"]//button[@type="submit"]'))->toBe(1)
        ->and($document->count($aside . '//button[@type="submit"]'))->toBe(1);
});

it('saves the words and the settings with one press, and only what was changed', function (bool $words, bool $settings): void {
    // Bug caught: one of the two was left out of the save without a word.
    CapellCore::forcePackageInstalled('capell-app/publishing-studio', false);
    [$component, [$section], $widget] = inspectorWordsFixture([['title' => 'Before', 'content' => '<p>Body</p>']]);

    $component->call('openInspectorWidget', 'main', 0);
    [$path] = inspectorWords($component);
    $component
        ->set($path . '.title', 'After')
        ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']])
        ->call('saveInspector', $words, $settings)
        ->assertHasNoErrors();

    expect(sectionWords($section)->title)->toBe($words ? 'After' : 'Before')
        ->and(data_get($widget->fresh(), 'meta.actions.0.label'))->toBe($settings ? 'Book' : null)
        // What was not saved is still there to save.
        ->and(inspectorWords($component)[1]['title'])->toBe('After')
        ->and(array_column((array) $component->get('inspectorWidgetData.meta.actions'), 'label'))->toBe(['Book']);
})->with(['both' => [true, true], 'words only' => [true, false], 'settings only' => [false, true]]);

it('shows the settings straight away for a widget with no items', function (): void {
    [$component] = inspectorWordsFixture([]);

    $document = new RenderedHtml($component->call('openInspectorWidget', 'main', 0)->assertSet('inspectorAssetIndex', null)->html());

    expect($document->count('//form[@data-layout-builder-surface="inspector-words"]'))->toBe(0)
        ->and($document->count('//form[@data-layout-builder-surface="inspector-fields"]'))->toBe(1);
});
