<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\RichEditor;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    // The shared package test app boots the AI assistant, whose page actions read its settings.
    test()->registerAndMigrateSettings(
        [
            '2026_05_10_190871_01_create_ai-orchestrator_settings',
            '2026_09_04_213000_01_encrypt_ai_orchestrator_api_key',
        ],
        dirname(__DIR__, 4) . '/ai-orchestrator/database/settings',
    );
    $this->actingAsAdmin();
});

/** @param  array<string, mixed>  $pageMeta */
function heroPageWithText(array $pageMeta): Page
{
    $page = Page::factory()->withTranslations()->createOne(['meta' => $pageMeta]);
    $translation = $page->translations()->firstOrFail();
    $translation->update(['meta' => [...($translation->meta ?? []), 'hero' => '<p>Spring sale</p>']]);

    return $page;
}

/** @return array<int, mixed> */
function editorFormComponents(Testable $editor): array
{
    $instance = $editor->instance();
    assert($instance instanceof EditPage);

    return $instance->getSchema('form')?->getFlatComponents(withHidden: true) ?? [];
}

/** The key of the line where the hero text would be, in the first language, within the form schema. */
function heroLineKey(Testable $editor): string
{
    foreach (editorFormComponents($editor) as $component) {
        if ($component instanceof Actions && str_ends_with((string) $component->getKey(), 'hero-line')) {
            return Str::after((string) $component->getKey(), 'form.');
        }
    }

    throw new RuntimeException('The page editor has no hero line.');
}

/** The key of the hero text box in the first language, within the form schema. */
function heroTextKey(Testable $editor): string
{
    foreach (editorFormComponents($editor) as $component) {
        if ($component instanceof RichEditor && $component->getName() === 'hero') {
            return Str::after((string) $component->getKey(), 'form.');
        }
    }

    throw new RuntimeException('The page editor has no hero text editor.');
}

function heroAction(string $name, string $key): TestAction
{
    return TestAction::make($name)->schemaComponent($key, schema: 'form');
}

/** @return list<string> */
function editorTabLabels(Testable $editor): array
{
    $labels = [];

    foreach (editorFormComponents($editor) as $component) {
        if ($component instanceof Tab) {
            $label = $component->getLabel();
            $labels[] = is_string($label) ? $label : '';
        }
    }

    return $labels;
}

it('has no Hero tab, offers Add a hero where the text would be and keeps the hero text hidden while the page has no hero', function (): void {
    $page = heroPageWithText(['show_hero' => false, 'hero_style' => 'immersive']);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(editorTabLabels($editor))->not->toContain('Hero');

    $line = heroLineKey($editor);
    $editor->assertActionVisible(heroAction('addHero', $line))
        ->assertDontSeeText(__('capell-layout-builder::hero.form.page_hero.options'))
        ->assertDontSeeText(__('capell-layout-builder::hero.form.page_hero.text'))
        ->call('save')
        ->assertHasNoFormErrors();

    // Options are kept while there is no hero, so adding it again restores them.
    expect($page->refresh()->meta)->toMatchArray(['show_hero' => false, 'hero_style' => 'immersive']);
});

it('adds the hero from the Content tab, shows its text and saves the choice', function (): void {
    $page = heroPageWithText(['show_hero' => false]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $line = heroLineKey($editor);

    $editor->callAction(heroAction('addHero', $line))
        ->assertSchemaStateSet(['meta.show_hero' => true])
        ->assertSeeText(__('capell-layout-builder::hero.form.page_hero.text'))
        // Hero options stand on the label line of the text, so the line of its own is gone.
        ->assertActionVisible(heroAction('heroOptions', heroTextKey($editor)))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta)->toHaveKey('show_hero', true);
});

it('changes the hero options and removes the hero from Hero options', function (): void {
    $page = heroPageWithText(['show_hero' => true]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $options = heroAction('heroOptions', heroTextKey($editor));

    $editor->callAction($options, ['show_hero' => true, 'hero_style' => 'compact', 'hero_asset_source' => 'element', 'hero_height' => '60vh', 'header_over_hero' => true])
        ->assertHasNoActionErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta)->toMatchArray(['show_hero' => true, 'hero_style' => 'compact', 'hero_height' => '60vh', 'header_over_hero' => true]);

    $editor->callAction($options, ['show_hero' => false, 'hero_style' => 'compact', 'hero_asset_source' => 'element'])
        ->assertDontSeeText(__('capell-layout-builder::hero.form.page_hero.text'))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta)->toMatchArray(['show_hero' => false, 'hero_style' => 'compact']);
});

it('puts Hero options on the label line of the hero text, with no line of its own', function (): void {
    $page = heroPageWithText(['show_hero' => true]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $line = collect(editorFormComponents($editor))
        ->first(static fn (mixed $component): bool => $component instanceof Actions && str_ends_with((string) $component->getKey(), 'hero-line'));
    assert($line instanceof Actions);

    expect($line->isVisible())->toBeFalse()
        ->and(substr_count($editor->html(), (string) __('capell-layout-builder::hero.form.page_hero.options')))->toBe(1);

    $editor->assertActionVisible(heroAction('heroOptions', heroTextKey($editor)))
        ->assertSeeInOrder([__('capell-layout-builder::hero.form.page_hero.text'), __('capell-layout-builder::hero.form.page_hero.options')]);
});

it('shows an older page as having a hero and stores nothing until someone switches it off', function (): void {
    // Themes render a hero when no choice was ever stored, so the editor must agree.
    $page = heroPageWithText([]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSchemaStateSet(['meta.show_hero' => true])
        ->assertSeeText(__('capell-layout-builder::hero.form.page_hero.text'))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta)->not->toHaveKey('show_hero');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['meta.show_hero' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta)->toHaveKey('show_hero', false);
});

it('leaves the hero text to a hero widget placed on the page', function (): void {
    $page = heroPageWithText(['show_hero' => true]);
    WidgetAsset::factory()
        ->widget(Widget::factory()->createOne(['key' => 'hero-banner']))
        ->page($page)
        ->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    $editor->assertActionVisible(heroAction('heroOptions', heroLineKey($editor)))
        ->assertDontSeeText(__('capell-layout-builder::hero.form.page_hero.text'));
});

it('treats a stored null like no choice, so a save without edits keeps the live hero', function (): void {
    // Themes hide the hero only for an explicit false; null still renders it.
    $page = heroPageWithText(['show_hero' => null]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSchemaStateSet(['meta.show_hero' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->meta['show_hero'] ?? null)->not->toBeFalse();
});

/** @return list<string> */
function heroToolbar(Testable $editor): array
{
    foreach (editorFormComponents($editor) as $component) {
        if ($component instanceof RichEditor && $component->getName() === 'hero') {
            return array_values(Arr::flatten($component->getToolbarButtons()));
        }
    }

    throw new RuntimeException('The page editor has no hero text editor.');
}

it('gives the hero text a compact editor with bold, italic and link by default', function (): void {
    $page = heroPageWithText(['show_hero' => true]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText(__('capell-layout-builder::hero.form.page_hero.text'));

    expect(heroToolbar($editor))->toBe(['bold', 'italic', 'link']);
});

it('uses the hero text toolbar a developer configures', function (): void {
    config(['capell-hero.text_toolbar' => ['bold', 'underline', 'link', 'bulletList']]);
    $page = heroPageWithText(['show_hero' => true]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText(__('capell-layout-builder::hero.form.page_hero.text'));

    expect(heroToolbar($editor))->toBe(['bold', 'underline', 'link', 'bulletList']);
});
